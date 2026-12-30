<?php
/**
 * Overview: status, data sync, and the explicit enable step.
 *
 * @package MannMade\SalesTax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included from MannMade_Tax_Admin::render(): these are its local variables, not globals.

$mannmade_tax_enabled    = MannMade_Tax_Woo::enabled();
$mannmade_tax_home       = MannMade_Tax_Places::home();
$mannmade_tax_packages   = MannMade_Tax_Places::package_names();
$mannmade_tax_excluded   = MannMade_Tax_Places::excluded();
$mannmade_tax_schemes    = MannMade_Tax_Woo::store()->schemes();
$mannmade_tax_active     = MannMade_Tax_Store::active_versions();
$mannmade_tax_sync       = MannMade_Tax_Packages::status();
$mannmade_tax_source     = MannMade_Tax_Admin::source_state();
$mannmade_tax_alerts     = MannMade_Tax_Nexus::alerts();
$mannmade_tax_manual     = MannMade_Tax_Woo::manual_rates();
$mannmade_tax_exempt     = MannMade_Tax_Exemptions::counts();
$mannmade_tax_allowed    = MannMade_Tax_Packages::allowed();
$mannmade_tax_missing    = array_diff( $mannmade_tax_packages, array_keys( $mannmade_tax_active ) );
?>
<div class="mannmade-sales-tax-section">
	<?php MannMade_Tax_Admin::section_head( 'dashboard', __( 'Status', 'mannmade-sales-tax' ), __( 'Whether tax is being calculated, where, and from which data.', 'mannmade-sales-tax' ) ); ?>
	<div class="mannmade-sales-tax-section-content">
		<div class="mannmade-sales-tax-stats">
			<div class="mannmade-sales-tax-stat <?php echo $mannmade_tax_enabled ? 'success' : 'warning'; ?>">
				<div class="mannmade-sales-tax-stat-label"><?php esc_html_e( 'Calculation', 'mannmade-sales-tax' ); ?></div>
				<div class="mannmade-sales-tax-stat-value"><?php echo $mannmade_tax_enabled ? esc_html__( 'On', 'mannmade-sales-tax' ) : esc_html__( 'Off', 'mannmade-sales-tax' ); ?></div>
			</div>
			<div class="mannmade-sales-tax-stat <?php echo $mannmade_tax_excluded ? 'info' : 'success'; ?>">
				<div class="mannmade-sales-tax-stat-label"><?php esc_html_e( 'Tax charged', 'mannmade-sales-tax' ); ?></div>
				<div class="mannmade-sales-tax-stat-value"><?php echo esc_html( $mannmade_tax_excluded ? sprintf( /* translators: %s: place codes */ __( 'Everywhere with data but %s', 'mannmade-sales-tax' ), implode( ', ', $mannmade_tax_excluded ) ) : __( 'Everywhere with data', 'mannmade-sales-tax' ) ); ?></div>
			</div>
			<div class="mannmade-sales-tax-stat <?php echo $mannmade_tax_missing ? 'warning' : 'info'; ?>">
				<div class="mannmade-sales-tax-stat-label"><?php esc_html_e( 'Tax data', 'mannmade-sales-tax' ); ?></div>
				<div class="mannmade-sales-tax-stat-value"><?php echo esc_html( $mannmade_tax_missing ? sprintf( /* translators: %s: package names */ __( 'Waiting for %s', 'mannmade-sales-tax' ), implode( ', ', $mannmade_tax_missing ) ) : sprintf( /* translators: %d: count */ _n( '%d place loaded', '%d places loaded', count( $mannmade_tax_packages ), 'mannmade-sales-tax' ), count( $mannmade_tax_packages ) ) ); ?></div>
			</div>
			<div class="mannmade-sales-tax-stat <?php echo $mannmade_tax_alerts ? 'warning' : 'success'; ?>">
				<div class="mannmade-sales-tax-stat-label"><a href="<?php echo esc_url( MannMade_Tax_Admin::url( array( 'tab' => 'nexus' ) ) ); ?>"><?php esc_html_e( 'Thresholds crossed', 'mannmade-sales-tax' ); ?></a></div>
				<div class="mannmade-sales-tax-stat-value"><?php echo esc_html( $mannmade_tax_alerts ? implode( ', ', $mannmade_tax_alerts ) : __( 'None', 'mannmade-sales-tax' ) ); ?></div>
			</div>
			<?php if ( $mannmade_tax_exempt['active'] ) : ?>
				<div class="mannmade-sales-tax-stat <?php echo $mannmade_tax_exempt['soon'] ? 'warning' : 'info'; ?>">
					<div class="mannmade-sales-tax-stat-label"><a href="<?php echo esc_url( MannMade_Tax_Admin::url( array( 'tab' => 'exemptions', 'orderby' => 'to', 'order' => 'asc' ) ) ); ?>"><?php esc_html_e( 'Exemption certificates', 'mannmade-sales-tax' ); ?></a></div>
					<div class="mannmade-sales-tax-stat-value"><?php echo esc_html( $mannmade_tax_exempt['soon'] ? sprintf( /* translators: 1: certificates in force, 2: days, 3: certificates that end within them */ __( '%1$d active, %3$d ending within %2$d days', 'mannmade-sales-tax' ), $mannmade_tax_exempt['active'], MannMade_Tax_Exemptions::SOON, $mannmade_tax_exempt['soon'] ) : sprintf( /* translators: %d: count */ __( '%d active', 'mannmade-sales-tax' ), $mannmade_tax_exempt['active'] ) ); ?></div>
				</div>
			<?php endif; ?>
		</div>
		<p><span class="mannmade-sales-tax-badge <?php echo esc_attr( $mannmade_tax_source['level'] ); ?>"><?php echo esc_html( $mannmade_tax_source['text'] ); ?></span></p>
	</div>
