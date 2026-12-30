<?php
/**
 * Loads the calculation engine. No WordPress dependency: the plugin, the
 * mannmade.us server module and the tests all require this one file.
 *
 * @package MannMade\SalesTax\Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // The engine's command-line tests define it first.
}

foreach ( array( 'Address', 'StreetParser', 'DataSource', 'Request', 'Seller', 'Caps', 'ImportLimits', 'Calculator', 'ArrayDataSource', 'Package' ) as $mannmade_tax_engine_class ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- prefixed mannmade_tax_, unset below.
	if ( ! class_exists( 'MannMade\\SalesTax\\Engine\\' . $mannmade_tax_engine_class, false ) && ! interface_exists( 'MannMade\\SalesTax\\Engine\\' . $mannmade_tax_engine_class, false ) ) {
		require_once __DIR__ . '/' . $mannmade_tax_engine_class . '.php';
	}
}
unset( $mannmade_tax_engine_class );
