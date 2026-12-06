<?php
/**
 * Receipt queue on Action Scheduler (group masterkasa) and WooCommerce order hooks.
 *
 * An order hook only schedules the action masterkasa_order [ $order_id, $topic ]; the action reads a fresh
 * wc_get_order(), so order and duplicates do not matter (UNIQUE order_doc and the sale lookup absorb a
 * duplicate). A receipt row is the action masterkasa_process_receipt [ $row_id ] at next_attempt_at; the
 * safety net is masterkasa_receipt_queue every 60 s (limit 50).
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

use MasterKasa\Connection;
use MasterKasa\Install\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Queue.
 */
final class Queue {

	/** Order event. */
	const ORDER = 'masterkasa_order';

	/** Refund. */
	const REFUND = 'masterkasa_refund';

	/** Step of a receipt row. */
	const PROCESS = 'masterkasa_process_receipt';

	/** Queue safety net. */
	const SWEEP = 'masterkasa_receipt_queue';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::ORDER, array( __CLASS__, 'run_order' ), 10, 2 );
		add_action( self::REFUND, array( __CLASS__, 'run_refund' ), 10, 2 );
		add_action( self::PROCESS, array( __CLASS__, 'process_job' ) );
		add_action( self::SWEEP, array( __CLASS__, 'sweep' ) );
		add_action( 'masterkasa_webhook_received', array( __CLASS__, 'on_webhook' ), 10, 2 );

		// Topics: paid ← payment and "Processing"; fulfilled ← "Completed" (and paid for methods with
		// "Money received: on completion"); cancelled ← "Cancelled" | "Failed"; refunds/create ← refund.
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'on_paid' ) );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_paid' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_completed' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'on_cancelled' ) );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'on_cancelled' ) );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_refunded' ), 10, 2 );
		// The delete button in the order fires both hooks; deletion by code or REST only woocommerce_delete_order_refund.
		add_action( 'woocommerce_refund_deleted', array( Pipeline::class, 'refund_deleted' ), 10, 2 );
		add_action( 'woocommerce_delete_order_refund', array( Pipeline::class, 'refund_deleted_by_id' ) );
	}

	/**
	 * Enqueues an order event.
	 *
	 * @param int    $order_id Order.
	 * @param string $topic    Topic.
	 * @return void
	 */
	public static function enqueue_order( $order_id, $topic ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! Connection::is_connected() ) {
			return;
		}
		$args = array( (int) $order_id, (string) $topic );
		if ( ! as_has_scheduled_action( self::ORDER, $args, Options::AS_GROUP ) ) {
			as_enqueue_async_action( self::ORDER, $args, Options::AS_GROUP );
		}
	}

	/**
	 * Defers an order event (no access to Kasa).
	 *
	 * @param int    $order_id Order.
	 * @param string $topic    Topic.
	 * @param int    $delay    Seconds.
	 * @return void
	 */
	public static function defer_order( $order_id, $topic, $delay ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$args = array( (int) $order_id, (string) $topic );
		// Pending only: as_has_scheduled_action also sees the running action, and it is the running one
		// that defers itself, so the retry would never be scheduled.
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::ORDER,
				'args'     => $args,
				'group'    => Options::AS_GROUP,
				'status'   => 'pending', // ActionScheduler_Store::STATUS_PENDING.
				'per_page' => 1,
			),
			'ids'
		);
		if ( ! $pending ) {
			as_schedule_single_action( time() + (int) $delay, self::ORDER, $args, Options::AS_GROUP );
		}
	}

	/**
	 * Hook: paid.
	 *
	 * @param int $order_id Order.
	 * @return void
	 */
	public static function on_paid( $order_id ) {
		self::enqueue_order( (int) $order_id, 'orders/paid' );
	}

	/**
	 * Hook: completed, which is both paid (money on completion) and fulfilled.
	 *
	 * @param int $order_id Order.
	 * @return void
	 */
	public static function on_completed( $order_id ) {
		self::enqueue_order( (int) $order_id, 'orders/paid' );
		self::enqueue_order( (int) $order_id, 'orders/fulfilled' );
	}

	/**
	 * Hook: cancelled.
	 *
	 * @param int $order_id Order.
	 * @return void
	 */
	public static function on_cancelled( $order_id ) {
		self::enqueue_order( (int) $order_id, 'orders/cancelled' );
	}

	/**
	 * Hook: refund.
	 *
	 * @param int $order_id  Order.
	 * @param int $refund_id Refund.
	 * @return void
	 */
	public static function on_refunded( $order_id, $refund_id ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! Connection::is_connected() ) {
			return;
		}
		as_enqueue_async_action( self::REFUND, array( (int) $order_id, (int) $refund_id ), Options::AS_GROUP );
	}

	/**
	 * Action: order event.
	 *
	 * @param int    $order_id Order.
	 * @param string $topic    Topic.
	 * @return void
	 */
	public static function run_order( $order_id, $topic ) {
		if ( 'orders/cancelled' === $topic ) {
			Pipeline::handle_cancelled( (int) $order_id );
			return;
		}
		Pipeline::fiscalize_order( (int) $order_id, (string) $topic );
	}

	/**
	 * Action: refund.
	 *
	 * @param int $order_id  Order.
	 * @param int $refund_id Refund.
	 * @return void
	 */
	public static function run_refund( $order_id, $refund_id ) {
		Pipeline::handle_refund( (int) $order_id, (int) $refund_id );
	}

	/**
	 * Schedules the row's step at next_attempt_at.
	 *
	 * @param object|null $row Row.
	 * @return void
	 */
	public static function schedule( $row ) {
		if ( ! $row || ! in_array( $row->status, Repo::ACTIVE, true ) || ! $row->next_attempt_at || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$args = array( (int) $row->id );
		as_unschedule_action( self::PROCESS, $args, Options::AS_GROUP );
		$at = (int) strtotime( $row->next_attempt_at . ' UTC' );
		if ( $at <= time() ) {
			as_enqueue_async_action( self::PROCESS, $args, Options::AS_GROUP );
		} else {
			as_schedule_single_action( $at, self::PROCESS, $args, Options::AS_GROUP );
		}
	}

	/**
	 * Action: step of a receipt row.
	 *
	 * @param int $row_id Row.
	 * @return void
	 */
	public static function process_job( $row_id ) {
		Processor::process( (int) $row_id );
	}

	/**
	 * Safety net: rows that are due (sequentially: one register, one shift).
	 *
	 * @return void
	 */
	public static function sweep() {
		foreach ( Repo::due( 50 ) as $id ) {
			Processor::process( $id );
		}
	}

	/**
	 * Money has appeared on the Kasa balance: WAITING_FUNDS receipts go now instead of at the hourly retry. The
	 * retry uses the same receipt_id and body, so Kasa does not create a second receipt.
	 *
	 * @return int How many receipts were queued.
	 */
	public static function wake_waiting_funds() {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE status = %s', Repo::table(), 'WAITING_FUNDS' ) );
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			Repo::update( (int) $id, array( 'next_attempt_at' => gmdate( 'Y-m-d H:i:s' ) ) );
			self::schedule( Repo::get( (int) $id ) );
		}
		return is_array( $ids ) ? count( $ids ) : 0;
	}

	/**
	 * A Kasa webhook wakes the row: the status is read from Kasa, the event contents are not trusted.
	 *
	 * @param string $type Event type.
	 * @param mixed  $args receiptId, operationId.
	 * @return void
	 */
	public static function on_webhook( $type, $args ) {
		if ( ! in_array( (string) $type, array( 'document.registered', 'receipt.issued_offline' ), true ) || ! is_array( $args ) ) {
			return;
		}
		$row = Repo::by_kasa( isset( $args['receiptId'] ) ? (string) $args['receiptId'] : null, isset( $args['operationId'] ) ? (string) $args['operationId'] : null );
		if ( $row && in_array( $row->status, array( 'SUBMITTED', 'RECONCILE', 'PENDING' ), true ) ) {
			Repo::update( (int) $row->id, array( 'next_attempt_at' => gmdate( 'Y-m-d H:i:s' ) ) );
			self::schedule( Repo::get( (int) $row->id ) );
		}
	}
}
