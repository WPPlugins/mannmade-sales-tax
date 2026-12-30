<?php
/**
 * A buyer's statement that a purchase is for a business to use (program doc
 * T15). Connecticut taxes software a business downloads for its own use at
 * 1% instead of 6.35%, Maryland at 3% instead of 6%: taxability rows for
 * 'business' (DataSource::WHO).
 *
 * The states leave the proof to the buyer's word, but ask the seller to keep
 * it: the business's name, the name and title of the person ordering, and
 * that the buyer is a business (Connecticut SN 2019(8)). So the checkout,
 * classic or block, asks for a tick, the business's name and the buyer's
 * title, and the rate applies only with all three. They are asked only when
 * something in the cart has a business rate at the billing address.
 *
 * The order keeps the statement: recalculation, renewals and the ledger read
 * it from there.
 *
 * @package MannMade\SalesTax
 */

use MannMade\SalesTax\Engine\Address;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MannMade_Tax_Business_Use { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	const SESSION    = 'mannmade_sales_tax_business';
	const ORDER_META = '_mannmade_sales_tax_business';
	/** The classic checkout's field names by part; the block checkout's are 'mannmade-sales-tax/business-<part>'. */
	const FIELDS     = array( 'use' => 'billing_business_use', 'name' => 'billing_business_name', 'title' => 'billing_business_title' );
	const BLOCK      = 'mannmade-sales-tax/business-';
	/** The cart's entry in the Store API, which the block checkout's conditions read. */
	const CART_DATA  = 'mannmade-sales-tax';

	/** Hooks the checkout fields and the order's record, once calculation is on. */
	public static function init(): void {
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'admin_order_line' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
		if ( ! MannMade_Tax_Woo::enabled() ) {
			return;
		}
		add_filter( 'woocommerce_admin_billing_fields', array( __CLASS__, 'admin_fields' ), 10, 2 );
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'classic_fields' ) );
		add_filter( 'woocommerce_form_field', array( __CLASS__, 'classic_label' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'classic_script' ), 20 );
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'classic_update' ) );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'classic_submit' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'classic_validate' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_to_order' ) );
		add_action( 'woocommerce_init', array( __CLASS__, 'block_fields' ) );
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', array( __CLASS__, 'block_update' ) );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( __CLASS__, 'block_update' ) ); // changed, then straight to Place Order
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'save_to_order' ) );
	}

	/* ── Where a business rate exists ────────────────────────────────────── */

	/**
	 * Places the store charges tax in whose data has a rate for business
	 * buyers: region => its tax codes.
	 *
	 * @return array<string,string[]>
	 */
	private static function rates(): array {
		$codes = MannMade_Tax_Woo::store()->business_codes( current_time( 'Y-m-d' ) );
		return $codes ? array_intersect_key( $codes, array_flip( MannMade_Tax_Places::charged() ) ) : array();
	}

	/** @return string[] The regions where something in the cart has a business rate. */
	public static function cart_regions(): array {
		$rates = function_exists( 'WC' ) && WC()->cart ? self::rates() : array();
		if ( ! $rates ) {
			return array();
		}
		$codes = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ( $item['data'] ?? null ) instanceof WC_Product && $item['data']->is_taxable() ) {
				$codes = array_merge( $codes, MannMade_Tax_Woo::store()->code_chain( MannMade_Tax_Woo::code_for( $item['data'] ) ) );
			}
		}
		return array_keys( array_filter( $rates, static fn( $with ) => (bool) array_intersect( $with, $codes ) ) );
	}

	/** The package a billing country and state fall under ('US-CT', 'DE'). */
	private static function region( string $country, string $state ): string {
		return ( new Address( $country, $state, '', '', '' ) )->region();
	}

	/* ── The buyer, for the calculator ───────────────────────────────────── */

	/** A business buyer where the session holds a statement for the place taxed; else a consumer. */
	public static function cart_buyer( Address $to ): array {
		$statement = self::session();
		return self::buyer( $statement && $statement['region'] === $to->region() ? $statement : array() );
	}

	/** The same from an order's record, wherever it goes (admin recalculation, renewals). */
	public static function order_buyer( WC_Order $order ): array {
		return self::buyer( (array) $order->get_meta( self::ORDER_META ) );
	}

	/** @param array $statement As state() or admin_save() keeps it, or empty. One without both details counts for nothing. */
	private static function buyer( array $statement ): array {
		$is = ( $statement['name'] ?? '' ) !== '' && ( $statement['title'] ?? '' ) !== '';
		return array( 'type' => $is ? 'b2b' : 'b2c', 'tax_id' => '', 'tax_id_valid' => false );
	}

	/** The session's statement; empty without one. */
	private static function session(): array {
		return function_exists( 'WC' ) && WC()->session ? (array) WC()->session->get( self::SESSION, array() ) : array();
	}

	/**
	 * Takes what the checkout sent and keeps it in the session when it is a
	 * whole statement (ticked, with the business's name and the buyer's
	 * title) for a place where it changes the tax: {region, name, title,
	 * stated_at}. Anything less clears it.
	 */
	public static function state( string $region, bool $use, string $name, string $title ): void {
		$session = WC()->session;
		if ( ! $session ) {
			return;
		}
		$name  = mb_substr( trim( $name ), 0, 120 );
		$title = mb_substr( trim( $title ), 0, 120 );
		$last  = self::session();
		if ( ! $use || $name === '' || $title === '' || ! in_array( $region, self::cart_regions(), true ) ) {
			if ( $last ) {
				$session->set( self::SESSION, null );
			}
			return;
		}
		$now = array( 'region' => $region, 'name' => $name, 'title' => $title );
		if ( array_diff_key( $last, array( 'stated_at' => 1 ) ) !== $now ) {
			$session->set( self::SESSION, $now + array( 'stated_at' => gmdate( 'c' ) ) );
		}
	}

	/* ── Wording ─────────────────────────────────────────────────────────── */

	/** The fields' labels by part. */
	private static function labels(): array {
		return array(
			'use'   => __( 'I\'m buying this software for a business, for business use only', 'mannmade-sales-tax' ),
			'name'  => __( 'Business name', 'mannmade-sales-tax' ),
			'title' => __( 'Your job title', 'mannmade-sales-tax' ),
		);
	}

	/* ── Classic checkout ────────────────────────────────────────────────── */

	/** The three fields at the end of the billing form; classic_script() shows them where they count. */
	public static function classic_fields( $fields ) {
		if ( ! self::cart_regions() ) {
			return $fields;
		}
		$labels = self::labels();
		$fields['billing'][ self::FIELDS['use'] ] = array(
			'type'        => 'checkbox',
			'label'       => $labels['use'],
			'description' => __( 'Your state taxes software for business use at a lower rate.', 'mannmade-sales-tax' ),
			'class'       => array( 'form-row-wide', 'update_totals_on_change', 'mannmade-tax-business' ),
			'priority'    => 200,
		);
		foreach ( array( 'name' => 'form-row-first', 'title' => 'form-row-last' ) as $part => $class ) {
			$fields['billing'][ self::FIELDS[ $part ] ] = array(
				'label'    => $labels[ $part ],
				'class'    => array( $class, 'mannmade-tax-business', 'mannmade-tax-business-detail' ),
				'priority' => 'name' === $part ? 201 : 202,
			);
		}
		return $fields;
	}

	/** Drops WooCommerce's "(optional)": the tick is plainly a choice, and the other two are needed once it is made. */
	public static function classic_label( $field, $key ) {
		return in_array( $key, self::FIELDS, true ) ? (string) preg_replace( '#(&nbsp;|\s)*<span class="optional">.*?</span>#', '', $field ) : $field;
	}

	/** Shows the tick where the billing address has a business rate, and the two details once it is ticked; refreshes the totals when they change. */
	public static function classic_script(): void {
		$regions = is_checkout() ? self::cart_regions() : array();
		if ( ! $regions ) {
			return;
		}
		wp_add_inline_script( 'wc-checkout', 'jQuery( function ( $ ) {
			var regions = ' . wp_json_encode( $regions ) . ', details = "#' . self::FIELDS['name'] . ', #' . self::FIELDS['title'] . '";
			function show() {
				var country = $( "#billing_country" ).val() || "", here = regions.indexOf( country === "US" ? "US-" + ( $( "#billing_state" ).val() || "" ) : country ) !== -1;
				$( ".mannmade-tax-business" ).toggle( here );
				$( ".mannmade-tax-business-detail" ).toggle( here && $( "#' . self::FIELDS['use'] . '" ).is( ":checked" ) );
			}
			$( document.body ).on( "change", "#billing_country, #billing_state, #' . self::FIELDS['use'] . '", show ).on( "updated_checkout country_to_state_changed", show );
			$( document.body ).on( "change", details, function () { $( document.body ).trigger( "update_checkout" ); } );
			show();
		} );' );
	}

	/** The order review refreshing (the form as a query string). */
	public static function classic_update( $post_data ): void {
		parse_str( (string) $post_data, $form );
		self::classic_state( $form );
	}

	/** Place order: the statement as submitted, before WooCommerce works the totals out again. */
	public static function classic_submit(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WC_Checkout::process_checkout() verified the checkout nonce before this action.
		self::classic_state( wp_unslash( $_POST ) );
	}

	/** @param array $form The checkout's fields, unslashed. */
	private static function classic_state( array $form ): void {
		$text = static fn( string $key ): string => sanitize_text_field( is_scalar( $form[ $key ] ?? '' ) ? (string) ( $form[ $key ] ?? '' ) : '' );
		self::state( self::region( $text( 'billing_country' ), $text( 'billing_state' ) ), $text( self::FIELDS['use'] ) !== '', $text( self::FIELDS['name'] ), $text( self::FIELDS['title'] ) );
	}

	/** Ticked without a name or a title: says what is missing instead of charging the full rate unannounced. */
	public static function classic_validate( $data, $errors ): void {
		if ( empty( $data[ self::FIELDS['use'] ] ) || ! in_array( self::region( (string) ( $data['billing_country'] ?? '' ), (string) ( $data['billing_state'] ?? '' ) ), self::cart_regions(), true ) ) {
			return;
		}
		foreach ( array( 'name', 'title' ) as $part ) {
			if ( trim( (string) ( $data[ self::FIELDS[ $part ] ] ?? '' ) ) === '' ) {
				/* translators: %s: field label */
				$errors->add( self::FIELDS[ $part ] . '_required', sprintf( __( '%s is needed for a business purchase.', 'mannmade-sales-tax' ), '<strong>' . esc_html( self::labels()[ $part ] ) . '</strong>' ), array( 'id' => self::FIELDS[ $part ] ) );
			}
		}
	}

	/* ── Block checkout ──────────────────────────────────────────────────── */

	/**
	 * The fields in the block checkout's address forms. Their conditions
	 * compare the address with the regions cart_regions() gives the cart's
	 * Store API data.
	 */
	public static function block_fields(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) || ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		$places = array_keys( self::rates() );
		if ( ! $places ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data( array(
			'endpoint'        => 'cart',
			'namespace'       => self::CART_DATA,
			'data_callback'   => static fn() => array( 'business_regions' => self::cart_regions() ),
			'schema_callback' => static fn() => array(
				'business_regions' => array(
					'description' => __( 'Places where something in the cart has its own tax rate for business buyers.', 'mannmade-sales-tax' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'readonly'    => true,
				),
			),
			'schema_type'     => ARRAY_A,
		) );
		$here   = self::where( $places );
		$stated = self::where( $places, array( self::BLOCK . 'use' => array( 'const' => true ) ) );
		foreach ( self::labels() as $part => $label ) {
			$shown = $part === 'use' ? $here : $stated;
			woocommerce_register_additional_checkout_field( array(
				'id'                         => self::BLOCK . $part,
				'label'                      => $label,
				'optionalLabel'              => $label,
				'location'                   => 'address',
				'type'                       => $part === 'use' ? 'checkbox' : 'text',
				'show_in_order_confirmation' => false,
				'required'                   => $part === 'use' ? false : $shown,
				'hidden'                     => array( 'not' => $shown ),
			) );
		}
	}

	/** A condition on the checkout (JSON schema): the address is in one of $places, and the cart has a business rate there. */
	private static function where( array $places, array $address = array() ): array {
		$any = array();
		foreach ( $places as $region ) {
			$parts = explode( '-', $region );
			$at    = array( 'country' => array( 'const' => $parts[0] ) ) + ( isset( $parts[1] ) ? array( 'state' => array( 'const' => $parts[1] ) ) : array() ) + $address;
			$any[] = array(
				'type'       => 'object',
				'required'   => array( 'cart', 'customer' ),
				'properties' => array(
					'customer' => array( 'type' => 'object', 'required' => array( 'address' ), 'properties' => array( 'address' => array( 'type' => 'object', 'required' => array_keys( $at ), 'properties' => $at ) ) ),
					'cart'     => array( 'type' => 'object', 'required' => array( 'extensions' ), 'properties' => array(
						'extensions' => array( 'type' => 'object', 'required' => array( self::CART_DATA ), 'properties' => array(
							self::CART_DATA => array( 'type' => 'object', 'required' => array( 'business_regions' ), 'properties' => array( 'business_regions' => array( 'type' => 'array', 'contains' => array( 'const' => $region ) ) ) ),
						) ),
					) ),
				),
			);
		}
		return array( 'anyOf' => $any );
	}

	/** The block checkout saving the buyer's address, just before it works the totals out. */
	public static function block_update( $customer ): void {
		$field = static fn( string $part ) => $customer->get_meta( '_wc_billing/' . self::BLOCK . $part );
		self::state( self::region( (string) $customer->get_billing_country(), (string) $customer->get_billing_state() ), wc_string_to_bool( (string) $field( 'use' ) ), (string) $field( 'name' ), (string) $field( 'title' ) );
	}

	/* ── The order ───────────────────────────────────────────────────────── */

	/** Keeps the statement on the order when it is for the billing address. */
	public static function save_to_order( $order ): void {
		$statement = self::session();
		if ( $statement && $statement['region'] === self::region( $order->get_billing_country(), $order->get_billing_state() ) ) {
			$order->update_meta_data( self::ORDER_META, $statement );
		} else {
			$order->delete_meta_data( self::ORDER_META );
		}
	}

	/** The two details among the billing fields staff can edit, for an order they take themselves, where a business rate exists. */
	public static function admin_fields( $fields, $order = null ) {
		$rates = $order instanceof WC_Order ? self::rates() : array();
		if ( ! $rates || ( $order->get_billing_state() !== '' && ! isset( $rates[ self::region( $order->get_billing_country(), $order->get_billing_state() ) ] ) ) ) {
			return $fields;
		}
		$statement = (array) $order->get_meta( self::ORDER_META );
		foreach ( array( 'name' => __( 'Business name (software for business use)', 'mannmade-sales-tax' ), 'title' => __( 'Buyer\'s job title', 'mannmade-sales-tax' ) ) as $part => $label ) {
			$fields[ "business_$part" ] = array(
				'label'           => $label,
				'value'           => $statement[ $part ] ?? '',
				'show'            => false, // admin_order_line() says it
				'update_callback' => static fn( $id, $value, $edited ) => self::admin_save( $part, (string) $value, $edited ),
			);
		}
		return $fields;
	}

	/** Keeps one detail staff entered; with neither left, the order has no statement. WooCommerce checked the nonce and saves the order. */
	private static function admin_save( string $part, string $value, WC_Order $order ): void {
		$statement = array_filter( (array) $order->get_meta( self::ORDER_META ) );
		$value     = mb_substr( sanitize_text_field( $value ), 0, 120 );
		if ( $value === ( $statement[ $part ] ?? '' ) ) {
			return;
		}
		$statement = array_filter( array( $part => $value, 'stated_at' => gmdate( 'c' ) ) + $statement );
		if ( isset( $statement['name'] ) || isset( $statement['title'] ) ) {
			$order->update_meta_data( self::ORDER_META, $statement );
		} else {
			$order->delete_meta_data( self::ORDER_META );
		}
	}

	/** The statement on the order screen, under the billing address. */
	public static function admin_order_line( $order ): void {
		$statement = (array) $order->get_meta( self::ORDER_META );
		if ( self::buyer( $statement )['type'] !== 'b2b' ) {
			return;
		}
		printf(
			'<p><strong>%s</strong> %s</p>',
			esc_html__( 'Bought for business use:', 'mannmade-sales-tax' ),
			/* translators: 1: business name, 2: the buyer's job title, 3: date */
			esc_html( sprintf( __( '%1$s, ordered by its %2$s, recorded on %3$s', 'mannmade-sales-tax' ), $statement['name'], $statement['title'], wp_date( get_option( 'date_format' ), strtotime( $statement['stated_at'] ) ) ) )
		);
	}

	/** Suggested wording for the store's privacy policy (Settings → Privacy). */
	public static function privacy_text(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( 'MannMade Sales Tax: business purchases', '<p>' . esc_html__( 'If you say at checkout that you are buying software for a business, we keep the business\'s name and your job title with your order as tax evidence.', 'mannmade-sales-tax' ) . '</p>' );
		}
	}
}
