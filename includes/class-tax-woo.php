<?php
/**
 * WooCommerce integration (handoff §5.2).
 *
 * When enabled, mannmade-sales-tax decides tax for every US destination, and for
 * any other country once its package has arrived (decides()), unless the
 * merchant listed it under "Don't charge tax in…" (no tax there at all);
 * everywhere else falls through to WooCommerce's own rate table, so a
 * store's own rates keep working until our data covers the place. Rates come from the local engine only. Nothing on these paths makes a network call
 * (guardrail 2; `wp mannmade-tax selftest` proves it).
 *
 * - Cart and checkout, classic and Store API: per item through
 *   woocommerce_cart_totals_get_item_tax_rates (it sees the product, so the
 *   product's tax code applies); shipping through woocommerce_calc_shipping_tax.
 *   Where the rate depends on the amount (a cap, Maryland's brackets), the
 *   line's tax after coupons comes from woocommerce_calculate_item_totals_taxes.
 * - Fees (gift wrap, a payment surcharge, a discount entered as a negative
 *   fee) are part of the price of what they are charged with: a fee's tax is
 *   what the order's tax grows or shrinks by when its lines' prices share it
 *   (fee_taxes()). So a fee on exempt goods is exempt, one on goods at a
 *   reduced rate pays that rate, and a cap still holds.
 * - Orders (admin "Recalculate", renewals): the order-item after-calculate
 *   actions, using the order's own date.
 * - Each jurisdiction is a real row in woocommerce_tax_rates under the
 *   "MannMade Sales Tax" class, so orders show a line per jurisdiction and
 *   WooCommerce reports work. No product uses that class, so core never
 *   matches those rows on its own.
 * - Marketplace orders (Reverb …) are never recalculated.
 * - Enabling sets WooCommerce to round at subtotal level: the order's tax is
 *   the sum of its jurisdictions' taxes rounded once, as the engine does it.
 *   The printed tax lines are those same cents (cart_tax_lines()).
 *
 * @package MannMade\SalesTax
 */

