<?php
/**
 * Removes the plugin's settings, tax data tables, scheduled jobs and kept
 * values when it is deleted. Keeps the merchant's records: the transactions
 * ledger, exemption certificates and their copies (readme FAQ).
 *
 * @package MannMade\SalesTax
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- prefixed mannmade_tax_, and uninstall.php runs on its own, once.

global $wpdb;

// Settings and kept values (transients included).
$mannmade_tax_like = array( 'mannmade_sales_tax_%', '_transient_mannmade_sales_tax_%', '_transient_timeout_mannmade_sales_tax_%', '_transient_mannmade_tax_vat_%', '_transient_timeout_mannmade_tax_vat_%' );
foreach ( $mannmade_tax_like as $mannmade_tax_pattern ) { // audit-ok: five fixed patterns, once, at uninstall
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $mannmade_tax_pattern ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall clean-up.
}

delete_metadata( 'user', 0, 'mannmade_sales_tax_rows_per_page', '', true );

// Every tax data table; the records (transactions, their jurisdictions, exemptions) stay.
$mannmade_tax_keep   = array( 'transactions', 'transaction_jurisdictions', 'exemptions' );
$mannmade_tax_tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'mannmade_tax_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall clean-up.
foreach ( (array) $mannmade_tax_tables as $mannmade_tax_table ) {
	// audit-ok: a three-item list, once per plugin table, at uninstall
	if ( ! in_array( substr( $mannmade_tax_table, strlen( $wpdb->prefix . 'mannmade_tax_' ) ), $mannmade_tax_keep, true ) ) {
		// audit-ok: one DROP per plugin table (about 20), once, at uninstall
		$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $mannmade_tax_table ) . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuerySchemaChange -- the plugin's own tables, by the names SHOW TABLES gave.
	}
}

// Scheduled jobs.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( array( 'mannmade_sales_tax_sync', 'mannmade_sales_tax_import', 'mannmade_sales_tax_recheck', 'mannmade_sales_tax_nexus_monitor' ) as $mannmade_tax_hook ) {
		as_unschedule_all_actions( $mannmade_tax_hook );
	}
}
