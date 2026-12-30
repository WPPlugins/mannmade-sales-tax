<?php
/**
 * A postal address, normalized once on construction so every lookup
 * (geocode cache, SST address ranges, ZIP+4, ZIP5) sees the same shape.
 *
 * @package MannMade\SalesTax\Engine
 */

namespace MannMade\SalesTax\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Address {

	/** @var string ISO 3166-1 alpha-2, upper case. */
	public $country;
	/** @var string Two-letter state/province code, upper case. */
	public $state;
	/** @var string Five-digit ZIP (US) or the full postcode elsewhere. */
	public $zip5;
	/** @var string Four-digit ZIP+4 add-on, or ''. */
	public $plus4;
	/** @var string Upper case. */
	public $city;
	/** @var string Street line as given (normalized by StreetParser when needed). */
	public $line1;

	/** Normalizes case and spacing; a US postcode is split into ZIP5 and ZIP+4, any other is kept whole without spaces. */
	public function __construct( string $country, string $state, string $postcode, string $city = '', string $line1 = '' ) {
		$this->country = strtoupper( trim( $country ) );
		$this->state   = strtoupper( trim( $state ) );
		$this->city    = strtoupper( trim( preg_replace( '/\s+/', ' ', $city ) ) );
		$this->line1   = trim( preg_replace( '/\s+/', ' ', $line1 ) );

		$this->zip5  = '';
		$this->plus4 = '';
		if ( $this->country === 'US' ) {
			$digits = preg_replace( '/\D/', '', $postcode );
			if ( strlen( $digits ) >= 5 ) {
				$this->zip5 = substr( $digits, 0, 5 );
			}
			if ( strlen( $digits ) === 9 ) {
				$this->plus4 = substr( $digits, 5, 4 );
			}
		} else {
			$this->zip5 = strtoupper( preg_replace( '/\s+/', '', $postcode ) );
		}
	}

	/** From an array with country, state, postcode (or zip), city and line1 (or address_1). */
	public static function from_array( array $a ): self {
		return new self(
			(string) ( $a['country'] ?? '' ),
			(string) ( $a['state'] ?? '' ),
			(string) ( $a['postcode'] ?? $a['zip'] ?? '' ),
			(string) ( $a['city'] ?? '' ),
			(string) ( $a['line1'] ?? $a['address_1'] ?? '' )
		);
	}

	/** The address as from_array() reads it, the ZIP+4 joined back as 12345-6789. */
	public function to_array(): array {
		return array(
			'country'  => $this->country,
			'state'    => $this->state,
			'postcode' => $this->plus4 !== '' ? $this->zip5 . '-' . $this->plus4 : $this->zip5,
			'city'     => $this->city,
			'line1'    => $this->line1,
		);
	}

	/** A US address with a state and a ZIP, so the US lookups can place it. */
	public function is_us(): bool {
		return $this->country === 'US' && $this->state !== '' && $this->zip5 !== '';
	}

	/**
	 * The package region this address is taxed under: a US state's own
	 * package ('US-WI'), otherwise the country's ('DE', 'CA'); a country's
	 * package resolves its own subdivisions (DataSource::by_region()).
	 */
	public function region(): string {
		return $this->country === 'US' ? 'US-' . $this->state : $this->country;
	}

	/**
	 * Stable key for the geocode cache: same street, ZIP and state, same key,
	 * however the customer typed the case or spacing.
	 */
	public function key(): string {
		$street = StreetParser::parse( $this->line1 );
		return hash( 'sha256', implode( '|', array(
			$this->country,
			$this->state,
			$this->zip5,
			$street ? $street['prefix'] . $street['number'] . ' ' . $street['street'] : strtoupper( $this->line1 ),
		) ) );
	}
}