</div>

<div class="mannmade-sales-tax-section">
	<?php MannMade_Tax_Admin::section_head( 'update', __( 'Tax data', 'mannmade-sales-tax' ), __( 'Signed data packages: your store\'s own place, and any place you add. Once you turn downloads on, they update daily in the background; a failed update keeps the last good data. Outside the US, a country without data keeps your own WooCommerce rates.', 'mannmade-sales-tax' ) ); ?>
	<div class="mannmade-sales-tax-section-content">
		<?php if ( ! $mannmade_tax_allowed ) : ?>
			<p><strong><?php esc_html_e( 'This plugin needs tax data to work out tax. It contacts no server for it until you turn this on.', 'mannmade-sales-tax' ); ?></strong></p>
			<p>
				<?php
				/* translators: %s: the tax data server's host name */
				echo esc_html( sprintf( __( 'Once on, this site asks %s for new tax data once a day, and when you add a place or click Sync now. Each request sends this site\'s address, the plugin\'s version and the places you need data for. No customer or order data is sent. You can turn it off again here.', 'mannmade-sales-tax' ), (string) wp_parse_url( MannMade_Tax_Packages::server(), PHP_URL_HOST ) ) );
				?>
				<a href="https://opentaxrates.org/terms/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms', 'mannmade-sales-tax' ); ?></a> ·
				<a href="https://mannmade.us/privacy-policy/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy policy', 'mannmade-sales-tax' ); ?></a>
			</p>
			<?php MannMade_Tax_Admin::form_open( 'downloads' ); ?>
				<input type="hidden" name="op" value="on">
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Turn on tax data downloads', 'mannmade-sales-tax' ); ?></button></p>
			</form>
		<?php endif; ?>
		<div class="mannmade-sales-tax-scroll">
			<table class="mannmade-sales-tax-table mannmade-sales-tax-uniform" data-mmi-sort="off">
				<thead><tr><th><?php esc_html_e( 'Place', 'mannmade-sales-tax' ); ?></th><th><?php esc_html_e( 'Data in use', 'mannmade-sales-tax' ); ?></th><th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'mannmade-sales-tax' ); ?></span></th></tr></thead>
				<tbody>
					<tr>
						<td><?php esc_html_e( 'Tax codes, schemes and thresholds', 'mannmade-sales-tax' ); ?></td>
						<td><?php echo isset( $mannmade_tax_active[ MannMade_Tax_Store::GLOBAL_KEY ] ) ? esc_html( $mannmade_tax_active[ MannMade_Tax_Store::GLOBAL_KEY ] ) : '<span class="mannmade-sales-tax-badge warning">' . esc_html__( 'Not loaded yet', 'mannmade-sales-tax' ) . '</span>'; ?></td>
						<td></td>
					</tr>
					<?php foreach ( $mannmade_tax_packages as $mannmade_tax_name ) : ?>
						<?php
						$mannmade_tax_state = MannMade_Tax_Admin::data_state( $mannmade_tax_name, (string) ( $mannmade_tax_active[ $mannmade_tax_name ] ?? '' ), $mannmade_tax_schemes );
						$mannmade_tax_gaps  = MannMade_Tax_Packages::gaps( $mannmade_tax_name );
						?>
						<tr>
							<td><?php echo esc_html( MannMade_Tax_Admin::region_label( $mannmade_tax_name ) ); ?><?php if ( $mannmade_tax_name === $mannmade_tax_home ) : ?> <span class="mannmade-sales-tax-badge info"><?php esc_html_e( 'your store', 'mannmade-sales-tax' ); ?></span><?php endif; ?></td>
							<td><?php if ( $mannmade_tax_state[0] === 'success' ) : ?><?php echo esc_html( $mannmade_tax_state[1] ); ?><?php else : ?><span class="mannmade-sales-tax-badge <?php echo esc_attr( $mannmade_tax_state[0] ); ?>"><?php echo esc_html( $mannmade_tax_state[1] ); ?></span><?php endif; ?>
								<?php if ( $mannmade_tax_gaps ) : ?>
									<details>
										<summary><?php esc_html_e( 'What it doesn\'t cover', 'mannmade-sales-tax' ); ?></summary>
										<ul class="ul-disc">
											<?php foreach ( $mannmade_tax_gaps as $mannmade_tax_gap ) : ?>
												<li><?php echo esc_html( $mannmade_tax_gap ); ?></li>
											<?php endforeach; ?>
										</ul>
									</details>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $mannmade_tax_name !== $mannmade_tax_home ) : ?>
									<?php MannMade_Tax_Admin::form_open( 'data_place' ); ?>
										<input type="hidden" name="region" value="<?php echo esc_attr( $mannmade_tax_name ); ?>">
										<input type="hidden" name="op" value="remove">
										<button type="submit" class="button button-small"><?php esc_html_e( 'Remove', 'mannmade-sales-tax' ); ?></button>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php if ( $mannmade_tax_allowed ) : ?>
		<?php MannMade_Tax_Admin::form_open( 'data_place' ); ?>
			<div class="mannmade-sales-tax-inline-form">
				<label for="mannmade-tax-data-place"><?php esc_html_e( 'Add a place\'s data', 'mannmade-sales-tax' ); ?></label>
				<?php MannMade_Tax_Admin::place_select( 'mannmade-tax-data-place', MannMade_Tax_Admin::region_choices( true ), $mannmade_tax_packages ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Add', 'mannmade-sales-tax' ); ?></button>
			</div>
		</form>
		<?php endif; ?>
		<p>
			<?php
			if ( ! empty( $mannmade_tax_sync['checked_at'] ) ) {
				printf(
					/* translators: 1: time ago, 2: result, 3: message */
					esc_html__( 'Last checked %1$s ago: %2$s. %3$s', 'mannmade-sales-tax' ),
					esc_html( human_time_diff( strtotime( $mannmade_tax_sync['checked_at'] ) ) ),
					esc_html( $mannmade_tax_sync['result'] ),
					esc_html( $mannmade_tax_sync['message'] )
				);
			} else {
				esc_html_e( 'Not checked yet.', 'mannmade-sales-tax' );
			}
			?>
		</p>
		<?php if ( $mannmade_tax_allowed ) : ?>
			<?php MannMade_Tax_Admin::form_open( 'sync' ); ?>
				<button type="submit" class="button"><span class="dashicons dashicons-update"></span> <?php esc_html_e( 'Sync now', 'mannmade-sales-tax' ); ?></button>
			</form>
			<?php if ( ! MannMade_Tax_Packages::is_self_hosted() ) : ?>
				<?php MannMade_Tax_Admin::form_open( 'downloads' ); ?>
					<input type="hidden" name="op" value="off">
					<button type="submit" class="button button-link"><?php esc_html_e( 'Turn off downloads', 'mannmade-sales-tax' ); ?></button>
				</form>
			<?php endif; ?>
		<?php endif; ?>
	</div>
</div>

<?php MannMade_Tax_Admin::unshipped_section( 'overview' ); ?>

<div class="mannmade-sales-tax-section">
	<?php MannMade_Tax_Admin::section_head( 'dismiss', __( 'Don\'t charge tax in…', 'mannmade-sales-tax' ), __( 'Tax is charged at every address the data covers. List a place here and its customers pay no sales tax at all. Whether you owe a place tax, and registering and filing there, are up to you; the Thresholds tab shows where your sales have crossed a state\'s threshold.', 'mannmade-sales-tax' ) ); ?>
	<div class="mannmade-sales-tax-section-content">
		<?php if ( $mannmade_tax_excluded ) : ?>
			<div class="mannmade-sales-tax-scroll">
				<table class="mannmade-sales-tax-table mannmade-sales-tax-uniform" data-mmi-sort="off">
					<thead><tr><th><?php esc_html_e( 'Place', 'mannmade-sales-tax' ); ?></th><th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'mannmade-sales-tax' ); ?></span></th></tr></thead>
					<tbody>
						<?php foreach ( $mannmade_tax_excluded as $mannmade_tax_region ) : ?>
							<tr>
								<td><?php echo esc_html( MannMade_Tax_Admin::region_label( $mannmade_tax_region ) ); ?></td>
								<td>
									<?php MannMade_Tax_Admin::form_open( 'not_charged' ); ?>
										<input type="hidden" name="region" value="<?php echo esc_attr( $mannmade_tax_region ); ?>">
										<input type="hidden" name="op" value="remove">
										<button type="submit" class="button button-small"><?php esc_html_e( 'Charge tax again', 'mannmade-sales-tax' ); ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php else : ?>
			<p><?php esc_html_e( 'None: tax is charged wherever the data covers the address.', 'mannmade-sales-tax' ); ?></p>
		<?php endif; ?>
		<?php MannMade_Tax_Admin::form_open( 'not_charged' ); ?>
			<div class="mannmade-sales-tax-inline-form">
				<label for="mannmade-tax-not-charged"><?php esc_html_e( 'Add a place', 'mannmade-sales-tax' ); ?></label>
				<?php MannMade_Tax_Admin::place_select( 'mannmade-tax-not-charged', MannMade_Tax_Admin::region_choices(), $mannmade_tax_excluded ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Don\'t charge tax there', 'mannmade-sales-tax' ); ?></button>
			</div>
		</form>
	</div>
