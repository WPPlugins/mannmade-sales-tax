<?php
/**
 * The plugin's DataSource: indexed reads over the local package tables,
 * active package versions only. Checkout recalculates totals many times per
 * request (fragments, Store API, mini-cart), so every lookup is memoized for
 * the request and none touches the network.
 *
 * Must answer exactly as ArrayDataSource does for the same package; the
 * selftest checks that.
 *
 * @package MannMade\SalesTax
 */

use MannMade\SalesTax\Engine\Address;
use MannMade\SalesTax\Engine\ArrayDataSource;
use MannMade\SalesTax\Engine\DataSource;
use MannMade\SalesTax\Engine\StreetParser;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own tax data tables, which no WordPress API reads; lookups are memoized per request.

class MannMade_Tax_Store implements DataSource { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	const ACTIVE_KEY = 'mannmade_sales_tax_active';
	const GLOBAL_KEY = '_global';
	const TAXED_AS   = 'mannmade_sales_tax_taxed_as';
	const MAX_ROWS   = 500;
	/** {package: the one scheme its data is right for}, from the packages' headers. */
	const SCHEME_ONLY = 'mannmade_sales_tax_scheme_only';

	/** @var array<string,string> state => active version */
	private $active;
	/** @var array<string,mixed> request memo */
	private $memo = array();

	/** Reads the active package versions once for the request. */
	public function __construct() {
		$this->active = (array) MannMade_Tax_Options::get( self::ACTIVE_KEY, array() );
	}

	/** @return array<string,string> state (or '_global') => version */
	public static function active_versions(): array {
		return (array) MannMade_Tax_Options::get( self::ACTIVE_KEY, array() );
	}

	/**
	 * The country whose tax is charged in $country: Monaco is taxed as France
	 * and the Isle of Man as the UK, though a store lists them apart. From the
	 * global package; any other country is taxed as itself.
	 */
	public static function taxed_as( string $country ): string {
		return (string) ( ( (array) MannMade_Tax_Options::get( self::TAXED_AS, array() ) )[ $country ] ?? $country );
	}

	/**
	 * The one scheme a country's data is right for ('' when it is right for
	 * any sale there): India's covers digital services sold from abroad and
	 * nothing a shop there sells (MannMade_Tax_Places::serves()).
	 */
	public static function scheme_only( string $package ): string {
		return (string) ( ( (array) MannMade_Tax_Options::get( self::SCHEME_ONLY, array() ) )[ $package ] ?? '' );
	}

	/** @return string[] The countries taxed as one of $countries. */
	public static function also_taxed_as( array $countries ): array {
		return array_keys( array_intersect( (array) MannMade_Tax_Options::get( self::TAXED_AS, array() ), $countries ) );
	}

