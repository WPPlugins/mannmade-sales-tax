<?php
/**
 * Schema. Two groups of tables:
 *
 * - Package data (jurisdictions … codes): a local copy of the signed packages
 *   for the store's places (MannMade_Tax_Places). Every row carries the package version
 *   it came from; readers only see the version named active in settings, so
 *   an import never exposes a half-written state. The `state` column is the
 *   package key: a region ('US-WI', 'DE') in the small tables; the bare US
 *   state ('WI') in the address, ZIP+4 and ZIP tables, which only ever hold
 *   US rows and are too large to rekey on a page load.
 * - Operational data (geocode cache, ledger, exemptions).
 *
 * No `--` comments inside CREATE TABLE: dbDelta() splits on them (AGENTS.md).
 *
 * @package MannMade\SalesTax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- schema and one-time migrations of the plugin's own tables; every table name comes from self::table() (fixed names).

class MannMade_Tax_Install { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	const DB_VERSION     = '1.10.0';
	const DB_VERSION_KEY = 'mannmade_sales_tax_db_version';
	/** MannMade_Tax_Places::DATA_KEY: the activation hook runs before that class is loaded. */
	const PLACES_KEY     = 'mannmade_sales_tax_data_places';

	/** Package sections and the table each one loads into. */
	const SECTION_TABLES = array(
		'sets'          => 'sets',
		'jurisdictions' => 'jurisdictions',
		'rates'         => 'rates',
		'regions'       => 'regions',
		'zip5'          => 'zip5',
		'zip4'          => 'zip4',
		'address'       => 'address',
		'taxability'    => 'taxability',
		'rules'         => 'rules',
		'caps'          => 'caps',
		'nexus'         => 'nexus_rules',
		'codes'         => 'codes',
		'schemes'       => 'schemes',
	);

	/** Tables keyed by the bare US state (see the class docblock). */
	const US_ONLY_TABLES = array( 'zip5' => true, 'zip4' => true, 'address' => true );

	/** The prefixed name of one of the plugin's tables (mannmade_tax_<name>). */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'mannmade_tax_' . $name;
	}

	/** Runs install() when the stored schema version differs from DB_VERSION. */
	public static function maybe_upgrade(): void {
		if ( MannMade_Tax_Options::get( self::DB_VERSION_KEY, '' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/** Creates or updates every table with dbDelta and, once all of them exist, runs the version migrations and records the schema version. */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		$pkg = "state varchar(6) NOT NULL DEFAULT '',
			ver varchar(40) NOT NULL DEFAULT '',";
		$us  = "state char(2) NOT NULL DEFAULT '',
			ver varchar(40) NOT NULL DEFAULT '',";
		$eff = 'date_from date NULL,
			date_to date NULL,';

		dbDelta( 'CREATE TABLE ' . self::table( 'sets' ) . " (
			$pkg
			idx int unsigned NOT NULL,
			ids varchar(500) NOT NULL DEFAULT '',
			PRIMARY KEY  (state,ver,idx)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'jurisdictions' ) . " (
			$pkg
			id varchar(40) NOT NULL,
			type varchar(20) NOT NULL DEFAULT '',
			code varchar(20) NOT NULL DEFAULT '',
			name varchar(191) NOT NULL DEFAULT '',
			coverage char(1) NOT NULL DEFAULT '',
			region varchar(6) NOT NULL DEFAULT '',
			PRIMARY KEY  (state,ver,id),
			KEY id (id)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'rates' ) . " (
			row_id bigint unsigned NOT NULL AUTO_INCREMENT,
			$pkg
			jurisdiction_id varchar(40) NOT NULL,
			rate decimal(9,6) NOT NULL DEFAULT 0,
			remote_rate decimal(9,6) NULL,
			$eff
			PRIMARY KEY  (row_id),
			KEY jurisdiction (jurisdiction_id),
			KEY pkg (state,ver)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'regions' ) . " (
			row_id bigint unsigned NOT NULL AUTO_INCREMENT,
			$pkg
			subdivision varchar(6) NOT NULL DEFAULT '',
			postcode varchar(12) NOT NULL DEFAULT '',
			set_idx int unsigned NOT NULL,
			$eff
			PRIMARY KEY  (row_id),
			KEY lookup (state,ver,subdivision)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'zip5' ) . " (
			row_id bigint unsigned NOT NULL AUTO_INCREMENT,
			$us
			zip5 char(5) NOT NULL,
			set_idx int unsigned NOT NULL,
			weight int unsigned NOT NULL DEFAULT 1,
			$eff
			PRIMARY KEY  (row_id),
			KEY lookup (state,ver,zip5)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'zip4' ) . " (
			row_id bigint unsigned NOT NULL AUTO_INCREMENT,
			$us
			zip5 char(5) NOT NULL,
			lo char(4) NOT NULL,
			hi char(4) NOT NULL,
			set_idx int unsigned NOT NULL,
			$eff
			PRIMARY KEY  (row_id),
			KEY lookup (state,ver,zip5,lo)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'address' ) . " (
			row_id bigint unsigned NOT NULL AUTO_INCREMENT,
			$us
			zip5 char(5) NOT NULL,
			prefix varchar(10) NOT NULL DEFAULT '',
			predir varchar(2) NOT NULL DEFAULT '',
			name varchar(100) NOT NULL DEFAULT '',
			suffix varchar(4) NOT NULL DEFAULT '',
			postdir varchar(2) NOT NULL DEFAULT '',
			lo int unsigned NOT NULL DEFAULT 0,
			hi int unsigned NOT NULL DEFAULT 0,
			parity char(1) NOT NULL DEFAULT 'B',
			set_idx int unsigned NOT NULL,
			$eff
			PRIMARY KEY  (row_id),
			KEY lookup (state,ver,zip5,name(40))
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'taxability' ) . " (
			row_id bigint unsigned NOT NULL AUTO_INCREMENT,
			$pkg
			code varchar(64) NOT NULL,
			applies varchar(5) NOT NULL DEFAULT 'both',
			jurisdiction_id varchar(40) NULL,
			treatment varchar(16) NOT NULL DEFAULT 'taxable',
			rate decimal(9,6) NULL,
			price decimal(12,2) NULL,
			who varchar(10) NOT NULL DEFAULT '',
			$eff
			source text NULL,
			PRIMARY KEY  (row_id),
			KEY lookup (state,ver,code)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'rules' ) . " (
			row_id bigint unsigned NOT NULL AUTO_INCREMENT,
			$pkg
			intrastate_sourcing varchar(12) NOT NULL DEFAULT 'destination',
			shipping varchar(12) NOT NULL DEFAULT 'taxable',
			handling varchar(12) NOT NULL DEFAULT 'taxable',
			rounding varchar(8) NOT NULL DEFAULT 'invoice',
			state_jurisdiction varchar(40) NOT NULL DEFAULT '',
			$eff
			source text NULL,
			rounding_method varchar(8) NOT NULL DEFAULT 'sst',
			decimals tinyint unsigned NOT NULL DEFAULT 2,
			b2b varchar(16) NOT NULL DEFAULT 'charge',
			single_article_cap decimal(12,2) NULL,
			single_article_to decimal(12,2) NULL,
			single_article_jurisdiction varchar(40) NOT NULL DEFAULT '',
			PRIMARY KEY  (row_id),
			KEY pkg (state,ver)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'caps' ) . " (
			row_id bigint unsigned NOT NULL AUTO_INCREMENT,
			$pkg
			jurisdiction_id varchar(40) NOT NULL,
			basis varchar(12) NOT NULL DEFAULT 'item',
			amount decimal(12,2) NOT NULL DEFAULT 0,
			$eff
			PRIMARY KEY  (row_id),
			KEY pkg (state,ver)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'nexus_rules' ) . " (
			row_id bigint unsigned NOT NULL AUTO_INCREMENT,
			$pkg
			sales decimal(14,2) NULL,
			transactions int unsigned NULL,
			combine varchar(3) NOT NULL DEFAULT 'or',
			period varchar(40) NOT NULL DEFAULT '',
			incl_marketplace tinyint(1) NOT NULL DEFAULT 0,
			incl_exempt tinyint(1) NOT NULL DEFAULT 0,
			$eff
			source text NULL,
			PRIMARY KEY  (row_id),
			KEY pkg (state,ver)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'codes' ) . " (
			$pkg
			code varchar(64) NOT NULL,
			parent varchar(64) NULL,
			name varchar(191) NOT NULL DEFAULT '',
			avalara varchar(32) NOT NULL DEFAULT '',
			taxjar varchar(32) NOT NULL DEFAULT '',
			stripe varchar(32) NOT NULL DEFAULT '',
			PRIMARY KEY  (state,ver,code)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'schemes' ) . " (
			$pkg
			scheme varchar(30) NOT NULL,
			regions text NULL,
			supply varchar(40) NOT NULL DEFAULT '',
			name varchar(191) NOT NULL DEFAULT '',
			seller varchar(8) NOT NULL DEFAULT '',
			PRIMARY KEY  (state,ver,scheme)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'geocode_cache' ) . " (
			addr_key char(64) NOT NULL,
			state char(2) NOT NULL DEFAULT '',
			ids varchar(500) NOT NULL DEFAULT '',
			boundary_ver varchar(40) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (addr_key),
			KEY state (state,boundary_ver)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'transactions' ) . " (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint unsigned NOT NULL,
			refund_id bigint unsigned NOT NULL DEFAULT 0,
			status varchar(12) NOT NULL DEFAULT 'committed',
			state char(2) NOT NULL DEFAULT '',
			region varchar(6) NOT NULL DEFAULT '',
			postcode varchar(10) NOT NULL DEFAULT '',
			txn_date date NOT NULL,
			currency char(3) NOT NULL DEFAULT '',
			sales decimal(16,4) NOT NULL DEFAULT 0,
			taxable decimal(16,4) NOT NULL DEFAULT 0,
			total_tax decimal(16,4) NOT NULL DEFAULT 0,
			data_version varchar(40) NOT NULL DEFAULT '',
			resolution varchar(10) NOT NULL DEFAULT '',
			flags varchar(191) NOT NULL DEFAULT '',
			exemption_id bigint unsigned NOT NULL DEFAULT 0,
			detail longtext NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY order_refund (order_id,refund_id),
			KEY state_date (state,txn_date),
			KEY status (status)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'transaction_jurisdictions' ) . " (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			transaction_id bigint unsigned NOT NULL,
			jurisdiction_id varchar(40) NOT NULL,
			name varchar(191) NOT NULL DEFAULT '',
			type varchar(20) NOT NULL DEFAULT '',
			rate decimal(9,6) NOT NULL DEFAULT 0,
			taxable decimal(16,4) NOT NULL DEFAULT 0,
			tax decimal(16,4) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY txn (transaction_id),
			KEY jurisdiction (jurisdiction_id)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::table( 'exemptions' ) . " (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint unsigned NOT NULL,
			regions varchar(500) NOT NULL DEFAULT '',
			reason varchar(20) NOT NULL DEFAULT 'other',
			certificate varchar(64) NOT NULL DEFAULT '',
			starts_on date NOT NULL,
			expires_on date NULL,
			file varchar(64) NOT NULL DEFAULT '',
			created_by bigint unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id)
		) $c;" );

		// Only stamp the schema version once every table really exists:
		// dbDelta() fails silently, and a stamp over a missing table would
		// stop maybe_upgrade() from ever retrying.
		foreach ( array_merge( array_values( self::SECTION_TABLES ), array( 'geocode_cache', 'transactions', 'transaction_jurisdictions', 'exemptions' ) ) as $t ) {
			// audit-ok: install-time check over the plugin's fixed list of tables
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table( $t ) ) ) !== self::table( $t ) ) {
				MannMade_Tax_Log::error( 'Sales tax table was not created: ' . $t );
				return;
			}
		}
		$from = (string) MannMade_Tax_Options::get( self::DB_VERSION_KEY, '0' );
		if ( version_compare( $from, '1.1.0', '<' ) ) {
			self::to_regions();
		}
		if ( version_compare( $from, '1.2.0', '<' ) ) {
			// 1.2.0: the nexus table's ticked states were copied by to_regions().
			$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table( 'nexus' ) ); // phpcs:ignore WordPress.DB.PreparedSQL,WordPress.DB.DirectDatabaseQuery.SchemaChange -- fixed table name.
		}
		if ( version_compare( $from, '1.3.0', '<' ) ) {
			// 1.3.0: ledger rows name their place ('US-WI', 'DE'); every earlier row is a US state's.
			$wpdb->query( 'UPDATE ' . self::table( 'transactions' ) . " SET region = CONCAT('US-', state) WHERE region = '' AND state <> ''" ); // phpcs:ignore WordPress.DB.PreparedSQL -- fixed table name, no input.
		}
		if ( version_compare( $from, '1.10.0', '<' ) ) {
			self::from_registrations();
		}
		MannMade_Tax_Options::set( self::DB_VERSION_KEY, self::DB_VERSION );
	}

	/**
	 * Migration to 1.10.0 (program doc §10.10.8 P0): registrations are gone.
	 * The places they named keep their data (each one's package, and every
	 * country a scheme covered), then the table goes. Tax is charged by the
	 * address from now on, so nothing goes on the "Don't charge tax in…" list.
	 */
	private static function from_registrations(): void {
		global $wpdb;
		$table = self::table( 'registrations' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}
		$places  = (array) MannMade_Tax_Options::get( self::PLACES_KEY, array() );
		$schemes = array();
		foreach ( (array) $wpdb->get_results( 'SELECT scheme, regions FROM ' . self::table( 'schemes' ) ) as $s ) { // phpcs:ignore WordPress.DB.PreparedSQL -- fixed table name.
			$schemes[ $s->scheme ] = array_filter( explode( ',', (string) $s->regions ) );
		}
		foreach ( (array) $wpdb->get_results( "SELECT region, scheme FROM $table" ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL -- fixed table name.
			foreach ( $r->scheme === 'standard' ? array( $r->region ) : ( $schemes[ $r->scheme ] ?? array() ) as $region ) {
				$places[] = strpos( $region, 'US-' ) === 0 ? $region : substr( $region, 0, 2 );
			}
		}
		MannMade_Tax_Options::set( self::PLACES_KEY, array_values( array_unique( $places ) ) );
		$wpdb->query( "DROP TABLE IF EXISTS $table" ); // phpcs:ignore WordPress.DB.PreparedSQL,WordPress.DB.DirectDatabaseQuery.SchemaChange -- fixed table name.
		if ( class_exists( 'MannMade_Tax_Nexus' ) && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( MannMade_Tax_Nexus::HOOK, array(), MannMade_Tax_Packages::GROUP ); // its snapshot still says "registered"
		}
		MannMade_Tax_Log::info( 'Sales tax registrations removed; their places keep their data.', array( 'places' => array_values( array_unique( $places ) ) ) );
	}

	/**
	 * Migration to 1.1.0: US state packages are keyed by region ('WI' → 'US-WI')
	 * in the small tables and the active-version map, and each state the
	 * nexus table (dropped at 1.2.0) ticked keeps its data. Same versions, so the next sync
	 * finds US-WI current and imports nothing.
	 */
	private static function to_regions(): void {
		global $wpdb;
		$active = (array) MannMade_Tax_Options::get( 'mannmade_sales_tax_active', array() );
		$keyed  = array();
		foreach ( $active as $key => $version ) {
			$keyed[ preg_match( '/^[A-Z]{2}$/', (string) $key ) ? 'US-' . $key : $key ] = $version;
		}
		foreach ( array_diff_key( self::SECTION_TABLES, self::US_ONLY_TABLES, array( 'nexus' => 1, 'codes' => 1, 'schemes' => 1 ) ) as $table ) {
			// Rows of every two-letter package key (US states) move to US-; nexus_rules
			// rows name threshold states, not packages, and global rows have no key.
			// audit-ok: one-time schema migration, one UPDATE per fixed package table (six)
			$wpdb->query( 'UPDATE ' . self::table( $table ) . " SET state = CONCAT('US-', state) WHERE CHAR_LENGTH(state) = 2" ); // phpcs:ignore WordPress.DB.PreparedSQL -- fixed table names, no input.
		}
		MannMade_Tax_Options::set( 'mannmade_sales_tax_active', $keyed );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table( 'nexus' ) ) ) === self::table( 'nexus' ) ) {
			$states = (array) $wpdb->get_col( 'SELECT state FROM ' . self::table( 'nexus' ) . ' WHERE registered = 1' ); // phpcs:ignore WordPress.DB.PreparedSQL -- fixed table name, no input.
			MannMade_Tax_Options::set( self::PLACES_KEY, array_map( static fn( $s ) => 'US-' . $s, $states ) );
		}
		MannMade_Tax_Log::info( 'Sales tax data moved to region keys (US-WI …).', array( 'active' => array_keys( $keyed ) ) );
	}
}
