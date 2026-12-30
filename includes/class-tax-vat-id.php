<?php
/**
 * A business buyer's EU VAT number at checkout (program doc T3).
 *
 * In the EU a VAT-registered buyer in another country accounts for the tax
 * itself (reverse charge), so the order carries none, but only when the
 * Commission's VIES service confirms the number. The checkout, classic or
 * block, gets an optional VAT number field for the countries where that can
 * change the tax: charged (MannMade_Tax_Places::charged()), covered by a package
 * whose rules say reverse charge, and not the store's own.
 *
 * The number is confirmed when the checkout sends it (its own address
 * update, before the totals), never while tax is worked out: the tax hooks
 * only read the session's answer. Answers are kept (a confirmed number a
 * day, a refused one an hour). A number VIES refuses, or can't check just
 * then, is a consumer's: tax is charged and the buyer is told why.
 *
 * The order keeps the number, the answer and its date, the evidence the
 * merchant needs for having charged no VAT.
 *
 * @package MannMade\SalesTax
 */

use MannMade\SalesTax\Engine\Address;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MannMade_Tax_Vat_Id { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	const VIES        = 'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number';
	const API         = 'vies';
	/** The block checkout's field id, and the classic one's. */
	const BLOCK_FIELD = 'mannmade-sales-tax/vat-number';
	const FIELD       = 'billing_vat_number';
	const SESSION     = 'mannmade_sales_tax_vat';
	const ORDER_META  = '_mannmade_sales_tax_vat';
	/** New numbers one checkout session may have checked in an hour. */
	const MAX_CHECKS  = 10;

	/** National part of each member state's VAT number, as VIES takes it (Greece is EL there). */
	const FORMATS = array(
		'AT' => 'U\d{8}', 'BE' => '[01]\d{9}', 'BG' => '\d{9,10}', 'CY' => '\d{8}[A-Z]', 'CZ' => '\d{8,10}', 'DE' => '\d{9}', 'DK' => '\d{8}',
		'EE' => '\d{9}', 'ES' => '[A-Z0-9]\d{7}[A-Z0-9]', 'FI' => '\d{8}', 'FR' => '[A-Z0-9]{2}\d{9}', 'GR' => '\d{9}', 'HR' => '\d{11}', 'HU' => '\d{8}',
		'IE' => '(\d{7}[A-Z]{1,2}|\d[A-Z+*]\d{5}[A-Z])', 'IT' => '\d{11}', 'LT' => '(\d{9}|\d{12})', 'LU' => '\d{8}', 'LV' => '\d{11}', 'MT' => '\d{8}',
		'NL' => '[A-Z0-9+*]{12}', 'PL' => '\d{10}', 'PT' => '\d{9}', 'RO' => '\d{2,10}', 'SE' => '\d{12}', 'SI' => '\d{8}', 'SK' => '\d{10}',
	);

	/** @var string[]|null Request memo of countries(). */
	private static $countries;

	/** Hooks the checkout field and the order's record, once calculation is on. */
	public static function init(): void {
		add_filter( 'woocommerce_get_order_item_totals', array( __CLASS__, 'order_totals_row' ), 20, 2 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'admin_order_line' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
		if ( ! MannMade_Tax_Woo::enabled() ) {
			return;
		}
		add_filter( 'woocommerce_billing_fields', array( __CLASS__, 'classic_field' ) );
		add_filter( 'woocommerce_country_locale_field_selectors', array( __CLASS__, 'locale_selector' ) );
		add_filter( 'woocommerce_get_country_locale', array( __CLASS__, 'locale' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'classic_script' ), 20 );
		add_filter( 'woocommerce_form_field', array( __CLASS__, 'status_line' ), 10, 2 );
		add_filter( 'woocommerce_update_order_review_fragments', array( __CLASS__, 'status_fragment' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'classic_update' ) );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'classic_submit' ) );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_to_order' ) );
		add_action( 'woocommerce_init', array( __CLASS__, 'block_field' ) );
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', array( __CLASS__, 'block_update' ) );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( __CLASS__, 'block_update' ) ); // changed, then straight to Place Order
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'save_to_order' ) );
	}

	/**
	 * Countries whose business buyers a confirmed number frees from VAT.
	 *
	 * @return string[]
	 */
	public static function countries(): array {
		if ( self::$countries === null ) {
			self::$countries = array();
			$home            = MannMade_Tax_Store::taxed_as( (string) WC()->countries->get_base_country() );
			foreach ( array_intersect( MannMade_Tax_Places::charged(), array_keys( self::FORMATS ) ) as $country ) {
				$rules = $country === $home ? null : MannMade_Tax_Woo::store()->region_rules( $country, current_time( 'Y-m-d' ) );
				if ( ( $rules['b2b'] ?? '' ) === 'reverse_charge' ) {
					self::$countries[] = $country;
				}
			}
		}
		return self::$countries;
	}

	/* ── The buyer, for the calculator ───────────────────────────────────── */

	/** The session's confirmed buyer when its number belongs to the country taxed; else a consumer. */
	public static function cart_buyer( Address $to ): array {
		return self::buyer( self::session(), $to );
	}

	/** The same from an order's record (admin recalculation, renewals). */
	public static function order_buyer( WC_Order $order, Address $to ): array {
		return self::buyer( (array) $order->get_meta( self::ORDER_META ), $to );
	}

	/** @param array $answer A check()'s answer, or empty. */
	private static function buyer( array $answer, Address $to ): array {
		$valid = ( $answer['status'] ?? '' ) === 'valid' && ( $answer['country'] ?? '' ) === $to->country;
		return array( 'type' => $valid ? 'b2b' : 'b2c', 'tax_id' => $valid ? $answer['number'] : '', 'tax_id_valid' => $valid );
	}

	/** The session's last answer; empty without one. */
	private static function session(): array {
		return function_exists( 'WC' ) && WC()->session ? (array) WC()->session->get( self::SESSION, array() ) : array();
	}

	/* ── Confirming a number ─────────────────────────────────────────────── */

	/** "de 136 695 976" → "136695976"; the country's own prefix is optional. */
	public static function normalize( string $country, string $raw ): string {
		$number = strtoupper( (string) preg_replace( '/[^A-Za-z0-9+*]/', '', $raw ) );
		$prefix = $country === 'GR' ? 'EL' : $country;
		return strpos( $number, $prefix ) === 0 ? substr( $number, 2 ) : $number;
	}

	/**
	 * Takes the number the checkout sent and leaves its answer in the
	 * session: {country, number, status, checked_at}. Status: valid,
	 * invalid, format (not a number of that country), unavailable (VIES or
	 * the member state didn't answer). The same number isn't asked twice.
	 */
	public static function check( string $country, string $raw ): void {
		$session = WC()->session;
		if ( ! $session ) {
			return;
		}
		$country = MannMade_Tax_Store::taxed_as( $country );
		$number  = in_array( $country, self::countries(), true ) ? self::normalize( $country, $raw ) : '';
		if ( $number === '' ) {
			if ( self::session() ) {
				$session->set( self::SESSION, null );
			}
			return;
		}
		$last = self::session();
		if ( ( $last['country'] ?? '' ) === $country && ( $last['number'] ?? '' ) === $number && $last['status'] !== 'unavailable' ) {
			return;
		}
		$status = preg_match( '/^(?:' . self::FORMATS[ $country ] . ')$/', $number ) ? self::status( $country, $number ) : 'format';
		$session->set( self::SESSION, array( 'country' => $country, 'number' => $number, 'status' => $status, 'checked_at' => gmdate( 'c' ) ) );
	}

	/** A well-formed number's status: kept from an earlier check, else asked of VIES. */
	private static function status( string $country, string $number ): string {
		$key  = 'mannmade_tax_vat_' . md5( "$country|$number" );
		$kept = get_transient( $key );
		if ( is_string( $kept ) ) {
			return $kept;
		}
		$hour   = gmdate( 'YmdH' );
		$counts = (array) WC()->session->get( self::SESSION . '_checks', array() );
		$asked  = ( $counts[ $hour ] ?? 0 ) + 1;
		if ( $asked > self::MAX_CHECKS ) {
			return 'unavailable';
		}
		WC()->session->set( self::SESSION . '_checks', array( $hour => $asked ) );
		$status = self::ask( $country, $number );
		set_transient( $key, $status, array( 'valid' => DAY_IN_SECONDS, 'invalid' => HOUR_IN_SECONDS )[ $status ] ?? MINUTE_IN_SECONDS );
		return $status;
	}

	/** One VIES request. Only a plain yes or no counts; anything else is "unavailable". */
	private static function ask( string $country, string $number ): string {
		MannMade_Tax_Throttle::throttle( self::API, array( 'min_gap_ms' => 200 ) );
		$response = wp_remote_post( self::VIES, array(
			'timeout'    => 8,
			'headers'    => array( 'Content-Type' => 'application/json' ),
			'user-agent' => 'MannMade Sales Tax',
			'body'       => wp_json_encode( array( 'countryCode' => $country === 'GR' ? 'EL' : $country, 'vatNumber' => $number ) ),
		) );
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( $code === 429 || $code === 503 ) {
			MannMade_Tax_Throttle::penalize( self::API, (int) wp_remote_retrieve_header( $response, 'retry-after' ) );
		}
		$data = $code === 200 ? json_decode( (string) wp_remote_retrieve_body( $response ), true ) : null;
		if ( ! is_bool( $data['valid'] ?? null ) || ! empty( $data['errorWrappers'] ) ) {
			MannMade_Tax_Log::warn( 'VIES could not check a VAT number; tax is charged.', array( 'country' => $country, 'http' => $code ) );
			return 'unavailable';
		}
		return $data['valid'] ? 'valid' : 'invalid';
	}

	/* ── Classic checkout ────────────────────────────────────────────────── */

	/** The field, under the company name; WooCommerce's locale script shows it only for countries(). */
	public static function classic_field( $fields ) {
		if ( self::countries() ) {
			$fields[ self::FIELD ] = array(
				'label'    => __( 'VAT number (business buyers)', 'mannmade-sales-tax' ),
				'required' => false,
				'class'    => array( 'form-row-wide' ),
				'priority' => 31,
			);
		}
		return $fields;
	}

	/** WooCommerce refreshes the totals for an address field only after a key press there; a VAT number is usually pasted. */
	public static function classic_script(): void {
		if ( self::countries() ) {
			wp_add_inline_script( 'wc-checkout', 'jQuery( function ( $ ) { $( document.body ).on( "change", "#' . self::FIELD . '", function () { $( document.body ).trigger( "update_checkout" ); } ); } );' );
		}
	}

	/** @return string[] Billing countries that show the field: countries() and the places taxed as one of them (Monaco with France). */
	private static function shown_for(): array {
		return array_merge( self::countries(), MannMade_Tax_Store::also_taxed_as( self::countries() ) );
	}

	/** Tells WooCommerce's address script which field the locale's vat_number entry is. */
	public static function locale_selector( $selectors ) {
		return self::countries() ? $selectors + array( 'vat_number' => '#' . self::FIELD . '_field' ) : $selectors;
	}

	/** Hidden everywhere but shown_for(). */
	public static function locale( $locale ) {
		$show = array_flip( self::shown_for() );
		if ( $show ) {
			foreach ( array_keys( WC()->countries->get_countries() ) as $country ) {
				$locale[ $country ]['vat_number'] = array( 'required' => false, 'hidden' => ! isset( $show[ $country ] ) );
			}
		}
		return $locale;
	}

	/** The order review refreshing (the form as a query string). */
	public static function classic_update( $post_data ): void {
		parse_str( (string) $post_data, $form );
		self::check( sanitize_text_field( $form['billing_country'] ?? '' ), sanitize_text_field( $form[ self::FIELD ] ?? '' ) );
	}

	/** Place order: the number as submitted, before WooCommerce works the totals out again. */
	public static function classic_submit(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WC_Checkout::process_checkout() verified the checkout nonce before this action.
		self::check( sanitize_text_field( wp_unslash( $_POST['billing_country'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ?? '' ) ) );
		// phpcs:enable
	}

	/** A line inside the number's own row, under the input, for status_fragment() to fill. */
	public static function status_line( $field, $key ) {
		$end = $key === self::FIELD ? strrpos( $field, '</p>' ) : false;
		return $end === false ? $field : substr_replace( $field, self::status_html(), $end, 0 );
	}

	/** Refreshes the status line with the order review. */
	public static function status_fragment( $fragments ) {
		$fragments['#mannmade-tax-vat-status'] = self::status_html();
		return $fragments;
	}

	/** What became of the number, in the buyer's words. */
	private static function status_html(): string {
		$text = array(
			'valid'       => __( 'VAT number confirmed. No VAT is charged: your business accounts for it (reverse charge).', 'mannmade-sales-tax' ),
			'invalid'     => __( 'The EU\'s VIES service doesn\'t list this VAT number, so VAT is charged.', 'mannmade-sales-tax' ),
			'format'      => __( 'This isn\'t a VAT number of the billing country, so VAT is charged.', 'mannmade-sales-tax' ),
			'unavailable' => __( 'The EU\'s VIES service can\'t check VAT numbers right now, so VAT is charged.', 'mannmade-sales-tax' ),
		)[ self::session()['status'] ?? '' ] ?? '';
		return '<span id="mannmade-tax-vat-status" role="status" style="display:block">' . esc_html( $text ) . '</span>';
	}

	/* ── Block checkout ──────────────────────────────────────────────────── */

	/** The field in the block checkout's address forms, hidden outside shown_for(). */
	public static function block_field(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) || ! self::countries() ) {
			return;
		}
		woocommerce_register_additional_checkout_field( array(
			'id'                         => self::BLOCK_FIELD,
			'label'                      => __( 'VAT number', 'mannmade-sales-tax' ),
			'optionalLabel'              => __( 'VAT number (business buyers)', 'mannmade-sales-tax' ),
			'location'                   => 'address',
			'type'                       => 'text',
			'show_in_order_confirmation' => false, // order_totals_row() says more
			'hidden'                     => array(
				'customer' => array(
					'properties' => array(
						'address' => array(
							'properties' => array(
								'country' => array( 'not' => array( 'enum' => self::shown_for() ) ),
							),
						),
					),
				),
			),
		) );
	}

	/** The block checkout saving the buyer's address, just before it works the totals out. */
	public static function block_update( $customer ): void {
		self::check( (string) $customer->get_billing_country(), (string) $customer->get_meta( '_wc_billing/' . self::BLOCK_FIELD ) );
	}

	/* ── The order ───────────────────────────────────────────────────────── */

	/** Keeps the number and its answer on the order when it belongs to the billing country. */
	public static function save_to_order( $order ): void {
		$answer = self::session();
		if ( $answer && $answer['country'] === MannMade_Tax_Store::taxed_as( (string) $order->get_billing_country() ) ) {
			$order->update_meta_data( self::ORDER_META, $answer );
		} else {
			$order->delete_meta_data( self::ORDER_META );
		}
	}

	/** "DE136695976" for an order whose number was confirmed, else ''. */
	private static function confirmed_number( WC_Order $order ): string {
		$answer = (array) $order->get_meta( self::ORDER_META );
		return ( $answer['status'] ?? '' ) === 'valid' ? ( $answer['country'] === 'GR' ? 'EL' : $answer['country'] ) . $answer['number'] : '';
	}

	/** The reverse-charge statement an EU invoice needs, above the order's total (emails, My Account, confirmation). */
	public static function order_totals_row( $rows, $order ) {
		$number = $order instanceof WC_Order ? self::confirmed_number( $order ) : '';
		if ( $number === '' || (float) $order->get_total_tax() > 0 ) {
			return $rows;
		}
		/* translators: %s: the buyer's VAT number */
		return MannMade_Tax_Woo::insert_before_total( $rows, 'mannmade_tax_vat', __( 'VAT:', 'mannmade-sales-tax' ), sprintf( __( 'Reverse charge, VAT number %s', 'mannmade-sales-tax' ), $number ) );
	}

	/** The number and its answer on the order screen, under the billing address. */
	public static function admin_order_line( $order ): void {
		$answer = (array) $order->get_meta( self::ORDER_META );
		if ( empty( $answer['number'] ) ) {
			return;
		}
		$said = array(
			'valid'       => __( 'confirmed by VIES', 'mannmade-sales-tax' ),
			'invalid'     => __( 'not listed by VIES', 'mannmade-sales-tax' ),
			'format'      => __( 'not a VAT number of that country', 'mannmade-sales-tax' ),
			'unavailable' => __( 'VIES could not check it', 'mannmade-sales-tax' ),
		)[ $answer['status'] ] ?? '';
		printf(
			'<p><strong>%s</strong> %s (%s, %s)</p>',
			esc_html__( 'VAT number:', 'mannmade-sales-tax' ),
			esc_html( ( $answer['country'] === 'GR' ? 'EL' : $answer['country'] ) . $answer['number'] ),
			esc_html( $said ),
			esc_html( wp_date( get_option( 'date_format' ), strtotime( $answer['checked_at'] ) ) )
		);
	}

	/** Suggested wording for the store's privacy policy (Settings → Privacy). */
	public static function privacy_text(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( 'MannMade Sales Tax', '<p>' . esc_html__( 'If you enter a VAT number at checkout, we send it to the European Commission\'s VIES service to confirm it, and keep the number, the answer and its date with your order as tax evidence.', 'mannmade-sales-tax' ) . '</p>' );
		}
	}
}
