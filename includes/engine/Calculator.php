<?php
/**
 * The tax calculation itself (handoff §5.1, ADR-0014). Pure: reads only
 * through the DataSource it is given, writes nothing, calls nothing.
 *
 * Result shape (all amounts in the order currency):
 *
 *   state, region (package key, e.g. 'US-WI', 'DE'), country,
 *   reason ('' when tax applies, else marketplace | no_address |
 *   excluded | no_data | exempt | reverse_charge | import | outside_scheme),
 *   precision (rooftop | address | zip4 | zip5 | state | region | country | none),
 *   flags[] (ambiguous_zip, unresolved, excluded, taxed_at_import,
 *   outside_scheme, import_limit_unchecked),
 *   data_version, sourced_at ('destination' | 'origin'), price_mode,
 *   jurisdictions: id => {id, name, type, code, coverage, rate, taxable, tax}
 *   lines:         id => {amount, net, code, supply, tax, jurisdictions: id => {rate, taxable, tax}}
 *   shipping / handling: same shape as one line (id 'shipping' / 'handling')
 *   total_tax
 *
 * `amount` is what the caller passed; `net` is the amount without tax (the
 * same unless price_mode is 'inclusive'). Line and jurisdiction `tax` values
 * are unrounded within a line and rounded once at the end, per the region's
 * rounding rule: jurisdiction amounts always add up to total_tax.
 *
 * @package MannMade\SalesTax\Engine
 */

namespace MannMade\SalesTax\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Calculator {

	/** @var DataSource */
	private $data;
	/** @var Seller */
	private $seller;

	/**
	 * @param Seller|string[] $seller The merchant. A list of US states ('WI'), the
	 *                                shape the US tools still pass, is a seller
	 *                                based in the US.
	 */
	public function __construct( DataSource $data, $seller ) {
		$this->data   = $data;
		$this->seller = $seller instanceof Seller ? $seller : new Seller( 'US' );
	}

	/** Tax for one request, in the result shape described above. */
	public function calculate( Request $req ): array {
		$result = self::blank( $req );
		$rules  = $this->open( $req, $result );
		if ( $rules === null ) {
			return $result;
		}
		$imports = new ImportLimits( $req, $this->data, array_sum( array_column( $result['jurisdictions'], 'rate' ) ) );
		$covered = $this->coverage( $req, $result, $imports );
		$caps    = new Caps( array_intersect_key( $this->data->caps( $result['region'], $req->date ), $result['jurisdictions'] ) );
		$items   = $this->tax_items( $req, $result, $covered, $rules, $caps, $imports );
		$this->tax_extras( $req, $result, $rules, $covered, $items, $caps );
		if ( $imports->unchecked() ) {
			$result['flags'][] = 'import_limit_unchecked';
		}
		if ( $items['uncovered'] ) {
			$flags           = array( 'excluded' => 'excluded', 'import' => 'taxed_at_import', 'outside_scheme' => 'outside_scheme' );
			$result['flags'] = array_merge( $result['flags'], array_values( array_intersect_key( $flags, $items['uncovered'] ) ) );
			if ( ! $items['covered'] ) {
				$result['reason'] = (string) key( array_intersect_key( $flags, $items['uncovered'] ) );
			}
		}
		$this->round_result( $result, $rules );
		return $result;
	}

	/** The no-tax result for $req: every line, shipping and handling present with zero tax. */
	private static function blank( Request $req ): array {
		$result = array(
			'state'         => $req->to->state,
			'region'        => $req->to->region(),
			'country'       => $req->to->country,
			'reason'        => '',
			'precision'     => 'none',
			'flags'         => array(),
			'data_version'  => '',
			'sourced_at'    => 'destination',
			'price_mode'    => $req->price_mode,
			'jurisdictions' => array(),
			'lines'         => array(),
			'shipping'      => self::empty_line( $req->shipping, '', 'goods' ),
			'handling'      => self::empty_line( $req->handling, '', 'goods' ),
			'total_tax'     => 0.0,
		);
		foreach ( $req->lines as $line ) {
			$result['lines'][ $line['id'] ] = self::empty_line( $line['amount'], $line['code'], $line['supply'] );
		}
		return $result;
	}

