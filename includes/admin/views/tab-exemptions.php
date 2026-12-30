<?php
/**
 * Exempt customers: the certificates on file, newest first (paged and sorted
 * in the query), and the form that records one.
 *
 * @package MannMade\SalesTax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included from MannMade_Tax_Admin::render(): these are its local variables, not globals.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own exemptions table, which no WordPress API reads.

global $wpdb;
$mannmade_tax_sorts = array(
	'id'     => 'e.id',
	'name'   => 'u.display_name',
	'reason' => 'e.reason',
	'number' => 'e.certificate',
	'from'   => 'e.starts_on',
	'to'     => "COALESCE(e.expires_on, '9999-12-31')",
);
// phpcs:disable WordPress.Security.NonceVerification -- read-only listing.
$mannmade_tax_by    = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'id';
$mannmade_tax_by    = isset( $mannmade_tax_sorts[ $mannmade_tax_by ] ) ? $mannmade_tax_by : 'id';
$mannmade_tax_dir   = isset( $_GET['order'] ) && strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) === 'asc' ? 'ASC' : 'DESC';
$mannmade_tax_page  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
// phpcs:enable WordPress.Security.NonceVerification
$mannmade_tax_per   = MannMade_Tax_Admin::per_page();
$mannmade_tax_table   = MannMade_Tax_Install::table( 'exemptions' );
$mannmade_tax_total   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $mannmade_tax_table" ); // phpcs:ignore WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name only, from MannMade_Tax_Install::table().
// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from MannMade_Tax_Install::table(); whitelisted column and direction; values are placeholders.
$mannmade_tax_rows    = (array) $wpdb->get_results( $wpdb->prepare(
	"SELECT e.*, u.display_name, u.user_email FROM $mannmade_tax_table e LEFT JOIN {$wpdb->users} u ON u.ID = e.user_id ORDER BY {$mannmade_tax_sorts[ $mannmade_tax_by ]} $mannmade_tax_dir, e.id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL -- whitelisted column and direction.
	$mannmade_tax_per,
	( $mannmade_tax_page - 1 ) * $mannmade_tax_per
) );
$mannmade_tax_pages   = (int) ceil( $mannmade_tax_total / $mannmade_tax_per );
$mannmade_tax_reasons = MannMade_Tax_Exemptions::reasons();
$mannmade_tax_states  = WC()->countries->get_states( 'US' );
$mannmade_tax_here    = array_intersect_key( $mannmade_tax_states, array_flip( MannMade_Tax_Places::us_states() ) );
$mannmade_tax_groups  = array(
	__( 'States with tax data', 'mannmade-sales-tax' ) => $mannmade_tax_here,
	__( 'Other states', 'mannmade-sales-tax' )          => array_diff_key( $mannmade_tax_states, $mannmade_tax_here, array_flip( array( 'AA', 'AE', 'AP' ) ) ),
);
$mannmade_tax_day     = static fn( ?string $day ): string => $day ? wp_date( get_option( 'date_format' ), strtotime( $day . ' 12:00' ) ) : '—';
?>
<div class="mannmade-sales-tax-section">
	<?php MannMade_Tax_Admin::section_head( 'id-alt', __( 'Exemption certificates', 'mannmade-sales-tax' ), __( 'Customers who don\'t pay US sales tax. While a certificate is in force, the customer pays no sales tax on any order in the states it covers, as long as they are signed in.', 'mannmade-sales-tax' ) ); ?>
	<div class="mannmade-sales-tax-section-content" data-mannmade-sales-tax-region>
		<?php if ( ! $mannmade_tax_rows ) : ?>
			<p><?php esc_html_e( 'No certificates yet. Every customer pays the tax due.', 'mannmade-sales-tax' ); ?></p>
		<?php else : ?>
			<?php MannMade_Tax_Admin::pager( $mannmade_tax_page, $mannmade_tax_pages, $mannmade_tax_per ); ?>
			<div class="mannmade-sales-tax-scroll">
				<table class="mannmade-sales-tax-table mannmade-sales-tax-uniform" data-mmi-sort="off" data-mannmade-sales-tax-sort="server">
					<thead>
						<tr>
							<th data-sort-key="id"><?php esc_html_e( 'ID', 'mannmade-sales-tax' ); ?></th>
							<th data-sort-key="name"><?php esc_html_e( 'Customer', 'mannmade-sales-tax' ); ?></th>
							<th><?php esc_html_e( 'States', 'mannmade-sales-tax' ); ?></th>
							<th data-sort-key="reason"><?php esc_html_e( 'Reason', 'mannmade-sales-tax' ); ?></th>
							<th data-sort-key="number"><?php esc_html_e( 'Certificate', 'mannmade-sales-tax' ); ?></th>
							<th data-sort-key="from"><?php esc_html_e( 'From', 'mannmade-sales-tax' ); ?></th>
							<th data-sort-key="to"><?php esc_html_e( 'To', 'mannmade-sales-tax' ); ?></th>
							<th><?php esc_html_e( 'Status', 'mannmade-sales-tax' ); ?></th>
							<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'mannmade-sales-tax' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $mannmade_tax_rows as $mannmade_tax_r ) : ?>
							<?php list( $mannmade_tax_level, $mannmade_tax_text ) = MannMade_Tax_Exemptions::state( $mannmade_tax_r ); ?>
							<tr>
								<td><?php echo esc_html( $mannmade_tax_r->id ); ?></td>
								<td>
									<?php if ( $mannmade_tax_r->user_email === null ) : ?>
										<?php echo esc_html( sprintf( /* translators: %d: user ID */ __( 'Deleted customer %d', 'mannmade-sales-tax' ), $mannmade_tax_r->user_id ) ); ?>
									<?php else : ?>
										<a href="<?php echo esc_url( admin_url( 'user-edit.php?user_id=' . (int) $mannmade_tax_r->user_id ) ); ?>"><?php echo esc_html( $mannmade_tax_r->display_name ); ?></a><br><?php echo esc_html( $mannmade_tax_r->user_email ); ?>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( str_replace( array( 'US-', ',' ), array( '', ', ' ), $mannmade_tax_r->regions ) ); ?></td>
								<td><?php echo esc_html( $mannmade_tax_reasons[ $mannmade_tax_r->reason ] ?? $mannmade_tax_r->reason ); ?></td>
								<td>
									<?php echo esc_html( $mannmade_tax_r->certificate !== '' ? $mannmade_tax_r->certificate : '—' ); ?>
									<?php if ( $mannmade_tax_r->file !== '' ) : ?>
										<br><a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mannmade_sales_tax_exemption_file&id=' . (int) $mannmade_tax_r->id ), MannMade_Tax_Admin::NONCE ) ); ?>"><?php esc_html_e( 'Download copy', 'mannmade-sales-tax' ); ?></a>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $mannmade_tax_day( $mannmade_tax_r->starts_on ) ); ?></td>
								<td><?php echo esc_html( $mannmade_tax_r->expires_on ? $mannmade_tax_day( $mannmade_tax_r->expires_on ) : __( 'No end date', 'mannmade-sales-tax' ) ); ?></td>
								<td><span class="mannmade-sales-tax-badge <?php echo esc_attr( $mannmade_tax_level ); ?>"><?php echo esc_html( $mannmade_tax_text ); ?></span></td>
								<td>
									<?php if ( $mannmade_tax_r->expires_on === null || $mannmade_tax_r->expires_on >= current_time( 'Y-m-d' ) ) : ?>
										<?php MannMade_Tax_Admin::form_open( 'exemption_end' ); ?>
											<input type="hidden" name="id" value="<?php echo esc_attr( $mannmade_tax_r->id ); ?>">
											<button type="submit" class="button button-small" title="<?php esc_attr_e( 'From now on this customer pays tax again. The certificate stays on file.', 'mannmade-sales-tax' ); ?>"><?php esc_html_e( 'End now', 'mannmade-sales-tax' ); ?></button>
										</form>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php MannMade_Tax_Admin::pager( $mannmade_tax_page, $mannmade_tax_pages, $mannmade_tax_per ); ?>
		<?php endif; ?>
	</div>
