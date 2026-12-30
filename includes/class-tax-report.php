<?php
/**
 * What the ledger says for a return: for a month, quarter or year, each
 * place's sales and the taxable amount and tax of every jurisdiction in it.
 * A person files; this only adds up what orders were charged.
 *
 * Refunds count in the period they were made. The ledger keeps the tax a
 * refund gave back but not the sale it belongs to, so its taxable amount is
 * worked back from the order's own share: the same part of the taxable
 * amount as of the tax. Voided orders are left out. Marketplace orders count
 * as sales but never as tax: the marketplace files that. Sales to customers
 * with an exemption certificate are part of the sales, and given apart too,
 * in total and by the certificates' reasons.
 *
 * @package MannMade\SalesTax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own ledger tables, which no WordPress API reads.

class MannMade_Tax_Report { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	/**
	 * The periods to offer, newest first: a month ('2026-11'), a quarter
	 * ('2026-Q4'), a half-year ('2026-H2') or a year ('2026').
	 *
	 * @return array<string,array<string,string>> group label => period => label
	 */
	public static function periods(): array {
		$now    = current_datetime();
		$month  = $now->modify( 'first day of this month' );
		$year   = (int) $now->format( 'Y' );
		$q      = (int) ceil( (int) $now->format( 'n' ) / 3 );
		$months = array();
		for ( $i = 0; $i < 13; $i++ ) {
			$m                              = $month->modify( "-$i months" );
			$months[ $m->format( 'Y-m' ) ] = wp_date( 'F Y', $m->getTimestamp() );
		}
		$quarters = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$n = $year * 4 + $q - 1 - $i;
			$quarters[ intdiv( $n, 4 ) . '-Q' . ( $n % 4 + 1 ) ] = sprintf( 'Q%d %d', $n % 4 + 1, intdiv( $n, 4 ) );
		}
		$halves = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$n                                                 = $year * 2 + ( $q > 2 ? 1 : 0 ) - $i;
			$halves[ intdiv( $n, 2 ) . '-H' . ( $n % 2 + 1 ) ] = sprintf( 'H%d %d', $n % 2 + 1, intdiv( $n, 2 ) );
		}
		return array(
			__( 'Months', 'mannmade-sales-tax' )   => $months,
			__( 'Quarters', 'mannmade-sales-tax' ) => $quarters,
			__( 'Half-years', 'mannmade-sales-tax' ) => $halves,
			__( 'Years', 'mannmade-sales-tax' )    => array( (string) $year => (string) $year, (string) ( $year - 1 ) => (string) ( $year - 1 ) ),
		);
	}

	/** The last finished month. */
	public static function default_period(): string {
		return current_datetime()->modify( 'first day of last month' )->format( 'Y-m' );
	}

	/**
	 * First and last day of a period, or null when it isn't one.
	 *
	 * @return array{0:string,1:string}|null
	 */
	public static function dates( string $period ): ?array {
		if ( preg_match( '/^(20\d\d)$/', $period ) ) {
			return array( "$period-01-01", "$period-12-31" );
		}
		if ( preg_match( '/^(20\d\d)-Q([1-4])$/', $period, $m ) ) {
			$first = sprintf( '%s-%02d-01', $m[1], 3 * (int) $m[2] - 2 );
			return array( $first, gmdate( 'Y-m-t', strtotime( "$first +2 months" ) ) );
		}
		if ( preg_match( '/^(20\d\d)-H([12])$/', $period, $m ) ) {
			return $m[2] === '1' ? array( "{$m[1]}-01-01", "{$m[1]}-06-30" ) : array( "{$m[1]}-07-01", "{$m[1]}-12-31" );
		}
		if ( preg_match( '/^20\d\d-(0[1-9]|1[0-2])$/', $period ) ) {
			return array( "$period-01", gmdate( 'Y-m-t', strtotime( "$period-01" ) ) );
		}
		return null;
	}

	/**
	 * Every place of a customer's address where tax was charged in the
	 * period or a customer with a certificate bought, one row per currency,
	 * and the store's home place even with neither: most states want a
	 * return that says zero.
	 *
	 * @return array<int,array{region:string,currency:string,orders:int,sales:float,marketplace:float,exempt:float,tax:float}>
	 */
	public static function places( string $from, string $to ): array {
		global $wpdb;
		$t    = MannMade_Tax_Install::table( 'transactions' );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT region, currency,
				SUM(status <> 'marketplace' AND refund_id = 0) AS orders,
				SUM(CASE WHEN status = 'marketplace' THEN 0 ELSE sales END) AS sales,
				SUM(CASE WHEN status = 'marketplace' THEN sales ELSE 0 END) AS marketplace,
				SUM(CASE WHEN exemption_id > 0 THEN sales ELSE 0 END) AS exempt,
				SUM(CASE WHEN status = 'marketplace' THEN 0 ELSE total_tax END) AS tax
			FROM $t WHERE status <> 'voided' AND txn_date BETWEEN %s AND %s GROUP BY region, currency", // phpcs:ignore WordPress.DB.PreparedSQL -- table name only.
			$from,
			$to
		) );
		$home = MannMade_Tax_Places::home();
		$out  = array();
		foreach ( $rows as $r ) {
			if ( $r->region !== $home && abs( (float) $r->tax ) < 0.005 && abs( (float) $r->exempt ) < 0.005 ) {
				continue;
			}
			$out[] = array( 'region' => $r->region, 'currency' => $r->currency, 'orders' => (int) $r->orders, 'sales' => (float) $r->sales, 'marketplace' => (float) $r->marketplace, 'exempt' => (float) $r->exempt, 'tax' => (float) $r->tax );
		}
		if ( $home !== '' && ! in_array( $home, array_column( $out, 'region' ), true ) ) {
			$out[] = array( 'region' => $home, 'currency' => get_woocommerce_currency(), 'orders' => 0, 'sales' => 0.0, 'marketplace' => 0.0, 'exempt' => 0.0, 'tax' => 0.0 );
		}
		usort( $out, static fn( $a, $b ) => array( $a['region'] !== $home, $a['region'], $a['currency'] ) <=> array( $b['region'] !== $home, $b['region'], $b['currency'] ) );
		return $out;
	}

	/**
	 * Tax per jurisdiction and rate. A rate that changed inside the period
	 * gives two rows, as a return asks for them.
	 *
	 * @return array<int,array{region:string,currency:string,jurisdiction:string,name:string,type:string,rate:float,taxable:?float,tax:float}>
	 */
	public static function jurisdictions( string $from, string $to ): array {
		global $wpdb;
		$t    = MannMade_Tax_Install::table( 'transactions' );
		$j    = MannMade_Tax_Install::table( 'transaction_jurisdictions' );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			// phpcs:disable WordPress.DB.PreparedSQL -- table names only.
			"SELECT t.region, t.currency, j.jurisdiction_id AS jurisdiction, MAX(j.name) AS name, MAX(j.type) AS type,
				CASE WHEN t.refund_id > 0 THEN COALESCE(sj.rate, 0) ELSE j.rate END AS rate,
				SUM(CASE WHEN t.refund_id = 0 THEN j.taxable WHEN sj.tax <> 0 THEN j.tax * sj.taxable / sj.tax ELSE 0 END) AS taxable,
				SUM(j.tax) AS tax
			FROM $t t JOIN $j j ON j.transaction_id = t.id
			LEFT JOIN $t s ON t.refund_id > 0 AND s.order_id = t.order_id AND s.refund_id = 0
			LEFT JOIN $j sj ON sj.transaction_id = s.id AND sj.jurisdiction_id = j.jurisdiction_id
			WHERE t.status NOT IN ('voided','marketplace') AND t.txn_date BETWEEN %s AND %s
			GROUP BY t.region, t.currency, j.jurisdiction_id, CASE WHEN t.refund_id > 0 THEN COALESCE(sj.rate, 0) ELSE j.rate END
			ORDER BY t.region, t.currency, FIELD(MAX(j.type), 'country', 'state', 'province', 'county', 'city', 'district'), name, rate",
			// phpcs:enable WordPress.DB.PreparedSQL
			$from,
			$to
		), ARRAY_A );
		return array_map( array( __CLASS__, 'jurisdiction_row' ), $rows );
	}

	/** Typed values; tax from one of WooCommerce's own rates gets that rate's name, and no taxable amount, which the ledger doesn't know. */
	private static function jurisdiction_row( array $r ): array {
		$woo = strpos( $r['jurisdiction'], 'woo-rate-' ) === 0;
		return array(
			'name'    => $woo
				/* translators: %s: name of a tax rate in WooCommerce's settings */
				? sprintf( __( 'WooCommerce rate "%s"', 'mannmade-sales-tax' ), WC_Tax::get_rate_label( (int) substr( $r['jurisdiction'], 9 ) ) )
				: $r['name'],
			'rate'    => (float) $r['rate'],
			'taxable' => $woo ? null : round( (float) $r['taxable'], MannMade_Tax_Ledger::places() ),
			'tax'     => round( (float) $r['tax'], MannMade_Tax_Ledger::places() ),
		) + $r;
	}

	/**
	 * Sales to exempt customers per place and reason, which many returns ask for line by line.
	 *
	 * @return array<int,array{region:string,currency:string,reason:string,orders:int,sales:float}>
	 */
	public static function exempt( string $from, string $to ): array {
		global $wpdb;
		$t      = MannMade_Tax_Install::table( 'transactions' );
		$e      = MannMade_Tax_Install::table( 'exemptions' );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		$rows   = (array) $wpdb->get_results( $wpdb->prepare(
			// phpcs:disable WordPress.DB.PreparedSQL -- table names only.
			"SELECT t.region, t.currency, e.reason, SUM(t.refund_id = 0) AS orders, SUM(t.sales) AS sales FROM $t t JOIN $e e ON e.id = t.exemption_id
			WHERE t.status <> 'voided' AND t.txn_date BETWEEN %s AND %s GROUP BY t.region, t.currency, e.reason ORDER BY t.region, t.currency, sales DESC",
			// phpcs:enable WordPress.DB.PreparedSQL
			$from,
			$to
		), ARRAY_A );
		$labels = MannMade_Tax_Exemptions::reasons();
		return array_map( static fn( $r ) => array( 'reason' => $labels[ $r['reason'] ] ?? $r['reason'], 'orders' => (int) $r['orders'], 'sales' => (float) $r['sales'] ) + $r, $rows );
	}

	/** A place's name; orders paid without an address have none. */
	public static function place_label( string $region ): string {
		return $region === '' ? __( 'No address on the order', 'mannmade-sales-tax' ) : MannMade_Tax_Admin::region_label( $region );
	}

	/** Sends the period's report as a CSV file and exits. */
	public static function download( string $period ): void {
		list( $from, $to ) = self::dates( $period );
		MannMade_Tax_Log::record( 'export.download', array( 'object_type' => 'tax_report', 'object_id' => $period ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="sales-tax-' . $period . '.csv"' );
		$out = fopen( 'php://output', 'wb' );
		self::write( $out, $from, $to );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output, the CSV being sent.
		exit;
	}

	/** @param resource $out One "place" line per place, then its exempt sales by reason and its jurisdictions, in one table. */
	public static function write( $out, string $from, string $to ): void {
		$put = static fn( array $row ) => fputcsv( $out, array_map( array( __CLASS__, 'cell' ), $row ), ',', '"', '' );
		$put( array( 'From', 'To', 'Place', 'Place code', 'Line', 'Jurisdiction', 'Jurisdiction code', 'Type', 'Rate %', 'Orders', 'Sales', 'Marketplace sales', 'Exempt sales', 'Taxable', 'Tax', 'Currency' ) );
		$under = array();
		foreach ( self::jurisdictions( $from, $to ) as $j ) {
			$under[ $j['region'] . $j['currency'] ][] = $j;
		}
		$exempt = array();
		foreach ( self::exempt( $from, $to ) as $e ) {
			$exempt[ $e['region'] . $e['currency'] ][] = $e;
		}
		foreach ( self::places( $from, $to ) as $p ) {
			$label = self::place_label( $p['region'] );
			$put( array( $from, $to, $label, $p['region'], 'place', '', '', '', '', $p['orders'], self::money( $p['sales'] ), self::money( $p['marketplace'] ), self::money( $p['exempt'] ), '', self::money( $p['tax'] ), $p['currency'] ) );
			foreach ( $exempt[ $p['region'] . $p['currency'] ] ?? array() as $e ) {
				$put( array( $from, $to, $label, $p['region'], 'exempt', $e['reason'], '', '', '', $e['orders'], '', '', self::money( $e['sales'] ), '', '', $e['currency'] ) );
			}
			foreach ( $under[ $p['region'] . $p['currency'] ] ?? array() as $j ) {
				$put( array( $from, $to, $label, $p['region'], 'jurisdiction', $j['name'], $j['jurisdiction'], $j['type'], $j['taxable'] === null ? '' : rtrim( rtrim( number_format( $j['rate'] * 100, 4, '.', '' ), '0' ), '.' ), '', '', '', '', $j['taxable'] === null ? '' : self::money( $j['taxable'] ), self::money( $j['tax'] ), $j['currency'] ) );
			}
		}
	}

	/** The currency's decimals, a point, no thousands mark: what a spreadsheet reads as a number. */
	private static function money( float $amount ): string {
		return number_format( $amount, MannMade_Tax_Ledger::places(), '.', '' );
	}

	/** Text a spreadsheet would run as a formula gets an apostrophe; numbers stay numbers. */
	private static function cell( $value ): string {
		$value = (string) $value;
		return ! is_numeric( $value ) && preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}
}
