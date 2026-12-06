<?php
/**
 * Receipt card: tape and QR | status and details, error, "What to fix", excise stamps,
 * sale ↔ returns link, line item details, history (all events are translated).
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin\Tabs;

use MasterKasa\Admin\ListTable\Receipts as Table;
use MasterKasa\Admin\Messages;
use MasterKasa\Admin\Orders;
use MasterKasa\Admin\Page;
use MasterKasa\Receipts\Links;
use MasterKasa\Receipts\Money;
use MasterKasa\Receipts\Repo;
use MasterKasa\Receipts\Tape;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Receipt card.
 */
final class ReceiptCard {

	/** Number of events in the history. */
	const EVENTS = 30;

	/**
	 * What to fix: issues from 422 RECEIPT_REQUISITES_MISSING, up to 50.
	 *
	 * @param object $r Row.
	 * @return array<int,string> Ready-made lines.
	 */
	public static function issues( $r ) {
		$d       = Store::json( $r->error_details );
		$payload = Store::json( $r->payload );
		$out     = array();
		foreach ( array_slice( isset( $d['issues'] ) && is_array( $d['issues'] ) ? $d['issues'] : array(), 0, 50 ) as $i ) {
			if ( ! is_array( $i ) ) {
				continue;
			}
			$path = isset( $i['path'] ) ? (string) $i['path'] : '';
			$msg  = isset( $i['message'] ) ? (string) $i['message'] : '';
			if ( preg_match( '/^items\[(\d+)\]/', $path, $m ) && isset( $payload['items'][ (int) $m[1] ]['name'] ) ) {
				/* translators: 1: line name, 2: what is wrong. */
				$out[] = sprintf( __( 'Line «%1$s»: %2$s', 'masterkasa' ), (string) $payload['items'][ (int) $m[1] ]['name'], $msg );
			} elseif ( preg_match( '/^payments\[(\d+)\]/', $path, $m ) ) {
				/* translators: 1: payment number, 2: what is wrong. */
				$out[] = sprintf( __( 'Payment %1$d: %2$s', 'masterkasa' ), (int) $m[1] + 1, $msg );
			} else {
				$out[] = $msg;
			}
		}
		return $out;
	}

	/**
	 * History event in words (all receipt events).
	 *
	 * @param string              $event   Event.
	 * @param array<string,mixed> $payload Data.
	 * @return string
	 */
	public static function event_label( $event, array $payload ) {
		$e = preg_replace( '/^receipt\./', '', $event );
		$t = array(
			'pending'         => __( 'Queued', 'masterkasa' ),
			'submitted'       => __( 'Kasa accepted the receipt for signing', 'masterkasa' ),
			'issued'          => __( 'Receipt issued', 'masterkasa' ),
			'failed'          => __( 'Receipt not issued', 'masterkasa' ),
			'skipped'         => __( 'Receipt skipped', 'masterkasa' ),
			'retry'           => __( 'Kasa did not answer — will try again', 'masterkasa' ),
			'reconcile'       => __( 'Result unknown — checking with Kasa', 'masterkasa' ),
			'needs_review'    => __( 'Needs review', 'masterkasa' ),
			'waiting_funds'   => __( 'Waiting for a top-up of the Kasa balance', 'masterkasa' ),
			'retried'         => __( 'Sent again', 'masterkasa' ),
			'retry_refused'   => __( 'Kasa did not allow a retry', 'masterkasa' ),
			'delivery_queued' => __( 'Receipt queued for email to the customer', 'masterkasa' ),
			'delivered'       => __( 'Receipt emailed to the customer', 'masterkasa' ),
			'delivery_failed' => __( 'Receipt not emailed to the customer', 'masterkasa' ),
		);
		if ( 'order.converted' === $event ) {
			/* translators: 1: currency code, 2: NBU rate, 3: settlement date. */
			return sprintf( __( 'Converted from %1$s at the NBU rate %2$s for %3$s', 'masterkasa' ), (string) ( $payload['currency'] ?? '' ), (string) ( $payload['rate'] ?? '' ), (string) ( $payload['date'] ?? '' ) );
		}
		$label = isset( $t[ $e ] ) ? $t[ $e ] : $event;
		$code  = isset( $payload['code'] ) && is_string( $payload['code'] ) ? $payload['code'] : '';
		if ( 'DELIVERY_CHANNEL_NOT_CONFIGURED' === $code ) {
			return $label . ' — ' . __( 'email delivery is not set up in MasterKit Kasa', 'masterkasa' );
		}
		if ( 'skipped' === $e && ! empty( $payload['reason'] ) ) {
			return $label . ' — ' . Messages::skip_label( (string) $payload['reason'] );
		}
		if ( '' !== $code ) {
			$text = Messages::text( $code );
			return $label . ' — ' . ( null !== $text ? $text : $code );
		}
		return $label;
	}