</div>

<div class="mannmade-sales-tax-section">
	<?php MannMade_Tax_Admin::section_head( 'plus-alt', __( 'Add a certificate', 'mannmade-sales-tax' ), __( 'Check the certificate first: if it isn\'t valid, the state can ask you for the tax. To clear an order the customer already placed, start the certificate on or before that day, then recalculate the order.', 'mannmade-sales-tax' ) ); ?>
	<div class="mannmade-sales-tax-section-content">
		<?php MannMade_Tax_Admin::form_open( 'exemption', true ); ?>
			<div class="mannmade-sales-tax-grid">
				<div class="mannmade-sales-tax-grid-row">
					<label for="mannmade-tax-customer"><?php esc_html_e( 'Customer', 'mannmade-sales-tax' ); ?></label>
					<select id="mannmade-tax-customer" name="user_id" class="wc-customer-search mannmade-sales-tax-field" data-placeholder="<?php esc_attr_e( 'Search by name or email', 'mannmade-sales-tax' ); ?>" data-allow_clear="true" required></select>
				</div>
				<div class="mannmade-sales-tax-grid-row">
					<label for="mannmade-tax-states"><?php esc_html_e( 'States', 'mannmade-sales-tax' ); ?></label>
					<select id="mannmade-tax-states" name="regions[]" multiple class="wc-enhanced-select mannmade-sales-tax-field" data-placeholder="<?php esc_attr_e( 'The states the certificate covers', 'mannmade-sales-tax' ); ?>" required>
						<?php foreach ( array_filter( $mannmade_tax_groups ) as $mannmade_tax_group => $mannmade_tax_list ) : ?>
							<optgroup label="<?php echo esc_attr( $mannmade_tax_group ); ?>">
								<?php foreach ( $mannmade_tax_list as $mannmade_tax_code => $mannmade_tax_name ) : ?>
									<option value="US-<?php echo esc_attr( $mannmade_tax_code ); ?>"><?php echo esc_html( $mannmade_tax_name ); ?></option>
								<?php endforeach; ?>
							</optgroup>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="mannmade-sales-tax-grid-row">
					<label for="mannmade-tax-reason"><?php esc_html_e( 'Reason', 'mannmade-sales-tax' ); ?></label>
					<select id="mannmade-tax-reason" class="mannmade-sales-tax-field" name="reason" required>
						<?php foreach ( $mannmade_tax_reasons as $mannmade_tax_key => $mannmade_tax_label ) : ?>
							<option value="<?php echo esc_attr( $mannmade_tax_key ); ?>"><?php echo esc_html( $mannmade_tax_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="mannmade-sales-tax-grid-row">
					<label for="mannmade-tax-number"><?php esc_html_e( 'Certificate or permit number', 'mannmade-sales-tax' ); ?></label>
					<input type="text" id="mannmade-tax-number" class="mannmade-sales-tax-field" name="certificate" maxlength="64">
				</div>
				<div class="mannmade-sales-tax-grid-row">
					<label for="mannmade-tax-from"><?php esc_html_e( 'From', 'mannmade-sales-tax' ); ?></label>
					<input type="date" id="mannmade-tax-from" class="mannmade-sales-tax-field" name="starts_on" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required>
				</div>
				<div class="mannmade-sales-tax-grid-row">
					<label for="mannmade-tax-to"><?php esc_html_e( 'To (empty: no end date)', 'mannmade-sales-tax' ); ?></label>
					<input type="date" id="mannmade-tax-to" class="mannmade-sales-tax-field" name="expires_on">
				</div>
				<div class="mannmade-sales-tax-grid-row">
					<label for="mannmade-tax-copy"><?php esc_html_e( 'Copy (PDF or picture)', 'mannmade-sales-tax' ); ?></label>
					<input type="file" id="mannmade-tax-copy" name="copy" accept=".pdf,.jpg,.jpeg,.png,.webp">
				</div>
			</div>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Add certificate', 'mannmade-sales-tax' ); ?></button></p>
		</form>
	</div>
</div>
