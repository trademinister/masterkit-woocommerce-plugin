<?php
/**
 * WooCommerce order snapshot for the decision and mapping. Only wc_get_order(), getters and get_meta(), so it
 * is HPOS-safe. Money goes through wc_format_decimal( $v, 2 ) and Money::to_kop: float takes no part in the
 * arithmetic.
 *
 * "Paid" is a derived flag: is_paid() and the payment method's "Money received" rule; for completed (cash on
 * delivery), only in the "Completed" or "Refunded" status.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

use MasterKasa\Product\Fields;
use MasterKasa\Settings\PaymentMethods;

defined( 'ABSPATH' ) || exit;

/**
 * Snapshot.
 */
final class OrderSnapshot {

	/**
	 * WC money → kopiikas.
	 *
	 * @param mixed $v WC value.
	 * @return int
	 */
	public static function kop( $v ) {
		return Money::to_kop( wc_format_decimal( (string) $v, 2 ) );
	}

	/**
	 * Share for the current quantity: (total·cur + orig/2) / orig.
	 *
	 * @param int $total Amount.
	 * @param int $cur   Current quantity.
	 * @param int $orig  Original quantity.
	 * @return int
	 */
	public static function share( $total, $cur, $orig ) {
		if ( $orig <= 0 || $cur === $orig ) {
			return (int) $total;
		}
		return intdiv( (int) $total * (int) $cur + intdiv( (int) $orig, 2 ), (int) $orig );
	}

	/**
	 * Division rounded up, in kopiikas.
	 *
	 * @param int $n Dividend.
	 * @param int $d Divisor.
	 * @return int
	 */
	private static function ceil_div( $n, $d ) {
		return $d > 0 ? intdiv( (int) $n + (int) $d - 1, (int) $d ) : 0;
	}

	/**
	 * Price, discount and tax of a product line in kopiikas. Tax included: the unit price is (subtotal +
	 * subtotal_tax) / qty rounded up, the discount is the difference to total + total_tax. Tax not included: the
	 * price is subtotal / qty rounded up, the discount is the difference to total; Mapper adds the tax on top. A
	 * partially refunded line takes total and tax for the current quantity (share).
	 *
	 * @param int  $subtotal     Amount before discounts without tax.
	 * @param int  $subtotal_tax Tax before discounts.
	 * @param int  $total        Amount after discounts without tax.
	 * @param int  $total_tax    Tax after discounts.
	 * @param int  $orig         Quantity in the order.
	 * @param int  $cur          Current quantity (after refunds).
	 * @param bool $included     Prices include tax.
	 * @return array{unit_kop:int,discount_kop:int,tax_kop:int}
	 */
	public static function line_amounts( $subtotal, $subtotal_tax, $total, $total_tax, $orig, $cur, $included ) {
		$total     = self::share( $total, $cur, $orig );
		$total_tax = self::share( $total_tax, $cur, $orig );
		$unit      = $included ? self::ceil_div( $subtotal + $subtotal_tax, $orig ) : self::ceil_div( $subtotal, $orig );
		$discount  = $included ? $unit * $cur - ( $total + $total_tax ) : $unit * $cur - $total;
		return array(
			'unit_kop'     => $unit,
			'discount_kop' => max( 0, $discount ),
			'tax_kop'      => $total_tax,
		);
	}

	/**
	 * Line rate, %: the first tax with a non-zero amount → the percent of the WC rate.
	 *
	 * @param \WC_Order_Item $item Row.
	 * @return float|null
	 */
	public static function rate_percent( $item ) {
		$taxes = method_exists( $item, 'get_taxes' ) ? $item->get_taxes() : array();
		foreach ( isset( $taxes['total'] ) ? (array) $taxes['total'] : array() as $rate_id => $amount ) {
			if ( '' !== (string) $amount && 0 !== self::kop( $amount ) && class_exists( '\WC_Tax' ) ) {
				return (float) \WC_Tax::get_rate_percent_value( (int) $rate_id );
			}
		}
		return null;
	}

	/**
	 * The "Money received" rule of the payment method.
	 *
	 * @param string $gateway Gateway id.
	 * @param string $title   Name.
	 * @return string payment | completed
	 */
	public static function money_rule( $gateway, $title = '' ) {
		$row = PaymentMethods::get( $gateway );
		return $row ? (string) $row->money_received : PaymentMethods::suggest( $gateway, $title )['money_received'];
	}

