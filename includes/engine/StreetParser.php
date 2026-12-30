<?php
/**
 * Splits a street line into USPS-style parts (house number, pre-directional,
 * name, suffix, post-directional) so it can be matched against the address
 * ranges in SST boundary files, which store each part separately.
 *
 * Suffixes follow USPS Publication 28 in full; directionals all eight. A
 * word that is both a suffix and part of a street's name ("100 Central
 * Park") is tried both ways: candidates() gives the parse with the suffix
 * peeled first, then the one that keeps it in the name.
 *
 * @package MannMade\SalesTax\Engine
 */

namespace MannMade\SalesTax\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class StreetParser {

	const DIRECTIONALS = array(
		'NORTH' => 'N', 'SOUTH' => 'S', 'EAST' => 'E', 'WEST' => 'W',
		'NORTHEAST' => 'NE', 'NORTHWEST' => 'NW', 'SOUTHEAST' => 'SE', 'SOUTHWEST' => 'SW',
		'N' => 'N', 'S' => 'S', 'E' => 'E', 'W' => 'W', 'NE' => 'NE', 'NW' => 'NW', 'SE' => 'SE', 'SW' => 'SW',
	);

	/**
	 * Street suffixes: every spelling in USPS Publication 28, Appendix C1
	 * (https://pe.usps.com/text/pub28/28apc_002.htm, read 2026-12-13), each
	 * mapped to the Postal Service standard abbreviation. SST boundary files
	 * store the standard abbreviation, so a package built with an older, smaller
	 * table still matches: a suffix that table didn't know was kept as written,
	 * which is already the standard form.
	 */
	const SUFFIXES = array(
		'ALY' => 'ALY', 'ALLEE' => 'ALY', 'ALLEY' => 'ALY', 'ALLY' => 'ALY',
		'ANX' => 'ANX', 'ANEX' => 'ANX', 'ANNEX' => 'ANX', 'ANNX' => 'ANX',
		'ARC' => 'ARC', 'ARCADE' => 'ARC',
		'AVE' => 'AVE', 'AV' => 'AVE', 'AVEN' => 'AVE', 'AVENU' => 'AVE', 'AVENUE' => 'AVE', 'AVN' => 'AVE', 'AVNUE' => 'AVE',
		'BCH' => 'BCH', 'BEACH' => 'BCH',
		'BG' => 'BG', 'BURG' => 'BG',
		'BGS' => 'BGS', 'BURGS' => 'BGS',
		'BLF' => 'BLF', 'BLUF' => 'BLF', 'BLUFF' => 'BLF',
		'BLFS' => 'BLFS', 'BLUFFS' => 'BLFS',
		'BLVD' => 'BLVD', 'BOUL' => 'BLVD', 'BOULEVARD' => 'BLVD', 'BOULV' => 'BLVD',
		'BND' => 'BND', 'BEND' => 'BND',
		'BR' => 'BR', 'BRANCH' => 'BR', 'BRNCH' => 'BR',
		'BRG' => 'BRG', 'BRDGE' => 'BRG', 'BRIDGE' => 'BRG',
		'BRK' => 'BRK', 'BROOK' => 'BRK',
		'BRKS' => 'BRKS', 'BROOKS' => 'BRKS',
		'BTM' => 'BTM', 'BOT' => 'BTM', 'BOTTM' => 'BTM', 'BOTTOM' => 'BTM',
		'BYP' => 'BYP', 'BYPA' => 'BYP', 'BYPAS' => 'BYP', 'BYPASS' => 'BYP', 'BYPS' => 'BYP',
		'BYU' => 'BYU', 'BAYOO' => 'BYU', 'BAYOU' => 'BYU',
		'CIR' => 'CIR', 'CIRC' => 'CIR', 'CIRCL' => 'CIR', 'CIRCLE' => 'CIR', 'CRCL' => 'CIR', 'CRCLE' => 'CIR',
		'CIRS' => 'CIRS', 'CIRCLES' => 'CIRS',
		'CLB' => 'CLB', 'CLUB' => 'CLB',
		'CLF' => 'CLF', 'CLIFF' => 'CLF',
		'CLFS' => 'CLFS', 'CLIFFS' => 'CLFS',
		'CMN' => 'CMN', 'COMMON' => 'CMN',
		'CMNS' => 'CMNS', 'COMMONS' => 'CMNS',
		'COR' => 'COR', 'CORNER' => 'COR',
		'CORS' => 'CORS', 'CORNERS' => 'CORS',
		'CP' => 'CP', 'CAMP' => 'CP', 'CMP' => 'CP',
		'CPE' => 'CPE', 'CAPE' => 'CPE',
		'CRES' => 'CRES', 'CRESCENT' => 'CRES', 'CRSENT' => 'CRES', 'CRSNT' => 'CRES',
		'CRK' => 'CRK', 'CREEK' => 'CRK',
		'CRSE' => 'CRSE', 'COURSE' => 'CRSE',
		'CRST' => 'CRST', 'CREST' => 'CRST',
		'CSWY' => 'CSWY', 'CAUSEWAY' => 'CSWY', 'CAUSWA' => 'CSWY',
		'CT' => 'CT', 'COURT' => 'CT',
		'CTR' => 'CTR', 'CEN' => 'CTR', 'CENT' => 'CTR', 'CENTER' => 'CTR', 'CENTR' => 'CTR', 'CENTRE' => 'CTR', 'CNTER' => 'CTR', 'CNTR' => 'CTR',
		'CTRS' => 'CTRS', 'CENTERS' => 'CTRS',
		'CTS' => 'CTS', 'COURTS' => 'CTS',
		'CURV' => 'CURV', 'CURVE' => 'CURV',
		'CV' => 'CV', 'COVE' => 'CV',
		'CVS' => 'CVS', 'COVES' => 'CVS',
		'CYN' => 'CYN', 'CANYN' => 'CYN', 'CANYON' => 'CYN', 'CNYN' => 'CYN',
		'DL' => 'DL', 'DALE' => 'DL',
		'DM' => 'DM', 'DAM' => 'DM',
		'DR' => 'DR', 'DRIV' => 'DR', 'DRIVE' => 'DR', 'DRV' => 'DR',
		'DRS' => 'DRS', 'DRIVES' => 'DRS',
		'DV' => 'DV', 'DIV' => 'DV', 'DIVIDE' => 'DV', 'DVD' => 'DV',
		'EST' => 'EST', 'ESTATE' => 'EST',
		'ESTS' => 'ESTS', 'ESTATES' => 'ESTS',
		'EXPY' => 'EXPY', 'EXP' => 'EXPY', 'EXPR' => 'EXPY', 'EXPRESS' => 'EXPY', 'EXPRESSWAY' => 'EXPY', 'EXPW' => 'EXPY',
		'EXT' => 'EXT', 'EXTENSION' => 'EXT', 'EXTN' => 'EXT', 'EXTNSN' => 'EXT',
		'EXTS' => 'EXTS', 'EXTENSIONS' => 'EXTS',
		'FALL' => 'FALL',
		'FLD' => 'FLD', 'FIELD' => 'FLD',
		'FLDS' => 'FLDS', 'FIELDS' => 'FLDS',
		'FLS' => 'FLS', 'FALLS' => 'FLS',
		'FLT' => 'FLT', 'FLAT' => 'FLT',
		'FLTS' => 'FLTS', 'FLATS' => 'FLTS',
		'FRD' => 'FRD', 'FORD' => 'FRD',
		'FRDS' => 'FRDS', 'FORDS' => 'FRDS',
		'FRG' => 'FRG', 'FORG' => 'FRG', 'FORGE' => 'FRG',
		'FRGS' => 'FRGS', 'FORGES' => 'FRGS',
		'FRK' => 'FRK', 'FORK' => 'FRK',
		'FRKS' => 'FRKS', 'FORKS' => 'FRKS',
		'FRST' => 'FRST', 'FOREST' => 'FRST', 'FORESTS' => 'FRST',
		'FRY' => 'FRY', 'FERRY' => 'FRY', 'FRRY' => 'FRY',
		'FT' => 'FT', 'FORT' => 'FT', 'FRT' => 'FT',
		'FWY' => 'FWY', 'FREEWAY' => 'FWY', 'FREEWY' => 'FWY', 'FRWAY' => 'FWY', 'FRWY' => 'FWY',
		'GDN' => 'GDN', 'GARDEN' => 'GDN', 'GARDN' => 'GDN', 'GRDEN' => 'GDN', 'GRDN' => 'GDN',
		'GDNS' => 'GDNS', 'GARDENS' => 'GDNS', 'GRDNS' => 'GDNS',
		'GLN' => 'GLN', 'GLEN' => 'GLN',
		'GLNS' => 'GLNS', 'GLENS' => 'GLNS',
		'GRN' => 'GRN', 'GREEN' => 'GRN',
		'GRNS' => 'GRNS', 'GREENS' => 'GRNS',
		'GRV' => 'GRV', 'GROV' => 'GRV', 'GROVE' => 'GRV',
		'GRVS' => 'GRVS', 'GROVES' => 'GRVS',
		'GTWY' => 'GTWY', 'GATEWAY' => 'GTWY', 'GATEWY' => 'GTWY', 'GATWAY' => 'GTWY', 'GTWAY' => 'GTWY',
		'HBR' => 'HBR', 'HARB' => 'HBR', 'HARBOR' => 'HBR', 'HARBR' => 'HBR', 'HRBOR' => 'HBR',
		'HBRS' => 'HBRS', 'HARBORS' => 'HBRS',
		'HL' => 'HL', 'HILL' => 'HL',
		'HLS' => 'HLS', 'HILLS' => 'HLS',
		'HOLW' => 'HOLW', 'HLLW' => 'HOLW', 'HOLLOW' => 'HOLW', 'HOLLOWS' => 'HOLW', 'HOLWS' => 'HOLW',
		'HTS' => 'HTS', 'HEIGHTS' => 'HTS', 'HT' => 'HTS',
		'HVN' => 'HVN', 'HAVEN' => 'HVN',
		'HWY' => 'HWY', 'HIGHWAY' => 'HWY', 'HIGHWY' => 'HWY', 'HIWAY' => 'HWY', 'HIWY' => 'HWY', 'HWAY' => 'HWY',
		'INLT' => 'INLT', 'INLET' => 'INLT',
		'IS' => 'IS', 'ISLAND' => 'IS', 'ISLND' => 'IS',
		'ISLE' => 'ISLE', 'ISLES' => 'ISLE',
		'ISS' => 'ISS', 'ISLANDS' => 'ISS', 'ISLNDS' => 'ISS',
		'JCT' => 'JCT', 'JCTION' => 'JCT', 'JCTN' => 'JCT', 'JUNCTION' => 'JCT', 'JUNCTN' => 'JCT', 'JUNCTON' => 'JCT',
		'JCTS' => 'JCTS', 'JCTNS' => 'JCTS', 'JUNCTIONS' => 'JCTS',
		'KNL' => 'KNL', 'KNOL' => 'KNL', 'KNOLL' => 'KNL',
		'KNLS' => 'KNLS', 'KNOLLS' => 'KNLS',
		'KY' => 'KY', 'KEY' => 'KY',
		'KYS' => 'KYS', 'KEYS' => 'KYS',
		'LAND' => 'LAND',
		'LCK' => 'LCK', 'LOCK' => 'LCK',
		'LCKS' => 'LCKS', 'LOCKS' => 'LCKS',
		'LDG' => 'LDG', 'LDGE' => 'LDG', 'LODG' => 'LDG', 'LODGE' => 'LDG',
		'LF' => 'LF', 'LOAF' => 'LF',
		'LGT' => 'LGT', 'LIGHT' => 'LGT',
		'LGTS' => 'LGTS', 'LIGHTS' => 'LGTS',
		'LK' => 'LK', 'LAKE' => 'LK',
		'LKS' => 'LKS', 'LAKES' => 'LKS',
		'LN' => 'LN', 'LANE' => 'LN',
		'LNDG' => 'LNDG', 'LANDING' => 'LNDG', 'LNDNG' => 'LNDG',
		'LOOP' => 'LOOP', 'LOOPS' => 'LOOP',
		'MALL' => 'MALL',
		'MEADOW' => 'MDW',
		'MDWS' => 'MDWS', 'MDW' => 'MDWS', 'MEADOWS' => 'MDWS', 'MEDOWS' => 'MDWS',
		'MEWS' => 'MEWS',
		'ML' => 'ML', 'MILL' => 'ML',
		'MLS' => 'MLS', 'MILLS' => 'MLS',
		'MNR' => 'MNR', 'MANOR' => 'MNR',
		'MNRS' => 'MNRS', 'MANORS' => 'MNRS',
		'MSN' => 'MSN', 'MISSION' => 'MSN', 'MISSN' => 'MSN', 'MSSN' => 'MSN',
		'MT' => 'MT', 'MNT' => 'MT', 'MOUNT' => 'MT',
		'MTN' => 'MTN', 'MNTAIN' => 'MTN', 'MNTN' => 'MTN', 'MOUNTAIN' => 'MTN', 'MOUNTIN' => 'MTN', 'MTIN' => 'MTN',
		'MTNS' => 'MTNS', 'MNTNS' => 'MTNS', 'MOUNTAINS' => 'MTNS',
		'MTWY' => 'MTWY', 'MOTORWAY' => 'MTWY',
		'NCK' => 'NCK', 'NECK' => 'NCK',
		'OPAS' => 'OPAS', 'OVERPASS' => 'OPAS',
		'ORCH' => 'ORCH', 'ORCHARD' => 'ORCH', 'ORCHRD' => 'ORCH',
		'OVAL' => 'OVAL', 'OVL' => 'OVAL',
		'PARK' => 'PARK', 'PARKS' => 'PARK', 'PRK' => 'PARK',
		'PASS' => 'PASS',
		'PATH' => 'PATH', 'PATHS' => 'PATH',
		'PIKE' => 'PIKE', 'PIKES' => 'PIKE',
		'PKWY' => 'PKWY', 'PARKWAY' => 'PKWY', 'PARKWAYS' => 'PKWY', 'PARKWY' => 'PKWY', 'PKWAY' => 'PKWY', 'PKWYS' => 'PKWY', 'PKY' => 'PKWY',
		'PL' => 'PL', 'PLACE' => 'PL',
		'PLN' => 'PLN', 'PLAIN' => 'PLN',
		'PLNS' => 'PLNS', 'PLAINS' => 'PLNS',
		'PLZ' => 'PLZ', 'PLAZA' => 'PLZ', 'PLZA' => 'PLZ',
		'PNE' => 'PNE', 'PINE' => 'PNE',
		'PNES' => 'PNES', 'PINES' => 'PNES',
		'PR' => 'PR', 'PRAIRIE' => 'PR', 'PRR' => 'PR',
		'PRT' => 'PRT', 'PORT' => 'PRT',
		'PRTS' => 'PRTS', 'PORTS' => 'PRTS',
		'PSGE' => 'PSGE', 'PASSAGE' => 'PSGE',
		'PT' => 'PT', 'POINT' => 'PT',
		'PTS' => 'PTS', 'POINTS' => 'PTS',
		'RADL' => 'RADL', 'RAD' => 'RADL', 'RADIAL' => 'RADL', 'RADIEL' => 'RADL',
		'RAMP' => 'RAMP',
		'RD' => 'RD', 'ROAD' => 'RD',
		'RDG' => 'RDG', 'RDGE' => 'RDG', 'RIDGE' => 'RDG',
		'RDGS' => 'RDGS', 'RIDGES' => 'RDGS',
		'RDS' => 'RDS', 'ROADS' => 'RDS',
		'RIV' => 'RIV', 'RIVER' => 'RIV', 'RIVR' => 'RIV', 'RVR' => 'RIV',
		'RNCH' => 'RNCH', 'RANCH' => 'RNCH', 'RANCHES' => 'RNCH', 'RNCHS' => 'RNCH',
		'ROW' => 'ROW',
		'RPD' => 'RPD', 'RAPID' => 'RPD',
		'RPDS' => 'RPDS', 'RAPIDS' => 'RPDS',
		'RST' => 'RST', 'REST' => 'RST',
		'RTE' => 'RTE', 'ROUTE' => 'RTE',
		'RUE' => 'RUE',
		'RUN' => 'RUN',
		'SHL' => 'SHL', 'SHOAL' => 'SHL',
		'SHLS' => 'SHLS', 'SHOALS' => 'SHLS',
		'SHR' => 'SHR', 'SHOAR' => 'SHR', 'SHORE' => 'SHR',
		'SHRS' => 'SHRS', 'SHOARS' => 'SHRS', 'SHORES' => 'SHRS',
		'SKWY' => 'SKWY', 'SKYWAY' => 'SKWY',
		'SMT' => 'SMT', 'SUMIT' => 'SMT', 'SUMITT' => 'SMT', 'SUMMIT' => 'SMT',
		'SPG' => 'SPG', 'SPNG' => 'SPG', 'SPRING' => 'SPG', 'SPRNG' => 'SPG',
		'SPGS' => 'SPGS', 'SPNGS' => 'SPGS', 'SPRINGS' => 'SPGS', 'SPRNGS' => 'SPGS',
		'SPUR' => 'SPUR', 'SPURS' => 'SPUR',
		'SQ' => 'SQ', 'SQR' => 'SQ', 'SQRE' => 'SQ', 'SQU' => 'SQ', 'SQUARE' => 'SQ',
		'SQS' => 'SQS', 'SQRS' => 'SQS', 'SQUARES' => 'SQS',
		'ST' => 'ST', 'STR' => 'ST', 'STREET' => 'ST', 'STRT' => 'ST',
		'STA' => 'STA', 'STATION' => 'STA', 'STATN' => 'STA', 'STN' => 'STA',
		'STRA' => 'STRA', 'STRAV' => 'STRA', 'STRAVEN' => 'STRA', 'STRAVENUE' => 'STRA', 'STRAVN' => 'STRA', 'STRVN' => 'STRA', 'STRVNUE' => 'STRA',
		'STRM' => 'STRM', 'STREAM' => 'STRM', 'STREME' => 'STRM',
		'STS' => 'STS', 'STREETS' => 'STS',
		'TER' => 'TER', 'TERR' => 'TER', 'TERRACE' => 'TER',
		'TPKE' => 'TPKE', 'TRNPK' => 'TPKE', 'TURNPIKE' => 'TPKE', 'TURNPK' => 'TPKE',
		'TRAK' => 'TRAK', 'TRACK' => 'TRAK', 'TRACKS' => 'TRAK', 'TRK' => 'TRAK', 'TRKS' => 'TRAK',
		'TRCE' => 'TRCE', 'TRACE' => 'TRCE', 'TRACES' => 'TRCE',
		'TRFY' => 'TRFY', 'TRAFFICWAY' => 'TRFY',
		'TRL' => 'TRL', 'TRAIL' => 'TRL', 'TRAILS' => 'TRL', 'TRLS' => 'TRL',
		'TRLR' => 'TRLR', 'TRAILER' => 'TRLR', 'TRLRS' => 'TRLR',
		'TRWY' => 'TRWY', 'THROUGHWAY' => 'TRWY',
		'TUNL' => 'TUNL', 'TUNEL' => 'TUNL', 'TUNLS' => 'TUNL', 'TUNNEL' => 'TUNL', 'TUNNELS' => 'TUNL', 'TUNNL' => 'TUNL',
		'UN' => 'UN', 'UNION' => 'UN',
		'UNS' => 'UNS', 'UNIONS' => 'UNS',
		'UPAS' => 'UPAS', 'UNDERPASS' => 'UPAS',
		'VIA' => 'VIA', 'VDCT' => 'VIA', 'VIADCT' => 'VIA', 'VIADUCT' => 'VIA',
		'VIS' => 'VIS', 'VIST' => 'VIS', 'VISTA' => 'VIS', 'VST' => 'VIS', 'VSTA' => 'VIS',
		'VL' => 'VL', 'VILLE' => 'VL',
		'VLG' => 'VLG', 'VILL' => 'VLG', 'VILLAG' => 'VLG', 'VILLAGE' => 'VLG', 'VILLG' => 'VLG', 'VILLIAGE' => 'VLG',
		'VLGS' => 'VLGS', 'VILLAGES' => 'VLGS',
		'VLY' => 'VLY', 'VALLEY' => 'VLY', 'VALLY' => 'VLY', 'VLLY' => 'VLY',
		'VLYS' => 'VLYS', 'VALLEYS' => 'VLYS',
		'VW' => 'VW', 'VIEW' => 'VW',
		'VWS' => 'VWS', 'VIEWS' => 'VWS',
		'WALK' => 'WALK', 'WALKS' => 'WALK',
		'WALL' => 'WALL',
		'WAY' => 'WAY', 'WY' => 'WAY',
		'WAYS' => 'WAYS',
		'WL' => 'WL', 'WELL' => 'WL',
		'WLS' => 'WLS', 'WELLS' => 'WLS',
		'XING' => 'XING', 'CROSSING' => 'XING', 'CRSSNG' => 'XING',
		'XRD' => 'XRD', 'CROSSROAD' => 'XRD',
		'XRDS' => 'XRDS', 'CROSSROADS' => 'XRDS',
	);

