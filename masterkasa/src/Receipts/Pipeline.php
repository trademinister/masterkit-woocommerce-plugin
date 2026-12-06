<?php
/**
 * WooCommerce order → decision → receipt row → processor; cancellation; refund; refund deletion.
 *
 * Partial payment (the prepayment → balance chain), IBAN marks and a separate transaction topic are not
 * supported: WooCommerce core has no source for them.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

use MasterKasa\Connection;
use MasterKasa\Events;
use MasterKasa\Offer;
use MasterKasa\Settings\PaymentMethods;
use MasterKasa\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Pipeline.
 */
final class Pipeline {

	/** How long to defer an order when access is lost, seconds. */
	const PAUSE = 1800;

	/**
	 * Active register for the decision and mapping (only masterkasa_settings[active_register_id]).
	 *
	 * @return object|null
	 */
	public static function active_register() {
		return \MasterKasa\Admin\Tabs\Settings::active_register();
	}

	/**
	 * Register for mapping.
	 *
	 * @param object $register Register row.
	 * @return array<string,mixed>
	 */
	public static function register_for_mapping( $register ) {
		return array(
			'tax_groups'          => \MasterKasa\Admin\Tabs\Settings::groups( $register ),
			'default_tax_letter'  => (string) $register->default_tax_letter,
			'shipping_tax_letter' => $register->shipping_tax_letter ? (string) $register->shipping_tax_letter : null,
		);
	}

	/**
	 * Payment methods by gateway id (arrays for Mapper).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function methods() {
		$out = array();
		foreach ( PaymentMethods::all() as $m ) {
			$out[ (string) $m->gateway ] = array(
				'fiscalize'      => (int) $m->fiscalize,
				'means'          => (string) $m->means,
				'means_name'     => $m->means_name,
				'card_channel'   => $m->card_channel,
				'money_received' => (string) $m->money_received,
			);
		}
		return $out;
	}

	/**
	 * Settings for mapping.
	 *
	 * @param array<string,mixed> $excise Stamps by line id.
	 * @return array<string,mixed>
	 */
	public static function mapping_settings( array $excise = array() ) {
		$s = Settings::all();
		return array(
			'shipping_item_name' => (string) $s['shipping_item_name'],
			'tax_letter_map'     => (array) $s['tax_letter_map'],
			'excise_labels'      => $excise,
			'print'              => array(
				'sku'          => (bool) $s['print_sku'],
				'variant_code' => (bool) $s['print_variant_code'],
				'barcode'      => (bool) $s['print_barcode'],
				'uktzed'       => (bool) $s['print_uktzed'],
			),
			'methods'            => self::methods(),
			'send_email'         => true === $s['send_receipt_email'],
		);
	}

	/**
	 * Kasa organization for the receipt id.
	 *
	 * @return string
	 */
	private static function tenant() {
		$c = Connection::get();
		return $c && $c->tenant_id ? (string) $c->tenant_id : '';
	}

	/**
	 * Sale receipt.
	 *
	 * @param int    $order_id Order.
	 * @param string $topic    orders/paid | orders/fulfilled | manual.
	 * @return array<string,mixed> ok, row?, reason?, existed?, paused?
	 */
	public static function fiscalize_order( $order_id, $topic ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || 'shop_order_refund' === $order->get_type() ) {
			return array(
				'ok'     => false,
				'reason' => 'ORDER_NOT_FOUND',
			);
		}
		$conn = Connection::get();
		if ( ! Connection::is_connected() || ( $conn && 'ACCESS_LOST' === $conn->setup_status ) ) {
			// No access to Kasa: no row is created, the order waits.
			Queue::defer_order( (int) $order_id, (string) $topic, self::PAUSE );
			return array(
				'ok'     => false,
				'reason' => 'ACCESS_LOST',
				'paused' => true,
			);
		}

