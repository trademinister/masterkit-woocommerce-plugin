<?php
/**
 * Receipt identifier: a UUID v5 (RFC 4122) in a fixed namespace. The same order, payment and kind give the
 * same id, and Kasa returns the same operation instead of a second receipt.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

defined( 'ABSPATH' ) || exit;

/**
 * UUID v5.
 */
final class Ids {

	/** Namespace. It must never be changed. */
	const NAMESPACE_ID = '6c1c9f5e-5b0e-4d8a-9a57-2f8f4a3c7d10';

	/**
	 * UUID v5 of a name.
	 *
	 * @param string $name      Name.
	 * @param string $ns   Namespace.
	 * @return string
	 */
	public static function uuid_v5( $name, $ns = self::NAMESPACE_ID ) {
		$hash = sha1( (string) hex2bin( str_replace( '-', '', $ns ) ) . $name, true );
		$b    = substr( $hash, 0, 16 );
		$b[6] = chr( ( ord( $b[6] ) & 0x0f ) | 0x50 );
		$b[8] = chr( ( ord( $b[8] ) & 0x3f ) | 0x80 );
		$h    = bin2hex( $b );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-' . substr( $h, 12, 4 ) . '-' . substr( $h, 16, 4 ) . '-' . substr( $h, 20, 12 );
	}

	/**
	 * Receipt id. It is based on the Kasa tenant_id: the site address changes when the site moves, the
	 * organization does not; after a database restore the ids are the same.
	 *
	 * @param string $tenant     Kasa organization.
	 * @param string $order_id   WooCommerce order.
	 * @param string $payment_id Payment (get_transaction_id() or wc-order-<id>); for a refund, the WC refund id.
	 * @param string $kind       sale | return.
	 * @return string
	 */
	public static function receipt_id_for( $tenant, $order_id, $payment_id, $kind ) {
		return self::uuid_v5( implode( '|', array( (string) $tenant, (string) $order_id, (string) $payment_id, (string) $kind ) ) );
	}
}
