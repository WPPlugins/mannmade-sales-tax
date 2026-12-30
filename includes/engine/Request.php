<?php
/**
 * One calculation: who ships what, where, when.
 *
 * Line amounts are line totals after discounts (price × quantity − discount),
 * in the store currency: without tax, or with it when price_mode is
 * 'inclusive' (the calculator then works the tax back out of them).
 *
 * @package MannMade\SalesTax\Engine
 */

namespace MannMade\SalesTax\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Request {

	/** @var Address */
	public $from;
	/** @var Address */
	public $to;
	/** @var array<int,array{id:string,amount:float,quantity:float,code:string,supply:string,unit?:float}> supply: goods | service | digital. unit: the price of one unit, where it isn't amount / quantity. */
	public $lines = array();
	/** @var float */
	public $shipping = 0.0;
	/** @var float */
	public $handling = 0.0;
	/** @var string Transaction date, Y-m-d. Rates are taken as of this date. */
	public $date;
	/** @var bool Customer holds a valid exemption for the destination state. */
	public $exempt = false;
	/** @var string Marketplace key when a facilitator collects (e.g. 'reverb'), else ''. */
	public $marketplace = '';
	/** @var string 'exclusive' (tax added on top) or 'inclusive' (amounts already contain it). */
	public $price_mode = 'exclusive';
	/** @var int|null Decimal places the order's currency is charged in (a dollar order to Japan has 2); null: the destination's own. */
	public $decimals;
	/** @var string The order's currency (ISO 4217), for limits set in another one; '' when unknown. */
	public $currency = '';
	/** @var float|null The value of all goods sent together, when the lines are only some of them; as price_mode has it. */
	public $consignment;
	/**
	 * @var array{type:string,tax_id:string,tax_id_valid:bool} type: b2c | b2b. tax_id_valid: the
	 *      adapter checked the ID with the authority (VIES, HMRC …), not just its format.
	 */
	public $buyer = array( 'type' => 'b2c', 'tax_id' => '', 'tax_id_valid' => false );

	/** A request shipping from $from to $to on $date (Y-m-d), with no lines yet. */
	public function __construct( Address $from, Address $to, string $date ) {
		$this->from = $from;
		$this->to   = $to;
		$this->date = $date;
	}

	/** Adds a line; an unknown supply type counts as goods. Chainable. */
	public function add_line( string $id, float $amount, string $code = '', float $quantity = 1.0, string $supply = 'goods' ): self {
		$this->lines[] = array(
			'id'       => $id,
			'amount'   => $amount,
			'quantity' => $quantity,
			'code'     => $code,
			'supply'   => in_array( $supply, Seller::SUPPLY_TYPES, true ) ? $supply : 'goods',
		);
		return $this;
	}

	/** Builds a request from a TaxJar/AvaTax-style body (the /calculate endpoint and tests). */
	public static function from_array( array $a ): self {
		$r = new self(
			Address::from_array( (array) ( $a['from'] ?? array() ) ),
			Address::from_array( (array) ( $a['to'] ?? array() ) ),
			(string) ( $a['date'] ?? gmdate( 'Y-m-d' ) )
		);
		foreach ( (array) ( $a['lines'] ?? array() ) as $i => $line ) {
			$r->add_line(
				(string) ( $line['id'] ?? (string) $i ),
				(float) ( $line['amount'] ?? 0 ),
				(string) ( $line['code'] ?? '' ),
				(float) ( $line['quantity'] ?? 1 ),
				(string) ( $line['supply'] ?? 'goods' )
			);
		}
		$r->shipping    = (float) ( $a['shipping'] ?? 0 );
		$r->handling    = (float) ( $a['handling'] ?? 0 );
		$r->exempt      = ! empty( $a['exempt'] );
		$r->marketplace = (string) ( $a['marketplace'] ?? '' );
		$r->price_mode  = ( $a['price_mode'] ?? '' ) === 'inclusive' ? 'inclusive' : 'exclusive';
		$r->decimals    = isset( $a['decimals'] ) ? (int) $a['decimals'] : null;
		$r->currency    = strtoupper( (string) ( $a['currency'] ?? '' ) );
		$r->consignment = isset( $a['consignment'] ) ? (float) $a['consignment'] : null;
		$buyer          = (array) ( $a['buyer'] ?? array() );
		$r->buyer       = array(
			'type'         => ( $buyer['type'] ?? '' ) === 'b2b' ? 'b2b' : 'b2c',
			'tax_id'       => (string) ( $buyer['tax_id'] ?? '' ),
			'tax_id_valid' => ! empty( $buyer['tax_id_valid'] ),
		);
		return $r;
	}
}
