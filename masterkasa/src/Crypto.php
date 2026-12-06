<?php
/**
 * Encryption of Kasa keys on the site.
 *
 * The algorithm is sodium_crypto_secretbox (XSalsa20-Poly1305). The key is the MASTERKASA_KEY constant
 * in wp-config.php, otherwise HKDF of AUTH_KEY and SECURE_AUTH_KEY: a database dump is useless without
 * wp-config.php. Secrets are not logged.
 *
 * @package MasterKasa
 */

namespace MasterKasa;

defined( 'ABSPATH' ) || exit;

/**
 * Encryption and decryption of secrets.
 */
final class Crypto {

	/** Prefix of the ciphertext format. */
	const PREFIX = 'v1:';

	/**
	 * Encryption key, 32 bytes.
	 *
	 * @return string
	 */
	private static function key() {
		if ( defined( 'MASTERKASA_KEY' ) && is_string( MASTERKASA_KEY ) && '' !== MASTERKASA_KEY ) {
			return hash( 'sha256', MASTERKASA_KEY, true );
		}
		$auth   = defined( 'AUTH_KEY' ) ? AUTH_KEY : '';
		$secure = defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '';
		return hash_hkdf( 'sha256', $auth . $secure, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'masterkasa' );
	}

	/**
	 * Encrypt.
	 *
	 * @param string $plain Secret.
	 * @return string
	 */
	public static function encrypt( $plain ) {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- packing the ciphertext, not obfuscation.
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
	}

	/**
	 * Decrypt. Null means no value or a different key (the site was moved without wp-config.php).
	 *
	 * @param string|null $cipher Ciphertext.
	 * @return string|null
	 */
	public static function decrypt( $cipher ) {
		if ( ! is_string( $cipher ) || 0 !== strpos( $cipher, self::PREFIX ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- unpacking the ciphertext, not obfuscation.
		$raw = base64_decode( substr( $cipher, strlen( self::PREFIX ) ), true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$plain = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::key()
		);
		return false === $plain ? null : $plain;
	}
}
