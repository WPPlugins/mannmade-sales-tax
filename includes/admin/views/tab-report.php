<?php
/**
 * Returns: what each place's sales and tax add up to for a period, from the
 * ledger, with a CSV to file from.
 *
 * @package MannMade\SalesTax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included from MannMade_Tax_Admin::render(): these are its local variables, not globals.

$mannmade_tax_period = isset( $_GET['period'] ) ? sanitize_text_field( wp_unslash( $_GET['period'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- read-only report.
$mannmade_tax_period = MannMade_Tax_Report::dates( $mannmade_tax_period ) ? $mannmade_tax_period : MannMade_Tax_Report::default_period();
list( $mannmade_tax_from, $mannmade_tax_to ) = MannMade_Tax_Report::dates( $mannmade_tax_period );
$mannmade_tax_places = MannMade_Tax_Report::places( $mannmade_tax_from, $mannmade_tax_to );
$mannmade_tax_exempt = MannMade_Tax_Report::exempt( $mannmade_tax_from, $mannmade_tax_to );
$mannmade_tax_rows   = MannMade_Tax_Report::jurisdictions( $mannmade_tax_from, $mannmade_tax_to );
$mannmade_tax_money  = static fn( float $amount, string $currency ): string => wp_kses_post( wc_price( $amount, array( 'currency' => $currency ) ) );
?>
<div class="mannmade-sales-tax-section">
	<div class="mannmade-sales-tax-section-header">
		<div>
			<h3 class="mannmade-sales-tax-section-title"><span class="dashicons dashicons-media-spreadsheet"></span> <?php esc_html_e( 'Returns', 'mannmade-sales-tax' ); ?></h3>
			<p class="mannmade-sales-tax-section-description"><?php esc_html_e( 'Your sales and the tax you charged, added up for a return. Refunds count in the period they were made. You file the return yourself.', 'mannmade-sales-tax' ); ?></p>
		</div>
		<a class="button button-primary" download="sales-tax-<?php echo esc_attr( $mannmade_tax_period ); ?>.csv" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mannmade_sales_tax_report_csv&period=' . rawurlencode( $mannmade_tax_period ) ), MannMade_Tax_Admin::NONCE ) ); ?>"><span class="dashicons dashicons-download"></span> <?php esc_html_e( 'Download CSV', 'mannmade-sales-tax' ); ?></a>
	</div>
	<div class="mannmade-sales-tax-section-content">
		<form method="get" class="mannmade-sales-tax-inline-form">
			<input type="hidden" name="page" value="<?php echo esc_attr( MannMade_Tax_Admin::PAGE_SLUG ); ?>">
			<input type="hidden" name="tab" value="report">
			<label for="mannmade-tax-period"><?php esc_html_e( 'Period', 'mannmade-sales-tax' ); ?></label>
			<select id="mannmade-tax-period" name="period">
				<?php foreach ( MannMade_Tax_Report::periods() as $mannmade_tax_group => $mannmade_tax_options ) : ?>
					<optgroup label="<?php echo esc_attr( $mannmade_tax_group ); ?>">
						<?php foreach ( $mannmade_tax_options as $mannmade_tax_key => $mannmade_tax_label ) : ?>
							<option value="<?php echo esc_attr( $mannmade_tax_key ); ?>"<?php selected( (string) $mannmade_tax_key, $mannmade_tax_period ); ?>><?php echo esc_html( $mannmade_tax_label ); ?></option>
						<?php endforeach; ?>
					</optgroup>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Show', 'mannmade-sales-tax' ); ?></button>
			<span><?php echo esc_html( wp_date( get_option( 'date_format' ), strtotime( $mannmade_tax_from . ' 12:00' ) ) . ' – ' . wp_date( get_option( 'date_format' ), strtotime( $mannmade_tax_to . ' 12:00' ) ) ); ?></span>
		</form>
		<?php if ( ! $mannmade_tax_places ) : ?>
			<p><?php esc_html_e( 'You charged no tax in this period.', 'mannmade-sales-tax' ); ?></p>
		<?php else : ?>
			<div class="mannmade-sales-tax-scroll">
				<table class="mannmade-sales-tax-table mannmade-sales-tax-uniform" data-mmi-sort="off">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Place', 'mannmade-sales-tax' ); ?></th>
							<th><?php esc_html_e( 'Orders', 'mannmade-sales-tax' ); ?></th>
							<th><?php esc_html_e( 'Sales', 'mannmade-sales-tax' ); ?></th>
							<th><?php esc_html_e( 'Marketplace sales', 'mannmade-sales-tax' ); ?></th>
							<th><?php esc_html_e( 'Exempt sales', 'mannmade-sales-tax' ); ?></th>
							<th><?php esc_html_e( 'Tax charged', 'mannmade-sales-tax' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $mannmade_tax_places as $mannmade_tax_p ) : ?>
							<tr>
								<td><?php echo esc_html( MannMade_Tax_Report::place_label( $mannmade_tax_p['region'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $mannmade_tax_p['orders'] ) ); ?></td>
								<td data-sort-value="<?php echo esc_attr( (string) $mannmade_tax_p['sales'] ); ?>"><?php echo $mannmade_tax_money( $mannmade_tax_p['sales'], $mannmade_tax_p['currency'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses_post() above. ?></td>
								<td data-sort-value="<?php echo esc_attr( (string) $mannmade_tax_p['marketplace'] ); ?>"><?php echo $mannmade_tax_money( $mannmade_tax_p['marketplace'], $mannmade_tax_p['currency'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses_post() above. ?></td>
								<td data-sort-value="<?php echo esc_attr( (string) $mannmade_tax_p['exempt'] ); ?>"><?php echo $mannmade_tax_money( $mannmade_tax_p['exempt'], $mannmade_tax_p['currency'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses_post() above. ?></td>
								<td data-sort-value="<?php echo esc_attr( (string) $mannmade_tax_p['tax'] ); ?>"><?php echo $mannmade_tax_money( $mannmade_tax_p['tax'], $mannmade_tax_p['currency'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses_post() above. ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<p class="description"><?php esc_html_e( 'Sales are after discounts, with shipping and without tax. Exempt sales are the part of them sold to customers with a certificate. A marketplace collects and files the tax on its own sales; many states still want those sales on your return.', 'mannmade-sales-tax' ); ?></p>
		<?php endif; ?>
	</div>
</div>
<?php if ( $mannmade_tax_exempt ) : ?>
<div class="mannmade-sales-tax-section">
	<?php MannMade_Tax_Admin::section_head( 'id-alt', __( 'Exempt sales by reason', 'mannmade-sales-tax' ), __( 'Sales to customers with an exemption certificate. Many returns ask for these line by line.', 'mannmade-sales-tax' ) ); ?>
	<div class="mannmade-sales-tax-section-content">
		<div class="mannmade-sales-tax-scroll">
			<table class="mannmade-sales-tax-table mannmade-sales-tax-uniform" data-mmi-sort="off">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Place', 'mannmade-sales-tax' ); ?></th>
						<th><?php esc_html_e( 'Reason', 'mannmade-sales-tax' ); ?></th>
						<th><?php esc_html_e( 'Orders', 'mannmade-sales-tax' ); ?></th>
						<th><?php esc_html_e( 'Sales', 'mannmade-sales-tax' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $mannmade_tax_exempt as $mannmade_tax_e ) : ?>
						<tr>
							<td><?php echo esc_html( MannMade_Tax_Report::place_label( $mannmade_tax_e['region'] ) ); ?></td>
							<td><?php echo esc_html( $mannmade_tax_e['reason'] ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $mannmade_tax_e['orders'] ) ); ?></td>
							<td data-sort-value="<?php echo esc_attr( (string) $mannmade_tax_e['sales'] ); ?>"><?php echo $mannmade_tax_money( $mannmade_tax_e['sales'], $mannmade_tax_e['currency'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses_post() above. ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	</div>
</div>
<?php endif; ?>
<?php if ( $mannmade_tax_rows ) : ?>
<div class="mannmade-sales-tax-section">
	<?php MannMade_Tax_Admin::section_head( 'location', __( 'By jurisdiction', 'mannmade-sales-tax' ), __( 'The taxable amount and tax of each state, county, city and district. A rate that changed during the period has a line for each rate.', 'mannmade-sales-tax' ) ); ?>
	<div class="mannmade-sales-tax-section-content">
		<div class="mannmade-sales-tax-scroll">
			<table class="mannmade-sales-tax-table mannmade-sales-tax-uniform" data-mmi-sort="off">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Place', 'mannmade-sales-tax' ); ?></th>
						<th><?php esc_html_e( 'Jurisdiction', 'mannmade-sales-tax' ); ?></th>
						<th><?php esc_html_e( 'Type', 'mannmade-sales-tax' ); ?></th>
						<th><?php esc_html_e( 'Rate', 'mannmade-sales-tax' ); ?></th>
						<th><?php esc_html_e( 'Taxable', 'mannmade-sales-tax' ); ?></th>
						<th><?php esc_html_e( 'Tax', 'mannmade-sales-tax' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $mannmade_tax_rows as $mannmade_tax_j ) : ?>
						<tr>
							<td><?php echo esc_html( MannMade_Tax_Report::place_label( $mannmade_tax_j['region'] ) ); ?></td>
							<td><?php echo esc_html( $mannmade_tax_j['name'] ); ?></td>
							<td><?php echo esc_html( $mannmade_tax_j['type'] ); ?></td>
							<td data-sort-value="<?php echo esc_attr( (string) $mannmade_tax_j['rate'] ); ?>"><?php echo esc_html( $mannmade_tax_j['rate'] > 0 ? rtrim( rtrim( number_format_i18n( $mannmade_tax_j['rate'] * 100, 4 ), '0' ), '.,' ) . '%' : '—' ); ?></td>
							<td data-sort-value="<?php echo esc_attr( (string) $mannmade_tax_j['taxable'] ); ?>"><?php echo $mannmade_tax_j['taxable'] === null ? '—' : $mannmade_tax_money( $mannmade_tax_j['taxable'], $mannmade_tax_j['currency'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses_post() above. ?></td>
							<td data-sort-value="<?php echo esc_attr( (string) $mannmade_tax_j['tax'] ); ?>"><?php echo $mannmade_tax_money( $mannmade_tax_j['tax'], $mannmade_tax_j['currency'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses_post() above. ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	</div>
</div>
<?php endif; ?>
