<?php
/**
 * Receipt log (WP_List_Table): tabs, search by order number and customer, period in the site time zone,
 * page size 10/25/50/100 (25 by default), sorting by date.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin\ListTable;

use MasterKasa\Admin\Messages;
use MasterKasa\Admin\Page;
use MasterKasa\Admin\Period;
use MasterKasa\Receipts\Money;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Receipt table.
 */
class Receipts extends \WP_List_Table {

	/** Tabs. */
	const TABS = array( 'all', 'issued', 'pending', 'failed', 'skipped', 'returns' );
	/** Page sizes. */
	const PAGE_SIZES = array( 10, 25, 50, 100 );
	/** In progress. */
	const IN_FLIGHT = array( 'PENDING', 'SUBMITTED', 'RECONCILE', 'WAITING_SHIFT' );

	/**
	 * Filter.
	 *
	 * @var array{tab:string,q:string,range:array<string,mixed>,size:int,order:string}
	 */
	public $filter;

	/**
	 * Tab counters.
	 *
	 * @var array<string,int>
	 */
	public $counts = array();

	/**
	 * Constructor.
	 *
	 * @param array{tab:string,q:string,range:array<string,mixed>,size:int,order:string} $filter Filter.
	 */
	public function __construct( array $filter ) {
		parent::__construct(
			array(
				'singular' => 'receipt',
				'plural'   => 'receipts',
				'ajax'     => false,
				'screen'   => 'woocommerce_page_masterkasa',
			)
		);
		$this->filter = $filter;
	}

	/**
	 * Tab condition. WAITING_FUNDS goes to "Need attention": the receipt is on hold and waits for the merchant.
	 *
	 * @param string $tab Tab.
	 * @return array{0:string,1:array<int,string>} SQL fragment and parameters.
	 */
	public static function where_for( $tab ) {
		switch ( $tab ) {
			case 'issued':
				return array( 'status = %s', array( 'ISSUED' ) );
			case 'pending':
				return array( 'status IN (%s, %s, %s, %s)', self::IN_FLIGHT );
			case 'failed':
				return array( 'status IN (%s, %s, %s)', array( 'FAILED', 'NEEDS_REVIEW', 'WAITING_FUNDS' ) );
			case 'skipped':
				return array( 'status = %s', array( 'SKIPPED' ) );
			case 'returns':
				return array( 'type = %s', array( 'RETURN' ) );
		}
		return array( '1=1', array() );
	}

	/**
	 * Common conditions: search and period; test receipts (order_id 0) are not part of the log.
	 *
	 * @return array{0:string,1:array<int,mixed>}
	 */
	private function common_where() {
		global $wpdb;
		$sql  = 'order_id > 0';
		$args = array();
		$q    = trim( (string) $this->filter['q'] );
		if ( '' !== $q ) {
			$like   = '%' . $wpdb->esc_like( ltrim( $q, '#' ) ) . '%';
			$sql   .= ' AND ( order_number LIKE %s OR customer_label LIKE %s )';
			$args[] = $like;
			$args[] = '%' . $wpdb->esc_like( $q ) . '%';
		}
		$r = $this->filter['range'];
		if ( null !== $r['start'] ) {
			$sql   .= ' AND created_at >= %s AND created_at < %s';
			$args[] = gmdate( 'Y-m-d H:i:s', (int) $r['start'] );
			$args[] = gmdate( 'Y-m-d H:i:s', (int) $r['end'] );
		}
		return array( $sql, $args );
	}