	/**
	 * Everything before the arithmetic: the reasons not to tax, the region's
	 * rules, where the address is and its jurisdictions. Returns the rules
	 * (defaults filled), or null when $result already says why there's no tax.
	 */
	private function open( Request $req, array &$result ): ?array {
		$to     = $req->to;
		$region = $result['region'];
		if ( $req->marketplace !== '' ) {
			$result['reason'] = 'marketplace';
			return null;
		}
		if ( $to->country === '' || ( $to->country === 'US' && ! $to->is_us() ) ) {
			$result['reason'] = 'no_address';
			return null;
		}
		if ( $this->seller->excludes( $region ) ) {
			$result['reason'] = 'excluded';
			return null;
		}
		$rules = $this->data->region_rules( $region, $req->date );
		if ( $rules === null ) {
			$result['reason']  = 'no_data';
			$result['flags'][] = 'no_data';
			return null;
		}
		$rules                 += array( 'rounding_method' => 'sst', 'decimals' => 2, 'b2b' => 'charge', 'single_article_cap' => 0.0, 'single_article_to' => 0.0, 'single_article_jurisdiction' => '' );
		$rules['decimals']      = $req->decimals ?? $rules['decimals'];
		$result['data_version'] = $this->data->version( $region );

		$origin = $req->from->region() === $region && $rules['intrastate_sourcing'] === 'origin' && ( $req->from->country !== 'US' || $req->from->is_us() );
		if ( $origin ) {
			$result['sourced_at'] = 'origin';
		}
		$remote              = $req->from->region() !== $region;
		$resolution          = $this->resolve( $origin ? $req->from : $to, $req->date, $rules['jurisdiction'], $remote );
		if ( $rules['intrastate_sourcing'] === 'presence' && ! $remote ) {
			$resolution['ids'] = $this->where_present( $resolution['ids'], $req, $rules['jurisdiction'] );
		}
		$result['precision'] = $resolution['precision'];
		$result['flags']     = array_merge( $result['flags'], $resolution['flags'] );
		// A state single-article tax (Tennessee's 2.75% on $1,600–$3,200 of one item) applies wherever the state's tax does.
		$sa = (string) $rules['single_article_jurisdiction'];
		if ( $sa !== '' && ! in_array( $sa, $resolution['ids'], true ) ) {
			$resolution['ids'][] = $sa;
		}

		$meta  = $this->data->jurisdictions( $resolution['ids'] );
		$rates = $this->data->rates( $resolution['ids'], $req->date, $remote );
		foreach ( $resolution['ids'] as $id ) {
			$m                              = $meta[ $id ] ?? array( 'id' => $id, 'state' => $to->state, 'type' => 'unknown', 'code' => '', 'name' => $id, 'coverage' => '' );
			$result['jurisdictions'][ $id ] = $m + array(
				'rate'    => (float) ( $rates[ $id ] ?? 0 ),
				'taxable' => 0.0,
				'tax'     => 0.0,
			);
		}

		if ( $req->exempt ) {
			$result['reason'] = 'exempt';
			return null;
		}
		if ( $rules['b2b'] === 'reverse_charge' && $req->buyer['type'] === 'b2b' && $req->buyer['tax_id_valid'] && $this->seller->country !== $to->country ) {
			$result['reason'] = 'reverse_charge';
			return null;
		}
		return $rules;
	}

	/**
	 * The jurisdictions at the buyer's address that a seller in the state
	 * collects for where local tax follows the seller's presence (Alabama):
	 * the state's, and those that also tax the ship-from address. A county
	 * with several rates has a code for each that starts with its own, and
	 * counts as one county.
	 *
	 * @param string[] $ids
	 * @return string[]
	 */
	private function where_present( array $ids, Request $req, string $top_jurisdiction ): array {
		$home = $this->resolve( $req->from, $req->date, $top_jurisdiction )['ids'];
		$meta = $this->data->jurisdictions( array_merge( $ids, $home ) );
		$key  = static fn( string $id ): string => ( $meta[ $id ]['type'] ?? '' ) === 'county' ? 'county ' . substr( (string) $meta[ $id ]['code'], 0, 3 ) : $id;
		$here = array_flip( array_map( $key, $home ) );
		return array_values( array_filter( $ids, static fn( $id ) => $id === $top_jurisdiction || isset( $here[ $key( $id ) ] ) ) );
	}