	/** A directional's spelled-out form, for a street whose name starts with it ("North Fairview Rd"). */
	const LONG_DIRECTIONS = array(
		'N'  => 'NORTH',
		'S'  => 'SOUTH',
		'E'  => 'EAST',
		'W'  => 'WEST',
		'NE' => 'NORTHEAST',
		'NW' => 'NORTHWEST',
		'SE' => 'SOUTHEAST',
		'SW' => 'SOUTHWEST',
	);

	/** Street words that end a name and that some files spell out there. */
	const LONG_SUFFIXES = array(
		'AVE'  => 'AVENUE',
		'ST'   => 'STREET',
		'RD'   => 'ROAD',
		'DR'   => 'DRIVE',
		'LN'   => 'LANE',
		'PL'   => 'PLACE',
		'CT'   => 'COURT',
		'BLVD' => 'BOULEVARD',
	);

	/** Words before "Road" or "Highway" that make the number after it the road's, not a unit's. */
	const ROAD_SYSTEMS = '/^(?:COUNTY|CO|STATE|ST|US|S|TOWNSHIP|TWP|OLD|FOREST|SERVICE|PRIVATE|RANCH|FARM|MARKET|INTERSTATE)$/';

	/** Unit designators: everything from one of these onward is dropped. */
	const UNITS = '(?:APT|APARTMENT|STE|SUITE|UNIT|BLDG|FL|FLOOR|RM|ROOM|DEPT|#)';

