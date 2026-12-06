<?php
/**
 * Receipt links for the customer: in the WooCommerce "Processing" and "Completed" emails (setting
 * link_in_emails) and on the order page in "My account" (link_in_account). Only issued receipts from the
 * _masterkasa_receipts meta; test receipts are not shown.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

use MasterKasa\Install\Options;
use MasterKasa\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Links for the customer.
 */
final class CustomerLinks {

	/** Emails the link is added to. */
	const EMAILS = array( 'customer_processing_order', 'customer_completed_order' );

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_email_order_meta', array( __CLASS__, 'email' ), 20, 4 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'account' ), 20 );
	}

	/**
	 * Issued fiscal receipts of the order that have links.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<int,array<string,mixed>>
	 */
	public static function receipts( $order ) {
		$meta = $order->get_meta( Options::ORDER_META_RECEIPTS );
		$out  = array();
		foreach ( is_array( $meta ) ? $meta : array() as $r ) {
			if ( is_array( $r ) && empty( $r['test'] ) && ( ! empty( $r['publicUrl'] ) || ! empty( $r['dpsCheck'] ) ) ) {
				$out[] = $r;
			}
		}
		return $out;
	}

	/**
	 * Link lines of one receipt.
	 *
	 * @param array<string,mixed> $r Receipt from the meta.
	 * @return array<int,array{0:string,1:string}> Label, URL.
	 */
	private static function lines( array $r ) {
		/* translators: %s: fiscal receipt number. */
		$title = 'return' === ( isset( $r['type'] ) ? $r['type'] : '' ) ? sprintf( __( 'Return receipt %s', 'masterkasa' ), (string) $r['fiscalNumber'] ) : sprintf( /* translators: %s: fiscal receipt number. */ __( 'Fiscal receipt %s', 'masterkasa' ), (string) $r['fiscalNumber'] );
		$out   = array();
		if ( ! empty( $r['publicUrl'] ) ) {
			$out[] = array( $title, (string) $r['publicUrl'] );
		}
		if ( ! empty( $r['dpsCheck'] ) ) {
			$out[] = array( __( 'Check in the tax service', 'masterkasa' ), (string) $r['dpsCheck'] );
		}
		return $out;
	}

	/**
	 * Block in the email.
	 *
	 * @param mixed $order         Order (WC_Order).
	 * @param bool  $sent_to_admin Email to the administrator.
	 * @param bool  $plain_text    Plain text email.
	 * @param mixed $email         WC email object.
	 * @return void
	 */
	public static function email( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		if ( $sent_to_admin || true !== Settings::get( 'link_in_emails' ) || ! $order instanceof \WC_Order ) {
			return;
		}
		if ( ! is_object( $email ) || ! isset( $email->id ) || ! in_array( $email->id, self::EMAILS, true ) ) {
			return;
		}
		$receipts = self::receipts( $order );
		if ( ! $receipts ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . esc_html( mb_strtoupper( __( 'Fiscal receipt', 'masterkasa' ) ) ) . "\n";
			foreach ( $receipts as $r ) {
				foreach ( self::lines( $r ) as $l ) {
					echo esc_html( $l[0] ) . ': ' . esc_url_raw( $l[1] ) . "\n";
				}
			}
			echo "\n";
			return;
		}
		echo '<h2>' . esc_html__( 'Fiscal receipt', 'masterkasa' ) . '</h2><ul class="masterkasa-customer-receipts">';
		foreach ( $receipts as $r ) {
			foreach ( self::lines( $r ) as $l ) {
				echo '<li><a href="' . esc_url( $l[1] ) . '">' . esc_html( $l[0] ) . '</a></li>';
			}
		}
		echo '</ul>';
	}

	/**
	 * Block on the customer's order page ("My account" and the "Thank you" page).
	 *
	 * @param mixed $order Order (WC_Order).
	 * @return void
	 */
	public static function account( $order ) {
		if ( true !== Settings::get( 'link_in_account' ) || ! $order instanceof \WC_Order ) {
			return;
		}
		$receipts = self::receipts( $order );
		if ( ! $receipts ) {
			return;
		}
		echo '<section class="masterkasa-customer-receipts"><h2>' . esc_html__( 'Fiscal receipt', 'masterkasa' ) . '</h2><ul>';
		foreach ( $receipts as $r ) {
			foreach ( self::lines( $r ) as $l ) {
				echo '<li><a href="' . esc_url( $l[1] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $l[0] ) . '</a></li>';
			}
		}
		echo '</ul></section>';
	}
}
