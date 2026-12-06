<?php
/**
 * Emails to the merchant: a queue (mail table), sent with wp_mail() from an Action Scheduler job,
 * deduplicated by key; the recipient is the owner's email from Kasa, otherwise admin_email.
 *
 * Failed sending is retried.
 * The subject has no \r\n.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Mail;

use MasterKasa\Connection;
use MasterKasa\Events;
use MasterKasa\Install\Options;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Email queue.
 */
final class Outbox {

	/** Sending job. */
	const HOOK = 'masterkasa_mail';

	/** Retry pauses, minutes; then FAILED. */
	const RETRY_MIN = array( 1, 5, 30, 120, 720 );

	/** Total attempts (the number of RETRY_MIN entries + 1). */
	const MAX_ATTEMPTS = 6;

	/**
	 * Job hook.
	 *
	 * @return void
	 */
	public static function init() {
		add_action(
			self::HOOK,
			static function () {
				self::send_due();
			}
		);
	}

	/**
	 * Recipient: the organization owner's email in Kasa, otherwise the site administrator's email.
	 *
	 * @return string
	 */
	public static function recipient() {
		$row = Connection::get();
		if ( $row && $row->owner_email && is_email( $row->owner_email ) ) {
			return (string) $row->owner_email;
		}
		return (string) get_option( 'admin_email' );
	}

	/**
	 * Whether the subject is fit for a header: no line breaks.
	 *
	 * @param string $subject Subject.
	 * @return bool
	 */
	public static function valid_subject( $subject ) {
		return '' !== trim( (string) $subject ) && ! preg_match( "/[\r\n]/", (string) $subject );
	}

	/**
	 * Queue an email (a repeat with the same key does nothing).
	 *
	 * @param string $kind    Kind.
	 * @param string $subject Subject.
	 * @param string $body    Text.
	 * @param string $dedupe  Deduplication key.
	 * @return bool Queued.
	 */
	public static function enqueue( $kind, $subject, $body, $dedupe ) {
		global $wpdb;
		if ( ! self::valid_subject( $subject ) ) {
			Events::log( 'mail.rejected', array( 'kind' => $kind ) );
			return false;
		}
		$to = self::recipient();
		if ( ! is_email( $to ) ) {
			return false;
		}
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE dedupe_key = %s', Store::t( 'mail' ), (string) $dedupe ) ) ) {
			return false;
		}
		$id = Store::insert(
			'mail',
			array(
				'recipient'       => $to,
				'subject'         => mb_substr( $subject, 0, 200 ),
				'body'            => mb_substr( (string) $body, 0, 20000 ),
				'kind'            => substr( (string) $kind, 0, 32 ),
				'dedupe_key'      => substr( (string) $dedupe, 0, 191 ),
				'status'          => 'PENDING',
				'next_attempt_at' => Store::now(),
			)
		);
		if ( $id && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array(), Options::AS_GROUP );
		}
		return (bool) $id;
	}

	/**
	 * Send the queued emails (Action Scheduler job).
	 *
	 * @return int Sent.
	 */
	public static function send_due() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s AND next_attempt_at <= %s ORDER BY id LIMIT 20', Store::t( 'mail' ), 'PENDING', Store::now() ) );
		$sent = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $m ) {
			if ( wp_mail( (string) $m->recipient, (string) $m->subject, (string) $m->body ) ) {
				Store::update(
					'mail',
					(int) $m->id,
					array(
						'status'  => 'SENT',
						'sent_at' => Store::now(),
					)
				);
				Events::log( 'mail.sent', array( 'kind' => (string) $m->kind ) );
				++$sent;
				continue;
			}
			$attempts = (int) $m->attempts + 1;
			$done     = $attempts >= self::MAX_ATTEMPTS;
			$pause    = isset( self::RETRY_MIN[ $attempts - 1 ] ) ? self::RETRY_MIN[ $attempts - 1 ] : 720;
			Store::update(
				'mail',
				(int) $m->id,
				array(
					'attempts'        => $attempts,
					'status'          => $done ? 'FAILED' : 'PENDING',
					'next_attempt_at' => $done ? null : Store::now( $pause * MINUTE_IN_SECONDS ),
					'last_error'      => 'wp_mail',
				)
			);
			if ( $done ) {
				Events::log( 'mail.failed', array( 'kind' => (string) $m->kind ) );
			}
		}
		return $sent;
	}
}