	/**
	 * House number: optional grid prefix, digits, optional unit letter. The
	 * prefix covers Wisconsin's and Illinois's grid addresses: "N2337" →
	 * (N, 2337), "W258S7120" → (W258S, 7120), "17W697" (DuPage and Kane
	 * counties) → (17W, 697). Plain "123" → ('', 123), "123E" → ('', 123).
	 */
	const HOUSE = '/^((?:[NSEW]\d+|\d+)?[NSEW])?(\d+)[A-Z]?(?:-\d+)?$/';

	/**
	 * @return array{prefix:string,number:int,predir:string,name:string,suffix:string,postdir:string,street:string}|null
	 *         Null when the line has no leading house number (PO boxes, rural routes).
	 */
	public static function parse( string $line, bool $peel_suffix = true, string $keep_predir = '' ): ?array {
		$line = strtoupper( trim( $line ) );
		$line = preg_replace( '/\b([NS])\.(?:([EW])\b\.?| ([EW])\.)/', '$1$2$3', $line ); // "N.W." is one direction; "N. W St" isn't
		$line = preg_replace( '/[.,]/', ' ', $line );
		$line = preg_replace( '/\s+' . self::UNITS . '\b.*$|\s*#.*$/', '', $line );
		$line = trim( preg_replace( '/\s+/', ' ', $line ) );

		$space = strpos( $line, ' ' );
		$house = $space === false ? null : self::house( substr( $line, 0, $space ) );
		if ( $house === null ) {
			return null;
		}
		$words = explode( ' ', substr( $line, $space + 1 ) );

		// Peel from the outside in, never consuming the last word: in
		// "North Street" the directional is the name, not a prefix.
		$postdir = '';
		if ( count( $words ) > 1 && isset( self::DIRECTIONALS[ end( $words ) ] ) ) {
			$postdir = self::DIRECTIONALS[ array_pop( $words ) ];
		}
		$suffix = '';
		if ( $peel_suffix && count( $words ) > 1 && isset( self::SUFFIXES[ end( $words ) ] ) ) {
			$suffix = self::SUFFIXES[ array_pop( $words ) ];
		}
		$predir = '';
		if ( count( $words ) > 1 && isset( self::DIRECTIONALS[ $words[0] ] ) ) {
			$word = array_shift( $words );
			if ( $keep_predir === '' ) {
				$predir = self::DIRECTIONALS[ $word ];
			} else {
				array_unshift( $words, $keep_predir === 'long' ? ( self::LONG_DIRECTIONS[ self::DIRECTIONALS[ $word ] ] ?? $word ) : $word );
			}
		}
		$name = implode( ' ', $words );

		return array(
			'prefix'  => $house[0],
			'number'  => $house[1],
			'predir'  => $predir,
			'name'    => $name,
			'suffix'  => $suffix,
			'postdir' => $postdir,
			'street'  => trim( preg_replace( '/\s+/', ' ', "$predir $name $suffix $postdir" ) ),
		);
	}

