<?php
/**
 * What the calculator needs from a rate store. The plugin implements it over
 * its local tables, the server over its own, and the tests over arrays, so
 * the same Calculator runs everywhere (handoff §5.1).
 *
 * Every method is a local read. Implementations must never make a network
 * call: this interface is on the checkout path.
 *
 * Jurisdiction ids are strings, unique across packages (e.g. "WI-CO-55079",
 * "DE-VAT"). Dates are 'Y-m-d'. A region is a package's key
 * (Address::region()): 'US-WI' for a US state, 'DE' or 'CA' for a country.
 *
 * @package MannMade\SalesTax\Engine
 */

namespace MannMade\SalesTax\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface DataSource {

	/**
	 * Treatments that depend on the price of one unit, held against the
	 * rule's `price`. Where one doesn't apply, the next rule up the code's
	 * chain does. An engine that doesn't know them taxes the line in full.
	 *
	 * - exempt_under: units that cost less than the price are exempt, the
	 *   others taxed in full (New York clothing, $110).
	 * - reduced_under: units that cost less pay `rate` (a city that gives up
	 *   only part of its tax: Norwich, New York).
	 * - exempt_part:  each unit's price up to the price is exempt, the rest
	 *   taxed (Massachusetts clothing, $175).
	 * - reduced_over: units that cost more pay `rate` on the whole price (a
	 *   luxury rate), the others the ordinary rate.
	 */
	const PRICED = array( 'exempt_under', 'reduced_under', 'exempt_part', 'reduced_over' );

	/**
	 * Whom a taxability rule can be for, when it isn't for everyone ('who'):
	 * - business: a business buyer (Request::$buyer type 'b2b'), such as
	 *   Connecticut's 1% on software a business downloads for its own use.
	 * - home / remote: a seller shipping from inside / outside the region
	 *   (Alabama's food rates, which its flat rate for outside sellers leaves
	 *   out).
	 */
	const WHO = array( 'business', 'home', 'remote' );

	/** Jurisdiction ids from an earlier server geocode of this exact address, or null. */
	public function cached_geocode( Address $address, string $date ): ?array;

	/** Jurisdiction ids from a street-address range record, or null. */
	public function by_address_range( Address $address, string $date ): ?array;

	/** Jurisdiction ids from a ZIP+4 range record, or null. */
	public function by_zip4( string $region, string $zip5, string $plus4, string $date ): ?array;

	/**
	 * Every distinct jurisdiction set found inside a ZIP5, with how many
	 * ZIP+4 / address records carry it (the weight), largest first.
	 *
	 * @return array<int,array{ids:string[],weight:int}>
	 */
	public function by_zip5( string $region, string $zip5, string $date ): array;

	/**
	 * Jurisdiction ids for an address in a country package: the most
	 * specific row matching the subdivision (the address's state/province
	 * code) and the longest matching postcode prefix, or null.
	 */
	public function by_region( string $region, string $subdivision, string $postcode, string $date ): ?array;

	/**
	 * 'region', when present, is the region this jurisdiction's tax belongs
	 * to (CA-BC for British Columbia's PST), which Seller::covers() and the
	 * merchant's "Don't charge tax in…" list look at; without it, the
	 * package's own region.
	 *
	 * @return array<string,array{id:string,state:string,type:string,code:string,name:string,coverage:string,region?:string}>
	 */
	public function jurisdictions( array $ids ): array;

	/**
	 * General sales tax rate (decimal, 0.05 = 5%) per jurisdiction id on
	 * $date. $remote: the rate for a seller shipping from outside the region,
	 * where it differs (a US city with a sales tax and no use tax).
	 */
	public function rates( array $ids, string $date, bool $remote = false ): array;

	/**
	 * Taxability rules for a state on $date, for the given tax codes.
	 *
	 * @return array<int,array{code:string,applies:string,jurisdiction:?string,treatment:string,rate:?float,price?:float,who?:string}>
	 *         applies: 'state' | 'local' | 'both'. treatment: 'taxable' | 'exempt' | 'reduced' | 'flat',
	 *         or one that depends on the price of one unit: PRICED. who: '' (everyone) or one of WHO.
	 */
	public function taxability( string $region, array $codes, string $date ): array;

	/**
	 * A region's calculation rules on $date, or null when it has no data.
	 *
	 * shipping / handling: 'taxable' | 'exempt' | 'proportional' (taxable in
	 * the share the taxable items make of the order). rounding: 'invoice' |
	 * 'line'. jurisdiction: the top-level jurisdiction id. Optional (format 2;
	 * the calculator defaults them): rounding_method 'sst' (SSUTA §324, on
	 * the sum of state and local tax) |
	 * 'half_up' | 'up'; decimals, the currency's minor units; b2b 'charge' |
	 * 'reverse_charge' (a business buyer with a validated tax ID from abroad
	 * accounts for the tax itself).
	 *
	 * @return array{intrastate_sourcing:string,shipping:string,handling:string,rounding:string,jurisdiction:string,rounding_method?:string,decimals?:int,b2b?:string}|null
	 */
	public function region_rules( string $region, string $date ): ?array;

	/**
	 * Local caps on how much of a sale a jurisdiction taxes, in effect on
	 * $date, for the whole region (empty almost everywhere; Alaska's cities
	 * and boroughs): jurisdiction id => 'transaction' | 'item' | 'service' =>
	 * amount. See Caps.
	 *
	 * @return array<string,array<string,float>>
	 */
	public function caps( string $region, string $date ): array;

	/**
	 * Schemes from the global package: the regions each covers, the kinds
	 * of supply it covers, and the sellers it is for ('outside' or 'inside'
	 * its regions; '' when the data doesn't say). See Seller.
	 *
	 * @return array<string,array{regions:string[],supply:string[],seller?:string}>
	 */
	public function schemes(): array;

	/**
	 * Values above which goods sent from abroad are taxed at import, by the
	 * country or the scheme (schemes()) they belong to; 0: always. See ImportLimits.
	 *
	 * @return array<string,array{amount:float,currency:string,per:string}> per: 'consignment' | 'item'
	 */
	public function import_limits(): array;

	/** Units of $to for one unit of $from, or null when unknown. */
	public function exchange_rate( string $from, string $to ): ?float;

	/** [code, parent, grandparent, …, root]. Unknown or empty codes resolve to the default code's chain. */
	public function code_chain( string $code ): array;

	/** Version of the data package in use for a region ('' when none). */
	public function version( string $region ): string;
}
