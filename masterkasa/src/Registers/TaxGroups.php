<?php
/**
 * Tax groups of a register: presets (as in Vchasno.Kasa), composing a new set, replacing it in Kasa.
 * Group names are printed on the receipt and go to the DPS, always in Ukrainian.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Registers;

use MasterKasa\Connection;
use MasterKasa\Events;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Settings\Settings;
use MasterKasa\Settings\TaxLetters;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Register groups.
 */
final class TaxGroups {

	/** Presets; Kasa does not support code 8 (VAT 20% + Pension Fund 7.5%). */
	const PRESETS = array(
		'p1' => array( array( 'А', 'ПДВ', 0, '20.00' ) ),
		'p2' => array( array( 'Б', 'Без ПДВ', 0, '0.00' ) ),
		'p3' => array( array( 'Г', 'ПДВ', 0, '20.00' ), array( 'Д', 'Акциз', 1, '5.00' ) ),
		'p4' => array( array( 'В', 'ПДВ', 0, '7.00' ) ),
		'p5' => array( array( 'Е', 'ПДВ', 0, '0.00' ) ),
		'p6' => array( array( 'Ж', 'Акциз', 1, '5.00' ) ),
		'p7' => array( array( 'З', "Не є об'єктом ПДВ", 0, '0.00' ) ),
		'p9' => array( array( 'Л', 'ПДВ', 0, '14.00' ) ),
	);

	/**
	 * Groups of a preset.
	 *
	 * @param string $code Code.
	 * @return array<int,array{letter:string,name:string,type:int,prc:string}>
	 */
	public static function preset( $code ) {
		$out = array();
		foreach ( isset( self::PRESETS[ $code ] ) ? self::PRESETS[ $code ] : array() as $g ) {
			$out[] = array(
				'letter' => $g[0],
				'name'   => $g[1],
				'type'   => $g[2],
				'prc'    => $g[3],
			);
		}
		return $out;
	}

	/**
	 * The same group: letter, type, rate (as a number) and name.
	 *
	 * @param array<string,mixed> $a Group.
	 * @param array<string,mixed> $b Group.
	 * @return bool
	 */
	public static function same( array $a, array $b ) {
		return $a['letter'] === $b['letter'] && (int) $a['type'] === (int) $b['type'] && (float) $a['prc'] === (float) $b['prc'] && $a['name'] === $b['name'];
	}

	/**
	 * New set: the kept groups + presets with free letters (Kasa rejects a repeated letter).
	 *
	 * @param array<int,array<string,mixed>> $current Current groups.
	 * @param string[]                       $keep    Keep (letters).
	 * @param string[]                       $add     Add (codes).
	 * @return array<int,array<string,mixed>>
	 */
	public static function compose( array $current, array $keep, array $add ) {
		$result = array_values(
			array_filter(
				$current,
				static function ( $g ) use ( $keep ) {
					return in_array( $g['letter'], $keep, true );
				}
			)
		);
		foreach ( $add as $code ) {
			$preset = self::preset( (string) $code );
			if ( ! $preset ) {
				continue;
			}
			$busy = false;
			foreach ( $preset as $g ) {
				$busy = $busy || in_array( $g['letter'], TaxLetters::letters( $result ), true );
			}
			if ( ! $busy ) {
				$result = array_merge( $result, $preset );
			}
		}
		return $result;
	}

	/**
	 * Presets that can be added: they do not duplicate the kept groups and all their letters are free.
	 *
	 * @param array<int,array<string,mixed>> $kept Kept groups.
	 * @return string[]
	 */
	public static function available( array $kept ) {
		$out = array();
		foreach ( array_keys( self::PRESETS ) as $code ) {
			$groups = self::preset( $code );
			$dup    = true;
			$free   = true;
			foreach ( $groups as $g ) {
				$has = false;
				foreach ( $kept as $k ) {
					$has = $has || self::same( $k, $g );
					if ( $k['letter'] === $g['letter'] ) {
						$free = false;
					}
				}
				$dup = $dup && $has;
			}
			if ( ! $dup && $free ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/**
	 * Idempotency key of the replacement: register + set (Kasa reads it; a double click is one command).
	 *
	 * @param string                         $fiscal_number Register.
	 * @param array<int,array<string,mixed>> $groups        Set.
	 * @return string
	 */
	public static function idempotency_key( $fiscal_number, array $groups ) {
		return 'tax-groups:' . $fiscal_number . ':' . substr( hash( 'sha256', (string) wp_json_encode( $groups ) ), 0, 32 );
	}

	/**
	 * Replace the register groups (PUT /v1/registrars/:fn/tax-groups, MFA). Only between shifts.
	 * Removed letters are cleared from the shipping letter and from the rate map of the active register.
	 *
	 * @param int                            $id     Register.
	 * @param array<int,array<string,mixed>> $groups Set.
	 * @return array<int,array<string,mixed>> Groups as known to Kasa.
	 * @throws KasaException Kasa refused or the set is invalid.
	 */
	public static function change( $id, array $groups ) {
		$reg = Registry::get( $id );
		if ( ! $reg->registrar_id || ! (int) $reg->connected ) {
			throw new KasaException( 409, 'REGISTER_NOT_READY', 'register is not connected', 'fix' );
		}
		$letters = TaxLetters::letters( $groups );
		if ( ! $groups || count( array_unique( $letters ) ) !== count( $letters ) ) {
			throw new KasaException( 422, 'TAX_GROUPS_INVALID', 'empty set or repeated letter', 'fix' );
		}
		$client = Connection::admin_client();
		$fn     = rawurlencode( (string) $reg->fiscal_number );
		$before = Store::json( $reg->tax_groups );
		$res    = $client->put(
			'/v1/registrars/' . $fn . '/tax-groups',
			array(
				'body'            => array( 'taxGroups' => array_values( $groups ) ),
				'idempotency_key' => self::idempotency_key( (string) $reg->fiscal_number, array_values( $groups ) ),
				'timeout'         => 60,
			)
		);
		Shifts::wait_operation( $client, $res, 'TAX_GROUPS_CHANGE_FAILED' );
		$state = $client->get( '/v1/registrars/' . $fn . '/state' );
		$after = Registry::tax_groups_from_kasa( isset( $state['taxGroups'] ) ? $state['taxGroups'] : null );
		$after = $after ? $after : $groups;
		$kept  = TaxLetters::letters( $after );
		$fix   = array(
			'tax_groups'    => wp_json_encode( $after ),
			'last_state'    => wp_json_encode( $state ),
			'last_state_at' => Store::now(),
		);
		if ( ! in_array( (string) $reg->default_tax_letter, $kept, true ) && 1 === count( $after ) ) {
			$fix['default_tax_letter'] = $after[0]['letter'];
		}
		if ( $reg->shipping_tax_letter && ! in_array( (string) $reg->shipping_tax_letter, $kept, true ) ) {
			$fix['shipping_tax_letter'] = null;
		}
		Store::update( 'registers', (int) $reg->id, $fix );
		if ( (int) Settings::get( 'active_register_id' ) === (int) $reg->id ) {
			$map     = (array) Settings::get( 'tax_letter_map' );
			$cleaned = array_filter(
				$map,
				static function ( $l ) use ( $kept ) {
					return in_array( $l, $kept, true );
				}
			);
			if ( count( $cleaned ) !== count( $map ) ) {
				Settings::update( array( 'tax_letter_map' => $cleaned ) );
			}
		}
		Events::log(
			'register.tax_groups_changed',
			array(
				'fiscalNumber' => (string) $reg->fiscal_number,
				'before'       => $before,
				'after'        => $after,
			)
		);
		return $after;
	}
}
