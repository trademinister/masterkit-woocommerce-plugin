<?php
/**
 * State machine of a receipt row: sending, polling, errors, issuing.
 *
 * Rules:
 * - 402 BILLING_INSUFFICIENT_FUNDS → WAITING_FUNDS (the command was rolled back in Kasa, so a retry with
 *   the same id is safe), retried every 60 minutes for up to 30 days;
 * - Kasa stores a shift refusal (409 SHIFT_*) under the idempotency key, a retry would return the same
 *   refusal, and /operations/:id/retry answers RETRY_NOT_ALLOWED for SHIFT_* → FAILED with a text;
 * - wait without operationId is a retry (otherwise SUBMITTED forever), a 404 while polling respects
 *   the 24 h window;
 * - cashierName is fixed in the body on the first send (otherwise IDEMPOTENCY_CONFLICT when the signer
 *   changes);
 * - public-link is requested once (Kasa creates a new token on every call).
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

use MasterKasa\Admin\Messages;
use MasterKasa\Connection;
use MasterKasa\Crypto;
use MasterKasa\Install\Schema;
use MasterKasa\Jobs;
use MasterKasa\Kasa\Client;
use MasterKasa\Kasa\KasaException;

defined( 'ABSPATH' ) || exit;

/*
 * The plugin's own registers table: WordPress has no API for it. The name is a Schema constant passed with %i.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Processor.
 */
final class Processor {

	/** Codes after which Kasa allows /operations/:id/retry. */
	const OPERATION_RETRY_CODES = array( 'SIGNING_FAILED', 'CREDENTIAL_UNAVAILABLE', 'CREDENTIAL_FROZEN', 'CERTIFICATE_EXPIRED', 'CERTIFICATE_NOT_YET_VALID', 'SIGNING_POLICY_FROZEN', 'SIGNING_POLICY_MISSING', 'DPS_OPERATOR_ACCESS_DENIED' );

	/** Fast pauses of operation polling, seconds. */
	const POLL_DELAYS = array( 2, 3, 5, 10, 20, 30 );

	/** WAITING_FUNDS retry, seconds. */
	const FUNDS_RETRY = 3600;

	/** How long to wait for a top-up, seconds. */
	const FUNDS_WINDOW = 30 * DAY_IN_SECONDS;

	/** Pause when access is lost or the register key is not confirmed, seconds. */
	const PAUSE = 1800;

	/**
	 * Polling pause.
	 *
	 * @param int $attempts Attempt number.
	 * @return int
	 */
	public static function poll_delay( $attempts ) {
		$q = self::POLL_DELAYS;
		return $attempts <= count( $q ) ? $q[ max( 1, $attempts ) - 1 ] : KasaException::backoff_seconds( $attempts - count( $q ) );
	}

	/**
	 * Date $seconds from now.
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	private static function at( $seconds ) {
		return gmdate( 'Y-m-d H:i:s', time() + (int) $seconds );
	}

	/**
	 * Whether the row is older than the window.
	 *
	 * @param object $row    Row.
	 * @param int    $window Window, seconds.
	 * @return bool
	 */
	private static function expired( $row, $window = KasaException::MAX_RETRY_WINDOW ) {
		$created = strtotime( $row->created_at . ' UTC' );
		return false !== $created && time() - $created > $window;
	}