	/**
	 * Which jurisdictions the seller charges, per kind of supply in the
	 * request (goods always: shipping follows it). Goods over a limit on
	 * imports aren't the seller's to tax.
	 *
	 * @return array<string,array<string,bool>> supply => jurisdiction id => covered
	 */
	private function coverage( Request $req, array $result, ImportLimits $imports ): array {
		$schemes = $this->data->schemes();
		$covered = array();
		foreach ( array_unique( array_merge( array( 'goods' ), array_column( $req->lines, 'supply' ) ) ) as $supply ) {
			foreach ( $result['jurisdictions'] as $id => $j ) {
				$covered[ $supply ][ $id ] = $this->seller->covers( $j['region'] ?? $result['region'], $supply, $schemes, $supply === 'goods' ? $imports->no_schemes() : array(), $req->from->country ) && ! ( $supply === 'goods' && $imports->all() );
			}
		}
		return $covered;
	}

	/**
	 * Taxes each item line. With inclusive prices the line's net is worked
	 * back from its amount and the rates it pays (approximately, for a line
	 * under a cap). A line whose code has a 'flat' local rule
	 * (Tennessee's 2.5% on specified digital products) pays that one rate in
	 * place of every local rate; a single article (single_article())
	 * pays local tax on at most the cap per unit and the single-article tax
	 * on the band above it (bases()). A jurisdiction's own cap (Caps) then
	 * limits what it taxes of the line. A rule on the price of one unit
	 * (DataSource::PRICED) looks at the line's amount over its quantity, or at the line's own
	 * `unit` when the amount holds a fee that isn't part of the price tag.
	 *
	 * `uncovered` says why some jurisdiction left a line untaxed: the
	 * merchant's "Don't charge tax in…" list ('excluded'), goods taxed at
	 * import ('import'), or a service or download no scheme of the seller's
	 * covers there ('outside_scheme').
	 *
	 * @return array{share:array<string,float>,total:float,covered:bool,uncovered:array<string,true>}
	 */
	private function tax_items( Request $req, array &$result, array $covered, array $rules, Caps $caps, ImportLimits $imports ): array {
		$top   = $rules['jurisdiction'];
		$sa    = (string) $rules['single_article_jurisdiction'];
		$ids   = array_keys( $result['jurisdictions'] );
		$index = $this->rule_index( $result['region'], $req );
		$items = array( 'share' => array_fill_keys( $ids, 0.0 ), 'total' => 0.0, 'covered' => false, 'uncovered' => array() );
		foreach ( $req->lines as $line ) {
			$out    = &$result['lines'][ $line['id'] ];
			// Without a single-article tax the cap covers every item of goods (Florida's county surtax).
			$single = $sa !== '' ? isset( $result['jurisdictions'][ $sa ] ) && $this->single_article( $index, $line['code'], $sa ) : $rules['single_article_cap'] > 0 && $line['supply'] === 'goods';
			$local  = $this->level_rule( $index, $line['code'], 'local' );
			$rates  = array();
			$free   = array();
			$qty    = $line['quantity'] > 0 ? (float) $line['quantity'] : 1.0;
			$unit   = $line['unit'] ?? $line['amount'] / $qty;
			$import = $imports->line( $line );
			foreach ( $ids as $id ) {
				if ( $import || ! $covered[ $line['supply'] ][ $id ] ) {
					$rates[ $id ] = 0.0;
					$why          = $import ? 'import' : ( $this->seller->excludes( $result['jurisdictions'][ $id ]['region'] ?? $result['region'] ) ? 'excluded' : ( $line['supply'] === 'goods' ? 'import' : 'outside_scheme' ) );
					$items['uncovered'][ $why ] = true;
					continue;
				}
				$items['covered'] = true;
				if ( $id === $sa ) {
					$rates[ $id ] = $single ? $result['jurisdictions'][ $id ]['rate'] : 0.0;
				} else {
					list( $rates[ $id ], $free[ $id ] ) = $this->effective_rate( $index, $line['code'], $result['jurisdictions'][ $id ], $top, $unit );
				}
			}
			if ( $local !== null && $local['treatment'] === 'flat' ) {
				self::flatten_local( $rates, $result['jurisdictions'], $top, $sa, (float) $local['rate'] );
			}
			$net             = $req->price_mode === 'inclusive' ? $line['amount'] / ( 1 + array_sum( $rates ) ) : $line['amount'];
			$out['net']      = $net;
			$items['total'] += $net;
			$bases           = self::bases( $ids, $net, (float) $line['quantity'], $single, $top, $sa, $rules );
			foreach ( $ids as $id ) {
				if ( $rates[ $id ] > 0 ) {
					if ( ( $free[ $id ] ?? 0.0 ) > 0 ) {
						$bases[ $id ] = max( 0.0, $bases[ $id ] - $free[ $id ] * $qty );
					}
					$items['share'][ $id ] += $bases[ $id ];
					$bases[ $id ]           = $caps->line( $id, $bases[ $id ], (float) $line['quantity'], $line['supply'] );
				}
				$this->apply( $out, $result['jurisdictions'][ $id ], $bases[ $id ], $rates[ $id ] );
			}
			unset( $out );
		}
		return $items;
	}

