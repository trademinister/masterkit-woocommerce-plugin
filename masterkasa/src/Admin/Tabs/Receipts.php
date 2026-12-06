<?php
/**
 * "Receipts" tab: the log of all order receipts (tabs, search, period, pages) and the receipt card.
 * The screen reads only the plugin tables; status and QR come through REST from admin.js after rendering.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin\Tabs;

use MasterKasa\Admin\ListTable\Receipts as Table;
use MasterKasa\Admin\Page;
use MasterKasa\Admin\Period;

defined( 'ABSPATH' ) || exit;

/**
 * Receipt log.
 */
final class Receipts {

	/**
	 * Filter from the URL.
	 *
	 * @return array{tab:string,q:string,range:array<string,mixed>,size:int,order:string}
	 */
	public static function filter() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- log filter, read only.
		$get   = static function ( $k ) {
			return isset( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : '';
		};
		$tab   = $get( 'rtab' );
		$size  = (int) $get( 'rows' );
		$order = $get( 'order' );
		$range = Period::resolve( '' !== $get( 'range' ) ? $get( 'range' ) : 'today', $get( 'from' ), $get( 'to' ), wp_timezone() );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return array(
			'tab'   => in_array( $tab, Table::TABS, true ) ? $tab : 'all',
			'q'     => mb_substr( $get( 'q' ), 0, 100 ),
			'range' => $range,
			'size'  => in_array( $size, Table::PAGE_SIZES, true ) ? $size : 25,
			'order' => 'asc' === $order ? 'asc' : 'desc',
		);
	}

	/**
	 * Renders the tab.
	 *
	 * @return void
	 */
	public static function render() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- receipt selection, read only.
		$id = isset( $_GET['receipt'] ) ? absint( $_GET['receipt'] ) : 0;
		if ( $id ) {
			ReceiptCard::render( $id );
			return;
		}
		$f     = self::filter();
		$table = new Table( $f );
		$table->prepare_items();
		echo '<h2>' . esc_html__( 'Receipt log', 'masterkasa' ) . '</h2>';
		echo '<div class="masterkasa-journal-status" data-masterkasa-status="' . esc_url( rest_url( 'masterkasa/v1/status' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '" data-scope="journal" data-every="5000" data-ids="' . esc_attr( implode( ',', self::in_flight_ids( $table->items ) ) ) . '"></div>';
		$table->views();
		echo '<form method="get" class="masterkasa-journal-filter"><input type="hidden" name="page" value="' . esc_attr( Page::SLUG ) . '"><input type="hidden" name="tab" value="receipts"><input type="hidden" name="rtab" value="' . esc_attr( $f['tab'] ) . '"><input type="hidden" name="order" value="' . esc_attr( $f['order'] ) . '">';
		echo '<div class="masterkasa-filters">';
		echo '<label>' . esc_html__( 'Search by order number or customer', 'masterkasa' ) . '<input type="search" name="q" value="' . esc_attr( $f['q'] ) . '"></label>';
		$ranges = array(
			'today'  => __( 'Today', 'masterkasa' ),
			'week'   => __( 'This week', 'masterkasa' ),
			'all'    => __( 'All time', 'masterkasa' ),
			'custom' => __( 'Custom', 'masterkasa' ),
		);
		echo '<label>' . esc_html__( 'Period', 'masterkasa' ) . '<select name="range" data-masterkasa-range="1">';
		foreach ( $ranges as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $f['range']['kind'], $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		$custom = 'custom' === $f['range']['kind'];
		echo '<label class="masterkasa-range-custom"' . ( $custom ? '' : ' hidden' ) . '>' . esc_html__( 'From', 'masterkasa' ) . '<input type="date" name="from" value="' . esc_attr( (string) $f['range']['from'] ) . '"></label>';
		echo '<label class="masterkasa-range-custom"' . ( $custom ? '' : ' hidden' ) . '>' . esc_html__( 'To', 'masterkasa' ) . '<input type="date" name="to" value="' . esc_attr( (string) $f['range']['to'] ) . '"></label>';
		echo '<label>' . esc_html__( 'Rows', 'masterkasa' ) . '<select name="rows">';
		foreach ( Table::PAGE_SIZES as $n ) {
			/* translators: %d: rows per page. */
			echo '<option value="' . esc_attr( (string) $n ) . '"' . selected( $f['size'], $n, false ) . '>' . esc_html( sprintf( __( '%d per page', 'masterkasa' ), $n ) ) . '</option>';
		}
		echo '</select></label>';
		submit_button( __( 'Filter', 'masterkasa' ), 'secondary', '', false );
		$sort = add_query_arg( 'order', 'asc' === $f['order'] ? 'desc' : 'asc', Table::base_url( $f ) );
		echo '<a class="button" href="' . esc_url( $sort ) . '" data-masterkasa-sort="' . esc_attr( $f['order'] ) . '">' . esc_html( 'asc' === $f['order'] ? __( 'Oldest first', 'masterkasa' ) : __( 'Newest first', 'masterkasa' ) ) . '</a>';
		echo '</div></form>';
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( Page::SLUG ) . '"><input type="hidden" name="tab" value="receipts">';
		foreach ( array(
			'rtab'  => $f['tab'],
			'range' => $f['range']['kind'],
			'rows'  => (string) $f['size'],
			'order' => $f['order'],
			'q'     => $f['q'],
		) as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		$table->display();
		echo '</form>';
	}

	/**
	 * IDs of receipts in progress (for status polling).
	 *
	 * @param array<int,object> $items Rows.
	 * @return int[]
	 */
	public static function in_flight_ids( array $items ) {
		$out = array();
		foreach ( $items as $r ) {
			if ( in_array( $r->status, Table::IN_FLIGHT, true ) ) {
				$out[] = (int) $r->id;
			}
		}
		return $out;
	}
}
