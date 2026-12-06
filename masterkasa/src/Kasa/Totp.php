<?php
/**
 * TOTP (RFC 6238: HMAC-SHA1, 30 s step, 6 digits), the same algorithm that Kasa checks. The secret is
 * base32 from POST /v1/auth/mfa/enroll. The secret and the codes are not logged.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Kasa;

defined( 'ABSPATH' ) || exit;

/**
 * TOTP codes for the administrator key.
 */
final class Totp {

	/** Step in seconds. */
	const STEP = 30;

	/** Base32 alphabet (RFC 4648). */
	const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

	/**
	 * Base32 → bytes.
	 *
	 * @param string $input Base32 secret.
	 * @return string
	 * @throws \InvalidArgumentException Invalid character.
	 */
	public static function base32_decode( $input ) {
		$input = strtoupper( (string) preg_replace( '/\s+|=+$/', '', $input ) );
		$bits  = 0;
		$value = 0;
		$out   = '';
		$len   = strlen( $input );
		for ( $i = 0; $i < $len; $i++ ) {
			$idx = strpos( self::ALPHABET, $input[ $i ] );
			if ( false === $idx ) {
				throw new \InvalidArgumentException( 'invalid base32' );
			}
			$value = ( ( $value << 5 ) | $idx ) & 0xFFFFFF;
			$bits += 5;
			if ( $bits >= 8 ) {
				$out  .= chr( ( $value >> ( $bits - 8 ) ) & 0xFF );
				$bits -= 8;
			}
		}
		return $out;
	}

	/**
	 * Step number for a moment in time.
	 *
	 * @param int|null $at Unix time, now by default.
	 * @return int
	 */
	public static function step( $at = null ) {
		return (int) floor( ( null === $at ? time() : $at ) / self::STEP );
	}

	/**
	 * Code for a step.
	 *
	 * @param string $secret Base32 secret.
	 * @param int    $step   Step.
	 * @return string Six digits.
	 */
	public static function code( $secret, $step ) {
		$msg    = pack( 'N2', ( $step >> 32 ) & 0xFFFFFFFF, $step & 0xFFFFFFFF );
		$hash   = hash_hmac( 'sha1', $msg, self::base32_decode( $secret ), true );
		$offset = ord( $hash[19] ) & 0x0F;
		$bin    = ( ( ord( $hash[ $offset ] ) & 0x7F ) << 24 )
			| ( ord( $hash[ $offset + 1 ] ) << 16 )
			| ( ord( $hash[ $offset + 2 ] ) << 8 )
			| ord( $hash[ $offset + 3 ] );
		return str_pad( (string) ( $bin % 1000000 ), 6, '0', STR_PAD_LEFT );
	}
}
