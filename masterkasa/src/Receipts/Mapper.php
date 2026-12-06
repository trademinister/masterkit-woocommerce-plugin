<?php
/**
 * Order snapshot → Kasa receipt body; WC refund → return receipt body.
 *
 * WooCommerce fee lines: a positive fee is a service line, a negative one is a discount across product lines.
 * An amount-only refund equal to the whole remainder of the receipt returns all lines.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

use MasterKasa\Settings\PaymentMethods;
use MasterKasa\Settings\TaxLetters;

defined( 'ABSPATH' ) || exit;

/*
 * MapperError texts are not output directly: the screen shows the reason through Messages::skip_label() and
 * esc_html(); the message and details are stored in the receipt row for support.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Mapping.
 */
final class Mapper {

	/** Allowed rounding difference, kopiikas. */
	const MAX_ROUNDING_KOP = 5;

	/** Name length. */
	const NAME_MAX = 256;

	/** Default name of another cashless means of payment. */
	const OTHER_CASHLESS = 'ІНШИЙ БЕЗГОТІВКОВИЙ ЗАСІБ';

	/**
	 * Line id for the receipt: no extra characters, ≤64.
	 *
	 * @param string $id WC line id.
	 * @return string
	 */
	public static function line_id_of( $id ) {
		$tail = (string) preg_replace( '/[^\w:-]/', '', (string) $id );
		return '' !== $tail ? substr( $tail, 0, 64 ) : substr( (string) $id, -64 );
	}

	/**
	 * Truncates the name to 256 with "…".
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function name( $name ) {
		return mb_strlen( $name ) > self::NAME_MAX ? mb_substr( $name, 0, self::NAME_MAX - 1 ) . '…' : $name;
	}

	/**
	 * Tax letter of the line (from TaxLetters).
	 *
	 * @param mixed               $rate     Rate, %.
	 * @param int                 $tax_kop  Line tax.
	 * @param array<string,mixed> $register Register.
	 * @param array<string,mixed> $settings Settings.
	 * @return string
	 */
	private static function letter( $rate, $tax_kop, array $register, array $settings ) {
		return TaxLetters::letter_for( $rate, $tax_kop, (array) $register['tax_groups'], (string) $register['default_tax_letter'], (array) $settings['tax_letter_map'] );
	}