	/**
	 * Is this code a single article for the state single-article tax? Only
	 * a taxability row naming that jurisdiction says so (the most specific
	 * code in the chain with one); none means no.
	 */
	private function single_article( array $index, string $code, string $sa ): bool {
		foreach ( $index['chains'][ $code ] as $c ) {
			foreach ( $index['rules'][ $c ] ?? array() as $rule ) {
				if ( $rule['jurisdiction'] === $sa ) {
					return $rule['treatment'] !== 'exempt';
				}
			}
		}
		return false;
	}

	/**
	 * A 'flat' local rule: the whole local rate becomes $flat, carried by
	 * the local jurisdiction with the highest general rate (ties: lowest
	 * id); the other local jurisdictions pay nothing on the line.
	 *
	 * @param array<string,float> $rates
	 */
	private static function flatten_local( array &$rates, array $jurisdictions, string $top, string $sa, float $flat ): void {
		$main = null;
		foreach ( $rates as $id => $r ) {
			if ( $id === $top || $id === $sa || $r <= 0 ) {
				continue;
			}
			if ( $main === null || $jurisdictions[ $id ]['rate'] > $jurisdictions[ $main ]['rate'] || ( $jurisdictions[ $id ]['rate'] === $jurisdictions[ $main ]['rate'] && $id < $main ) ) {
				$main = $id;
			}
		}
		foreach ( $rates as $id => $r ) {
			if ( $id !== $top && $id !== $sa ) {
				$rates[ $id ] = $id === $main ? $flat : 0.0;
			}
		}
	}

	/**
	 * Taxable base per jurisdiction for one line: the net, except for a
	 * single article, where local jurisdictions take at most the cap per
	 * unit and the single-article jurisdiction the part of each unit's
	 * price between the cap and the band's top.
	 *
	 * @return array<string,float>
	 */
	private static function bases( array $ids, float $net, float $qty, bool $single, string $top, string $sa, array $rules ): array {
		$out = array_fill_keys( $ids, $net );
		if ( ! $single ) {
			return $out;
		}
		$qty  = $qty > 0 ? $qty : 1.0;
		$unit = $net / $qty;
		$cap  = (float) $rules['single_article_cap'];
		$to   = (float) $rules['single_article_to'];
		foreach ( $ids as $id ) {
			if ( $id === $sa ) {
				$out[ $id ] = $qty * max( 0.0, min( $unit, $to ) - $cap );
			} elseif ( $id !== $top && $cap > 0 ) {
				$out[ $id ] = $qty * min( $unit, $cap );
			}
		}
		return $out;
	}

	/** Shipping and handling follow the region's rule (handoff §5.1 step 4). */
	private function tax_extras( Request $req, array &$result, array $rules, array $covered, array $items, Caps $caps ): void {
		foreach ( array( 'shipping', 'handling' ) as $kind ) {
			$amount = $kind === 'shipping' ? $req->shipping : $req->handling;
			if ( $amount <= 0 ) {
				continue;
			}
			$weight = array();
			$factor = 0.0;
			foreach ( $result['jurisdictions'] as $id => $j ) {
				switch ( $covered['goods'][ $id ] && $id !== $rules['single_article_jurisdiction'] ? $rules[ $kind ] : 'exempt' ) {
					case 'taxable':
						$weight[ $id ] = 1.0;
						break;
					case 'proportional':
						$weight[ $id ] = $items['total'] > 0 ? $items['share'][ $id ] / $items['total'] : 0.0;
						break;
					default:
						$weight[ $id ] = 0.0;
				}
				$factor += $weight[ $id ] * $j['rate'];
			}
			$net                    = $req->price_mode === 'inclusive' ? $amount / ( 1 + $factor ) : $amount;
			$result[ $kind ]['net'] = $net;
			foreach ( $weight as $id => $w ) {
				$base = $caps->charge( $id, $net * $w );
				$this->apply( $result[ $kind ], $result['jurisdictions'][ $id ], $base, $base > 0 ? $result['jurisdictions'][ $id ]['rate'] : 0.0 );
			}
		}
	}

