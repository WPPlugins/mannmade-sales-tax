<?php
/**
 * Where the store charges tax and which places' data it keeps (program doc
 * §10.10.8 P0). Registration is not the plugin's concern: every address with
 * data is taxed, except in the places the merchant lists under "Don't charge
 * tax in…" (empty by default).
 *
 * Data: a store keeps its home place's package (its state in the US, its
 * country elsewhere) and the places the merchant adds. All of it would be
 * about 3.6 GB a store, so nothing more is synced until per-ZIP files arrive
 * (P1). An address whose place has no data keeps the store's own
 * WooCommerce rates outside the US (MannMade_Tax_Woo::decides()).
 *
 * @package MannMade\SalesTax
 */

use MannMade\SalesTax\Engine\Seller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MannMade_Tax_Places { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	/** Packages the merchant chose beyond the home one ('US-CA', 'DE', 'CA'). */
	const DATA_KEY = MannMade_Tax_Install::PLACES_KEY;
	/** "Don't charge tax in…": regions ('DE', 'US-WI', 'CA-QC'). */
	const OFF_KEY  = 'mannmade_sales_tax_not_charged';
	/** A region key: a country, or a country and one of its subdivisions. */
	const REGION   = '/^[A-Z]{2}(-[A-Z0-9]{1,3})?$/';

	/** @var Seller|null request memo */
	private static $seller;

	/** The store's country, as its tax sees it (Monaco is France). */
	public static function home_country(): string {
		return function_exists( 'WC' ) && WC()->countries ? MannMade_Tax_Store::taxed_as( (string) WC()->countries->get_base_country() ) : '';
	}

	/** The store's own package: its state in the US ('US-WI'), its country elsewhere; '' when the store address doesn't say. */
	public static function home(): string {
		$country = self::home_country();
		if ( $country !== 'US' ) {
			return $country;
		}
		$state = (string) WC()->countries->get_base_state();
		return $state !== '' ? 'US-' . $state : '';
	}

	/** @return string[] Packages the merchant added. */
	public static function chosen(): array {
		return array_values( array_filter( (array) MannMade_Tax_Options::get( self::DATA_KEY, array() ), 'is_string' ) );
	}

	/**
	 * Packages this store keeps: its home one and the ones the merchant added.
	 *
	 * @return string[]
	 */
	public static function package_names(): array {
		return array_values( array_unique( array_filter( array_merge( array( self::home() ), self::chosen() ) ) ) );
	}

	/** @return string[] US states whose data the store keeps ('WI'). */
	public static function us_states(): array {
		$out = array();
		foreach ( self::package_names() as $name ) {
			if ( strpos( $name, 'US-' ) === 0 ) {
				$out[] = substr( $name, 3 );
			}
		}
		return $out;
	}

	/** @return string[] The "Don't charge tax in…" list. */
	public static function excluded(): array {
		return array_values( array_filter( (array) MannMade_Tax_Options::get( self::OFF_KEY, array() ), 'is_string' ) );
	}

	/** The merchant as the calculator sees them: home country and the "Don't charge tax in…" list. */
	public static function seller(): Seller {
		return self::$seller ?? ( self::$seller = new Seller( self::home_country(), self::excluded() ) );
	}

	/**
	 * Can the store use a package's data? Not where it serves one scheme the
	 * store's own sales don't fall under: India's covers digital services
	 * sold from abroad, so a shop in India keeps its own WooCommerce rates.
	 */
	public static function serves( string $package ): bool {
		return MannMade_Tax_Store::scheme_only( $package ) === '' || substr( $package, 0, 2 ) !== self::home_country();
	}

	/**
	 * Packages loaded on this store that it charges tax from: usable, and
	 * not on the "Don't charge tax in…" list.
	 *
	 * @return string[]
	 */
	public static function charged(): array {
		$out = array();
		foreach ( array_keys( MannMade_Tax_Store::active_versions() ) as $name ) {
			$name = (string) $name;
			if ( $name !== MannMade_Tax_Store::GLOBAL_KEY && self::serves( $name ) && ! self::seller()->excludes( $name ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * Adds a place's data or takes it away. Adding queues a sync; removing
	 * drops the package unless it is the home one.
	 */
	public static function choose( string $region, bool $on ): void {
		$name = self::package_for( self::region( $region ) );
		$all  = array_values( array_diff( self::chosen(), array( $name ) ) );
		if ( $on ) {
			$all[] = $name;
		}
		MannMade_Tax_Options::set( self::DATA_KEY, $all );
		self::record( $on ? 'tax_data_place.add' : 'tax_data_place.remove', $name );
		if ( $on ) {
			MannMade_Tax_Packages::queue_sync();
		} elseif ( $name !== self::home() ) {
			MannMade_Tax_Packages::drop_state( $name );
		}
	}

	/** Puts a region on the "Don't charge tax in…" list, or takes it off. */
	public static function exclude( string $region, bool $on ): void {
		$region = self::region( $region );
		$all    = array_values( array_diff( self::excluded(), array( $region ) ) );
		if ( $on ) {
			$all[] = $region;
		}
		sort( $all );
		MannMade_Tax_Options::set( self::OFF_KEY, $all );
		self::$seller = null;
		self::record( $on ? 'tax_not_charged.add' : 'tax_not_charged.remove', $region );
	}

	/** 'US-WI' → 'US-WI'; 'CA-BC' → 'CA'; 'DE' → 'DE'. */
	public static function package_for( string $region ): string {
		return strpos( $region, 'US-' ) === 0 ? $region : substr( $region, 0, 2 );
	}

	/** A region key from input, or an exception. */
	private static function region( string $region ): string {
		$region = strtoupper( trim( $region ) );
		if ( ! preg_match( self::REGION, $region ) || $region === 'US' ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text goes to the log and the status line, escaped where it is shown.
			throw new \InvalidArgumentException( "'$region' is not an ISO 3166 code (DE, US-WI, CA-BC)" );
		}
		return $region;
	}

	/** One log line per change. */
	private static function record( string $action, string $region ): void {
		MannMade_Tax_Log::record( $action, array( 'object_type' => 'tax_place', 'object_id' => $region ) );
	}
}