	/**
	 * Receipt lines, including fees.
	 *
	 * @param array<string,mixed> $s        Snapshot.
	 * @param array<string,mixed> $register Register: tax_groups, default_tax_letter, shipping_tax_letter.
	 * @param array<string,mixed> $settings shipping_item_name, tax_letter_map, excise_labels, print.
	 * @return array{items:array<int,array<string,mixed>>,line_map:array<string,string>,total_kop:int}
	 * @throws MapperError The receipt does not add up.
	 */
	public static function build_items( array $s, array $register, array $settings ) {
		if ( 'UAH' !== $s['currency'] ) {
			throw new MapperError( 'CURRENCY', 'Фіскальний чек можливий лише в гривнях', array( 'currency' => (string) $s['currency'] ) );
		}
		$print    = isset( $settings['print'] ) ? (array) $settings['print'] : array();
		$labels   = isset( $settings['excise_labels'] ) ? (array) $settings['excise_labels'] : array();
		$included = ! empty( $s['taxes_included'] );
		$drafts   = array();
		$missing  = array();

		foreach ( (array) $s['lines'] as $line ) {
			$qty = (int) $line['quantity'];
			if ( $qty <= 0 ) {
				continue;
			}
			$tax_on_top = ! $included && $line['tax_kop'] > 0 ? (int) $line['tax_kop'] : 0;
			$unit_kop   = (int) $line['unit_kop'] + Money::div_round( $tax_on_top, $qty );
			$cost_kop   = $unit_kop * $qty;
			$final_kop  = (int) $line['unit_kop'] * $qty - (int) $line['discount_kop'] + $tax_on_top;
			if ( $final_kop <= 0 ) {
				continue; // A fully discounted product is not in the receipt.
			}
			$item = array(
				'lineId'     => self::line_id_of( (string) $line['id'] ),
				'name'       => self::name( (string) $line['name'] ),
				'unit'       => 'шт',
				'quantity'   => Money::fmt3( $qty ),
				'price'      => Money::fmt2( $unit_kop ),
				'taxLetters' => array( self::letter( $line['tax_rate'], (int) $line['tax_kop'], $register, $settings ) ),
			);
			// The SKU takes precedence over the variation code: the merchant assigned it to the product.
			$sku     = isset( $print['sku'] ) && false === $print['sku'] ? '' : trim( (string) $line['sku'] );
			$variant = isset( $print['variant_code'] ) && false === $print['variant_code'] ? '' : (string) preg_replace( '/\D/', '', (string) $line['variant_id'] );
			$code    = '' !== $sku ? $sku : $variant;
			if ( '' !== $code ) {
				$item['code'] = substr( $code, 0, 64 );
			}
			if ( ! ( isset( $print['barcode'] ) && false === $print['barcode'] ) && ! empty( $line['barcode'] ) && 1 === preg_match( '/^\d{6,14}$/', (string) $line['barcode'] ) ) {
				$item['barcode'] = (string) $line['barcode'];
			}
			if ( ! ( isset( $print['uktzed'] ) && false === $print['uktzed'] ) && ! empty( $line['uktzed'] ) ) {
				$digits = (string) preg_replace( '/\D/', '', (string) $line['uktzed'] );
				if ( in_array( strlen( $digits ), array( 4, 6, 8, 10 ), true ) ) {
					$item['uktzed'] = $digits;
				}
			}
			if ( ! empty( $line['goods_type'] ) ) {
				$item['goodsType'] = (string) $line['goods_type'];
			}
			if ( 'alcohol' === $line['goods_type'] ) {
				$given = isset( $labels[ (string) $line['id'] ] ) ? (array) $labels[ (string) $line['id'] ] : array();
				$given = array_slice(
					array_values(
						array_filter(
							array_map( 'trim', array_map( 'strval', $given ) ),
							static function ( $v ) {
								return '' !== $v;
							}
						)
					),
					0,
					50
				);
				// One stamp per unit: without the full set the receipt is not sent.
				if ( count( $given ) !== $qty ) {
					$missing[] = array(
						'lineItemId' => (string) $line['id'],
						'name'       => $item['name'],
						'quantity'   => $qty,
						'given'      => count( $given ),
					);
				} else {
					$item['exciseLabels'] = $given;
				}
			}
			$drafts[] = array(
				'item'     => $item,
				'cost'     => $cost_kop,
				'discount' => $cost_kop - $final_kop,
				'source'   => (string) $line['id'],
				'product'  => true,
			);
		}

		if ( $missing ) {
			throw new MapperError( 'EXCISE_LABELS_REQUIRED', 'Потрібні марки акцизного податку для алкогольних напоїв', array( 'lines' => wp_json_encode( $missing ) ) );
		}

		// WooCommerce fee: a positive one is a separate service line, a negative one is a discount across product lines.
		$negative = 0;
		foreach ( isset( $s['fees'] ) ? (array) $s['fees'] : array() as $fee ) {
			$price = (int) $fee['price_kop'] + ( $included ? 0 : (int) $fee['tax_kop'] );
			if ( $price < 0 ) {
				$negative += -$price;
				continue;
			}
			if ( 0 === $price ) {
				continue;
			}
			$drafts[] = array(
				'item'     => array(
					'lineId'     => substr( 'fee-' . self::line_id_of( (string) $fee['id'] ), 0, 64 ),
					'name'       => self::name( '' !== trim( (string) $fee['name'] ) ? trim( (string) $fee['name'] ) : 'Послуга' ),
					'unit'       => 'послуга',
					'quantity'   => '1.000',
					'price'      => Money::fmt2( $price ),
					'taxLetters' => array( self::letter( $fee['tax_rate'], (int) $fee['tax_kop'], $register, $settings ) ),
				),
				'cost'     => $price,
				'discount' => 0,
				'source'   => 'fee:' . (string) $fee['id'],
				'product'  => false,
			);
		}
		if ( $negative > 0 ) {
			self::spread_discount( $drafts, $negative );
		}

		foreach ( (array) $s['shipping'] as $ship ) {
			$tax_on_top = ! $included && (int) $ship['tax_kop'] > 0 ? (int) $ship['tax_kop'] : 0;
			$price      = (int) $ship['price_kop'] + $tax_on_top;
			if ( $price <= 0 ) {
				continue; // Free shipping is not a line.
			}
			$title    = trim( (string) $ship['title'] );
			$base     = trim( (string) $settings['shipping_item_name'] );
			$base     = '' !== $base ? $base : 'Доставка';
			$name     = '' !== $title && false === mb_strpos( mb_strtolower( $title ), mb_strtolower( $base ) ) ? $base . ' (' . $title . ')' : ( '' !== $title ? $title : $base );
			$letter   = ! empty( $register['shipping_tax_letter'] ) ? (string) $register['shipping_tax_letter'] : self::letter( $ship['tax_rate'], (int) $ship['tax_kop'], $register, $settings );
			$drafts[] = array(
				'item'     => array(
					'lineId'     => substr( 'ship-' . self::line_id_of( (string) $ship['id'] ), 0, 64 ),
					'name'       => self::name( $name ),
					'unit'       => 'послуга',
					'quantity'   => '1.000',
					'price'      => Money::fmt2( $price ),
					'taxLetters' => array( $letter ),
				),
				'cost'     => $price,
				'discount' => 0,
				'source'   => 'shipping:' . (string) $ship['id'],
				'product'  => false,
			);
		}

		if ( ! $drafts ) {
			throw new MapperError( 'EMPTY_RECEIPT', 'У замовленні немає позицій для чека' );
		}

		// Check against the order amount; the most expensive line where it is possible absorbs the remainder.
		$lines_total = 0;
		foreach ( $drafts as $d ) {
			$lines_total += $d['cost'] - $d['discount'];
		}
		$diff = $lines_total - (int) $s['total_kop'];
		if ( 0 !== $diff ) {
			if ( abs( $diff ) > self::MAX_ROUNDING_KOP ) {
				throw new MapperError(
					'TOTAL_MISMATCH',
					'Сума рядків не збігається із сумою замовлення',
					array(
						'lines' => Money::fmt2( $lines_total ),
						'order' => Money::fmt2( (int) $s['total_kop'] ),
					)
				);
			}
			$order = array_keys( $drafts );
			usort(
				$order,
				static function ( $a, $b ) use ( $drafts ) {
					return $drafts[ $b ]['cost'] <=> $drafts[ $a ]['cost'];
				}
			);
			$target = null;
			foreach ( $order as $i ) {
				if ( $drafts[ $i ]['discount'] + $diff >= 0 && $drafts[ $i ]['discount'] + $diff < $drafts[ $i ]['cost'] ) {
					$target = $i;
					break;
				}
			}
			if ( null === $target ) {
				throw new MapperError(
					'TOTAL_MISMATCH',
					'Не вдалося розподілити копійки округлення',
					array(
						'lines' => Money::fmt2( $lines_total ),
						'order' => Money::fmt2( (int) $s['total_kop'] ),
					)
				);
			}
			$drafts[ $target ]['discount'] += $diff;
		}

		foreach ( $drafts as $i => $d ) {
			if ( $d['discount'] > 0 ) {
				$drafts[ $i ]['item']['discounts'] = array( array( 'sum' => Money::fmt2( $d['discount'] ) ) );
			}
		}

		// Kasa rejects a letter that is not among the register's groups; without groups any letter is a guess.
		$known = TaxLetters::letters( (array) $register['tax_groups'] );
		if ( ! $known ) {
			throw new MapperError( 'TAX_GROUPS_UNKNOWN', 'Податкові групи каси невідомі' );
		}
		foreach ( $drafts as $d ) {
			foreach ( $d['item']['taxLetters'] as $letter ) {
				if ( ! in_array( $letter, $known, true ) ) {
					throw new MapperError(
						'TAX_LETTER_UNKNOWN',
						'Літери ' . $letter . ' немає серед податкових груп каси',
						array(
							'letter' => $letter,
							'groups' => implode( ',', $known ),
						)
					);
				}
			}
		}

		$map   = array();
		$items = array();
		foreach ( $drafts as $d ) {
			$map[ $d['source'] ] = $d['item']['lineId'];
			$items[]             = $d['item'];
		}
		return array(
			'items'     => $items,
			'line_map'  => $map,
			'total_kop' => (int) $s['total_kop'],
		);
	}

