<?php
/**
 * Receipts in WooCommerce orders: the "PRRO receipt" column, the "Create PRRO receipt" bulk action, the "Without receipt"
 * filter and the "PRRO receipt" meta box. Both hook sets: HPOS (woocommerce_page_wc-orders) and posts (shop_order).
 * All buttons go through admin-post.php with a nonce and manage_woocommerce; they return to the order with a message.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin;

use MasterKasa\Install\Options;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Receipts\Links;
use MasterKasa\Receipts\Money;
use MasterKasa\Receipts\Pipeline;
use MasterKasa\Receipts\Processor;
use MasterKasa\Receipts\Queue;
use MasterKasa\Receipts\Repo;

defined( 'ABSPATH' ) || exit;

/**
 * Orders.
 */
final class Orders {

	/** Column. */
	const COLUMN = 'masterkasa_receipt';

	/** Bulk action. */
	const BULK = 'masterkasa_fiscalize';

	/** Maximum number of orders at a time. */
	const BULK_MAX = 100;

	/** List filter. */
	const FILTER = 'masterkasa_no_receipt';

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function init() {
		// Order list: HPOS and posts.
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'column_hpos' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'column_post' ), 10, 2 );
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_filter( 'bulk_actions-edit-shop_order', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_action( 'woocommerce_order_list_table_restrict_manage_orders', array( __CLASS__, 'filter_select' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'filter_select_posts' ) );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( __CLASS__, 'filter_hpos' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_posts' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		// Meta box.
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_box' ) );
		foreach ( array( 'fiscalize', 'retry', 'returns', 'excise' ) as $a ) {
			add_action( 'admin_post_masterkasa_order_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
	}

	// ── List ───────────────────────────────────────────────────────────────

	/**
	 * "PRRO receipt" column after the status.
	 *
	 * @param array<string,string> $columns Columns.
	 * @return array<string,string>
	 */
	public static function columns( $columns ) {
		$out = array();
		foreach ( $columns as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'order_status' === $k ) {
				$out[ self::COLUMN ] = __( 'PRRO receipt', 'masterkasa' );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( 'PRRO receipt', 'masterkasa' );
		}
		return $out;
	}

	/**
	 * HPOS cell.
	 *
	 * @param string $column Column.
	 * @param mixed  $order  Order (WC_Order).
	 * @return void
	 */
	public static function column_hpos( $column, $order ) {
		if ( self::COLUMN === $column && $order instanceof \WC_Order ) {
			self::cell( $order );
		}
	}

	/**
	 * Cell (posts).
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Order.
	 * @return void
	 */
	public static function column_post( $column, $post_id ) {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$order = wc_get_order( $post_id );
		if ( $order instanceof \WC_Order ) {
			self::cell( $order );
		}
	}

	/**
	 * Cell: sale receipt status, reason, buttons.
	 *
	 * @param \WC_Order $order Order.
	 * @return void
	 */
	private static function cell( $order ) {
		$sale = Repo::find( (int) $order->get_id(), 'SALE' );
		if ( ! $sale ) {
			echo '<span class="description">' . esc_html( Messages::status_label( 'NONE' ) ) . '</span> ';
			echo '<a class="button button-small" href="' . esc_url( self::action_url( 'fiscalize', array( 'order' => $order->get_id() ) ) ) . '">' . esc_html__( 'Fiscalize', 'masterkasa' ) . '</a>';
			return;
		}
		echo '<mark class="order-status masterkasa-status-' . esc_attr( strtolower( (string) $sale->status ) ) . '"><span>' . esc_html( Messages::status_label( (string) $sale->status ) ) . '</span></mark>';
		if ( 'ISSUED' === $sale->status && $sale->fiscal_number ) {
			echo '<br><small>' . esc_html( (string) $sale->fiscal_number ) . ( 'LOCAL' === $sale->register_env ? ' · ' . esc_html__( 'test', 'masterkasa' ) : '' ) . '</small>';
		}
		if ( 'SKIPPED' === $sale->status && $sale->skip_reason ) {
			echo '<br><small>' . esc_html( Messages::skip_label( (string) $sale->skip_reason ) ) . '</small>';
		}
		if ( in_array( $sale->status, array( 'SKIPPED', 'FAILED' ), true ) ) {
			echo '<br><a class="button button-small" href="' . esc_url( self::action_url( 'fiscalize', array( 'order' => $order->get_id() ) ) ) . '">' . esc_html__( 'Fiscalize', 'masterkasa' ) . '</a>';
		}
		if ( 'ISSUED' === $sale->status && $order->get_refunds() && self::refunds_without_receipt( $order ) ) {
			echo '<br><a class="button button-small" href="' . esc_url( self::action_url( 'returns', array( 'order' => $order->get_id() ) ) ) . '">' . esc_html__( 'Return receipt', 'masterkasa' ) . '</a>';
		}
	}

	/**
	 * There are WC refunds without a return receipt row.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private static function refunds_without_receipt( $order ) {
		foreach ( $order->get_refunds() as $refund ) {
			if ( ! Repo::find( (int) $order->get_id(), 'RETURN', (int) $refund->get_id() ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Bulk action.
	 *
	 * @param array<string,string> $actions Actions.
	 * @return array<string,string>
	 */
	public static function bulk_actions( $actions ) {
		$actions[ self::BULK ] = __( 'Create PRRO receipt', 'masterkasa' );
		return $actions;
	}

	/**
	 * Handles the bulk action: ≤100 orders are queued, more are refused with a message.
	 *
	 * @param string $redirect Return URL.
	 * @param string $action   Action.
	 * @param int[]  $ids      Orders.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( self::BULK !== $action || ! current_user_can( Page::CAP ) ) {
			return $redirect;
		}
		$ids = array_map( 'intval', (array) $ids );
		if ( count( $ids ) > self::BULK_MAX ) {
			return add_query_arg( 'masterkasa_bulk', 'too_many', $redirect );
		}
		foreach ( $ids as $id ) {
			Queue::enqueue_order( $id, 'manual' );
		}
		return add_query_arg( 'masterkasa_bulk', (string) count( $ids ), $redirect );
	}

	/**
	 * Filter select (HPOS).
	 *
	 * @return void
	 */
	public static function filter_select() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter, read only.
		$on = isset( $_GET[ self::FILTER ] ) && '1' === $_GET[ self::FILTER ];
		echo '<select name="' . esc_attr( self::FILTER ) . '"><option value="">' . esc_html__( 'All receipts', 'masterkasa' ) . '</option><option value="1"' . selected( $on, true, false ) . '>' . esc_html__( 'Without receipt', 'masterkasa' ) . '</option></select>';
	}

	/**
	 * Filter select (posts).
	 *
	 * @param string $post_type Type.
	 * @return void
	 */
	public static function filter_select_posts( $post_type ) {
		if ( 'shop_order' === $post_type ) {
			self::filter_select();
		}
	}

	/**
	 * "Without receipt": money received (processing, completed), no issued receipt (no meta).
	 *
	 * @param array<string,mixed> $args WC query.
	 * @return array<string,mixed>
	 */
	public static function filter_hpos( $args ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter, read only.
		if ( isset( $_GET[ self::FILTER ] ) && '1' === $_GET[ self::FILTER ] ) {
			$args['status']       = array( 'wc-processing', 'wc-completed' );
			$args['meta_query']   = isset( $args['meta_query'] ) ? (array) $args['meta_query'] : array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- filter by presence of the receipt meta.
			$args['meta_query'][] = array(
				'key'     => Options::ORDER_META_RECEIPTS,
				'compare' => 'NOT EXISTS',
			);
		}
		return $args;
	}

	/**
	 * "Without receipt" for posts.
	 *
	 * @param \WP_Query $q Query.
	 * @return void
	 */
	public static function filter_posts( $q ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter, read only.
		if ( ! is_admin() || ! $q->is_main_query() || 'shop_order' !== $q->get( 'post_type' ) || ! isset( $_GET[ self::FILTER ] ) || '1' !== $_GET[ self::FILTER ] ) {
			return;
		}
		$q->set( 'post_status', array( 'wc-processing', 'wc-completed' ) );
		$q->set(
			'meta_query', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- filter by presence of the receipt meta.
			array(
				array(
					'key'     => Options::ORDER_META_RECEIPTS,
					'compare' => 'NOT EXISTS',
				),
			)
		);
	}

	/**
	 * Messages on the order screens: the bulk action and the result of the meta box buttons.
	 *
	 * @return void
	 */
	public static function notices() {
		if ( ! current_user_can( Page::CAP ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- bulk action result, display only.
		$bulk = isset( $_GET['masterkasa_bulk'] ) ? sanitize_key( wp_unslash( $_GET['masterkasa_bulk'] ) ) : '';
		if ( 'too_many' === $bulk ) {
			/* translators: %d: max number of orders. */
			echo '<div class="notice notice-error"><p>' . esc_html( sprintf( __( 'MasterKasa: select at most %d orders at a time.', 'masterkasa' ), self::BULK_MAX ) ) . '</p></div>';
		} elseif ( '' !== $bulk && ctype_digit( $bulk ) ) {
			/* translators: %d: number of orders. */
			echo '<div class="notice notice-success"><p>' . esc_html( sprintf( __( 'MasterKasa: %d orders are queued for receipts. Refresh the list in a minute.', 'masterkasa' ), (int) $bulk ) ) . '</p></div>';
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && in_array( $screen->id, array( 'shop_order', function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'woocommerce_page_wc-orders' ), true ) ) {
			$key    = Options::NOTICE_TRANSIENT_PREFIX . get_current_user_id();
			$notice = get_transient( $key );
			if ( is_array( $notice ) && ! empty( $notice['message'] ) ) {
				delete_transient( $key );
				$type = in_array( $notice['type'], array( 'success', 'error', 'warning', 'info' ), true ) ? $notice['type'] : 'info';
				echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( (string) $notice['message'] ) . '</p></div>';
			}
		}
	}

	// ── Meta box ───────────────────────────────────────────────────────────

	/**
	 * "PRRO receipt" meta box on the order screen (HPOS and posts).
	 *
	 * @return void
	 */
	public static function meta_box() {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'masterkasa-receipts', __( 'PRRO receipt', 'masterkasa' ), array( __CLASS__, 'render_box' ), $screen, 'side', 'high' );
	}

	/**
	 * Button URL.
	 *
	 * @param string               $action Action without the prefix.
	 * @param array<string,scalar> $args   Parameters.
	 * @return string
	 */
	private static function action_url( $action, array $args ) {
		return wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'masterkasa_order_' . $action ), $args ), admin_url( 'admin-post.php' ) ), 'masterkasa_order_' . $action );
	}

	/**
	 * Meta box.
	 *
	 * @param mixed $post_or_order Post or order.
	 * @return void
	 */
	public static function render_box( $post_or_order ) {
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( is_object( $post_or_order ) && isset( $post_or_order->ID ) ? $post_or_order->ID : 0 );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$rows = Repo::for_order( (int) $order->get_id() );
		$sale = Repo::find( (int) $order->get_id(), 'SALE' );
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No receipt for this order yet.', 'masterkasa' ) . '</p>';
		}
		foreach ( $rows as $r ) {
			self::render_row( $r );
		}
		echo '<p>';
		if ( ! $sale || in_array( $sale->status, array( 'SKIPPED', 'FAILED' ), true ) ) {
			echo '<a class="button button-primary" href="' . esc_url( self::action_url( 'fiscalize', array( 'order' => $order->get_id() ) ) ) . '">' . esc_html__( 'Fiscalize', 'masterkasa' ) . '</a> ';
		}
		if ( $sale && 'ISSUED' === $sale->status && self::refunds_without_receipt( $order ) ) {
			echo '<a class="button" href="' . esc_url( self::action_url( 'returns', array( 'order' => $order->get_id() ) ) ) . '">' . esc_html__( 'Return receipt', 'masterkasa' ) . '</a>';
		}
		echo '</p>';
	}

	/**
	 * Receipt row in the meta box.
	 *
	 * @param object $r Row.
	 * @return void
	 */
	private static function render_row( $r ) {
		$links = Links::of( $r );
		echo '<div class="masterkasa-receipt masterkasa-receipt-row" data-status="' . esc_attr( (string) $r->status ) . '">';
		echo '<p><strong>' . esc_html( 'SALE' === $r->type ? __( 'Sale', 'masterkasa' ) : __( 'Return', 'masterkasa' ) ) . '</strong> · ' . esc_html( Money::fmt2( (int) $r->total_kop ) ) . ' ' . esc_html__( 'UAH', 'masterkasa' ) . '<br>';
		echo '<span class="masterkasa-status">' . esc_html( Messages::status_label( (string) $r->status ) ) . '</span>';
		if ( 'LOCAL' === $r->register_env ) {
			echo ' · ' . esc_html__( 'test register, not fiscal', 'masterkasa' );
		}
		echo '</p>';
		if ( 'ISSUED' === $r->status ) {
			/* translators: %s: fiscal number. */
			echo '<p>' . esc_html( sprintf( __( 'Receipt number: %s', 'masterkasa' ), (string) $r->fiscal_number ) ) . '<br>' . esc_html( Page::date( $r->issued_at ) ) . '</p><p>';
			if ( ! empty( $links['dpsCheck'] ) ) {
				echo '<a href="' . esc_url( (string) $links['dpsCheck'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Check in the tax service', 'masterkasa' ) . '</a><br>';
			}
			if ( ! empty( $links['public'] ) ) {
				echo '<a href="' . esc_url( (string) $links['public'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Receipt for the customer', 'masterkasa' ) . '</a>';
			}
			echo '</p>';
			if ( $r->tape_text ) {
				echo '<details><summary>' . esc_html__( 'Receipt tape', 'masterkasa' ) . '</summary><pre class="masterkasa-tape-text">' . esc_html( (string) $r->tape_text ) . '</pre></details>';
			}
		}
		if ( 'SKIPPED' === $r->status && $r->skip_reason ) {
			echo '<p>' . esc_html( Messages::skip_label( (string) $r->skip_reason ) ) . '</p>';
		}
		if ( in_array( $r->status, array( 'FAILED', 'RECONCILE', 'WAITING_FUNDS', 'PENDING', 'WAITING_SHIFT' ), true ) && $r->last_error ) {
			echo '<p class="masterkasa-error-text">' . esc_html( (string) $r->last_error ) . '</p>';
		}
		if ( 'FAILED' === $r->status && $r->error_details ) {
			$d = json_decode( (string) $r->error_details, true );
			if ( is_array( $d ) && ! empty( $d['issues'] ) && is_array( $d['issues'] ) ) {
				echo '<p><strong>' . esc_html__( 'What to fix', 'masterkasa' ) . '</strong></p><ul class="masterkasa-list">';
				foreach ( $d['issues'] as $issue ) {
					echo '<li>' . esc_html( is_array( $issue ) && isset( $issue['message'] ) ? (string) $issue['message'] : wp_json_encode( $issue ) ) . '</li>';
				}
				echo '</ul>';
			}
		}
		if ( 'NEEDS_REVIEW' === $r->status ) {
			echo '<p>' . esc_html( Messages::skip_label( (string) $r->skip_reason ) ) . '</p>';
			echo '<p>' . esc_html__( 'Kasa returns a receipt by its lines. Delete this refund in WooCommerce and create it again with item quantities (or refund the whole order) — the receipt follows automatically.', 'masterkasa' ) . '</p>';
		}
		if ( in_array( $r->status, array( 'FAILED', 'RECONCILE', 'WAITING_FUNDS' ), true ) ) {
			echo '<p><a class="button" href="' . esc_url( self::action_url( 'retry', array( 'receipt' => (int) $r->id ) ) ) . '">' . esc_html__( 'Try again', 'masterkasa' ) . '</a></p>';
		}
		if ( 'SKIPPED' === $r->status && 'EXCISE_LABELS_REQUIRED' === $r->skip_reason ) {
			self::render_excise( $r );
		}
		echo '</div>';
	}

	/**
	 * Excise stamps: Kasa requires exactly quantity stamps per line, each ≤64 characters. Submitted by a separate
	 * form (admin.js), not by the order form.
	 *
	 * @param object $r    Receipt row.
	 * @param string $back Where to return (card:<id>; empty means the order).
	 * @return void
	 */
	public static function render_excise( $r, $back = '' ) {
		$d     = json_decode( (string) $r->error_details, true );
		$lines = is_array( $d ) && isset( $d['lines'] ) ? json_decode( (string) $d['lines'], true ) : array();
		$saved = json_decode( (string) $r->excise_labels, true );
		$saved = is_array( $saved ) ? $saved : array();
		if ( ! is_array( $lines ) || ! $lines ) {
			return;
		}
		echo '<div class="masterkasa-excise" data-masterkasa-post="' . esc_attr( admin_url( 'admin-post.php' ) ) . '" data-action="masterkasa_order_excise" data-nonce="' . esc_attr( wp_create_nonce( 'masterkasa_order_excise' ) ) . '" data-receipt="' . esc_attr( (string) $r->id ) . '" data-back="' . esc_attr( (string) $back ) . '">';
		echo '<p><strong>' . esc_html__( 'Excise stamps', 'masterkasa' ) . '</strong><br><span class="description">' . esc_html__( 'Alcohol needs one excise stamp per unit. Scan or type them — one per line.', 'masterkasa' ) . '</span></p>';
		foreach ( $lines as $l ) {
			$id = isset( $l['lineItemId'] ) ? (string) $l['lineItemId'] : '';
			/* translators: 1: product name, 2: quantity. */
			echo '<p><label for="' . esc_attr( 'masterkasa-excise-' . $id ) . '">' . esc_html( sprintf( __( '«%1$s» — %2$d pcs', 'masterkasa' ), isset( $l['name'] ) ? (string) $l['name'] : '', isset( $l['quantity'] ) ? (int) $l['quantity'] : 0 ) ) . '</label><br><textarea id="' . esc_attr( 'masterkasa-excise-' . $id ) . '" data-line="' . esc_attr( $id ) . '" rows="3" style="width:100%">' . esc_textarea( implode( "\n", isset( $saved[ $id ] ) ? (array) $saved[ $id ] : array() ) ) . '</textarea></p>';
		}
		echo '<p><button type="button" class="button button-primary" data-masterkasa-submit="1">' . esc_html__( 'Save and fiscalize', 'masterkasa' ) . '</button></p></div>';
	}

	// ── Handlers ───────────────────────────────────────────────────────────
	// Every handler starts with guard(): manage_woocommerce and check_admin_referer().
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended

	/**
	 * Checks the capability and the nonce.
	 *
	 * @param string $action Action.
	 * @return void
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( Page::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'masterkasa' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Returns to the order.
	 *
	 * @param int $order_id Order.
	 * @return void
	 */
	private static function back( $order_id ) {
		// The log and the receipt card return to themselves (masterkasa_back), the order screen returns to the order.
		$to = isset( $_REQUEST['masterkasa_back'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['masterkasa_back'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- return address after guard().
		if ( preg_match( '/^card:(\d+)$/', $to, $m ) || 'journal' === $to ) {
			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the plugin's own page (admin_url).
			wp_redirect( Page::url( 'receipts', isset( $m[1] ) ? array( 'receipt' => (int) $m[1] ) : array() ) );
			exit;
		}
		$order = wc_get_order( $order_id );
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- order screen of this site (get_edit_order_url / admin_url).
		wp_redirect( $order instanceof \WC_Order ? $order->get_edit_order_url() : admin_url( 'admin.php?page=wc-orders' ) );
		exit;
	}

	/**
	 * Message based on the result of the step.
	 *
	 * @param object|null $row Row.
	 * @return void
	 */
	private static function report( $row ) {
		if ( ! $row ) {
			Page::notice( 'error', (string) Messages::skip_label( 'ORDER_NOT_FOUND' ) );
			return;
		}
		if ( 'ISSUED' === $row->status ) {
			/* translators: %s: fiscal number. */
			Page::notice( 'success', sprintf( __( 'MasterKasa: receipt %s issued.', 'masterkasa' ), (string) $row->fiscal_number ) );
		} elseif ( 'SKIPPED' === $row->status ) {
			/* translators: %s: reason. */
			Page::notice( 'warning', sprintf( __( 'MasterKasa: receipt skipped — %s', 'masterkasa' ), Messages::skip_label( (string) $row->skip_reason ) ) );
		} elseif ( in_array( $row->status, array( 'FAILED', 'WAITING_FUNDS' ), true ) ) {
			/* translators: %s: error text. */
			Page::notice( 'error', sprintf( __( 'MasterKasa: receipt not issued — %s', 'masterkasa' ), (string) $row->last_error ) );
		} elseif ( 'PENDING' === $row->status && $row->last_error ) {
			// Kasa did not take the receipt (network, 5xx, 429): the row is queued and retried on schedule.
			/* translators: %s: error text. */
			Page::notice( 'warning', sprintf( __( 'MasterKasa: Kasa did not take the receipt yet — %s The plugin will try again automatically.', 'masterkasa' ), rtrim( (string) $row->last_error, '. ' ) . '.' ) );
		} else {
			Page::notice( 'info', __( 'MasterKasa: Kasa accepted the receipt and is processing it. Refresh the order in a few seconds.', 'masterkasa' ) );
		}
	}

	/**
	 * "Fiscalize".
	 *
	 * @return void
	 */
	public static function handle_fiscalize() {
		self::guard( 'masterkasa_order_fiscalize' );
		$id  = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		$res = Pipeline::fiscalize_order( $id, 'manual' );
		if ( empty( $res['row'] ) ) {
			Page::notice( 'warning', sprintf( /* translators: %s: reason. */ __( 'MasterKasa: receipt not created — %s', 'masterkasa' ), Messages::skip_label( (string) ( isset( $res['reason'] ) ? $res['reason'] : '' ) ) ) );
			self::back( $id );
		}
		$row = $res['row'];
		if ( in_array( $row->status, Repo::ACTIVE, true ) ) {
			$row = Processor::process( (int) $row->id );
		}
		self::report( $row );
		self::back( $id );
	}

	/**
	 * "Try again".
	 *
	 * @return void
	 */
	public static function handle_retry() {
		self::guard( 'masterkasa_order_retry' );
		$row = Repo::get( isset( $_GET['receipt'] ) ? absint( $_GET['receipt'] ) : 0 );
		if ( ! $row ) {
			self::back( 0 );
		}
		try {
			self::report( Processor::retry( (int) $row->id ) );
		} catch ( KasaException $e ) {
			Page::notice( 'error', $e->merchant_message() );
		}
		self::back( (int) $row->order_id );
	}

	/**
	 * "Return receipt".
	 *
	 * @return void
	 */
	public static function handle_returns() {
		self::guard( 'masterkasa_order_returns' );
		$id  = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		$res = Pipeline::fiscalize_returns_for_order( $id );
		if ( empty( $res['ok'] ) ) {
			Page::notice( 'warning', Messages::skip_label( (string) $res['reason'] ) );
		} else {
			foreach ( Repo::for_order( $id ) as $r ) {
				if ( 'RETURN' === $r->type && 'PENDING' === $r->status ) {
					Processor::process( (int) $r->id );
				}
			}
			/* translators: %d: number of return receipts. */
			Page::notice( 'success', sprintf( __( 'MasterKasa: return receipts created: %d.', 'masterkasa' ), (int) $res['created'] ) );
		}
		self::back( $id );
	}

	/**
	 * Excise stamps → row → "Fiscalize".
	 *
	 * @return void
	 */
	public static function handle_excise() {
		self::guard( 'masterkasa_order_excise' );
		$row = Repo::get( isset( $_POST['receipt'] ) ? absint( $_POST['receipt'] ) : 0 );
		if ( ! $row ) {
			self::back( 0 );
		}
		$labels = array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each stamp is sanitized below.
		$raw = isset( $_POST['labels'] ) && is_array( $_POST['labels'] ) ? wp_unslash( $_POST['labels'] ) : array();
		foreach ( $raw as $line => $text ) {
			$list = array_values(
				array_filter(
					array_map( 'trim', (array) preg_split( '/[\s,;]+/u', sanitize_textarea_field( (string) $text ) ) ),
					static function ( $v ) {
						return '' !== $v;
					}
				)
			);
			foreach ( $list as $label ) {
				if ( mb_strlen( $label ) > 64 ) {
					Page::notice( 'error', __( 'An excise stamp is longer than 64 characters.', 'masterkasa' ) );
					self::back( (int) $row->order_id );
				}
			}
			$labels[ sanitize_text_field( (string) $line ) ] = array_slice( $list, 0, 50 );
		}
		Repo::update( (int) $row->id, array( 'excise_labels' => wp_json_encode( $labels ) ) );
		$res = Pipeline::fiscalize_order( (int) $row->order_id, 'manual' );
		$new = isset( $res['row'] ) ? $res['row'] : null;
		if ( $new && in_array( $new->status, Repo::ACTIVE, true ) ) {
			$new = Processor::process( (int) $new->id );
		}
		self::report( $new );
		self::back( (int) $row->order_id );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
}