	/**
	 * Register of the row.
	 *
	 * @param object $row Row.
	 * @return object|null
	 */
	public static function register_of( $row ) {
		global $wpdb;
		if ( ! $row->register_id ) {
			return null;
		}
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table_name( $wpdb->prefix, 'registers' ), (int) $row->register_id ) );
		return is_object( $r ) ? $r : null;
	}

	/**
	 * Document id in Kasa.
	 *
	 * @param object $row Row.
	 * @return string
	 */
	private static function kasa_id( $row ) {
		return $row->kasa_receipt_id ? (string) $row->kasa_receipt_id : (string) $row->receipt_id;
	}

	/**
	 * One step for a row. Safe to call repeatedly.
	 *
	 * @param int $row_id Row.
	 * @return object|null
	 */
	public static function process( $row_id ) {
		$row = Repo::get( $row_id );
		if ( ! $row || ! in_array( $row->status, Repo::ACTIVE, true ) ) {
			return $row;
		}
		if ( ! Repo::claim( (int) $row->id ) ) {
			return $row;
		}
		try {
			$row = self::step( $row );
		} catch ( KasaException $e ) {
			$row = self::handle_error( Repo::get( (int) $row->id ), $e );
		} finally {
			Repo::release( (int) $row_id );
		}
		Queue::schedule( Repo::get( (int) $row_id ) );
		return Repo::get( (int) $row_id );
	}

	/**
	 * Step without error handling.
	 *
	 * @param object $row Row.
	 * @return object
	 * @throws KasaException Kasa error.
	 */
	private static function step( $row ) {
		$c = Connection::get();
		if ( ! Connection::is_connected() || ( $c && in_array( $c->setup_status, array( 'ACCESS_LOST', 'SITE_URL_CHANGED' ), true ) ) || ! Connection::background_allowed() ) {
			// No access or the address changed: Kasa is not called, the row waits for the merchant's decision.
			Repo::update( (int) $row->id, array( 'next_attempt_at' => self::at( self::PAUSE ) ) );
			return Repo::get( (int) $row->id );
		}
		$register = self::register_of( $row );
		if ( ! $register || ! $register->registrar_id ) {
			return Repo::transition(
				$row,
				array(
					'status'          => 'FAILED',
					'last_error'      => (string) Messages::text( 'NO_REGISTER' ),
					'last_error_code' => 'NO_REGISTER',
					'next_attempt_at' => null,
				),
				'receipt.failed',
				array( 'code' => 'NO_REGISTER' )
			);
		}
		$key = Crypto::decrypt( $register->register_key_cipher );
		if ( null === $key ) {
			// The register key is not issued yet (it waits for confirmation on the Kasa page or for reconnection).
			if ( ! (int) $register->key_confirm_required ) {
				Jobs::schedule_setup( 0 );
			}
			Repo::update(
				(int) $row->id,
				array(
					'last_error'      => (string) Messages::text( 'REGISTER_KEY_PENDING' ),
					'last_error_code' => 'REGISTER_KEY_PENDING',
					'next_attempt_at' => self::at( self::PAUSE ),
				)
			);
			return Repo::get( (int) $row->id );
		}
		$client = new Client( $key, null, 'register' );
		if ( in_array( $row->status, array( 'PENDING', 'WAITING_SHIFT', 'WAITING_FUNDS' ), true ) ) {
			return self::send_new( $client, $row, $register );
		}
		return self::poll( $client, $row );
	}

	/**
	 * Sending. The body comes from the row, the same as on the first send.
	 *
	 * @param Client $client   Client with the register key.
	 * @param object $row      Row.
	 * @param object $register Register.
	 * @return object
	 * @throws KasaException Kasa error.
	 */
	private static function send_new( Client $client, $row, $register ) {
		$payload = Repo::payload( $row );
		// A test register is local: the result is immediate, so sync. A fiscal one is async.
		$mode   = 'LOCAL' === $register->environment ? 'sync' : ( isset( $payload['mode'] ) ? (string) $payload['mode'] : 'async' );
		$frozen = self::freeze_cashier( $payload, $register );
		if ( $frozen !== $payload ) {
			$payload = $frozen;
			Repo::update( (int) $row->id, array( 'payload' => wp_json_encode( $payload ) ) );
		}
		$cashier = (string) $payload['cashierName'];
		unset( $payload['cashierName'], $payload['fx'] ); // The fx key is the NBU rate of an order in a foreign currency, for the plugin only.
		if ( 'SALE' === $row->type ) {
			$body = array_merge(
				$payload,
				array(
					'mode'        => $mode,
					'id'          => (string) $row->receipt_id,
					'registrarId' => (string) $register->registrar_id,
				)
			);
			if ( '' !== $cashier ) {
				$body['cashierName'] = $cashier;
			}
			$res = $client->post(
				'/v1/receipts',
				array(
					'body'            => $body,
					'idempotency_key' => (string) $row->receipt_id,
					'timeout'         => 60,
				)
			);
		} else {
			$sale = $row->sale_receipt_id ? Repo::by_receipt_id( (string) $row->sale_receipt_id ) : null;
			if ( ! $sale ) {
				throw new KasaException( 409, 'SALE_RECEIPT_MISSING', 'sale receipt missing', 'fix' );
			}
			// The Kasa ReturnSchema has no cashierName: the cashier of a return is not sent.
			$res = $client->post(
				'/v1/receipts/' . rawurlencode( self::kasa_id( $sale ) ) . '/return',
				array(
					'body'            => array_merge( $payload, array( 'mode' => $mode ) ),
					'idempotency_key' => (string) $row->receipt_id,
					'timeout'         => 60,
				)
			);
		}
		if ( ! empty( $res['accepted'] ) ) {
			return self::accepted( $row, isset( $res['operationId'] ) ? (string) $res['operationId'] : null, isset( $res['pollAfterMs'] ) ? (int) $res['pollAfterMs'] : 1000 );
		}
		return self::mark_issued( $client, $row, isset( $res['result'] ) && is_array( $res['result'] ) ? $res['result'] : $res );
	}

	/**
	 * The cashier is fixed in the body on the first send and not recomputed afterwards: Kasa checks the body hash
	 * under the idempotency key (IDEMPOTENCY_CONFLICT when the signer changes between attempts).
	 *
	 * @param array<string,mixed> $payload  Body.
	 * @param object              $register Register.
	 * @return array<string,mixed>
	 */
	public static function freeze_cashier( array $payload, $register ) {
		if ( ! array_key_exists( 'cashierName', $payload ) ) {
			$payload['cashierName'] = (string) mb_substr( trim( (string) $register->cashier_name ), 0, 128 );
		}
		return $payload;
	}

	/**
	 * Kasa accepted the command (202).
	 *
	 * @param object      $row          Row.
	 * @param string|null $operation_id Operation.
	 * @param int         $poll_ms      Pause before polling.
	 * @return object
	 */
	private static function accepted( $row, $operation_id, $poll_ms ) {
		return Repo::transition(
			$row,
			array(
				'status'          => 'SUBMITTED',
				'operation_id'    => $operation_id,
				'attempts'        => (int) $row->attempts + 1,
				'last_action'     => 'wait',
				'next_attempt_at' => self::at( max( 1, (int) ceil( $poll_ms / 1000 ) ) ),
			),
			'receipt.submitted'
		);
	}

	/**
	 * Polling.
	 *
	 * @param Client $client Client.
	 * @param object $row    Row.
	 * @return object
	 * @throws KasaException Kasa error.
	 */
	private static function poll( Client $client, $row ) {
		if ( $row->operation_id && 'SUBMITTED' === $row->status ) {
			return self::poll_operation( $client, $row );
		}
		if ( ! $row->kasa_receipt_id && 'RETURN' === $row->type ) {
			if ( ! $row->operation_id ) {
				return Repo::transition(
					$row,
					array(
						'status'          => 'PENDING',
						'next_attempt_at' => self::at( 0 ),
					),
					'receipt.retry'
				);
			}
			return self::poll_operation( $client, $row );
		}
		try {
			$doc    = $client->get( '/v1/receipts/' . rawurlencode( self::kasa_id( $row ) ) );
			$status = isset( $doc['status'] ) ? (string) $doc['status'] : ( isset( $doc['deliveryStatus'] ) ? (string) $doc['deliveryStatus'] : '' );
			if ( in_array( $status, array( 'registered', 'local', 'pending_dps' ), true ) ) {
				return self::mark_issued( $client, $row, $doc );
			}
			if ( 'rejected' === $status ) {
				return Repo::transition(
					$row,
					array(
						'status'          => 'FAILED',
						'last_error'      => 'ДПС відхилила чек',
						'last_error_code' => 'DPS_REJECTED',
						'next_attempt_at' => null,
					),
					'receipt.failed',
					array( 'code' => 'DPS_REJECTED' )
				);
			}
			return self::wait_more( $row, KasaException::backoff_seconds( (int) $row->attempts + 1 ), $status );
		} catch ( KasaException $e ) {
			if ( 404 !== $e->status ) {
				throw $e;
			}
			if ( 'RECONCILE' === $row->status && (int) $row->attempts >= 2 ) {
				// Kasa did not find the document twice, with an interval: the command was not accepted.
				return Repo::transition(
					$row,
					array(
						'status'          => 'PENDING',
						'next_attempt_at' => self::at( 0 ),
					),
					'receipt.retry',
					array( 'reason' => 'not_found' )
				);
			}
			if ( self::expired( $row ) ) {
				return Repo::transition(
					$row,
					array(
						'status'          => 'RECONCILE',
						'last_error_code' => 'EXHAUSTED',
						'next_attempt_at' => null,
					),
					'receipt.reconcile',
					array( 'code' => 'EXHAUSTED' )
				);
			}
			return Repo::transition(
				$row,
				array(
					'attempts'        => (int) $row->attempts + 1,
					'next_attempt_at' => self::at( 300 ),
				),
				'receipt.reconcile',
				array( 'code' => 'NOT_FOUND' )
			);
		}
	}

	/**
	 * Not ready yet: the next attempt, or RECONCILE EXHAUSTED after the window.
	 *
	 * @param object $row    Row.
	 * @param int    $delay  Pause.
	 * @param string $status Kasa status.
	 * @return object
	 */
	private static function wait_more( $row, $delay, $status ) {
		$attempts = (int) $row->attempts + 1;
		if ( self::expired( $row ) ) {
			return Repo::transition(
				$row,
				array(
					'status'          => 'RECONCILE',
					'attempts'        => $attempts,
					'last_error_code' => 'EXHAUSTED',
					'next_attempt_at' => null,
				),
				'receipt.submitted',
				array( 'status' => $status )
			);
		}
		return Repo::transition(
			$row,
			array(
				'attempts'        => $attempts,
				'next_attempt_at' => self::at( $delay ),
			),
			'receipt.submitted',
			array( 'status' => $status )
		);
	}

	/**
	 * Operation polling.
	 *
	 * @param Client $client Client.
	 * @param object $row    Row.
	 * @return object
	 * @throws KasaException Kasa error.
	 */
	private static function poll_operation( Client $client, $row ) {
		$op     = $client->get( '/v1/operations/' . rawurlencode( (string) $row->operation_id ) );
		$status = isset( $op['status'] ) ? (string) $op['status'] : '';
		if ( 'succeeded' === $status ) {
			return self::mark_issued( $client, $row, isset( $op['result'] ) && is_array( $op['result'] ) ? $op['result'] : array() );
		}
		if ( in_array( $status, array( 'failed', 'cancelled', 'needs_attention' ), true ) ) {
			$error = isset( $op['error'] ) && is_array( $op['error'] ) ? $op['error'] : array();
			$code  = isset( $error['code'] ) ? (string) $error['code'] : 'COMMAND_FAILED';
			if ( 'needs_attention' === $status ) {
				return Repo::transition(
					$row,
					array(
						'status'          => 'RECONCILE',
						'last_error'      => isset( $error['message'] ) ? (string) $error['message'] : null,
						'last_error_code' => $code,
						'last_action'     => 'reconcile',
						'next_attempt_at' => self::at( 300 ),
					),
					'receipt.reconcile',
					array( 'code' => $code )
				);
			}
			// An asynchronous shift refusal is handled the same way as a synchronous one.
			$text = self::is_shift( 409, $code ) ? (string) Messages::text( 'SHIFT_FAILED' ) : self::user_text( $error );
			return Repo::transition(
				$row,
				array(
					'status'          => 'FAILED',
					'last_error'      => mb_substr( $text, 0, 2000 ),
					'last_error_code' => $code,
					'last_action'     => 'fix',
					'error_details'   => isset( $error['details'] ) ? wp_json_encode( $error['details'] ) : null,
					'next_attempt_at' => null,
				),
				'receipt.failed',
				array( 'code' => $code )
			);
		}
		return self::wait_more( $row, self::poll_delay( (int) $row->attempts + 1 ), $status );
	}

	/**
	 * Text of an operation refusal: user.message + whatToDo, otherwise message.
	 *
	 * @param array<string,mixed> $error Operation error.
	 * @return string
	 */
	private static function user_text( array $error ) {
		if ( isset( $error['user']['message'] ) && is_string( $error['user']['message'] ) && '' !== $error['user']['message'] ) {
			return $error['user']['message'] . ( ! empty( $error['user']['whatToDo'] ) ? ' ' . $error['user']['whatToDo'] : '' );
		}
		return isset( $error['message'] ) && is_string( $error['message'] ) ? $error['message'] : 'Kasa відхилила чек';
	}

	/**
	 * Whether it is a shift refusal.
	 *
	 * @param int    $status HTTP.
	 * @param string $code   Code.
	 * @return bool
	 */
	private static function is_shift( $status, $code ) {
		return 409 === (int) $status && false !== strpos( (string) $code, 'SHIFT' );
	}

	/**
	 * Decision on an error without writing: transition fields, event, whether the register key must be wiped.
	 *
	 * @param object        $row Row (status, attempts, created_at, operation_id).
	 * @param KasaException $e   Error.
	 * @return array{fields:array<string,mixed>,event:string,payload:array<string,mixed>,wipe_key:bool}
	 */
	public static function error_fields( $row, KasaException $e ) {
		$kind     = $e->classify();
		$code     = 'network' === $kind ? 'NETWORK' : $e->error_code;
		$message  = mb_substr( $e->merchant_message(), 0, 2000 );
		$attempts = (int) $row->attempts + 1;
		$expired  = self::expired( $row );
		$details  = null === $e->details ? null : wp_json_encode( $e->details );
		$out      = static function ( array $fields, $event, array $payload = array(), $wipe = false ) {
			return array(
				'fields'   => $fields,
				'event'    => $event,
				'payload'  => $payload,
				'wipe_key' => $wipe,
			);
		};

		if ( 'access_lost' === $kind ) {
			// The register key was revoked (reconnection from another place): wipe it and issue a new one.
			return $out(
				array(
					'attempts'        => $attempts,
					'last_error'      => $message,
					'last_error_code' => $code,
					'next_attempt_at' => self::at( 300 ),
				),
				'receipt.retry',
				array( 'code' => $code ),
				true
			);
		}
		if ( 402 === $e->status || 'BILLING_INSUFFICIENT_FUNDS' === $e->error_code ) {
			if ( self::expired( $row, self::FUNDS_WINDOW ) ) {
				return $out(
					array(
						'status'          => 'FAILED',
						'attempts'        => $attempts,
						'last_error'      => $message,
						'last_error_code' => 'EXHAUSTED',
						'next_attempt_at' => null,
					),
					'receipt.failed',
					array( 'code' => 'EXHAUSTED' )
				);
			}
			$d = is_array( $e->details ) ? $e->details : array();
			return $out(
				array(
					'status'          => 'WAITING_FUNDS',
					'attempts'        => $attempts,
					'last_error'      => $message,
					'last_error_code' => $e->error_code,
					'last_action'     => 'stop',
					'error_details'   => $details,
					'next_attempt_at' => self::at( self::FUNDS_RETRY ),
				),
				'receipt.waiting_funds',
				array(
					'available' => isset( $d['available'] ) ? (string) $d['available'] : null,
					'required'  => isset( $d['required'] ) ? (string) $d['required'] : null,
				)
			);
		}
		if ( self::is_shift( $e->status, $e->error_code ) ) {
			return $out(
				array(
					'status'          => 'FAILED',
					'attempts'        => $attempts,
					'last_error'      => (string) Messages::text( 'SHIFT_FAILED' ),
					'last_error_code' => $code,
					'last_action'     => 'stop',
					'operation_id'    => $e->operation_id ? $e->operation_id : $row->operation_id,
					'next_attempt_at' => null,
				),
				'receipt.failed',
				array( 'code' => $code )
			);
		}
		if ( 'wait' === $kind && ! $e->operation_id ) {
			$kind = 'retry'; // Without operationId there is nothing to poll.
		}
		if ( in_array( $kind, array( 'retry', 'network' ), true ) && ! $expired ) {
			return $out(
				array(
					'status'          => 'PENDING',
					'attempts'        => $attempts,
					'last_error'      => $message,
					'last_error_code' => $code,
					'last_action'     => $kind,
					'next_attempt_at' => self::at( $e->next_delay( $attempts ) ),
				),
				'receipt.retry',
				array(
					'code'     => $code,
					'attempts' => $attempts,
				)
			);
		}
		if ( 'wait' === $kind ) {
			return $out(
				array(
					'status'          => 'SUBMITTED',
					'operation_id'    => $e->operation_id,
					'attempts'        => $attempts,
					'last_action'     => 'wait',
					'next_attempt_at' => self::at( 5 ),
				),
				'receipt.submitted'
			);
		}
		if ( 'reconcile' === $kind ) {
			return $out(
				array(
					'status'          => 'RECONCILE',
					'attempts'        => $attempts,
					'last_error'      => $message,
					'last_error_code' => $code,
					'last_action'     => 'reconcile',
					'next_attempt_at' => self::at( 300 ),
				),
				'receipt.reconcile',
				array( 'code' => $code )
			);
		}
		$retried = in_array( $kind, array( 'retry', 'network' ), true );
		return $out(
			array(
				'status'          => 'FAILED',
				'attempts'        => $attempts,
				'last_error'      => $message,
				'last_error_code' => $expired && $retried ? 'EXHAUSTED' : $code,
				'last_action'     => $retried ? 'retry' : $kind,
				'error_details'   => $details,
				'operation_id'    => $e->operation_id ? $e->operation_id : $row->operation_id,
				'next_attempt_at' => null,
			),
			'receipt.failed',
			array( 'code' => $code )
		);
	}

	/**
	 * Error: the transition and, if the register key was revoked, its wiping and reissue.
	 *
	 * @param object        $row Row.
	 * @param KasaException $e   Error.
	 * @return object
	 */
	public static function handle_error( $row, KasaException $e ) {
		$d = self::error_fields( $row, $e );
		if ( $row->register_id && \MasterKasa\Keys\Verification::is_refusal( $e->error_code ) ) {
			// DepositSign refused to sign (DS_*): the key is marked, which shows the "DepositSign token is invalid" banner.
			$reg = \MasterKasa\Store::get( 'registers', (int) $row->register_id );
			if ( $reg && $reg->credential_ref ) {
				\MasterKasa\Keys\Credentials::mark_sign_error( (string) $reg->credential_ref, (string) $e->error_code );
			}
		}
		if ( $d['wipe_key'] && $row->register_id ) {
			global $wpdb;
			$wpdb->update( Schema::table_name( $wpdb->prefix, 'registers' ), array( 'register_key_cipher' => null ), array( 'id' => (int) $row->register_id ) );
			Jobs::schedule_setup( 0 );
		}
		return Repo::transition( $row, $d['fields'], $d['event'], $d['payload'] );
	}

	/**
	 * Receipt issued and enriched.
	 *
	 * @param Client              $client Client.
	 * @param object              $row    Row.
	 * @param array<string,mixed> $result Kasa result.
	 * @return object
	 */
	private static function mark_issued( Client $client, $row, array $result ) {
		$kasa_id = ! empty( $result['receiptId'] ) ? (string) $result['receiptId'] : ( $row->kasa_receipt_id ? (string) $row->kasa_receipt_id : ( 'SALE' === $row->type ? (string) $row->receipt_id : null ) );
		$issued  = ! empty( $result['issuedAt'] ) ? strtotime( (string) $result['issuedAt'] ) : false;
		$scalar  = static function ( $k ) use ( $result ) {
			return isset( $result[ $k ] ) && is_scalar( $result[ $k ] ) ? (string) $result[ $k ] : null;
		};
		$fields  = array(
			'status'             => 'ISSUED',
			'kasa_receipt_id'    => $kasa_id,
			'fiscal_number'      => $scalar( 'fiscalNumber' ),
			'local_number'       => $scalar( 'localNumber' ),
			'fiscalization_mode' => $scalar( 'fiscalizationMode' ),
			'delivery_status'    => $scalar( 'deliveryStatus' ),
			'issued_at'          => gmdate( 'Y-m-d H:i:s', $issued ? $issued : time() ),
			'warnings'           => isset( $result['warnings'] ) ? wp_json_encode( $result['warnings'] ) : null,
			'last_error'         => null,
			'last_error_code'    => null,
			'last_action'        => null,
			'error_details'      => null,
			'next_attempt_at'    => null,
		);
		if ( $kasa_id ) {
			$fields = array_merge( $fields, self::enrich( $client, $row, $kasa_id ) );
		}
		$row = Repo::transition(
			$row,
			$fields,
			'receipt.issued',
			array(
				'fiscalNumber' => $fields['fiscal_number'],
				'mode'         => $fields['fiscalization_mode'],
			)
		);
		if ( (int) $row->order_id > 0 ) {
			Delivery::on_issue( $row );
			Links::on_issued( $row );
		}
		/**
		 * Receipt issued (of an order or a test one). The Billing module updates the balance after a fiscal receipt.
		 *
		 * @since 0.8.0
		 * @param object $row Receipt row.
		 */
		do_action( 'masterkasa_receipt_issued', $row );
		return $row;
	}

	/**
	 * Document, public link (once) and tape. No step affects issuing.
	 *
	 * @param Client $client  Client.
	 * @param object $row     Row.
	 * @param string $kasa_id Document id.
	 * @return array<string,mixed>
	 */
	private static function enrich( Client $client, $row, $kasa_id ) {
		$out   = array();
		$links = json_decode( (string) $row->links, true );
		$links = is_array( $links ) ? $links : array();
		try {
			$doc = $client->get( '/v1/receipts/' . rawurlencode( $kasa_id ) );
			if ( ! empty( $doc['links']['dpsCheck'] ) ) {
				$links['dpsCheck'] = (string) $doc['links']['dpsCheck'];
			}
			if ( ! empty( $doc['fiscalNumber'] ) && is_scalar( $doc['fiscalNumber'] ) ) {
				$out['fiscal_number'] = (string) $doc['fiscalNumber'];
			}
		} catch ( KasaException $e ) {
			unset( $e );
		}
		if ( empty( $links['public'] ) ) {
			try {
				$pub = $client->post( '/v1/receipts/' . rawurlencode( $kasa_id ) . '/public-link', array( 'idempotency_key' => 'public-link:' . $kasa_id ) );
				if ( ! empty( $pub['url'] ) ) {
					$url             = (string) $pub['url'];
					$links['public'] = 0 === strpos( $url, '/' ) ? Client::base_url() . $url : $url;
				}
			} catch ( KasaException $e ) {
				unset( $e );
			}
		}
		$out['links'] = wp_json_encode( $links );
		try {
			$out['tape_text'] = mb_substr( $client->text( '/v1/receipts/' . rawurlencode( $kasa_id ) . '/text', array( 'width' => 42 ) ), 0, 60000 );
		} catch ( KasaException $e ) {
			unset( $e );
		}
		return $out;
	}

	/**
	 * "Retry": an operation with a signing refusal goes through /operations/:id/retry; otherwise a resend with the
	 * same body.
	 *
	 * @param int $row_id Row.
	 * @return object|null
	 * @throws KasaException Kasa refused to retry the operation.
	 */
	public static function retry( $row_id ) {
		$row = Repo::get( $row_id );
		if ( ! $row ) {
			return null;
		}
		if ( 'FAILED' === $row->status && $row->operation_id && in_array( (string) $row->last_error_code, self::OPERATION_RETRY_CODES, true ) ) {
			return self::retry_operation( $row );
		}
		if ( ! in_array( $row->status, array( 'FAILED', 'RECONCILE', 'WAITING_FUNDS' ), true ) || '' === (string) $row->payload ) {
			return $row;
		}
		Repo::transition(
			$row,
			array(
				'status'          => 'PENDING',
				'attempts'        => 0,
				'last_error'      => null,
				'last_error_code' => null,
				'error_details'   => null,
				'next_attempt_at' => self::at( 0 ),
			),
			'receipt.retry',
			array( 'reason' => 'manual' )
		);
		return self::process( (int) $row->id );
	}

	/**
	 * Operation retry after a key replacement. No automatic retry.
	 *
	 * @param object $row Row.
	 * @return object
	 * @throws KasaException The retry is not useful or not allowed.
	 */
	private static function retry_operation( $row ) {
		$register = self::register_of( $row );
		$key      = $register ? Crypto::decrypt( $register->register_key_cipher ) : null;
		if ( null === $key ) {
			throw new KasaException( 409, 'REGISTER_KEY_PENDING', 'register key missing', 'fix' );
		}
		$client = new Client( $key, null, 'register' );
		try {
			$res = $client->post(
				'/v1/operations/' . rawurlencode( (string) $row->operation_id ) . '/retry',
				array(
					'body'            => array( 'mode' => 'LOCAL' === $register->environment ? 'sync' : 'async' ),
					'idempotency_key' => 'retry:' . $row->operation_id . ':' . (int) round( microtime( true ) * 1000 ),
					'timeout'         => 60,
				)
			);
		} catch ( KasaException $e ) {
			if ( in_array( $e->error_code, array( 'RETRY_NOT_USEFUL', 'RETRY_NOT_ALLOWED' ), true ) ) {
				\MasterKasa\Events::log( 'receipt.retry_refused', array( 'code' => $e->error_code ), (string) $row->receipt_id );
				throw $e;
			}
			return self::handle_error( $row, $e );
		}
		\MasterKasa\Events::log(
			'receipt.operation_retried',
			array(
				'operationId'  => (string) $row->operation_id,
				'previousCode' => (string) $row->last_error_code,
			),
			(string) $row->receipt_id
		);
		if ( ! empty( $res['accepted'] ) ) {
			return self::accepted( $row, isset( $res['operationId'] ) ? (string) $res['operationId'] : (string) $row->operation_id, isset( $res['pollAfterMs'] ) ? (int) $res['pollAfterMs'] : 1000 );
		}
		return self::mark_issued( $client, $row, isset( $res['result'] ) && is_array( $res['result'] ) ? $res['result'] : $res );
	}
}
