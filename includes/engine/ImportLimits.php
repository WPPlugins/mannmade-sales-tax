<?php
/**
 * Goods sent from abroad are taxed by the seller only up to a value: above
 * it the buyer pays at import (a consignment over £135 to the UK, an item
 * over A$1,000 to Australia), and tax at checkout would be paid twice.
 *
 * A limit (DataSource::import_limits()) belongs to a country, whatever
 * scheme the seller charges under there, or to a scheme for goods
 * from outside its regions only (the EU's Import One Stop Shop, €150). It
 * counts the goods' value without tax and delivery, per consignment or per
 * item; 0 where the seller never collects on them. Where it can't be held against the order's currency the goods are
 * taxed, and the result says so.
 *
 * @package MannMade\SalesTax\Engine
 */

namespace MannMade\SalesTax\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ImportLimits {

	/** @var float The country's limit on one item, in the order's currency. */
	private $per_item = INF;
	/** @var array<string,true> Schemes that don't cover this consignment's goods. */
	private $no_schemes = array();
	/** @var bool Every item of goods is taxed at import. */
	private $all = false;
	/** @var bool Some limit was passed: what isn't taxed here is taxed at import. */
	private $passed = false;
	/** @var bool A limit's currency has no known rate. */
	private $unchecked = false;
	/** @var float Amounts → amounts without tax. */
	private $to_net = 1.0;

	/** @param float $rate The destination's general rate, to take the tax out of inclusive prices. */
	public function __construct( Request $req, DataSource $data, float $rate ) {
		$limits = $data->import_limits();
		if ( ! $limits ) {
			return;
		}
		$this->to_net = $req->price_mode === 'inclusive' ? 1 / ( 1 + $rate ) : 1.0;
		$schemes      = $data->schemes();
		$value        = ( $req->consignment ?? self::goods( $req ) ) * $this->to_net;
		foreach ( $limits as $id => $limit ) {
			if ( isset( $schemes[ $id ] ) ) {
				$covers = array_flip( $schemes[ $id ]['regions'] );
				if ( isset( $covers[ $req->from->country ] ) ) {
					$this->no_schemes[ $id ] = true; // sent from inside: an ordinary sale there, not an import
				} elseif ( isset( $covers[ $req->to->country ] ) && $value > $this->in_order_currency( $limit, $req, $data ) ) {
					$this->no_schemes[ $id ] = true;
					$this->passed            = true;
				}
			} elseif ( $id === $req->to->country && $req->from->country !== $id ) {
				$max = $this->in_order_currency( $limit, $req, $data );
				if ( $limit['per'] === 'item' ) {
					$this->per_item = $max;
				} elseif ( $value > $max ) {
					$this->all    = true;
					$this->passed = true;
				}
			}
		}
	}

	/** Whether a line (Request::$lines) is taxed at import and not by the seller. */
	public function line( array $line ): bool {
		if ( $line['supply'] !== 'goods' || ( ! $this->all && $this->per_item === INF ) ) {
			return false;
		}
		$over         = $this->all || ( $line['unit'] ?? $line['amount'] / ( $line['quantity'] > 0 ? $line['quantity'] : 1.0 ) ) * $this->to_net > $this->per_item;
		$this->passed = $this->passed || $over;
		return $over;
	}

	/** Whether delivery, too, is taxed at import. */
	public function all(): bool {
		return $this->all;
	}

	/** @return array<string,true> Scheme ids that don't cover these goods. */
	public function no_schemes(): array {
		return $this->no_schemes;
	}

	/** Whether anything went over a limit. Ask after every line. */
	public function passed(): bool {
		return $this->passed;
	}

	/** Whether a limit couldn't be held against the order's currency. */
	public function unchecked(): bool {
		return $this->unchecked;
	}

	/** The value of a request's goods. */
	private static function goods( Request $req ): float {
		$sum = 0.0;
		foreach ( $req->lines as $line ) {
			$sum += $line['supply'] === 'goods' ? $line['amount'] : 0.0;
		}
		return $sum;
	}

	/** A limit in the order's currency; INF (nothing is over it) without a rate. */
	private function in_order_currency( array $limit, Request $req, DataSource $data ): float {
		$rate = $req->currency === $limit['currency'] || $limit['amount'] <= 0 ? 1.0 : $data->exchange_rate( $limit['currency'], $req->currency );
		if ( $rate === null ) {
			$this->unchecked = true;
			return INF;
		}
		return round( $limit['amount'] * $rate, 2 );
	}
}
