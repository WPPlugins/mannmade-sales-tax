<?php
/**
 * The transaction ledger (handoff §5.2 "commit and adjust").
 *
 * Every US order is recorded once it's paid, taxed or not: the nexus monitor
 * needs all sales into a state, not only taxed ones. Elsewhere an order is
 * recorded when mannmade-sales-tax decided its tax (MannMade_Tax_Woo::decides()); those
 * rows leave `state` empty, so a province code never counts toward a US
 * state's threshold, and carry the place in `region`. The tax recorded is what
 * the order actually charged, read from its tax lines and mapped back to
 * jurisdictions; the engine's own result is kept alongside for checking.
 *
 *   paid         → committed  (or 'marketplace' when a facilitator collected)
 *   edited after → adjusted
 *   refund       → a negative row dated in the refund's own period
 *   cancelled    → voided
 *
 * Orders that local data could only place at ZIP level are queued for an
 * after-order geocode recheck. A difference is flagged and noted on the
 * order; the amount charged is never changed automatically.
 *
 * @package MannMade\SalesTax
 */

use MannMade\SalesTax\Engine\Address;
use MannMade\SalesTax\Engine\Calculator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own ledger tables, which no WordPress API reads or writes.

class MannMade_Tax_Ledger { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	const HOOK_RECHECK = 'mannmade_sales_tax_recheck';
	/** Setting: the merchant agreed to send ZIP-only orders' addresses to the tax data server for a second look. Off by default. */
	const RECHECK_KEY  = 'mannmade_sales_tax_recheck_addresses';
	const RECHECK_FLAGS = array( 'ambiguous_zip', 'unresolved' );

