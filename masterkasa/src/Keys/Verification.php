<?php
/**
 * Checking a key in the electronic cabinet of the tax service: company details (cabinet/sync), the tax
 * service registry (dps-status/check), automatic checks by time windows, the J/F1391105 notice.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Keys;

use MasterKasa\Connection;
use MasterKasa\Events;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Registers\Registry;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Key check.
 */
final class Verification {

	/** A key younger than three hours is checked every 15 minutes. */
	const RECHECK_EVERY = 900;
	/** Early period. */
	const RECHECK_EARLY = 10800;
	/** Then hourly. */
	const RECHECK_LATE_EVERY = 3600;
	/** After 48 hours it is not checked automatically. */
	const RECHECK_WINDOW = 172800;
	/** Months covered by the registry check. */
	const MONTHS = 12;
	/** Timeout of cabinet/sync and dps-status/check in seconds. */
	const TIMEOUT = 90;
	/** "Not checked yet": a new credential. */
	const NEVER = '1970-01-01 00:00:00';

	/**
	 * Error code → key problem.
	 *
	 * @param KasaException|null $e Error.
	 * @return string|null NOT_IN_REGISTRY | TWO_FACTOR | CABINET_ACCESS_DENIED | CABINET_UNAVAILABLE | TIN_MISMATCH | KEY_REJECTED | MFA_REQUIRED | UNKNOWN.
	 */
	public static function problem_from_error( $e ) {
		if ( ! $e instanceof KasaException ) {
			return null;
		}
		$code = (string) $e->error_code;
		if ( 403 === $e->status && false !== stripos( $e->getMessage() . ' ' . $code, 'MFA' ) ) {
			return 'MFA_REQUIRED';
		}
		if ( 'DS_TWO_FACTOR_REQUIRED' === $code ) {
			return 'TWO_FACTOR';
		}
		if ( in_array( $code, array( 'CABINET_ACCESS_DENIED', 'CABINET_UNAVAILABLE' ), true ) ) {
			return $code;
		}
		if ( in_array( $code, array( 'CABINET_TIN_MISMATCH', 'TENANT_OWNER_MISMATCH', 'CREDENTIAL_SIGNER_MISMATCH' ), true ) ) {
			return 'TIN_MISMATCH';
		}
		if ( preg_match( '/CREDENTIAL|DEPOSITSIGN|PROVIDER|SIGN/', $code ) ) {
			return 'KEY_REJECTED';
		}
		return 'UNKNOWN';
	}

	/**
	 * A signing refusal that a retry will not fix (every attempt brings the key closer to being blocked in
	 * DepositSign).
	 *
	 * @param string|null $code Code.
	 * @return bool
	 */
	public static function is_refusal( $code ) {
		$code = (string) $code;
		return in_array( $code, array( 'SIGNING_FAILED', 'CREDENTIAL_SIGN_CHECK_FAILED' ), true ) || 0 === strpos( $code, 'DS_' );
	}

	/**
	 * Write the company details from GET /v1/tenant (cabinet) to the connection row.
	 *
	 * @param array<string,mixed> $tenant Response of GET /v1/tenant.
	 * @return void
	 */
	public static function apply_tenant( array $tenant ) {
		$cab = isset( $tenant['cabinet'] ) && is_array( $tenant['cabinet'] ) ? $tenant['cabinet'] : array();
		if ( ! $cab ) {
			return;
		}
		$id     = isset( $cab['identity'] ) && is_array( $cab['identity'] ) ? $cab['identity'] : array();
		$office = isset( $cab['taxOffice'] ) && is_array( $cab['taxOffice'] ) ? $cab['taxOffice'] : ( isset( $tenant['taxOffice'] ) && is_array( $tenant['taxOffice'] ) ? $tenant['taxOffice'] : array() );
		$owner  = isset( $tenant['owner'] ) && is_array( $tenant['owner'] ) ? $tenant['owner'] : array();
		$str    = static function ( array $a, $k ) {
			return isset( $a[ $k ] ) && is_scalar( $a[ $k ] ) && '' !== (string) $a[ $k ] ? (string) $a[ $k ] : null;
		};
		$tin    = $str( $id, 'tin' );
		$tin    = $tin ? $tin : ( $str( $owner, 'edrpou' ) ? $str( $owner, 'edrpou' ) : $str( $owner, 'drfo' ) );
		$fields = array(
			'company_name'       => $str( $id, 'fullName' ),
			'company_short_name' => $str( $id, 'shortName' ),
			'tax_office_code'    => $str( $office, 'code' ),
			'tax_office_name'    => $str( $office, 'name' ),
			'cabinet_objects'    => isset( $cab['objects'] ) && is_numeric( $cab['objects'] ) ? (int) $cab['objects'] : null,
			'cabinet_prro'       => isset( $cab['prro'] ) && is_numeric( $cab['prro'] ) ? (int) $cab['prro'] : null,
			'cabinet_synced_at'  => Store::now(),
			'cabinet_error_code' => null,
			'cabinet_error'      => null,
		);
		if ( $tin ) {
			$fields['owner_tax_id'] = substr( $tin, 0, 16 );
		}
		$name = $str( $id, 'shortName' ) ? $str( $id, 'shortName' ) : $str( $id, 'fullName' );
		if ( $name ) {
			$fields['owner_name'] = $name;
		}
		Connection::update( $fields );
	}

