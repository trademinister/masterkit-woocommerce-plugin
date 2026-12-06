<?php
/**
 * Kasa billing calls made with the site administrator key.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Billing;

use MasterKasa\Connection;
use MasterKasa\Kasa\KasaException;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper: request paths and bodies in one place.
 */
final class Client {

	/**
	 * Administrator client (without MFA: billing does not require it).
	 *
	 * @return \MasterKasa\Kasa\Client
	 * @throws KasaException The site is not connected.
	 */
	private static function kasa() {
		return Connection::admin_client( false );
	}

	/**
	 * GET /v1/billing.
	 *
	 * @return array<string,mixed>
	 * @throws KasaException Kasa error.
	 */
	public static function overview() {
		return (array) self::kasa()->get( '/v1/billing' );
	}

	/**
	 * GET /v1/billing/ledger: entries with seq > cursor in ascending order.
	 *
	 * @param string|null $cursor Cursor (the last seq read).
	 * @param int         $limit  1–500.
	 * @return array<string,mixed> entries, nextCursor.
	 * @throws KasaException Kasa error.
	 */
	public static function ledger( $cursor, $limit = 500 ) {
		$q = array( 'limit' => max( 1, min( 500, (int) $limit ) ) );
		if ( null !== $cursor && '' !== $cursor ) {
			$q['cursor'] = (string) $cursor;
		}
		return (array) self::kasa()->get( '/v1/billing/ledger', $q );
	}

	/**
	 * GET /v1/billing/periods (up to 36, newest first).
	 *
	 * @return array<int,array<string,mixed>>
	 * @throws KasaException Kasa error.
	 */
	public static function periods() {
		$res = (array) self::kasa()->get( '/v1/billing/periods' );
		return isset( $res['periods'] ) && is_array( $res['periods'] ) ? $res['periods'] : array();
	}

	/**
	 * GET /v1/billing/invoices (the last 100, newest first).
	 *
	 * @return array<int,array<string,mixed>>
	 * @throws KasaException Kasa error.
	 */
	public static function invoices() {
		$res = (array) self::kasa()->get( '/v1/billing/invoices' );
		return isset( $res['invoices'] ) && is_array( $res['invoices'] ) ? $res['invoices'] : array();
	}

	/**
	 * POST /v1/billing/invoices { amount }. Kasa does not read Idempotency-Key here: Invoices::create is the protection.
	 *
	 * @param string $amount "500.00".
	 * @return array<string,mixed> invoiceView + text.
	 * @throws KasaException Kasa error.
	 */
	public static function create_invoice( $amount ) {
		return (array) self::kasa()->post( '/v1/billing/invoices', array( 'body' => array( 'amount' => (string) $amount ) ) );
	}

	/**
	 * GET /v1/billing/invoices/:id/text.
	 *
	 * @param string $id Invoice.
	 * @return string
	 * @throws KasaException Kasa error.
	 */
	public static function invoice_text( $id ) {
		return self::kasa()->text( '/v1/billing/invoices/' . rawurlencode( (string) $id ) . '/text' );
	}

	/**
	 * GET /v1/billing/invoices/:id/qr.svg.
	 *
	 * @param string $id Invoice.
	 * @return string SVG.
	 * @throws KasaException Kasa error.
	 */
	public static function invoice_qr_svg( $id ) {
		$res = self::kasa()->binary( '/v1/billing/invoices/' . rawurlencode( (string) $id ) . '/qr.svg', array(), 'image/svg+xml' );
		return (string) $res['body'];
	}

	/**
	 * PATCH /v1/billing/settings { lowBalanceThreshold }; the response is the same overview.
	 *
	 * @param string $threshold "50.00"; "0.00" turns it off.
	 * @return array<string,mixed>
	 * @throws KasaException Kasa error.
	 */
	public static function set_threshold( $threshold ) {
		return (array) self::kasa()->patch( '/v1/billing/settings', array( 'body' => array( 'lowBalanceThreshold' => (string) $threshold ) ) );
	}
}
