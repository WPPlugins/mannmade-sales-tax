<?php
/**
 * Tax code fields (handoff §5.2 "taxability by product"): one on products,
 * one on variations, and a default on product categories. Resolution order
 * lives in MannMade_Tax_Woo::code_for().
 *
 * @package MannMade\SalesTax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MannMade_Tax_Product_Fields { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	const NONCE = 'mannmade_sales_tax_code';

	/** Hooks the tax code fields on products, variations and product categories, and their saves. */
	public static function init(): void {
		add_action( 'woocommerce_product_options_tax', array( __CLASS__, 'product_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( __CLASS__, 'variation_field' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'save_variation' ), 10, 2 );
		add_action( 'product_cat_add_form_fields', array( __CLASS__, 'category_add_field' ) );
		add_action( 'product_cat_edit_form_fields', array( __CLASS__, 'category_edit_field' ) );
		add_action( 'created_product_cat', array( __CLASS__, 'save_category' ) );
		add_action( 'edited_product_cat', array( __CLASS__, 'save_category' ) );
	}

	/** code => name, children indented under parents. */
	public static function options( string $empty_label ): array {
		$tree = MannMade_Tax_Woo::store()->code_tree();
		$out  = array( '' => $empty_label );
		$walk = static function ( ?string $parent, int $depth ) use ( &$walk, &$out, $tree ) {
			foreach ( $tree['parents'] as $code => $p ) {
				if ( $p === $parent ) {
					$out[ $code ] = str_repeat( '— ', $depth ) . $tree['names'][ $code ] . ' (' . $code . ')';
					$walk( $code, $depth + 1 );
				}
			}
		};
		$walk( null, 0 );
		return $out;
	}

	/** Prints the product's tax code select in the General tab's tax options. */
	public static function product_field(): void {
		wp_nonce_field( self::NONCE, self::NONCE . '_nonce' );
		woocommerce_wp_select( array(
			'id'          => MannMade_Tax_Woo::CODE_META,
			'label'       => __( 'Sales tax code', 'mannmade-sales-tax' ),
			'options'     => self::options( __( 'Use the default', 'mannmade-sales-tax' ) ),
			'desc_tip'    => true,
			'description' => __( 'What kind of item this is for US sales tax. Leave empty to use the product category\'s default, then the Tax codes tab\'s choice for products that aren\'t shipped, then general goods.', 'mannmade-sales-tax' ),
		) );
	}

	/** Saves the product's tax code after checking this field's nonce. */
	public static function save_product( WC_Product $product ): void {
		if ( ! isset( $_POST[ self::NONCE . '_nonce' ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE . '_nonce' ] ) ), self::NONCE ) ) {
			return;
		}
		self::store_code( $product, isset( $_POST[ MannMade_Tax_Woo::CODE_META ] ) ? sanitize_text_field( wp_unslash( $_POST[ MannMade_Tax_Woo::CODE_META ] ) ) : '' );
	}

	/** Prints a variation's tax code select (empty = same as the parent). */
	public static function variation_field( $loop, $variation_data, $variation ): void {
		woocommerce_wp_select( array(
			'id'            => MannMade_Tax_Woo::CODE_META . '[' . $loop . ']',
			'label'         => __( 'Sales tax code', 'mannmade-sales-tax' ),
			'options'       => self::options( __( 'Same as parent', 'mannmade-sales-tax' ) ),
			'value'         => (string) get_post_meta( $variation->ID, MannMade_Tax_Woo::CODE_META, true ),
			'wrapper_class' => 'form-row form-row-full',
		) );
	}

	/** Saves variation $i's tax code from the posted array. */
	public static function save_variation( WC_Product_Variation $variation, int $i ): void {
		// WooCommerce verifies the variations nonce before this action fires.
		$codes = isset( $_POST[ MannMade_Tax_Woo::CODE_META ] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST[ MannMade_Tax_Woo::CODE_META ] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verified the save-variations nonce before firing this action
		self::store_code( $variation, sanitize_text_field( (string) ( $codes[ $i ] ?? '' ) ) );
	}

	/** Sets the code meta when the code is empty or exists in the code tree; unknown codes are ignored. */
	private static function store_code( WC_Product $product, string $code ): void {
		if ( $code === '' || isset( MannMade_Tax_Woo::store()->code_tree()['parents'][ $code ] ) ) {
			$product->update_meta_data( MannMade_Tax_Woo::CODE_META, $code );
		}
	}

	/** Prints the default tax code field on the Add category form. */
	public static function category_add_field(): void {
		wp_nonce_field( self::NONCE, self::NONCE . '_nonce' );
		echo '<div class="form-field"><label for="mannmade-tax-code">' . esc_html__( 'Sales tax code', 'mannmade-sales-tax' ) . '</label>';
		self::category_select( '' );
		echo '<p>' . esc_html__( 'Default for products in this category that have no code of their own.', 'mannmade-sales-tax' ) . '</p></div>';
	}

	/** Prints the default tax code field on the Edit category form. */
	public static function category_edit_field( WP_Term $term ): void {
		wp_nonce_field( self::NONCE, self::NONCE . '_nonce' );
		echo '<tr class="form-field"><th scope="row"><label for="mannmade-tax-code">' . esc_html__( 'Sales tax code', 'mannmade-sales-tax' ) . '</label></th><td>';
		self::category_select( (string) get_term_meta( $term->term_id, MannMade_Tax_Woo::CODE_META, true ) );
		echo '<p class="description">' . esc_html__( 'Default for products in this category that have no code of their own.', 'mannmade-sales-tax' ) . '</p></td></tr>';
	}

	/** Prints the category tax code select with $current chosen. */
	private static function category_select( string $current ): void {
		echo '<select id="mannmade-tax-code" name="' . esc_attr( MannMade_Tax_Woo::CODE_META ) . '">';
		foreach ( self::options( __( 'None (parent category or general goods)', 'mannmade-sales-tax' ) ) as $code => $label ) {
			echo '<option value="' . esc_attr( $code ) . '"' . selected( $current, $code, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/** Saves or clears a category's default tax code, for users who may manage product terms. */
	public static function save_category( int $term_id ): void {
		if ( ! current_user_can( 'manage_product_terms' ) || ! isset( $_POST[ self::NONCE . '_nonce' ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE . '_nonce' ] ) ), self::NONCE ) ) {
			return;
		}
		$code = isset( $_POST[ MannMade_Tax_Woo::CODE_META ] ) ? sanitize_text_field( wp_unslash( $_POST[ MannMade_Tax_Woo::CODE_META ] ) ) : '';
		if ( $code === '' ) {
			delete_term_meta( $term_id, MannMade_Tax_Woo::CODE_META );
		} elseif ( isset( MannMade_Tax_Woo::store()->code_tree()['parents'][ $code ] ) ) {
			update_term_meta( $term_id, MannMade_Tax_Woo::CODE_META, $code );
		}
	}
}
