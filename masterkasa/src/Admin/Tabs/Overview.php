<?php
/**
 * "Overview" tab: one banner (the first fiscal receipt celebration or the most important state),
 * the active register, "Last 30 days", "Setup guide", "Fresh from the tape", and the first setup wizard.
 *
 * The screen reads only the plugin database; polling goes through REST.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin\Tabs;

use MasterKasa\Admin\Actions;
use MasterKasa\Admin\Banners;
use MasterKasa\Admin\Guide;
use MasterKasa\Admin\ListTable\Receipts as Table;
use MasterKasa\Admin\Messages;
use MasterKasa\Admin\Page;
use MasterKasa\Admin\Period;
use MasterKasa\Connection;
use MasterKasa\Receipts\Links;
use MasterKasa\Receipts\Money;
use MasterKasa\Receipts\TestReceipt;
use MasterKasa\Registers\Registry;
use MasterKasa\Registers\Shifts;
use MasterKasa\Settings\PaymentMethods;
use MasterKasa\Settings\Settings;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * "Overview" tab.
 */
final class Overview {

	/** Number of receipts in the feed. */
	const FEED = 8;

	/**
	 * Registers the action hooks of Overview and the wizard.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_masterkasa_choose_mode', array( __CLASS__, 'choose_mode' ) );
		add_action( 'admin_post_masterkasa_guide', array( __CLASS__, 'guide' ) );
		add_action( 'admin_post_masterkasa_celebrated', array( __CLASS__, 'celebrated' ) );
	}

	/**
	 * Intro shown before connecting.
	 *
	 * @return void
	 */
	public static function render_connect_intro() {
		echo '<p>' . esc_html__( 'MasterKasa issues receipts through the MasterKit Kasa service. The button opens the Kasa page (kasa-api.masterkit.ua): there you confirm your email with a code from a letter and accept the public offer. Kasa receives the address and the name of this site. The Kasa access keys are stored on this site encrypted.', 'masterkasa' ) . '</p>';
		echo '<p><a href="' . esc_url( Page::OFFER_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Public offer of MasterKasa', 'masterkasa' ) . '</a></p>';
		Page::button( 'masterkasa_connect_start', __( 'Connect to Kasa', 'masterkasa' ) );
	}

	/**
	 * Renders the tab.
	 *
	 * @param bool $action_error An action error message was shown: banners (except for a changed site address and lost access) are not displayed.
	 * @return void
	 */
	public static function render( $action_error ) {
		if ( ! Connection::is_connected() ) {
			echo '<h2>' . esc_html__( 'Connection to Kasa', 'masterkasa' ) . '</h2>';
			if ( Connection::key_unreadable() ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The saved Kasa keys cannot be decrypted: WordPress security keys (AUTH_KEY, SECURE_AUTH_KEY) were probably changed. Connect to Kasa again. Tools → Site Health explains how to avoid this.', 'masterkasa' ) . '</p></div>';
			}
			self::render_connect_intro();
			return;
		}
		PaymentMethods::sync_installed();
		$row   = Connection::get();
		$state = Banners::state();
		$pick  = Banners::pick( $state );
		$party = $action_error || in_array( $pick, array( 'site_url_changed', 'access_lost', 'setup_failed', 'setup_running' ), true ) ? null : Guide::first_fiscal();
		if ( $party ) {
			self::render_celebrate( $party );
		} else {
			Banners::render( $action_error );
		}
		$waiting = (int) self::count_in_flight();
		if ( ( $row && 'READY' !== $row->setup_status ) || $waiting > 0 ) {
			echo '<div data-masterkasa-status="' . esc_url( rest_url( 'masterkasa/v1/status' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '" data-scope="overview" data-every="4000" data-setup="' . esc_attr( \MasterKasa\Rest\Status::setup_of( $row ) ) . '" data-waiting="' . esc_attr( (string) $waiting ) . '"></div>';
		}
		echo '<p><a class="button" href="' . esc_url( Page::url( 'registers' ) ) . '">' . esc_html__( 'Registers', 'masterkasa' ) . '</a></p>';
		self::render_active();
		self::render_period();
		self::render_guide();
		self::render_feed();
	}

	/**
	 * Number of receipts in progress.
	 *
	 * @return int
	 */
	private static function count_in_flight() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s, %s, %s)', Store::t( 'receipts' ), Table::IN_FLIGHT[0], Table::IN_FLIGHT[1], Table::IN_FLIGHT[2], Table::IN_FLIGHT[3] ) );
	}

	/**
	 * First fiscal receipt celebration.
	 *
	 * @param object $r Receipt.
	 * @return void
	 */
	private static function render_celebrate( $r ) {
		$links = Links::of( $r );
		echo '<div class="notice notice-success masterkasa-banner" data-banner="celebrate"><p><strong>' . esc_html__( 'First fiscal receipt — done!', 'masterkasa' ) . '</strong><br>' . esc_html__( 'The tax office has it. From now on MasterKasa keeps the tape rolling.', 'masterkasa' ) . '</p><div class="masterkasa-actions">';
		if ( ! empty( $links['dpsCheck'] ) ) {
			echo '<a class="button button-primary" href="' . esc_url( (string) $links['dpsCheck'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'See it in the tax cabinet', 'masterkasa' ) . '</a>';
		}
		Page::button( 'masterkasa_celebrated', __( 'Close', 'masterkasa' ), 'secondary' );
		echo '</div></div>';
	}

	/**
	 * "Print a test receipt" is shown only when the test register is ready (active, READY, has a register key).
	 * While setup is running, a line about it is shown: Overview polls masterkasa/v1/status and reloads by itself
	 * when the setup state changes, and the button appears. A setup failure is shown by the banner.
	 *
	 * @param string               $type   primary | secondary.
	 * @param array<string,string> $hidden Hidden form fields.
	 * @return void
	 */
	private static function test_receipt_button( $type, array $hidden = array() ) {
		if ( TestReceipt::register() ) {
			Page::button( 'masterkasa_test_receipt', __( 'Print a test receipt', 'masterkasa' ), $type, $hidden );
			return;
		}
		$row = Connection::is_connected() ? Connection::get() : null;
		if ( $row && 'READY' !== $row->setup_status && '' === (string) $row->setup_error ) {
			echo '<p class="description masterkasa-test-pending">' . esc_html__( 'Setting up your register in MasterKit Kasa…', 'masterkasa' ) . '</p>';
		}
	}

	/**
	 * "Active register".
	 *
	 * @return void
	 */
	private static function render_active() {
		$reg = Registry::active();
		echo '<h2>' . esc_html__( 'Active register', 'masterkasa' ) . '</h2>';
		if ( ! $reg ) {
			echo '<p>' . esc_html__( 'No active register yet', 'masterkasa' ) . '</p>';
			return;
		}
		$shift = Shifts::stored_state( $reg );
		echo '<div class="masterkasa-active-register masterkasa-box"><p><strong>' . esc_html( (string) $reg->name ) . '</strong> <span class="masterkasa-badge">' . esc_html( 'LOCAL' === $reg->environment ? __( 'Test', 'masterkasa' ) : __( 'Fiscal', 'masterkasa' ) ) . '</span><br>№ ' . esc_html( (string) $reg->fiscal_number ) . '</p>';
		echo '<p><span class="masterkasa-chip" data-status="' . esc_attr( (string) $reg->status ) . '">' . esc_html( Messages::register_state( (string) $reg->status ) ) . '</span> <span class="masterkasa-chip" data-shift="' . esc_attr( $shift ) . '">' . esc_html( Messages::shift_state( $shift ) ) . '</span>';
		if ( 'open' === $shift && $reg->shift_opened_at ) {
			/* translators: %s: time. */
			echo ' ' . esc_html( sprintf( __( 'Opened %s', 'masterkasa' ), Page::date( $reg->shift_opened_at ) ) );
		} elseif ( 'closed' === $shift && $reg->shift_closed_at ) {
			/* translators: %s: time. */
			echo ' ' . esc_html( sprintf( __( 'Closed %s', 'masterkasa' ), Page::date( $reg->shift_closed_at ) ) );
		}
		echo '</p>';
		if ( 'LOCAL' === $reg->environment ) {
			self::test_receipt_button( 'secondary' );
		}
		echo '</div>';
	}

	/**
	 * "Last 30 days": fiscal sales and returns from the receipts table (without the Billing module, local only).
	 *
	 * @return array{sales:int,returns:int,sales_kop:int,returns_kop:int}
	 */
	public static function period() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT type, COUNT(*) AS n, SUM(total_kop) AS kop FROM %i WHERE register_env = %s AND status = %s AND issued_at >= %s GROUP BY type', Store::t( 'receipts' ), 'PRODUCTION', 'ISSUED', Store::now( -30 * DAY_IN_SECONDS ) ) );
		$out  = array(
			'sales'       => 0,
			'returns'     => 0,
			'sales_kop'   => 0,
			'returns_kop' => 0,
		);
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$k                  = 'RETURN' === $r->type ? 'returns' : 'sales';
			$out[ $k ]          = (int) $r->n;
			$out[ $k . '_kop' ] = (int) $r->kop;
		}
		return $out;
	}