		$existing = Repo::find( (int) $order_id, 'SALE' );
		if ( $existing && 'SKIPPED' !== $existing->status ) {
			if ( 'FAILED' === $existing->status && 'manual' === $topic ) {
				$row = Repo::transition(
					$existing,
					array(
						'status'          => 'PENDING',
						'next_attempt_at' => gmdate( 'Y-m-d H:i:s' ),
						'last_error'      => null,
						'last_error_code' => null,
						'error_details'   => null,
						'attempts'        => 0,
					),
					'receipt.retry',
					array( 'reason' => 'manual' )
				);
				Queue::schedule( $row );
				return array(
					'ok'      => true,
					'row'     => $row,
					'existed' => true,
				);
			}
			return array(
				'ok'      => true,
				'row'     => $existing,
				'existed' => true,
			);
		}

		$gateway = (string) $order->get_payment_method();
		if ( '' !== $gateway ) {
			PaymentMethods::discover( array( $gateway => (string) $order->get_payment_method_title() ) );
		}
		$settings = Settings::all();
		$snapshot = OrderSnapshot::from( $order );
		if ( 'UAH' !== strtoupper( (string) $snapshot['currency'] ) && Fx::enabled() ) {
			// Order not in hryvnia: the NBU rate on the settlement date. Without a rate the receipt row
			// is not created, and the action is retried later.
			$date = Fx::settlement_date();
			try {
				$snapshot = Fx::convert_snapshot( $snapshot, Fx::rate( (string) $snapshot['currency'], $date ), $date );
				Fx::retry_done( (int) $order_id );
			} catch ( FxError $e ) {
				Events::log(
					'fx.rate_missing',
					array(
						'orderId'  => (int) $order_id,
						'currency' => $e->currency,
						'date'     => $e->date,
						'error'    => mb_substr( $e->getMessage(), 0, 200 ),
					)
				);
				if ( 'manual' !== $topic ) {
					Fx::retry_later( (int) $order_id, (string) $topic );
				}
				return array(
					'ok'     => false,
					'reason' => 'FX_RATE',
				);
			}
		}
		$register = self::active_register();
		$trigger  = 'manual' === $topic ? 'manual' : ( 'orders/paid' === $topic ? 'paid' : 'fulfilled' );
		$enabled  = array();
		foreach ( PaymentMethods::all() as $m ) {
			if ( (int) $m->fiscalize ) {
				$enabled[] = (string) $m->gateway;
			}
		}
		$offer    = Offer::get();
		$decision = Decide::decide(
			array(
				'mode'             => (string) $settings['mode'],
				'trigger'          => (string) $settings['auto_trigger'],
				'enabled'          => $enabled,
				'topic'            => (string) $topic,
				'snapshot'         => $snapshot,
				'register'         => $register ? array(
					'environment' => (string) $register->environment,
					'status'      => (string) $register->status,
				) : null,
				'offer_restricted' => $offer && ! empty( $offer['restricted'] ),
				'site_changed'     => ! Connection::site_matches(),
			)
		);
		if ( ! $decision['create'] ) {
			if ( in_array( $decision['reason'], Decide::SILENT_SKIPS, true ) ) {
				return array(
					'ok'     => false,
					'reason' => $decision['reason'],
				);
			}
			return self::record_skip( $order, $snapshot, $trigger, (string) $decision['reason'], $register, $existing );
		}

