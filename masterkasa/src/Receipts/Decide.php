<?php
/**
 * Whether to create a sale receipt: a pure decision.
 *
 * OFFER_NOT_ACCEPTED: the Kasa offer is not accepted and restricts issuing. SITE_URL_CHANGED is the first
 * precondition and applies to any register. Test orders and development stores are not detected: WooCommerce
 * has no flag for them, and none may be invented. "Paid" is a derived flag of the snapshot (the "Money
 * received" rule). There is no transaction topic and no PARTIALLY_PAID.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

defined( 'ABSPATH' ) || exit;

/**
 * Decision.
 */
final class Decide {

	/** Skips that are not recorded. */
	const SILENT_SKIPS = array( 'MANUAL_MODE', 'TRIGGER' );

	/**
	 * Whether the gateway is enabled: compared without case and spaces; an empty list means no.
	 *
	 * @param string[] $gateways Payment gateways of the order.
	 * @param string[] $enabled  Gateways with "Issue a receipt".
	 * @return bool
	 */
	public static function gateways_enabled( array $gateways, array $enabled ) {
		$gateways = array_filter(
			array_map( 'strval', $gateways ),
			static function ( $v ) {
				return '' !== $v;
			}
		);
		if ( ! $gateways ) {
			return false;
		}
		$on = array_map(
			static function ( $g ) {
				return strtolower( trim( (string) $g ) );
			},
			$enabled
		);
		foreach ( $gateways as $g ) {
			if ( ! in_array( strtolower( trim( $g ) ), $on, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Decides whether a receipt is created.
	 *
	 * @param array<string,mixed> $in mode, trigger, enabled, topic, snapshot{paid,cancelled,currency,gateway},
	 *                                register{environment,status}|null, offer_restricted, site_changed.
	 * @return array{create:bool,reason?:string}
	 */
	public static function decide( array $in ) {
		$s     = $in['snapshot'];
		$topic = (string) $in['topic'];
		if ( 'manual' !== $topic ) {
			if ( 'MANUAL' === $in['mode'] ) {
				return self::no( 'MANUAL_MODE' );
			}
			$t  = (string) $in['trigger'];
			$ok = 'PAID_OR_FULFILLED' === $t || ( 'PAID' === $t && 'orders/paid' === $topic ) || ( 'FULFILLED' === $t && 'orders/paid' !== $topic );
			if ( ! $ok ) {
				return self::no( 'TRIGGER' );
			}
			if ( ! self::gateways_enabled( array( (string) $s['gateway'] ), (array) $in['enabled'] ) ) {
				return self::no( 'GATEWAY' );
			}
		}
		if ( ! empty( $s['cancelled'] ) ) {
			return self::no( 'CANCELLED' );
		}
		if ( empty( $s['paid'] ) ) {
			return self::no( 'NOT_PAID' );
		}
		return self::preconditions( $in );
	}

	/**
	 * Preconditions.
	 *
	 * @param array<string,mixed> $in Input.
	 * @return array{create:bool,reason?:string}
	 */
	public static function preconditions( array $in ) {
		$s = $in['snapshot'];
		if ( ! empty( $in['site_changed'] ) ) {
			return self::no( 'SITE_URL_CHANGED' );
		}
		if ( ! empty( $s['cancelled'] ) ) {
			return self::no( 'CANCELLED' );
		}
		if ( 'UAH' !== $s['currency'] ) {
			return self::no( 'CURRENCY' );
		}
		$register = $in['register'];
		if ( ! $register ) {
			return self::no( 'NO_ACTIVE_REGISTER' );
		}
		if ( 'READY' !== $register['status'] ) {
			return self::no( 'REGISTER_NOT_READY' );
		}
		// A test register needs no offer: Kasa does not charge for it.
		if ( 'PRODUCTION' === $register['environment'] && ! empty( $in['offer_restricted'] ) ) {
			return self::no( 'OFFER_NOT_ACCEPTED' );
		}
		return array( 'create' => true );
	}

	/**
	 * Refusal.
	 *
	 * @param string $reason Reason.
	 * @return array{create:bool,reason:string}
	 */
	private static function no( $reason ) {
		return array(
			'create' => false,
			'reason' => $reason,
		);
	}
}
