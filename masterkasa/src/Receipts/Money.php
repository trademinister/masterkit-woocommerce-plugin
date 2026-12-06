<?php
/**
 * Money: integer kopiikas and Kasa strings. Amounts are added and divided as integers.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

defined( 'ABSPATH' ) || exit;

/**
 * Kopiikas and strings.
 */
final class Money {

	/**
	 * Amount string → kopiikas: half-up by the third decimal, the sign is handled separately. A number is
	 * converted to a string with 4 decimals.
	 *
	 * @param mixed $value «10.50», «2.005», 12, null.
	 * @return int
	 * @throws \InvalidArgumentException Not an amount.
	 */
	public static function to_kop( $value ) {
		if ( null === $value || '' === $value ) {
			return 0;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			$value = number_format( (float) $value, 4, '.', '' );
		}
		$s = trim( (string) $value );
		if ( 1 !== preg_match( '/^(-?)(\d+)(?:\.(\d+))?$/', $s, $m ) ) {
			throw new \InvalidArgumentException( 'Некоректна сума: ' . $s ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- technical message, not displayed on screen.
		}
		$frac = isset( $m[3] ) ? $m[3] : '';
		$frac = str_pad( $frac, 3, '0' );
		$kop  = (int) $m[2] * 100 + (int) substr( $frac, 0, 2 );
		if ( (int) $frac[2] >= 5 ) {
			++$kop;
		}
		return '-' === $m[1] ? -$kop : $kop;
	}

	/**
	 * Kopiikas → "10.50".
	 *
	 * @param int $kop Kopiikas.
	 * @return string
	 */
	public static function fmt2( $kop ) {
		$kop = (int) $kop;
		$abs = abs( $kop );
		return ( $kop < 0 ? '-' : '' ) . intdiv( $abs, 100 ) . '.' . str_pad( (string) ( $abs % 100 ), 2, '0', STR_PAD_LEFT );
	}

	/**
	 * Quantity → "2.000".
	 *
	 * @param int|float $quantity Quantity.
	 * @return string
	 */
	public static function fmt3( $quantity ) {
		$milli = (int) round( (float) $quantity * 1000 );
		return intdiv( $milli, 1000 ) . '.' . str_pad( (string) ( abs( $milli ) % 1000 ), 3, '0', STR_PAD_LEFT );
	}

	/**
	 * Division rounded half up; d = 0 → 0. For non-negative values.
	 *
	 * @param int $n Dividend.
	 * @param int $d Divisor.
	 * @return int
	 */
	public static function div_round( $n, $d ) {
		if ( 0 === (int) $d ) {
			return 0;
		}
		$q = intdiv( (int) $n, (int) $d );
		$r = (int) $n % (int) $d;
		return $r * 2 >= (int) $d ? $q + 1 : $q;
	}

	/**
	 * Kasa string "10.50" → kopiikas.
	 *
	 * @param string $text Amount.
	 * @return int
	 */
	public static function strict( $text ) {
		return self::to_kop( (string) $text );
	}
}
