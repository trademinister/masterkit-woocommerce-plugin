<?php
/**
 * Tax letters: WooCommerce rates → groups of the active register.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Rates, keys and choosing the letter.
 */
final class TaxLetters {

	/** Key for "no tax". */
	const NO_TAX = '0.00';

	/**
	 * Rate key: "20.00". No rate or line tax not above zero → "0.00".
	 * WooCommerce stores the rate as a percentage (20.0000), not as a fraction (0.2).
	 *
	 * @param float|int|string|null $rate_percent Rate, %.
	 * @param int                   $tax_kop      Line tax, kopecks.
	 * @return string
	 */
	public static function rate_key( $rate_percent, $tax_kop = 1 ) {
		if ( null === $rate_percent || '' === $rate_percent || (float) $rate_percent <= 0 || (int) $tax_kop <= 0 ) {
			return self::NO_TAX;
		}
		return number_format( round( (float) $rate_percent, 2 ), 2, '.', '' );
	}

	/**
	 * Letter for a receipt line.
	 *
	 * @param float|int|string|null          $rate_percent Rate, %.
	 * @param int                            $tax_kop      Line tax, kopecks.
	 * @param array<int,array<string,mixed>> $groups       Register groups: letter, name, type, prc.
	 * @param string                         $fallback     Default letter of the register.
	 * @param array<string,string>           $map          Merchant's map, rate → letter.
	 * @return string
	 */
	public static function letter_for( $rate_percent, $tax_kop, array $groups, $fallback, array $map = array() ) {
		$key     = self::rate_key( $rate_percent, $tax_kop );
		$letters = self::letters( $groups );
		if ( isset( $map[ $key ] ) && in_array( $map[ $key ], $letters, true ) ) {
			return $map[ $key ];
		}
		if ( self::NO_TAX === $key ) {
			return (string) $fallback;
		}
		foreach ( $groups as $g ) {
			if ( isset( $g['type'], $g['prc'], $g['letter'] ) && 0 === (int) $g['type'] && number_format( (float) $g['prc'], 2, '.', '' ) === $key ) {
				return (string) $g['letter'];
			}
		}
		return (string) $fallback;
	}

	/**
	 * Letters of the groups.
	 *
	 * @param array<int,mixed> $groups Groups.
	 * @return string[]
	 */
	public static function letters( array $groups ) {
		$out = array();
		foreach ( $groups as $g ) {
			if ( is_array( $g ) && isset( $g['letter'] ) ) {
				$out[] = (string) $g['letter'];
			}
		}
		return $out;
	}

	/**
	 * Map normalization: the key is "\d+.\d{2}", the value is one letter.
	 *
	 * @param mixed $value Value.
	 * @return array<string,string>
	 */
	public static function normalize_map( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $k => $v ) {
			if ( is_string( $v ) && 1 === preg_match( '/^\d+\.\d{2}$/', (string) $k ) && 1 === mb_strlen( $v ) ) {
				$out[ (string) $k ] = $v;
			}
		}
		return $out;
	}

	/**
	 * A letter missing from the register groups: "no tax" first, then shipping.
	 *
	 * @param array<int,mixed>     $groups   Groups.
	 * @param array<string,string> $map      Map.
	 * @param string|null          $fallback Default letter of the register.
	 * @param string|null          $shipping Shipping letter of the register.
	 * @return string|null
	 */
	public static function letter_problem( array $groups, array $map, $fallback, $shipping ) {
		if ( ! $groups ) {
			return null;
		}
		$letters = self::letters( $groups );
		$no_tax  = isset( $map[ self::NO_TAX ] ) && in_array( $map[ self::NO_TAX ], $letters, true ) ? $map[ self::NO_TAX ] : $fallback;
		if ( $no_tax && ! in_array( (string) $no_tax, $letters, true ) ) {
			return (string) $no_tax;
		}
		if ( $shipping && ! in_array( (string) $shipping, $letters, true ) ) {
			return (string) $shipping;
		}
		return null;
	}

	/**
	 * Group label: "letter — name (0%)".
	 *
	 * @param array<string,mixed> $g Group.
	 * @return string
	 */
	public static function group_label( array $g ) {
		$prc = isset( $g['prc'] ) ? (float) $g['prc'] : 0.0;
		return ( isset( $g['letter'] ) ? (string) $g['letter'] : '' ) . ' — ' . ( isset( $g['name'] ) ? (string) $g['name'] : '' ) . ' (' . rtrim( rtrim( number_format( $prc, 2, '.', '' ), '0' ), '.' ) . '%)';
	}

	/**
	 * WooCommerce rates: all classes and the standard one, plus "0.00". Taxes are off: only "0.00".
	 *
	 * @return string[]
	 */
	public static function wc_rate_keys() {
		$keys = array( self::NO_TAX );
		if ( function_exists( 'wc_tax_enabled' ) && wc_tax_enabled() && class_exists( '\WC_Tax' ) ) {
			$classes = array_merge( array( '' ), \WC_Tax::get_tax_class_slugs() );
			foreach ( $classes as $class ) {
				foreach ( \WC_Tax::get_rates_for_tax_class( $class ) as $rate ) {
					if ( is_object( $rate ) && isset( $rate->tax_rate ) ) {
						$keys[] = self::rate_key( $rate->tax_rate );
					}
				}
			}
		}
		$keys = array_values( array_unique( $keys ) );
		sort( $keys, SORT_STRING );
		return $keys;
	}
}
