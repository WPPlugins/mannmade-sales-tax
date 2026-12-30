<?php
/**
 * A DataSource over plain arrays. The payload format is described at the class.
 *
 * @package MannMade\SalesTax\Engine
 */

namespace MannMade\SalesTax\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * DataSource over decoded package payloads, held in memory. Used by the
 * tests and the regression runner, and the reference reading of the package
 * format: the plugin's table-backed store must answer exactly as this does.
 *
 * Package payload, format 1 (one per state; rows are positional arrays to
 * keep files small; dates are 'Y-m-d', '' = open-ended):
 *
 *   format, state, version
 *   sets:          [[jurisdiction id, …], …]            deduplicated id sets
 *   jurisdictions: [[id, type, code, name, coverage], …]
 *   rates:         [[jurisdiction id, rate, from, to, remote rate?], …]; the fifth
 *                  only where a seller outside the state charges another rate
 *                  (a city with a sales tax and no use tax: 0)
 *   zip5:          [[zip5, set, weight, from, to], …]   every ZIP5's candidate sets;
 *                  weight = how many ZIP+4/address records carry that set
 *   zip4:          [[zip5, plus4_lo, plus4_hi, set, from, to], …]
 *   address:       [[zip5, predir, name, suffix, postdir, lo, hi, parity, set, from, to, prefix], …]
 *                  parity: 'O' odd, 'E' even, 'B' both. prefix: grid-address
 *                  prefix shared by lo and hi ("W" in W5100-W5199), usually ''. zip4 and address rows are
 *                  only shipped for ZIP5s whose records span more than one set;
 *                  everywhere else the zip5 row is already exact.
 *
 * On the wire a payload is gzipped NDJSON (Package::write / Package::stream):
 * a header object line, then one ["section", …row] line per row.
 *   taxability:    [[code, applies, jurisdiction|null, treatment, rate|null, from, to, source, price?, who?], …];
 *                  who: DataSource::WHO, with a null price where the treatment takes none
 *   rules:         [[intrastate_sourcing, shipping, handling, rounding, state jurisdiction, from, to, source], …]
 *   caps:          [[jurisdiction id, 'transaction'|'item'|'service', amount, from, to], …]
 *                  only where a jurisdiction taxes a sale up to an amount (Caps)
 *
 * Format 2 (ADR-0014): the same sections, plus:
 *   header region: the package's key ('DE', 'CA', later 'US-WI'). Format 1
 *                  payloads are keyed 'US-' . state.
 *   jurisdictions: a 6th field, the region the jurisdiction's tax belongs to
 *                  ('' = the package's region; 'CA-BC' for British Columbia's PST).
 *   regions:       [[subdivision, postcode prefix, set, from, to], …] where a
 *                  country's addresses fall: the most specific row wins
 *                  (subdivision match, then the longest prefix). '' matches any.
 *   rules:         three more fields after source: rounding_method ('sst' |
 *                  'half_up' | 'up'), decimals (currency minor units), b2b ('charge' |
 *                  'reverse_charge'); then three for a state single-article
 *                  tax (Tennessee): the per-unit cap on local tax, the top of
 *                  the band the single-article tax applies to, and that tax's
 *                  jurisdiction ('' = none: the cap covers every item of
 *                  goods, as Florida's $5,000 does).
 *   taxability:    treatment 'flat' (applies 'local'): the line's whole local
 *                  rate is the row's rate, on one local jurisdiction; a row
 *                  naming the single-article jurisdiction says whether the
 *                  code is a single article.
 *
 * Global payload (name 'global', one for every site): format, version,
 *   default (the code an unclassified product gets),
 *   codes: [[code, parent|null, name, avalara, taxjar, stripe], …]
 *   nexus: [[state, sales|null, transactions|null, combine ('or'|'and'), period, incl_marketplace, incl_exempt, from, to, source], …]
 *          for every state, so the threshold monitor can say where sales
 *          have crossed one.
 *   schemes: [[id, regions[], supply[], name, seller], …] seller 'outside' or
 *          'inside' (Seller); missing before 0.11.0: the scheme isn't used.
 */
final class ArrayDataSource implements DataSource {

	/** @var array<string,array> region => payload */
	private $states = array();
	/** @var array<string,array<string,array>> "region|section" => ZIP5 => its rows, in file order; built on first use */
	private $by_zip = array();
	/** @var array<string,array{regions:string[],supply:string[]}> */
	private $schemes = array();
	/** @var array<string,array{amount:float,currency:string,per:string}> */
	private $import_limits = array();
	/** @var array<string,float> currency => units for one euro */
	private $rates = array();
	/** @var array<string,?string> code => parent */
	private $parents = array();
	/** @var string Code for products with no code, or an unknown one. */
	private $default = '';
	/** @var array<string,string[]> address key => ids */
	private $geocodes = array();

	/** Loads a region's package payload, keyed by its header region (format 2) or 'US-' . state (format 1). Chainable. */
	public function add_state( array $payload ): self {
		$region = (int) ( $payload['format'] ?? 1 ) >= 2 ? (string) $payload['region'] : 'US-' . $payload['state'];
		$this->states[ strtoupper( $region ) ] = $payload;
		$this->by_zip                          = array();
		return $this;
	}

	/** A region's zip5, zip4 or address rows for one ZIP5 (a state has hundreds of thousands). */
	private function rows_for_zip( string $region, string $section, string $zip5 ): array {
		$key = "$region|$section";
		if ( ! isset( $this->by_zip[ $key ] ) ) {
			$this->by_zip[ $key ] = array();
			foreach ( $this->states[ $region ][ $section ] ?? array() as $r ) {
				$this->by_zip[ $key ][ $r[0] ][] = $r;
			}
		}
		return $this->by_zip[ $key ][ $zip5 ] ?? array();
	}

	/** Loads the global payload: the code tree, the default code and any schemes. Chainable. */
	public function set_global( array $payload ): self {
		$this->parents = array();
		foreach ( $payload['codes'] as $row ) {
			$this->parents[ $row[0] ] = $row[1];
		}
		$this->default = (string) $payload['default'];
		$this->schemes = array();
		foreach ( $payload['schemes'] ?? array() as $row ) {
			$this->schemes[ $row[0] ] = array( 'regions' => (array) $row[1], 'supply' => (array) $row[2], 'seller' => (string) ( $row[4] ?? '' ) );
		}
		$this->import_limits = (array) ( $payload['import_limits'] ?? array() );
		$this->rates         = (array) ( $payload['exchange_rates'] ?? array() );
		return $this;
	}

	/** Seeds the geocode cache with an address's jurisdiction ids. Chainable. */
	public function add_geocode( Address $a, array $ids ): self { // audit-ok(dead-function): called by tests/engine-test.php:154 (geocode cache test)
		$this->geocodes[ $a->key() ] = $ids;
		return $this;
	}

	/** DataSource::import_limits() from the global payload's header. */
	public function import_limits(): array {
		return $this->import_limits;
	}

	/** DataSource::exchange_rate() from `exchange_rates` in the global payload (tests; a site gets its rates apart). */
	public function exchange_rate( string $from, string $to ): ?float {
		return self::cross_rate( $this->rates, $from, $to );
	}

	/** Shared by every DataSource: $to for one $from, from a table of units per euro. */
	public static function cross_rate( array $per_euro, string $from, string $to ): ?float {
		$per_euro['EUR'] = 1.0;
		return isset( $per_euro[ $from ], $per_euro[ $to ] ) && $per_euro[ $from ] > 0 ? $per_euro[ $to ] / $per_euro[ $from ] : null;
	}

	/** Shared by every DataSource: whether $date falls in a row's from–to range ('' = open-ended). */
	public static function in_effect( string $from, string $to, string $date ): bool {
		return ( $from === '' || $from <= $date ) && ( $to === '' || $date <= $to );
	}

	/** DataSource::cached_geocode() from the ids seeded with add_geocode(). */
	public function cached_geocode( Address $address, string $date ): ?array {
		return $this->geocodes[ $address->key() ] ?? null;
	}

	/** DataSource::by_address_range(): the best address row (match_rank()) matching one of the line's parses. */
	public function by_address_range( Address $address, string $date ): ?array {
		$p    = $this->states[ $address->region() ] ?? null;
		$rows = $this->rows_for_zip( $address->region(), 'address', $address->zip5 );
		if ( ! $p || ! $rows ) {
			return null;
		}
		foreach ( StreetParser::candidates( $address->line1 ) as $s ) {
			$best = null;
			$rank = null;
			foreach ( $rows as $r ) {
				if ( self::street_matches( $s, $r[1], $r[2], $r[3], $r[4] )
					&& $s['prefix'] === (string) ( $r[11] ?? '' )
					&& self::number_in_range( $s['number'], (int) $r[5], (int) $r[6], $r[7] )
					&& self::in_effect( $r[9], $r[10], $date ) ) {
					$k = self::match_rank( $s, $r[1], $r[3], $r[4], (int) $r[5], (int) $r[6], (int) $r[8] );
					if ( $rank === null || ( $k <=> $rank ) < 0 ) {
						$best = (int) $r[8];
						$rank = $k;
					}
				}
			}
			if ( $best !== null ) {
				return $p['sets'][ $best ];
			}
		}
		return null;
	}

	/** DataSource::by_zip4(): the zip4 row whose range holds $plus4 on $date; of several, the narrowest, then the first. */
	public function by_zip4( string $region, string $zip5, string $plus4, string $date ): ?array {
		$p = $this->states[ $region ] ?? null;
		if ( ! $p ) {
			return null;
		}
		$best  = null;
		$width = PHP_INT_MAX;
		foreach ( $this->rows_for_zip( $region, 'zip4', $zip5 ) as $r ) {
			if ( $r[1] <= $plus4 && $plus4 <= $r[2] && (int) $r[2] - (int) $r[1] < $width && self::in_effect( $r[4], $r[5], $date ) ) {
				$best  = $p['sets'][ $r[3] ];
				$width = (int) $r[2] - (int) $r[1];
			}
		}
		return $best;
	}

	/** DataSource::by_zip5(): the ZIP5's sets with their weights summed, largest first. */
	public function by_zip5( string $region, string $zip5, string $date ): array {
		$p = $this->states[ $region ] ?? null;
		if ( ! $p ) {
			return array();
		}
		$weights = array();
		foreach ( $this->rows_for_zip( $region, 'zip5', $zip5 ) as $r ) {
			if ( self::in_effect( $r[3], $r[4], $date ) ) {
				$weights[ $r[1] ] = ( $weights[ $r[1] ] ?? 0 ) + (int) $r[2];
			}
		}
		arsort( $weights );
		$out = array();
		foreach ( $weights as $set => $w ) {
			$out[] = array( 'ids' => $p['sets'][ $set ], 'weight' => $w );
		}
		return $out;
	}

	/** DataSource::by_region(): the most specific regions row (subdivision, then longest postcode prefix). */
	public function by_region( string $region, string $subdivision, string $postcode, string $date ): ?array {
		$p     = $this->states[ $region ] ?? null;
		$best  = null;
		$score = -1;
		foreach ( $p['regions'] ?? array() as $r ) {
			if ( ( $r[0] !== '' && $r[0] !== $subdivision ) || ( $r[1] !== '' && strpos( $postcode, $r[1] ) !== 0 ) || ! self::in_effect( $r[3], $r[4], $date ) ) {
				continue;
			}
			$rank = ( $r[0] !== '' ? 1000 : 0 ) + strlen( $r[1] );
			if ( $rank > $score ) {
				$best  = $r;
				$score = $rank;
			}
		}
		return $best ? $p['sets'][ $best[2] ] : null;
	}

	/** DataSource::jurisdictions() across every loaded package. */
	public function jurisdictions( array $ids ): array {
		$want = array_fill_keys( $ids, true );
		$out  = array();
		foreach ( $this->states as $state => $p ) {
			foreach ( $p['jurisdictions'] as $r ) {
				if ( isset( $want[ $r[0] ] ) ) {
					$out[ $r[0] ] = array( 'id' => $r[0], 'state' => (string) ( $p['state'] ?? $state ), 'type' => $r[1], 'code' => $r[2], 'name' => $r[3], 'coverage' => $r[4] );
					if ( ( $r[5] ?? '' ) !== '' ) {
						$out[ $r[0] ]['region'] = $r[5];
					}
				}
			}
		}
		return $out;
	}

	/** DataSource::rates() across every loaded package. */
	public function rates( array $ids, string $date, bool $remote = false ): array {
		$want = array_fill_keys( $ids, true );
		$out  = array();
		foreach ( $this->states as $p ) {
			foreach ( $p['rates'] as $r ) {
				if ( isset( $want[ $r[0] ] ) && self::in_effect( $r[2], $r[3], $date ) ) {
					$out[ $r[0] ] = (float) ( $remote ? $r[4] ?? $r[1] : $r[1] );
				}
			}
		}
		return $out;
	}

	/** DataSource::taxability() from the region's taxability rows. */
	public function taxability( string $region, array $codes, string $date ): array {
		$p    = $this->states[ $region ] ?? null;
		$want = array_fill_keys( $codes, true );
		$out  = array();
		foreach ( $p['taxability'] ?? array() as $r ) {
			if ( isset( $want[ $r[0] ] ) && self::in_effect( $r[5], $r[6], $date ) ) {
				$out[] = array( 'code' => $r[0], 'applies' => $r[1], 'jurisdiction' => $r[2], 'treatment' => $r[3], 'rate' => $r[4] === null ? null : (float) $r[4], 'price' => (float) ( $r[8] ?? 0 ), 'who' => (string) ( $r[9] ?? '' ) );
			}
		}
		return $out;
	}

	/** DataSource::region_rules(): the first rules row in effect on $date. */
	public function region_rules( string $region, string $date ): ?array {
		foreach ( $this->states[ $region ]['rules'] ?? array() as $r ) {
			if ( self::in_effect( $r[5], $r[6], $date ) ) {
				$rules = array( 'intrastate_sourcing' => $r[0], 'shipping' => $r[1], 'handling' => $r[2], 'rounding' => $r[3], 'jurisdiction' => $r[4] );
				if ( isset( $r[8] ) ) {
					$rules += array( 'rounding_method' => (string) $r[8], 'decimals' => (int) $r[9], 'b2b' => (string) $r[10] );
				}
				if ( isset( $r[13] ) && (float) $r[11] > 0 ) {
					$rules += array( 'single_article_cap' => (float) $r[11], 'single_article_to' => (float) $r[12], 'single_article_jurisdiction' => (string) $r[13] );
				}
				return $rules;
			}
		}
		return null;
	}

	/** DataSource::caps() from the region's caps rows. */
	public function caps( string $region, string $date ): array {
		$out = array();
		foreach ( $this->states[ $region ]['caps'] ?? array() as $r ) {
			if ( self::in_effect( $r[3], $r[4], $date ) ) {
				$out[ $r[0] ][ $r[1] ] = (float) $r[2];
			}
		}
		return $out;
	}

	/** DataSource::schemes() from the global payload. */
	public function schemes(): array {
		return $this->schemes;
	}

	/** DataSource::code_chain(), at most 16 levels deep. */
	public function code_chain( string $code ): array {
		if ( ! array_key_exists( $code, $this->parents ) ) {
			$code = $this->default;
		}
		$chain = array();
		for ( $c = $code; $c !== null && count( $chain ) < 16; $c = $this->parents[ $c ] ?? null ) {
			$chain[] = $c;
		}
		return $chain;
	}

	/** DataSource::version(): the loaded payload's version for the region. */
	public function version( string $region ): string {
		return (string) ( $this->states[ $region ]['version'] ?? '' );
	}

	/** Shared by every DataSource: does a parsed street match a range record's parts? */
	public static function street_matches( array $s, string $predir, string $name, string $suffix, string $postdir ): bool {
		if ( $s['name'] !== $name ) {
			return false;
		}
		// A part the customer left out is not a mismatch; a different one is.
		foreach ( array( 'predir' => $predir, 'suffix' => $suffix, 'postdir' => $postdir ) as $k => $v ) {
			if ( $s[ $k ] !== '' && $v !== '' && $s[ $k ] !== $v ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Shared by every DataSource: how well a matching address row fits, lower
	 * first. A row that leaves blank a part the customer typed (direction,
	 * suffix) fits worse than one that names it: SST's Kansas file has
	 * "S OAK" 1-99 (county only) and "S OAK ST" 2-98 (Grinnell) for the same
	 * houses, and "2 S Oak St" is in Grinnell. Then the narrower number range,
	 * then the lower set index, so every source picks the same row whatever
	 * order its rows come in.
	 *
	 * @return int[] Compare with <=>.
	 */
	public static function match_rank( array $s, string $predir, string $suffix, string $postdir, int $lo, int $hi, int $set ): array {
		$blank = 0;
		foreach ( array( 'predir' => $predir, 'suffix' => $suffix, 'postdir' => $postdir ) as $k => $v ) {
			if ( $s[ $k ] !== '' && $v === '' ) {
				++$blank;
			}
		}
		return array( $blank, $hi - $lo, $set );
	}

	/** Shared by every DataSource: whether house number $n is in lo–hi with the right parity ('O' odd, 'E' even, 'B' both). */
	public static function number_in_range( int $n, int $lo, int $hi, string $parity ): bool {
		if ( $n < $lo || $n > $hi ) {
			return false;
		}
		if ( $parity === 'O' ) {
			return $n % 2 === 1;
		}
		if ( $parity === 'E' ) {
			return $n % 2 === 0;
		}
		return true;
	}
}
