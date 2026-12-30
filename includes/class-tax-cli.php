<?php
/**
 * `wp mannmade-tax` — operate and verify mannmade-sales-tax.
 *
 * @package MannMade\SalesTax
 */

use MannMade\SalesTax\Engine\Address;
use MannMade\SalesTax\Engine\ArrayDataSource;
use MannMade\SalesTax\Engine\Calculator;
use MannMade\SalesTax\Engine\Package;
use MannMade\SalesTax\Engine\Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MannMade_Tax_CLI { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	/** Data versions, sync state, places, import queue. */
	public function status() {
		WP_CLI::log( 'Enabled:     ' . ( MannMade_Tax_Woo::enabled() ? 'yes' : 'no' ) );
		WP_CLI::log( 'Downloads:   ' . ( MannMade_Tax_Packages::allowed() ? 'on' : 'off' ) );
		WP_CLI::log( 'Server:      ' . ( MannMade_Tax_Packages::is_self_hosted() ? 'this site' : MannMade_Tax_Packages::server() ) );
		WP_CLI::log( 'Data for:    ' . ( implode( ', ', MannMade_Tax_Places::package_names() ) ?: 'none' ) . ' (home: ' . ( MannMade_Tax_Places::home() ?: 'unknown' ) . ')' );
		WP_CLI::log( 'Not charged: ' . ( implode( ', ', MannMade_Tax_Places::excluded() ) ?: 'none' ) );
		WP_CLI::log( 'Active data: ' . wp_json_encode( MannMade_Tax_Store::active_versions() ) );
		WP_CLI::log( 'Last sync:   ' . wp_json_encode( MannMade_Tax_Packages::status() ) );
		WP_CLI::log( 'Queue:       ' . wp_json_encode( array_map( static function ( $j ) {
			return $j['version'] . ' @' . $j['offset'];
		}, (array) MannMade_Tax_Options::get( MannMade_Tax_Packages::QUEUE_KEY, array() ) ) ) );
	}

	/**
	 * Keeps a place's tax data on this store (or stops keeping it). The
	 * store's home place is always kept.
	 *
	 * ## OPTIONS
	 *
	 * <code>
	 * : A US state (WI), or with --country an ISO country (DE, CA).
	 *
	 * [--country]
	 * : <code> is a country, not a US state (IN is India, not Indiana).
	 *
	 * [--off]
	 * : Stop keeping it.
	 */
	public function data( $args, $assoc ) {
		$region = $this->region( $args[0], ! empty( $assoc['country'] ) );
		MannMade_Tax_Places::choose( $region, empty( $assoc['off'] ) );
		WP_CLI::success( $region . ( empty( $assoc['off'] ) ? ': its data is being fetched.' : ': its data is no longer kept.' ) );
	}

	/**
	 * Puts a place on the "Don't charge tax in…" list (or takes it off).
	 *
	 * ## OPTIONS
	 *
	 * <code>
	 * : A US state (WI), or with --country an ISO country or subdivision (DE, CA-QC).
	 *
	 * [--country]
	 * : <code> is a country or subdivision, not a US state.
	 *
	 * [--off]
	 * : Take it off the list: tax is charged there again.
	 */
	public function exclude( $args, $assoc ) {
		$region = $this->region( $args[0], ! empty( $assoc['country'] ) );
		MannMade_Tax_Places::exclude( $region, empty( $assoc['off'] ) );
		WP_CLI::success( $region . ( empty( $assoc['off'] ) ? ': no tax is charged there.' : ': tax is charged there again.' ) );
	}

	/** A region key from a command's argument: 'WI' → 'US-WI'; with --country as given. */
	private function region( string $code, bool $country ): string {
		$code = strtoupper( $code );
		return $country ? $code : 'US-' . $code;
	}

	/**
	 * Records past paid orders in the ledger, so the nexus monitor sees real
	 * history (it otherwise starts at activation). Tax is recorded as it was
	 * charged; nothing on the orders changes.
	 *
	 * ## OPTIONS
	 *
	 * [--since=<date>]
	 * : Default: 1 January of last year (what calendar-year thresholds look at).
	 */
	public function backfill( $args, $assoc ) {
		$since = (string) ( $assoc['since'] ?? ( (int) gmdate( 'Y' ) - 1 ) . '-01-01' );
		$page  = 1;
		$done  = 0;
		do {
			$ids = wc_get_orders( array( 'status' => array( 'processing', 'completed', 'refunded' ), 'date_created' => '>=' . $since, 'type' => 'shop_order', 'limit' => 200, 'page' => $page++, 'return' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ) );
			foreach ( $ids as $id ) {
				MannMade_Tax_Ledger::commit( $id );
				$order = wc_get_order( $id );
				foreach ( $order ? $order->get_refunds() : array() as $refund ) {
					MannMade_Tax_Ledger::refund( $id, $refund->get_id() );
				}
				$done++;
			}
		} while ( count( $ids ) === 200 );
		WP_CLI::log( "$done orders since $since checked." );
		MannMade_Tax_Nexus::monitor();
		WP_CLI::success( 'Ledger backfilled and the nexus snapshot refreshed.' );
	}

	/**
	 * Turns tax data downloads on or off, like the Overview's button. While
	 * they are off, nothing contacts the tax data server.
	 *
	 * ## OPTIONS
	 *
	 * <state>
	 * : on or off.
	 */
	public function downloads( $args ) {
		$on = $args[0] === 'on';
		if ( ! $on && $args[0] !== 'off' ) {
			WP_CLI::error( 'Say on or off.' );
		}
		MannMade_Tax_Packages::allow( $on );
		WP_CLI::success( 'Tax data downloads are ' . $args[0] . '.' );
	}

	/** Syncs and imports now, in this process. */
	public function sync() {
		if ( ! MannMade_Tax_Packages::allowed() ) {
			WP_CLI::error( 'Tax data downloads are off: wp mannmade-tax downloads on' );
		}
		$status = MannMade_Tax_Packages::sync();
		WP_CLI::log( $status['result'] . ': ' . $status['message'] );
		$steps = 0;
		while ( MannMade_Tax_Options::get( MannMade_Tax_Packages::QUEUE_KEY, array() ) && $steps++ < 200 ) {
			if ( ! MannMade_Tax_Packages::import_step() ) {
				MannMade_Tax_Options::clear_cache();
				sleep( 3 ); // audit-ok: waits for the background worker that is importing, in a terminal
			}
			WP_CLI::log( 'import step ' . $steps . ': ' . wp_json_encode( array_map( static function ( $j ) {
				return $j['offset'];
			}, (array) MannMade_Tax_Options::get( MannMade_Tax_Packages::QUEUE_KEY, array() ) ) ) );
		}
		WP_CLI::success( 'Active: ' . wp_json_encode( MannMade_Tax_Store::active_versions() ) );
	}

	/**
	 * Calculates tax for one address with the local data.
	 *
	 * ## OPTIONS
	 *
	 * --state=<state>
	 * --zip=<zip>
	 * [--line1=<street>]
	 * [--city=<city>]
	 * [--amount=<amount>]
	 * [--code=<code>]
	 * [--shipping=<amount>]
	 * [--date=<date>]
	 */
	public function calc( $args, $assoc ) {
		$req = new Request( MannMade_Tax_Woo::origin(), new Address( 'US', $assoc['state'], $assoc['zip'], (string) ( $assoc['city'] ?? '' ), (string) ( $assoc['line1'] ?? '' ) ), (string) ( $assoc['date'] ?? current_time( 'Y-m-d' ) ) );
		$req->add_line( 'item', (float) ( $assoc['amount'] ?? 100 ), (string) ( $assoc['code'] ?? '' ) );
		$req->shipping = (float) ( $assoc['shipping'] ?? 0 );
		$r             = MannMade_Tax_Woo::calculator()->calculate( $req );
		WP_CLI::log( sprintf( 'reason=%s precision=%s flags=%s data=%s', $r['reason'] ?: '-', $r['precision'], implode( ',', $r['flags'] ) ?: '-', $r['data_version'] ) );
		$rows = array();
		foreach ( $r['jurisdictions'] as $j ) {
			$rows[] = array( 'id' => $j['id'], 'name' => $j['name'], 'rate' => $j['rate'] * 100 . '%', 'taxable' => $j['taxable'], 'tax' => $j['tax'] );
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'name', 'rate', 'taxable', 'tax' ) );
		WP_CLI::log( 'Total tax: ' . $r['total_tax'] );
	}

	/**
	 * Proves the install works (handoff §7): engine tests, store parity with
	 * the package files, and zero outbound HTTP during cart calculation.
	 *
	 * ## OPTIONS
	 *
	 * [--sample=<n>]
	 * : Addresses per state for the parity check. Default 300.
	 */
	public function selftest( $args, $assoc ) {
		$ok = true;

		// 1. Engine unit tests (shipped in tests/ when present).
		$tests = MANNMADE_SALES_TAX_PATH . 'tests/engine-test.php';
		if ( is_readable( $tests ) ) {
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $tests ) . ' 2>&1', $out, $code );
			WP_CLI::log( '[engine]   ' . end( $out ) );
			$ok = $ok && $code === 0;
		}

		// 2. The table-backed store answers exactly as the package file does.
		$sample = (int) ( $assoc['sample'] ?? 300 );
		foreach ( MannMade_Tax_Places::us_states() as $state ) {
			$ver  = MannMade_Tax_Woo::store()->version( "US-$state" );
			$path = MannMade_Tax_Packages::dir() . sanitize_file_name( $ver ) . '.ndjson.gz';
			if ( $ver === '' || ! is_readable( $path ) ) {
				WP_CLI::warning( "[parity]   $state: no active package file" );
				$ok = false;
				continue;
			}
			list( $checked, $mismatches ) = $this->parity( $state, $path, $sample );
			WP_CLI::log( sprintf( '[parity]   %s %s: %d addresses, %d mismatches', $state, $ver, $checked, count( $mismatches ) ) );
			foreach ( array_slice( $mismatches, 0, 5 ) as $m ) {
				WP_CLI::log( '           ' . $m );
			}
			$ok = $ok && ! $mismatches;
		}

		// 3. Cart calculation makes no outbound HTTP (guardrail 2).
		list( $calls, $detail ) = $this->cart_without_network();
		WP_CLI::log( "[network]  cart calculation: $detail; outbound HTTP calls: $calls" );
		$ok = $ok && $calls === 0;

		$ok ? WP_CLI::success( 'Selftest passed.' ) : WP_CLI::error( 'Selftest failed.' );
	}

	/** @return array{0:int,1:string[]} */
	private function parity( string $state, string $path, int $sample ): array {
		$tree  = MannMade_Tax_Woo::store()->code_tree();
		$codes = array();
		foreach ( $tree['parents'] as $c => $p ) {
			$codes[] = array( $c, $p, $tree['names'][ $c ], '', '', '' );
		}
		$payload = Package::decode_file( $path );
		$ref     = new Calculator( ( new ArrayDataSource() )->set_global( array( 'default' => $tree['default'], 'codes' => $codes ) )->add_state( $payload ), array( $state ) );
		$local   = new Calculator( new MannMade_Tax_Store(), array( $state ) );
		$rules   = MannMade_Tax_Woo::store()->region_rules( "US-$state", current_time( 'Y-m-d' ) );
		$date    = current_time( 'Y-m-d' );

		$addresses = array();
		$rows      = $payload['address'] ?? array();
		$step      = max( 1, (int) floor( count( $rows ) / max( 1, $sample ) ) );
		for ( $i = 0; $i < count( $rows ) && count( $addresses ) < $sample; $i += $step ) {
			$r      = $rows[ $i ];
			$number = (int) $r[5] + ( ( $r[7] === 'O' && $r[5] % 2 === 0 ) || ( $r[7] === 'E' && $r[5] % 2 === 1 ) ? 1 : 0 );
			$addresses[] = new Address( 'US', $state, $r[0], '', trim( ( $r[11] ?? '' ) . $number . " {$r[1]} {$r[2]} {$r[3]} {$r[4]}" ) );
		}
		foreach ( array_slice( $payload['zip5'] ?? array(), 0, $sample ) as $r ) {
			$addresses[] = new Address( 'US', $state, $r[0] );
		}
		foreach ( array_slice( $payload['zip4'] ?? array(), 0, $sample ) as $r ) {
			$addresses[] = new Address( 'US', $state, $r[0] . $r[1] );
		}
		$mismatches = array();
		foreach ( $addresses as $a ) {
			$x = $ref->resolve( $a, $date, $rules['jurisdiction'] );
			$y = $local->resolve( $a, $date, $rules['jurisdiction'] );
			if ( $x !== $y ) {
				$mismatches[] = "{$a->line1} {$a->zip5}{$a->plus4}: package " . wp_json_encode( $x ) . ' vs store ' . wp_json_encode( $y );
			}
		}
		return array( count( $addresses ), $mismatches );
	}

	/**
	 * Builds a real WooCommerce cart for an address in a state whose data the store keeps, runs
	 * calculate_totals() with every outbound HTTP request blocked and
	 * counted, then empties the cart.
	 *
	 * @return array{0:int,1:string}
	 */
	private function cart_without_network(): array {
		$states = MannMade_Tax_Places::us_states();
		if ( ! $states || ! MannMade_Tax_Woo::enabled() ) {
			return array( 0, 'skipped (not enabled or no state\'s data kept)' );
		}
		$calls = 0;
		$block = static function ( $pre, $args, $url ) use ( &$calls ) {
			$calls++;
			WP_CLI::log( '           blocked HTTP during cart calculation: ' . $url );
			return new WP_Error( 'mannmade_tax_selftest', 'blocked' );
		};
		$ids = wc_get_products( array( 'status' => 'publish', 'type' => 'simple', 'limit' => 3, 'return' => 'ids', 'tax_status' => 'taxable' ) );
		if ( ! $ids ) {
			return array( 0, 'skipped (no taxable products)' );
		}
		wc_load_cart();
		WC()->customer->set_billing_location( 'US', $states[0], WC()->countries->get_base_postcode(), WC()->countries->get_base_city() );
		WC()->customer->set_shipping_location( 'US', $states[0], WC()->countries->get_base_postcode(), WC()->countries->get_base_city() );
		WC()->cart->empty_cart();
		foreach ( $ids as $id ) {
			WC()->cart->add_to_cart( $id, 1 );
		}
		add_filter( 'pre_http_request', $block, 1, 3 );
		WC()->cart->calculate_totals();
		remove_filter( 'pre_http_request', $block, 1 );
		$detail = sprintf( '%d items to %s, tax %s', count( $ids ), $states[0], html_entity_decode( wp_strip_all_tags( wc_price( WC()->cart->get_total_tax() ) ) ) );
		WC()->cart->empty_cart();
		return array( $calls, $detail );
	}
}