	/**
	 * POST /v1/dps/cabinet/sync: company details; an error is saved and returned.
	 *
	 * @param string|null $ref credentialRef.
	 * @return KasaException|null
	 */
	public static function sync_cabinet( $ref = null ) {
		$client = Connection::admin_client( false );
		$body   = array( 'mode' => 'sync' );
		if ( $ref ) {
			$body['credentialRef'] = (string) $ref;
		}
		try {
			$res = $client->post(
				'/v1/dps/cabinet/sync',
				array(
					'body'            => $body,
					'idempotency_key' => 'cabinet-sync:' . (string) $ref . ':' . time(),
					'timeout'         => self::TIMEOUT,
				)
			);
			if ( ! empty( $res['accepted'] ) ) {
				return null; // The cabinet is slow: the background task will save the result.
			}
			self::apply_tenant( $client->get( '/v1/tenant' ) );
		} catch ( KasaException $e ) {
			Connection::update(
				array(
					'cabinet_error_code' => substr( (string) $e->error_code, 0, 64 ),
					'cabinet_error'      => mb_substr( $e->merchant_message(), 0, 1000 ),
				)
			);
			return $e;
		}
		return null;
	}

	/**
	 * POST /v1/credentials/:ref/dps-status/check (checkRegistry).
	 *
	 * @param string $ref credentialRef.
	 * @return array{registry:string,cabinetAccess:bool|null}
	 */
	public static function check_registry( $ref ) {
		$row = Credentials::get( $ref );
		try {
			$res = Connection::admin_client( false )->post(
				'/v1/credentials/' . rawurlencode( $ref ) . '/dps-status/check',
				array(
					'body'            => array(
						'mode'   => 'sync',
						'months' => self::MONTHS,
					),
					'idempotency_key' => 'dps-status:' . $ref . ':' . time(),
					'timeout'         => self::TIMEOUT,
				)
			);
		} catch ( KasaException $e ) {
			Events::log(
				'credential.registry_check_failed',
				array(
					'credentialRef' => $ref,
					'code'          => $e->error_code,
				)
			);
			return array(
				'registry'      => 'unknown',
				'cabinetAccess' => null,
			);
		}
		$status   = ! empty( $res['accepted'] ) ? array() : ( isset( $res['status'] ) && is_array( $res['status'] ) ? $res['status'] : array() );
		$registry = isset( $status['registry']['status'] ) && in_array( $status['registry']['status'], array( 'registered', 'not_registered' ), true ) ? (string) $status['registry']['status'] : 'unknown';
		$access   = isset( $status['cabinetAccess']['ok'] ) ? (bool) $status['cabinetAccess']['ok'] : null;
		if ( $row ) {
			Store::update(
				'credentials',
				(int) $row->id,
				array(
					'dps_status'     => $registry,
					'cabinet_access' => null === $access ? null : (int) $access,
					'dps_checked_at' => Store::now(),
				)
			);
		}
		return array(
			'registry'      => $registry,
			'cabinetAccess' => $access,
		);
	}

	/**
	 * Check a key: cabinet → tax service registry → registers; the result comes from the database.
	 *
	 * @param string $ref credentialRef.
	 * @return array<string,mixed> See read().
	 */
	public static function verify( $ref ) {
		$error   = self::sync_cabinet( $ref );
		$problem = self::problem_from_error( $error );
		if ( in_array( $problem, array( 'CABINET_ACCESS_DENIED', 'MFA_REQUIRED' ), true ) ) {
			$check = array(
				'registry'      => 'unknown',
				'cabinetAccess' => false,
			);
		} else {
			$check = self::check_registry( $ref );
		}
		try {
			Registry::refresh();
		} catch ( KasaException $e ) {
			Events::log( 'registry.refresh_failed', array( 'code' => $e->error_code ) );
		}
		if ( null === $problem && 'not_registered' === $check['registry'] ) {
			$problem = 'NOT_IN_REGISTRY';
		}
		if ( null === $problem && false === $check['cabinetAccess'] ) {
			$problem = 'CABINET_ACCESS_DENIED';
		}
		Events::log(
			'credential.changed',
			array(
				'credentialRef' => $ref,
				'verified'      => true,
				'problem'       => $problem,
				'registry'      => $check['registry'],
			)
		);
		$view            = self::read( $ref );
		$view['problem'] = null !== $problem ? $problem : $view['problem'];
		$view['message'] = $error ? $error->merchant_message() : $view['message'];
		return $view;
	}

