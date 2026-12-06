<?php
/**
 * Kasa error. Every error carries an action, which is the decision for the client: fix: correct the
 * request or the access (no automatic retry); retry: repeat with the same Idempotency-Key; wait: poll
 * the operation; reconcile: the result is unknown, do not repeat but read it; stop: stop. Network
 * failure and timeout mean action = retry.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Kasa;

defined( 'ABSPATH' ) || exit;

/**
 * Error response of Kasa or a network failure.
 */
class KasaException extends \Exception {

	/** Pauses between background task attempts in minutes. */
	const BACKOFF_MINUTES = array( 1, 2, 5, 15, 30, 60 );

	/** Automatic retry window in seconds (24 h). */
	const MAX_RETRY_WINDOW = 86400;

	/**
	 * HTTP status; 0 for a network failure.
	 *
	 * @var int
	 */
	public $status;

	/**
	 * Kasa error code (`VALIDATION_ERROR`, `CONNECT_CODE_INVALID`…).
	 *
	 * @var string
	 */
	public $error_code;

	/**
	 * Decision for the client: fix | retry | wait | reconcile | stop.
	 *
	 * @var string
	 */
	public $action;

	/**
	 * Response details.
	 *
	 * @var mixed
	 */
	public $details;

	/**
	 * Text for the merchant from Kasa: "what happened. what to do".
	 *
	 * @var string|null
	 */
	public $user_text;

	/**
	 * Operation ID if Kasa returned it (in the body or in technical).
	 *
	 * @var string|null
	 */
	public $operation_id;

	/**
	 * Kasa request ID (the x-correlation-id header or a body field), for support.
	 *
	 * @var string|null
	 */
	public $correlation_id;

	/**
	 * The retryable field of the response.
	 *
	 * @var bool
	 */
	public $retryable = false;

	/**
	 * Hint about repeating the command: { allowed: bool, reason?: string }.
	 *
	 * @var array<string,mixed>|null
	 */
	public $retry;

	/**
	 * Seconds to wait before repeating (Retry-After or details.retryAfterSeconds); null if not given.
	 *
	 * @var int|null
	 */
	public $retry_after;

	/**
	 * Key the request was sent with: admin | register | none. The classifier needs it: a 401 on the
	 * administrator key means lost access, not a reason to repeat.
	 *
	 * @var string
	 */
	public $key_role = 'none';

	/**
	 * Constructor.
	 *
	 * @param int         $status       HTTP status, 0 for a network failure.
	 * @param string      $error_code   Kasa code.
	 * @param string      $message      Technical message (not shown on screen).
	 * @param string|null $action       Action from the response; null to infer it from the status.
	 * @param mixed       $details      Details.
	 * @param string|null $user_text    Text for the merchant.
	 * @param string|null $operation_id Operation ID.
	 */
	public function __construct( $status, $error_code, $message, $action = null, $details = null, $user_text = null, $operation_id = null ) {
		parent::__construct( $message );
		$this->status       = (int) $status;
		$this->error_code   = (string) $error_code;
		$this->action       = in_array( $action, array( 'fix', 'retry', 'wait', 'reconcile', 'stop' ), true ) ? $action : self::infer_action( (int) $status );
		$this->details      = $details;
		$this->user_text    = $user_text;
		$this->operation_id = $operation_id;
	}

	/**
	 * Action by status, if Kasa did not send one.
	 *
	 * @param int  $status    HTTP status.
	 * @param bool $retryable The retryable field of the response.
	 * @return string
	 */
	public static function infer_action( $status, $retryable = false ) {
		if ( 202 === $status ) {
			return 'wait';
		}
		if ( $retryable || 0 === $status || 429 === $status || $status >= 500 ) {
			return 'retry';
		}
		if ( $status >= 400 ) {
			return 'fix';
		}
		return 'stop';
	}

	/**
	 * What the calling code should do: network | retry | reconcile | access_lost | fix | wait | stop.
	 *
	 * `SOURCE_NOT_ALLOWED` is never retried. Kasa rejects the public key of a site (`frp_`) with this code
	 * when the key is revoked (disconnection, reconnection from another site, automatic disconnection) and
	 * counts every repeat as a failed login: 10 in 10 minutes block the hosting IP for 30 minutes for all
	 * sites on it. Hence access_lost, without retries.
	 *
	 * @return string
	 */
	public function classify() {
		if ( 0 === $this->status ) {
			return 'network';
		}
		if ( 'SOURCE_NOT_ALLOWED' === $this->error_code ) {
			return 'access_lost';
		}
		if ( 401 === $this->status && 'admin' === $this->key_role ) {
			return 'access_lost';
		}
		if ( 'RECEIPT_ID_EXISTS' === $this->error_code || 1 === preg_match( '/OUTCOME_UNKNOWN|RECONCIL/', $this->error_code ) ) {
			return 'reconcile';
		}
		return $this->action;
	}

	/**
	 * Pause before attempt number $attempt (1, 2, 5, 15, 30, 60 minutes, then 60), in seconds.
	 *
	 * @param int $attempt Attempt number, from 1.
	 * @return int
	 */
	public static function backoff_seconds( $attempt ) {
		$i = max( 1, (int) $attempt ) - 1;
		$m = self::BACKOFF_MINUTES;
		return 60 * ( isset( $m[ $i ] ) ? $m[ $i ] : $m[ count( $m ) - 1 ] );
	}

	/**
	 * Pause before the next attempt: Retry-After if Kasa sent it, otherwise backoff.
	 *
	 * @param int $attempt Attempt number, from 1.
	 * @return int
	 */
	public function next_delay( $attempt ) {
		if ( null !== $this->retry_after && $this->retry_after > 0 ) {
			return (int) $this->retry_after;
		}
		return self::backoff_seconds( $attempt );
	}

	/**
	 * Seconds from the Retry-After header (a number or an HTTP date) or details.retryAfterSeconds.
	 *
	 * @param mixed    $header  Header value.
	 * @param mixed    $details The details field of the response.
	 * @param int|null $now     Current time (for tests).
	 * @return int|null
	 */
	public static function parse_retry_after( $header, $details, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( is_array( $header ) ) {
			$header = reset( $header );
		}
		if ( is_string( $header ) && '' !== trim( $header ) ) {
			$h = trim( $header );
			if ( ctype_digit( $h ) ) {
				return (int) $h;
			}
			$ts = strtotime( $h );
			if ( false !== $ts ) {
				return max( 0, $ts - $now );
			}
		}
		if ( is_array( $details ) && isset( $details['retryAfterSeconds'] ) && is_numeric( $details['retryAfterSeconds'] ) ) {
			return max( 0, (int) $details['retryAfterSeconds'] );
		}
		return null;
	}

	/**
	 * Text for the merchant: from Kasa, otherwise the translated text for the code (Admin\Messages).
	 *
	 * @return string
	 */
	public function merchant_message() {
		if ( is_string( $this->user_text ) && '' !== $this->user_text ) {
			return $this->user_text;
		}
		return \MasterKasa\Admin\Messages::for_exception( $this );
	}
}
