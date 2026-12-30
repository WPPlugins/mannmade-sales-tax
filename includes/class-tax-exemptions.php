<?php
/**
 * Customers who don't pay US sales tax: resellers, charities, governments.
 *
 * The merchant records each certificate a customer gives them (Exemptions
 * tab): the states it covers, why, its number, when it starts and ends, and
 * a copy of it. An order by that customer, signed in, delivered to one of
 * those states on one of those days is charged no sales tax, at checkout, on
 * a recalculated order and on a renewal alike. The order's own date decides,
 * so a certificate that has since run out still explains the orders it
 * covered, and a certificate entered late clears an order recalculated after.
 *
 * US states only: elsewhere an exemption often frees the buyer from one tax
 * and not another (Canada's PST but not its GST).
 *
 * A row is never deleted, only ended: it is the evidence for tax not
 * charged. The copy sits in the private folder and is served only to people
 * who can see this plugin's screens.
 *
 * @package MannMade\SalesTax
 */

use MannMade\SalesTax\Engine\Address;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own exemptions table, which no WordPress API reads or writes.

class MannMade_Tax_Exemptions { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	const FOLDER    = 'tax-certificates';
	const MAX_BYTES = 10 * MB_IN_BYTES;
	const MIMES     = array( 'pdf' => 'application/pdf', 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' );
	/** Days before a certificate runs out that it counts as running out soon. */
	const SOON      = 30;

	/** @var array<int,object[]> Request memo: a customer's certificates. */
	private static $held = array();

	/** Hooks the exemption's line on carts and orders, and the privacy text. */
	public static function init(): void {
		add_filter( 'woocommerce_get_order_item_totals', array( __CLASS__, 'order_totals_row' ), 20, 2 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'admin_order_line' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
		add_action( MannMade_Tax_Nexus::HOOK, array( __CLASS__, 'remind' ), 20 );
		if ( MannMade_Tax_Woo::enabled() ) {
			add_action( 'woocommerce_cart_totals_before_order_total', array( __CLASS__, 'cart_row' ) );
			add_action( 'woocommerce_review_order_before_order_total', array( __CLASS__, 'cart_row' ) );
		}
	}

	/** @return array<string,string> Why a buyer is exempt, as the states' certificates ask it: key => label. */
	public static function reasons(): array {
		return array(
			'resale'        => __( 'Resale', 'mannmade-sales-tax' ),
			'federal'       => __( 'Federal government', 'mannmade-sales-tax' ),
			'state_local'   => __( 'State or local government', 'mannmade-sales-tax' ),
			'tribal'        => __( 'Tribal government', 'mannmade-sales-tax' ),
			'diplomat'      => __( 'Foreign diplomat', 'mannmade-sales-tax' ),
			'charity'       => __( 'Charitable organization', 'mannmade-sales-tax' ),
			'religious'     => __( 'Religious organization', 'mannmade-sales-tax' ),
			'education'     => __( 'Educational organization', 'mannmade-sales-tax' ),
			'agriculture'   => __( 'Agricultural production', 'mannmade-sales-tax' ),
			'manufacturing' => __( 'Industrial production or manufacturing', 'mannmade-sales-tax' ),
			'direct_pay'    => __( 'Direct pay permit', 'mannmade-sales-tax' ),
			'other'         => __( 'Other', 'mannmade-sales-tax' ),
		);
	}

	/* ── Who is exempt, where and when ───────────────────────────────────── */

	/** The certificate that frees a customer from sales tax in a US state on a day, newest first; null without one. */
	public static function covering( int $user_id, string $region, string $date ): ?object {
		global $wpdb;
		if ( ! $user_id || strpos( $region, 'US-' ) !== 0 ) {
			return null;
		}
		if ( ! isset( self::$held[ $user_id ] ) ) {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			self::$held[ $user_id ] = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE user_id = %d ORDER BY id DESC', $user_id ) );
		}
		foreach ( self::$held[ $user_id ] as $row ) {
			if ( $row->starts_on <= $date && ( $row->expires_on === null || $row->expires_on >= $date ) && in_array( $region, explode( ',', $row->regions ), true ) ) {
				return $row;
			}
		}
		return null;
	}

	/** The signed-in shopper's certificate for an address today. */
	public static function cart( Address $to ): ?object {
		$customer = function_exists( 'WC' ) ? WC()->customer : null;
		return $customer ? self::covering( (int) $customer->get_id(), $to->region(), current_time( 'Y-m-d' ) ) : null;
	}

	/** An order's: its customer's, on the day it was placed. */
	public static function order( WC_Order $order, Address $to ): ?object {
		return self::covering( (int) $order->get_customer_id(), $to->region(), MannMade_Tax_Woo::order_date( $order ) );
	}

	/** The certificate that explains why an order carries no tax; null where none was due anyway. */
	private static function explains( WC_Order $order ): ?object {
		if ( ! MannMade_Tax_Woo::enabled() || (float) $order->get_total_tax() > 0 || MannMade_Tax_Ledger::is_marketplace( $order ) ) {
			return null;
		}
		$to = MannMade_Tax_Woo::order_destination( $order, true );
		return $to && self::charged( $to ) ? self::order( $order, $to ) : null;
	}

	/** Whether the store charges tax at an address at all. */
	private static function charged( Address $to ): bool {
		return MannMade_Tax_Woo::decides( $to ) && ! MannMade_Tax_Places::seller()->excludes( $to->region() );
	}

	/* ── Certificates ────────────────────────────────────────────────────── */

	/** The certificates table. */
	private static function table(): string {
		return MannMade_Tax_Install::table( 'exemptions' );
	}

	/** One certificate by its id. */
	public static function get( int $id ): ?object {
		global $wpdb;
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) ) ?: null;
	}

