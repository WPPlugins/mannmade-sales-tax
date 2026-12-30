<?php
/**
 * The ledger, newest first, paged and sorted in the query
 * (data-mannmade-sales-tax-sort="server", AGENTS.md Data Tables).
 *
 * @package MannMade\SalesTax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included from MannMade_Tax_Admin::render(): these are its local variables, not globals.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own ledger table, which no WordPress API reads.

global $wpdb;
$mannmade_tax_sorts = array(
	'date'   => 'txn_date',
	'order'  => 'order_id',
	'status' => 'status',
	'state'  => 'region',
	'sales'  => 'sales',
	'tax'    => 'total_tax',
	'data'   => 'data_version',
);
// phpcs:disable WordPress.Security.NonceVerification -- read-only listing.
$mannmade_tax_by    = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'date';
$mannmade_tax_by    = isset( $mannmade_tax_sorts[ $mannmade_tax_by ] ) ? $mannmade_tax_by : 'date';
$mannmade_tax_dir   = isset( $_GET['order'] ) && strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) === 'asc' ? 'ASC' : 'DESC';
$mannmade_tax_page  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
// phpcs:enable WordPress.Security.NonceVerification
$mannmade_tax_per   = MannMade_Tax_Admin::per_page();
$mannmade_tax_table = MannMade_Tax_Install::table( 'transactions' );
$mannmade_tax_total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $mannmade_tax_table" ); // phpcs:ignore WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name only, from MannMade_Tax_Install::table().
// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from MannMade_Tax_Install::table(); whitelisted column and direction; values are placeholders.
$mannmade_tax_rows  = (array) $wpdb->get_results( $wpdb->prepare(
	"SELECT * FROM $mannmade_tax_table ORDER BY {$mannmade_tax_sorts[ $mannmade_tax_by ]} $mannmade_tax_dir, id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL -- whitelisted column and direction.
	$mannmade_tax_per,
	( $mannmade_tax_page - 1 ) * $mannmade_tax_per
) );
$mannmade_tax_pages = (int) ceil( $mannmade_tax_total / $mannmade_tax_per );
?>
<div class="mannmade-sales-tax-section">
	<?php MannMade_Tax_Admin::section_head( 'list-view', __( 'Transactions', 'mannmade-sales-tax' ), __( 'Every paid US order and refund with the tax actually charged. Refunds are dated in their own period; edits after payment show as adjusted.', 'mannmade-sales-tax' ) ); ?>
	<div class="mannmade-sales-tax-section-content" data-mannmade-sales-tax-region>
		<?php if ( ! $mannmade_tax_rows ) : ?>
			<p><?php esc_html_e( 'Nothing recorded yet. Orders appear here once they are paid.', 'mannmade-sales-tax' ); ?></p>
		<?php else : ?>
			<?php MannMade_Tax_Admin::pager( $mannmade_tax_page, $mannmade_tax_pages, $mannmade_tax_per ); ?>
			<div class="mannmade-sales-tax-scroll">
				<table class="mannmade-sales-tax-table mannmade-sales-tax-uniform" data-mmi-sort="off" data-mannmade-sales-tax-sort="server">
					<thead>
						<tr>
							<?php
							foreach ( array( 'date' => __( 'Date', 'mannmade-sales-tax' ), 'order' => __( 'Order', 'mannmade-sales-tax' ), 'status' => __( 'Status', 'mannmade-sales-tax' ), 'state' => __( 'Where', 'mannmade-sales-tax' ), 'sales' => __( 'Sales', 'mannmade-sales-tax' ), 'tax' => __( 'Tax', 'mannmade-sales-tax' ), 'data' => __( 'Data version', 'mannmade-sales-tax' ) ) as $mannmade_tax_k => $mannmade_tax_label ) {
								// assets/js/admin-sales-tax.js sorts it in place: a link here would reload the page.
								printf( '<th data-sort-key="%s">%s</th>', esc_attr( $mannmade_tax_k ), esc_html( $mannmade_tax_label ) );
							}
							?>
							<th><?php esc_html_e( 'Flags', 'mannmade-sales-tax' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $mannmade_tax_rows as $mannmade_tax_r ) : ?>
							<tr>
								<td><?php echo esc_html( $mannmade_tax_r->txn_date ); ?></td>
								<td><a href="<?php echo esc_url( admin_url( 'post.php?post=' . (int) $mannmade_tax_r->order_id . '&action=edit' ) ); ?>">#<?php echo esc_html( $mannmade_tax_r->order_id ); ?></a><?php echo $mannmade_tax_r->refund_id ? ' ' . esc_html__( 'refund', 'mannmade-sales-tax' ) : ''; ?></td>
								<td><span class="mannmade-sales-tax-badge <?php echo esc_attr( array( 'committed' => 'success', 'adjusted' => 'info', 'voided' => 'warning', 'marketplace' => 'info' )[ $mannmade_tax_r->status ] ?? 'info' ); ?>"><?php echo esc_html( $mannmade_tax_r->status ); ?></span></td>
								<td><?php echo esc_html( ( $mannmade_tax_r->state !== '' ? $mannmade_tax_r->state : $mannmade_tax_r->region ) . ' ' . $mannmade_tax_r->postcode ); ?></td>
								<td><?php echo wp_kses_post( wc_price( $mannmade_tax_r->sales, array( 'currency' => $mannmade_tax_r->currency ) ) ); ?></td>
								<td><?php echo wp_kses_post( wc_price( $mannmade_tax_r->total_tax, array( 'currency' => $mannmade_tax_r->currency ) ) ); ?></td>
								<td><?php echo esc_html( $mannmade_tax_r->data_version ); ?></td>
								<td><?php echo esc_html( str_replace( ',', ', ', $mannmade_tax_r->flags ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php MannMade_Tax_Admin::pager( $mannmade_tax_page, $mannmade_tax_pages, $mannmade_tax_per ); ?>
		<?php endif; ?>
	</div>
</div>
