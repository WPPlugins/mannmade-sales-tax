<?php
/**
 * Who is selling, and where they charge tax (program doc §10.10.8 P0).
 *
 * There are no registrations: every address with data is taxed, except in
 * the places the merchant lists under "Don't charge tax in…" (`$excluded`).
 * Which tax applies to a seller from elsewhere follows the seller's home
 * country and the kind of supply, through the schemes in the global package
 * (DataSource::schemes()):
 *
 * - At home (the destination's country is the seller's), every kind of
 *   supply is taxed.
 * - A scheme decides only the regions it lists, and only for the sellers it
 *   is for: 'outside' schemes for sellers based outside its regions (the EU's
 *   non-Union OSS and IOSS, Canada's simplified GST/HST, India's OIDAR),
 *   'inside' schemes for sellers based inside them, or sending goods from
 *   inside them (the EU's Union OSS). Where one of the seller's schemes lists
 *   a region, the region is taxed for the kinds of supply those schemes
 *   cover: a US seller's downloads to Germany are, its goods are taxed at
 *   import unless the IOSS takes them.
 * - A region no scheme of the seller's lists is taxed for everything (a US
 *   state, the UK, a Canadian province's own sales tax).
 *
 * A scheme whose side the data doesn't state ('', a global package from
 * before 0.11.0) is not used.
 *
 * @package MannMade\SalesTax\Engine
 */

namespace MannMade\SalesTax\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Seller {

	const SUPPLY_TYPES = array( 'goods', 'service', 'digital' );

	/** @var string Home country, ISO 3166-1 alpha-2 ('' when unknown: a seller from abroad everywhere). */
	public $country;
	/** @var array<string,true> Regions the merchant doesn't charge tax in ('DE', 'US-WI', 'CA-QC'). */
	private $excluded = array();
	/** @var array<string,array> region => that region's schemes, keyed once per region (one Seller serves one Calculator, so one DataSource). */
	private $listing = array();

	/** @param string[] $excluded Regions not to charge tax in; a country covers its subdivisions. */
	public function __construct( string $country = '', array $excluded = array() ) {
		$this->country = strtoupper( $country );
		foreach ( $excluded as $region ) {
			$region = strtoupper( trim( (string) $region ) );
			if ( $region !== '' ) {
				$this->excluded[ $region ] = true;
			}
		}
	}

	/** Is $region on the merchant's "Don't charge tax in…" list, itself or through its country ('CA' covers 'CA-QC')? */
	public function excludes( string $region ): bool {
		return isset( $this->excluded[ $region ] ) || isset( $this->excluded[ substr( $region, 0, 2 ) ] );
	}

	/**
	 * Does the seller charge $region's tax on $supply?
	 *
	 * @param array<string,array{regions:string[],supply:string[],seller?:string}> $schemes From DataSource::schemes().
	 * @param array<string,true> $except Schemes that don't count for this sale (ImportLimits::no_schemes()).
	 * @param string             $from   The country the goods are sent from.
	 */
	public function covers( string $region, string $supply, array $schemes, array $except = array(), string $from = '' ): bool {
		if ( $this->excludes( $region ) ) {
			return false;
		}
		if ( $this->country !== '' && substr( $region, 0, 2 ) === $this->country ) {
			return true;
		}
		$listed = false;
		foreach ( $this->schemes_listing( $region, $schemes ) as $id => $s ) {
			if ( ! $this->is_for( $s, $supply, $from ) ) {
				continue;
			}
			$listed = true;
			if ( ! isset( $except[ $id ] ) && isset( $s['supply'][ $supply ] ) ) {
				return true;
			}
		}
		return ! $listed;
	}

	/**
	 * Is a scheme one this seller would use: an 'outside' scheme when the
	 * seller is based outside its countries, an 'inside' one when based in
	 * them or, for goods, sending them from there.
	 *
	 * @param array{countries:array<string,true>,seller:string} $s
	 */
	private function is_for( array $s, string $supply, string $from ): bool {
		$home = $this->country !== '' && isset( $s['countries'][ $this->country ] );
		if ( $s['seller'] === 'outside' ) {
			return ! $home;
		}
		return $s['seller'] === 'inside' && ( $home || ( $supply === 'goods' && $from !== '' && isset( $s['countries'][ $from ] ) ) );
	}

	/**
	 * The schemes that list $region, as keyed sets.
	 *
	 * @return array<string,array{supply:array<string,true>,countries:array<string,true>,seller:string}>
	 */
	private function schemes_listing( string $region, array $schemes ): array {
		if ( ! isset( $this->listing[ $region ] ) ) {
			$this->listing[ $region ] = array();
			foreach ( $schemes as $id => $s ) {
				$regions = (array) ( $s['regions'] ?? array() );
				if ( in_array( $region, $regions, true ) ) { // audit-ok: once per region and scheme (a handful), kept for the request
					$this->listing[ $region ][ $id ] = array(
						'supply'    => array_fill_keys( (array) $s['supply'], true ),
						'countries' => array_fill_keys( array_map( static fn( $r ) => substr( (string) $r, 0, 2 ), $regions ), true ),
						'seller'    => (string) ( $s['seller'] ?? '' ),
					);
				}
			}
		}
		return $this->listing[ $region ];
	}
}