	/**
	 * "This period".
	 *
	 * @return void
	 */
	private static function render_period() {
		$p   = self::period();
		$kpi = array(
			'note'  => __( 'Last 30 days', 'masterkasa' ),
			'items' => array(
				/* translators: 1: sales, 2: returns. */
				array( __( 'Receipts', 'masterkasa' ), (string) ( $p['sales'] + $p['returns'] ), sprintf( __( '%1$d sales · %2$d returns', 'masterkasa' ), $p['sales'], $p['returns'] ) ),
				array( __( 'Fiscal sales', 'masterkasa' ), Money::fmt2( $p['sales_kop'] ), __( 'UAH', 'masterkasa' ) ),
				array( __( 'Refunds', 'masterkasa' ), $p['returns_kop'] ? '−' . Money::fmt2( $p['returns_kop'] ) : '0.00', __( 'UAH', 'masterkasa' ) ),
			),
			'after' => '',
		);
		/**
		 * KPIs of "This period": the period caption, cards [label, value, note] and the markup below them.
		 * The Billing module substitutes the period and the Kasa charges for the local 30-day totals.
		 *
		 * @since 0.8.0
		 * @param array<string,mixed> $kpi note, items [[label, value, note]], after.
		 * @param array<string,int>   $p   Local totals for 30 days.
		 */
		$kpi = apply_filters( 'masterkasa_overview_kpi', $kpi, $p );
		echo '<h2>' . esc_html__( 'This period', 'masterkasa' ) . ' <span class="description masterkasa-h-note">' . esc_html( isset( $kpi['note'] ) ? (string) $kpi['note'] : '' ) . '</span></h2>';
		echo '<div class="masterkasa-kpis">';
		foreach ( isset( $kpi['items'] ) && is_array( $kpi['items'] ) ? $kpi['items'] : array() as $k ) {
			echo '<div class="masterkasa-kpi masterkasa-box"><p class="description">' . esc_html( (string) $k[0] ) . '</p><p class="masterkasa-kpi-value">' . esc_html( (string) $k[1] ) . '</p><p class="description">' . esc_html( (string) $k[2] ) . '</p></div>';
		}
		echo '</div>';
		if ( ! empty( $kpi['after'] ) ) {
			echo wp_kses_post( (string) $kpi['after'] );
		}
	}

