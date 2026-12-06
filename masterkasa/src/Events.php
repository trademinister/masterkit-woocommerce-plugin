<?php
/**
 * Plugin event log: the masterkasa_events table.
 *
 * It records Kasa calls (event = kasa.call: method, path, status, code, action, correlationId,
 * duration), connection state changes and webhook events. The log has no request bodies, keys, tokens
 * or email addresses. Kasa calls older than 30 days are deleted by the daily task.
 *
 * @package MasterKasa
 */

namespace MasterKasa;

use MasterKasa\Install\Schema;

defined( 'ABSPATH' ) || exit;

/*
 * The plugin's own table: WordPress has no API for it. The name is a Schema constant passed through
 * %i.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Writing and reading events.
 */
final class Events {

	/** How many days kasa.call events are kept. */
	const CALL_RETENTION_DAYS = 30;

	/**
	 * Subscribe to the calls of the Kasa client.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'masterkasa_kasa_call', array( __CLASS__, 'on_kasa_call' ) );
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private static function table() {
		global $wpdb;
		return Schema::table_name( $wpdb->prefix, 'events' );
	}

	/**
	 * Record an event.
	 *
	 * @param string              $event      Name (`kasa.call`, `connect.connected`…).
	 * @param array<string,mixed> $payload    Data without secrets.
	 * @param string|null         $receipt_id Receipt UUID if the event is about a receipt.
	 * @return void
	 */
	public static function log( $event, array $payload = array(), $receipt_id = null ) {
		global $wpdb;
		$wpdb->insert(
			self::table(),
			array(
				'receipt_id' => $receipt_id,
				'event'      => substr( (string) $event, 0, 64 ),
				'payload'    => wp_json_encode( $payload ),
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * A Kasa call made by the client.
	 *
	 * @param mixed $info Method, path, status, code, action, correlationId, ms.
	 * @return void
	 */
	public static function on_kasa_call( $info ) {
		if ( is_array( $info ) ) {
			self::log( 'kasa.call', $info );
		}
	}

	/**
	 * Latest events, newest first.
	 *
	 * @param string|null $event Filter by name.
	 * @param int         $limit How many to return.
	 * @return array<int,object>
	 */
	public static function latest( $event = null, $limit = 20 ) {
		global $wpdb;
		if ( null === $event ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', self::table(), (int) $limit ) );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE event = %s ORDER BY id DESC LIMIT %d', self::table(), $event, (int) $limit ) );
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Delete old Kasa calls (daily task).
	 *
	 * @return void
	 */
	public static function prune() {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::CALL_RETENTION_DAYS * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE event = %s AND created_at < %s', self::table(), 'kasa.call', $cutoff ) );
	}
}