</div>

<div class="mannmade-sales-tax-section">
	<?php MannMade_Tax_Admin::section_head( 'admin-settings', __( 'Calculation', 'mannmade-sales-tax' ), __( 'Turn MannMade Sales Tax on or off. It decides the tax for US addresses, and for another country once its data has arrived. Everywhere else WooCommerce\'s own tax rates apply.', 'mannmade-sales-tax' ) ); ?>
	<div class="mannmade-sales-tax-section-content">
		<?php if ( $mannmade_tax_enabled ) : ?>
			<p><?php esc_html_e( 'On: every US cart, checkout and order is taxed by MannMade Sales Tax, and so is every one to a country whose data has arrived, except in the places you listed under "Don\'t charge tax in…".', 'mannmade-sales-tax' ); ?></p>
			<?php if ( MannMade_Tax_Woo::rounds_per_line() ) : ?>
				<p><span class="mannmade-sales-tax-badge warning"><?php esc_html_e( 'Rounding', 'mannmade-sales-tax' ); ?></span> <?php esc_html_e( 'WooCommerce is set to round tax on every line, which can charge a customer a cent or more over the combined rate. In WooCommerce > Settings > Tax, tick "Round tax at subtotal level, instead of rounding per line".', 'mannmade-sales-tax' ); ?></p>
			<?php endif; ?>
			<?php MannMade_Tax_Admin::form_open( 'disable' ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Turn off', 'mannmade-sales-tax' ); ?></button>
			</form>
		<?php else : ?>
			<p><?php esc_html_e( 'Turning this on changes these WooCommerce settings:', 'mannmade-sales-tax' ); ?></p>
			<ul class="mannmade-sales-tax-list">
				<li><?php esc_html_e( 'Taxes are enabled, and rounded per order rather than per line (the Streamlined Sales Tax rule).', 'mannmade-sales-tax' ); ?></li>
				<li><?php esc_html_e( 'For US addresses, MannMade Sales Tax replaces the rate table: the customer\'s shipping address decides the tax (billing address for downloads), in every state whose data the store has. A state without data is charged no tax.', 'mannmade-sales-tax' ); ?></li>
				<li><?php esc_html_e( 'Outside the US, MannMade Sales Tax takes over a country once its tax data has arrived. Until then your own WooCommerce rates for it keep applying.', 'mannmade-sales-tax' ); ?></li>
				<li><?php esc_html_e( 'No tax is charged in the places listed under "Don\'t charge tax in…".', 'mannmade-sales-tax' ); ?></li>
				<li><?php esc_html_e( 'If your store charges VAT in the EU, checkout offers a VAT number field. A number a customer enters is sent to the European Commission\'s VIES service to confirm it.', 'mannmade-sales-tax' ); ?></li>
			</ul>
			<?php if ( $mannmade_tax_manual ) : ?>
				<p><?php esc_html_e( 'These manual rates in WooCommerce > Settings > Tax also cover US addresses. They stop applying to US addresses once this is on; you can also delete them:', 'mannmade-sales-tax' ); ?></p>
				<div class="mannmade-sales-tax-scroll">
					<table class="mannmade-sales-tax-table mannmade-sales-tax-uniform" data-mmi-sort="off">
						<thead><tr><th><?php esc_html_e( 'Name', 'mannmade-sales-tax' ); ?></th><th><?php esc_html_e( 'Country', 'mannmade-sales-tax' ); ?></th><th><?php esc_html_e( 'State', 'mannmade-sales-tax' ); ?></th><th><?php esc_html_e( 'Rate', 'mannmade-sales-tax' ); ?></th><th><?php esc_html_e( 'Class', 'mannmade-sales-tax' ); ?></th></tr></thead>
						<tbody>
							<?php foreach ( $mannmade_tax_manual as $mannmade_tax_rate ) : ?>
								<tr>
									<td><?php echo esc_html( $mannmade_tax_rate->tax_rate_name ); ?></td>
									<td><?php echo esc_html( $mannmade_tax_rate->tax_rate_country !== '' ? $mannmade_tax_rate->tax_rate_country : __( 'Any', 'mannmade-sales-tax' ) ); ?></td>
									<td><?php echo esc_html( $mannmade_tax_rate->tax_rate_state !== '' ? $mannmade_tax_rate->tax_rate_state : __( 'Any', 'mannmade-sales-tax' ) ); ?></td>
									<td><?php echo esc_html( rtrim( rtrim( $mannmade_tax_rate->tax_rate, '0' ), '.' ) . '%' ); ?></td>
									<td><?php echo esc_html( $mannmade_tax_rate->tax_rate_class !== '' ? $mannmade_tax_rate->tax_rate_class : __( 'Standard', 'mannmade-sales-tax' ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
			<?php if ( $mannmade_tax_missing ) : ?>
				<p><span class="mannmade-sales-tax-badge warning"><?php esc_html_e( 'Wait for the tax data above to load before turning this on.', 'mannmade-sales-tax' ); ?></span></p>
			<?php endif; ?>
			<?php MannMade_Tax_Admin::form_open( 'enable' ); ?>
				<?php if ( $mannmade_tax_manual ) : ?>
					<p><label><input type="checkbox" name="remove_manual" value="1"> <?php esc_html_e( 'Also delete the manual rates listed above', 'mannmade-sales-tax' ); ?></label></p>
				<?php endif; ?>
				<p><label><input type="checkbox" name="confirm" value="1"> <?php esc_html_e( 'I understand these changes', 'mannmade-sales-tax' ); ?></label></p>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Turn on MannMade Sales Tax', 'mannmade-sales-tax' ); ?></button>
			</form>
		<?php endif; ?>
	</div>
</div>

<?php if ( ! MannMade_Tax_Packages::is_self_hosted() ) : ?>
	<div class="mannmade-sales-tax-section">
		<?php MannMade_Tax_Admin::section_head( 'privacy', __( 'Address check after an order', 'mannmade-sales-tax' ), __( 'Tax is always worked out on this site, and checkout never sends a customer\'s address anywhere. When the data on this site can only place an address by its ZIP code, a paid order can be checked again afterwards against the full street address. That check sends the order\'s address to the tax data server, so it stays off unless you turn it on. A difference is noted on the order; the amount charged never changes by itself.', 'mannmade-sales-tax' ) ); ?>
		<div class="mannmade-sales-tax-section-content">
			<?php MannMade_Tax_Admin::form_open( 'recheck' ); ?>
				<p><label><input type="checkbox" name="recheck" value="1"<?php checked( (bool) MannMade_Tax_Options::get( MannMade_Tax_Ledger::RECHECK_KEY, false ) ); ?>> <?php esc_html_e( 'Check ZIP-only orders against their street address (sends that order\'s address to the tax data server)', 'mannmade-sales-tax' ); ?></label></p>
				<button type="submit" class="button"><?php esc_html_e( 'Save', 'mannmade-sales-tax' ); ?></button>
			</form>
		</div>
	</div>
<?php endif; ?>
