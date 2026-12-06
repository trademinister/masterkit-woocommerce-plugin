<?php
/**
 * TOTP, PKCE, шифрование, налоговый номер тестовой кассы, действие ошибки Kasa.
 *
 * @package MasterKasa
 */

use MasterKasa\Connect;
use MasterKasa\Crypto;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Kasa\Totp;
use MasterKasa\Setup;
use PHPUnit\Framework\TestCase;

/**
 * Чистые функции без WordPress.
 */
final class KasaTest extends TestCase {

	/**
	 * RFC 6238, приложение B: секрет «12345678901234567890» (SHA1), последние 6 цифр.
	 */
	public function test_totp_rfc6238_vectors() {
		$secret  = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
		$vectors = array(
			59          => '287082',
			1111111109  => '081804',
			1111111111  => '050471',
			1234567890  => '005924',
			2000000000  => '279037',
			20000000000 => '353130',
		);
		foreach ( $vectors as $time => $code ) {
			$this->assertSame( $code, Totp::code( $secret, Totp::step( $time ) ), (string) $time );
		}
	}

	public function test_base32_rejects_garbage() {
		$this->expectException( InvalidArgumentException::class );
		Totp::base32_decode( 'ABC1' );
	}

	/**
	 * PKCE S256 как в Kasa (`pkceS256`: sha256(verifier) → base64url). Эталон посчитан
	 * независимо: Python hashlib.sha256 + base64.urlsafe_b64encode без «=».
	 */
	public function test_pkce_s256() {
		$this->assertSame( 'ngF5GsXcbwljx6u133FFr3Xht9xooA_DuaX_3QwODtc', Connect::challenge( 'dBjftJeZ4CVP-mJ92K27uhbUJU1p1r_wW1gFWFOEjXk' ) );
		$verifier = Connect::base64url( random_bytes( 32 ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', $verifier, 'RFC 7636: 43–128 символов' );
		// Kasa принимает только такой challenge.
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', Connect::challenge( $verifier ) );
	}

	public function test_crypto_round_trip() {
		$cipher = Crypto::encrypt( 'frp_live_secret' );
		$this->assertStringStartsWith( 'v1:', $cipher );
		$this->assertStringNotContainsString( 'frp_live_secret', $cipher );
		$this->assertSame( 'frp_live_secret', Crypto::decrypt( $cipher ) );
		$this->assertNotSame( $cipher, Crypto::encrypt( 'frp_live_secret' ), 'новый nonce каждый раз' );
	}

	public function test_crypto_rejects_tampered_and_empty() {
		$cipher = Crypto::encrypt( 'secret' );
		$this->assertNull( Crypto::decrypt( substr( $cipher, 0, -4 ) . 'AAAA' ) );
		$this->assertNull( Crypto::decrypt( null ) );
		$this->assertNull( Crypto::decrypt( 'plain-text' ) );
	}

	public function test_test_tin_is_ten_digits_and_stable() {
		$a = Setup::test_tin( 'https://shop.example' );
		$this->assertMatchesRegularExpression( '/^[1-9]\d{9}$/', $a );
		$this->assertSame( $a, Setup::test_tin( 'https://shop.example' ) );
		$this->assertNotSame( $a, Setup::test_tin( 'https://other.example' ) );
	}

	public function test_kasa_exception_action() {
		$this->assertSame( 'retry', ( new KasaException( 0, 'NETWORK', 'x' ) )->action );
		$this->assertSame( 'retry', ( new KasaException( 503, 'X', 'x' ) )->action );
		$this->assertSame( 'retry', ( new KasaException( 429, 'X', 'x' ) )->action );
		$this->assertSame( 'fix', ( new KasaException( 422, 'X', 'x' ) )->action );
		$this->assertSame( 'reconcile', ( new KasaException( 500, 'X', 'x', 'reconcile' ) )->action, 'action из ответа главнее статуса' );
		$this->assertSame( 'fix', ( new KasaException( 400, 'X', 'x', 'bogus' ) )->action );
		$this->assertSame( 'Що сталося. Що робити.', ( new KasaException( 400, 'X', 'x', null, null, 'Що сталося. Що робити.' ) )->merchant_message() );
		$this->assertSame( 'Kasa returned an error CODE.', ( new KasaException( 400, 'CODE', 'tech' ) )->merchant_message(), 'технический текст на экран не попадает' );
	}
}