	/**
	 * A negative fee is a discount across product lines in proportion to their totals; the remaining kopiikas go
	 * to the most expensive line. If it does not fit: TOTAL_MISMATCH.
	 *
	 * @param array<int|string,array<string,mixed>> $drafts   Lines (by reference).
	 * @param int                                   $discount Discount, kopiikas.
	 * @return void
	 * @throws MapperError The discount exceeds the products.
	 */
	private static function spread_discount( array &$drafts, $discount ) {
		$idx = array();
		$sum = 0;
		foreach ( $drafts as $i => $d ) {
			if ( $d['product'] ) {
				$idx[ $i ] = $d['cost'] - $d['discount'];
				$sum      += $idx[ $i ];
			}
		}
		if ( $sum <= $discount ) {
			throw new MapperError(
				'TOTAL_MISMATCH',
				'Знижка більша за суму товарів',
				array(
					'lines'    => Money::fmt2( $sum ),
					'discount' => Money::fmt2( $discount ),
				)
			);
		}
		$given = 0;
		$top   = null;
		foreach ( $idx as $i => $final ) {
			$share                     = intdiv( $discount * $final, $sum );
			$drafts[ $i ]['discount'] += $share;
			$given                    += $share;
			if ( null === $top || $drafts[ $i ]['cost'] > $drafts[ $top ]['cost'] ) {
				$top = $i;
			}
		}
		$drafts[ $top ]['discount'] += $discount - $given;
		if ( $drafts[ $top ]['discount'] >= $drafts[ $top ]['cost'] ) {
			throw new MapperError( 'TOTAL_MISMATCH', 'Не вдалося розподілити знижку', array( 'discount' => Money::fmt2( $discount ) ) );
		}
	}