	/**
	 * The parses to try, best first: suffix peeled; then (when a suffix was
	 * peeled) the same line with that word left in the name; then (when a
	 * leading direction was peeled) that word left in the name as typed and
	 * spelled out, for streets named "North Fairview Rd" (SST's Arkansas file
	 * has no direction there, the name is "North Fairview"); last, the line
	 * tidied (tidied()) and its street under the other names files give it
	 * (renamed()), so only a line nothing else matched depends on those.
	 *
	 * @return array<int, array> Empty when the line has no house number.
	 */
	public static function candidates( string $line ): array {
		$first = self::parse( $line );
		if ( $first === null ) {
			return array();
		}
		$out = array( $first );
		if ( $first['suffix'] !== '' ) {
			$out[] = self::parse( $line, false );
		}
		if ( $first['predir'] !== '' ) {
			$out[] = self::parse( $line, true, 'typed' );
			$out[] = self::parse( $line, true, 'long' );
		}
		$tidied = self::tidied( $line );
		if ( $tidied !== null ) {
			$first = self::parse( $tidied );
			$out[] = $first;
		}
		foreach ( self::renamed( $first['name'] ) as $name ) {
			$out[] = array( 'name' => $name, 'street' => trim( preg_replace( '/\s+/', ' ', "{$first['predir']} $name {$first['suffix']} {$first['postdir']}" ) ) ) + $first;
		}
		$seen = array();
		foreach ( $out as $i => $s ) {
			$key = $s ? $s['predir'] . '|' . $s['name'] . '|' . $s['suffix'] : '';
			if ( $key === '' || isset( $seen[ $key ] ) ) {
				unset( $out[ $i ] );
				continue;
			}
			$seen[ $key ] = true;
		}
		return array_values( $out );
	}

