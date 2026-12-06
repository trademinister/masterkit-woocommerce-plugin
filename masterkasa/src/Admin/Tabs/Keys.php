<?php
/**
 * "Signing keys" tab: DepositSign keys, the card of the company and the tax service registry, the J/F1391105 notice,
 * freezing, unfreezing, disconnecting signing, replacing the token (Kasa page), help.
 * The screen reads only the plugin tables.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin\Tabs;

use MasterKasa\Admin\Messages;
use MasterKasa\Admin\Page;
use MasterKasa\Admin\RegisterActions;
use MasterKasa\Connection;
use MasterKasa\Keys\Credentials;
use MasterKasa\Keys\Verification;
use MasterKasa\Registers\Wizard;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Keys tab.
 */
final class Keys {

	/**
	 * Renders the tab.
	 *
	 * @return void
	 */
	public static function render() {
		$row = Connection::get();
		if ( ! Connection::is_connected() || ! $row ) {
			echo '<p>' . esc_html__( 'The site is not connected to Kasa.', 'masterkasa' ) . '</p>';
			return;
		}
		$keys   = Credentials::all();
		$active = Credentials::active();
		$latest = $active ? end( $active ) : null;
		echo '<h2>' . esc_html__( 'Signing keys', 'masterkasa' ) . '</h2>';
		echo '<p>' . esc_html__( 'Keys live in DepositSign — MasterKasa never stores them. The token is entered on the Kasa page and is stored only in Kasa: connecting it is your consent to sign receipts.', 'masterkasa' ) . '</p>';
		if ( Credentials::has_sign_error() ) {
			echo '<div class="notice notice-error inline masterkasa-sign-error"><p>' . esc_html__( 'The DepositSign token no longer works. Replace it on the Kasa page.', 'masterkasa' ) . '</p></div>';
		}
		self::render_table( $keys );
		echo '<h2>' . esc_html__( 'DepositSign key and your company', 'masterkasa' ) . '</h2>';
		if ( ! $latest ) {
			self::render_connect( $row );
		} else {
			self::render_card( (string) $latest->credential_ref, $latest );
		}
		$v = $latest ? Verification::read( (string) $latest->credential_ref ) : null;
		KepHelp::render( $v && $v['problem'] && ! in_array( $v['problem'], array( 'MFA_REQUIRED', 'UNKNOWN' ), true ) ? (string) $v['problem'] : null );
	}

