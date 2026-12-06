<?php
/**
 * Receipt delivery to the customer by email (sent by Kasa): the state after issuing, taken from Kasa warnings,
 * and polling of the outcome with GET /v1/receipts/:id/deliveries. The address is not written to the log;
 * there is no resending.
 *
 * Polling limits: a 24 h window, at most once in 2 min, 20 receipts per run.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

use MasterKasa\Connection;
use MasterKasa\Crypto;
use MasterKasa\Events;
use MasterKasa\Kasa\Client;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Email delivery.
 */
final class Delivery {

	/** Polling action (recurring, 120 s). */
	const HOOK = 'masterkasa_email_deliveries';
	/** Polling window, s. */
	const WINDOW = DAY_IN_SECONDS;
	/** Minimum interval, s. */
	const EVERY = 120;
	/** Kasa warning: the channel is not configured. */
	const NOT_CONFIGURED = 'DELIVERY_CHANNEL_NOT_CONFIGURED';

	/**
	 * Action hook.
	 *
	 * @return void
	 */
	public static function init() {
		add_action(
			self::HOOK,
			static function () {
				if ( Connection::background_allowed() ) {
					self::poll();
				}
			}
		);
	}

	/**
	 * State right after issuing: null means no email was requested.
	 *
	 * @param array<string,mixed> $payload  Receipt body.
	 * @param mixed               $warnings Kasa warnings.
	 * @return string|null QUEUED | NOT_CONFIGURED.
	 */
	public static function on_issue_state( array $payload, $warnings ) {
		if ( empty( $payload['delivery']['email'] ) ) {
			return null;
		}
		foreach ( is_array( $warnings ) ? $warnings : array() as $w ) {
			if ( is_array( $w ) && self::NOT_CONFIGURED === ( isset( $w['code'] ) ? $w['code'] : '' ) && 'email' === ( isset( $w['details']['channel'] ) ? $w['details']['channel'] : 'email' ) ) {
				return 'NOT_CONFIGURED';
			}
		}
		return 'QUEUED';
	}

	/**
	 * Stores the state once after issuing (reading an issued receipt again does not duplicate it).
	 *
	 * @param object $row Receipt row.
	 * @return void
	 */
	public static function on_issue( $row ) {
		if ( $row->email_delivery ) {
			return;
		}
		$state = self::on_issue_state( Store::json( $row->payload ), Store::json( $row->warnings ) );
		if ( ! $state ) {
			return;
		}
		Store::update(
			'receipts',
			(int) $row->id,
			array(
				'email_delivery'            => $state,
				'email_delivery_checked_at' => Store::now(),
			)
		);
		Events::log(
			'QUEUED' === $state ? 'receipt.delivery_queued' : 'receipt.delivery_failed',
			'QUEUED' === $state ? array( 'channel' => 'email' ) : array(
				'channel' => 'email',
				'code'    => self::NOT_CONFIGURED,
			),
			(string) $row->receipt_id
		);
	}

	/**
	 * Outcome from the deliveries response: the last email delivery → SENT | FAILED | null (still in transit).
	 *
	 * @param array<string,mixed> $res Kasa response.
	 * @return array{state:string|null,email:array<string,mixed>|null}
	 */
	public static function parse( array $res ) {
		$email = null;
		foreach ( isset( $res['deliveries'] ) && is_array( $res['deliveries'] ) ? $res['deliveries'] : array() as $d ) {
			if ( is_array( $d ) && 'email' === ( isset( $d['channel'] ) ? $d['channel'] : '' ) ) {
				$email = $d;
			}
		}
		$status = $email && isset( $email['status'] ) ? (string) $email['status'] : '';
		$state  = 'sent' === $status ? 'SENT' : ( in_array( $status, array( 'failed', 'cancelled' ), true ) ? 'FAILED' : null );
		return array(
			'state' => $state,
			'email' => $email,
		);
	}

	/**
	 * Polling (every 120 s): QUEUED rows issued within the last day and last checked at least 2 min ago.
	 *
	 * @param int $limit Maximum number of rows.
	 * @return int Number of completed deliveries.
	 */
	public static function poll( $limit = 20 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email_delivery = %s AND issued_at > %s AND ( email_delivery_checked_at IS NULL OR email_delivery_checked_at < %s ) ORDER BY email_delivery_checked_at LIMIT %d', Store::t( 'receipts' ), 'QUEUED', Store::now( -self::WINDOW ), Store::now( -self::EVERY ), (int) $limit ) );
		$done = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$reg    = $row->register_id ? Store::get( 'registers', (int) $row->register_id ) : null;
			$key    = $reg && $reg->register_key_cipher ? Crypto::decrypt( (string) $reg->register_key_cipher ) : null;
			$client = null !== $key ? new Client( $key, null, 'register' ) : Connection::admin_client( false );
			try {
				$res = $client->get( '/v1/receipts/' . rawurlencode( (string) ( $row->kasa_receipt_id ? $row->kasa_receipt_id : $row->receipt_id ) ) . '/deliveries' );
			} catch ( KasaException $e ) {
				Store::update( 'receipts', (int) $row->id, array( 'email_delivery_checked_at' => Store::now() ) );
				continue;
			}
			$p      = self::parse( $res );
			$fields = array( 'email_delivery_checked_at' => Store::now() );
			if ( $p['state'] ) {
				$fields['email_delivery'] = $p['state'];
			}
			$moved = $wpdb->update(
				Store::t( 'receipts' ),
				$fields,
				array(
					'id'             => (int) $row->id,
					'email_delivery' => 'QUEUED',
				)
			);
			if ( ! $p['state'] || ! $moved ) {
				continue;
			}
			$email = (array) $p['email'];
			Events::log(
				'SENT' === $p['state'] ? 'receipt.delivered' : 'receipt.delivery_failed',
				'SENT' === $p['state'] ? array(
					'channel'  => 'email',
					'sentAt'   => isset( $email['sentAt'] ) ? $email['sentAt'] : null,
					'attempts' => isset( $email['attempts'] ) ? $email['attempts'] : null,
				) : array(
					'channel' => 'email',
					'code'    => 'DELIVERY_FAILED',
					'error'   => isset( $email['lastError'] ) ? mb_substr( (string) $email['lastError'], 0, 200 ) : null,
				),
				(string) $row->receipt_id
			);
			++$done;
		}
		return $done;
	}
}