	/**
	 * Means of payment for the body: other_cashless has an upper-case name, ≤128.
	 *
	 * @param array<string,mixed> $method means, means_name.
	 * @return array<string,string>
	 */
	public static function payment_means( array $method ) {
		if ( 'other_cashless' === $method['means'] ) {
			$name = trim( (string) ( isset( $method['means_name'] ) ? $method['means_name'] : '' ) );
			return array(
				'means'     => 'other_cashless',
				'meansName' => mb_substr( mb_strtoupper( '' !== $name ? $name : self::OTHER_CASHLESS ), 0, 128 ),
			);
		}
		return array( 'means' => (string) $method['means'] );
	}

	/**
	 * The refund means copies the means of the sale receipt.
	 *
	 * @param array<string,mixed>|null $payment Sale payment.
	 * @return array<string,string>
	 */
	public static function return_means( $payment ) {
		if ( is_array( $payment ) && ! empty( $payment['means'] ) ) {
			return ! empty( $payment['meansName'] ) ? array(
				'means'     => (string) $payment['means'],
				'meansName' => (string) $payment['meansName'],
			) : array( 'means' => (string) $payment['means'] );
		}
		return array( 'means' => 'card' );
	}

	/**
	 * Payment method: the saved one or a suggestion.
	 *
	 * @param array<string,array<string,mixed>> $methods Methods by gateway id.
	 * @param string                            $gateway Gateway id.
	 * @return array<string,mixed>
	 */
	public static function method_for( array $methods, $gateway ) {
		$g = trim( (string) $gateway );
		if ( isset( $methods[ $g ] ) ) {
			return $methods[ $g ];
		}
		foreach ( $methods as $k => $m ) {
			if ( strtolower( trim( (string) $k ) ) === strtolower( $g ) ) {
				return $m;
			}
		}
		return PaymentMethods::suggest( $g );
	}

	/**
	 * Order payment: one synthetic sale for the whole amount.
	 *
	 * @param array<string,mixed>               $s       Snapshot.
	 * @param array<string,array<string,mixed>> $methods Methods.
	 * @return array<string,mixed>
	 */
	public static function payment( array $s, array $methods ) {
		$method  = self::method_for( $methods, (string) $s['gateway'] );
		$payment = self::payment_means( $method ) + array( 'sum' => Money::fmt2( (int) $s['total_kop'] ) );
		if ( 'card' === $method['means'] ) {
			$acquirer = array( 'channel' => ! empty( $method['card_channel'] ) ? (string) $method['card_channel'] : 'online' );
			$tx       = isset( $s['transaction'] ) && is_array( $s['transaction'] ) ? $s['transaction'] : null;
			if ( $tx ) {
				if ( ! empty( $tx['gateway'] ) ) {
					$acquirer['bankName'] = substr( (string) $tx['gateway'], 0, 256 );
				}
				if ( ! empty( $tx['id'] ) ) {
					$acquirer['transactionId'] = substr( (string) $tx['id'], 0, 128 );
				}
				if ( ! empty( $tx['processed_at'] ) ) {
					$acquirer['posTransactionAt'] = (string) $tx['processed_at'];
				}
			}
			$payment['acquirer'] = $acquirer;
		}
		return $payment;
	}

