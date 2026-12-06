<?php
/**
 * Access for sole proprietor bookkeeping: a token with the auditor role (read-only receipts and registers) for the MasterKit bookkeeping service.
 * The site has no provider key: the principal is created with the administrator key (POST /v1/principals, MFA + KEP
 * create_principal), reissue is issue_api_key + revoke_api_key, revocation is revoke_principal.
 *
 * The token is shown once: after returning from the Kasa page it stays
 * in a user transient for 120 s
 * and is deleted when shown.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Reader;

use MasterKasa\Connection;
use MasterKasa\Events;
use MasterKasa\Jobs;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Kep\Confirm;
use MasterKasa\Mail\Outbox;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Bookkeeper token.
 */
final class Access {

	/** Principal name. */
	const NAME = 'MasterKit облік ФОП (читання)';
	/** Key label. */
	const LABEL = 'smb';
	/** Scopes. */
	const SCOPES = array( 'receipts:read', 'registrars:read' );
	/** Reason for revocation. */
	const REASON = 'Відкликано мерчантом у MasterKasa';
	/** Prefix of the token transient. */
	const TOKEN_PREFIX = 'masterkasa_reader_token_';
	/** Token lifetime in the transient, s. */
	const TOKEN_TTL = 120;

	/**
	 * Token validity, days: filter masterkasa_reader_key_days, 1…3650, otherwise 365.
	 *
	 * @return int
	 */
	public static function days() {
		/**
		 * Validity of the bookkeeper token, days.
		 *
		 * @since 0.6.0
		 * @param int $days Days.
		 */
		$d = absint( apply_filters( 'masterkasa_reader_key_days', 365 ) );
		return $d >= 1 && $d <= 3650 ? $d : 365;
	}

	/**
	 * How many days ahead to remind: filter masterkasa_reader_remind_days, 1…365, otherwise 30.
	 *
	 * @return int
	 */
	public static function remind_days() {
		/**
		 * How many days ahead to remind about the expiry of the bookkeeper token.
		 *
		 * @since 0.6.0
		 * @param int $days Days.
		 */
		$d = absint( apply_filters( 'masterkasa_reader_remind_days', 30 ) );
		return $d >= 1 && $d <= 365 ? $d : 30;
	}

	/**
	 * Body of POST /v1/principals (also the params of the create_principal challenge).
	 *
	 * @return array<string,mixed>
	 */
	public static function request() {
		return array(
			'role'          => 'auditor',
			'name'          => self::NAME,
			'scopes'        => self::SCOPES,
			'expiresInDays' => self::days(),
			'label'         => self::LABEL,
		);
	}

	/**
	 * View for the screen.
	 *
	 * @param object|null $row Connection.
	 * @param int|null    $now Time.
	 * @return array{ready:bool,issuedAt:string|null,expiresAt:string|null,state:string,days:int|null}
	 */
	public static function view( $row, $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$ready = $row && $row->tenant_id && 'READY' === $row->setup_status;
		if ( ! $row || ! $row->reader_key_id ) {
			return array(
				'ready'     => (bool) $ready,
				'issuedAt'  => null,
				'expiresAt' => null,
				'state'     => 'none',
				'days'      => null,
			);
		}
		$exp  = Store::ts( $row->reader_key_expires_at );
		$days = $exp ? (int) ceil( ( $exp - $now ) / DAY_IN_SECONDS ) : null;
		if ( $exp && $exp <= $now ) {
			$state = 'expired';
		} elseif ( null !== $days && $days <= self::remind_days() ) {
			$state = 'expiring';
		} else {
			$state = 'active';
		}
		return array(
			'ready'     => (bool) $ready,
			'issuedAt'  => $row->reader_key_issued_at,
			'expiresAt' => $row->reader_key_expires_at,
			'state'     => $state,
			'days'      => $days,
		);
	}