	/** Rounds the tax the region's way (handoff §5.1 step 5), over the whole order or line by line, and totals it. */
	private function round_result( array &$result, array $rules ): void {
		$groups = array( array_column( $result['jurisdictions'], 'tax', 'id' ) );
		if ( $rules['rounding'] === 'line' ) {
			$groups = array();
			foreach ( array_merge( array_values( $result['lines'] ), array( $result['shipping'], $result['handling'] ) ) as $l ) {
				$groups[] = array_map( static fn( $j ) => $j['tax'], $l['jurisdictions'] );
			}
		}
		$tax = array_fill_keys( array_keys( $result['jurisdictions'] ), 0.0 );
		foreach ( $groups as $group ) {
			foreach ( self::round_taxes( $group, $rules['rounding_method'], $rules['decimals'] ) as $id => $amount ) {
				$tax[ $id ] += $amount;
			}
		}
		foreach ( $result['jurisdictions'] as $id => &$j ) {
			$j['tax']     = round( $tax[ $id ], $rules['decimals'] );
			$j['taxable'] = round( $j['taxable'], $rules['decimals'] );
		}
		unset( $j );
		$result['total_tax'] = round( array_sum( $tax ), $rules['decimals'] );
	}

	/**
	 * Rounds one amount's taxes, keyed by jurisdiction. US state and local
	 * taxes ('sst') are one combined rate: their sum is rounded once and the
	 * cents spread, as states require or (SSUTA §324) allow, and as
	 * WooCommerce charges with "round at subtotal level" on. Other methods
	 * round each tax on its own (a GST and a provincial tax are separate).
	 *
	 * @param array<string,float> $taxes
	 * @return array<string,float>
	 */
	private static function round_taxes( array $taxes, string $method, int $decimals ): array {
		if ( $method === 'sst' ) {
			return self::spread( $taxes, self::round_amount( array_sum( $taxes ), $method, $decimals ), $decimals );
		}
		return array_map( static fn( $t ) => self::round_amount( $t, $method, $decimals ), $taxes );
	}

	/**
	 * Splits an already rounded $total over its unrounded $parts, in whole
	 * cents that add up to it: each part rounded down, then the cents left
	 * over to the parts that lost the most (ties: the earlier part).
	 *
	 * @param array<int|string,float> $parts
	 * @return array<int|string,float> Same keys and order.
	 */
	public static function spread( array $parts, float $total, int $decimals = 2 ): array {
		$scale = 10 ** $decimals;
		$units = array();
		$lost  = array();
		foreach ( $parts as $key => $part ) {
			$exact         = round( $part * $scale, 6 );
			$units[ $key ] = (int) floor( $exact );
			$lost[ $key ]  = $exact - $units[ $key ];
		}
		$keys  = array_keys( $parts );
		$order = array_flip( $keys );
		usort( $keys, static fn( $a, $b ) => round( $lost[ $b ] - $lost[ $a ], 6 ) <=> 0.0 ?: $order[ $a ] <=> $order[ $b ] );
		$left = (int) round( $total * $scale ) - array_sum( $units );
		foreach ( array_slice( $keys, 0, max( 0, $left ) ) as $key ) {
			++$units[ $key ];
		}
		return array_map( static fn( $u ) => (float) ( $u / $scale ), $units );
	}