	/**
	 * Records a certificate.
	 *
	 * @param array      $in   user_id, regions (US-WI …), reason, certificate, starts_on, expires_on.
	 * @param array|null $file The copy, as one entry of $_FILES; null or empty without one.
	 * @return int|WP_Error Its id.
	 */
	public static function add( array $in, ?array $file = null ) {
		global $wpdb;
		$user    = get_userdata( (int) ( $in['user_id'] ?? 0 ) );
		$regions = array_values( array_unique( preg_grep( '/^US-[A-Z]{2}$/', (array) ( $in['regions'] ?? array() ) ) ) );
		$starts  = (string) ( $in['starts_on'] ?? '' );
		$starts  = $starts === '' ? current_time( 'Y-m-d' ) : $starts;
		$expires = (string) ( $in['expires_on'] ?? '' );
		if ( ! $user ) {
			return new WP_Error( 'customer', __( 'Choose a customer with an account.', 'mannmade-sales-tax' ) );
		}
		if ( ! $regions ) {
			return new WP_Error( 'states', __( 'Choose at least one state the certificate covers.', 'mannmade-sales-tax' ) );
		}
		if ( ! isset( self::reasons()[ $in['reason'] ?? '' ] ) ) {
			return new WP_Error( 'reason', __( 'Choose the reason on the certificate.', 'mannmade-sales-tax' ) );
		}
		if ( ! self::is_date( $starts ) || ( $expires !== '' && ( ! self::is_date( $expires ) || $expires < $starts ) ) ) {
			return new WP_Error( 'dates', __( 'The certificate has to end on or after the day it starts.', 'mannmade-sales-tax' ) );
		}
		$stored = empty( $file['name'] ) ? '' : self::store_file( $file );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		$saved = $wpdb->insert( self::table(), array(
			'user_id'     => $user->ID,
			'regions'     => implode( ',', $regions ),
			'reason'      => $in['reason'],
			'certificate' => mb_substr( (string) ( $in['certificate'] ?? '' ), 0, 64 ),
			'starts_on'   => $starts,
			'expires_on'  => $expires === '' ? null : $expires,
			'file'        => $stored,
			'created_by'  => get_current_user_id(),
			'created_at'  => current_time( 'mysql', true ),
		) );
		if ( ! $saved ) {
			return new WP_Error( 'save', __( 'The certificate could not be saved.', 'mannmade-sales-tax' ) );
		}
		$id = (int) $wpdb->insert_id; // before the audit log inserts a row of its own
		self::changed( 'tax_exemption.add', $id );
		return $id;
	}

	/** Ends a certificate: from today on the customer pays tax again. One entered today never counted. */
	public static function end( int $id ): bool {
		global $wpdb;
		$row  = self::get( $id );
		$last = current_datetime()->modify( '-1 day' )->format( 'Y-m-d' );
		if ( ! $row || ( $row->expires_on !== null && $row->expires_on <= $last ) ) {
			return false;
		}
		$wpdb->update( self::table(), array( 'expires_on' => $last ), array( 'id' => $id ) );
		self::changed( 'tax_exemption.end', $id );
		return true;
	}

	/** After a change: forgets what the request has read, and leaves an audit record. */
	private static function changed( string $action, int $id ): void {
		self::$held = array();
		MannMade_Tax_Log::record( $action, array( 'object_type' => 'tax_exemption', 'object_id' => $id ) );
	}