	/**
	 * Other names the files have for a street: a numbered route's ("SR 541"
	 * is STATE ROUTE 541 in Ohio, STATE HWY 541 in Minnesota), and a name
	 * that ends in a street word, which some spell out ("99TH AVENUE" CT in
	 * Washington).
	 *
	 * @return string[]
	 */
	private static function renamed( string $name ): array {
		$words = explode( ' ', $name );
		$last  = array_pop( $words );
		if ( $words && isset( self::LONG_SUFFIXES[ $last ] ) ) {
			return array( implode( ' ', $words ) . ' ' . self::LONG_SUFFIXES[ $last ] );
		}
		if ( ! preg_match( '/^(?:(US|U S|STATE|ST|COUNTY|CO|SR|CR) ?)?(HIGHWAY|HWY|ROUTE|RTE|RT|ROAD|RD)? ?(\d+[A-Z]?)$/', $name, $m ) || $m[1] . $m[2] === '' ) {
			return array();
		}
		$state  = array( 'STATE ROUTE', 'STATE HWY', 'STATE HIGHWAY', 'STATE RTE', 'SR', 'STATE ROAD' );
		$us     = array( 'US HIGHWAY', 'US HWY', 'US ROUTE', 'US RTE', 'US' );
		$county = array( 'COUNTY ROAD', 'CO RD', 'COUNTY HIGHWAY', 'CO HWY', 'COUNTY HWY', 'CR', 'COUNTY' );
		$plain  = array( 'HIGHWAY', 'HWY', 'ROUTE', 'RTE' );
		switch ( $m[1] ) {
			case 'US':
			case 'U S':
				$roads = array_merge( $us, $plain );
				break;
			case 'COUNTY':
			case 'CO':
			case 'CR':
				$roads = $county;
				break;
			case '':
				$roads = $m[2] === 'ROAD' || $m[2] === 'RD' ? array() : array_merge( $plain, $state, $us );
				break;
			default:
				$roads = array_merge( $state, $plain );
		}
		return array_map( static fn( $road ) => "$road {$m[3]}", $roads );
	}

