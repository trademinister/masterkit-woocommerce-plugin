<?php
/**
 * MFA of the organization administrator key, entirely on the site.
 *
 * Kasa requires a fresh TOTP confirmation (x-mfa-token) for issuing register keys and for other
 * critical calls. The secret is issued once (POST /v1/auth/mfa/enroll) and stored encrypted; the
 * plugin computes the code, the merchant does not enter any codes. The token is cached until it
 * expires. Kasa does not accept the same code twice (409 MFA_CODE_REPLAY), so the next step is used.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Kasa;

use MasterKasa\Connection;
use MasterKasa\Crypto;

defined( 'ABSPATH' ) || exit;

/**
 * MFA confirmation.
 */
final class Mfa {

	/** The token is renewed a minute before it expires. */
	const REFRESH_MARGIN = 60;

	/**
	 * Enable TOTP for the key: the secret is issued once.
	 *
	 * @param string $api_key Administrator key.
	 * @return string Base32 secret.
	 * @throws KasaException Kasa error.
	 */
	public static function enroll( $api_key ) {
		$res = ( new Client( $api_key ) )->post( '/v1/auth/mfa/enroll', array( 'body' => new \stdClass() ) );
		if ( empty( $res['secret'] ) || ! is_string( $res['secret'] ) ) {
			throw new KasaException( 502, 'MFA_SECRET_MISSING', 'Kasa did not return a TOTP secret', 'retry' );
		}
		return $res['secret'];
	}

	/**
	 * Token for the x-mfa-token header.
	 *
	 * @param string $api_key Administrator key.
	 * @param bool   $force   Get a new token (after a 403 refusal).
	 * @return string
	 * @throws KasaException No secret, or Kasa refused the request.
	 */
	public static function token( $api_key, $force = false ) {
		$row = Connection::get();
		if ( ! $force && $row && $row->mfa_token_cipher && $row->mfa_token_expires_at
			&& strtotime( $row->mfa_token_expires_at . ' UTC' ) - self::REFRESH_MARGIN > time() ) {
			$cached = Crypto::decrypt( $row->mfa_token_cipher );
			if ( null !== $cached ) {
				return $cached;
			}
		}
		$secret = $row ? Crypto::decrypt( $row->totp_secret_cipher ) : null;
		if ( null === $secret ) {
			throw new KasaException( 409, 'MFA_NOT_ENROLLED', 'TOTP secret is missing: reconnect the site to Kasa', 'fix' );
		}

		$client = new Client( $api_key );
		$step   = Totp::step();
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			// Kasa accepts a step no further than one from the current one: wait for the next free step.
			$wait = ( $step - 1 ) * Totp::STEP - time();
			if ( $wait > 0 ) {
				sleep( min( $wait + 1, Totp::STEP + 1 ) );
			}
			try {
				$res = $client->post( '/v1/auth/mfa/verify', array( 'body' => array( 'code' => Totp::code( $secret, $step ) ) ) );
			} catch ( KasaException $e ) {
				if ( 'MFA_CODE_REPLAY' === $e->error_code ) {
					++$step;
					continue;
				}
				throw $e;
			}
			if ( empty( $res['mfaToken'] ) || ! is_string( $res['mfaToken'] ) ) {
				throw new KasaException( 502, 'MFA_TOKEN_MISSING', 'Kasa did not return an MFA token', 'retry' );
			}
			$expires = ! empty( $res['expiresAt'] ) ? strtotime( (string) $res['expiresAt'] ) : false;
			Connection::update(
				array(
					'mfa_token_cipher'     => Crypto::encrypt( $res['mfaToken'] ),
					'mfa_token_expires_at' => gmdate( 'Y-m-d H:i:s', $expires ? $expires : time() + 600 ),
				)
			);
			return $res['mfaToken'];
		}
		throw new KasaException( 409, 'MFA_CODE_REPLAY', 'MFA confirmation is busy, try again in a minute', 'retry' );
	}
}
