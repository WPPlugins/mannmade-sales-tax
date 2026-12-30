<?php
/**
 * Plugin Name:       MannMade Sales Tax
 * Plugin URI:        https://opentaxrates.org/plugins/
 * Description:       Free sales tax, VAT and GST for WooCommerce: rates down to the street address, worked out on your own site from signed official data. No fee per order and no license.
 * Version:           1.1.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            MannMade Solutions
 * Author URI:        https://mannmade.us/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mannmade-sales-tax
 * WC requires at least: 8.0
 * WC tested up to:   11.4
 *
 * @package MannMade\SalesTax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- MANNMADE_SALES_TAX_ is the plugin's constant prefix.
define( 'MANNMADE_SALES_TAX_VERSION', '1.1.2' );
define( 'MANNMADE_SALES_TAX_PATH', plugin_dir_path( __FILE__ ) );
define( 'MANNMADE_SALES_TAX_URL', plugin_dir_url( __FILE__ ) );
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

require_once MANNMADE_SALES_TAX_PATH . 'includes/class-tax-support.php';
require_once MANNMADE_SALES_TAX_PATH . 'includes/engine/engine.php';
require_once MANNMADE_SALES_TAX_PATH . 'includes/class-tax-install.php';

register_activation_hook( __FILE__, array( 'MannMade_Tax_Install', 'install' ) );

add_action( 'before_woocommerce_init', static function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
} );

/*
 * Boot. WooCommerce is the one hard dependency. The plugin is free: no
 * license, no account, nothing locked.
 */
add_action( 'plugins_loaded', static function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', static function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'MannMade Sales Tax requires WooCommerce to be active.', 'mannmade-sales-tax' ) . '</p></div>';
		} );
		return;
	}

	foreach ( array( 'store', 'import-limits', 'packages', 'places', 'nexus', 'woo', 'vat-id', 'business-use', 'exemptions', 'ledger', 'report', 'geocoder', 'product-fields' ) as $part ) {
		require_once MANNMADE_SALES_TAX_PATH . 'includes/class-tax-' . $part . '.php';
	}

	// Self-heals the schema after a file-only update (no activation hook runs then).
	MannMade_Tax_Install::maybe_upgrade();

	MannMade_Tax_Packages::init();
	MannMade_Tax_Nexus::init();
	MannMade_Tax_Woo::init();
	MannMade_Tax_Vat_Id::init();
	MannMade_Tax_Business_Use::init();
	MannMade_Tax_Exemptions::init();
	MannMade_Tax_Ledger::init();
	MannMade_Tax_Product_Fields::init();

	if ( is_admin() ) {
		require_once MANNMADE_SALES_TAX_PATH . 'includes/admin/class-tax-admin.php';
		MannMade_Tax_Admin::init();
	}
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once MANNMADE_SALES_TAX_PATH . 'includes/class-tax-cli.php';
		WP_CLI::add_command( 'mannmade-tax', 'MannMade_Tax_CLI' );
	}
} );
