<?php
/**
 * Local caps on how much of a sale one jurisdiction taxes, for one request
 * (Alaska: Kenai Peninsula Borough taxes the first $500 of a sale, Juneau
 * the first $50,000 of each item).
 *
 * A jurisdiction caps one of two ways:
 *   transaction  the whole sale, its lines in order and then its delivery
 *                charges, until the cap is used up;
 *   item         each unit of goods or a digital product, and 'service' each
 *                service. Delivery charges count toward the items they
 *                belong to (ARSSTC Interpretation 2021.01), shared by price.
 *
 * Not the state-wide cap in a region's rules (single_article_cap: Florida,
 * Tennessee), which leaves delivery charges alone.
 *
 * @package MannMade\SalesTax\Engine
 */

namespace MannMade\SalesTax\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Caps {

	/** @var array<string,array<string,float>> jurisdiction id => transaction | item | service => amount */
	private $caps;
	/** @var array<string,float> jurisdiction id => what is left of its transaction cap */
	private $room = array();
	/** @var array<string,array<int,array{net:float,quantity:float,unit:float,cap:float}>> the taxed lines of each jurisdiction that caps items */
	private $lines = array();

	/** @param array<string,array<string,float>> $caps DataSource::caps(), for the address's jurisdictions. */
	public function __construct( array $caps ) {
		$this->caps = $caps;
		foreach ( $caps as $id => $by ) {
			if ( isset( $by['transaction'] ) ) {
				$this->room[ $id ] = $by['transaction'];
			}
		}
	}

	/** The part of $base, one line's taxable amount, that the jurisdiction taxes. */
	public function line( string $id, float $base, float $quantity, string $supply ): float {
		if ( ! isset( $this->caps[ $id ] ) || $base <= 0 ) {
			return $base;
		}
		if ( isset( $this->room[ $id ] ) ) {
			return $this->take( $id, $base );
		}
		$quantity             = $quantity > 0 ? $quantity : 1.0;
		$cap                  = $this->caps[ $id ][ $supply === 'service' ? 'service' : 'item' ] ?? INF;
		$this->lines[ $id ][] = array( 'net' => $base, 'quantity' => $quantity, 'unit' => $base / $quantity, 'cap' => $cap );
		return $quantity * min( $base / $quantity, $cap );
	}

	/** The part of a delivery or handling charge that the jurisdiction taxes, after every line. */
	public function charge( string $id, float $base ): float {
		if ( ! isset( $this->caps[ $id ] ) || $base <= 0 ) {
			return $base;
		}
		if ( isset( $this->room[ $id ] ) ) {
			return $this->take( $id, $base );
		}
		$total = array_sum( array_column( $this->lines[ $id ] ?? array(), 'net' ) );
		if ( $total <= 0 ) {
			return $base;
		}
		$taxed = 0.0;
		foreach ( $this->lines[ $id ] as &$line ) {
			$before       = min( $line['unit'], $line['cap'] );
			$line['unit'] += $base * $line['net'] / $total / $line['quantity'];
			$taxed        += $line['quantity'] * ( min( $line['unit'], $line['cap'] ) - $before );
		}
		return $taxed;
	}

	/** Uses up to $amount of a transaction cap. */
	private function take( string $id, float $amount ): float {
		$taken              = min( $amount, $this->room[ $id ] );
		$this->room[ $id ] -= $taken;
		return $taken;
	}
}
