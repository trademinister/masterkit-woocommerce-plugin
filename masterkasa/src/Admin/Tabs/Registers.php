<?php
/**
 * "Registers" tab: the list (active register, shifts, log), "Manage registers" (tax cabinet, created
 * in MasterKasa, trade points, applications) and the "New fiscal register" wizard.
 * The screen reads only the plugin tables; the shift log comes through REST masterkasa/v1/shifts from admin.js.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin\Tabs;

use MasterKasa\Admin\Messages;
use MasterKasa\Admin\Page;
use MasterKasa\Admin\RegisterActions;
use MasterKasa\Connection;
use MasterKasa\Keys\Credentials;
use MasterKasa\Mail\Outbox;
use MasterKasa\Receipts\Money;
use MasterKasa\Registers\Registry;
use MasterKasa\Registers\Shifts;
use MasterKasa\Registers\Wizard;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Registers tab.
 */
final class Registers {

	/**
	 * How long the tax service takes to answer.
	 *
	 * @param string $kind submit | close | signer.
	 * @return string
	 */
	public static function wait_text( $kind ) {
		if ( 'close' === $kind ) {
			return __( 'The tax service usually answers within minutes, sometimes it takes a few hours. Until it does, the register keeps working.', 'masterkasa' );
		}
		if ( 'signer' === $kind ) {
			return __( 'The tax service usually answers within minutes. The register can only sign about an hour and a half later, once the tax service opens access to the key.', 'masterkasa' );
		}
		return __( 'The tax service usually answers within minutes, sometimes it takes a few hours.', 'masterkasa' );
	}

	/**
	 * How to learn the result.
	 *
	 * @return string
	 */
	public static function result_text() {
		$to = Outbox::recipient();
		/* translators: %s: email. */
		return is_email( $to ) ? sprintf( __( 'MasterKasa waits for the tax service receipt and emails the outcome to %s. You can close this page — nothing is lost.', 'masterkasa' ), $to ) : __( 'MasterKasa waits for the tax service receipt and shows the outcome here. The shop email is not known yet, so no message will be sent.', 'masterkasa' );
	}

	/**
	 * Text of the submission confirmation window.
	 *
	 * @param string $consequence Consequence.
	 * @param string $wait        submit | close | signer.
	 * @return string
	 */
	public static function confirm_text( $consequence, $wait ) {
		return __( 'Send to the tax service?', 'masterkasa' ) . "\n\n" . $consequence . ' ' . self::wait_text( $wait ) . ' ' . self::result_text();
	}

	/**
	 * "Before you send this to the tax service" block.
	 *
	 * @param string $consequence Consequence.
	 * @param string $wait        Waiting time.
	 * @return void
	 */
	public static function render_dps_notice( $consequence, $wait ) {
		echo '<div class="notice notice-info inline masterkasa-dps-notice"><p><strong>' . esc_html__( 'Before you send this to the tax service', 'masterkasa' ) . '</strong><br>' . esc_html( $consequence ) . '</p>';
		echo '<p><strong>' . esc_html__( 'How long it takes', 'masterkasa' ) . ':</strong> ' . esc_html( self::wait_text( $wait ) ) . '<br><strong>' . esc_html__( 'How you\'ll know', 'masterkasa' ) . ':</strong> ' . esc_html( self::result_text() ) . '</p></div>';
	}