	/**
	 * Jurisdictions for an address, most precise source first (handoff §5.1
	 * step 2). Never empty: with no match it falls back to the region's
	 * region-wide set when the package has one (a state's reviewed minimum
	 * rate, program doc T10: Nevada's own row is 0%, so an address SST's file
	 * can't place would otherwise pay nothing), else its top-level
	 * jurisdiction; either way flagged unresolved.
	 *
	 * @return array{ids:string[],precision:string,flags:string[]}
	 */
	public function resolve( Address $a, string $date, string $top_jurisdiction, bool $remote = false ): array {
		$region = $a->region();
		if ( $a->country !== 'US' ) {
			// An empty set is a real answer (a zone outside the tax, e.g. a
			// special territory); only null means no row matched.
			$ids = $this->data->by_region( $region, $a->state, $a->zip5, $date );
			return $ids !== null
				? array( 'ids' => $ids, 'precision' => 'region', 'flags' => array() )
				: array( 'ids' => array( $top_jurisdiction ), 'precision' => 'country', 'flags' => array() );
		}
		$ids = $this->data->cached_geocode( $a, $date );
		if ( $ids ) {
			return array( 'ids' => $ids, 'precision' => 'rooftop', 'flags' => array() );
		}
		$ids = $this->data->by_address_range( $a, $date );
		if ( $ids ) {
			return array( 'ids' => $ids, 'precision' => 'address', 'flags' => array() );
		}
		if ( $a->plus4 !== '' ) {
			$ids = $this->data->by_zip4( $region, $a->zip5, $a->plus4, $date );
			if ( $ids ) {
				return array( 'ids' => $ids, 'precision' => 'zip4', 'flags' => array() );
			}
		}
		$candidates = $this->data->by_zip5( $region, $a->zip5, $date );
		if ( $candidates ) {
			$flags = array();
			if ( count( $candidates ) > 1 ) {
				// Ambiguity only matters when the candidates' total rates differ.
				$totals = array();
				foreach ( $candidates as $c ) {
					$totals[ (string) round( array_sum( $this->data->rates( $c['ids'], $date, $remote ) ), 6 ) ] = true;
				}
				if ( count( $totals ) > 1 ) {
					$flags[] = 'ambiguous_zip';
				}
			}
			return array( 'ids' => $candidates[0]['ids'], 'precision' => 'zip5', 'flags' => $flags );
		}
		$floor = $this->data->by_region( $region, '', '', $date );
		return array( 'ids' => $floor ? $floor : array( $top_jurisdiction ), 'precision' => 'state', 'flags' => array( 'unresolved' ) );
	}

	/**
	 * Rules for every code in every line's chain, grouped by code: those for
	 * everyone and those for this buyer and seller (DataSource::WHO), which
	 * come first, so that pick_rule() prefers them among rules for the same
	 * place.
	 *
	 * @return array{chains:array<string,string[]>,rules:array<string,array>}
	 */
	private function rule_index( string $region, Request $req ): array {
		$chains = array();
		$codes  = array();
		foreach ( $req->lines as $line ) {
			if ( ! isset( $chains[ $line['code'] ] ) ) {
				$chains[ $line['code'] ] = $this->data->code_chain( $line['code'] );
				foreach ( $chains[ $line['code'] ] as $c ) {
					$codes[ $c ] = true;
				}
			}
		}
		$for     = array( 'business' => $req->buyer['type'] === 'b2b', 'home' => $req->from->region() === $region, 'remote' => $req->from->region() !== $region );
		$by_code = array();
		$general = array();
		foreach ( $this->data->taxability( $region, array_keys( $codes ), $req->date ) as $rule ) {
			$who = $rule['who'] ?? '';
			if ( $who === '' ) {
				$general[ $rule['code'] ][] = $rule;
			} elseif ( $for[ $who ] ?? false ) {
				$by_code[ $rule['code'] ][] = $rule;
			}
		}
		foreach ( $general as $code => $rules ) {
			$by_code[ $code ] = array_merge( $by_code[ $code ] ?? array(), $rules );
		}
		return array( 'chains' => $chains, 'rules' => $by_code );
	}

	/**
	 * Rate a line pays to one jurisdiction. The most specific code in the
	 * chain with a rule for this jurisdiction wins; within a code, a rule
	 * naming the jurisdiction beats one for its level. No rule: taxable.
	 * Levels: 'state' is the region's top jurisdiction (a US state, a
	 * country's national tax), 'local' everything under it (counties,
	 * cities, districts, a country's provinces).
	 *
	 * @param float $unit The price of one unit.
	 * @return array{0:float,1:float} The rate, and how much of each unit's price it leaves out.
	 */
	private function effective_rate( array $index, string $code, array $j, string $top, float $unit ): array {
		$level = $j['id'] === $top ? 'state' : 'local';
		foreach ( $index['chains'][ $code ] as $c ) {
			$best = self::pick_rule( $index['rules'][ $c ] ?? array(), $level, $j['id'], $unit );
			if ( $best !== null ) {
				switch ( $best['treatment'] ) {
					case 'exempt':
					case 'exempt_under':
						return array( 0.0, 0.0 );
					case 'reduced':
					case 'reduced_under':
					case 'reduced_over':
					case 'flat':
						return array( (float) $best['rate'], 0.0 );
					case 'exempt_part':
						return array( $j['rate'], (float) $best['price'] );
					default:
						return array( $j['rate'], 0.0 );
				}
			}
		}
		return array( $j['rate'], 0.0 );
	}