		$receipt_id = $existing ? (string) $existing->receipt_id : Ids::receipt_id_for( self::tenant(), (string) $order_id, OrderSnapshot::payment_id( $order ), 'sale' );
		$excise     = $existing && $existing->excise_labels ? json_decode( (string) $existing->excise_labels, true ) : array();
		try {
			$mapped = Mapper::map_order( $snapshot, self::register_for_mapping( $register ), self::mapping_settings( is_array( $excise ) ? $excise : array() ), $receipt_id, $trigger );
		} catch ( MapperError $e ) {
			return self::record_skip( $order, $snapshot, $trigger, $e->error_code, $register, $existing, $e );
		}
		if ( isset( $snapshot['fx'] ) ) {
			// The sale rate is kept in payload: a refund is computed at it; the fx key is not sent to Kasa (Processor).
			$mapped['body']['fx'] = $snapshot['fx'] + array( 'total_kop' => (int) $mapped['total_kop'] );
		}
		$fields = array(
			'order_number'    => (string) $order->get_order_number(),
			'customer_label'  => mb_substr( (string) $snapshot['customer_label'], 0, 255 ),
			'register_id'     => (int) $register->id,
			'register_env'    => (string) $register->environment,
			'trigger_source'  => $trigger,
			'status'          => 'PENDING',
			'skip_reason'     => null,
			'last_error'      => null,
			'last_error_code' => null,
			'error_details'   => null,
			'total_kop'       => (int) $mapped['total_kop'],
			'gateway'         => mb_substr( (string) $mapped['gateway'], 0, 100 ),
			'payload'         => wp_json_encode( $mapped['body'] ),
			'line_map'        => wp_json_encode( $mapped['line_map'] ),
			'attempts'        => 0,
			'next_attempt_at' => gmdate( 'Y-m-d H:i:s' ),
		);
		if ( $existing ) {
			$row = Repo::transition( $existing, $fields, 'receipt.pending', array( 'trigger' => $trigger ) );
		} else {
			$row = Repo::insert(
				$fields + array(
					'receipt_id' => $receipt_id,
					'type'       => 'SALE',
					'order_id'   => (int) $order_id,
					'refund_id'  => 0,
				)
			);
			if ( ! $row || (string) $row->receipt_id !== $receipt_id || 'PENDING' !== $row->status ) {
				return array(
					'ok'      => true,
					'row'     => $row,
					'existed' => true,
				);
			}
			Events::log( 'receipt.pending', array( 'trigger' => $trigger ), $receipt_id );
		}
		if ( isset( $snapshot['fx'] ) ) {
			Events::log(
				'order.converted',
				array(
					'orderId'  => (string) $order_id,
					'currency' => (string) $snapshot['fx']['currency'],
					'date'     => (string) $snapshot['fx']['date'],
					'rate'     => Fx::format_rate( (int) $snapshot['fx']['rate_micro'] ),
					'totalKop' => (string) $mapped['total_kop'],
				),
				$receipt_id
			);
		}
		Queue::schedule( $row );
		return array(
			'ok'  => true,
			'row' => $row,
		);
	}

	/**
	 * Skip with a reason.
	 *
	 * @param \WC_Order           $order    Order.
	 * @param array<string,mixed> $snapshot Snapshot.
	 * @param string              $trigger  Trigger.
	 * @param string              $reason   Reason.
	 * @param object|null         $register Register.
	 * @param object|null         $existing Row.
	 * @param MapperError|null    $error    Mapping error.
	 * @return array<string,mixed>
	 */
	private static function record_skip( $order, array $snapshot, $trigger, $reason, $register, $existing, $error = null ) {
		$fields = array(
			'order_number'    => (string) $order->get_order_number(),
			'customer_label'  => mb_substr( (string) $snapshot['customer_label'], 0, 255 ),
			'trigger_source'  => $trigger,
			'status'          => 'SKIPPED',
			'skip_reason'     => $reason,
			'last_error'      => $error ? mb_substr( $error->getMessage() . ( $error->details ? ' ' . wp_json_encode( $error->details ) : '' ), 0, 2000 ) : null,
			'error_details'   => $error && $error->details ? wp_json_encode( $error->details ) : null,
			'total_kop'       => (int) $snapshot['total_kop'],
			'gateway'         => mb_substr( (string) $snapshot['gateway'], 0, 100 ),
			'register_id'     => $register ? (int) $register->id : null,
			'register_env'    => $register ? (string) $register->environment : null,
			'next_attempt_at' => null,
		);
		if ( $existing ) {
			$row = Repo::transition( $existing, $fields, 'receipt.skipped', array( 'reason' => $reason ) );
		} else {
			$id  = Ids::receipt_id_for( self::tenant(), (string) $order->get_id(), OrderSnapshot::payment_id( $order ), 'sale' );
			$row = Repo::insert(
				$fields + array(
					'receipt_id' => $id,
					'type'       => 'SALE',
					'order_id'   => (int) $order->get_id(),
					'refund_id'  => 0,
				)
			);
			Events::log( 'receipt.skipped', array( 'reason' => $reason ), $id );
		}
		Links::refresh_order( (int) $order->get_id() );
		return array(
			'ok'     => false,
			'reason' => $reason,
			'row'    => $row,
		);
	}

	/**
	 * Order cancelled: an unsent sale receipt is skipped.
	 *
	 * @param int $order_id Order.
	 * @return void
	 */
	public static function handle_cancelled( $order_id ) {
		$row = Repo::find( (int) $order_id, 'SALE' );
		if ( $row && in_array( $row->status, array( 'PENDING', 'WAITING_SHIFT', 'WAITING_FUNDS', 'SKIPPED' ), true ) && ! $row->operation_id ) {
			Repo::transition(
				$row,
				array(
					'status'          => 'SKIPPED',
					'skip_reason'     => 'CANCELLED',
					'next_attempt_at' => null,
				),
				'receipt.skipped',
				array( 'reason' => 'CANCELLED' )
			);
			Links::refresh_order( (int) $order_id );
		}
	}

	/**
	 * WC refund.
	 *
	 * @param int $order_id  Order.
	 * @param int $refund_id Refund.
	 * @return object|null Refund row.
	 */
	public static function handle_refund( $order_id, $refund_id ) {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order instanceof \WC_Order || ! $refund instanceof \WC_Order_Refund ) {
			return null;
		}
		$input = OrderSnapshot::refund( $refund, $order );
		if ( $input['amount_kop'] <= 0 ) {
			return null; // A restock-only refund needs no receipt.
		}
		$existing = Repo::find( (int) $order_id, 'RETURN', (int) $refund_id );
		if ( $existing ) {
			return $existing;
		}
		$sale    = Repo::find( (int) $order_id, 'SALE' );
		$sale_fx = $sale ? Repo::payload( $sale ) : array();
		$sale_fx = isset( $sale_fx['fx'] ) && is_array( $sale_fx['fx'] ) ? $sale_fx['fx'] : null;
		if ( $sale_fx ) {
			// Order in a foreign currency: the refund uses the sale receipt's rate, otherwise the amounts would not match the lines.
			$input = Fx::convert_refund( $input, $sale_fx, (int) $sale->total_kop );
		}
		$base = array(
			'receipt_id'     => Ids::receipt_id_for( self::tenant(), (string) $order_id, (string) $refund_id, 'return' ),
			'type'           => 'RETURN',
			'order_id'       => (int) $order_id,
			'refund_id'      => (int) $refund_id,
			'order_number'   => (string) $order->get_order_number(),
			'trigger_source' => 'refund',
			'total_kop'      => (int) $input['amount_kop'],
			'customer_label' => $sale ? $sale->customer_label : null,
			'gateway'        => mb_substr( (string) $input['gateway'], 0, 100 ),
		);
		if ( ! $sale || 'ISSUED' !== $sale->status ) {
			$row = Repo::insert(
				$base + array(
					'status'      => 'SKIPPED',
					'skip_reason' => 'NO_SALE_RECEIPT',
				)
			);
			Events::log( 'receipt.skipped', array( 'reason' => 'NO_SALE_RECEIPT' ), $base['receipt_id'] );
			Links::refresh_order( (int) $order_id );
			return $row;
		}
		$payload = Repo::payload( $sale );
		$map     = json_decode( (string) $sale->line_map, true );
		try {
			$body = Mapper::map_refund(
				$input,
				array(
					'items'    => isset( $payload['items'] ) ? (array) $payload['items'] : array(),
					'payments' => isset( $payload['payments'] ) ? (array) $payload['payments'] : array(),
					'line_map' => is_array( $map ) ? $map : array(),
				),
				self::returned( (int) $order_id )
			);
		} catch ( MapperError $e ) {
			$row = Repo::insert(
				$base + array(
					'status'          => 'NEEDS_REVIEW',
					'skip_reason'     => $e->error_code,
					'last_error'      => mb_substr( $e->getMessage() . ( $e->details ? ' ' . wp_json_encode( $e->details ) : '' ), 0, 2000 ),
					'sale_receipt_id' => (string) $sale->receipt_id,
					'register_id'     => (int) $sale->register_id,
					'register_env'    => (string) $sale->register_env,
				)
			);
			Events::log( 'receipt.needs_review', array( 'reason' => $e->error_code ), $base['receipt_id'] );
			Links::refresh_order( (int) $order_id );
			return $row;
		}
		if ( $sale_fx ) {
			$body['fx'] = array(
				'currency'   => (string) $sale_fx['currency'],
				'date'       => (string) $sale_fx['date'],
				'rate_micro' => (int) $sale_fx['rate_micro'],
				'source_kop' => (int) OrderSnapshot::refund( $refund, $order )['amount_kop'],
			);
		}
		$row = Repo::insert(
			$base + array(
				'status'          => 'PENDING',
				'sale_receipt_id' => (string) $sale->receipt_id,
				'register_id'     => (int) $sale->register_id,
				'register_env'    => (string) $sale->register_env,
				'payload'         => wp_json_encode( $body ),
				'next_attempt_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		Events::log( 'receipt.pending', array( 'trigger' => 'refund' ), $base['receipt_id'] );
		Queue::schedule( $row );
		return $row;
	}

	/**
	 * Quantities already returned, by lineId (returns that are not SKIPPED or NEEDS_REVIEW).
	 *
	 * @param int $order_id Order.
	 * @return array<string,float>
	 */
	private static function returned( $order_id ) {
		$out = array();
		foreach ( Repo::for_order( $order_id ) as $r ) {
			if ( 'RETURN' !== $r->type || in_array( $r->status, array( 'SKIPPED', 'NEEDS_REVIEW' ), true ) ) {
				continue;
			}
			$p = Repo::payload( $r );
			foreach ( isset( $p['lines'] ) ? (array) $p['lines'] : array() as $l ) {
				$out[ (string) $l['lineId'] ] = ( isset( $out[ (string) $l['lineId'] ] ) ? $out[ (string) $l['lineId'] ] : 0 ) + (float) $l['quantity'];
			}
		}
		return $out;
	}

	/**
	 * Refund deleted in WooCommerce: its NEEDS_REVIEW or SKIPPED row → SKIPPED CANCELLED (the way out of NEEDS_REVIEW).
	 *
	 * @param int $refund_id Refund.
	 * @param int $order_id  Order.
	 * @return void
	 */
	public static function refund_deleted( $refund_id, $order_id ) {
		$row = Repo::find( (int) $order_id, 'RETURN', (int) $refund_id );
		if ( $row && ( 'NEEDS_REVIEW' === $row->status || ( 'SKIPPED' === $row->status && 'CANCELLED' !== $row->skip_reason ) ) ) {
			Repo::transition(
				$row,
				array(
					'status'      => 'SKIPPED',
					'skip_reason' => 'CANCELLED',
				),
				'receipt.skipped',
				array( 'reason' => 'CANCELLED' )
			);
			Links::refresh_order( (int) $order_id );
		}
	}

	/**
	 * Refund deleted by code, REST or the button (woocommerce_delete_order_refund): the order comes from the
	 * receipt row.
	 *
	 * @param int $refund_id WooCommerce refund.
	 * @return void
	 */
	public static function refund_deleted_by_id( $refund_id ) {
		$row = Repo::by_refund( (int) $refund_id );
		if ( $row ) {
			self::refund_deleted( (int) $refund_id, (int) $row->order_id );
		}
	}

	/**
	 * The "Return receipt" action.
	 *
	 * @param int $order_id Order.
	 * @return array{ok:bool,reason?:string,created?:int}
	 */
	public static function fiscalize_returns_for_order( $order_id ) {
		$order = wc_get_order( $order_id );
		$sale  = Repo::find( (int) $order_id, 'SALE' );
		if ( ! $order instanceof \WC_Order || ! $sale || 'ISSUED' !== $sale->status ) {
			return array(
				'ok'     => false,
				'reason' => 'NO_SALE_RECEIPT',
			);
		}
		$refunds = array_reverse( $order->get_refunds() );
		if ( ! $refunds ) {
			return array(
				'ok'     => false,
				'reason' => 'NO_REFUND',
			);
		}
		$before = count( Repo::for_order( (int) $order_id ) );
		foreach ( $refunds as $refund ) {
			self::handle_refund( (int) $order_id, (int) $refund->get_id() );
		}
		return array(
			'ok'      => true,
			'created' => count( Repo::for_order( (int) $order_id ) ) - $before,
		);
	}
}
