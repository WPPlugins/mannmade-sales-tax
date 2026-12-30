<?php
/**
 * Thresholds: the US economic-nexus monitor, for information only. Reads
 * the daily snapshot; never computes on render. Where tax is charged is set
 * on the Overview (MannMade_Tax_Places).
 *
 * @package MannMade\SalesTax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included from MannMade_Tax_Admin::render(): these are its local variables, not globals.

$mannmade_tax_snapshot = MannMade_Tax_Nexus::snapshot();
$mannmade_tax_states   = WC()->countries->get_states( 'US' );
$mannmade_tax_status   = array(
	'over'        => array( 'warning', __( 'Over threshold', 'mannmade-sales-tax' ) ),
	'approaching' => array( 'info', __( 'Approaching', 'mannmade-sales-tax' ) ),
	'under'       => array( 'success', __( 'Under', 'mannmade-sales-tax' ) ),
);
?>
<div class="mannmade-sales-tax-section">
	<?php MannMade_Tax_Admin::section_head( 'chart-bar', __( 'Economic nexus thresholds', 'mannmade-sales-tax' ), __( 'Your sales into each state against its remote-seller threshold, from your own orders. Over a threshold, a state may expect you to register and file the tax you charged there; that is up to you. For information only: it changes nothing about where tax is charged. Updated daily.', 'mannmade-sales-tax' ) ); ?>
	<div class="mannmade-sales-tax-section-content">
		<?php if ( empty( $mannmade_tax_snapshot['states'] ) ) : ?>
			<p><?php esc_html_e( 'No snapshot yet: it is computed daily once the threshold data has loaded.', 'mannmade-sales-tax' ); ?></p>
		<?php else : ?>
			<p class="description">
				<?php
				printf(
					/* translators: %s: time ago */
					esc_html__( 'As of %s ago.', 'mannmade-sales-tax' ),
					esc_html( human_time_diff( strtotime( $mannmade_tax_snapshot['computed_at'] ) ) )
				);
				?>
			</p>
			<div class="mannmade-sales-tax-scroll">
				<table class="mannmade-sales-tax-table mannmade-sales-tax-uniform" data-mmi-sort="off">
					<thead>
						<tr>
							<th><?php esc_html_e( 'State', 'mannmade-sales-tax' ); ?></th>
							<th><?php esc_html_e( 'Status', 'mannmade-sales-tax' ); ?></th>
							<th><?php esc_html_e( 'Sales', 'mannmade-sales-tax' ); ?></th>
							<th><?php esc_html_e( 'Orders', 'mannmade-sales-tax' ); ?></th>
							<th><?php esc_html_e( 'Threshold', 'mannmade-sales-tax' ); ?></th>
							<th><?php esc_html_e( 'Of threshold', 'mannmade-sales-tax' ); ?></th>
							<th><?php esc_html_e( 'Period', 'mannmade-sales-tax' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $mannmade_tax_snapshot['states'] as $mannmade_tax_code => $mannmade_tax_s ) : ?>
							<?php
							$mannmade_tax_t   = $mannmade_tax_s['threshold'];
							$mannmade_tax_lim = array_filter( array(
								$mannmade_tax_t['sales'] ? wp_strip_all_tags( wc_price( $mannmade_tax_t['sales'], array( 'decimals' => 0 ) ) ) : '',
								$mannmade_tax_t['transactions'] ? sprintf( /* translators: %d: count */ __( '%d orders', 'mannmade-sales-tax' ), $mannmade_tax_t['transactions'] ) : '',
							) );
							$mannmade_tax_st  = $mannmade_tax_status[ $mannmade_tax_s['status'] ] ?? array( 'info', $mannmade_tax_s['status'] );
							?>
							<tr>
								<td><?php echo esc_html( $mannmade_tax_states[ $mannmade_tax_code ] ?? $mannmade_tax_code ); ?></td>
								<td data-sort-value="<?php echo esc_attr( $mannmade_tax_s['ratio'] ); ?>"><span class="mannmade-sales-tax-badge <?php echo esc_attr( $mannmade_tax_st[0] ); ?>"><?php echo esc_html( $mannmade_tax_st[1] ); ?></span></td>
								<td data-sort-value="<?php echo esc_attr( $mannmade_tax_s['sales'] ); ?>"><?php echo wp_kses_post( wc_price( $mannmade_tax_s['sales'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $mannmade_tax_s['transactions'] ) ); ?></td>
								<td><?php echo esc_html( implode( $mannmade_tax_t['combine'] === 'and' ? ' and ' : ' or ', $mannmade_tax_lim ) ); ?></td>
								<td data-sort-value="<?php echo esc_attr( $mannmade_tax_s['ratio'] ); ?>"><?php echo esc_html( round( $mannmade_tax_s['ratio'] * 100 ) . '%' ); ?></td>
								<td><?php echo esc_html( str_replace( '_', ' ', $mannmade_tax_t['period'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</div>
</div>