	/**
	 * Counters of all tabs with the same search and period.
	 *
	 * @return array<string,int>
	 */
	public function count_tabs() {
		global $wpdb;
		list( $sql, $args ) = $this->common_where();
		$out                = array();
		foreach ( self::TABS as $tab ) {
			list( $w, $wa ) = self::where_for( $tab );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fragments are built from constants, values are placeholders.
			$out[ $tab ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$sql} AND {$w}", array_merge( array( Store::t( 'receipts' ) ), $args, $wa ) ) );
		}
		return $out;
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'order'    => __( 'Order', 'masterkasa' ),
			'date'     => __( 'Date', 'masterkasa' ),
			'total'    => __( 'Total', 'masterkasa' ),
			'register' => __( 'Register', 'masterkasa' ),
			'status'   => __( 'Status', 'masterkasa' ),
			'actions'  => __( 'Actions', 'masterkasa' ),
		);
	}

	/**
	 * Sorting by date.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	protected function get_sortable_columns() {
		return array( 'date' => array( 'date', true ) );
	}

	/**
	 * Page data.
	 *
	 * @return void
	 */
	public function prepare_items() {
		global $wpdb;
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
		$this->counts          = $this->count_tabs();
		list( $sql, $args )    = $this->common_where();
		list( $w, $wa )        = self::where_for( $this->filter['tab'] );
		$size                  = (int) $this->filter['size'];
		$page                  = max( 1, $this->get_pagenum() );
		$order                 = 'asc' === $this->filter['order'] ? 'ASC' : 'DESC';
		$total                 = $this->counts[ $this->filter['tab'] ];
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fragments are built from constants, values are placeholders passed as an array.
		$this->items = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$sql} AND {$w} ORDER BY created_at {$order}, id {$order} LIMIT %d OFFSET %d", array_merge( array( Store::t( 'receipts' ) ), $args, $wa, array( $size, ( $page - 1 ) * $size ) ) ) );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $size,
			)
		);
	}

	/**
	 * Tabs with counters.
	 *
	 * @return array<string,string>
	 */
	protected function get_views() {
		$names = array(
			'all'     => __( 'All', 'masterkasa' ),
			'issued'  => __( 'Fiscalized', 'masterkasa' ),
			'pending' => __( 'In progress', 'masterkasa' ),
			'failed'  => __( 'Need attention', 'masterkasa' ),
			'skipped' => __( 'Skipped', 'masterkasa' ),
			'returns' => __( 'Returns', 'masterkasa' ),
		);
		$out   = array();
		foreach ( $names as $tab => $label ) {
			$url         = add_query_arg( array( 'rtab' => $tab ), self::base_url( $this->filter ) );
			$out[ $tab ] = '<a href="' . esc_url( $url ) . '"' . ( $tab === $this->filter['tab'] ? ' class="current" aria-current="page"' : '' ) . ' data-tab="' . esc_attr( $tab ) . '">' . esc_html( $label ) . ' <span class="count">(' . (int) $this->counts[ $tab ] . ')</span></a>';
		}
		return $out;
	}

	/**
	 * Log URL with the current filters.
	 *
	 * @param array<string,mixed> $f Filter.
	 * @return string
	 */
	public static function base_url( array $f ) {
		$args = array(
			'rtab'  => $f['tab'],
			'range' => $f['range']['kind'],
			'rows'  => $f['size'],
			'order' => $f['order'],
			'q'     => $f['q'],
			'from'  => 'custom' === $f['range']['kind'] ? $f['range']['from'] : '',
			'to'    => 'custom' === $f['range']['kind'] ? $f['range']['to'] : '',
		);
		return Page::url(
			'receipts',
			array_filter(
				$args,
				static function ( $v ) {
					return '' !== (string) $v;
				}
			)
		);
	}

	/**
	 * Default column.
	 *
	 * @param object $item        Row.
	 * @param string $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'order':
				$label = ( 'RETURN' === $item->type ? '↩ ' : '' ) . $item->order_number;
				return '<a class="row-title" href="' . esc_url( Page::url( 'receipts', array( 'receipt' => (int) $item->id ) ) ) . '">' . esc_html( $label ) . '</a>' . ( $item->customer_label ? '<br><span class="description">' . esc_html( (string) $item->customer_label ) . '</span>' : '' );
			case 'date':
				return esc_html( Period::day_time( $item->issued_at ? $item->issued_at : $item->created_at ) );
			case 'total':
				return esc_html( Money::fmt2( (int) $item->total_kop ) . ' ' . __( 'UAH', 'masterkasa' ) );
			case 'register':
				if ( 'LOCAL' === $item->register_env ) {
					return esc_html__( 'Test', 'masterkasa' );
				}
				return esc_html( $item->register_env ? __( 'Fiscal', 'masterkasa' ) : '—' );
			case 'status':
				return self::chip( $item ) . ( $item->skip_reason ? '<br><span class="description">' . esc_html( Messages::skip_label( (string) $item->skip_reason ) ) . '</span>' : '' );
			case 'actions':
				return self::actions( $item, 'journal' );
		}
		return '';
	}

	/**
	 * Receipt status chip.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	public static function chip( $item ) {
		return '<span class="masterkasa-chip" data-status="' . esc_attr( (string) $item->status ) . '">' . esc_html( Messages::status_label( (string) $item->status ) ) . '</span>';
	}

	/**
	 * Row actions: "Retry" (FAILED, SKIPPED, RECONCILE, WAITING_FUNDS), or "Open receipt"
	 * and "Return receipt" (issued sale) with a confirmation.
	 *
	 * @param object $item Row.
	 * @param string $back journal | card:<id>.
	 * @return string
	 */
	public static function actions( $item, $back ) {
		$base = admin_url( 'admin-post.php' );
		if ( in_array( $item->status, array( 'FAILED', 'SKIPPED', 'RECONCILE', 'WAITING_FUNDS' ), true ) && (int) $item->order_id > 0 && ! ( 'SKIPPED' === $item->status && 'RETURN' === $item->type ) ) {
			$url = wp_nonce_url(
				add_query_arg(
					array(
						'action'          => 'masterkasa_order_retry',
						'receipt'         => (int) $item->id,
						'masterkasa_back' => $back,
					),
					$base
				),
				'masterkasa_order_retry'
			);
			if ( 'SKIPPED' === $item->status ) {
				$url = wp_nonce_url(
					add_query_arg(
						array(
							'action'          => 'masterkasa_order_fiscalize',
							'order'           => (int) $item->order_id,
							'masterkasa_back' => $back,
						),
						$base
					),
					'masterkasa_order_fiscalize'
				);
			}
			return '<a class="button button-small" href="' . esc_url( $url ) . '">' . esc_html__( 'Retry', 'masterkasa' ) . '</a>';
		}
		$out = '<a class="button button-small" href="' . esc_url( Page::url( 'receipts', array( 'receipt' => (int) $item->id ) ) ) . '">' . esc_html__( 'Open receipt', 'masterkasa' ) . '</a>';
		if ( 'SALE' === $item->type && 'ISSUED' === $item->status && (int) $item->order_id > 0 ) {
			$url  = wp_nonce_url(
				add_query_arg(
					array(
						'action'          => 'masterkasa_order_returns',
						'order'           => (int) $item->order_id,
						'masterkasa_back' => $back,
					),
					$base
				),
				'masterkasa_order_returns'
			);
			$out .= ' <a class="button button-small" href="' . esc_url( $url ) . '" data-masterkasa-confirm-link="' . esc_attr( __( 'Issue a return receipt?', 'masterkasa' ) . "\n\n" . __( 'The receipt covers the amount actually refunded to the customer in WooCommerce. A fiscal receipt cannot be cancelled.', 'masterkasa' ) ) . '">' . esc_html__( 'Return receipt', 'masterkasa' ) . '</a>';
		}
		return $out;
	}

	/**
	 * Row with data attributes for the script and tests.
	 *
	 * @param object $item Row.
	 * @return void
	 */
	public function single_row( $item ) {
		echo '<tr data-masterkasa-row="' . esc_attr( (string) $item->id ) . '" data-status="' . esc_attr( (string) $item->status ) . '">';
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	/**
	 * Empty list: with no search and for all time "No receipts yet", otherwise "No receipts in this period" + reset.
	 *
	 * @return void
	 */
	public function no_items() {
		if ( 'all' === $this->filter['range']['kind'] && '' === $this->filter['q'] ) {
			echo '<strong>' . esc_html__( 'No receipts yet', 'masterkasa' ) . '</strong><br>' . esc_html__( 'Paid orders appear here. Fiscalize them with one click or let automatic mode do it.', 'masterkasa' );
			return;
		}
		echo '<strong>' . esc_html__( 'No receipts in this period', 'masterkasa' ) . '</strong><br>' . esc_html__( 'Try another period or clear the search — the log keeps every receipt of the store.', 'masterkasa' ) . ' <a class="button button-small masterkasa-show-all" href="' . esc_url( Page::url( 'receipts', array( 'range' => 'all' ) ) ) . '">' . esc_html__( 'Show all receipts', 'masterkasa' ) . '</a>';
	}
}