	/**
	 * Whether the connection is ready; otherwise READER_NOT_READY.
	 *
	 * @return object
	 * @throws KasaException The store is not connected.
	 */
	private static function ready() {
		$row = Connection::get();
		if ( ! $row || ! $row->tenant_id || 'READY' !== $row->setup_status ) {
			throw new KasaException( 409, 'READER_NOT_READY', 'not connected', 'fix' );
		}
		return $row;
	}

	/**
	 * Generate token: the create_principal challenge (after pinning, on the Kasa page).
	 *
	 * @param int $user_id User.
	 * @return array{url?:string,message?:string}
	 * @throws KasaException Kasa refused or an issue is already running.
	 */
	public static function start_issue( $user_id ) {
		self::ready();
		$params = self::request();
		$start  = Confirm::start( $user_id, 'create_principal', $params, 'reader_issue' );
		return ! empty( $start['now'] ) ? self::issue( $params, null ) : $start;
	}

	/**
	 * Create the principal and its key; the token goes to a user transient for 120 s.
	 *
	 * @param array<string,mixed>       $params Body.
	 * @param array<string,string>|null $kep    { challengeId } or null.
	 * @param array<string,mixed>       $extra  Not used.
	 * @return array{message:string,tab:string}
	 * @throws KasaException Kasa refused.
	 */
	public static function issue( array $params, $kep, array $extra = array() ) {
		unset( $extra );
		self::ready();
		if ( ! Jobs::lock( 'reader', 60 ) ) {
			throw new KasaException( 409, 'READER_BUSY', 'reader key is being issued', 'wait' );
		}
		try {
			$body = $params;
			if ( $kep ) {
				$body['kep'] = $kep;
			}
			$res = Connection::admin_client()->post( '/v1/principals', array( 'body' => $body ) );
			self::store_key( $res, isset( $res['principalId'] ) ? (string) $res['principalId'] : '' );
		} finally {
			Jobs::unlock( 'reader' );
		}
		return array(
			'message' => __( 'The token is ready. Copy it now — it is shown only once.', 'masterkasa' ),
			'tab'     => 'settings',
		);
	}

	/**
	 * Store the key metadata and put the token into a user transient.
	 *
	 * @param array<string,mixed> $res       Kasa response.
	 * @param string              $principal Principal.
	 * @return void
	 * @throws KasaException No token in the response.
	 */
	private static function store_key( array $res, $principal ) {
		if ( empty( $res['apiKey'] ) || empty( $res['keyId'] ) ) {
			throw new KasaException( 502, 'CONNECT_RESPONSE_INVALID', 'no reader key', 'retry' );
		}
		$expires = Store::dt( isset( $res['expiresAt'] ) ? $res['expiresAt'] : null );
		Connection::update(
			array(
				'reader_key_id'         => (string) $res['keyId'],
				'reader_principal_id'   => '' !== $principal ? $principal : null,
				'reader_key_issued_at'  => Store::now(),
				'reader_key_expires_at' => $expires ? $expires : Store::now( self::days() * DAY_IN_SECONDS ),
			)
		);
		set_transient(
			self::TOKEN_PREFIX . get_current_user_id(),
			array(
				'token'     => (string) $res['apiKey'],
				'expiresAt' => $expires,
			),
			self::TOKEN_TTL
		);
		Events::log(
			'reader_key.issued',
			array(
				'keyId'     => (string) $res['keyId'],
				'expiresAt' => $expires,
				'by'        => get_current_user_id(),
			)
		);
	}

	/**
	 * Token for a single display (deleted when read).
	 *
	 * @param int $user_id User.
	 * @return array{token:string,expiresAt:string|null}|null
	 */
	public static function take_token( $user_id ) {
		$t = get_transient( self::TOKEN_PREFIX . (int) $user_id );
		delete_transient( self::TOKEN_PREFIX . (int) $user_id );
		return is_array( $t ) && ! empty( $t['token'] ) ? $t : null;
	}