	/** The rule a code's chain gives one level (not a named jurisdiction), the same way effective_rate() picks it; null when none. */
	private function level_rule( array $index, string $code, string $level ): ?array {
		foreach ( $index['chains'][ $code ] as $c ) {
			$best = self::pick_rule( $index['rules'][ $c ] ?? array(), $level );
			if ( $best !== null ) {
				return $best;
			}
		}
		return null;
	}

	/**
	 * One code's rule for a jurisdiction: a rule naming $jurisdiction wins;
	 * otherwise the rule for $level, where one for that level beats one for
	 * both (Tennessee: digital taxable for the state, flat 2.5% locally).
	 * With no $jurisdiction, rules naming any jurisdiction are passed over.
	 * A rule on the price of one unit counts only where $unit meets it.
	 */
	private static function pick_rule( array $rules, string $level, string $jurisdiction = '', float $unit = 0.0 ): ?array {
		$best = null;
		foreach ( $rules as $rule ) {
			if ( ( in_array( $rule['treatment'], array( 'exempt_under', 'reduced_under' ), true ) && $unit >= $rule['price'] ) || ( $rule['treatment'] === 'reduced_over' && $unit <= $rule['price'] ) ) {
				continue;
			}
			$named = (string) ( $rule['jurisdiction'] ?? '' );
			if ( $named !== '' ) {
				if ( $named === $jurisdiction ) {
					return $rule;
				}
				continue;
			}
			if ( $rule['applies'] === $level && ( $best === null || $best['applies'] === 'both' ) ) {
				$best = $rule;
			} elseif ( $rule['applies'] === 'both' ) {
				$best = $best ?? $rule;
			}
		}
		return $best;
	}

	/** Rounds a tax amount the region's way: SSUTA §324 ('sst'), any part of a cent up ('up', Maryland's brackets) or half away from zero. */
	public static function round_amount( float $amount, string $method, int $decimals ): float {
		if ( $method === 'sst' && $decimals === 2 ) {
			return self::round_cents( $amount );
		}
		$sign  = $amount < 0 ? -1 : 1;
		$scale = 10 ** $decimals;
		if ( $method === 'up' ) {
			return $sign * ceil( round( abs( $amount ) * $scale, 6 ) ) / $scale;
		}
		return $sign * floor( round( abs( $amount ) * $scale, 6 ) + 0.5 ) / $scale;
	}

	/**
	 * SSUTA §324: carry the tax to the third decimal place, then round up to
	 * the next cent only when that third decimal is greater than four.
	 * (0.0145 → 0.01; 0.0155 → 0.02.) Symmetric for refunds.
	 */
	public static function round_cents( float $amount ): float {
		$sign  = $amount < 0 ? -1 : 1;
		$mills = (int) floor( round( abs( $amount ) * 1000, 6 ) );
		$cents = intdiv( $mills, 10 ) + ( $mills % 10 > 4 ? 1 : 0 );
		return $sign * $cents / 100;
	}

	/** Adds one jurisdiction's tax on $base to a line and to the jurisdiction's totals (taxable only when the rate is above zero). */
	private function apply( array &$line, array &$jurisdiction, float $base, float $rate ): void {
		$tax                                          = $base * $rate;
		$line['jurisdictions'][ $jurisdiction['id'] ] = array(
			'rate'    => $rate,
			'taxable' => $rate > 0 ? $base : 0.0,
			'tax'     => $tax,
		);
		$line['tax']                                 += $tax;
		if ( $rate > 0 ) {
			$jurisdiction['taxable'] += $base;
		}
		$jurisdiction['tax'] += $tax;
	}

	/** A result line with no tax yet. */
	private static function empty_line( float $amount, string $code, string $supply ): array {
		return array(
			'amount'        => $amount,
			'net'           => $amount,
			'code'          => $code,
			'supply'        => $supply,
			'tax'           => 0.0,
			'jurisdictions' => array(),
		);
	}
}