	/**
	 * "Setup guide".
	 *
	 * @return void
	 */
	private static function render_guide() {
		$steps = Guide::steps();
		$done  = count( array_filter( $steps ) );
		if ( Guide::complete( $steps ) ) {
			return;
		}
		if ( true === Settings::get( 'setup_dismissed' ) ) {
			Page::button( 'masterkasa_guide', __( 'Show setup guide', 'masterkasa' ), 'secondary', array( 'do' => 'show' ) );
			return;
		}
		/* translators: 1: steps done, 2: total. */
		echo '<div class="masterkasa-guide masterkasa-box"><h2>' . esc_html__( 'Setup guide', 'masterkasa' ) . ' <span class="description masterkasa-h-note">' . esc_html( sprintf( __( '%1$d of %2$d done', 'masterkasa' ), $done, count( $steps ) ) ) . '</span></h2><ol>';
		foreach ( $steps as $id => $ok ) {
			list( $title, $body ) = Guide::text( $id );
			echo '<li data-step="' . esc_attr( $id ) . '" data-done="' . ( $ok ? '1' : '0' ) . '" class="masterkasa-guide-step' . ( $ok ? ' is-done' : '' ) . '"><strong>' . ( $ok ? '✓ ' : '' ) . esc_html( $title ) . '</strong><br><span class="description">' . esc_html( $body ) . '</span></li>';
		}
		echo '</ol><div class="masterkasa-actions"><a class="button button-primary" href="' . esc_url( Page::url( 'overview', array( 'wizard' => 1 ) ) ) . '">' . esc_html__( 'Continue setup', 'masterkasa' ) . '</a>';
		Page::button( 'masterkasa_guide', __( 'Hide guide', 'masterkasa' ), 'secondary', array( 'do' => 'hide' ) );
		echo '</div></div>';
	}

