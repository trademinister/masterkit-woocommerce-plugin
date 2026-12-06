<?php
/**
 * Store settings: the masterkasa_settings option with normalization.
 * Keys are only those set by Options::default_settings().
 *
 * @package MasterKasa
 */

namespace MasterKasa\Settings;

use MasterKasa\Install\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reading and writing.
 */
final class Settings {

	/** Default name of the shipping line. */
	const SHIPPING_DEFAULT = 'Доставка';

	/** Length of the shipping line name. */
	const SHIPPING_MAX = 100;

	/** Flags for printing product details. */
	const PRINT_FLAGS = array( 'print_sku', 'print_variant_code', 'print_barcode', 'print_uktzed' );

	/**
	 * All settings: saved values on top of the defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function all() {
		$saved = get_option( Options::SETTINGS, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = array_merge( Options::default_settings(), array_intersect_key( $saved, Options::default_settings() ) );

		$out['tax_letter_map']     = TaxLetters::normalize_map( $out['tax_letter_map'] );
		$out['shipping_item_name'] = self::shipping_name( $out['shipping_item_name'] );
		foreach ( self::PRINT_FLAGS as $flag ) {
			$out[ $flag ] = false !== $out[ $flag ] && 'false' !== $out[ $flag ] && '0' !== (string) $out[ $flag ];
		}
		return $out;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key from Options::default_settings().
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : null;
	}

	/**
	 * Write part of the settings (the rest are not touched).
	 *
	 * @param array<string,mixed> $fields Key → value.
	 * @return void
	 */
	public static function update( array $fields ) {
		$saved = get_option( Options::SETTINGS, array() );
		$saved = is_array( $saved ) ? $saved : array();
		foreach ( $fields as $key => $value ) {
			if ( array_key_exists( $key, Options::default_settings() ) ) {
				$saved[ $key ] = $value;
			}
		}
		update_option( Options::SETTINGS, $saved );
	}

	/**
	 * Name of the shipping line: empty → SHIPPING_DEFAULT, no longer than 100.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function shipping_name( $value ) {
		$v = trim( is_string( $value ) ? $value : '' );
		return '' === $v ? self::SHIPPING_DEFAULT : mb_substr( $v, 0, self::SHIPPING_MAX );
	}
}