	/**
	 * Key table.
	 *
	 * @param array<int,object> $keys Keys.
	 * @return void
	 */
	private static function render_table( array $keys ) {
		global $wpdb;
		if ( ! $keys ) {
			echo '<div class="masterkasa-empty"><p><strong>' . esc_html__( 'No keys yet', 'masterkasa' ) . '</strong><br>' . esc_html__( 'Connect a DepositSign key to run a fiscal register.', 'masterkasa' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped masterkasa-keys"><thead><tr><th>' . esc_html__( 'Key', 'masterkasa' ) . '</th><th>' . esc_html__( 'Type', 'masterkasa' ) . '</th><th>' . esc_html__( 'Valid until', 'masterkasa' ) . '</th><th>' . esc_html__( 'Status', 'masterkasa' ) . '</th><th>' . esc_html__( 'Actions', 'masterkasa' ) . '</th></tr></thead><tbody>';
		foreach ( $keys as $k ) {
			$name  = $k->full_name ? (string) $k->full_name : (string) $k->credential_ref;
			$signs = $wpdb->get_col( $wpdb->prepare( 'SELECT fiscal_number FROM %i WHERE credential_ref = %s AND status <> %s', Store::t( 'registers' ), (string) $k->credential_ref, 'CLOSED' ) );
			echo '<tr data-masterkasa-key="' . esc_attr( (string) $k->credential_ref ) . '"><td><strong>' . esc_html( $name ) . '</strong>';
			if ( $k->owner_tax_id ) {
				echo '<br>' . esc_html( (string) $k->owner_tax_id );
			}
			/* translators: %s: fiscal numbers. */
			echo '<br><span class="description">' . esc_html( $signs ? sprintf( __( 'Signs register %s', 'masterkasa' ), implode( ', ', $signs ) ) : __( 'Signs no register', 'masterkasa' ) ) . '</span></td>';
			echo '<td>' . esc_html( 'seal' === $k->key_kind ? __( 'Seal', 'masterkasa' ) : __( 'Personal', 'masterkasa' ) ) . '</td><td>' . esc_html( $k->not_after ? wp_date( (string) get_option( 'date_format' ), Store::ts( $k->not_after ) ) : '—' );
			$days = $k->not_after ? (int) floor( ( Store::ts( $k->not_after ) - time() ) / DAY_IN_SECONDS ) : null;
			if ( null !== $days && $days <= 0 ) {
				echo ' <span class="masterkasa-badge masterkasa-badge-critical">' . esc_html__( 'Expired', 'masterkasa' ) . '</span>';
			} elseif ( null !== $days && $days <= 30 ) {
				/* translators: %d: days left. */
				echo ' <span class="masterkasa-badge masterkasa-badge-warning">' . esc_html( sprintf( _n( '%d day left', '%d days left', $days, 'masterkasa' ), $days ) ) . '</span>';
			}
			echo '</td><td><span class="masterkasa-chip" data-status="' . esc_attr( (string) $k->status ) . '">' . esc_html( Messages::key_status( (string) $k->status ) ) . '</span></td><td>';
			$hidden = array( 'credential' => (string) $k->credential_ref );
			if ( 'ACTIVE' === $k->status ) {
				Page::button( 'masterkasa_key_freeze', __( 'Freeze', 'masterkasa' ), 'secondary', $hidden );
			} elseif ( 'FROZEN' === $k->status ) {
				Page::button( 'masterkasa_key_unfreeze', __( 'Unfreeze', 'masterkasa' ), 'secondary', $hidden );
			}
			Page::button( 'masterkasa_key_rotate', __( 'Replace token', 'masterkasa' ), 'secondary', $hidden );
			/* translators: %s: key name. */
			Page::button( 'masterkasa_key_disconnect', __( 'Disconnect signing', 'masterkasa' ), 'delete', $hidden, sprintf( __( 'Disconnect signing with «%s»?', 'masterkasa' ), $name ) . "\n\n" . __( 'Open shifts on its registers are closed first, then the key is removed from MasterKit Kasa. To revoke it for good, reissue the token in your DepositSign cabinet.', 'masterkasa' ) );
			echo '</td></tr>';
			$twin = 'ACTIVE' === $k->status ? Credentials::twin_of( (string) $k->credential_ref ) : null;
			if ( $twin && (int) $twin->id < (int) $k->id ) {
				$twin_name = $twin->full_name ? (string) $twin->full_name : (string) $twin->credential_ref;
				/* translators: %s: key name. */
				echo '<tr class="masterkasa-twin"><td colspan="5"><div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'This certificate is already connected as «%s». Replace the token in that key and remove this duplicate.', 'masterkasa' ), $twin_name ) ) . '</p><p>';
				/* translators: %s: key name. */
				Page::button( 'masterkasa_key_rotate', sprintf( __( 'Replace token in «%s»', 'masterkasa' ), $twin_name ), 'primary', array( 'credential' => (string) $twin->credential_ref ) );
				/* translators: %s: key name. */
				Page::button( 'masterkasa_key_drop_twin', __( 'Remove duplicate', 'masterkasa' ), 'delete', $hidden, sprintf( __( 'Remove the duplicate key? It signs no register; the key «%s» stays.', 'masterkasa' ), $twin_name ) );
				echo '</p></div></td></tr>';
			}
		}
		echo '</tbody></table>';
	}

	/**
	 * No key: the "Connect" button and the warning about pinning the owner.
	 *
	 * @param object $row Connection.
	 * @return void
	 */
	private static function render_connect( $row ) {
		echo '<p>' . esc_html__( 'The token of your cloud key is entered on the Kasa page and stays only in Kasa. Connecting it is your consent to sign receipts — MasterKasa checks the key right away in the tax cabinet and loads your company data.', 'masterkasa' ) . '</p>';
		if ( ! (int) $row->owner_confirmed ) {
			echo '<div class="notice notice-info inline masterkasa-pin-warning"><p>' . esc_html__( 'The first key confirms the owner of this organization in Kasa: Kasa shows the statement to sign on its page, and with the same signature you accept the public offer. After that, critical actions (keys, access, disconnecting) are confirmed with this key on the Kasa page.', 'masterkasa' ) . '</p></div>';
		}
		Page::button( 'masterkasa_key_connect', __( 'Connect a DepositSign key', 'masterkasa' ), 'primary' );
	}

	/**
	 * Key card.
	 *
	 * @param string $ref Key.
	 * @param object $key Key row.
	 * @return void
	 */
	private static function render_card( $ref, $key ) {
		$v       = Verification::read( $ref );
		$hidden  = array( 'credential' => $ref );
		$problem = $v['problem'];
		if ( $problem ) {
			echo '<div class="notice ' . ( 'CABINET_UNAVAILABLE' === $problem ? 'notice-warning' : 'notice-error' ) . ' inline masterkasa-key-problem" data-problem="' . esc_attr( (string) $problem ) . '"><p>' . esc_html( Messages::key_problem( (string) $problem ) ) . '</p>';
			if ( $v['message'] && Messages::key_problem( (string) $problem ) !== $v['message'] ) {
				echo '<p class="description">' . esc_html( (string) $v['message'] ) . '</p>';
			}
			echo '<div class="masterkasa-actions"><a class="button" href="#masterkasa-kep-help" data-masterkasa-open-help="1">' . esc_html__( 'Help', 'masterkasa' ) . '</a>';
			Page::button( 'masterkasa_key_verify', __( 'Check the key again', 'masterkasa' ), 'secondary', $hidden );
			echo '</div></div>';
		}
		$notice   = $v['notice'];
		$inflight = $notice && in_array( $notice['status'], Wizard::IN_FLIGHT, true );
		if ( $inflight ) {
			Registers::render_sent( 'submit' );
		}
		if ( $notice ) {
			echo '<p><strong>' . esc_html__( 'Notice to the tax office', 'masterkasa' ) . ':</strong> <span class="masterkasa-chip" data-status="' . esc_attr( (string) $notice['status'] ) . '">' . esc_html( Messages::form_status( (string) $notice['status'] ) ) . '</span></p>';
			if ( ( $inflight || 'registered' === $notice['status'] ) && 'registered' !== $v['registry'] ) {
				echo '<p class="description">' . esc_html__( 'The tax office usually answers within minutes. After acceptance the registry updates in about 1.5 hours. MasterKasa checks the key by itself for up to two days: every 15 minutes at first, then hourly.', 'masterkasa' ) . '</p>';
			}
			if ( 'rejected' === $notice['status'] ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The tax office rejected the notice. Fix the details and submit again.', 'masterkasa' ) . '</p>' . ( $notice['receiptText'] ? '<pre>' . esc_html( (string) $notice['receiptText'] ) . '</pre>' : '' ) . '</div>';
			}
		}
		$answer = $v['registryAnswer'];
		if ( 'unknown' === $v['registry'] && null === $answer && ! $notice && 'NOT_IN_REGISTRY' !== $problem ) {
			echo '<div class="notice notice-info inline masterkasa-registry-ask"><p><strong>' . esc_html__( 'Is the key already registered with the tax office?', 'masterkasa' ) . '</strong><br>' . esc_html__( 'The tax cabinet has not answered yet. Tell us how it is: we keep checking anyway and update the status as soon as the cabinet replies.', 'masterkasa' ) . '</p><p>';
			Page::button( 'masterkasa_key_answer', __( 'Yes, it is registered', 'masterkasa' ), 'secondary', $hidden + array( 'answer' => 'registered' ) );
			Page::button( 'masterkasa_key_answer', __( 'Not yet registered', 'masterkasa' ), 'secondary', $hidden + array( 'answer' => 'not_registered' ) );
			echo '</p></div>';
		}
		if ( 'registered' === $answer && 'unknown' === $v['registry'] ) {
			echo '<p class="description">' . esc_html__( 'You told us the key is registered. We keep checking the tax cabinet for up to two days — the status will update on its own.', 'masterkasa' ) . '</p>';
			Page::button( 'masterkasa_key_answer', __( 'The key is not registered', 'masterkasa' ), 'secondary', $hidden + array( 'answer' => 'not_registered' ) );
		}
		if ( ( 'NOT_IN_REGISTRY' === $problem || 'not_registered' === $answer ) && ( ! $notice || 'rejected' === $notice['status'] ) ) {
			self::render_notice_form( $ref, $key, 'keys' );
		}
		echo '<div class="masterkasa-company masterkasa-box">';
		$c = $v['company'];
		if ( $c ) {
			echo '<p><strong>' . esc_html( $c['shortName'] ? (string) $c['shortName'] : (string) $c['name'] ) . '</strong>' . ( $c['shortName'] && $c['name'] && $c['name'] !== $c['shortName'] ? '<br>' . esc_html( (string) $c['name'] ) : '' ) . '</p><table class="form-table" role="presentation"><tbody>';
			foreach ( array(
				__( 'Tax ID', 'masterkasa' )     => $c['taxId'],
				__( 'Tax office', 'masterkasa' ) => $c['taxOffice'],
				__( 'Trade points in the cabinet', 'masterkasa' ) => $c['objects'],
				__( 'Registers in the cabinet', 'masterkasa' ) => $c['prro'],
			) as $label => $value ) {
				echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( null === $value || '' === $value ? '—' : (string) $value ) . '</td></tr>';
			}
			echo '</tbody></table>';
		} else {
			echo '<p class="description">' . esc_html__( 'Company data will appear after the tax cabinet answers.', 'masterkasa' ) . '</p>';
		}
		$labels = array(
			'registered'     => __( 'Key is registered', 'masterkasa' ),
			'not_registered' => __( 'Key is not registered yet', 'masterkasa' ),
			'unknown'        => __( 'Not checked yet', 'masterkasa' ),
		);
		echo '<p><strong>' . esc_html__( 'Tax office registry', 'masterkasa' ) . ':</strong> <span class="masterkasa-chip" data-registry="' . esc_attr( (string) $v['registry'] ) . '">' . esc_html( $labels[ $v['registry'] ] ) . '</span></p><div class="masterkasa-actions">';
		echo '<a class="button" href="#masterkasa-kep-help" data-masterkasa-open-help="1">' . esc_html__( 'Help', 'masterkasa' ) . '</a>';
		Page::button( 'masterkasa_key_verify', __( 'Check the key again', 'masterkasa' ), 'secondary', $hidden );
		echo '</div></div>';
		Page::button( 'masterkasa_key_connect', __( 'Connect another key', 'masterkasa' ), 'secondary' );
	}

	/**
	 * J/F1391105 notice form (key card and the first wizard step).
	 *
	 * @param string      $ref  Key.
	 * @param object|null $key  Key row.
	 * @param string      $from keys | wizard.
	 * @return void
	 */
	public static function render_notice_form( $ref, $key, $from ) {
		$conn   = Connection::get();
		$saved  = get_transient( RegisterActions::WIZARD_PREFIX . get_current_user_id() );
		$saved  = is_array( $saved ) && 'notice' === $saved['step'] ? $saved : array(
			'values' => array(),
			'errors' => array(),
		);
		$val    = static function ( $k, $fallback ) use ( $saved ) {
			return isset( $saved['values'][ $k ] ) && '' !== $saved['values'][ $k ] ? (string) $saved['values'][ $k ] : (string) $fallback;
		};
		$err    = static function ( $k ) use ( $saved ) {
			return isset( $saved['errors'][ $k ] ) ? '<p class="masterkasa-field-error">' . esc_html( Messages::validation( (string) $saved['errors'][ $k ] ) ) . '</p>' : '';
		};
		$wizard = 'wizard' === $from;
		echo '<div class="masterkasa-notice-form">';
		if ( ! $wizard ) {
			echo '<h3>' . esc_html__( 'Register the key with the tax office', 'masterkasa' ) . '</h3><p>' . esc_html__( 'MasterKasa fills in the J1391105 / F1391105 notice, signs it with this key and sends it to the tax office through MasterKit Kasa. You only confirm who owns the key.', 'masterkasa' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-masterkasa-confirm="' . esc_attr( Registers::confirm_text( __( 'A J1391105 notice puts your key into the tax service registry. Without it no application is accepted.', 'masterkasa' ), 'submit' ) ) . '">';
		echo '<input type="hidden" name="action" value="masterkasa_key_notice"><input type="hidden" name="credential" value="' . esc_attr( $ref ) . '"><input type="hidden" name="from" value="' . esc_attr( $from ) . '">';
		wp_nonce_field( 'masterkasa_key_notice' );
		echo '<p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html( $wizard ? __( 'Full name', 'masterkasa' ) : __( 'Key owner\'s full name', 'masterkasa' ) ) . '</span><input type="text" class="regular-text" name="fullName" required value="' . esc_attr( $val( 'fullName', $key && $key->full_name ? $key->full_name : ( $conn ? $conn->owner_name : '' ) ) ) . '"></label></p>' . wp_kses_post( $err( 'fullName' ) );
		echo '<p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html( $wizard ? __( 'Tax ID (РНОКПП)', 'masterkasa' ) : __( 'Owner\'s tax ID (РНОКПП)', 'masterkasa' ) ) . '</span><input type="text" class="regular-text" name="taxId" required pattern="(\d{10}|\d{9}|[А-ЯІЇЄҐ]{2}\d{6})" value="' . esc_attr( $val( 'taxId', $key && $key->owner_tax_id ? $key->owner_tax_id : '' ) ) . '"></label></p>' . wp_kses_post( $err( 'taxId' ) );
		$pos = $val( 'position', $key && 'seal' === $key->key_kind ? 'Печатка' : 'Директор' );
		echo '<p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html( $wizard ? __( 'Position', 'masterkasa' ) : __( 'Role', 'masterkasa' ) ) . '</span><select name="position">';
		$names = array(
			'Директор'           => __( 'Director', 'masterkasa' ),
			'Печатка'            => __( 'Seal', 'masterkasa' ),
			'Уповноважена особа' => __( 'Authorised person', 'masterkasa' ),
		);
		foreach ( $names as $p => $label ) {
			echo '<option value="' . esc_attr( $p ) . '"' . selected( $pos, $p, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label></p>';
		echo '<p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html__( 'Contact phone', 'masterkasa' ) . '</span><input type="tel" class="regular-text" name="phone" required pattern="\+?[0-9\(\) \-]{5,20}" placeholder="+380…" value="' . esc_attr( $val( 'phone', '' ) ) . '"></label></p>' . wp_kses_post( $err( 'phone' ) );
		Registers::render_dps_notice( __( 'A J1391105 notice puts your key into the tax service registry. Without it no application is accepted.', 'masterkasa' ), 'submit' );
		submit_button( __( 'Submit notice', 'masterkasa' ), 'primary', 'submit', false );
		echo '</form></div>';
		if ( isset( $saved['step'] ) ) {
			delete_transient( RegisterActions::WIZARD_PREFIX . get_current_user_id() );
		}
	}
}