	/**
	 * Generate again: a new key for the same principal (issue_api_key), then revocation of the old one.
	 *
	 * @param int $user_id User.
	 * @return array{url?:string,message?:string,next?:string}
	 * @throws KasaException Kasa refused.
	 */
	public static function start_regenerate( $user_id ) {
		$row = self::ready();
		if ( ! $row->reader_principal_id ) {
			return self::start_issue( $user_id );
		}
		$params = array(
			'principalId'   => (string) $row->reader_principal_id,
			'label'         => self::LABEL,
			'expiresInDays' => self::days(),
		);
		$extra  = array( 'oldKeyId' => (string) $row->reader_key_id );
		$start  = Confirm::start( $user_id, 'issue_api_key', $params, 'reader_rotate_issue', null, $extra );
		return ! empty( $start['now'] ) ? self::rotate_issue( $params, null, $extra ) : $start;
	}

	/**
	 * Issue a new key; then revoke the old one (a second confirmation).
	 *
	 * @param array<string,mixed>       $params { principalId, label, expiresInDays }.
	 * @param array<string,string>|null $kep    { challengeId } or null.
	 * @param array<string,mixed>       $extra  { oldKeyId }.
	 * @return array{message:string,tab:string,next?:string}
	 * @throws KasaException Kasa refused.
	 */
	public static function rotate_issue( array $params, $kep, array $extra = array() ) {
		$body = array(
			'label'         => (string) $params['label'],
			'expiresInDays' => (int) $params['expiresInDays'],
		);
		if ( $kep ) {
			$body['kep'] = $kep;
		}
		$res = Connection::admin_client()->post( '/v1/principals/' . rawurlencode( (string) $params['principalId'] ) . '/keys', array( 'body' => $body ) );
		self::store_key( $res, (string) $params['principalId'] );
		$old = isset( $extra['oldKeyId'] ) ? (string) $extra['oldKeyId'] : '';
		if ( '' === $old ) {
			return array(
				'message' => __( 'The token is ready. Copy it now — it is shown only once.', 'masterkasa' ),
				'tab'     => 'settings',
			);
		}
		$revoke = array(
			'principalId' => (string) $params['principalId'],
			'keyId'       => $old,
			'reason'      => self::REASON,
		);
		$start  = Confirm::start( get_current_user_id(), 'revoke_api_key', $revoke, 'reader_rotate_revoke' );
		if ( ! empty( $start['now'] ) ) {
			return self::rotate_revoke( $revoke, null );
		}
		return array(
			'message' => __( 'The new token works. Confirm revoking the old one on the Kasa page.', 'masterkasa' ),
			'tab'     => 'settings',
			'next'    => (string) $start['url'],
		);
	}

	/**
	 * Revoke the old key.
	 *
	 * @param array<string,mixed>       $params { principalId, keyId, reason }.
	 * @param array<string,string>|null $kep    { challengeId } or null.
	 * @param array<string,mixed>       $extra  Not used.
	 * @return array{message:string,tab:string}
	 * @throws KasaException Kasa refused.
	 */
	public static function rotate_revoke( array $params, $kep, array $extra = array() ) {
		unset( $extra );
		$body = array( 'reason' => (string) $params['reason'] );
		if ( $kep ) {
			$body['kep'] = $kep;
		}
		try {
			Connection::admin_client()->delete( '/v1/principals/' . rawurlencode( (string) $params['principalId'] ) . '/keys/' . rawurlencode( (string) $params['keyId'] ), array( 'body' => $body ) );
		} catch ( KasaException $e ) {
			if ( 404 !== $e->status ) {
				throw $e;
			}
		}
		Events::log( 'reader_key.revoked', array( 'keyId' => (string) $params['keyId'] ) );
		return array(
			'message' => __( 'The new token works and the old one is revoked.', 'masterkasa' ),
			'tab'     => 'settings',
		);
	}