	/**
	 * Order snapshot.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string,mixed>
	 */
	public static function from( $order ) {
		$status   = $order->get_status();
		$gateway  = (string) $order->get_payment_method();
		$rule     = self::money_rule( $gateway, (string) $order->get_payment_method_title() );
		$paid     = 'completed' === $rule ? in_array( $status, array( 'completed', 'refunded' ), true ) : ( $order->is_paid() || 'refunded' === $status );
		$included = (bool) $order->get_prices_include_tax();

		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$orig = (int) $item->get_quantity();
			$cur  = $orig + (int) $order->get_qty_refunded_for_item( $item_id );
			if ( $orig <= 0 ) {
				continue;
			}
			$amounts = self::line_amounts( self::kop( $item->get_subtotal() ), self::kop( $item->get_subtotal_tax() ), self::kop( $item->get_total() ), self::kop( $item->get_total_tax() ), $orig, $cur, $included );
			$product = $item->get_product();
			$fields  = $product instanceof \WC_Product ? Fields::for_item( $product, $item->get_name() ) : array(
				'uktzed'       => null,
				'goods_type'   => null,
				'receipt_name' => Fields::receipt_name( $item->get_name() ),
			);
			$lines[] = array(
				'id'           => (string) $item_id,
				'name'         => $fields['receipt_name'],
				'sku'          => $product instanceof \WC_Product ? (string) $product->get_sku() : '',
				'variant_id'   => (string) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() ),
				'barcode'      => $product instanceof \WC_Product ? (string) $product->get_global_unique_id() : '',
				'quantity'     => $cur,
				'unit_kop'     => $amounts['unit_kop'],
				'discount_kop' => $amounts['discount_kop'],
				'tax_kop'      => $amounts['tax_kop'],
				'tax_rate'     => self::rate_percent( $item ),
				'uktzed'       => $fields['uktzed'],
				'goods_type'   => $fields['goods_type'],
			);
		}

		$shipping = array();
		foreach ( $order->get_items( 'shipping' ) as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Shipping ) {
				continue;
			}
			$total    = self::kop( $item->get_total() );
			$tax      = self::kop( $item->get_total_tax() );
			$refunded = self::kop( $order->get_total_refunded_for_item( $item_id, 'shipping' ) );
			$cur      = max( 0, $total - $refunded );
			$cur_tax  = $total > 0 ? intdiv( $tax * $cur + intdiv( $total, 2 ), $total ) : $tax;
			// The shipping amount in WC is always without tax: with "tax included" the receipt line has the tax added.
			$shipping[] = array(
				'id'        => (string) $item_id,
				'title'     => (string) $item->get_method_title(),
				'price_kop' => $included ? $cur + $cur_tax : $cur,
				'tax_kop'   => $cur_tax,
				'tax_rate'  => self::rate_percent( $item ),
			);
		}

		$fees = array();
		foreach ( $order->get_items( 'fee' ) as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Fee ) {
				continue;
			}
			$total  = self::kop( $item->get_total() );
			$tax    = self::kop( $item->get_total_tax() );
			$fees[] = array(
				'id'        => (string) $item_id,
				'name'      => (string) $item->get_name(),
				'price_kop' => $included ? $total + $tax : $total,
				'tax_kop'   => $tax,
				'tax_rate'  => self::rate_percent( $item ),
			);
		}

		$total_kop = self::kop( $order->get_total() ) - self::kop( $order->get_total_refunded() );
		$tx        = null;
		if ( $paid ) {
			$date = 'completed' === $rule ? $order->get_date_completed() : $order->get_date_paid();
			$tx   = array(
				'id'           => self::payment_id( $order ),
				'gateway'      => $gateway,
				'amount_kop'   => $total_kop,
				'processed_at' => $date ? $date->format( DATE_ATOM ) : null,
			);
		}
		$label = trim( (string) $order->get_formatted_billing_full_name() );
		return array(
			'id'             => (string) $order->get_id(),
			'name'           => '#' . $order->get_order_number(),
			'email'          => (string) $order->get_billing_email(),
			'first_name'     => '' !== (string) $order->get_billing_first_name() ? (string) $order->get_billing_first_name() : (string) $order->get_shipping_first_name(),
			'customer_label' => '' !== $label ? $label : (string) $order->get_billing_company(),
			'currency'       => (string) $order->get_currency(),
			'taxes_included' => $included,
			'status'         => $status,
			'paid'           => $paid,
			'cancelled'      => in_array( $status, array( 'cancelled', 'failed' ), true ),
			'gateway'        => $gateway,
			'gateway_title'  => (string) $order->get_payment_method_title(),
			'total_kop'      => $total_kop,
			'lines'          => $lines,
			'shipping'       => $shipping,
			'fees'           => $fees,
			'transaction'    => $tx,
		);
	}

	/**
	 * Payment for the receipt id: the gateway transaction id or wc-order-<id>.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public static function payment_id( $order ) {
		$tx = (string) $order->get_transaction_id();
		return '' !== $tx ? substr( $tx, 0, 100 ) : 'wc-order-' . $order->get_id();
	}

	/**
	 * WC refund for mapping.
	 *
	 * @param \WC_Order_Refund $refund Refund.
	 * @param \WC_Order        $order  Order.
	 * @return array<string,mixed>
	 */
	public static function refund( $refund, $order ) {
		$lines = array();
		foreach ( $refund->get_items( 'line_item' ) as $item ) {
			$lines[] = array(
				'item_id'  => (string) $item->get_meta( '_refunded_item_id', true ),
				'quantity' => abs( (int) $item->get_quantity() ),
			);
		}
		$fees = array();
		foreach ( $refund->get_items( 'fee' ) as $item ) {
			if ( $item instanceof \WC_Order_Item_Fee && 0 !== self::kop( $item->get_total() ) ) {
				$fees[] = (string) $item->get_meta( '_refunded_item_id', true );
			}
		}
		$shipping_kop = 0;
		$shipping_id  = '';
		foreach ( $refund->get_items( 'shipping' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Shipping ) {
				continue;
			}
			$shipping_kop += abs( self::kop( $item->get_total() ) ) + abs( self::kop( $item->get_total_tax() ) );
			$shipping_id   = (string) $item->get_meta( '_refunded_item_id', true );
		}
		return array(
			'refund_id'        => (string) $refund->get_id(),
			'lines'            => $lines,
			'fees'             => array_values(
				array_filter(
					$fees,
					static function ( $v ) {
						return '' !== $v;
					}
				)
			),
			'shipping_kop'     => $shipping_kop,
			'shipping_item_id' => $shipping_id,
			'amount_kop'       => self::kop( $refund->get_amount() ),
			'gateway'          => (string) $order->get_payment_method(),
		);
	}
}
