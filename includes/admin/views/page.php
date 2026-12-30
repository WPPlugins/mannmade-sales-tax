<?php
/**
 * Page shell: .wrap.mannmade-sales-tax-page → .mannmade-sales-tax-header → .wp-header-end → tabs → sections.
 *
 * @var string $tab
 * @package MannMade\SalesTax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included from MannMade_Tax_Admin::render(): these are its local variables, not globals.

$mannmade_tax_notice = isset( $_GET['mannmade_tax_notice'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['mannmade_tax_notice'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- display only; sanitize_text_field() runs on the decoded text.
$mannmade_tax_level  = isset( $_GET['mannmade_tax_level'] ) && in_array( $_GET['mannmade_tax_level'], array( 'success', 'warning', 'error' ), true ) ? sanitize_key( $_GET['mannmade_tax_level'] ) : 'success'; // phpcs:ignore WordPress.Security.NonceVerification -- display only; the value must be one of three fixed levels.
?>
<div class="wrap mannmade-sales-tax-page"><?php // audit-ok: a standalone WordPress.org plugin has no MannMade page shell; its own header and sections follow the same layout. ?>
	<div class="mannmade-sales-tax-header">
		<h1><span class="dashicons dashicons-calculator"></span> <?php esc_html_e( 'Sales Tax', 'mannmade-sales-tax' ); ?></h1>
		<p class="mannmade-sales-tax-header-description"><?php esc_html_e( 'Sales tax calculated on this site from signed official data, wherever the data covers the address. No per-transaction fees, and checkout calls out only to confirm an EU VAT number.', 'mannmade-sales-tax' ); ?></p>
	</div>
	<div class="wp-header-end"></div>

	<?php if ( $mannmade_tax_notice !== '' ) : ?>
		<div class="notice notice-<?php echo esc_attr( $mannmade_tax_level ); ?> is-dismissible"><p><?php echo esc_html( $mannmade_tax_notice ); ?></p></div>
	<?php endif; ?>

	<nav class="nav-tab-wrapper">
		<?php foreach ( MannMade_Tax_Admin::TABS as $key => $def ) : ?>
			<a href="<?php echo esc_url( MannMade_Tax_Admin::url( $key === 'overview' ? array() : array( 'tab' => $key ) ) ); ?>" class="nav-tab<?php echo $tab === $key ? ' nav-tab-active' : ''; ?>">
				<span class="dashicons dashicons-<?php echo esc_attr( $def['icon'] ); ?>"></span> <?php echo esc_html( $def['label'] ); ?>
			</a>
		<?php endforeach; ?>
	</nav>

	<div class="mannmade-sales-tax-body">
		<?php include MANNMADE_SALES_TAX_PATH . 'includes/admin/views/tab-' . $tab . '.php'; ?>
	</div>
</div>
