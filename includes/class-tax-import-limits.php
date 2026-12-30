<?php
/**
 * What the engine needs to leave dear goods from abroad to customs
 * (ImportLimits): the values up to which the seller collects, from the
 * global package, and exchange rates to hold them against the store's
 * currency.
 *
 * Rates are the European Central Bank's, fetched by the tax server and
 * signed like its packages; the daily sync brings them, and the last ones
 * stay in use when it can't. Nothing is fetched while tax is worked out.
 *
 * @package MannMade\SalesTax
 */

use MannMade\SalesTax\Engine\Address;
use MannMade\SalesTax\Engine\ArrayDataSource;
use MannMade\SalesTax\Engine\Package;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MannMade_Tax_Import_Limits { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	const LIMITS_KEY = 'mannmade_sales_tax_import_limits';
	const RATES_KEY  = 'mannmade_sales_tax_exchange_rates';
	/** The name the tax server signs the rates under. */
	const NAME       = 'rates';

	/** @return array<string,array{amount:float,currency:string,per:string}> DataSource::import_limits() */
	public static function all(): array {
		return (array) MannMade_Tax_Options::get( self::LIMITS_KEY, array() );
	}

	/** DataSource::exchange_rate() */
	public static function exchange_rate( string $from, string $to ): ?float {
		return ArrayDataSource::cross_rate( (array) ( ( (array) MannMade_Tax_Options::get( self::RATES_KEY, array() ) )['rates'] ?? array() ), $from, $to );
	}

	/** Whether the value of goods the store sends to $to can decide who taxes them. */
	public static function applies( Address $to ): bool {
		return MannMade_Tax_Woo::origin()->country !== $to->country && in_array( $to->country, array_column( self::charged(), 'country' ), true );
	}

	/**
	 * The limits of the countries the store charges tax in, their own or a
	 * scheme's that covers them (the EU's IOSS).
	 *
	 * @return array<int,array{country:string,currency:string}>
	 */
	private static function charged(): array {
		$limits = self::all();
		if ( ! $limits ) {
			return array();
		}
		$charged = array_flip( MannMade_Tax_Places::charged() );
		$schemes = MannMade_Tax_Woo::store()->schemes();
		$out     = array();
		foreach ( $limits as $id => $limit ) {
			foreach ( isset( $schemes[ $id ] ) ? $schemes[ $id ]['regions'] : array( $id ) as $country ) {
				if ( isset( $charged[ $country ] ) ) {
					$out[] = array( 'country' => $country, 'currency' => $limit['currency'] );
				}
			}
		}
		return $out;
	}

	/**
	 * Part of the daily sync: fresh rates, where a limit is in another
	 * currency than the store's.
	 *
	 * @throws \RuntimeException When the answer can't be read or verified.
	 */
	public static function sync_rates(): void {
		if ( ! array_diff( array_column( self::charged(), 'currency' ), array( get_woocommerce_currency() ) ) ) {
			return;
		}
		$answer = MannMade_Tax_Packages::is_self_hosted() ? MMI_Taxsrv_Rates::signed() : json_decode( MannMade_Tax_Packages::api( 'GET', '/rates', null, 30 ), true );
		if ( ! isset( $answer['manifest'], $answer['sig'], $answer['payload'] ) ) {
			throw new \RuntimeException( 'the tax server sent no exchange rates' );
		}
		$manifest = Package::verify( (string) $answer['manifest'], (string) $answer['sig'], (string) $answer['payload'], MannMade_Tax_Keys::public_keys() );
		$rates    = json_decode( (string) $answer['payload'], true );
		if ( $manifest['name'] !== self::NAME || empty( $rates['USD'] ) ) {
			throw new \RuntimeException( 'the tax server\'s exchange rates are unreadable' );
		}
		MannMade_Tax_Options::set( self::RATES_KEY, array( 'date' => $manifest['version'], 'rates' => array_map( 'floatval', $rates ) ) );
	}
}