	/**
	 * "Sent to the tax service".
	 *
	 * @param string $wait Waiting time.
	 * @return void
	 */
	public static function render_sent( $wait ) {
		$to = Outbox::recipient();
		/* translators: 1: how long it takes, 2: email. */
		$text = is_email( $to ) ? sprintf( __( '%1$s We\'ll email the outcome to %2$s; you don\'t have to keep this page open.', 'masterkasa' ), self::wait_text( $wait ), $to ) : sprintf( /* translators: %s: how long it takes. */ __( '%s The outcome will appear on this page.', 'masterkasa' ), self::wait_text( $wait ) );
		echo '<div class="notice notice-info inline masterkasa-dps-sent"><p><strong>' . esc_html__( 'Sent to the tax service', 'masterkasa' ) . '</strong><br>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Renders the tab.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! Connection::is_connected() ) {
			echo '<p>' . esc_html__( 'The site is not connected to Kasa.', 'masterkasa' ) . '</p>';
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- screen view selection, read only.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'list';
		$step = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : 'notice';
		$sent = isset( $_GET['sent'] ) ? sanitize_key( wp_unslash( $_GET['sent'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( in_array( $sent, array( 'submit', 'close', 'signer' ), true ) ) {
			self::render_sent( $sent );
		}
		if ( 'manage' === $view ) {
			self::render_manage();
		} elseif ( 'new' === $view ) {
			self::render_wizard( in_array( $step, Wizard::STEPS, true ) ? $step : 'notice' );
		} else {
			self::render_list();
		}
	}

	/**
	 * No keys: "Connect a DepositSign key first".
	 *
	 * @return bool True when there are no keys.
	 */
	private static function no_keys() {
		if ( Credentials::active() ) {
			return false;
		}
		echo '<div class="notice notice-info inline masterkasa-no-keys"><p>' . esc_html__( 'Connect a DepositSign key first.', 'masterkasa' ) . ' <a class="button" href="' . esc_url( Page::url( 'keys' ) ) . '">' . esc_html__( 'Connect a DepositSign key', 'masterkasa' ) . '</a></p></div>';
		return true;
	}

	/**
	 * Register status chip.
	 *
	 * @param object $reg Register.
	 * @return string HTML.
	 */
	private static function chip( $reg ) {
		return '<span class="masterkasa-chip" data-status="' . esc_attr( (string) $reg->status ) . '">' . esc_html( Messages::register_state( (string) $reg->status ) ) . '</span>';
	}

	/**
	 * List: active register, shifts, log, test register.
	 *
	 * @return void
	 */
	private static function render_list() {
		echo '<h2>' . esc_html__( 'Registers', 'masterkasa' ) . ' <a class="page-title-action" href="' . esc_url( Page::url( 'registers', array( 'view' => 'manage' ) ) ) . '">' . esc_html__( 'Manage registers', 'masterkasa' ) . '</a></h2>';
		self::render_report();
		self::no_keys();
		$active = Registry::active();
		if ( $active ) {
			$shift = Shifts::stored_state( $active );
			echo '<div class="masterkasa-active masterkasa-box"><h3>' . esc_html__( 'Active now', 'masterkasa' ) . '</h3>';
			echo '<p><strong>' . esc_html( (string) $active->name ) . '</strong>' . ( 'LOCAL' === $active->environment ? ' <span class="masterkasa-badge">' . esc_html__( 'Test', 'masterkasa' ) . '</span>' : '' ) . '<br>№ ' . esc_html( (string) $active->fiscal_number ) . '</p>';
			if ( 'LOCAL' === $active->environment ) {
				echo '<p class="description">' . esc_html__( 'Receipts here are NOT fiscal — perfect for trying things out.', 'masterkasa' ) . '</p>';
			}
			echo '<p>' . wp_kses_post( self::chip( $active ) ) . ' <span class="masterkasa-chip" data-shift="' . esc_attr( $shift ) . '">' . esc_html( Messages::shift_state( $shift ) ) . '</span></p><p>';
			if ( 'open' === $shift && $active->shift_opened_at ) {
				/* translators: %s: time. */
				echo esc_html( sprintf( __( 'Opened %s', 'masterkasa' ), Page::date( $active->shift_opened_at ) ) ) . ' ';
			} elseif ( 'closed' === $shift && $active->shift_closed_at ) {
				/* translators: %s: time. */
				echo esc_html( sprintf( __( 'Closed %s', 'masterkasa' ), Page::date( $active->shift_closed_at ) ) ) . ' ';
			}
			echo '</p><div class="masterkasa-actions">';
			$hidden = array( 'register' => (string) $active->id );
			if ( 'open' !== $shift && 'READY' === $active->status ) {
				Page::button( 'masterkasa_shift_open', __( 'Open shift', 'masterkasa' ), 'secondary', $hidden );
			}
			if ( 'closed' !== $shift && 'READY' === $active->status ) {
				/* translators: %s: register name. */
				Page::button( 'masterkasa_shift_close', __( 'Close shift (Z-report)', 'masterkasa' ), 'secondary', $hidden, sprintf( __( 'Close the shift on «%s»?', 'masterkasa' ), $active->name ) . "\n\n" . __( 'MasterKit Kasa closes the shift and files the Z-report with the tax office. The next receipt opens a new shift automatically.', 'masterkasa' ) );
			}
			echo '</div></div>';
			self::render_journal( $active, $shift );
		}
		foreach ( Registry::all() as $r ) {
			if ( 'PRODUCTION' === $r->environment && (int) $r->key_confirm_required && ! $r->register_key_cipher && (int) $r->connected ) {
				/* translators: %s: fiscal number. */
				echo '<div class="notice notice-warning inline masterkasa-key-confirm"><p>' . esc_html( sprintf( __( 'Register %s is connected, but its key is not issued yet: confirm it on the Kasa page. Until then the register cannot become active.', 'masterkasa' ), (string) $r->fiscal_number ) ) . '</p><div class="masterkasa-actions">';
				Page::button( 'masterkasa_reg_key', __( 'Confirm the register key', 'masterkasa' ), 'primary', array( 'register' => (string) $r->id ) );
				echo '</div></div>';
			}
		}
		foreach ( Registry::all() as $r ) {
			if ( 'LOCAL' === $r->environment && ( ! $active || (int) $active->id !== (int) $r->id ) ) {
				echo '<h3>' . esc_html__( 'Test register', 'masterkasa' ) . '</h3><p>' . esc_html__( 'Receipts here are NOT fiscal — perfect for trying things out.', 'masterkasa' ) . '<br>№ ' . esc_html( (string) $r->fiscal_number ) . '</p>';
				self::activate_button( $r, $active, 'list' );
				break;
			}
		}
	}

	/**
	 * "Make active" button with a confirmation.
	 *
	 * @param object      $reg    Register.
	 * @param object|null $active Active register.
	 * @param string      $view   Return view.
	 * @return void
	 */
	private static function activate_button( $reg, $active, $view ) {
		if ( ! $active ) {
			/* translators: %s: register name. */
			$body = sprintf( __( '«%s» becomes the active register — it will issue the receipts.', 'masterkasa' ), $reg->name );
		} elseif ( 'open' === Shifts::stored_state( $active ) ) {
			/* translators: 1: new register, 2: previous register. */
			$body = sprintf( __( 'Only one register can be active. «%1$s» takes over; the shift on «%2$s» is open and stays open until it closes by itself at 23:45 or you close it manually.', 'masterkasa' ), $reg->name, $active->name );
		} else {
			/* translators: 1: new register, 2: previous register. */
			$body = sprintf( __( 'Only one register can be active. «%1$s» takes over from «%2$s».', 'masterkasa' ), $reg->name, $active->name );
		}
		Page::button(
			'masterkasa_reg_activate',
			__( 'Make active', 'masterkasa' ),
			'secondary',
			array(
				'register' => (string) $reg->id,
				'view'     => $view,
			),
			__( 'Switch the active register?', 'masterkasa' ) . "\n\n" . $body
		);
	}

	/**
	 * X/Z report from the transient (after the masterkasa_report action).
	 *
	 * @return void
	 */
	private static function render_report() {
		$r = get_transient( RegisterActions::REPORT_PREFIX . get_current_user_id() );
		if ( ! is_array( $r ) ) {
			return;
		}
		delete_transient( RegisterActions::REPORT_PREFIX . get_current_user_id() );
		echo '<div class="masterkasa-report masterkasa-box"><h3>' . esc_html( $r['z'] ? __( 'Z report', 'masterkasa' ) : __( 'X report', 'masterkasa' ) ) . '</h3>';
		echo '' !== (string) $r['text'] ? '<pre>' . esc_html( (string) $r['text'] ) . '</pre>' : '<p>' . esc_html__( 'The report is empty.', 'masterkasa' ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( Page::url( 'registers' ) ) . '">' . esc_html__( 'Close', 'masterkasa' ) . '</a></p></div>';
	}

	/**
	 * Register activity log: X report, shifts (REST from admin.js), daily subtotals (database).
	 *
	 * @param object $reg   Register.
	 * @param string $shift Shift state.
	 * @return void
	 */
	private static function render_journal( $reg, $shift ) {
		global $wpdb;
		echo '<h3>' . esc_html__( 'Register activity', 'masterkasa' ) . '</h3>';
		if ( 'open' === $shift ) {
			Page::button( 'masterkasa_report', __( 'X report', 'masterkasa' ), 'secondary', array( 'register' => (string) $reg->id ) );
		} else {
			echo '<button type="button" class="button" disabled>' . esc_html__( 'X report', 'masterkasa' ) . '</button> ';
		}
		echo '<p class="description">' . esc_html__( 'Interim report for the open shift — not a fiscal document and it does not close the shift.', 'masterkasa' ) . '</p>';
		echo '<div class="masterkasa-shifts" data-masterkasa-shifts="' . esc_url( rest_url( 'masterkasa/v1/shifts' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '" data-register="' . esc_attr( (string) $reg->id ) . '" data-post="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-report-nonce="' . esc_attr( wp_create_nonce( 'masterkasa_report' ) ) . '"';
		$texts = array(
			'loading'  => __( 'Loading…', 'masterkasa' ),
			'failed'   => __( 'Could not load the shift journal from the register. Try refreshing in a minute.', 'masterkasa' ),
			'none'     => __( 'No shifts yet.', 'masterkasa' ),
			'opened'   => __( 'Opened', 'masterkasa' ),
			'closed'   => __( 'Closed', 'masterkasa' ),
			'view'     => __( 'View', 'masterkasa' ),
			'sales'    => __( 'Sales', 'masterkasa' ),
			'returns'  => __( 'Refunds', 'masterkasa' ),
			'shift'    => __( 'Shift', 'masterkasa' ),
			'z'        => __( 'Z report', 'masterkasa' ),
			'x'        => __( 'X report', 'masterkasa' ),
			'open'     => __( 'Shift open', 'masterkasa' ),
			'shut'     => __( 'Shift closed — the register is taking a nap', 'masterkasa' ),
			'currency' => __( 'UAH', 'masterkasa' ),
		);
		echo ' data-texts="' . esc_attr( (string) wp_json_encode( $texts ) ) . '"><p>' . esc_html__( 'Loading…', 'masterkasa' ) . '</p></div>';
		$from = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT type, total_kop, issued_at FROM %i WHERE register_id = %d AND status = %s AND issued_at >= %s ORDER BY issued_at DESC', Store::t( 'receipts' ), (int) $reg->id, 'ISSUED', $from ) );
		$days = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$day = wp_date( 'Y-m-d', Store::ts( $r->issued_at ) );
			if ( ! isset( $days[ $day ] ) ) {
				$days[ $day ] = array( 0, 0, 0, 0 );
			}
			$i                       = 'RETURN' === $r->type ? 1 : 0;
			$days[ $day ][ $i ]     += (int) $r->total_kop;
			$days[ $day ][ 2 + $i ] += 1;
		}
		echo '<h4>' . esc_html__( 'Daily totals', 'masterkasa' ) . '</h4>';
		if ( ! $days ) {
			echo '<p>' . esc_html__( 'No receipts on this register in the last 30 days.', 'masterkasa' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Day', 'masterkasa' ) . '</th><th class="num">' . esc_html__( 'Sales', 'masterkasa' ) . '</th><th class="num">' . esc_html__( 'Refunds', 'masterkasa' ) . '</th><th>' . esc_html__( 'Receipts (sales / refunds)', 'masterkasa' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $days, 0, 31, true ) as $day => $d ) {
			echo '<tr><td>' . esc_html( wp_date( (string) get_option( 'date_format' ), (int) strtotime( $day . ' 12:00:00' ) ) ) . '</td><td class="num">' . esc_html( Money::fmt2( $d[0] ) ) . '</td><td class="num">' . esc_html( $d[1] ? '−' . Money::fmt2( $d[1] ) : '—' ) . '</td><td>' . esc_html( $d[2] . ' / ' . $d[3] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Signing key select.
	 *
	 * @param string      $name     Field name.
	 * @param string|null $selected Selected key.
	 * @return void
	 */
	private static function key_select( $name, $selected = null ) {
		echo '<select name="' . esc_attr( $name ) . '">';
		foreach ( Credentials::active() as $c ) {
			echo '<option value="' . esc_attr( (string) $c->credential_ref ) . '"' . selected( (string) $selected, (string) $c->credential_ref, false ) . '>' . esc_html( ( $c->full_name ? (string) $c->full_name : (string) $c->credential_ref ) . ( 'seal' === $c->key_kind ? ' · ' . __( 'Seal', 'masterkasa' ) : '' ) ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * "Manage registers".
	 *
	 * @return void
	 */
	private static function render_manage() {
		$keys  = Credentials::active();
		$first = $keys ? (string) $keys[0]->credential_ref : '';
		echo '<p><a href="' . esc_url( Page::url( 'registers' ) ) . '">← ' . esc_html__( 'Registers', 'masterkasa' ) . '</a></p>';
		echo '<h2>' . esc_html__( 'Manage registers', 'masterkasa' ) . '</h2>';
		if ( $keys ) {
			Page::button(
				'masterkasa_reg_sync',
				__( 'Update from tax cabinet', 'masterkasa' ),
				'secondary',
				array(
					'credential' => $first,
					'view'       => 'manage',
				)
			);
		}
		self::no_keys();
		$conn   = Connection::get();
		$all    = Registry::all();
		$active = Registry::active();
		echo '<h3>' . esc_html__( 'In your tax cabinet', 'masterkasa' ) . '</h3><p class="description">';
		/* translators: %s: date. */
		echo esc_html( $conn && $conn->cabinet_synced_at ? sprintf( __( 'Synced %s', 'masterkasa' ), Page::date( $conn->cabinet_synced_at ) ) : __( 'never', 'masterkasa' ) ) . '</p>';
		$cabinet = array_filter(
			$all,
			static function ( $r ) {
				return 'PRODUCTION' === $r->environment && 'CABINET' === $r->source;
			}
		);
		$app     = array_filter(
			$all,
			static function ( $r ) {
				return 'PRODUCTION' === $r->environment && 'APP' === $r->source;
			}
		);
		self::register_table( $cabinet, $active, __( 'Connect a key and update from the tax cabinet to see your registers.', 'masterkasa' ) );
		echo '<h3>' . esc_html__( 'Created in MasterKasa', 'masterkasa' ) . '</h3>';
		if ( $keys ) {
			// The cabinet is synced before the wizard: a duplicate trade point or PRRO is visible before signing.
			Page::button(
				'masterkasa_reg_sync',
				__( 'Create register', 'masterkasa' ),
				'primary',
				array(
					'credential' => $first,
					'view'       => 'new',
				)
			);
		}
		self::register_table( $app, $active, __( 'Registers you create here will appear in this list.', 'masterkasa' ) );
		echo '<h3>' . esc_html__( 'Trade points', 'masterkasa' ) . '</h3><div class="masterkasa-actions">';
		foreach ( array(
			'point'  => __( 'Create a place of business', 'masterkasa' ),
			'signer' => __( 'Declare a cashier or seal', 'masterkasa' ),
		) as $step => $label ) {
			echo '<a class="button" href="' . esc_url(
				Page::url(
					'registers',
					array(
						'view' => 'new',
						'step' => $step,
					)
				)
			) . '">' . esc_html( $label ) . '</a>';
		}
		echo '<a class="button masterkasa-danger" href="' . esc_url(
			Page::url(
				'registers',
				array(
					'view'   => 'new',
					'step'   => 'signer',
					'action' => 'revoke',
				)
			)
		) . '">' . esc_html__( 'Revoke a cashier', 'masterkasa' ) . '</a></div>';
		$points = Registry::points();
		if ( ! $points ) {
			echo '<p>' . esc_html__( 'No place of business yet. Create one — a register cannot be set up without it.', 'masterkasa' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Trade point', 'masterkasa' ) . '</th><th>' . esc_html__( 'Status', 'masterkasa' ) . '</th><th>' . esc_html__( 'Actions', 'masterkasa' ) . '</th></tr></thead><tbody>';
			foreach ( $points as $p ) {
				echo '<tr data-masterkasa-point="' . esc_attr( (string) $p->kasa_id ) . '"><td><strong>' . esc_html( (string) $p->name ) . '</strong><br>' . esc_html( (string) $p->address ) . '</td><td><span class="masterkasa-chip" data-status="' . esc_attr( (string) $p->status ) . '">' . esc_html( Messages::form_status( (string) $p->status ) ) . '</span></td><td>';
				if ( 'registered' === $p->status && $keys ) {
					/* translators: %s: trade point name. */
					$q = sprintf( __( 'Close «%s»?', 'masterkasa' ), $p->name ) . "\n\n" . self::confirm_text( sprintf( /* translators: %s: trade point name. */ __( 'Submits a 20-ОПП closing notice for «%s». All its registers must be closed first.', 'masterkasa' ), $p->name ) . ' ' . __( 'A 20-ОПП notice closes the place of business. It can\'t be reopened — a new notice creates a new one. All its registers must be closed first.', 'masterkasa' ), 'close' );
					Page::button(
						'masterkasa_reg_close_point',
						__( 'Close trade point', 'masterkasa' ),
						'delete',
						array(
							'point'      => (string) $p->kasa_id,
							'credential' => $first,
						),
						$q
					);
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		self::render_forms( 10 );
	}

	/**
	 * Register table (from the cabinet or created).
	 *
	 * @param array<int,object> $rows   Registers.
	 * @param object|null       $active Active register.
	 * @param string            $empty_text Text of the empty table.
	 * @return void
	 */
	private static function register_table( array $rows, $active, $empty_text ) {
		if ( ! $rows ) {
			echo '<p>' . esc_html( $empty_text ) . '</p>';
			return;
		}
		$keys = Credentials::active();
		echo '<table class="widefat striped masterkasa-registers masterkasa-table-actions"><thead><tr><th>' . esc_html__( 'Register', 'masterkasa' ) . '</th><th>' . esc_html__( 'Fiscal number', 'masterkasa' ) . '</th><th>' . esc_html__( 'Trade point', 'masterkasa' ) . '</th><th>' . esc_html__( 'Status', 'masterkasa' ) . '</th><th>' . esc_html__( 'Actions', 'masterkasa' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$is_active = $active && (int) $active->id === (int) $r->id;
			echo '<tr data-masterkasa-register="' . esc_attr( (string) $r->fiscal_number ) . '"><td><strong>' . esc_html( (string) $r->name ) . '</strong>' . ( $is_active ? ' <span class="masterkasa-badge">' . esc_html__( 'Active', 'masterkasa' ) . '</span>' : '' );
			if ( $r->last_error && ! in_array( $r->status, array( 'CLOSED', 'CLOSING' ), true ) ) {
				$msg = Messages::text( (string) $r->last_error );
				echo '<br><span class="masterkasa-error-text">' . esc_html( null !== $msg ? $msg : (string) $r->last_error ) . '</span>';
			}
			echo '</td><td>' . esc_html( (string) $r->fiscal_number ) . '</td><td>' . esc_html( $r->point_name ? (string) $r->point_name : '—' ) . '</td><td>' . wp_kses_post( self::chip( $r ) ) . '</td><td class="masterkasa-td-actions"><div class="masterkasa-actions">';
			if ( 'CLOSED' !== $r->status && $keys ) {
				self::connect_form( $r );
			}
			if ( (int) $r->connected && 'READY' === $r->status && ! $r->register_key_cipher ) {
				Page::button( 'masterkasa_reg_key', __( 'Confirm the register key', 'masterkasa' ), 'primary', array( 'register' => (string) $r->id ) );
			}
			if ( (int) $r->connected && 'READY' === $r->status && $r->register_key_cipher && ! $is_active ) {
				self::activate_button( $r, $active, 'manage' );
			}
			if ( ! in_array( $r->status, array( 'CLOSED', 'CLOSING' ), true ) && $keys ) {
				/* translators: %s: fiscal number. */
				$q = sprintf( __( 'Close register %s?', 'masterkasa' ), $r->fiscal_number ) . "\n\n" . self::confirm_text( __( 'MasterKasa submits a 1-ПРРО cancellation to the tax office, signed with your key. Issued receipts stay valid. The test register takes over.', 'masterkasa' ) . ' ' . __( 'A 1-ПРРО application cancels the register. Receipts already issued stay valid, but this register will never issue another one. Cancelling can\'t be undone.', 'masterkasa' ), 'close' );
				Page::button(
					'masterkasa_reg_close',
					__( 'Close register', 'masterkasa' ),
					'delete',
					array(
						'register'   => (string) $r->id,
						'credential' => $r->credential_ref ? (string) $r->credential_ref : (string) $keys[0]->credential_ref,
					),
					$q
				);
			}
			echo '</div></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * "Connect" / "Change signer" (an expandable block).
	 *
	 * @param object $r Register.
	 * @return void
	 */
	private static function connect_form( $r ) {
		$connected = (int) $r->connected;
		/* translators: %s: fiscal number. */
		$title = $connected ? sprintf( __( 'Signer of register %s', 'masterkasa' ), $r->fiscal_number ) : sprintf( /* translators: %s: fiscal number. */ __( 'Connect register %s', 'masterkasa' ), $r->fiscal_number );
		echo '<details class="masterkasa-connect"><summary class="button">' . esc_html( $connected ? __( 'Change signer', 'masterkasa' ) : __( 'Connect', 'masterkasa' ) ) . '</summary><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p><strong>' . esc_html( $title ) . '</strong></p>';
		$action = $connected ? 'masterkasa_reg_signer' : 'masterkasa_reg_connect';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="register" value="' . esc_attr( (string) $r->id ) . '">';
		wp_nonce_field( $action );
		echo '<p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html__( 'Signing key', 'masterkasa' ) . '</span>';
		self::key_select( 'credential', $r->credential_ref );
		echo '</label></p>';
		if ( $connected ) {
			echo '<p class="description">' . esc_html__( 'Pick the key this register will sign receipts with. The certificate must be in the tax registry (5-ПРРО), otherwise the tax service denies access. Tax groups stay as they are.', 'masterkasa' ) . '</p>';
		} else {
			echo '<fieldset><legend>' . esc_html__( 'Tax group', 'masterkasa' ) . '</legend><label><input type="radio" name="vat" value="0" checked> ' . esc_html__( 'Not a VAT payer', 'masterkasa' ) . '</label><br><label><input type="radio" name="vat" value="1"> ' . esc_html__( 'VAT payer (20%)', 'masterkasa' ) . '</label></fieldset>';
		}
		submit_button( $connected ? __( 'Change signer', 'masterkasa' ) : __( 'Connect', 'masterkasa' ), 'primary', 'submit', false );
		echo '</form></details>';
	}

	/**
	 * "Your filings".
	 *
	 * @param int $limit How many.
	 * @return void
	 */
	private static function render_forms( $limit ) {
		$forms = Wizard::recent( $limit );
		if ( ! $forms ) {
			return;
		}
		echo '<h3>' . esc_html__( 'Your filings', 'masterkasa' ) . '</h3><table class="widefat striped masterkasa-forms"><tbody>';
		foreach ( $forms as $f ) {
			echo '<tr data-kind="' . esc_attr( (string) $f->kind ) . '" data-status="' . esc_attr( (string) $f->status ) . '"><td>' . esc_html( Messages::form_kind( (string) $f->kind ) ) . '</td><td>' . esc_html( $f->name ? (string) $f->name : (string) $f->fiscal_number ) . '</td><td><span class="masterkasa-chip" data-status="' . esc_attr( (string) $f->status ) . '">' . esc_html( Messages::form_status( (string) $f->status ) ) . '</span></td><td>' . esc_html( Page::date( $f->updated_at ) ) . '</td></tr>';
			if ( 'rejected' === $f->status && $f->receipt_text ) {
				echo '<tr><td colspan="4"><pre>' . esc_html( (string) $f->receipt_text ) . '</pre></td></tr>';
			}
		}
		echo '</tbody></table>';
	}

	/**
	 * "New fiscal register" wizard.
	 *
	 * @param string $step Step.
	 * @return void
	 */
	private static function render_wizard( $step ) {
		echo '<p><a href="' . esc_url( Page::url( 'registers', array( 'view' => 'manage' ) ) ) . '">← ' . esc_html__( 'Manage registers', 'masterkasa' ) . '</a></p>';
		echo '<h2>' . esc_html__( 'New fiscal register', 'masterkasa' ) . '</h2>';
		if ( self::no_keys() ) {
			return;
		}
		echo '<p>' . esc_html__( 'MasterKasa files the tax forms for you and signs them with your DepositSign key. Your key is your consent — no codes, no extra signatures.', 'masterkasa' ) . '</p>';
		$names = array(
			'notice'   => __( 'Key notice', 'masterkasa' ),
			'point'    => __( 'Trade point', 'masterkasa' ),
			'register' => __( 'Register', 'masterkasa' ),
			'signer'   => __( 'Cashier or seal', 'masterkasa' ),
		);
		echo '<p class="masterkasa-steps">';
		foreach ( Wizard::STEPS as $i => $s ) {
			$label = ( $i + 1 ) . '. ' . $names[ $s ];
			echo $s === $step ? '<strong class="button button-primary" aria-current="step">' . esc_html( $label ) . '</strong> ' : '<a class="button" href="' . esc_url(
				Page::url(
					'registers',
					array(
						'view' => 'new',
						'step' => $s,
					)
				)
			) . '">' . esc_html( $label ) . '</a> ';
		}
		echo '</p>';
		$saved = get_transient( RegisterActions::WIZARD_PREFIX . get_current_user_id() );
		$saved = is_array( $saved ) && isset( $saved['step'] ) && $saved['step'] === $step ? $saved : array(
			'values' => array(),
			'errors' => array(),
		);
		$keys  = Credentials::active();
		if ( 'notice' === $step ) {
			echo '<h3>' . esc_html__( 'Key notice (J1391105)', 'masterkasa' ) . '</h3><p>' . esc_html__( 'A new key must be in the tax office register before any form is accepted. Submit this once per key.', 'masterkasa' ) . '</p>';
			Keys::render_notice_form( (string) $keys[0]->credential_ref, $keys[0], 'wizard' );
		} else {
			self::render_step( $step, $saved );
			delete_transient( RegisterActions::WIZARD_PREFIX . get_current_user_id() );
		}
		self::render_forms( 20 );
	}

	/**
	 * Steps point, register, signer.
	 *
	 * @param string              $step  Step.
	 * @param array<string,mixed> $saved Fields and errors of the previous attempt.
	 * @return void
	 */
	private static function render_step( $step, array $saved ) {
		$v           = static function ( $k, $d = '' ) use ( $saved ) {
			return isset( $saved['values'][ $k ] ) && '' !== $saved['values'][ $k ] ? (string) $saved['values'][ $k ] : (string) $d;
		};
		$err         = static function ( $k ) use ( $saved ) {
			if ( isset( $saved['errors'][ $k ] ) ) {
				echo '<p class="masterkasa-field-error">' . esc_html( Messages::validation( (string) $saved['errors'][ $k ] ) ) . '</p>';
			}
		};
		$consequence = array(
			'point'    => __( 'A 20-ОПП notice registers the place of business. Registers can only be created at a registered place of business.', 'masterkasa' ),
			'register' => __( 'A 1-ПРРО application registers the register with the tax service and gives it a fiscal number.', 'masterkasa' ),
			'signer'   => __( 'A 5-ПРРО application declares who signs receipts on this register: a cashier or the company seal.', 'masterkasa' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- "Revoke a cashier" choice, display only.
		$revoke = 'signer' === $step && isset( $_GET['action'] ) && 'revoke' === sanitize_key( wp_unslash( $_GET['action'] ) );
		if ( $revoke ) {
			$consequence['signer'] = __( 'A 5-ПРРО application revokes the signer. The register stops issuing receipts until a new signer is declared.', 'masterkasa' );
		}
		$wait = 'signer' === $step && ! $revoke ? 'signer' : 'submit';
		if ( 'signer' === $step && ! $revoke ) {
			foreach ( Wizard::recent( 50 ) as $f ) {
				if ( 'SIGNER' === $f->kind && 'registered' === $f->status ) {
					echo '<div class="notice notice-success inline"><p>' . esc_html__( 'This certificate is already in the tax registry — no need to file 5-ПРРО again. All that is left is to connect the register on the Registers page.', 'masterkasa' ) . ' <a class="button" href="' . esc_url( Page::url( 'registers', array( 'view' => 'manage' ) ) ) . '">' . esc_html__( 'Registers', 'masterkasa' ) . '</a></p></div>';
					return;
				}
			}
		}
		echo '<form method="post" class="masterkasa-wizard" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-masterkasa-confirm="' . esc_attr( self::confirm_text( $consequence[ $step ], $wait ) ) . '"><input type="hidden" name="action" value="masterkasa_wizard"><input type="hidden" name="step" value="' . esc_attr( $step ) . '">';
		wp_nonce_field( 'masterkasa_wizard' );
		echo '<p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html__( 'Sign with key', 'masterkasa' ) . '</span>';
		self::key_select( 'credential' );
		echo '</label></p>';
		if ( 'point' === $step ) {
			echo '<h3>' . esc_html__( 'Trade point (20-ОПП)', 'masterkasa' ) . '</h3>';
			echo '<p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html__( 'Name', 'masterkasa' ) . '</span><input type="text" class="regular-text" name="name" required value="' . esc_attr( $v( 'name' ) ) . '"></label><span class="description">' . esc_html__( 'Printed on receipts, e.g. «Online store example.ua»', 'masterkasa' ) . '</span></p>';
			$err( 'name' );
			self::select(
				'objectTypeCode',
				__( 'Object type', 'masterkasa' ),
				array(
					'321' => __( 'Shop (321)', 'masterkasa' ),
					'378' => __( 'Office (378)', 'masterkasa' ),
					'468' => __( 'Warehouse (468)', 'masterkasa' ),
				),
				$v( 'objectTypeCode', '321' )
			);
			self::katottg_field( $v( 'settlement' ), $v( 'katottg' ) );
			$err( 'katottg' );
			echo '<p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html__( 'Street', 'masterkasa' ) . '</span><input type="text" class="regular-text" name="street" required value="' . esc_attr( $v( 'street' ) ) . '"></label><span class="description">' . esc_html__( 'With its type, e.g. «вул. Хрещатик»', 'masterkasa' ) . '</span></p>';
			$err( 'street' );
			echo '<div class="masterkasa-field-pair"><p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html__( 'Building', 'masterkasa' ) . '</span><input type="text" name="building" required value="' . esc_attr( $v( 'building' ) ) . '"></label></p><p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html__( 'Apartment / office', 'masterkasa' ) . '</span><input type="text" name="apartment" value="' . esc_attr( $v( 'apartment' ) ) . '"></label></p></div>';
			$err( 'building' );
			self::select(
				'objectStateCode',
				__( 'Object state', 'masterkasa' ),
				array(
					'2' => __( 'In operation', 'masterkasa' ),
					'8' => __( 'Leased', 'masterkasa' ),
				),
				$v( 'objectStateCode', '2' )
			);
			self::select(
				'ownershipRightCode',
				__( 'Right of use', 'masterkasa' ),
				array(
					'1' => __( 'Ownership', 'masterkasa' ),
					'7' => __( 'Lease', 'masterkasa' ),
				),
				$v( 'ownershipRightCode', '1' )
			);
		} elseif ( 'register' === $step ) {
			echo '<h3>' . esc_html__( 'Register (1-ПРРО)', 'masterkasa' ) . '</h3>';
			$points = array();
			foreach ( Registry::points() as $p ) {
				if ( in_array( $p->status, array( 'registered', 'confirmed', 'submitted' ), true ) ) {
					$points[ (string) $p->kasa_id ] = $p->name . ( $p->address ? ' — ' . $p->address : '' );
				}
			}
			if ( ! $points ) {
				echo '<p>' . esc_html__( 'No place of business yet. Create one — a register cannot be set up without it.', 'masterkasa' ) . '</p></form>';
				return;
			}
			self::select( 'tradePointId', __( 'Trade point', 'masterkasa' ), $points, $v( 'tradePointId' ) );
			echo '<p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html__( 'Register name', 'masterkasa' ) . '</span><input type="text" class="regular-text" name="registerName" value="' . esc_attr( $v( 'registerName' ) ) . '"></label><span class="description">' . esc_html__( 'Optional. Default: MasterKassa', 'masterkasa' ) . '</span></p>';
		} else {
			echo '<h3>' . esc_html__( 'Cashier or electronic seal (5-ПРРО)', 'masterkasa' ) . '</h3><p>' . esc_html__( 'A personal key registers a cashier; an electronic seal needs no cashier — it signs for the business.', 'masterkasa' ) . '</p>';
			echo '<p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html__( 'Key to register', 'masterkasa' ) . '</span>';
			self::key_select( 'signerKey', $v( 'signerKey' ) );
			echo '</label></p>';
			$types = array(
				'cashier'       => __( 'Cashier', 'masterkasa' ),
				'chief_cashier' => __( 'Senior cashier', 'masterkasa' ),
				'revoke'        => __( 'Revoke (stop working)', 'masterkasa' ),
			);
			self::select( 'signerType', __( 'Role', 'masterkasa' ), $types, $revoke ? 'revoke' : $v( 'signerType', 'cashier' ) );
			echo '<p class="description masterkasa-seal-note">' . esc_html__( 'If an electronic seal is selected, it signs on behalf of the company, so no cashier is needed. MasterKit Kasa fills in the company name and tax number itself.', 'masterkasa' ) . '</p>';
		}
		self::render_dps_notice( $consequence[ $step ], $wait );
		submit_button( __( 'Submit to the tax office', 'masterkasa' ), $revoke ? 'delete' : 'primary', 'submit', false );
		echo '</form>';
	}

	/**
	 * Dropdown list.
	 *
	 * @param string                   $name     Name.
	 * @param string                   $label    Label.
	 * @param array<int|string,string> $options Value → text.
	 * @param string                   $selected Selected value.
	 * @return void
	 */
	private static function select( $name, $label, array $options, $selected ) {
		echo '<p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html( $label ) . '</span><select name="' . esc_attr( $name ) . '">';
		foreach ( $options as $k => $text ) {
			echo '<option value="' . esc_attr( (string) $k ) . '"' . selected( $selected, (string) $k, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></label></p>';
	}

	/**
	 * "Settlement" field with KATOTTG suggestions (admin.js) and manual code entry.
	 *
	 * @param string $settlement Name.
	 * @param string $code       Code.
	 * @return void
	 */
	private static function katottg_field( $settlement, $code ) {
		$cats = array(
			'O' => __( 'region', 'masterkasa' ),
			'K' => __( 'city', 'masterkasa' ),
			'P' => __( 'district', 'masterkasa' ),
			'H' => __( 'community', 'masterkasa' ),
			'M' => __( 'city', 'masterkasa' ),
			'T' => __( 'town', 'masterkasa' ),
			'C' => __( 'village', 'masterkasa' ),
			'X' => __( 'settlement', 'masterkasa' ),
			'B' => __( 'city district', 'masterkasa' ),
		);
		$txt  = array(
			'searching' => __( 'Searching…', 'masterkasa' ),
			'none'      => __( 'Nothing found. Check the spelling or enter the code manually.', 'masterkasa' ),
			/* translators: %s: KATOTTG code. */
			'chosen'    => __( 'KATOTTG code: %s', 'masterkasa' ),
			'cats'      => $cats,
		);
		echo '<div class="masterkasa-katottg" data-masterkasa-katottg="' . esc_url( rest_url( 'masterkasa/v1/katottg' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '" data-texts="' . esc_attr( (string) wp_json_encode( $txt ) ) . '">';
		echo '<p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html__( 'Settlement', 'masterkasa' ) . '</span><input type="search" class="regular-text" name="settlement" autocomplete="off" placeholder="' . esc_attr__( 'Kyiv', 'masterkasa' ) . '" value="' . esc_attr( $settlement ) . '" data-katottg-search="1"></label><span class="description">' . esc_html__( 'Start typing the name — we will fill in the KATOTTG code for the tax form.', 'masterkasa' ) . '</span></p>';
		echo '<ul class="masterkasa-katottg-list" data-katottg-list="1"></ul>';
		echo '<p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html__( 'KATOTTG code', 'masterkasa' ) . '</span><input type="text" class="regular-text" name="katottg" required pattern="UA\d{17}" placeholder="UA80000000000093317" value="' . esc_attr( $code ) . '" data-katottg-code="1"></label><span class="description">' . esc_html__( 'UA followed by 17 digits — the code of your settlement.', 'masterkasa' ) . '</span></p></div>';
	}
}
