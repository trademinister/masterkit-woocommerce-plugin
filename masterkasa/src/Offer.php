<?php
/**
 * Kasa offer: the offer block of the GET /v1/billing response.
 *
 * { version, acceptedAt, method, context, currentVersion, currentUrl, currentEffectiveAt, acceptBy,
 * acceptRequired, restricted }. acceptRequired: there is a new version; restricted: the time to accept
 * it has passed, so Kasa rejects top-ups and new registers (409 OFFER_ACCEPT_REQUIRED) while receipts
 * keep working. Only this block is stored (the masterkasa_offer option). Balance and periods belong to
 * the Billing module.
 *
 * @package MasterKasa
 */

namespace MasterKasa;

use MasterKasa\Install\Options;
use MasterKasa\Kasa\KasaException;

defined( 'ABSPATH' ) || exit;

/**
 * Offer state.
 */
final class Offer {

	/**
	 * The offer block from the option, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function get() {
		$o = get_option( Options::OFFER );
		return is_array( $o ) && isset( $o['offer'] ) && is_array( $o['offer'] ) ? $o['offer'] : null;
	}

	/**
	 * Call GET /v1/billing and save the offer block.
	 *
	 * @return void
	 * @throws KasaException Kasa refused the request.
	 */
	public static function refresh() {
		$res = Connection::admin_client( false )->get( '/v1/billing' );
		self::save( isset( $res['offer'] ) && is_array( $res['offer'] ) ? $res['offer'] : null );
	}

	/**
	 * The same without exceptions: the offer does not get in the way of setup and receipts. Lost access is
	 * still recorded, the client catches it.
	 *
	 * @return void
	 */
	public static function refresh_quietly() {
		try {
			self::refresh();
		} catch ( KasaException $e ) {
			Events::log( 'offer.refresh_failed', array( 'code' => $e->error_code ) );
		}
	}

	/**
	 * Save the block.
	 *
	 * @param array<string,mixed>|null $offer The offer block.
	 * @return void
	 */
	public static function save( $offer ) {
		update_option(
			Options::OFFER,
			array(
				'offer'      => $offer,
				'fetched_at' => time(),
			),
			false
		);
	}

	/**
	 * Kasa answered 409 OFFER_ACCEPT_REQUIRED: mark it until the next request.
	 *
	 * @param array<string,mixed> $details The response details.
	 * @return void
	 */
	public static function mark_required( array $details ) {
		$o                   = self::get();
		$o                   = is_array( $o ) ? $o : array();
		$o['acceptRequired'] = true;
		$o['restricted']     = true;
		foreach ( array( 'currentVersion', 'currentUrl', 'acceptBy' ) as $k ) {
			if ( isset( $details[ $k ] ) ) {
				$o[ $k ] = $details[ $k ];
			}
		}
		self::save( $o );
	}
}
