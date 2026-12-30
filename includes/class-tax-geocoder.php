<?php
/**
 * After-order geocoding through the tax server (handoff §5.3 /geocode).
 * Only MannMade_Tax_Ledger::recheck() calls this, from Action Scheduler; the
 * checkout path never does.
 *
 * @package MannMade\SalesTax
 */

use MannMade\SalesTax\Engine\Address;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MannMade_Tax_Geocoder { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- MannMade_Tax_ is the plugin's class prefix.

	/** @return array{ids:string[],matched:string,version:string}|null */
	public static function lookup( Address $address ): ?array {
		try {
			if ( MannMade_Tax_Packages::is_self_hosted() ) {
				return MMI_Taxsrv_Geocoder::geocode( $address );
			}
			$data = json_decode( MannMade_Tax_Packages::api( 'POST', '/geocode', array( 'address' => $address->to_array() ), 30 ), true );
			$m    = $data['match'] ?? null;
			return is_array( $m ) && ! empty( $m['ids'] ) ? $m : null;
		} catch ( \Throwable $e ) {
			MannMade_Tax_Log::warn( 'Sales tax geocode recheck failed: ' . $e->getMessage() );
			return null;
		}
	}
}