	/**
	 * "Fresh from the tape".
	 *
	 * @return void
	 */
	private static function render_feed() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status <> %s ORDER BY created_at DESC, id DESC LIMIT %d', Store::t( 'receipts' ), 'SKIPPED', self::FEED ) );
		echo '<h2>' . esc_html__( 'Fresh from the tape', 'masterkasa' ) . '</h2>';
		if ( ! $rows ) {
			echo '<div class="masterkasa-empty"><p><strong>' . esc_html__( 'Your first receipt is one click away', 'masterkasa' ) . '</strong><br>' . esc_html__( 'Print a test receipt now. It is not fiscal, so nothing goes to the tax office yet.', 'masterkasa' ) . '</p>';
			self::test_receipt_button( 'primary' );
			echo '</div>';
			return;
		}
		echo '<table class="widefat striped masterkasa-feed"><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr data-status="' . esc_attr( (string) $r->status ) . '"><td><a href="' . esc_url( Page::url( 'receipts', array( 'receipt' => (int) $r->id ) ) ) . '">' . esc_html( ( 'RETURN' === $r->type ? '↩ ' : '' ) . $r->order_number ) . '</a></td><td>' . esc_html( Period::day_time( $r->issued_at ? $r->issued_at : $r->created_at ) ) . '</td><td>' . esc_html( Money::fmt2( (int) $r->total_kop ) . ' ' . __( 'UAH', 'masterkasa' ) ) . '</td><td>' . Table::chip( $r ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chip() escapes.
		}
		echo '</tbody></table><p><a href="' . esc_url( Page::url( 'receipts', array( 'range' => 'all' ) ) ) . '">' . esc_html__( 'Receipt log', 'masterkasa' ) . ' →</a></p>';
	}

	/**
	 * "Set up MasterKasa" wizard.
	 *
	 * @param string|null $step Step from the URL.
	 * @return void
	 */
	public static function render_wizard( $step ) {
		$steps = Guide::steps();
		$ids   = array_keys( $steps );
		echo '<div class="masterkasa-wizard-setup"><h2>' . esc_html__( 'Set up MasterKasa', 'masterkasa' ) . '</h2>';
		if ( null === $step && Guide::complete( $steps ) ) {
			echo '<div class="masterkasa-finished"><h3>' . esc_html__( 'All set', 'masterkasa' ) . '</h3><p>' . esc_html__( 'MasterKasa is ready. Receipts will be created the way you chose.', 'masterkasa' ) . '</p><p><a class="button button-primary" href="' . esc_url( Page::url( 'overview' ) ) . '">' . esc_html__( 'Go to Overview', 'masterkasa' ) . '</a></p></div></div>';
			return;
		}
		$step = in_array( $step, $ids, true ) ? $step : (string) Guide::first_open( $steps );
		$i    = (int) array_search( $step, $ids, true );
		echo '<p class="masterkasa-steps">';
		foreach ( $ids as $n => $id ) {
			list( $title ) = Guide::text( $id );
			$label         = ( $n + 1 ) . '. ' . ( $steps[ $id ] ? '✓ ' : '' ) . $title;
			echo $id === $step ? '<strong class="button button-primary" aria-current="step">' . esc_html( $label ) . '</strong> ' : '<a class="button" href="' . esc_url(
				Page::url(
					'overview',
					array(
						'wizard' => 1,
						'step'   => $id,
					)
				)
			) . '">' . esc_html( $label ) . '</a> ';
		}
		echo '</p>';
		list( $title, $body ) = Guide::text( $step );
		/* translators: 1: step number, 2: total. */
		echo '<div class="masterkasa-wizard-step masterkasa-box" data-step="' . esc_attr( $step ) . '"><p class="description">' . esc_html( sprintf( __( 'Step %1$d of %2$d', 'masterkasa' ), $i + 1, count( $ids ) ) ) . '</p><h3>' . esc_html( $title ) . ( $steps[ $step ] ? ' <span class="masterkasa-badge">' . esc_html__( 'Done', 'masterkasa' ) . '</span>' : '' ) . '</h3><p>' . esc_html( $body ) . '</p>';
		self::render_step_action( $step, $steps[ $step ] );
		// Setup is running: the wizard reloads by itself when its state changes (the test receipt button appears).
		$row = Connection::is_connected() ? Connection::get() : null;
		if ( $row && 'READY' !== $row->setup_status ) {
			echo '<div data-masterkasa-status="' . esc_url( rest_url( 'masterkasa/v1/status' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '" data-scope="overview" data-every="4000" data-setup="' . esc_attr( \MasterKasa\Rest\Status::setup_of( $row ) ) . '" data-waiting="0"></div>';
		}
		echo '</div><div class="masterkasa-actions masterkasa-actions-split">';
		echo $i > 0 ? '<a class="button" href="' . esc_url( self::step_url( $ids[ $i - 1 ] ) ) . '">' . esc_html__( 'Back', 'masterkasa' ) . '</a>' : '<span></span>';
		if ( $i < count( $ids ) - 1 ) {
			echo '<a class="button' . ( $steps[ $step ] ? ' button-primary' : '' ) . '" href="' . esc_url( self::step_url( $ids[ $i + 1 ] ) ) . '">' . esc_html( $steps[ $step ] ? __( 'Next', 'masterkasa' ) : __( 'Skip for now', 'masterkasa' ) ) . '</a>';
		} else {
			echo '<a class="button" href="' . esc_url( Page::url( 'overview' ) ) . '">' . esc_html( Guide::complete( $steps ) ? __( 'Go to Overview', 'masterkasa' ) : __( 'Finish later', 'masterkasa' ) ) . '</a>';
		}
		echo '</div></div>';
	}

	/**
	 * Wizard step URL.
	 *
	 * @param string $id Step.
	 * @return string
	 */
	private static function step_url( $id ) {
		return Page::url(
			'overview',
			array(
				'wizard' => 1,
				'step'   => $id,
			)
		);
	}

	/**
	 * Step action.
	 *
	 * @param string $id   Step.
	 * @param bool   $done Whether it is done.
	 * @return void
	 */
	private static function render_step_action( $id, $done ) {
		global $wpdb;
		switch ( $id ) {
			case 'connect':
				if ( ! Connection::is_connected() ) {
					Page::button( 'masterkasa_connect_start', __( 'Connect to Kasa', 'masterkasa' ) );
				} elseif ( ! $done ) {
					echo '<p>' . esc_html__( 'Setting up your register in MasterKit Kasa…', 'masterkasa' ) . '</p>';
					Page::button( 'masterkasa_setup_retry', __( 'Try again', 'masterkasa' ), 'secondary' );
				}
				break;
			case 'test':
				self::test_receipt_button( $done ? 'secondary' : 'primary', array( 'from' => 'wizard' ) );
				$last = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE register_env = %s AND order_id = 0 ORDER BY id DESC LIMIT 1', Store::t( 'receipts' ), 'LOCAL' ) );
				if ( $last ) {
					echo '<p><strong>' . esc_html__( 'Your test receipt', 'masterkasa' ) . '</strong> ' . Table::chip( $last ) . ' <a href="' . esc_url( Page::url( 'receipts', array( 'receipt' => (int) $last->id ) ) ) . '">' . esc_html__( 'Open receipt', 'masterkasa' ) . '</a></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chip() escapes.
					if ( 'FAILED' === $last->status && $last->last_error ) {
						echo '<p class="masterkasa-error-text">' . esc_html( (string) $last->last_error ) . '</p>';
					} elseif ( $last->tape_text ) {
						echo \MasterKasa\Receipts\Tape::svg( (string) $last->tape_text, false, '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG is built by Tape::svg() with escaping.
					}
				}
				break;
			case 'key':
				echo '<p><a class="button' . ( $done ? '' : ' button-primary' ) . '" href="' . esc_url( Page::url( 'keys' ) ) . '">' . esc_html__( 'Connect a DepositSign key', 'masterkasa' ) . '</a></p>';
				break;
			case 'register':
				echo '<p class="description">' . esc_html__( 'A register from the tax cabinet can be connected in a minute. A new one needs the tax service to approve the forms, which can take up to a working day — you can finish the rest meanwhile.', 'masterkasa' ) . '</p><p><a class="button" href="' . esc_url( Page::url( 'registers', array( 'view' => 'manage' ) ) ) . '">' . esc_html__( 'Registers from the tax cabinet', 'masterkasa' ) . '</a> </p>';
				$keys = \MasterKasa\Keys\Credentials::active();
				if ( $keys ) {
					Page::button(
						'masterkasa_reg_sync',
						__( 'Create register', 'masterkasa' ),
						'secondary',
						array(
							'credential' => (string) $keys[0]->credential_ref,
							'view'       => 'new',
						)
					);
				}
				break;
			case 'mode':
				$mode = (string) Settings::get( 'mode' );
				Page::button( 'masterkasa_choose_mode', __( 'Manually — a Fiscalize button on each order', 'masterkasa' ), $done && 'MANUAL' === $mode ? 'primary' : 'secondary', array( 'mode' => 'MANUAL' ) );
				if ( \MasterKasa\Receipts\Fx::currency_ok( get_woocommerce_currency() ) ) {
					Page::button( 'masterkasa_choose_mode', __( 'Automatically — right after the trigger below', 'masterkasa' ), $done && 'AUTO' === $mode ? 'primary' : 'secondary', array( 'mode' => 'AUTO' ) );
				} else {
					echo '<p class="description">' . esc_html__( 'Automatic mode needs a store in hryvnias or conversion at the NBU rate (Settings → Receipt options).', 'masterkasa' ) . '</p>';
				}
				break;
			default:
				/**
				 * Action of a module step (balance).
				 *
				 * @since 0.7.0
				 * @param string $id   Step.
				 * @param bool   $done Whether it is done.
				 */
				do_action( 'masterkasa_setup_step_action', $id, $done );
		}
	}

	/**
	 * "Manually" / "Automatically" from the wizard: the mode and the step mark; then the next step.
	 *
	 * @return void
	 */
	public static function choose_mode() {
		Actions::guard( 'masterkasa_choose_mode' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce is checked by guard().
		$mode = isset( $_POST['mode'] ) && 'AUTO' === $_POST['mode'] && \MasterKasa\Receipts\Fx::currency_ok( get_woocommerce_currency() ) ? 'AUTO' : 'MANUAL';
		Settings::update(
			array(
				'mode'           => $mode,
				'setup_mode_ack' => true,
			)
		);
		$next = Guide::first_open( Guide::steps() );
		Actions::back(
			'overview',
			null === $next ? array( 'wizard' => 1 ) : array(
				'wizard' => 1,
				'step'   => $next,
			)
		);
	}

	/**
	 * "Hide guide" / "Show setup guide".
	 *
	 * @return void
	 */
	public static function guide() {
		Actions::guard( 'masterkasa_guide' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce is checked by guard().
		Settings::update( array( 'setup_dismissed' => isset( $_POST['do'] ) && 'hide' === $_POST['do'] ) );
		Actions::back( 'overview' );
	}

	/**
	 * Closes the first fiscal receipt celebration.
	 *
	 * @return void
	 */
	public static function celebrated() {
		Actions::guard( 'masterkasa_celebrated' );
		Settings::update( array( 'first_fiscal_celebrated' => true ) );
		Actions::back( 'overview' );
	}
}
