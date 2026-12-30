<?php
/**
 * Jurisdictions in the states whose data the store keeps, today's rates, coverage, and an
 * address check that runs the same local calculation checkout uses.
 *
 * @package MannMade\SalesTax
 */

use MannMade\SalesTax\Engine\Address;
use MannMade\SalesTax\Engine\Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included from MannMade_Tax_Admin::render(): these are its local variables, not globals.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own jurisdictions table, which no WordPress API reads.

global $wpdb;
$mannmade_tax_store = MannMade_Tax_Woo::store();
$mannmade_tax_today = current_time( 'Y-m-d' );
// phpcs:disable WordPress.Security.NonceVerification -- read-only address check.
$mannmade_tax_q = array(
	'line1' => isset( $_GET['line1'] ) ? sanitize_text_field( wp_unslash( $_GET['line1'] ) ) : '',
	'city'  => isset( $_GET['city'] ) ? sanitize_text_field( wp_unslash( $_GET['city'] ) ) : '',
	'state' => isset( $_GET['state'] ) ? strtoupper( sanitize_key( wp_unslash( $_GET['state'] ) ) ) : '',
	'zip'   => isset( $_GET['zip'] ) ? sanitize_text_field( wp_unslash( $_GET['zip'] ) ) : '',
	'code'  => isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '',
);
// phpcs:enable WordPress.Security.NonceVerification
$mannmade_tax_result = null;
if ( $mannmade_tax_q['state'] !== '' && $mannmade_tax_q['zip'] !== '' ) {
	$mannmade_tax_req    = ( new Request( MannMade_Tax_Woo::origin(), new Address( 'US', $mannmade_tax_q['state'], $mannmade_tax_q['zip'], $mannmade_tax_q['city'], $mannmade_tax_q['line1'] ), $mannmade_tax_today ) )->add_line( 'item', 100.0, $mannmade_tax_q['code'] );
	$mannmade_tax_result = MannMade_Tax_Woo::calculator()->calculate( $mannmade_tax_req );
}
$mannmade_tax_precision = array(
	'rooftop' => __( 'geocoded address', 'mannmade-sales-tax' ),
	'address' => __( 'street address range', 'mannmade-sales-tax' ),
	'zip4'    => __( 'ZIP+4', 'mannmade-sales-tax' ),
	'zip5'    => __( '5-digit ZIP', 'mannmade-sales-tax' ),
	'state'   => __( 'state only', 'mannmade-sales-tax' ),
	'none'    => '—',
);
?>
<div class="mannmade-sales-tax-section">
	<?php MannMade_Tax_Admin::section_head( 'search', __( 'Check an address', 'mannmade-sales-tax' ), __( 'Tax on a $100 item at any US address, calculated exactly as checkout does it.', 'mannmade-sales-tax' ) ); ?>
	<div class="mannmade-sales-tax-section-content">
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="mannmade-sales-tax-inline-form">
			<input type="hidden" name="page" value="<?php echo esc_attr( MannMade_Tax_Admin::PAGE_SLUG ); ?>">
			<input type="hidden" name="tab" value="jurisdictions">
			<input type="text" name="line1" placeholder="<?php esc_attr_e( 'Street address', 'mannmade-sales-tax' ); ?>" value="<?php echo esc_attr( $mannmade_tax_q['line1'] ); ?>">
			<input type="text" name="city" placeholder="<?php esc_attr_e( 'City', 'mannmade-sales-tax' ); ?>" value="<?php echo esc_attr( $mannmade_tax_q['city'] ); ?>">
			<input type="text" name="state" placeholder="WI" maxlength="2" size="3" value="<?php echo esc_attr( $mannmade_tax_q['state'] ); ?>">
			<input type="text" name="zip" placeholder="<?php esc_attr_e( 'ZIP', 'mannmade-sales-tax' ); ?>" size="10" value="<?php echo esc_attr( $mannmade_tax_q['zip'] ); ?>">
			<select name="code">
				<?php foreach ( MannMade_Tax_Product_Fields::options( __( 'General goods', 'mannmade-sales-tax' ) ) as $mannmade_tax_c => $mannmade_tax_l ) : ?>
					<option value="<?php echo esc_attr( $mannmade_tax_c ); ?>" <?php selected( $mannmade_tax_q['code'], $mannmade_tax_c ); ?>><?php echo esc_html( $mannmade_tax_l ); ?></option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Calculate', 'mannmade-sales-tax' ); ?></button>
		</form>
		<?php if ( $mannmade_tax_result ) : ?>
			<?php if ( $mannmade_tax_result['reason'] !== '' ) : ?>
				<p><span class="mannmade-sales-tax-badge warning"><?php echo esc_html( array(
					'excluded'       => __( 'No tax: this place is on your "Don\'t charge tax in…" list.', 'mannmade-sales-tax' ),
					'no_data'        => __( 'No tax data for this place yet.', 'mannmade-sales-tax' ),
					'no_address'     => __( 'The address is incomplete.', 'mannmade-sales-tax' ),
				)[ $mannmade_tax_result['reason'] ] ?? $mannmade_tax_result['reason'] ); ?></span></p>
			<?php else : ?>
				<p>
					<?php
					printf(
						/* translators: 1: tax amount, 2: how the address was placed, 3: data version */
						esc_html__( 'Tax %1$s, placed by %2$s, using %3$s.', 'mannmade-sales-tax' ),
						wp_kses_post( wc_price( $mannmade_tax_result['total_tax'] ) ),
						esc_html( $mannmade_tax_precision[ $mannmade_tax_result['precision'] ] ?? $mannmade_tax_result['precision'] ),
						esc_html( $mannmade_tax_result['data_version'] )
					);
					if ( in_array( 'ambiguous_zip', $mannmade_tax_result['flags'], true ) ) {
						echo ' <span class="mannmade-sales-tax-badge warning">' . esc_html__( 'This ZIP spans more than one rate; a full street address settles it.', 'mannmade-sales-tax' ) . '</span>';
					}
					?>
				</p>
				<div class="mannmade-sales-tax-scroll">
					<table class="mannmade-sales-tax-table mannmade-sales-tax-uniform" data-mmi-sort="off">
						<thead><tr><th><?php esc_html_e( 'Jurisdiction', 'mannmade-sales-tax' ); ?></th><th><?php esc_html_e( 'Type', 'mannmade-sales-tax' ); ?></th><th><?php esc_html_e( 'Rate', 'mannmade-sales-tax' ); ?></th><th><?php esc_html_e( 'Tax', 'mannmade-sales-tax' ); ?></th></tr></thead>
						<tbody>
							<?php foreach ( $mannmade_tax_result['jurisdictions'] as $mannmade_tax_j ) : ?>
								<tr>
									<td><?php echo esc_html( $mannmade_tax_j['name'] ); ?></td>
									<td><?php echo esc_html( $mannmade_tax_j['type'] ); ?></td>
									<td><?php echo esc_html( round( $mannmade_tax_j['rate'] * 100, 4 ) . '%' ); ?></td>
									<td><?php echo wp_kses_post( wc_price( $mannmade_tax_j['tax'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		<?php endif; ?>
	</div>
</div>

<?php
// Every kept state's jurisdictions and rates in one batch, split by state below.
$mannmade_tax_vers = array();
$mannmade_tax_keys = array();
foreach ( MannMade_Tax_Places::us_states() as $mannmade_tax_state ) {
	$mannmade_tax_vers[ $mannmade_tax_state ] = $mannmade_tax_store->version( "US-$mannmade_tax_state" );
	$mannmade_tax_keys[ $mannmade_tax_store->key( "US-$mannmade_tax_state" ) ] = $mannmade_tax_vers[ $mannmade_tax_state ];
}
$mannmade_tax_active = array_filter( $mannmade_tax_keys, 'strlen' );
$mannmade_tax_ids    = array( array(), array() ); // [the store's own state, states it ships into]
if ( $mannmade_tax_active ) {
	// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
	$mannmade_tax_rows = (array) $wpdb->get_results( $wpdb->prepare(
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		'SELECT state, ver, id FROM ' . MannMade_Tax_Install::table( 'jurisdictions' )
		. ' WHERE state IN (' . implode( ',', array_fill( 0, count( $mannmade_tax_active ), '%s' ) ) . ')'
		. ' AND ver IN (' . implode( ',', array_fill( 0, count( $mannmade_tax_active ), '%s' ) ) . ')',
		array_merge( array_keys( $mannmade_tax_active ), array_values( $mannmade_tax_active ) )
	) );
	foreach ( $mannmade_tax_rows as $mannmade_tax_row ) {
		if ( $mannmade_tax_active[ $mannmade_tax_row->state ] === $mannmade_tax_row->ver ) {
			$mannmade_tax_ids[ (int) MannMade_Tax_Woo::ships_from_outside( $mannmade_tax_row->state ) ][] = $mannmade_tax_row->id;
		}
	}
}
$mannmade_tax_all_meta = $mannmade_tax_store->jurisdictions( array_merge( ...$mannmade_tax_ids ) );
$mannmade_tax_rates    = $mannmade_tax_store->rates( $mannmade_tax_ids[0], $mannmade_tax_today ) + $mannmade_tax_store->rates( $mannmade_tax_ids[1], $mannmade_tax_today, true );
?>
<?php foreach ( $mannmade_tax_vers as $mannmade_tax_state => $mannmade_tax_ver ) : ?>
	<?php
	$mannmade_tax_meta = array_filter( $mannmade_tax_all_meta, static function ( $j ) use ( $mannmade_tax_state ) {
		return $j['state'] === $mannmade_tax_state;
	} );
	uasort( $mannmade_tax_meta, static function ( $a, $b ) {
		return array( MannMade_Tax_Woo::TYPE_ORDER[ $a['type'] ] ?? 9, $a['name'] ) <=> array( MannMade_Tax_Woo::TYPE_ORDER[ $b['type'] ] ?? 9, $b['name'] );
	} );
	?>
	<div class="mannmade-sales-tax-section">
		<?php
		MannMade_Tax_Admin::section_head(
			'location',
			/* translators: %s: state code */
			sprintf( __( '%s jurisdictions', 'mannmade-sales-tax' ), $mannmade_tax_state ),
			/* translators: %s: data version */
			$mannmade_tax_ver !== '' ? sprintf( __( 'The rates you charge today, from %s. Coverage A: official address-level data.', 'mannmade-sales-tax' ), $mannmade_tax_ver ) : __( 'Waiting for this state\'s data.', 'mannmade-sales-tax' )
		);
		?>
		<div class="mannmade-sales-tax-section-content">
			<div class="mannmade-sales-tax-scroll">
				<table class="mannmade-sales-tax-table mannmade-sales-tax-uniform" data-mmi-sort="off">
					<thead><tr><th><?php esc_html_e( 'Name', 'mannmade-sales-tax' ); ?></th><th><?php esc_html_e( 'Type', 'mannmade-sales-tax' ); ?></th><th><?php esc_html_e( 'Code', 'mannmade-sales-tax' ); ?></th><th><?php esc_html_e( 'Rate today', 'mannmade-sales-tax' ); ?></th><th><?php esc_html_e( 'Coverage', 'mannmade-sales-tax' ); ?></th></tr></thead>
					<tbody>
						<?php foreach ( $mannmade_tax_meta as $mannmade_tax_id => $mannmade_tax_j ) : ?>
							<tr>
								<td><?php echo esc_html( $mannmade_tax_j['name'] ); ?></td>
								<td><?php echo esc_html( $mannmade_tax_j['type'] ); ?></td>
								<td><?php echo esc_html( $mannmade_tax_j['code'] ); ?></td>
								<td data-sort-value="<?php echo esc_attr( $mannmade_tax_rates[ $mannmade_tax_id ] ?? 0 ); ?>"><?php echo esc_html( isset( $mannmade_tax_rates[ $mannmade_tax_id ] ) ? round( $mannmade_tax_rates[ $mannmade_tax_id ] * 100, 4 ) . '%' : __( 'not yet in effect', 'mannmade-sales-tax' ) ); ?></td>
								<td><?php echo esc_html( $mannmade_tax_j['coverage'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</div>
	</div>
<?php endforeach; ?>