	/**
	 * The line without what people add after the street: a unit with no
	 * "Apt" or "#" ("12 Oak Dr W 204", "12 Oak Rd Lot 5"), and with a route
	 * number set apart from its road ("SR99"). Null when that changes nothing.
	 */
	private static function tidied( string $line ): ?string {
		$plain = trim( preg_replace( '/\s+/', ' ', preg_replace( '/[.,]/', ' ', strtoupper( $line ) ) ) );
		$out   = preg_replace( '/\b(SR|US|HWY|CR|RT|RTE|FM)-?(\d+)\b/', '$1 $2', $plain );
		$words = explode( ' ', $out );
		for ( $i = count( $words ) - 2; $i >= 2; $i-- ) {
			// The last suffix (or direction after one); behind it only a unit: "204", "3B", "K", "LOT 5".
			$at = isset( self::DIRECTIONALS[ $words[ $i ] ] ) ? $i - 1 : $i;
			if ( $at < 2 || ! isset( self::SUFFIXES[ $words[ $at ] ] ) || $words[ $at ] === 'TRLR' ) {
				continue;
			}
			$rest = array_slice( $words, $i + 1 );
			// Not a numbered road ("County Road 12"), nor a second suffix or a direction ("134th Ave Ct E").
			if ( ! preg_match( self::ROAD_SYSTEMS, $words[ $at - 1 ] ) && preg_match( '/^(?:(?:LOT|SPC|SPACE|TRLR|BOX|NO|PMB) )?(?:[A-Z]?-?\d+-?[A-Z]?|[A-DF-MO-RT-VX-Z])$/', implode( ' ', $rest ) ) ) {
				$out = implode( ' ', array_slice( $words, 0, $i + 1 ) );
			}
			break;
		}
		return $out === $plain ? null : $out;
	}

	/** @return array{0:string,1:int}|null [grid prefix, number] */
	public static function house( string $token ): ?array {
		return preg_match( self::HOUSE, strtoupper( trim( $token ) ), $m ) ? array( (string) $m[1], (int) $m[2] ) : null;
	}

	/** Same normalization applied to the parts read from a boundary file. */
	public static function normalize_part( string $part, string $kind ): string {
		$part = strtoupper( trim( $part ) );
		if ( $kind === 'dir' ) {
			return self::DIRECTIONALS[ $part ] ?? $part;
		}
		if ( $kind === 'suffix' ) {
			return self::SUFFIXES[ $part ] ?? $part;
		}
		return trim( preg_replace( '/\s+/', ' ', preg_replace( '/[.,]/', ' ', $part ) ) );
	}
}