	/**
	 * Receipt card.
	 *
	 * @param int $id Row in receipts.
	 * @return void
	 */
	public static function render( $id ) {
		global $wpdb;
		$r = Repo::get( (int) $id );
		echo '<p><a href="' . esc_url( Page::url( 'receipts' ) ) . '">← ' . esc_html__( 'Receipt log', 'masterkasa' ) . '</a></p>';
		// A test receipt (order_id = 0) opens the card too: "Print a test receipt" leads here.
		if ( ! $r ) {
			echo '<p>' . esc_html__( 'Receipt not found', 'masterkasa' ) . '</p>';
			return;
		}
		$links  = Links::of( $r );
		$issued = 'ISSUED' === $r->status;
		$reg    = $r->register_id ? Store::get( 'registers', (int) $r->register_id ) : null;
		/* translators: %s: order number. */
		echo '<h2>' . esc_html( sprintf( __( 'Receipt %s', 'masterkasa' ), $r->order_number ) ) . '</h2>';
		echo '<div class="masterkasa-card masterkasa-receipt-layout" data-masterkasa-status="' . esc_url( rest_url( 'masterkasa/v1/status' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '" data-scope="card" data-ids="' . esc_attr( (string) $r->id ) . '" data-status="' . esc_attr( (string) $r->status ) . '">';
		echo '<section class="masterkasa-card-tape"><h3>' . esc_html__( 'Receipt tape', 'masterkasa' );
		if ( $issued && ! empty( $links['public'] ) ) {
			echo ' <a class="button button-small" href="' . esc_url( (string) $links['public'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Public link for the customer', 'masterkasa' ) . '</a> <button type="button" class="button button-small" data-masterkasa-copy-text="' . esc_attr( (string) $links['public'] ) . '" data-copied="' . esc_attr__( 'Copied', 'masterkasa' ) . '">' . esc_html__( 'Copy', 'masterkasa' ) . '</button>';
		}
		echo '</h3>';
		if ( $issued && $r->tape_text ) {
			echo '<div class="masterkasa-tape-wrap" data-masterkasa-qr="' . esc_url( rest_url( 'masterkasa/v1/receipts/' . (int) $r->id . '/qr' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '" data-public="' . esc_attr( __( 'Receipt online', 'masterkasa' ) ) . '" data-dps="' . esc_attr( __( 'Check the receipt with the tax service', 'masterkasa' ) ) . '" data-fallback="' . esc_url( ! empty( $links['dpsCheck'] ) ? (string) $links['dpsCheck'] : '' ) . '">';
			echo Tape::svg( (string) $r->tape_text, true, __( 'Check the receipt with the tax service', 'masterkasa' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG is built by Tape::svg(), every value is escaped there.
			echo '</div>';
		} else {
			echo '<p class="description">' . esc_html( in_array( $r->status, Table::IN_FLIGHT, true ) ? __( 'Printing…', 'masterkasa' ) : __( 'The tape will appear once the receipt is issued.', 'masterkasa' ) ) . '</p>';
		}
		if ( $issued && ! empty( $links['dpsCheck'] ) ) {
			echo '<p><a href="' . esc_url( (string) $links['dpsCheck'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Check in the tax cabinet', 'masterkasa' ) . '</a></p>';
		}
		echo '</section><div class="masterkasa-card-side">';
		self::render_status( $r, $reg );
		self::render_links( $r );
		echo '</div></div>';
		self::render_items( $r );
		$events = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE receipt_id = %s ORDER BY id DESC LIMIT %d', Store::t( 'events' ), (string) $r->receipt_id, self::EVENTS ) );
		echo '<h3>' . esc_html__( 'History', 'masterkasa' ) . '</h3><table class="widefat striped masterkasa-history"><tbody>';
		foreach ( is_array( $events ) ? $events : array() as $ev ) {
			echo '<tr data-event="' . esc_attr( (string) $ev->event ) . '"><td class="masterkasa-col-label">' . esc_html( Page::date( $ev->created_at ) ) . '</td><td>' . esc_html( self::event_label( (string) $ev->event, Store::json( $ev->payload ) ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Status and details, error, what to fix, "Try again", stamps.
	 *
	 * @param object      $r   Row.
	 * @param object|null $reg Register.
	 * @return void
	 */
	private static function render_status( $r, $reg ) {
		echo '<section class="masterkasa-card-status"><h3>' . esc_html( 'RETURN' === $r->type ? __( 'Return receipt', 'masterkasa' ) : __( 'Sale receipt', 'masterkasa' ) ) . '</h3><p>' . Table::chip( $r ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chip() escapes.
		if ( $r->skip_reason ) {
			echo '<p>' . esc_html( Messages::skip_label( (string) $r->skip_reason ) ) . '</p>';
		}
		$mode = (string) $r->fiscalization_mode;
		$rows = array(
			__( 'Total', 'masterkasa' )         => Money::fmt2( (int) $r->total_kop ) . ' ' . __( 'UAH', 'masterkasa' ),
			__( 'Fiscal number', 'masterkasa' ) => $r->fiscal_number ? (string) $r->fiscal_number : '—',
			__( 'Local number', 'masterkasa' )  => $r->local_number ? (string) $r->local_number : '—',
			__( 'Issued', 'masterkasa' )        => Page::date( $r->issued_at ),
			__( 'Mode', 'masterkasa' )          => 'offline' === $mode ? __( 'Offline (will be delivered)', 'masterkasa' ) : ( '' !== $mode ? __( 'Online', 'masterkasa' ) : '—' ),
			__( 'Register', 'masterkasa' )      => $reg ? $reg->name . ' · ' . $reg->fiscal_number : '—',
			__( 'Payment', 'masterkasa' )       => $r->gateway ? (string) $r->gateway : '—',
		);
		$fx   = Repo::payload( $r );
		$fx   = isset( $fx['fx'] ) && is_array( $fx['fx'] ) ? $fx['fx'] : null;
		if ( $fx ) {
			// Order in a foreign currency: the source amount and the NBU rate at which the receipt is in hryvnias.
			$source = isset( $fx['source_total_kop'] ) ? (int) $fx['source_total_kop'] : ( isset( $fx['source_kop'] ) ? (int) $fx['source_kop'] : null );
			if ( null !== $source ) {
				$rows[ __( 'Order amount', 'masterkasa' ) ] = Money::fmt2( $source ) . ' ' . (string) $fx['currency'];
			}
			/* translators: 1: currency code, 2: rate in hryvnias, 3: settlement date. */
			$rows[ __( 'NBU rate', 'masterkasa' ) ] = sprintf( __( '1 %1$s = %2$s UAH on %3$s', 'masterkasa' ), (string) $fx['currency'], \MasterKasa\Receipts\Fx::format_rate( (int) $fx['rate_micro'] ), (string) $fx['date'] );
		}
		echo '<table class="widefat striped"><tbody>';
		foreach ( $rows as $k => $v ) {
			echo '<tr><th scope="row">' . esc_html( $k ) . '</th><td>' . esc_html( $v ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $r->last_error && 'ISSUED' !== $r->status ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Last error', 'masterkasa' ) . ':</strong> ' . esc_html( (string) $r->last_error ) . '</p></div>';
		}
		$issues = self::issues( $r );
		if ( $issues ) {
			echo '<div class="notice notice-error inline masterkasa-issues"><p><strong>' . esc_html__( 'What to fix', 'masterkasa' ) . '</strong></p><ul class="masterkasa-list">';
			foreach ( $issues as $i ) {
				echo '<li>' . esc_html( $i ) . '</li>';
			}
			echo '</ul></div>';
		}
		if ( 'SKIPPED' === $r->status && 'EXCISE_LABELS_REQUIRED' === $r->skip_reason ) {
			Orders::render_excise( $r, 'card:' . (int) $r->id );
		} elseif ( in_array( $r->status, array( 'FAILED', 'RECONCILE', 'SKIPPED', 'WAITING_FUNDS' ), true ) ) {
			echo '<p>' . Table::actions( $r, 'card:' . (int) $r->id ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- actions() escapes.
		}
		echo '</section>';
	}

	/**
	 * Sale ↔ returns.
	 *
	 * @param object $r Row.
	 * @return void
	 */
	private static function render_links( $r ) {
		global $wpdb;
		if ( 'RETURN' === $r->type && $r->sale_receipt_id ) {
			$sale = Repo::by_receipt_id( (string) $r->sale_receipt_id );
			if ( $sale ) {
				echo '<h3>' . esc_html__( 'Sale receipt', 'masterkasa' ) . '</h3><p><a href="' . esc_url( Page::url( 'receipts', array( 'receipt' => (int) $sale->id ) ) ) . '">' . esc_html( (string) $sale->order_number ) . '</a></p>';
			}
			return;
		}
		$returns = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE type = %s AND sale_receipt_id = %s ORDER BY id', Store::t( 'receipts' ), 'RETURN', (string) $r->receipt_id ) );
		if ( $returns ) {
			echo '<h3>' . esc_html__( 'Return receipts', 'masterkasa' ) . '</h3><ul>';
			foreach ( $returns as $x ) {
				echo '<li><a href="' . esc_url( Page::url( 'receipts', array( 'receipt' => (int) $x->id ) ) ) . '">' . esc_html( Money::fmt2( (int) $x->total_kop ) . ' ' . __( 'UAH', 'masterkasa' ) ) . '</a> ' . Table::chip( $x ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chip() escapes.
			}
			echo '</ul>';
		}
	}

	/**
	 * Line item details.
	 *
	 * @param object $r Row.
	 * @return void
	 */
	private static function render_items( $r ) {
		$p     = Store::json( $r->payload );
		$items = isset( $p['items'] ) && is_array( $p['items'] ) ? $p['items'] : array();
		if ( ! $items ) {
			return;
		}
		echo '<h3>' . esc_html__( 'Line item details', 'masterkasa' ) . '</h3><p class="description">' . esc_html__( 'What went into the tax document. An empty field means the detail is missing on the product or switched off in settings.', 'masterkasa' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Product', 'masterkasa' ) . '</th><th>' . esc_html__( 'Product code', 'masterkasa' ) . '</th><th>' . esc_html__( 'UKTZED', 'masterkasa' ) . '</th><th>' . esc_html__( 'Barcode', 'masterkasa' ) . '</th></tr></thead><tbody>';
		foreach ( $items as $i ) {
			echo '<tr>';
			foreach ( array( 'name', 'code', 'uktzed', 'barcode' ) as $k ) {
				echo '<td>' . esc_html( isset( $i[ $k ] ) && '' !== (string) $i[ $k ] ? (string) $i[ $k ] : '—' ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}
}