	/**
	 * Email recipient name: control characters → space, ≤100; anything that looks like an email or a phone
	 * number is not a name.
	 *
	 * @param mixed $raw Name.
	 * @return string|null
	 */
	public static function recipient_name( $raw ) {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}
		$clean = trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[\x{0000}-\x{001f}\x{007f}]/u', ' ', $raw ) ) );
		$clean = trim( mb_substr( $clean, 0, 100 ) );
		if ( '' === $clean || false !== strpos( $clean, '@' ) || 1 === preg_match( '/^[\d\s+()\-.]+$/', $clean ) ) {
			return null;
		}
		return $clean;
	}

	/**
	 * Sale receipt for the whole order.
	 *
	 * @param array<string,mixed> $s          Snapshot.
	 * @param array<string,mixed> $register   Register.
	 * @param array<string,mixed> $settings   Settings + methods, send_email.
	 * @param string              $receipt_id Receipt id.
	 * @param string              $trigger    manual | paid | fulfilled.
	 * @return array{body:array<string,mixed>,line_map:array<string,string>,total_kop:int,gateway:string}
	 * @throws MapperError The receipt does not add up.
	 */
	public static function map_order( array $s, array $register, array $settings, $receipt_id, $trigger ) {
		$built = self::build_items( $s, $register, $settings );
		$body  = array(
			'id'          => (string) $receipt_id,
			'externalRef' => substr( (string) $s['name'], 0, 128 ),
			'metadata'    => array(
				'orderId'   => (string) $s['id'],
				'orderName' => (string) $s['name'],
				'trigger'   => (string) $trigger,
			),
			'mode'        => 'async',
		);
		if ( ! empty( $settings['send_email'] ) && ! empty( $s['email'] ) && mb_strlen( (string) $s['email'] ) <= 254 && is_email( (string) $s['email'] ) ) {
			$body['delivery'] = array( 'email' => (string) $s['email'] );
			// The name goes only with the address: Kasa addresses the customer in the email.
			$name = self::recipient_name( isset( $s['first_name'] ) ? $s['first_name'] : null );
			if ( null !== $name ) {
				$body['delivery']['name'] = $name;
			}
		}
		$body['items']    = $built['items'];
		$body['payments'] = array( self::payment( $s, isset( $settings['methods'] ) ? (array) $settings['methods'] : array() ) );
		return array(
			'body'      => $body,
			'line_map'  => $built['line_map'],
			'total_kop' => $built['total_kop'],
			'gateway'   => (string) $s['gateway'],
		);
	}

	/**
	 * Value of qty units of a sale line, discounts included.
	 *
	 * @param array<string,mixed> $sale_line Sale line.
	 * @param int|float           $qty       How many to return.
	 * @return int
	 */
	private static function line_value( array $sale_line, $qty ) {
		$sold     = (int) round( (float) $sale_line['quantity'] );
		$discount = 0;
		foreach ( isset( $sale_line['discounts'] ) ? (array) $sale_line['discounts'] : array() as $d ) {
			$discount += Money::strict( (string) $d['sum'] );
		}
		$final = Money::strict( (string) $sale_line['price'] ) * $sold - $discount;
		return Money::div_round( $final * (int) $qty, max( 1, $sold ) );
	}

	/**
	 * Return receipt from the sale lines.
	 *
	 * @param array<string,mixed> $refund   refund_id, lines[{item_id, quantity}], fees[item_id], shipping_kop,
	 *                                      shipping_item_id, amount_kop.
	 * @param array<string,mixed> $sale     items, payments, line_map.
	 * @param array<string,float> $returned Quantities already returned, by lineId.
	 * @return array<string,mixed>
	 * @throws MapperError The refund cannot be expressed in lines.
	 */
	public static function map_refund( array $refund, array $sale, array $returned = array() ) {
		$by_line = array();
		foreach ( (array) $sale['items'] as $i ) {
			$by_line[ (string) $i['lineId'] ] = $i;
		}
		$map      = (array) $sale['line_map'];
		$lines    = array();
		$expected = 0;
		foreach ( (array) $refund['lines'] as $r ) {
			$qty = (int) $r['quantity'];
			if ( $qty <= 0 ) {
				continue;
			}
			$line_id = isset( $map[ (string) $r['item_id'] ] ) ? (string) $map[ (string) $r['item_id'] ] : '';
			if ( '' === $line_id || ! isset( $by_line[ $line_id ] ) ) {
				throw new MapperError( 'RETURN_UNMATCHED', 'Рядок повернення не знайдено в чеку продажу', array( 'lineItemId' => (string) $r['item_id'] ) );
			}
			$qty       = min( $qty, (int) round( (float) $by_line[ $line_id ]['quantity'] ) );
			$expected += self::line_value( $by_line[ $line_id ], $qty );
			$lines[]   = array(
				'lineId'   => $line_id,
				'quantity' => Money::fmt3( $qty ),
			);
		}
		foreach ( isset( $refund['fees'] ) ? (array) $refund['fees'] : array() as $fee_id ) {
			$line_id = isset( $map[ 'fee:' . $fee_id ] ) ? (string) $map[ 'fee:' . $fee_id ] : '';
			if ( '' === $line_id || ! isset( $by_line[ $line_id ] ) ) {
				throw new MapperError( 'RETURN_UNMATCHED', 'Рядок повернення не знайдено в чеку продажу', array( 'lineItemId' => 'fee:' . $fee_id ) );
			}
			$expected += self::line_value( $by_line[ $line_id ], 1 );
			$lines[]   = array(
				'lineId'   => $line_id,
				'quantity' => '1.000',
			);
		}
		if ( (int) $refund['shipping_kop'] > 0 ) {
			$key = 'shipping:' . ( isset( $refund['shipping_item_id'] ) ? (string) $refund['shipping_item_id'] : '' );
			if ( ! isset( $map[ $key ] ) ) {
				$key = null;
				foreach ( array_keys( $map ) as $k ) {
					if ( 0 === strpos( (string) $k, 'shipping:' ) ) {
						$key = (string) $k;
						break;
					}
				}
			}
			if ( null === $key || ! isset( $by_line[ (string) $map[ $key ] ] ) ) {
				throw new MapperError( 'RETURN_UNMATCHED', 'Доставки немає в чеку продажу' );
			}
			$lines[]   = array(
				'lineId'   => (string) $map[ $key ],
				'quantity' => '1.000',
			);
			$expected += Money::strict( (string) $by_line[ (string) $map[ $key ] ]['price'] );
		}

		if ( ! $lines ) {
			// An amount-only refund equal to the whole unreturned remainder of the receipt is a return of all lines.
			foreach ( $by_line as $line_id => $sale_line ) {
				$left = (int) round( (float) $sale_line['quantity'] ) - (int) round( isset( $returned[ $line_id ] ) ? (float) $returned[ $line_id ] : 0 );
				if ( $left > 0 ) {
					$expected += self::line_value( $sale_line, $left );
					$lines[]   = array(
						'lineId'   => (string) $line_id,
						'quantity' => Money::fmt3( $left ),
					);
				}
			}
			if ( ! $lines || abs( $expected - (int) $refund['amount_kop'] ) > self::MAX_ROUNDING_KOP ) {
				throw new MapperError( 'RETURN_UNMATCHED', 'Повернення без позицій — потрібен ручний вибір рядків' );
			}
		}

		if ( abs( $expected - (int) $refund['amount_kop'] ) > self::MAX_ROUNDING_KOP ) {
			throw new MapperError(
				'RETURN_AMOUNT_MISMATCH',
				'Сума повернення не збігається з рядками',
				array(
					'lines'  => Money::fmt2( $expected ),
					'refund' => Money::fmt2( (int) $refund['amount_kop'] ),
				)
			);
		}
		$payments = (array) $sale['payments'];
		return array(
			'lines'    => $lines,
			'payments' => array( self::return_means( isset( $payments[0] ) ? $payments[0] : null ) + array( 'sum' => Money::fmt2( (int) $refund['amount_kop'] ) ) ),
			'mode'     => 'async',
		);
	}
}