	/** A real calendar day, Y-m-d. */
	private static function is_date( string $day ): bool {
		return (bool) preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/', $day, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * Where a certificate stands today.
	 *
	 * @return array{0:string,1:string} badge level, text
	 */
	public static function state( object $row ): array {
		$today = current_time( 'Y-m-d' );
		if ( $row->expires_on !== null && $row->expires_on < $today ) {
			return array( 'info', __( 'Ended', 'mannmade-sales-tax' ) );
		}
		if ( $row->starts_on > $today ) {
			return array( 'info', __( 'Not started', 'mannmade-sales-tax' ) );
		}
		if ( $row->expires_on !== null && $row->expires_on <= self::soon() ) {
			return array( 'warning', __( 'Ends soon', 'mannmade-sales-tax' ) );
		}
		return array( 'success', __( 'Active', 'mannmade-sales-tax' ) );
	}

	/** The last day that counts as soon. */
	private static function soon(): string {
		return current_datetime()->modify( '+' . self::SOON . ' days' )->format( 'Y-m-d' );
	}

	/** @return array{active:int,soon:int} Certificates in force today, and those of them that end soon. */
	public static function counts(): array {
		global $wpdb;
		$today = current_time( 'Y-m-d' );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from self::table() (fixed name); values are placeholders.
		$row   = $wpdb->get_row( $wpdb->prepare(
			'SELECT COUNT(*) AS active, SUM(expires_on <= %s) AS soon FROM ' . self::table() . ' WHERE starts_on <= %s AND (expires_on IS NULL OR expires_on >= %s)', // phpcs:ignore WordPress.DB.PreparedSQL -- table name only.
			self::soon(),
			$today,
			$today
		) );
		return array( 'active' => (int) ( $row->active ?? 0 ), 'soon' => (int) ( $row->soon ?? 0 ) );
	}

	/**
	 * Daily, after the nexus monitor: one standing notice while certificates
	 * that end soon have no successor. Without one the customer pays tax
	 * again from the day after, which nobody would have told the merchant.
	 */
	public static function remind(): void {
		global $wpdb;
		if ( ! class_exists( 'MMI_Notifications' ) ) {
			return;
		}
		$lines = array();
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from self::table() (fixed name); values are placeholders.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT e.*, u.display_name FROM ' . self::table() . " e JOIN {$wpdb->users} u ON u.ID = e.user_id WHERE e.expires_on BETWEEN %s AND %s ORDER BY e.expires_on LIMIT 100", // phpcs:ignore WordPress.DB.PreparedSQL -- table name only.
			current_time( 'Y-m-d' ),
			self::soon()
		) ) as $row ) {
			$after = gmdate( 'Y-m-d', strtotime( $row->expires_on . ' +1 day' ) );
			$open  = array_filter( explode( ',', $row->regions ), static fn( $region ) => ! self::covering( (int) $row->user_id, $region, $after ) );
			if ( $open ) {
				/* translators: 1: customer, 2: states, 3: date */
				$lines[] = sprintf( __( '%1$s (%2$s): ends %3$s', 'mannmade-sales-tax' ), $row->display_name, str_replace( 'US-', '', implode( ', ', $open ) ), wp_date( get_option( 'date_format' ), strtotime( $row->expires_on . ' 12:00' ) ) );
			}
		}
		if ( ! $lines ) {
			MMI_Notifications::resolve( 'mannmade-sales-tax', 'exemptions-ending' );
			return;
		}
		MMI_Notifications::notify( array(
			'source'   => 'mannmade-sales-tax',
			'key'      => 'exemptions-ending',
			'severity' => 'warning',
			/* translators: %d: count */
			'title'    => sprintf( _n( '%d sales tax exemption certificate ends soon', '%d sales tax exemption certificates end soon', count( $lines ), 'mannmade-sales-tax' ), count( $lines ) ),
			'body'     => implode( "\n\n", $lines ) . "\n\n" . __( 'After that day these customers pay sales tax again. Ask them for a new certificate and add it under Sales Tax, Exemptions.', 'mannmade-sales-tax' ),
			'url'      => admin_url( 'admin.php?page=mannmade-sales-tax&tab=exemptions&orderby=to&order=asc' ),
		) );
	}

	/* ── The copy of a certificate ───────────────────────────────────────── */

	/** @return string|WP_Error Its name in the private folder. */
	private static function store_file( array $file ) {
		if ( (int) $file['error'] !== UPLOAD_ERR_OK || (int) $file['size'] > self::MAX_BYTES ) {
			/* translators: %s: size, such as "10 MB" */
			return new WP_Error( 'upload', sprintf( __( 'The file didn\'t arrive. It can be %s at most.', 'mannmade-sales-tax' ), size_format( min( self::MAX_BYTES, wp_max_upload_size() ) ) ) );
		}
		$type = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], self::MIMES );
		if ( ! $type['ext'] || ! $type['type'] ) {
			return new WP_Error( 'type', __( 'A certificate\'s copy has to be a PDF, JPEG, PNG or WebP file.', 'mannmade-sales-tax' ) );
		}
		$dir  = MannMade_Tax_Files::private_dir( self::FOLDER );
		$name = bin2hex( random_bytes( 16 ) ) . '.' . $type['ext'];
		if ( $dir === '' ) {
			return new WP_Error( 'store', __( 'The file could not be stored on this site.', 'mannmade-sales-tax' ) );
		}
		// WordPress's own upload handling, pointed at the private folder under a random name.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$to_private = static function ( array $uploads ) use ( $dir ): array {
			return array_merge( $uploads, array( 'path' => untrailingslashit( $dir ), 'url' => '', 'subdir' => '', 'error' => false ) );
		};
		add_filter( 'upload_dir', $to_private );
		$moved = wp_handle_upload( $file, array(
			'test_form'                => false,
			'mimes'                    => self::MIMES,
			'unique_filename_callback' => static fn(): string => $name,
		) );
		remove_filter( 'upload_dir', $to_private );
		if ( ! empty( $moved['error'] ) || empty( $moved['file'] ) || basename( (string) $moved['file'] ) !== $name ) {
			return new WP_Error( 'store', __( 'The file could not be stored on this site.', 'mannmade-sales-tax' ) );
		}
		return $name;
	}

	/** Sends a certificate's copy and exits; false when there is none. */
	public static function download( int $id ): bool {
		$row  = self::get( $id );
		$dir  = realpath( MannMade_Tax_Files::private_dir( self::FOLDER ) );
		$path = $row && $row->file !== '' && $dir ? realpath( $dir . '/' . $row->file ) : false;
		if ( ! $path || strpos( $path, $dir . DIRECTORY_SEPARATOR ) !== 0 ) {
			return false;
		}
		MannMade_Tax_Log::record( 'export.download', array( 'object_type' => 'tax_exemption', 'object_id' => $id ) );
		nocache_headers();
		header( 'Content-Type: ' . ( wp_check_filetype( $path, self::MIMES )['type'] ?: 'application/octet-stream' ) );
		header( 'Content-Disposition: attachment; filename="exemption-certificate-' . $id . '.' . pathinfo( $path, PATHINFO_EXTENSION ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams one small file.
		exit;
	}

	/* ── What the buyer and the merchant see ─────────────────────────────── */

	/** "Tax: Exempt" in the classic cart and checkout, where WooCommerce may show no tax line at all. */
	public static function cart_row(): void {
		$customer = WC()->customer;
		$to       = $customer ? MannMade_Tax_Woo::customer_destination( $customer, WC()->cart->needs_shipping() ) : null;
		if ( $to && self::charged( $to ) && self::cart( $to ) ) {
			printf( '<tr class="mannmade-tax-exempt"><th>%1$s</th><td data-title="%1$s">%2$s</td></tr>', esc_attr__( 'Sales tax', 'mannmade-sales-tax' ), esc_html__( 'Exempt (certificate on file)', 'mannmade-sales-tax' ) );
		}
	}

	/** The same above an order's total: emails, My Account, the confirmation. */
	public static function order_totals_row( $rows, $order ) {
		$row = $order instanceof WC_Order ? self::explains( $order ) : null;
		return $row ? MannMade_Tax_Woo::insert_before_total( $rows, 'mannmade_tax_exempt', __( 'Sales tax:', 'mannmade-sales-tax' ), self::exempt_text( $row ) ) : $rows;
	}

	/** "Exempt, certificate 456-1029". */
	private static function exempt_text( object $row ): string {
		return $row->certificate === ''
			? __( 'Exempt (certificate on file)', 'mannmade-sales-tax' )
			/* translators: %s: the certificate's number */
			: sprintf( __( 'Exempt, certificate %s', 'mannmade-sales-tax' ), $row->certificate );
	}

	/** Why an order has no tax, on the order screen. */
	public static function admin_order_line( $order ): void {
		$row = $order instanceof WC_Order ? self::explains( $order ) : null;
		if ( $row ) {
			printf( '<p><strong>%s</strong> %s (%s)</p>', esc_html__( 'Sales tax:', 'mannmade-sales-tax' ), esc_html( self::exempt_text( $row ) ), esc_html( self::reasons()[ $row->reason ] ?? $row->reason ) );
		}
	}

	/** Suggested wording for the store's privacy policy (Settings → Privacy). */
	public static function privacy_text(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( 'MannMade Sales Tax: exemption certificates', '<p>' . esc_html__( 'If you buy without sales tax, we keep your exemption certificate, its number and the states it covers for as long as tax law makes us prove why no tax was charged.', 'mannmade-sales-tax' ) . '</p>' );
		}
	}
}
