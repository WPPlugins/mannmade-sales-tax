<?php
/**
 * Recent sales tax log lines (sync, imports, places, errors), newest first.
 * The same lines go to WooCommerce's log under the source "mannmade-sales-tax".
 *
 * @package MannMade\SalesTax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included from MannMade_Tax_Admin::render(): these are its local variables, not globals.

$mannmade_tax_lines = array();
foreach ( MannMade_Tax_Log::recent() as $mannmade_tax_entry ) {
	$mannmade_tax_lines[] = sprintf(
		'%s  %-7s  %s%s',
		wp_date( 'Y-m-d H:i:s', (int) ( $mannmade_tax_entry['t'] ?? 0 ) ),
		strtoupper( (string) ( $mannmade_tax_entry['l'] ?? '' ) ),
		(string) ( $mannmade_tax_entry['m'] ?? '' ),
		empty( $mannmade_tax_entry['c'] ) ? '' : ' ' . wp_json_encode( $mannmade_tax_entry['c'] )
	);
}
?>
<div class="mannmade-sales-tax-section">
	<?php MannMade_Tax_Admin::section_head( 'media-text', __( 'Logs', 'mannmade-sales-tax' ), __( 'The latest sales tax events: data syncs and imports, changes to places and errors. Newest first. WooCommerce keeps the same lines under Status, Logs (source "mannmade-sales-tax").', 'mannmade-sales-tax' ) ); ?>
	<div class="mannmade-sales-tax-section-content">
		<?php if ( ! $mannmade_tax_lines ) : ?>
			<p><?php esc_html_e( 'No sales tax events logged yet.', 'mannmade-sales-tax' ); ?></p>
		<?php else : ?>
			<pre class="mannmade-sales-tax-log"><?php echo esc_html( implode( "\n", $mannmade_tax_lines ) ); ?></pre>
		<?php endif; ?>
	</div>
</div>