use MannMade\SalesTax\Engine\Address;
use MannMade\SalesTax\Engine\Calculator;
use MannMade\SalesTax\Engine\Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MannMade_Tax_Woo { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	const ENABLED_KEY  = 'mannmade_sales_tax_enabled';
	const RATE_IDS_KEY = 'mannmade_sales_tax_rate_ids';
	const TAX_CLASS    = 'mannmade-sales-tax';
	const CODE_META    = '_mannmade_tax_code';
	/** The setting with the code of products that aren't shipped and have none of their own ('' until the merchant chooses). */
	const UNSHIPPED_KEY = 'mannmade_sales_tax_unshipped_code';
	/** The code of a product WooCommerce is told not to tax. */
	const NOT_TAXED    = 'MMI-NONTAXABLE';
	/** Codes of products delivered online, with everything beneath them. */
	const DIGITAL_CODES = array( 'MMI-DIG', 'MMI-SW-ESD', 'MMI-SW-LOADLEAVE' );
	/** What the codes of services (consulting, lessons, website work …) start with. */
	const SERVICE_CODES = 'MMI-SVC-';
	const TYPE_ORDER   = array( 'country' => 1, 'state' => 1, 'province' => 2, 'county' => 2, 'city' => 3, 'district' => 4 );

	/** @var Calculator|null */
	private static $calculator;
	/** @var MannMade_Tax_Store|null */
	private static $store;
	/** @var array request memo */
	private static $memo = array();
	/** @var WC_Discounts|null the coupons last applied, for after_coupons() */
	private static $discounts;

	/** Keeps WooCommerce rate rows in step with activated packages and, when enabled, hooks the cart and order tax calculations. */
	public static function init(): void {
		add_action( 'mannmade_sales_tax_package_activated', array( __CLASS__, 'sync_rate_rows' ) );
		add_filter( 'woocommerce_order_get_tax_totals', array( __CLASS__, 'order_tax_lines' ), 20, 2 );
		if ( ! self::enabled() ) {
			return;
		}
		add_filter( 'woocommerce_cart_totals_get_item_tax_rates', array( __CLASS__, 'cart_item_rates' ), 20, 3 );
		add_filter( 'woocommerce_coupon_get_items_to_apply', array( __CLASS__, 'keep_discounts' ), 20, 3 );
		add_filter( 'woocommerce_calculate_item_totals_taxes', array( __CLASS__, 'cart_item_total_taxes' ), 20, 2 );
		add_filter( 'woocommerce_calc_shipping_tax', array( __CLASS__, 'cart_shipping_taxes' ), 20, 3 );
		add_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', array( __CLASS__, 'cart_fee_taxes' ), 20, 3 );
		add_filter( 'woocommerce_cart_tax_totals', array( __CLASS__, 'cart_tax_lines' ), 20, 2 );
		add_action( 'woocommerce_order_before_calculate_taxes', array( __CLASS__, 'draft_order_buyer' ), 10, 2 );
		add_action( 'woocommerce_order_item_after_calculate_taxes', array( __CLASS__, 'order_item_taxes' ), 20, 2 );
		add_action( 'woocommerce_order_item_after_calculate_taxes', array( __CLASS__, 'order_fee_taxes' ), 20, 2 );
		add_action( 'woocommerce_order_item_fee_after_calculate_taxes', array( __CLASS__, 'order_fee_taxes' ), 20, 2 );
		add_action( 'woocommerce_order_item_shipping_after_calculate_taxes', array( __CLASS__, 'order_shipping_taxes' ), 20, 2 );
	}

	/** Whether the merchant has turned on calculation by mannmade-sales-tax. */
	public static function enabled(): bool {
		return (bool) MannMade_Tax_Options::get( self::ENABLED_KEY, false );
	}

	/** The request's shared rate store. */
	public static function store(): MannMade_Tax_Store {
		return self::$store ?? ( self::$store = new MannMade_Tax_Store() );
	}

	/** The request's shared Calculator, over store() and the merchant (MannMade_Tax_Places::seller()). */
	public static function calculator(): Calculator {
		return self::$calculator ?? ( self::$calculator = new Calculator( self::store(), MannMade_Tax_Places::seller() ) );
	}

	/** Ship-from: the WooCommerce store address. */
	public static function origin(): Address {
		$wc = WC()->countries;
		return new Address( MannMade_Tax_Store::taxed_as( (string) $wc->get_base_country() ), $wc->get_base_state(), $wc->get_base_postcode(), $wc->get_base_city(), $wc->get_base_address() );
	}

	/** Whether the store ships into $region from outside it, and so pays its out-of-state rates. */
	public static function ships_from_outside( string $region ): bool {
		return self::origin()->region() !== $region;
	}

	/* ── Cart and checkout ───────────────────────────────────────────────── */

	/**
	 * @param array   $rates Core's matched rates.
	 * @param object  $item  WC_Cart_Totals item (->product, ->price in cents …).
	 * @param WC_Cart $cart
	 */
	public static function cart_item_rates( $rates, $item, $cart ) {
		$product = $item->product ?? null;
		if ( ! $product instanceof WC_Product ) {
			return $rates;
		}
		$to = self::customer_destination( $cart ? $cart->get_customer() : null, $product->needs_shipping() );
		if ( ! $to || ! self::decides( $to ) ) {
			return $rates;
		}
		if ( MannMade_Tax_Exemptions::cart( $to ) ) {
			return array();
		}
		return self::cart_line_rates( $cart, $to, $item, (float) ( $item->price ?? 0 ) );
	}

	/**
	 * A cart line's taxes on its price after coupons, where the rate depends
	 * on it: half off a $1,000 item taxed up to $500 still owes tax on $500.
	 *
	 * @param array  $taxes WooCommerce's, at the rate of the price before coupons.
	 * @param object $item  WC_Cart_Totals item (->total in cents, after coupons).
	 */
	public static function cart_item_total_taxes( $taxes, $item ) {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		$to   = $cart && ( $item->product ?? null ) instanceof WC_Product ? self::customer_destination( $cart->get_customer(), $item->product->needs_shipping() ) : null;
		if ( ! $to || ! self::decides( $to ) || MannMade_Tax_Exemptions::cart( $to ) || ! self::by_amount( $to, current_time( 'Y-m-d' ) ) ) {
			return $taxes;
		}
		return WC_Tax::calc_tax( $item->total, self::cart_line_rates( $cart, $to, $item, (float) $item->total, self::after_coupons( $item ) ), $item->price_includes_tax );
	}

	/**
	 * One cart line's rates at $amount (in WooCommerce's cents).
	 *
	 * @param array<string,float>|null $after Every line's price after coupons (after_coupons()), when that is what $amount is.
	 */
	private static function cart_line_rates( $cart, Address $to, $item, float $amount, ?array $after = null ): array {
		$date   = current_time( 'Y-m-d' );
		$qty    = (float) ( $item->quantity ?? 1 );
		$sale   = array( 'currency' => get_woocommerce_currency() );
		foreach ( self::caps_sales( $to, $date ) ? self::cart_lines_to( $cart, $to ) : array() as $key => $ci ) {
			if ( $key === ( $item->key ?? '' ) ) {
				break;
			}
			$sale['before'][] = self::cart_line( $ci, $after[ $key ] ?? null );
		}
		if ( MannMade_Tax_Import_Limits::applies( $to ) ) {
			$lines             = self::cart_lines_to( $cart, $to );
			$sale['goods']     = self::goods( array_map( static fn( $key, $ci ) => self::cart_line( $ci, $after[ $key ] ?? null ), array_keys( $lines ), $lines ) );
			$sale['inclusive'] = ! empty( $item->price_includes_tax );
		}
		return self::woo_rates( $to, $date, array( wc_remove_number_precision( $amount ), self::code_for( $item->product ), $qty > 0 ? $qty : 1.0, self::supply_for( $item->product ) ), self::cart_buyer( $to ), $sale );
	}

	/**
	 * Every line's price after coupons in the calculation under way, by cart
	 * key, in WooCommerce's cents. The cart itself still holds the last
	 * calculation's: a coupon or a new price would be missed. Read from the
	 * coupons WooCommerce applied to $item's own calculation, as it reckons
	 * them (WC_Cart_Totals::get_discounted_price_in_cents()); none applied,
	 * none known.
	 *
	 * @param object $item WC_Cart_Totals item in the calculation under way.
	 * @return array<string,float>
	 */
	private static function after_coupons( $item ): array {
		$items = self::$discounts ? self::$discounts->get_items() : array();
		if ( ( $items[ $item->key ?? '' ] ?? null ) !== $item ) {
			return array();
		}
		$off = self::$discounts->get_discounts_by_item( true );
		$out = array();
		foreach ( $items as $key => $line ) {
			$out[ $key ] = (float) max( min( 0, $line->price ), $line->price - ( $off[ $key ] ?? 0 ) );
		}
		return $out;
	}

	/**
	 * Keeps the coupons being applied, which hold every line's discount once
	 * WooCommerce has applied them all. Changes nothing.
	 *
	 * @param array        $items     The lines the coupon applies to.
	 * @param WC_Coupon    $coupon
	 * @param WC_Discounts $discounts
	 */
	public static function keep_discounts( $items, $coupon, $discounts ) {
		self::$discounts = $discounts;
		return $items;
	}

	/**
	 * A cart line as woo_rates() takes one: [amount, code, quantity, supply].
	 *
	 * @param float|null $cents Its price after coupons; without it, the price before them.
	 */
	private static function cart_line( array $ci, ?float $cents ): array {
		return array( $cents === null ? self::cart_price( $ci ) : wc_remove_number_precision( $cents ), self::code_for( $ci['data'] ), (float) $ci['quantity'], self::supply_for( $ci['data'] ) );
	}

	/** The value of the goods among such lines. */
	private static function goods( array $lines ): float {
		return (float) array_sum( array_map( static fn( $l ) => $l[3] === 'goods' ? $l[0] : 0.0, $lines ) );
	}

	/** The cart's taxable items delivered (or, for a download, billed) to $to: what one sale's cap there covers. */
	private static function cart_lines_to( $cart, Address $to ): array {
		return array_filter( $cart->get_cart(), static function ( $ci ) use ( $cart, $to ) {
			$product = $ci['data'] ?? null;
			if ( ! $product instanceof WC_Product || ! $product->is_taxable() ) {
				return false;
			}
			$dest = self::customer_destination( $cart->get_customer(), $product->needs_shipping() );
			return $dest && $dest->key() === $to->key();
		} );
	}

	/** A cart line's price before coupons. */
	private static function cart_price( array $ci ): float {
		return (float) $ci['data']->get_price() * (float) $ci['quantity'];
	}

	/** Whether $to's rates depend on a line's amount: a cap, a rule on the price of one unit, a limit on imports, or any part of a cent rounded up (Maryland; WooCommerce rounds half up). */
	private static function by_amount( Address $to, string $date ): bool {
		$rules = self::store()->region_rules( $to->region(), $date );
		return ( $rules['rounding_method'] ?? '' ) === 'up' || ! empty( $rules['single_article_cap'] ) || self::caps_sales( $to, $date ) || self::store()->price_limited( $to->region(), $date ) || MannMade_Tax_Import_Limits::applies( $to );
	}

	/** Whether the region has places that tax a sale only up to an amount (Alaska), so that a line's tax depends on the whole sale. */
	private static function caps_sales( Address $to, string $date ): bool {
		return (bool) self::store()->caps( $to->region(), $date );
	}

	/**
	 * Shipping tax for a cart shipping rate: the state's rule applied to the
	 * whole cart (proportional states need the taxable share of the items).
	 */
	public static function cart_shipping_taxes( $taxes, $price, $rates ) {
		$cart = function_exists( 'WC' ) && WC()->cart ? WC()->cart : null;
		$to   = $cart ? self::customer_destination( $cart->get_customer(), true ) : null;
		if ( ! $to || ! self::decides( $to ) ) {
			return $taxes;
		}
		$req           = self::cart_request( $cart, $to, true );
		$req->shipping = (float) $price;
		$result        = self::calculator()->calculate( $req );
		return self::woo_taxes( $result['shipping'], $result['jurisdictions'] );
	}

	/** Engine request for the cart's lines: all of them, or those its delivery counts with (with a cap on the sale: the lines that sale covers). */
	private static function cart_request( $cart, Address $to, bool $shipped_only = false ): Request {
		$req           = new Request( self::origin(), $to, current_time( 'Y-m-d' ) );
		$req->buyer    = self::cart_buyer( $to );
		$req->currency = get_woocommerce_currency();
		$req->exempt   = (bool) MannMade_Tax_Exemptions::cart( $to );
		$capped        = $shipped_only && self::caps_sales( $to, $req->date );
		foreach ( $capped ? self::cart_lines_to( $cart, $to ) : $cart->get_cart() as $key => $ci ) {
			$product = $ci['data'] ?? null;
			if ( $product instanceof WC_Product && ( ! $shipped_only || $capped || $product->needs_shipping() ) ) {
				$req->add_line( (string) $key, (float) ( $ci['line_total'] ?? self::cart_price( $ci ) ), $product->get_tax_status() === 'none' ? self::NOT_TAXED : self::code_for( $product ), (float) $ci['quantity'], self::supply_for( $product ) );
			}
		}
		return $req;
	}

	/**
	 * A cart fee's taxes, in WooCommerce's cents. A positive fee its plugin
	 * marks as not taxable stays untaxed; a negative one always lowers the tax.
	 *
	 * @param array          $taxes  WooCommerce's own.
	 * @param object         $fee    ->total in cents, ->object the cart's fee.
	 * @param WC_Cart_Totals $totals
	 */
	public static function cart_fee_taxes( $taxes, $fee, $totals ) {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		$to   = $cart ? self::customer_destination( $cart->get_customer(), $cart->needs_shipping() ) : null;
		if ( ! $to || ! wc_tax_enabled() || ! self::decides( $to ) || $cart->get_customer()->get_is_vat_exempt() || ! self::fee_counts( (float) $fee->total, (bool) $fee->object->taxable ) ) {
			return $taxes;
		}
		$before = 0.0;
		foreach ( $cart->get_fees() as $other ) {
			if ( $other->id === $fee->object->id ) {
				break;
			}
			$before += self::fee_counts( (float) $other->total, (bool) $other->taxable ) ? (float) $other->total : 0.0;
		}
		$req           = self::cart_request( $cart, $to );
		$req->shipping = (float) $cart->get_shipping_total();
		return array_map( 'wc_add_number_precision', self::fee_taxes( $req, $before, wc_remove_number_precision( (float) $fee->total ) ) );
	}

	/** Who is buying: a business with a confirmed VAT number, one that stated its purchase is for its own use, or a consumer. */
	private static function cart_buyer( Address $to ): array {
		$buyer = MannMade_Tax_Vat_Id::cart_buyer( $to );
		return $buyer['type'] === 'b2b' ? $buyer : MannMade_Tax_Business_Use::cart_buyer( $to );
	}

	/** The same from an order's record. */
	private static function order_buyer( WC_Order $order, Address $to ): array {
		$buyer = MannMade_Tax_Vat_Id::order_buyer( $order, $to );
		return $buyer['type'] === 'b2b' ? $buyer : MannMade_Tax_Business_Use::order_buyer( $order );
	}

	/**
	 * Does mannmade-sales-tax decide tax for this address? Every complete US
	 * address (a state without data gets none); an address elsewhere once
	 * its country's package is active and serves the store; and any address
	 * the merchant listed under "Don't charge tax in…", which then pays none.
	 * Otherwise WooCommerce's own rates apply.
	 */
	public static function decides( Address $to ): bool {
		if ( $to->country === 'US' ) {
			return $to->is_us();
		}
		if ( $to->country === '' ) {
			return false;
		}
		$seller = MannMade_Tax_Places::seller();
		return $seller->excludes( $to->region() ) || $seller->excludes( $to->country . '-' . $to->state )
			|| ( self::store()->version( $to->region() ) !== '' && MannMade_Tax_Places::serves( $to->region() ) );
	}

	/** Shipping address for shipped goods, billing for the rest (digital goods). */
	public static function customer_destination( $customer, bool $shipped ): ?Address {
		if ( ! $customer instanceof WC_Customer ) {
			return null;
		}
		if ( $shipped && $customer->get_shipping_country() !== '' ) {
			return new Address( MannMade_Tax_Store::taxed_as( (string) $customer->get_shipping_country() ), $customer->get_shipping_state(), $customer->get_shipping_postcode(), $customer->get_shipping_city(), $customer->get_shipping_address_1() );
		}
		if ( $customer->get_billing_country() === '' ) {
			return null;
		}
		return new Address( MannMade_Tax_Store::taxed_as( (string) $customer->get_billing_country() ), $customer->get_billing_state(), $customer->get_billing_postcode(), $customer->get_billing_city(), $customer->get_billing_address_1() );
	}

	/* ── Printed tax lines ───────────────────────────────────────────────── */

	/** The cart's and checkout's tax lines, in cents that add up to the tax charged (WooCommerce rounds each line on its own). */
	public static function cart_tax_lines( $totals, $cart ) {
		$parts = array();
		foreach ( $cart->get_taxes() as $rate_id => $tax ) {
			$code           = WC_Tax::get_rate_code( $rate_id );
			$parts[ $code ] = ( $parts[ $code ] ?? 0.0 ) + (float) $tax;
		}
		return self::lines_in_cents( $totals, $parts );
	}

	/** The same for an order's tax lines: emails, My Account, the order screen. */
	public static function order_tax_lines( $totals, $order ) {
		return self::lines_in_cents( $totals, array_map( 'floatval', wp_list_pluck( $totals, 'amount' ) ), array( 'currency' => $order->get_currency() ) );
	}

	/**
	 * @param array<string,object> $totals WooCommerce's tax lines by rate code.
	 * @param array<string,float>  $parts  Unrounded tax by rate code, lines WooCommerce hides as zero included.
	 */
	private static function lines_in_cents( array $totals, array $parts, array $price_args = array() ): array {
		$ours = array_flip( array_map( 'intval', (array) MannMade_Tax_Options::get( self::RATE_IDS_KEY, array() ) ) );
		foreach ( $totals as $line ) {
			if ( ! isset( $ours[ (int) ( $line->tax_rate_id ?? $line->rate_id ?? 0 ) ] ) ) {
				return $totals; // WooCommerce's own rates: left as they are
			}
		}
		$cents = Calculator::spread( array_intersect_key( $parts, $totals ), (float) wc_round_tax_total( array_sum( $parts ) ), wc_get_price_decimals() );
		foreach ( $cents as $code => $amount ) {
			$totals[ $code ]->amount           = $amount;
			$totals[ $code ]->formatted_amount = wc_price( $amount, $price_args );
		}
		return $totals;
	}

	/** Adds a line to an order's totals, above the total itself (woocommerce_get_order_item_totals). */
	public static function insert_before_total( array $rows, string $key, string $label, string $value ): array {
		$row = array( $key => array( 'label' => $label, 'value' => esc_html( $value ) ) );
		$at  = array_search( 'order_total', array_keys( $rows ), true );
		return $at === false ? $rows + $row : array_slice( $rows, 0, $at, true ) + $row + array_slice( $rows, $at, null, true );
	}

	/** Enabled, but WooCommerce was set back to rounding each tax on each line, which can charge a cent or more over the combined rate. */
	public static function rounds_per_line(): bool {
		return self::enabled() && get_option( 'woocommerce_tax_round_at_subtotal' ) !== 'yes';
	}

	/* ── Orders: admin recalculation, renewals ──────────────────────────── */

	/**
	 * The block checkout makes its order from the cart and totals it before
	 * it hands the request's details over, so the buyer's VAT number or
	 * business statement goes on the order here, ahead of its taxes: without
	 * it a business the cart freed from tax was charged it on the order. Only
	 * the order being checked out; any other keeps its own record.
	 */
	public static function draft_order_buyer( $args, $order ): void {
		if ( ! $order instanceof WC_Order || ! self::is_store_api_request() || ! WC()->session ) {
			return;
		}
		if ( $order->has_status( 'checkout-draft' ) || ( $order->get_id() && $order->get_id() === (int) WC()->session->get( 'store_api_draft_order' ) ) ) {
			MannMade_Tax_Vat_Id::save_to_order( $order );
			MannMade_Tax_Business_Use::save_to_order( $order );
		}
	}

	/** A Store API (block checkout) request: a REST request to wc/store, read from its path so it works on every WooCommerce since 8.0. */
	private static function is_store_api_request(): bool {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return WC()->is_rest_api_request() && strpos( rawurldecode( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ), '/wc/store/' ) !== false;
	}

	/** Recalculates an order line's taxes from our rates when we decide tax for its destination (not marketplace orders or non-taxable lines). */
	public static function order_item_taxes( $item, $calculate_tax_for ): void {
		if ( ! $item instanceof WC_Order_Item_Product || ! $item->get_order() ) {
			return;
		}
		$order = $item->get_order();
		if ( MannMade_Tax_Ledger::is_marketplace( $order ) || $item->get_tax_status() !== 'taxable' ) {
			return;
		}
		$product = $item->get_product();
		$to      = self::order_destination( $order, $product ? $product->needs_shipping() : true );
		if ( ! $to || ! self::decides( $to ) ) {
			return;
		}
		if ( MannMade_Tax_Exemptions::order( $order, $to ) ) {
			$item->set_taxes( false );
			return;
		}
		$date   = self::order_date( $order );
		$sale   = array( 'currency' => $order->get_currency() );
		foreach ( self::caps_sales( $to, $date ) ? self::order_lines_to( $order, $to ) : array() as $line ) {
			if ( self::same_item( $line, $item ) ) {
				break;
			}
			$sale['before'][] = self::order_line( $line );
		}
		if ( MannMade_Tax_Import_Limits::applies( $to ) ) {
			$sale['goods'] = self::goods( array_map( array( __CLASS__, 'order_line' ), self::order_lines_to( $order, $to ) ) );
		}
		$rates = self::woo_rates( $to, $date, self::order_line( $item ), self::order_buyer( $order, $to ), $sale );
		$item->set_taxes( array(
			'total'    => WC_Tax::calc_tax( (float) $item->get_total(), $rates, false ),
			'subtotal' => WC_Tax::calc_tax( (float) $item->get_subtotal(), $rates, false ),
		) );
	}

	/** An order line as woo_rates() takes one; one whose product is gone counts as goods with no code. */
	private static function order_line( WC_Order_Item_Product $item ): array {
		$product = $item->get_product();
		return array( (float) $item->get_total(), $product ? self::code_for( $product ) : '', max( 1.0, (float) $item->get_quantity() ), self::supply_for( $product ?: null ) );
	}

	/** Recalculates an order's shipping tax with the engine, over the shipped lines only. */
	public static function order_shipping_taxes( $item, $calculate_tax_for ): void {
		if ( ! $item instanceof WC_Order_Item_Shipping || ! $item->get_order() ) {
			return;
		}
		$order = $item->get_order();
		if ( MannMade_Tax_Ledger::is_marketplace( $order ) || $item->get_tax_status() !== 'taxable' ) {
			return;
		}
		$to = self::order_destination( $order, true );
		if ( ! $to || ! self::decides( $to ) ) {
			return;
		}
		$req = self::order_request( $order, $to, true );
		$req->shipping = (float) $item->get_total();
		$result        = self::calculator()->calculate( $req );
		$item->set_taxes( array( 'total' => self::woo_taxes( $result['shipping'], $result['jurisdictions'] ) ) );
	}

	/** Recalculates an order fee's taxes, as cart_fee_taxes(). */
	public static function order_fee_taxes( $item, $calculate_tax_for ): void {
		$order = $item instanceof WC_Order_Item_Fee ? $item->get_order() : null;
		if ( ! $order || ! wc_tax_enabled() || MannMade_Tax_Ledger::is_marketplace( $order ) || ! self::fee_counts( (float) $item->get_total(), $item->get_tax_status() === 'taxable' ) ) {
			return;
		}
		$to = self::order_destination( $order, true );
		if ( ! $to || ! self::decides( $to ) ) {
			return;
		}
		$req           = self::order_request( $order, $to );
		$req->shipping = (float) $order->get_shipping_total();
		$item->set_taxes( array( 'total' => self::fee_taxes( $req, self::order_fees( $order, $item ), (float) $item->get_total() ) ) );
	}

	/** The fees of an order that change its tax; with $until, only those before that one. */
	public static function order_fees( WC_Order $order, ?WC_Order_Item $until = null ): float {
		$sum = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			if ( $until && self::same_item( $fee, $until ) ) {
				break;
			}
			$sum += self::fee_counts( (float) $fee->get_total(), $fee->get_tax_status() === 'taxable' ) ? (float) $fee->get_total() : 0.0;
		}
		return $sum;
	}

	/** Whether two order items are one. A renewal's are totalled before they are saved, when every id is 0. */
	private static function same_item( WC_Order_Item $a, WC_Order_Item $b ): bool {
		return $a === $b || ( $a->get_id() && $a->get_id() === $b->get_id() );
	}

	/** Whether a fee changes the tax: a taxable one, or any discount. */
	private static function fee_counts( float $amount, bool $taxable ): bool {
		return $amount < 0 || ( $amount > 0 && $taxable );
	}

	/**
	 * What a fee adds to the tax of $req (its lines and delivery without any
	 * fee), once the fees $before it are in.
	 *
	 * @return array<int,float> tax_rate_id => unrounded tax, negative for a discount
	 */
	private static function fee_taxes( Request $req, float $before, float $fee ): array {
		$without = self::unrounded_taxes( self::with_fees( $req, $before ) );
		$with    = self::unrounded_taxes( self::with_fees( $req, $before + $fee ) );
		$out     = array();
		foreach ( $with + $without as $rate_id => $_ ) {
			$out[ $rate_id ] = round( ( $with[ $rate_id ] ?? 0.0 ) - ( $without[ $rate_id ] ?? 0.0 ), 8 );
		}
		return array_filter( $out );
	}

	/** The request with its lines sharing $fees by price. Fees with nothing else to pay for are an ordinary taxable line. */
	public static function with_fees( Request $req, float $fees ): Request {
		$total = array_sum( array_column( $req->lines, 'amount' ) );
		$out   = clone $req;
		if ( $total > 0 ) {
			foreach ( $out->lines as &$line ) {
				if ( $fees > 0 ) {
					$line['unit'] = $line['amount'] / max( 1.0, $line['quantity'] ); // a charge on the order doesn't lift an item over a price limit
				}
				$line['amount'] *= max( 0.0, 1 + $fees / $total );
			}
			unset( $line );
		} elseif ( $fees > 0 ) {
			$out->add_line( 'fees', $fees );
		}
		return $out;
	}

	/** @return array<int,float> tax_rate_id => a request's tax on its lines and delivery. */
	private static function unrounded_taxes( Request $req ): array {
		$result = self::calculator()->calculate( $req );
		$out    = array();
		foreach ( array_merge( array_values( $result['lines'] ), array( $result['shipping'] ) ) as $line ) {
			foreach ( self::woo_taxes( $line, $result['jurisdictions'] ) as $rate_id => $tax ) {
				$out[ $rate_id ] = ( $out[ $rate_id ] ?? 0.0 ) + $tax;
			}
		}
		return $out;
	}

	/** Engine request for a whole order's items, without its fees and delivery. */
	public static function order_request( WC_Order $order, Address $to, bool $shipped_only = false ): Request {
		$req           = new Request( self::origin(), $to, self::order_date( $order ) );
		$req->decimals = wc_get_price_decimals();
		$req->currency = $order->get_currency();
		$req->buyer    = self::order_buyer( $order, $to );
		$req->exempt   = (bool) MannMade_Tax_Exemptions::order( $order, $to );
		$capped        = $shipped_only && self::caps_sales( $to, $req->date );
		foreach ( $capped ? self::order_lines_to( $order, $to ) : $order->get_items() as $id => $item ) {
			$product = $item->get_product();
			if ( $shipped_only && ! $capped && $product && ! $product->needs_shipping() ) {
				continue;
			}
			$code = $item->get_tax_status() === 'none' ? self::NOT_TAXED : ( $product ? self::code_for( $product ) : '' );
			$req->add_line( (string) $id, (float) $item->get_total(), $code, (float) $item->get_quantity(), self::supply_for( $product ?: null ) );
		}
		return $req;
	}

	/** The order's taxable items delivered (or billed) to $to, as cart_lines_to(). */
	private static function order_lines_to( WC_Order $order, Address $to ): array {
		return array_filter( $order->get_items(), static function ( $item ) use ( $order, $to ) {
			$product = $item->get_product();
			$dest    = $item->get_tax_status() === 'taxable' ? self::order_destination( $order, $product ? $product->needs_shipping() : true ) : null;
			return $dest && $dest->key() === $to->key();
		} );
	}

	/** Where an order is taxed: the shipping address for shipped goods when set, else the billing address; null with neither. */
	public static function order_destination( WC_Order $order, bool $shipped ): ?Address {
		if ( $shipped && $order->get_shipping_country() !== '' ) {
			return new Address( MannMade_Tax_Store::taxed_as( (string) $order->get_shipping_country() ), $order->get_shipping_state(), $order->get_shipping_postcode(), $order->get_shipping_city(), $order->get_shipping_address_1() );
		}
		if ( $order->get_billing_country() === '' ) {
			return null;
		}
		return new Address( MannMade_Tax_Store::taxed_as( (string) $order->get_billing_country() ), $order->get_billing_state(), $order->get_billing_postcode(), $order->get_billing_city(), $order->get_billing_address_1() );
	}

	/** Transaction date: when the order was created (a renewal's own date). */
	public static function order_date( WC_Order $order ): string {
		$created = $order->get_date_created();
		return $created ? $created->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
	}

	/* ── Rates in WooCommerce's shape ────────────────────────────────────── */

	/**
	 * WooCommerce rate array for one line at one address:
	 * [tax_rate_id => [rate %, label, shipping, compound]]. Empty when the
	 * place isn't charged (no data, or on the "Don't charge tax in…" list)
	 * or the code is exempt there. Each rate is the
	 * line's tax over its net, so a line under a cap (Tennessee, Alaska)
	 * gets the effective rate for its price and quantity.
	 *
	 * @param array $line  [amount, code, quantity, supply (supply_for())].
	 * @param array $buyer The request's (cart_buyer()); empty for a consumer.
	 * @param array $sale  currency; inclusive: whether the amounts hold their tax, where that decides a limit on imports; before: the lines of the same sale that come first, where a cap covers
	 *                     the whole sale (caps_sales()); goods: the value of all its goods, where a limit on imports counts it.
	 */
	public static function woo_rates( Address $to, string $date, array $line, array $buyer = array(), array $sale = array() ): array {
		list( $amount, $code, $quantity, $supply ) = $line;
		// Where rates don't depend on the amount, one $100 probe serves every line.
		$rules = self::store()->region_rules( $to->region(), $date );
		$up    = ( $rules['rounding_method'] ?? '' ) === 'up';
		if ( $amount <= 0 || ! self::by_amount( $to, $date ) ) {
			$amount   = 100.0;
			$quantity = 1.0;
		}
		$memo   = $to->key() . "|$code|$supply|$date|" . round( $amount, 2 ) . "|$quantity|" . ( $buyer['type'] ?? '' ) . ( $buyer['tax_id'] ?? '' ) . '|' . md5( wp_json_encode( $sale ) );
		if ( isset( self::$memo[ $memo ] ) ) {
			return self::$memo[ $memo ];
		}
		$req = new Request( self::origin(), $to, $date );
		foreach ( $sale['before'] ?? array() as $i => $l ) {
			$req->add_line( "before-$i", $l[0], $l[1], $l[2], $l[3] );
		}
		$req->add_line( 'probe', $amount, $code, $quantity, $supply );
		$req->currency    = (string) ( $sale['currency'] ?? '' );
		$req->consignment = $sale['goods'] ?? null;
		$req->price_mode  = empty( $sale['inclusive'] ) ? 'exclusive' : 'inclusive';
		$req->buyer = $buyer + $req->buyer;
		$result = self::calculator()->calculate( $req );
		$line   = $result['lines']['probe'];
		$out    = array();
		foreach ( $line['jurisdictions'] as $jid => $j ) {
			if ( $j['rate'] <= 0 || $j['tax'] <= 0 ) {
				continue;
			}
			$rate_id = self::rate_id( $result['jurisdictions'][ $jid ] );
			if ( $rate_id ) {
				$tax             = $up ? Calculator::round_amount( $j['tax'], 'up', (int) ( $rules['decimals'] ?? 2 ) ) : $j['tax'];
				$out[ $rate_id ] = array(
					'rate'     => round( 100 * $tax / ( $line['net'] > 0 ? $line['net'] : $amount ), 8 ), // a capped line's effective rate has no last digit
					'label'    => self::label( $result['jurisdictions'][ $jid ] ),
					'shipping' => 'yes',
					'compound' => 'no',
				);
			}
		}
		return self::$memo[ $memo ] = $out;
	}

	/** Engine line → WooCommerce taxes array [tax_rate_id => amount]. */
	private static function woo_taxes( array $line, array $jurisdictions ): array {
		$out = array();
		foreach ( $line['jurisdictions'] as $jid => $j ) {
			if ( $j['tax'] == 0 || empty( $jurisdictions[ $jid ] ) ) { // phpcs:ignore Universal.Operators.StrictComparisons -- float zero.
				continue;
			}
			$rate_id = self::rate_id( $jurisdictions[ $jid ] );
			if ( $rate_id ) {
				$out[ $rate_id ] = ( $out[ $rate_id ] ?? 0 ) + $j['tax'];
			}
		}
		return $out;
	}

	/** "Wisconsin State Tax", "Dane County Tax"; outside the US the reviewed name as written ("Germany VAT"). */
	public static function label( array $j ): string {
		if ( ( $j['country'] ?? 'US' ) !== 'US' ) {
			return trim( $j['name'] );
		}
		return ucwords( trim( $j['name'] ) ) . ( $j['type'] === 'state' ? ' State Tax' : ' Tax' );
	}

	/**
	 * The woocommerce_tax_rates row standing for a jurisdiction, created on
	 * first use (normally ahead of time by sync_rate_rows()).
	 */
	public static function rate_id( array $j ): int {
		$ids = (array) MannMade_Tax_Options::get( self::RATE_IDS_KEY, array() );
		if ( ! empty( $ids[ $j['id'] ] ) ) {
			return (int) $ids[ $j['id'] ];
		}
		$ids[ $j['id'] ] = self::insert_rate( $j );
		MannMade_Tax_Options::set( self::RATE_IDS_KEY, $ids );
		return $ids[ $j['id'] ];
	}

	/** Creates a jurisdiction's woocommerce_tax_rates row; the caller saves the id. */
	private static function insert_rate( array $j ): int {
		self::ensure_tax_class();
		return (int) WC_Tax::_insert_tax_rate( array(
			'tax_rate_country'  => $j['country'] ?? 'US',
			'tax_rate_state'    => $j['state'],
			'tax_rate'          => (string) round( (float) ( $j['rate'] ?? 0 ) * 100, 4 ),
			'tax_rate_name'     => self::label( $j ),
			'tax_rate_priority' => self::TYPE_ORDER[ $j['type'] ] ?? 4,
			'tax_rate_compound' => 0,
			'tax_rate_shipping' => 1,
			'tax_rate_order'    => 0,
			'tax_rate_class'    => self::TAX_CLASS,
		) );
	}

	/**
	 * After a package import: create rows for new jurisdictions and refresh
	 * names and current rates on existing ones (they're labels; the rate the
	 * cart charges always comes from the engine).
	 */
	public static function sync_rate_rows(): void {
		global $wpdb;
		if ( ! class_exists( 'WC_Tax' ) ) {
			return;
		}
		$store = new MannMade_Tax_Store();
		$today = current_time( 'Y-m-d' );
		$ids   = (array) MannMade_Tax_Options::get( self::RATE_IDS_KEY, array() );
		$added = false;
		foreach ( array_keys( MannMade_Tax_Store::active_versions() ) as $name ) {
			$name = (string) $name;
			if ( $name === MannMade_Tax_Store::GLOBAL_KEY ) {
				continue;
			}
			// audit-ok: one query per package the store keeps (its home one and the few it added)
			$jids  = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . MannMade_Tax_Install::table( 'jurisdictions' ) . ' WHERE state = %s AND ver = %s', $store->key( $name ), $store->version( $name ) ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- the plugin's own table, which no WordPress API reads; table names come from MannMade_Tax_Install::table() (fixed names); values are placeholders.
			$meta  = $store->jurisdictions( $jids );
			$rates = $store->rates( $jids, $today, self::ships_from_outside( $name ) );
			foreach ( $meta as $jid => $j ) {
				$j['rate'] = $rates[ $jid ] ?? 0;
				if ( empty( $ids[ $jid ] ) ) {
					$ids[ $jid ] = self::insert_rate( $j );
					$added       = true;
					continue;
				}
				WC_Tax::_update_tax_rate( (int) $ids[ $jid ], array(
					'tax_rate'      => (string) round( $j['rate'] * 100, 4 ),
					'tax_rate_name' => self::label( $j ),
				) );
			}
		}
		if ( $added ) {
			MannMade_Tax_Options::set( self::RATE_IDS_KEY, $ids ); // one write for every new jurisdiction
		}
	}

	/** Creates the MannMade Sales Tax tax class in WooCommerce if it's missing. */
	private static function ensure_tax_class(): void {
		if ( ! in_array( self::TAX_CLASS, WC_Tax::get_tax_class_slugs(), true ) ) {
			WC_Tax::create_tax_class( 'MannMade Sales Tax', self::TAX_CLASS );
		}
	}

	/* ── Product tax codes ───────────────────────────────────────────────── */

	/**
	 * What kind of sale a product is, which a scheme may depend on (the EU's
	 * scheme for sellers outside it covers downloads and services, not
	 * goods): shipped goods, a digital product, or a service. A service's tax
	 * code decides, also for a product the merchant didn't mark as virtual. No
	 * product (deleted since the order) counts as goods.
	 */
	public static function supply_for( ?WC_Product $product ): string {
		$code = $product ? self::code_for( $product ) : '';
		if ( strpos( $code, self::SERVICE_CODES ) === 0 ) {
			return 'service';
		}
		if ( ! $product || $product->needs_shipping() ) {
			return 'goods';
		}
		return $product->is_downloadable() || array_intersect( self::DIGITAL_CODES, self::store()->code_chain( $code ) ) ? 'digital' : 'service';
	}

	/**
	 * A product's tax code: its own, else its parent's (variations), else its
	 * deepest category's default (a category without one uses its parent's),
	 * else the store's code for products that aren't shipped, else '' (the package default applies: goods).
	 */
	public static function code_for( WC_Product $product ): string {
		$key = 'code|' . $product->get_id();
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		$code = (string) $product->get_meta( self::CODE_META );
		$base = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : $product;
		if ( $code === '' && $base && $base !== $product ) {
			$code = (string) $base->get_meta( self::CODE_META );
		}
		if ( $code === '' && $base ) {
			$depth = -1;
			foreach ( (array) $base->get_category_ids() as $term_id ) {
				$line = array_merge( array( $term_id ), get_ancestors( $term_id, 'product_cat', 'taxonomy' ) ); // the category, its parent, and so on up
				foreach ( $line as $up => $id ) {
					$term_code = (string) get_term_meta( $id, self::CODE_META, true );
					if ( $term_code === '' ) {
						continue;
					}
					$d = count( $line ) - 1 - $up;
					if ( $d > $depth ) {
						$code  = $term_code;
						$depth = $d;
					}
					break;
				}
			}
		}
		if ( $code === '' && ! $product->needs_shipping() ) {
			$code = (string) MannMade_Tax_Options::get( self::UNSHIPPED_KEY, '' );
		}
		return self::$memo[ $key ] = $code;
	}

	/** Manual rows outside our class: what enabling would override for US addresses. */
	public static function manual_rates(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WooCommerce has no API that lists rate rows across tax classes.
		return (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT tax_rate_id, tax_rate_country, tax_rate_state, tax_rate, tax_rate_name, tax_rate_class FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_class <> %s AND (tax_rate_country = 'US' OR tax_rate_country = '') ORDER BY tax_rate_order",
			self::TAX_CLASS
		) );
	}
}