	/**
	 * Revoke access: revoke_principal.
	 *
	 * @param int $user_id User.
	 * @return array{url?:string,message?:string}
	 * @throws KasaException Kasa refused.
	 */
	public static function start_revoke( $user_id ) {
		$row = self::ready();
		if ( ! $row->reader_principal_id ) {
			self::clear();
			return array( 'message' => __( 'Access revoked', 'masterkasa' ) );
		}
		$params = array(
			'principalId' => (string) $row->reader_principal_id,
			'reason'      => self::REASON,
		);
		$start  = Confirm::start( $user_id, 'revoke_principal', $params, 'reader_revoke' );
		return ! empty( $start['now'] ) ? self::revoke( $params, null ) : $start;
	}

	/**
	 * Revoke the principal; 404 means it is already revoked.
	 *
	 * @param array<string,mixed>       $params { principalId, reason }.
	 * @param array<string,string>|null $kep    { challengeId } or null.
	 * @param array<string,mixed>       $extra  Not used.
	 * @return array{message:string,tab:string}
	 * @throws KasaException Kasa refused.
	 */
	public static function revoke( array $params, $kep, array $extra = array() ) {
		unset( $extra );
		$body = array( 'reason' => (string) $params['reason'] );
		if ( $kep ) {
			$body['kep'] = $kep;
		}
		try {
			Connection::admin_client()->post( '/v1/principals/' . rawurlencode( (string) $params['principalId'] ) . '/revoke', array( 'body' => $body ) );
		} catch ( KasaException $e ) {
			if ( 404 !== $e->status ) {
				throw $e;
			}
		}
		self::clear();
		Events::log( 'reader_key.revoked', array( 'principalId' => (string) $params['principalId'] ) );
		return array(
			'message' => __( 'Access revoked', 'masterkasa' ),
			'tab'     => 'settings',
		);
	}

	/**
	 * Delete the token metadata.
	 *
	 * @return void
	 */
	public static function clear() {
		Connection::update(
			array(
				'reader_key_id'         => null,
				'reader_principal_id'   => null,
				'reader_key_issued_at'  => null,
				'reader_key_expires_at' => null,
			)
		);
	}

	/**
	 * Expiry reminder (daily): one email per token; in the site language.
	 *
	 * @param int|null $now Time.
	 * @return bool The email is queued.
	 */
	public static function remind( $now = null ) {
		$row  = Connection::get();
		$view = self::view( $row, $now );
		if ( 'expiring' !== $view['state'] ) {
			return false;
		}
		$switched = function_exists( 'switch_to_locale' ) && switch_to_locale( get_locale() );
		$date     = wp_date( (string) get_option( 'date_format' ), Store::ts( $view['expiresAt'] ) );
		/* translators: %s: date. */
		$subject = sprintf( __( 'MasterKasa: the bookkeeping token is valid until %s', 'masterkasa' ), $date );
		$body    = implode(
			"\n",
			array(
				/* translators: %s: date. */
				sprintf( __( 'The token MasterKit · Облік ФОП reads the receipts and Z-reports of this store with is valid until %s.', 'masterkasa' ), $date ),
				__( 'After this date bookkeeping stops receiving new receipts.', 'masterkasa' ),
				__( 'To continue: WooCommerce → MasterKasa → Settings → “Access for MasterKit bookkeeping” → “Generate again”,', 'masterkasa' ),
				__( 'and paste the new token into bookkeeping: Settings → PRRO and receipts → MasterKasa.', 'masterkasa' ),
				/* translators: %s: site address. */
				sprintf( __( 'Store: %s', 'masterkasa' ), home_url() ),
			)
		);
		if ( $switched ) {
			restore_previous_locale();
		}
		return Outbox::enqueue( 'reader_key_expiring', $subject, $body, 'reader_key:' . $row->reader_key_id . ':expiring' );
	}
}