	/** DataSource::cached_geocode() from the geocode cache, valid only for the region's current boundary version. */
	public function cached_geocode( Address $address, string $date ): ?array {
		global $wpdb;
		$ver = $this->version( $address->region() );
		if ( $ver === '' ) {
			return null;
		}
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		$row = $wpdb->get_row( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			'SELECT ids FROM ' . MannMade_Tax_Install::table( 'geocode_cache' ) . ' WHERE addr_key = %s AND boundary_ver = %s',
			$address->key(),
			$ver
		) );
		return $row ? explode( ',', $row->ids ) : null;
	}

	/** DataSource::by_address_range(): the best address record (ArrayDataSource::match_rank()) whose street, number range and dates match one of the line's parses. */
	public function by_address_range( Address $address, string $date ): ?array {
		global $wpdb;
		$ver = $this->version( $address->region() );
		if ( $ver === '' ) {
			return null;
		}
		foreach ( StreetParser::candidates( $address->line1 ) as $s ) { // audit-ok: candidates() returns at most four parses, so at most four queries
			$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
				'SELECT predir, suffix, postdir, lo, hi, parity, set_idx, date_from, date_to FROM ' . MannMade_Tax_Install::table( 'address' )
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
				. ' WHERE state = %s AND ver = %s AND zip5 = %s AND name = %s AND prefix = %s LIMIT ' . self::MAX_ROWS,
				$address->state,
				$ver,
				$address->zip5,
				$s['name'],
				$s['prefix']
			) );
			$best = null;
			$rank = null;
			foreach ( $rows as $r ) {
				if ( ArrayDataSource::street_matches( $s, $r->predir, $s['name'], $r->suffix, $r->postdir )
					&& ArrayDataSource::number_in_range( $s['number'], (int) $r->lo, (int) $r->hi, $r->parity )
					&& ArrayDataSource::in_effect( (string) $r->date_from, (string) $r->date_to, $date ) ) {
					$k = ArrayDataSource::match_rank( $s, (string) $r->predir, (string) $r->suffix, (string) $r->postdir, (int) $r->lo, (int) $r->hi, (int) $r->set_idx );
					if ( $rank === null || ( $k <=> $rank ) < 0 ) {
						$best = (int) $r->set_idx;
						$rank = $k;
					}
				}
			}
			if ( $best !== null ) {
				return $this->set( $this->key( $address->region() ), $best );
			}
		}
		return null;
	}

	/** DataSource::by_zip4() from the zip4 table (active version, in effect on $date). */
	public function by_zip4( string $region, string $zip5, string $plus4, string $date ): ?array {
		global $wpdb;
		$state = self::us_state( $region );
		$ver   = $this->version( $region );
		if ( $ver === '' ) {
			return null;
		}
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			'SELECT set_idx, date_from, date_to FROM ' . MannMade_Tax_Install::table( 'zip4' )
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			. ' WHERE state = %s AND ver = %s AND zip5 = %s AND lo <= %s AND hi >= %s ORDER BY hi - lo, row_id LIMIT ' . self::MAX_ROWS, // the narrowest range, as ArrayDataSource picks it
			$state,
			$ver,
			$zip5,
			$plus4,
			$plus4
		) );
		foreach ( $rows as $r ) {
			if ( ArrayDataSource::in_effect( (string) $r->date_from, (string) $r->date_to, $date ) ) {
				return $this->set( $this->key( $region ), (int) $r->set_idx );
			}
		}
		return null;
	}

	/** DataSource::by_zip5() from the zip5 table, weights summed per set, memoized. */
	public function by_zip5( string $region, string $zip5, string $date ): array {
		global $wpdb;
		$state = self::us_state( $region );
		$memo  = "zip5|$state|$zip5|$date";
		if ( isset( $this->memo[ $memo ] ) ) {
			return $this->memo[ $memo ];
		}
		$ver = $this->version( $region );
		if ( $ver === '' ) {
			return array();
		}
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		$rows    = $wpdb->get_results( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			'SELECT set_idx, weight, date_from, date_to FROM ' . MannMade_Tax_Install::table( 'zip5' )
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			. ' WHERE state = %s AND ver = %s AND zip5 = %s LIMIT ' . self::MAX_ROWS,
			$state,
			$ver,
			$zip5
		) );
		$weights = array();
		foreach ( $rows as $r ) {
			if ( ArrayDataSource::in_effect( (string) $r->date_from, (string) $r->date_to, $date ) ) {
				$weights[ (int) $r->set_idx ] = ( $weights[ (int) $r->set_idx ] ?? 0 ) + (int) $r->weight;
			}
		}
		arsort( $weights );
		$out = array();
		foreach ( $weights as $idx => $w ) {
			$out[] = array( 'ids' => $this->set( $this->key( $region ), $idx ), 'weight' => $w );
		}
		return $this->memo[ $memo ] = $out;
	}

	/** DataSource::by_region() from the regions table, memoized; null before schema 1.1.0. */
	public function by_region( string $region, string $subdivision, string $postcode, string $date ): ?array {
		global $wpdb;
		$key  = $this->key( $region );
		$ver  = $this->active[ $key ] ?? '';
		$memo = "region|$key|$subdivision|$postcode|$date";
		if ( $ver === '' || ! self::ready() ) {
			return null;
		}
		if ( array_key_exists( $memo, $this->memo ) ) {
			return $this->memo[ $memo ];
		}
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		$rows  = $wpdb->get_results( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			'SELECT subdivision, postcode, set_idx, date_from, date_to FROM ' . MannMade_Tax_Install::table( 'regions' )
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			. " WHERE state = %s AND ver = %s AND subdivision IN ('', %s) AND %s LIKE CONCAT(postcode, '%%') LIMIT " . self::MAX_ROWS,
			$key,
			$ver,
			$subdivision,
			$postcode
		) );
		$best  = null;
		$score = -1;
		foreach ( $rows as $r ) {
			$rank = ( $r->subdivision !== '' ? 1000 : 0 ) + strlen( $r->postcode );
			if ( $rank > $score && ArrayDataSource::in_effect( (string) $r->date_from, (string) $r->date_to, $date ) ) {
				$best  = $r;
				$score = $rank;
			}
		}
		return $this->memo[ $memo ] = $best ? $this->set( $key, (int) $best->set_idx ) : null;
	}

	/** DataSource::jurisdictions(), active versions only, with the country/state WooCommerce files each rate under. */
	public function jurisdictions( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			'SELECT state, ver, id, type, code, name, coverage, region FROM ' . MannMade_Tax_Install::table( 'jurisdictions' )
			. ' WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ')',
			$ids
		) );
		$out = array();
		foreach ( $rows as $r ) {
			if ( ( $this->active[ $r->state ] ?? '' ) === $r->ver ) {
				// country/state: where WooCommerce files the jurisdiction's rate row
				// (US + WI; DE + ''; CA + BC for a provincial tax).
				$us            = strpos( $r->state, 'US-' ) === 0;
				$out[ $r->id ] = array(
					'id'       => $r->id,
					'country'  => $us ? 'US' : substr( $r->state, 0, 2 ),
					'state'    => $us ? self::us_state( $r->state ) : (string) substr( $r->region, 3 ),
					'type'     => $r->type,
					'code'     => $r->code,
					'name'     => $r->name,
					'coverage' => $r->coverage,
				);
				if ( $r->region !== '' ) {
					$out[ $r->id ]['region'] = $r->region;
				}
			}
		}
		return $out;
	}

	/** DataSource::rates() from the rates table (active versions, in effect on $date), memoized. */
	public function rates( array $ids, string $date, bool $remote = false ): array {
		global $wpdb;
		$ids  = array_values( array_unique( array_filter( $ids ) ) );
		$memo = 'rates|' . implode( ',', $ids ) . "|$date|" . (int) $remote;
		if ( isset( $this->memo[ $memo ] ) ) {
			return $this->memo[ $memo ];
		}
		if ( ! $ids ) {
			return array();
		}
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			'SELECT state, ver, jurisdiction_id, rate, remote_rate, date_from, date_to FROM ' . MannMade_Tax_Install::table( 'rates' )
			. ' WHERE jurisdiction_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ')',
			$ids
		) );
		$out = array();
		foreach ( $rows as $r ) {
			if ( ( $this->active[ $r->state ] ?? '' ) === $r->ver && ArrayDataSource::in_effect( (string) $r->date_from, (string) $r->date_to, $date ) ) {
				$out[ $r->jurisdiction_id ] = (float) ( $remote ? $r->remote_rate ?? $r->rate : $r->rate );
			}
		}
		return $this->memo[ $memo ] = $out;
	}

	/** DataSource::taxability() from the taxability table for the region's active version. */
	public function taxability( string $region, array $codes, string $date ): array {
		global $wpdb;
		$state = $this->key( $region );
		$ver   = $this->active[ $state ] ?? '';
		if ( $ver === '' || ! $codes ) {
			return array();
		}
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			'SELECT code, applies, jurisdiction_id, treatment, rate, price, who, date_from, date_to FROM ' . MannMade_Tax_Install::table( 'taxability' )
			. ' WHERE state = %s AND ver = %s AND code IN (' . implode( ',', array_fill( 0, count( $codes ), '%s' ) ) . ')',
			array_merge( array( $state, $ver ), array_values( $codes ) )
		) );
		$out = array();
		foreach ( $rows as $r ) {
			if ( ArrayDataSource::in_effect( (string) $r->date_from, (string) $r->date_to, $date ) ) {
				$out[] = array(
					'code'         => $r->code,
					'applies'      => $r->applies,
					'jurisdiction' => $r->jurisdiction_id,
					'treatment'    => $r->treatment,
					'rate'         => $r->rate === null ? null : (float) $r->rate,
					'price'        => (float) $r->price,
					'who'          => (string) $r->who,
				);
			}
		}
		return $out;
	}

	/** Whether any of a region's rules on $date looks at the price of one unit. */
	public function price_limited( string $region, string $date ): bool {
		global $wpdb;
		$state = $this->key( $region );
		$ver   = $this->active[ $state ] ?? '';
		$memo  = "priced|$state|$date";
		if ( ! isset( $this->memo[ $memo ] ) ) {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			$this->memo[ $memo ] = $ver !== '' && (bool) $wpdb->get_var( $wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
				'SELECT 1 FROM ' . MannMade_Tax_Install::table( 'taxability' ) . ' WHERE state = %s AND ver = %s AND price IS NOT NULL AND (date_from IS NULL OR date_from <= %s) AND (date_to IS NULL OR date_to >= %s) LIMIT 1',
				$state,
				$ver,
				$date,
				$date
			) );
		}
		return $this->memo[ $memo ];
	}

	/**
	 * The codes with a rule for business buyers on $date, for every region
	 * at once: the block checkout asks on each request, so the answer is kept
	 * in the object cache until a package changes.
	 *
	 * @return array<string,string[]> table key ('US-CT') => codes
	 */
	public function business_codes( string $date ): array {
		global $wpdb;
		$memo = "business|$date";
		if ( isset( $this->memo[ $memo ] ) ) {
			return $this->memo[ $memo ];
		}
		$key = 'business_' . md5( $date . wp_json_encode( $this->active ) );
		$out = wp_cache_get( $key, 'mannmade_sales_tax' );
		if ( ! is_array( $out ) ) {
			$out = array();
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
				'SELECT DISTINCT state, ver, code FROM ' . MannMade_Tax_Install::table( 'taxability' ) . " WHERE who = 'business' AND (date_from IS NULL OR date_from <= %s) AND (date_to IS NULL OR date_to >= %s)",
				$date,
				$date
			) ) as $r ) {
				if ( ( $this->active[ $r->state ] ?? '' ) === $r->ver ) {
					$out[ $r->state ][] = $r->code;
				}
			}
			wp_cache_set( $key, $out, 'mannmade_sales_tax', DAY_IN_SECONDS );
		}
		return $this->memo[ $memo ] = $out;
	}

	/** DataSource::region_rules(): the first rules row in effect on $date, memoized. */
	public function region_rules( string $region, string $date ): ?array {
		global $wpdb;
		$state = $this->key( $region );
		$ver   = $this->active[ $state ] ?? '';
		if ( $ver === '' ) {
			return null;
		}
		$memo = "rules|$state|$date";
		if ( array_key_exists( $memo, $this->memo ) ) {
			return $this->memo[ $memo ];
		}
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			'SELECT * FROM ' . MannMade_Tax_Install::table( 'rules' )
			. ' WHERE state = %s AND ver = %s',
			$state,
			$ver
		) );
		$out = null;
		foreach ( $rows as $r ) {
			if ( ArrayDataSource::in_effect( (string) $r->date_from, (string) $r->date_to, $date ) ) {
				$out = array(
					'intrastate_sourcing' => $r->intrastate_sourcing,
					'shipping'            => $r->shipping,
					'handling'            => $r->handling,
					'rounding'            => $r->rounding,
					'jurisdiction'        => $r->state_jurisdiction,
				);
				if ( isset( $r->rounding_method ) ) {
					$out += array( 'rounding_method' => $r->rounding_method, 'decimals' => (int) $r->decimals, 'b2b' => $r->b2b );
				}
				if ( (float) ( $r->single_article_cap ?? 0 ) > 0 ) {
					$out += array( 'single_article_cap' => (float) $r->single_article_cap, 'single_article_to' => (float) $r->single_article_to, 'single_article_jurisdiction' => (string) $r->single_article_jurisdiction );
				}
				break;
			}
		}
		return $this->memo[ $memo ] = $out;
	}

	/** DataSource::caps() from the caps table for the region's active version, memoized. */
	public function caps( string $region, string $date ): array {
		global $wpdb;
		$state = $this->key( $region );
		$ver   = $this->active[ $state ] ?? '';
		$memo  = "caps|$state|$date";
		if ( $ver === '' || isset( $this->memo[ $memo ] ) ) {
			return $this->memo[ $memo ] ?? array();
		}
		$out = array();
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT jurisdiction_id, basis, amount, date_from, date_to FROM ' . MannMade_Tax_Install::table( 'caps' ) . ' WHERE state = %s AND ver = %s', $state, $ver ) ) as $r ) {
			if ( ArrayDataSource::in_effect( (string) $r->date_from, (string) $r->date_to, $date ) ) {
				$out[ $r->jurisdiction_id ][ $r->basis ] = (float) $r->amount;
			}
		}
		return $this->memo[ $memo ] = $out;
	}

	/** DataSource::code_chain() over code_tree(), at most 16 levels deep. */
	public function code_chain( string $code ): array {
		$tree = $this->code_tree();
		if ( ! array_key_exists( $code, $tree['parents'] ) ) {
			$code = $tree['default'];
		}
		$chain = array();
		for ( $c = $code; $c !== null && $c !== '' && count( $chain ) < 16; $c = $tree['parents'][ $c ] ?? null ) {
			$chain[] = $c;
		}
		return $chain;
	}

	/** DataSource::schemes() from the global package, each with its admin name; empty before schema 1.1.0. */
	public function schemes(): array {
		global $wpdb;
		if ( isset( $this->memo['schemes'] ) ) {
			return $this->memo['schemes'];
		}
		$ver = $this->active[ self::GLOBAL_KEY ] ?? '';
		$out = array();
		if ( $ver !== '' && self::ready() ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT scheme, regions, supply, name, seller FROM ' . MannMade_Tax_Install::table( 'schemes' ) . " WHERE state = '' AND ver = %s", $ver ) ) as $r ) {
				// 'name' is for the admin; the engine reads regions, supply and seller.
				$out[ $r->scheme ] = array( 'regions' => array_filter( explode( ',', (string) $r->regions ) ), 'supply' => array_filter( explode( ',', $r->supply ) ), 'seller' => (string) $r->seller, 'name' => $r->name !== '' ? $r->name : $r->scheme );
			}
		}
		return $this->memo['schemes'] = $out;
	}

	/** DataSource::import_limits() */
	public function import_limits(): array {
		return MannMade_Tax_Import_Limits::all();
	}

	/** DataSource::exchange_rate() */
	public function exchange_rate( string $from, string $to ): ?float {
		return MannMade_Tax_Import_Limits::exchange_rate( $from, $to );
	}

	/** DataSource::version(): the active package version for the region's key. */
	public function version( string $region ): string {
		return (string) ( $this->active[ $this->key( $region ) ] ?? '' );
	}

	/**
	 * Key of a region's rows in the small package tables and the active map:
	 * the region ('US-WI', 'DE'), or a bare US state while a site still holds
	 * data from before schema 1.1.0 (MannMade_Tax_Install::to_regions()).
	 */
	public function key( string $region ): string {
		if ( isset( $this->active[ $region ] ) || strpos( $region, 'US-' ) !== 0 ) {
			return $region;
		}
		$bare = substr( $region, 3 );
		return isset( $this->active[ $bare ] ) ? $bare : $region;
	}

	/** The bare state the US-only tables (address, ZIP+4, ZIP) are keyed by. */
	public static function us_state( string $key ): string {
		return strpos( $key, 'US-' ) === 0 ? substr( $key, 3 ) : $key;
	}

	/** Schema 1.1.0 is in place (the regions and schemes tables exist). */
	private static function ready(): bool {
		return version_compare( (string) MannMade_Tax_Options::get( MannMade_Tax_Install::DB_VERSION_KEY, '0' ), '1.1.0', '>=' );
	}

	/** @return array{parents:array<string,?string>,names:array<string,string>,default:string} */
	public function code_tree(): array {
		global $wpdb;
		if ( isset( $this->memo['codes'] ) ) {
			return $this->memo['codes'];
		}
		$ver  = $this->active[ self::GLOBAL_KEY ] ?? '';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		$rows = $ver === '' ? array() : $wpdb->get_results( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			'SELECT code, parent, name FROM ' . MannMade_Tax_Install::table( 'codes' ) . " WHERE state = '' AND ver = %s",
			$ver
		) );
		$tree = array( 'parents' => array(), 'names' => array(), 'default' => (string) MannMade_Tax_Options::get( 'mannmade_sales_tax_default_code', '' ) );
		foreach ( $rows as $r ) {
			$tree['parents'][ $r->code ] = $r->parent;
			$tree['names'][ $r->code ]   = $r->name;
		}
		return $this->memo['codes'] = $tree;
	}

	/** The jurisdiction ids of set $idx in a package's active version, memoized. */
	private function set( string $state, int $idx ): array {
		global $wpdb;
		$key = "set|$state|$idx";
		if ( ! isset( $this->memo[ $key ] ) ) {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			$ids                = $wpdb->get_var( $wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
				'SELECT ids FROM ' . MannMade_Tax_Install::table( 'sets' ) . ' WHERE state = %s AND ver = %s AND idx = %d',
				$state,
				$this->active[ $state ] ?? '',
				$idx
			) );
			$this->memo[ $key ] = $ids ? explode( ',', $ids ) : array();
		}
		return $this->memo[ $key ];
	}
}
