<?php
/**
 * Tax codes: the code tree with its crosswalk to other engines' codes,
 * how many products use each, and category defaults.
 *
 * @package MannMade\SalesTax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included from MannMade_Tax_Admin::render(): these are its local variables, not globals.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own codes table and a per-code product count, which no WordPress API offers.

global $wpdb;
$mannmade_tax_ver    = MannMade_Tax_Store::active_versions()[ MannMade_Tax_Store::GLOBAL_KEY ] ?? '';
// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
$mannmade_tax_codes  = $mannmade_tax_ver === '' ? array() : (array) $wpdb->get_results( $wpdb->prepare( 'SELECT code, parent, name, avalara, taxjar, stripe FROM ' . MannMade_Tax_Install::table( 'codes' ) . " WHERE state = '' AND ver = %s ORDER BY code", $mannmade_tax_ver ) );
$mannmade_tax_counts = array();
foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_value AS code, COUNT(*) AS n FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' GROUP BY meta_value LIMIT 200", MannMade_Tax_Woo::CODE_META ) ) as $mannmade_tax_r ) {
	$mannmade_tax_counts[ $mannmade_tax_r->code ] = (int) $mannmade_tax_r->n;
}
$mannmade_tax_default = (string) MannMade_Tax_Options::get( 'mannmade_sales_tax_default_code', '' );
$mannmade_tax_cats    = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'orderby' => 'name' ) );
$mannmade_tax_options = MannMade_Tax_Product_Fields::options( __( 'None', 'mannmade-sales-tax' ) );
?>
<div class="mannmade-sales-tax-section">
	<?php MannMade_Tax_Admin::section_head( 'tag', __( 'Tax codes', 'mannmade-sales-tax' ), __( 'What kind of item a product is for sales tax. A product without a code uses its category default, then the choice below for products that aren\'t shipped, then the default code. Each code lists its equivalent in other tax engines.', 'mannmade-sales-tax' ) ); ?>
	<div class="mannmade-sales-tax-section-content">
		<?php if ( ! $mannmade_tax_codes ) : ?>
			<p><?php esc_html_e( 'The code list arrives with the first data sync.', 'mannmade-sales-tax' ); ?></p>
		<?php else : ?>
			<div class="mannmade-sales-tax-scroll">
				<table class="mannmade-sales-tax-table mannmade-sales-tax-uniform" data-mmi-sort="off">
					<thead><tr><th><?php esc_html_e( 'Code', 'mannmade-sales-tax' ); ?></th><th><?php esc_html_e( 'Name', 'mannmade-sales-tax' ); ?></th><th><?php esc_html_e( 'Products', 'mannmade-sales-tax' ); ?></th><th>Stripe</th><th>TaxJar</th><th>Avalara</th></tr></thead>
					<tbody>
						<?php foreach ( $mannmade_tax_codes as $mannmade_tax_c ) : ?>
							<tr>
								<td><code><?php echo esc_html( $mannmade_tax_c->code ); ?></code><?php echo $mannmade_tax_c->code === $mannmade_tax_default ? ' <span class="mannmade-sales-tax-badge info">' . esc_html__( 'default', 'mannmade-sales-tax' ) . '</span>' : ''; ?></td>
								<td><?php echo esc_html( $mannmade_tax_c->name ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $mannmade_tax_counts[ $mannmade_tax_c->code ] ?? 0 ) ); ?></td>
								<td><code><?php echo esc_html( $mannmade_tax_c->stripe ); ?></code></td>
								<td><code><?php echo esc_html( $mannmade_tax_c->taxjar ); ?></code></td>
								<td><code><?php echo esc_html( $mannmade_tax_c->avalara ); ?></code></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</div>
</div>

<?php MannMade_Tax_Admin::unshipped_section( 'codes' ); ?>

<div class="mannmade-sales-tax-section">
	<?php MannMade_Tax_Admin::section_head( 'category', __( 'Category defaults', 'mannmade-sales-tax' ), __( 'Give a whole product category a code, e.g. "Prewritten software, delivered electronically" for a downloads category. A product\'s own code always wins.', 'mannmade-sales-tax' ) ); ?>
	<div class="mannmade-sales-tax-section-content">
		<?php MannMade_Tax_Admin::form_open( 'category_code' ); ?>
			<div class="mannmade-sales-tax-inline-form">
				<?php // audit-ok: a standalone WordPress.org plugin has no shared term picker; the options are indented by depth (MannMade_Tax_Admin::term_tree()). ?>
				<select name="term_id" class="mannmade-sales-tax-term-select" aria-label="<?php esc_attr_e( 'Category', 'mannmade-sales-tax' ); ?>">
					<?php foreach ( is_wp_error( $mannmade_tax_cats ) ? array() : MannMade_Tax_Admin::term_tree( $mannmade_tax_cats ) as $mannmade_tax_node ) : ?>
						<?php $mannmade_tax_t = $mannmade_tax_node['term']; ?>
						<?php $mannmade_tax_tc = (string) get_term_meta( $mannmade_tax_t->term_id, MannMade_Tax_Woo::CODE_META, true ); ?>
						<option value="<?php echo esc_attr( $mannmade_tax_t->term_id ); ?>" data-depth="<?php echo (int) $mannmade_tax_node['depth']; ?>"><?php echo esc_html( str_repeat( '— ', (int) $mannmade_tax_node['depth'] ) . $mannmade_tax_t->name . ( $mannmade_tax_tc !== '' ? " ($mannmade_tax_tc)" : '' ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<select name="code">
					<?php foreach ( $mannmade_tax_options as $mannmade_tax_c => $mannmade_tax_l ) : ?>
						<option value="<?php echo esc_attr( $mannmade_tax_c ); ?>"><?php echo esc_html( $mannmade_tax_l ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Save default', 'mannmade-sales-tax' ); ?></button>
			</div>
		</form>
	</div>
</div>
