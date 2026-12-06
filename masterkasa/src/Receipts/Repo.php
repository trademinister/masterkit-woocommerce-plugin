<?php
/**
 * Rows of the masterkasa_receipts table: queries, transitions (each writes an event) and claiming a row while
 * it is processed (locked_until).
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

use MasterKasa\Events;
use MasterKasa\Install\Schema;

defined( 'ABSPATH' ) || exit;

/*
 * The plugin's own table: WordPress has no API for it. The name is a Schema constant passed with %i.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Access to receipts.
 */
final class Repo {

	/** Statuses processed by the queue. */
	const ACTIVE = array( 'PENDING', 'SUBMITTED', 'RECONCILE', 'WAITING_SHIFT', 'WAITING_FUNDS' );

	/** How long a row claim is held, seconds (POST of a receipt takes up to 60 s). */
	const LOCK_TTL = 180;

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return Schema::table_name( $wpdb->prefix, 'receipts' );
	}

	/**
	 * Row by id.
	 *
	 * @param int $id Id.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), (int) $id ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Row by receipt_id.
	 *
	 * @param string $receipt_id UUID.
	 * @return object|null
	 */
	public static function by_receipt_id( $receipt_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE receipt_id = %s', self::table(), (string) $receipt_id ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Row by receipt_id, kasa_receipt_id or operation_id (Kasa webhook).
	 *
	 * @param string|null $receipt_id   Receipt id.
	 * @param string|null $operation_id Operation id.
	 * @return object|null
	 */
	public static function by_kasa( $receipt_id, $operation_id ) {
		global $wpdb;
		if ( $receipt_id ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE receipt_id = %s OR kasa_receipt_id = %s LIMIT 1', self::table(), (string) $receipt_id, (string) $receipt_id ) );
			if ( $row ) {
				return $row;
			}
		}
		if ( $operation_id ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE operation_id = %s LIMIT 1', self::table(), (string) $operation_id ) );
			return is_object( $row ) ? $row : null;
		}
		return null;
	}

	/**
	 * Row by the unique key order_doc.
	 *
	 * @param int    $order_id       Order.
	 * @param string $type           SALE | RETURN.
	 * @param int    $refund_id      WC refund (0 for a sale).
	 * @param string $transaction_id Payment ('' for the whole order).
	 * @return object|null
	 */
	public static function find( $order_id, $type, $refund_id = 0, $transaction_id = '' ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d AND type = %s AND refund_id = %d AND transaction_id = %s', self::table(), (int) $order_id, (string) $type, (int) $refund_id, (string) $transaction_id ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Return receipt row by the WooCommerce refund.
	 *
	 * @param int $refund_id Refund.
	 * @return object|null
	 */
	public static function by_refund( $refund_id ) {
		global $wpdb;
		if ( $refund_id <= 0 ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE type = %s AND refund_id = %d LIMIT 1', self::table(), 'RETURN', (int) $refund_id ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * All rows of the order (by ID).
	 *
	 * @param int $order_id Order.
	 * @return array<int,object>
	 */
	public static function for_order( $order_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id', self::table(), (int) $order_id ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Inserts a row; on a UNIQUE race returns the existing one.
	 *
	 * @param array<string,mixed> $fields Columns.
	 * @return object|null
	 */
	public static function insert( array $fields ) {
		global $wpdb;
		$now                  = gmdate( 'Y-m-d H:i:s' );
		$fields['created_at'] = $now;
		$fields['updated_at'] = $now;
		$ok                   = $wpdb->insert( self::table(), $fields );
		if ( false === $ok ) {
			return self::find( (int) $fields['order_id'], (string) $fields['type'], isset( $fields['refund_id'] ) ? (int) $fields['refund_id'] : 0, isset( $fields['transaction_id'] ) ? (string) $fields['transaction_id'] : '' );
		}
		return self::get( (int) $wpdb->insert_id );
	}

	/**
	 * Updates fields.
	 *
	 * @param int                 $id     Id.
	 * @param array<string,mixed> $fields Columns.
	 * @return void
	 */
	public static function update( $id, array $fields ) {
		global $wpdb;
		$fields['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$wpdb->update( self::table(), $fields, array( 'id' => (int) $id ) );
	}

	/**
	 * Transition with an event.
	 *
	 * @param object              $row     Row.
	 * @param array<string,mixed> $fields  Columns.
	 * @param string              $event   Event.
	 * @param array<string,mixed> $payload Event data (without customer data).
	 * @return object
	 */
	public static function transition( $row, array $fields, $event, array $payload = array() ) {
		self::update( (int) $row->id, $fields );
		Events::log( $event, $payload, (string) $row->receipt_id );
		$fresh = self::get( (int) $row->id );
		return $fresh ? $fresh : $row;
	}

	/**
	 * Claims a row for processing: a conditional UPDATE (cron, an async request and a webhook may overlap).
	 *
	 * @param int $id Id.
	 * @return bool
	 */
	public static function claim( $id ) {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$n   = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET locked_until = %s WHERE id = %d AND status IN (%s, %s, %s, %s, %s) AND (locked_until IS NULL OR locked_until < %s)',
				self::table(),
				gmdate( 'Y-m-d H:i:s', time() + self::LOCK_TTL ),
				(int) $id,
				'PENDING',
				'SUBMITTED',
				'RECONCILE',
				'WAITING_SHIFT',
				'WAITING_FUNDS',
				$now
			)
		);
		return 1 === (int) $n;
	}

	/**
	 * Releases the claim.
	 *
	 * @param int $id Id.
	 * @return void
	 */
	public static function release( $id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET locked_until = NULL WHERE id = %d', self::table(), (int) $id ) );
	}

	/**
	 * Rows to process: active ones whose next_attempt_at has come, oldest first.
	 *
	 * @param int $limit How many.
	 * @return int[]
	 */
	public static function due( $limit = 50 ) {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE status IN (%s, %s, %s, %s, %s) AND (next_attempt_at IS NULL OR next_attempt_at <= %s) ORDER BY created_at ASC LIMIT %d',
				self::table(),
				'PENDING',
				'SUBMITTED',
				'RECONCILE',
				'WAITING_SHIFT',
				'WAITING_FUNDS',
				gmdate( 'Y-m-d H:i:s' ),
				(int) $limit
			)
		);
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * How many receipts wait for a balance top-up, and the last refusal (for the banner).
	 *
	 * @return array{count:int,details:array<string,mixed>}
	 */
	public static function waiting_funds() {
		global $wpdb;
		$n   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', self::table(), 'WAITING_FUNDS' ) );
		$det = $n ? $wpdb->get_var( $wpdb->prepare( 'SELECT error_details FROM %i WHERE status = %s ORDER BY updated_at DESC LIMIT 1', self::table(), 'WAITING_FUNDS' ) ) : null;
		$det = $det ? json_decode( (string) $det, true ) : array();
		return array(
			'count'   => $n,
			'details' => is_array( $det ) ? $det : array(),
		);
	}

	/**
	 * Body of the row.
	 *
	 * @param object $row Row.
	 * @return array<string,mixed>
	 */
	public static function payload( $row ) {
		$p = json_decode( (string) $row->payload, true );
		return is_array( $p ) ? $p : array();
	}
}
