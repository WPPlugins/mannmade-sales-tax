<?php
/**
 * The threshold monitor: the merchant's sales into each state against its
 * economic-nexus threshold, where they may owe the state a return. For
 * information only: it changes nothing about where tax is charged
 * (MannMade_Tax_Places), and registering and filing are the merchant's business.
 *
 * The monitor runs daily in the background and writes a snapshot; the admin
 * page only reads the snapshot (AGENTS.md: render never computes).
 *
 * @package MannMade\SalesTax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own ledger and rules tables, which no WordPress API reads; the result is kept as a daily snapshot.

class MannMade_Tax_Nexus { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	const HOOK          = 'mannmade_sales_tax_nexus_monitor';
	const SNAPSHOT_KEY  = 'mannmade_sales_tax_nexus_snapshot';
	const APPROACHING   = 0.8;

	/** Hooks the nexus monitor job and its daily schedule. */
	public static function init(): void {
		add_action( self::HOOK, array( __CLASS__, 'monitor' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'ensure_schedule' ) );
	}

	/** Schedules the monitor daily from tomorrow 03:30 if it isn't scheduled yet. */
	public static function ensure_schedule(): void {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::HOOK, array(), MannMade_Tax_Packages::GROUP ) ) {
			as_schedule_recurring_action( strtotime( 'tomorrow 03:30' ), DAY_IN_SECONDS, self::HOOK, array(), MannMade_Tax_Packages::GROUP );
		}
	}

	/** @return array{computed_at:string,states:array<string,array>} */
	public static function snapshot(): array {
		return (array) MannMade_Tax_Options::get( self::SNAPSHOT_KEY, array( 'computed_at' => '', 'states' => array() ) );
	}

	/**
	 * Daily: sales and transaction counts per state against each state's
	 * economic-nexus threshold, from the ledger (which records every US
	 * order, taxed or not, for exactly this purpose).
	 */
	public static function monitor(): array {
		global $wpdb;
		$rules = self::rules_today();
		$t     = MannMade_Tax_Install::table( 'transactions' );
		$year  = (int) gmdate( 'Y' );

		// One grouped, indexed query per window: [state => [sales, txns, marketplace sales and txns, sales and txns to exempt customers]].
		$window = static function ( string $from, string $to ) use ( $wpdb, $t ): array {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is the table name from MannMade_Tax_Install::table(); values are placeholders.
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT state,
					SUM(CASE WHEN status <> 'marketplace' AND status <> 'voided' THEN sales ELSE 0 END) AS sales,
					SUM(CASE WHEN status <> 'marketplace' AND status <> 'voided' AND refund_id = 0 THEN 1 ELSE 0 END) AS txns,
					SUM(CASE WHEN status = 'marketplace' THEN sales ELSE 0 END) AS mp_sales,
					SUM(CASE WHEN status = 'marketplace' AND refund_id = 0 THEN 1 ELSE 0 END) AS mp_txns,
					SUM(CASE WHEN status <> 'voided' AND exemption_id > 0 THEN sales ELSE 0 END) AS ex_sales,
					SUM(CASE WHEN status <> 'voided' AND exemption_id > 0 AND refund_id = 0 THEN 1 ELSE 0 END) AS ex_txns
				FROM $t WHERE txn_date BETWEEN %s AND %s GROUP BY state",
				$from,
				$to
			) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out = array();
			foreach ( $rows as $r ) {
				$out[ $r->state ] = array( (float) $r->sales, (int) $r->txns, (float) $r->mp_sales, (int) $r->mp_txns, (float) $r->ex_sales, (int) $r->ex_txns );
			}
			return $out;
		};
		$windows = array(
			'current_year'  => $window( "$year-01-01", "$year-12-31" ),
			'previous_year' => $window( ( $year - 1 ) . '-01-01', ( $year - 1 ) . '-12-31' ),
			'trailing_12m'  => $window( gmdate( 'Y-m-d', strtotime( '-12 months' ) ), gmdate( 'Y-m-d' ) ),
		);

		$states = array();
		foreach ( $rules as $state => $rule ) {
			// Calendar-year states look at this year and last; the rest
			// (trailing 12 months, previous four quarters) at the last 12 months.
			$candidates = $rule['period'] === 'calendar_year'
				? array( 'current_year', 'previous_year' )
				: array( 'trailing_12m' );
			$best = null;
			foreach ( $candidates as $w ) {
				$v     = $windows[ $w ][ $state ] ?? array( 0.0, 0, 0.0, 0, 0.0, 0 );
				$sales = $v[0] + ( $rule['incl_marketplace'] ? $v[2] : 0 ) - ( $rule['incl_exempt'] ? 0 : $v[4] );
				$txns  = $v[1] + ( $rule['incl_marketplace'] ? $v[3] : 0 ) - ( $rule['incl_exempt'] ? 0 : $v[5] );
				$parts = array();
				if ( $rule['sales'] ) {
					$parts[] = $sales / $rule['sales'];
				}
				if ( $rule['transactions'] ) {
					$parts[] = $txns / $rule['transactions'];
				}
				// "or" states: either test triggers nexus; "and" states (CT, NY): both must.
				$ratio = $parts ? ( $rule['combine'] === 'and' ? min( $parts ) : max( $parts ) ) : 0;
				if ( $best === null || $ratio > $best['ratio'] ) {
					$best = array( 'window' => $w, 'sales' => round( $sales, 2 ), 'transactions' => $txns, 'ratio' => round( $ratio, 4 ) );
				}
			}
			$best['status']    = $best['ratio'] >= 1 ? 'over' : ( $best['ratio'] >= self::APPROACHING ? 'approaching' : 'under' );
			$best['threshold'] = array( 'sales' => $rule['sales'], 'transactions' => $rule['transactions'], 'combine' => $rule['combine'], 'period' => $rule['period'], 'source' => $rule['source'] );
			$states[ $state ]  = $best;
		}
		$snapshot = array( 'computed_at' => gmdate( 'c' ), 'states' => $states );
		MannMade_Tax_Options::set( self::SNAPSHOT_KEY, $snapshot );
		return $snapshot;
	}

	/** States whose threshold is crossed. */
	public static function alerts(): array {
		$out = array();
		foreach ( self::snapshot()['states'] ?? array() as $state => $s ) {
			if ( ( $s['status'] ?? '' ) === 'over' ) {
				$out[] = $state;
			}
		}
		return $out;
	}

	/** @return array<string,array{sales:?float,transactions:?int,combine:string,period:string,incl_marketplace:bool,incl_exempt:bool,source:string}> */
	private static function rules_today(): array {
		global $wpdb;
		$ver = MannMade_Tax_Store::active_versions()[ MannMade_Tax_Store::GLOBAL_KEY ] ?? '';
		if ( $ver === '' ) {
			return array();
		}
		$today = gmdate( 'Y-m-d' );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		$rows  = $wpdb->get_results( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			'SELECT state, sales, transactions, combine, period, incl_marketplace, incl_exempt, source FROM ' . MannMade_Tax_Install::table( 'nexus_rules' )
			. ' WHERE ver = %s AND (date_from IS NULL OR date_from <= %s) AND (date_to IS NULL OR date_to >= %s)',
			$ver,
			$today,
			$today
		) );
		$out = array();
		foreach ( $rows as $r ) {
			$out[ $r->state ] = array(
				'sales'            => $r->sales === null ? null : (float) $r->sales,
				'transactions'     => $r->transactions === null ? null : (int) $r->transactions,
				'combine'          => $r->combine,
				'period'           => $r->period,
				'incl_marketplace' => (bool) $r->incl_marketplace,
				'incl_exempt'      => (bool) $r->incl_exempt,
				'source'           => $r->source,
			);
		}
		return $out;
	}
}