	/** Hooks the order events that commit, adjust, void and refund ledger rows, and the after-order recheck. */
	public static function init(): void {
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'commit' ) );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'commit' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'commit' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'void' ) );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'refund' ), 10, 2 );
		add_action( 'woocommerce_order_after_calculate_totals', array( __CLASS__, 'adjust' ), 20, 2 );
		add_action( self::HOOK_RECHECK, array( __CLASS__, 'recheck' ) );
	}

	/**
	 * Was this order sold through a marketplace that collects tax itself?
	 * Suite-wide registry first, then the filter for anything else.
	 */
	public static function is_marketplace( WC_Order $order ): bool {
		$source = class_exists( 'MMI_Marketplace_Order_Sources' ) ? MMI_Marketplace_Order_Sources::get_source_for_order( $order ) : null;
		return (bool) apply_filters( 'mannmade_sales_tax_is_marketplace_order', ! empty( $source ), $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- prefixed mannmade_sales_tax_, the plugin's slug.
	}

	/** Decimal places amounts are kept with: the store's, where its currency has three (the Omani rial), else two. */
	public static function places(): int {
		return max( 2, min( 4, wc_get_price_decimals() ) );
	}

	/**
	 * Whether ZIP-only orders get the after-order address check. On the tax server's
	 * own site the address never leaves it; anywhere else it is sent to the tax data
	 * server, so it waits for the merchant's yes.
	 */
	public static function rechecks_on(): bool {
		return MannMade_Tax_Packages::is_self_hosted() || (bool) MannMade_Tax_Options::get( self::RECHECK_KEY, false );
	}

	/** @param int|WC_Order $order */
	public static function commit( $order ): void {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order );
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund || self::find( $order->get_id(), 0 ) ) {
			return;
		}
		$row = self::build( $order );
		if ( $row ) {
			self::save( $row, 0 );
			if ( self::rechecks_on() && array_intersect( self::RECHECK_FLAGS, explode( ',', $row['flags'] ) ) && function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( self::HOOK_RECHECK, array( $order->get_id() ), MannMade_Tax_Packages::GROUP );
			}
		}
	}

	/** Admin edited a recorded order and recalculated: record the new numbers. */
	public static function adjust( $and_taxes, $order ): void {
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return;
		}
		$existing = self::find( $order->get_id(), 0 );
		if ( ! $existing || $existing->status === 'voided' ) {
			return;
		}
		$row = self::build( $order );
		if ( $row && ( (float) $row['total_tax'] !== (float) $existing->total_tax || (float) $row['sales'] !== (float) $existing->sales ) ) {
			$row['status'] = $existing->status === 'marketplace' ? 'marketplace' : 'adjusted';
			self::save( $row, (int) $existing->id );
		}
	}

	/** Order cancelled: marks its sale row voided. */
	public static function void( $order_id ): void {
		global $wpdb;
		$wpdb->update( MannMade_Tax_Install::table( 'transactions' ), array( 'status' => 'voided', 'updated_at' => current_time( 'mysql', true ) ), array( 'order_id' => (int) $order_id, 'refund_id' => 0 ) );
	}

	/** Records a refund as its own negative row, once, for an order already in the ledger. */
	public static function refund( $order_id, $refund_id ): void {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order instanceof WC_Order || ! $refund instanceof WC_Order_Refund || ! self::find( (int) $order_id, 0 ) || self::find( (int) $order_id, (int) $refund_id ) ) {
			return;
		}
		$row = self::build( $order, $refund );
		if ( $row ) {
			self::save( $row, 0 );
		}
	}

	/**
	 * Ledger row for an order (or one of its refunds), null when mannmade-sales-tax
	 * neither decides its tax nor needs it for the US nexus monitor.
	 *
	 * @return array|null columns + 'jurisdictions' => [[id, name, type, rate, taxable, tax], …]
	 */
	private static function build( WC_Order $order, ?WC_Order_Refund $refund = null ): ?array {
		$to = MannMade_Tax_Woo::order_destination( $order, true );
		if ( ! $to || ( $to->country !== 'US' && ! MannMade_Tax_Woo::decides( $to ) ) ) {
			return null;
		}
		$us     = $to->country === 'US';
		$places = self::places();
		$source = $refund ?: $order;
		// Before tax, with delivery and fees. A refund can be an amount alone, with no lines to add up.
		$sales  = $refund
			? abs( (float) $refund->get_total() ) - abs( (float) $refund->get_total_tax() )
			: (float) $order->get_subtotal() - (float) $order->get_discount_total() + (float) $order->get_shipping_total() + (float) $order->get_total_fees();
		$status = self::is_marketplace( $order ) ? 'marketplace' : 'committed';

		// What the order actually charged, per jurisdiction (by our rate rows).
		$by_rate = array_flip( array_map( 'intval', (array) MannMade_Tax_Options::get( MannMade_Tax_Woo::RATE_IDS_KEY, array() ) ) );
		$charged = array();
		foreach ( $source->get_items( 'tax' ) as $tax_item ) {
			$jid             = $by_rate[ (int) $tax_item->get_rate_id() ] ?? 'woo-rate-' . $tax_item->get_rate_id();
			$charged[ $jid ] = ( $charged[ $jid ] ?? 0 ) + (float) $tax_item->get_tax_total() + (float) $tax_item->get_shipping_tax_total();
		}
		$charged = Calculator::spread( $charged, round( array_sum( $charged ), $places ), $places ); // cents that add up to the tax charged

		// The engine's view of the same order, kept for verification.
		$engine = null;
		if ( $status === 'committed' && ! $refund && MannMade_Tax_Woo::enabled() ) {
			$req           = MannMade_Tax_Woo::with_fees( MannMade_Tax_Woo::order_request( $order, $to ), MannMade_Tax_Woo::order_fees( $order ) );
			$req->shipping = (float) $order->get_shipping_total();
			$engine        = MannMade_Tax_Woo::calculator()->calculate( $req );
		}

		// The certificate that freed the order from tax; a refund has its order's.
		$exemption = 0;
		if ( $refund ) {
			$exemption = (int) ( self::find( $order->get_id(), 0 )->exemption_id ?? 0 );
		} elseif ( ( $engine['reason'] ?? '' ) === 'exempt' ) {
			$exemption = (int) ( MannMade_Tax_Exemptions::order( $order, $to )->id ?? 0 );
		}

		$jurisdictions = array();
		$meta          = MannMade_Tax_Woo::store()->jurisdictions( array_keys( $charged ) );
		foreach ( $charged as $jid => $tax ) {
			$e               = $engine['jurisdictions'][ $jid ] ?? array();
			$jurisdictions[] = array(
				'jurisdiction_id' => $jid,
				'name'            => $meta[ $jid ]['name'] ?? $jid,
				'type'            => $meta[ $jid ]['type'] ?? '',
				'rate'            => (float) ( $e['rate'] ?? 0 ),
				'taxable'         => round( (float) ( $e['taxable'] ?? 0 ), $places ),
				'tax'             => $tax,
			);
		}

		$created = $source->get_date_created();
		$state_j = $engine ? reset( $engine['jurisdictions'] ) : null; // the state-level jurisdiction comes first
		return array(
			'order_id'      => $order->get_id(),
			'refund_id'     => $refund ? $refund->get_id() : 0,
			'status'        => $status,
			'state'         => $us ? $to->state : '',
			'region'        => $us || ! preg_match( '/^[A-Z0-9]{1,3}$/', $to->state ) ? $to->region() : $to->country . '-' . $to->state,
			'postcode'      => substr( $to->zip5, 0, 10 ),
			'txn_date'      => $created ? $created->date( 'Y-m-d' ) : current_time( 'Y-m-d' ),
			'currency'      => $order->get_currency(),
			'sales'         => round( $refund ? -abs( $sales ) : $sales, $places ),
			'taxable'       => round( (float) ( $state_j['taxable'] ?? 0 ), $places ),
			'total_tax'     => round( $refund ? -abs( (float) $refund->get_total_tax() ) : (float) $order->get_total_tax(), $places ),
			'data_version'  => (string) ( $engine['data_version'] ?? MannMade_Tax_Woo::store()->version( $to->region() ) ),
			'resolution'    => (string) ( $engine['precision'] ?? '' ),
			'flags'         => implode( ',', (array) ( $engine['flags'] ?? array() ) ),
			'exemption_id'  => $exemption,
			'detail'        => wp_json_encode( array(
				'engine_total' => $engine['total_tax'] ?? null,
				'reason'       => $engine['reason'] ?? null,
				'sourced_at'   => $engine['sourced_at'] ?? null,
			) ),
			'jurisdictions' => $jurisdictions,
		);
	}

	/** Inserts the row (or overwrites $existing_id) and rewrites its per-jurisdiction rows. */
	private static function save( array $row, int $existing_id ): void {
		global $wpdb;
		$now           = current_time( 'mysql', true );
		$jurisdictions = $row['jurisdictions'];
		unset( $row['jurisdictions'] );
		$row['updated_at'] = $now;
		if ( $existing_id ) {
			$wpdb->update( MannMade_Tax_Install::table( 'transactions' ), $row, array( 'id' => $existing_id ) );
			$wpdb->delete( MannMade_Tax_Install::table( 'transaction_jurisdictions' ), array( 'transaction_id' => $existing_id ) );
			$id = $existing_id;
		} else {
			$row['created_at'] = $now;
			$wpdb->insert( MannMade_Tax_Install::table( 'transactions' ), $row );
			$id = (int) $wpdb->insert_id;
		}
		foreach ( $jurisdictions as $j ) {
			$wpdb->insert( MannMade_Tax_Install::table( 'transaction_jurisdictions' ), $j + array( 'transaction_id' => $id ) );
		}
	}

	/** The ledger row for an order's sale (refund_id 0) or one of its refunds, or null. */
	public static function find( int $order_id, int $refund_id ): ?object {
		global $wpdb;
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		return $wpdb->get_row( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			'SELECT * FROM ' . MannMade_Tax_Install::table( 'transactions' ) . ' WHERE order_id = %d AND refund_id = %d',
			$order_id,
			$refund_id
		) ) ?: null;
	}

	/**
	 * After-order: geocode an address local data could only place by ZIP,
	 * cache the answer, and compare. Runs in Action Scheduler, never at checkout.
	 */
	public static function recheck( $order_id ): void {
		global $wpdb;
		if ( ! self::rechecks_on() ) {
			return; // switched off after the order was queued
		}
		$order = wc_get_order( $order_id );
		$txn   = self::find( (int) $order_id, 0 );
		if ( ! $order instanceof WC_Order || ! $txn ) {
			return;
		}
		$to    = MannMade_Tax_Woo::order_destination( $order, true );
		$match = $to ? MannMade_Tax_Geocoder::lookup( $to ) : null;
		if ( ! $match ) {
			return;
		}
		$wpdb->replace( MannMade_Tax_Install::table( 'geocode_cache' ), array(
			'addr_key'     => $to->key(),
			'state'        => $to->state,
			'ids'          => implode( ',', $match['ids'] ),
			'boundary_ver' => $match['version'],
			'created_at'   => current_time( 'mysql', true ),
		) );
		$req           = MannMade_Tax_Woo::with_fees( MannMade_Tax_Woo::order_request( $order, $to ), MannMade_Tax_Woo::order_fees( $order ) );
		$req->shipping = (float) $order->get_shipping_total();
		$calc          = new Calculator( new MannMade_Tax_Store(), MannMade_Tax_Places::seller() );
		$result        = $calc->calculate( $req );
		$diff          = round( $result['total_tax'] - (float) $txn->total_tax, 2 );
		$flags         = array_diff( explode( ',', $txn->flags ), self::RECHECK_FLAGS );
		$flags[]       = abs( $diff ) >= 0.01 ? 'recheck_differs' : 'recheck_ok';
		$wpdb->update( MannMade_Tax_Install::table( 'transactions' ), array( 'flags' => implode( ',', array_filter( $flags ) ), 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $txn->id ) );
		if ( abs( $diff ) >= 0.01 ) {
			$order->add_order_note( sprintf(
				/* translators: 1: matched address, 2: signed amount */
				__( 'Sales tax check: the address geocodes to %1$s, where tax would be %2$s different from what was charged. Nothing was changed; review the order if needed.', 'mannmade-sales-tax' ),
				$match['matched'],
				wc_price( $diff )
			) );
		}
	}
}
