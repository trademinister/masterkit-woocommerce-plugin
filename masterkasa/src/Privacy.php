<?php
/**
 * Customer personal data: export of the receipts of the customer's orders and removal of the name and
 * email from receipts. Fiscal documents stay: the retention period is set by art. 44 of the Tax Code
 * of Ukraine (1825 days for legal entities, 1095 for sole proprietors).
 *
 * @package MasterKasa
 */

namespace MasterKasa;

use MasterKasa\Receipts\Links;
use MasterKasa\Receipts\Money;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress exporter and eraser.
 */
final class Privacy {

	/** Orders per step. */
	const BATCH = 20;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( __CLASS__, 'on_order_anonymized' ) );
	}

	/**
	 * Exporter.
	 *
	 * @param array<string,mixed> $exporters Exporters.
	 * @return array<string,mixed>
	 */
	public static function register_exporter( $exporters ) {
		$exporters['masterkasa'] = array(
			'exporter_friendly_name' => __( 'MasterKasa fiscal receipts', 'masterkasa' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Eraser.
	 *
	 * @param array<string,mixed> $erasers Erasers.
	 * @return array<string,mixed>
	 */
	public static function register_eraser( $erasers ) {
		$erasers['masterkasa'] = array(
			'eraser_friendly_name' => __( 'MasterKasa fiscal receipts', 'masterkasa' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Orders by email, in batches.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page (from 1).
	 * @return int[]
	 */
	private static function order_ids( $email, $page ) {
		if ( ! function_exists( 'wc_get_orders' ) || ! is_email( $email ) ) {
			return array();
		}
		return array_map(
			'intval',
			(array) wc_get_orders(
				array(
					'billing_email' => $email,
					'limit'         => self::BATCH,
					'page'          => max( 1, (int) $page ),
					'return'        => 'ids',
					'type'          => 'shop_order',
				)
			)
		);
	}

	/**
	 * Receipt data of the orders.
	 *
	 * @param array<int,object> $rows Receipt rows.
	 * @return array<int,array<string,mixed>> WordPress export items.
	 */
	public static function export_items( array $rows ) {
		$items = array();
		foreach ( $rows as $r ) {
			$links = Links::of( $r );
			$data  = array(
				array(
					'name'  => __( 'Order', 'masterkasa' ),
					'value' => (string) $r->order_number,
				),
				array(
					'name'  => __( 'Receipt', 'masterkasa' ),
					'value' => 'RETURN' === $r->type ? __( 'Return receipt', 'masterkasa' ) : __( 'Sale receipt', 'masterkasa' ),
				),
				array(
					'name'  => __( 'Status', 'masterkasa' ),
					'value' => \MasterKasa\Admin\Messages::status_label( (string) $r->status ),
				),
				array(
					'name'  => __( 'Fiscal number', 'masterkasa' ),
					'value' => (string) $r->fiscal_number,
				),
				array(
					'name'  => __( 'Issued', 'masterkasa' ),
					'value' => (string) $r->issued_at,
				),
				array(
					'name'  => __( 'Total', 'masterkasa' ),
					'value' => Money::fmt2( (int) $r->total_kop ) . ' UAH',
				),
			);
			foreach ( array(
				'dpsCheck' => __( 'Check in the tax service', 'masterkasa' ),
				'public'   => __( 'Receipt for the customer', 'masterkasa' ),
			) as $k => $label ) {
				if ( ! empty( $links[ $k ] ) ) {
					$data[] = array(
						'name'  => $label,
						'value' => (string) $links[ $k ],
					);
				}
			}
			$items[] = array(
				'group_id'    => 'masterkasa-receipts',
				'group_label' => __( 'MasterKasa: fiscal receipts', 'masterkasa' ),
				'item_id'     => 'masterkasa-receipt-' . (int) $r->id,
				'data'        => $data,
			);
		}
		return $items;
	}

	/**
	 * Export.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public static function export( $email, $page = 1 ) {
		$ids  = self::order_ids( $email, $page );
		$rows = array();
		foreach ( $ids as $id ) {
			$rows = array_merge( $rows, \MasterKasa\Receipts\Repo::for_order( $id ) );
		}
		return array(
			'data' => self::export_items( $rows ),
			'done' => count( $ids ) < self::BATCH,
		);
	}

	/**
	 * Receipt body without delivery (customer email and name).
	 *
	 * @param string|null $payload JSON.
	 * @return string|null New JSON, or null if there is nothing to change.
	 */
	public static function strip_delivery( $payload ) {
		$p = json_decode( (string) $payload, true );
		if ( ! is_array( $p ) || ! array_key_exists( 'delivery', $p ) ) {
			return null;
		}
		unset( $p['delivery'] );
		return (string) wp_json_encode( $p );
	}

	/**
	 * Remove personal data from the receipts of an order.
	 *
	 * @param int $order_id Order ID.
	 * @return int Number of changed rows.
	 */
	public static function redact_order( $order_id ) {
		global $wpdb;
		$n = 0;
		foreach ( \MasterKasa\Receipts\Repo::for_order( (int) $order_id ) as $r ) {
			$fields = array();
			if ( null !== $r->customer_label ) {
				$fields['customer_label'] = null;
			}
			$payload = self::strip_delivery( $r->payload );
			if ( null !== $payload ) {
				$fields['payload'] = $payload;
			}
			if ( $fields ) {
				$wpdb->update( Store::t( 'receipts' ), $fields, array( 'id' => (int) $r->id ) );
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Eraser.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public static function erase( $email, $page = 1 ) {
		$ids      = self::order_ids( $email, $page );
		$removed  = 0;
		$retained = false;
		foreach ( $ids as $id ) {
			$removed += self::redact_order( $id );
			$retained = $retained || (bool) \MasterKasa\Receipts\Repo::for_order( $id );
		}
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => $retained,
			'messages'       => $retained ? array( __( 'MasterKasa: fiscal receipts are kept as accounting documents for the period set by the Tax Code of Ukraine (art. 44). The customer name and email are removed from them.', 'masterkasa' ) ) : array(),
			'done'           => count( $ids ) < self::BATCH,
		);
	}

	/**
	 * WooCommerce anonymizes an order: do the same for its receipts.
	 *
	 * @param mixed $order Order (WC_Order).
	 * @return void
	 */
	public static function on_order_anonymized( $order ) {
		if ( $order instanceof \WC_Order ) {
			self::redact_order( (int) $order->get_id() );
		}
	}
}
