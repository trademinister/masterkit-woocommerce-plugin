<?php
/**
 * Receipt links in the order: the _masterkasa_receipts meta (an array, not a JSON string) and a note on
 * issuing.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

use MasterKasa\Events;
use MasterKasa\Install\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Order meta.
 */
final class Links {

	/**
	 * Links of the row.
	 *
	 * @param object $row Row.
	 * @return array<string,string>
	 */
	public static function of( $row ) {
		$l = json_decode( (string) $row->links, true );
		return is_array( $l ) ? $l : array();
	}

	/**
	 * Writes the order meta: issued receipts (ISSUED) by row ID.
	 *
	 * @param int $order_id Order.
	 * @return void
	 */
	public static function refresh_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$out = array();
		foreach ( Repo::for_order( $order_id ) as $r ) {
			if ( 'ISSUED' !== $r->status ) {
				continue;
			}
			$links = self::of( $r );
			$out[] = array(
				'type'         => 'SALE' === $r->type ? 'sale' : 'return',
				'fiscalNumber' => (string) $r->fiscal_number,
				'issuedAt'     => $r->issued_at ? gmdate( DATE_ATOM, (int) strtotime( $r->issued_at . ' UTC' ) ) : null,
				'sum'          => Money::fmt2( (int) $r->total_kop ),
				'test'         => 'LOCAL' === $r->register_env,
				'dpsCheck'     => isset( $links['dpsCheck'] ) ? (string) $links['dpsCheck'] : null,
				'publicUrl'    => isset( $links['public'] ) ? (string) $links['public'] : null,
			);
		}
		if ( $out ) {
			$order->update_meta_data( Options::ORDER_META_RECEIPTS, $out );
		} else {
			$order->delete_meta_data( Options::ORDER_META_RECEIPTS );
		}
		$order->save();
		Events::log(
			'order.link_written',
			array(
				'orderId'  => (string) $order_id,
				'receipts' => count( $out ),
			)
		);
	}

	/**
	 * Receipt issued: the meta and a note (number, sum, the "Check in the tax service" link).
	 *
	 * @param object $row Row.
	 * @return void
	 */
	public static function on_issued( $row ) {
		self::refresh_order( (int) $row->order_id );
		$order = wc_get_order( (int) $row->order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$links = self::of( $row );
		$text  = sprintf(
			/* translators: 1: receipt kind, 2: fiscal number, 3: sum. */
			__( 'MasterKasa: %1$s %2$s for %3$s UAH issued.', 'masterkasa' ),
			'SALE' === $row->type ? __( 'fiscal receipt', 'masterkasa' ) : __( 'return receipt', 'masterkasa' ),
			(string) $row->fiscal_number,
			Money::fmt2( (int) $row->total_kop )
		);
		if ( 'LOCAL' === $row->register_env ) {
			$text .= ' ' . __( 'Test register: the receipt is not fiscal.', 'masterkasa' );
		}
		if ( ! empty( $links['dpsCheck'] ) ) {
			$text .= ' ' . sprintf(
				/* translators: %s: URL of the tax service check page. */
				__( 'Check in the tax service: %s', 'masterkasa' ),
				esc_url_raw( (string) $links['dpsCheck'] )
			);
		}
		$order->add_order_note( $text );
	}
}