	/**
	 * Whether the automatic check is due, without network calls.
	 *
	 * @param object $c               Key.
	 * @param int    $now             Current time.
	 * @param bool   $cabinet_refused Whether the cabinet refused the credential (cabinet_error_code).
	 * @return bool
	 */
	public static function due( $c, $now, $cabinet_refused ) {
		if ( 'ACTIVE' !== $c->status || $c->sign_error_code ) {
			return false;
		}
		$fresh   = ! $c->dps_checked_at || self::NEVER === $c->dps_checked_at;
		$pending = $fresh || in_array( $c->dps_status, array( null, '', 'not_registered', 'unknown' ), true ) || ( null !== $c->cabinet_access && 0 === (int) $c->cabinet_access );
		if ( ! $pending ) {
			return false;
		}
		if ( $cabinet_refused && ! $fresh ) {
			return false;
		}
		if ( $fresh ) {
			return true;
		}
		$age     = $now - Store::ts( $c->created_at );
		$checked = $now - Store::ts( $c->dps_checked_at );
		if ( $age < self::RECHECK_EARLY ) {
			return $checked >= self::RECHECK_EVERY;
		}
		if ( $age < self::RECHECK_WINDOW ) {
			return $checked >= self::RECHECK_LATE_EVERY;
		}
		return false;
	}

	/**
	 * Automatic key check (every 5 minutes). The mark is set BEFORE the check, so that a failing key does
	 * not sign a request on every run.
	 *
	 * @param int $limit Maximum number of keys.
	 * @return int Number of keys checked.
	 */
	public static function recheck_pending( $limit = 20 ) {
		$row     = Connection::get();
		$refused = $row && $row->cabinet_error_code && self::is_refusal( (string) $row->cabinet_error_code );
		$now     = time();
		$done    = 0;
		foreach ( Credentials::all() as $c ) {
			if ( $done >= $limit || ! self::due( $c, $now, (bool) $refused ) ) {
				continue;
			}
			Store::update( 'credentials', (int) $c->id, array( 'dps_checked_at' => Store::now() ) );
			self::verify( (string) $c->credential_ref );
			++$done;
		}
		return $done;
	}

	/**
	 * Key state from the database: for screens, without network calls.
	 *
	 * @param string $ref credentialRef.
	 * @return array<string,mixed> credentialRef, key, notice, company, registry, registryAnswer, cabinetAccess, problem, message.
	 */
	public static function read( $ref ) {
		global $wpdb;
		$c      = Credentials::get( $ref );
		$conn   = Connection::get();
		$notice = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE kind = %s AND credential_ref = %s ORDER BY id DESC LIMIT 1', Store::t( 'dps_forms' ), 'KEP_NOTICE', (string) $ref ) );
		$has    = $conn && ( $conn->company_name || $conn->company_short_name );
		$reg    = $c && in_array( $c->dps_status, array( 'registered', 'not_registered' ), true ) ? (string) $c->dps_status : 'unknown';
		$access = $c && null !== $c->cabinet_access ? (bool) (int) $c->cabinet_access : null;
		$prob   = null;
		if ( $conn && $conn->cabinet_error_code ) {
			$prob = self::problem_from_error( new KasaException( 409, (string) $conn->cabinet_error_code, (string) $conn->cabinet_error ) );
		}
		if ( null === $prob && 'not_registered' === $reg ) {
			$prob = 'NOT_IN_REGISTRY';
		}
		if ( null === $prob && false === $access ) {
			$prob = 'CABINET_ACCESS_DENIED';
		}
		return array(
			'credentialRef'  => (string) $ref,
			'key'            => $c ? array(
				'fullName' => $c->full_name,
				'keyKind'  => $c->key_kind,
			) : null,
			'notice'         => is_object( $notice ) ? array(
				'status'      => (string) $notice->status,
				'receiptText' => $notice->receipt_text,
				'at'          => $notice->updated_at,
			) : null,
			'company'        => $has ? array(
				'name'      => $conn->company_name,
				'shortName' => $conn->company_short_name,
				'taxId'     => $conn->owner_tax_id,
				'taxOffice' => $conn->tax_office_code ? trim( $conn->tax_office_code . ' · ' . (string) $conn->tax_office_name ) : $conn->tax_office_name,
				'objects'   => null !== $conn->cabinet_objects ? (int) $conn->cabinet_objects : null,
				'prro'      => null !== $conn->cabinet_prro ? (int) $conn->cabinet_prro : null,
			) : null,
			'registry'       => $reg,
			'registryAnswer' => $c && in_array( $c->registry_answer, array( 'registered', 'not_registered' ), true ) ? (string) $c->registry_answer : null,
			'cabinetAccess'  => $access,
			'problem'        => $prob,
			'message'        => $conn && $conn->cabinet_error ? (string) $conn->cabinet_error : null,
		);
	}

	/**
	 * The merchant's answer "the key is already registered / not yet": the merchant's words, not a fact.
	 *
	 * @param string $ref    credentialRef.
	 * @param string $answer registered | not_registered.
	 * @return void
	 */
	public static function set_answer( $ref, $answer ) {
		$c = Credentials::get( $ref );
		if ( $c && in_array( $answer, array( 'registered', 'not_registered' ), true ) ) {
			Store::update( 'credentials', (int) $c->id, array( 'registry_answer' => $answer ) );
		}
	}
}
