<?php
/**
 * Sections of "Settings" that are separate forms below the main one: "Change the register's groups"
 * and "Access for MasterKit bookkeeping".
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin\Tabs;

use MasterKasa\Admin\Page;
use MasterKasa\Connection;
use MasterKasa\Reader\Access;
use MasterKasa\Registers\Shifts;
use MasterKasa\Registers\TaxGroups;
use MasterKasa\Settings\TaxLetters;

defined( 'ABSPATH' ) || exit;

/**
 * Register groups and accountant access.
 */
final class RegisterSettings {

	/**
	 * Preset label.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	public static function preset_label( $code ) {
		$t = array(
			'p1' => __( 'VAT 20%', 'masterkasa' ),
			'p2' => __( 'No VAT', 'masterkasa' ),
			'p3' => __( 'VAT 20% + excise 5%', 'masterkasa' ),
			'p4' => __( 'VAT 7%', 'masterkasa' ),
			'p5' => __( 'VAT 0%', 'masterkasa' ),
			'p6' => __( 'No VAT + excise 5%', 'masterkasa' ),
			'p7' => __( 'Not subject to VAT', 'masterkasa' ),
			'p9' => __( 'VAT 14%', 'masterkasa' ),
		);
		return isset( $t[ $code ] ) ? $t[ $code ] : $code;
	}

	/**
	 * "Change the register's groups": only for a connected register; the button is disabled while the shift is open.
	 *
	 * @return void
	 */
	public static function render_tax_change() {
		$reg = Settings::active_register();
		if ( ! $reg || ! (int) $reg->connected || ! $reg->registrar_id ) {
			return;
		}
		$groups = Settings::groups( $reg );
		$shift  = Shifts::stored_state( $reg );
		echo '<h3 id="masterkasa-tax-change">' . esc_html__( 'Change the register\'s groups', 'masterkasa' ) . '</h3><p class="description">' . esc_html__( 'Groups change in the register itself and apply to new receipts; refunds of older receipts follow those receipts\' groups. A non-VAT payer needs only «No VAT».', 'masterkasa' ) . '</p>';
		if ( 'open' === $shift ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'The shift is open: register groups change only between shifts. Close the shift — the Z-report goes to the tax office, the next receipt opens a new one.', 'masterkasa' ) . '</p><p>';
			Page::button(
				'masterkasa_shift_close',
				__( 'Close shift (Z-report)', 'masterkasa' ),
				'secondary',
				array(
					'register' => (string) $reg->id,
					'from'     => 'settings',
				),
				/* translators: %s: register name. */
				sprintf( __( 'Close the shift on «%s»?', 'masterkasa' ), $reg->name ) . "\n\n" . __( 'MasterKit Kasa closes the shift and files the Z-report with the tax office. The next receipt opens a new shift automatically.', 'masterkasa' )
			);
			echo '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="masterkasa-tax-change" data-masterkasa-confirm="' . esc_attr( __( 'Change the register\'s tax groups?', 'masterkasa' ) . "\n\n" . __( 'The register will get the chosen groups. New receipts will use them.', 'masterkasa' ) ) . '"><input type="hidden" name="action" value="masterkasa_tax_groups"><input type="hidden" name="register" value="' . esc_attr( (string) $reg->id ) . '">';
		wp_nonce_field( 'masterkasa_tax_groups' );
		echo '<fieldset><legend><strong>' . esc_html__( 'Keep:', 'masterkasa' ) . '</strong></legend>';
		foreach ( $groups as $g ) {
			echo '<label class="masterkasa-check"><input type="checkbox" name="keep[]" value="' . esc_attr( (string) $g['letter'] ) . '" checked> ' . esc_html( TaxLetters::group_label( $g ) ) . '</label>';
		}
		echo '</fieldset><fieldset class="masterkasa-fieldset"><legend><strong>' . esc_html__( 'Add:', 'masterkasa' ) . '</strong></legend>';
		foreach ( TaxGroups::available( $groups ) as $code ) {
			echo '<label class="masterkasa-check"><input type="checkbox" name="add[]" value="' . esc_attr( $code ) . '"> ' . esc_html( implode( ', ', TaxLetters::letters( TaxGroups::preset( $code ) ) ) . ' — ' . self::preset_label( $code ) ) . '</label>';
		}
		echo '</fieldset><p>';
		submit_button( __( 'Apply to register', 'masterkasa' ), 'secondary', 'submit', false, 'open' === $shift ? array( 'disabled' => 'disabled' ) : array() );
		echo '</p></form>';
	}

	/**
	 * "Access for MasterKit bookkeeping".
	 *
	 * @return void
	 */
	public static function render_reader() {
		$row  = Connection::get();
		$view = Access::view( $row );
		echo '<h2 id="masterkasa-reader">' . esc_html__( 'Access for MasterKit bookkeeping', 'masterkasa' ) . '</h2><p class="description">' . esc_html__( 'A read-only token for MasterKit · Облік ФОП: it sees your registers, receipts, shifts and Z-reports, and cannot issue or change anything.', 'masterkasa' ) . '</p>';
		if ( ! $view['ready'] ) {
			echo '<p>' . esc_html__( 'Available once the store is connected to MasterKit Kasa — finish the setup first.', 'masterkasa' ) . '</p>';
			return;
		}
		$token = Access::take_token( get_current_user_id() );
		if ( $token ) {
			echo '<div class="masterkasa-reader-token masterkasa-box masterkasa-box-warning"><h3>' . esc_html__( 'Token for bookkeeping', 'masterkasa' ) . '</h3><div class="notice notice-warning inline"><p>' . esc_html__( 'Shown only once: MasterKasa deletes it after this page. Copy it now — if it is lost, generate a new one.', 'masterkasa' ) . '</p></div>';
			echo '<p class="masterkasa-field"><label><span class="masterkasa-field-label">' . esc_html__( 'Token', 'masterkasa' ) . '</span><input type="text" readonly class="large-text code" value="' . esc_attr( (string) $token['token'] ) . '" data-masterkasa-copy-source="1" autocomplete="off"></label></p>';
			if ( $token['expiresAt'] ) {
				/* translators: %s: date. */
				echo '<p>' . esc_html( sprintf( __( 'Valid until %s.', 'masterkasa' ), Page::date( (string) $token['expiresAt'] ) ) ) . '</p>';
			}
			echo '<p class="description">' . esc_html__( 'Paste it yourself into your own bookkeeping account: MasterKit · Облік ФОП → Settings → PRRO and receipts → MasterKasa provider → key field.', 'masterkasa' ) . '</p>';
			echo '<p><button type="button" class="button button-primary" data-masterkasa-copy="1" data-copied="' . esc_attr__( 'Copied', 'masterkasa' ) . '" data-failed="' . esc_attr__( 'Could not copy automatically — select the token and copy it by hand.', 'masterkasa' ) . '">' . esc_html__( 'Copy', 'masterkasa' ) . '</button> <a class="button" href="' . esc_url( Page::url( 'settings' ) . '#masterkasa-reader' ) . '">' . esc_html__( 'Done', 'masterkasa' ) . '</a></p></div>';
		}
		if ( 'none' === $view['state'] ) {
			echo '<p>' . esc_html__( 'No token has been generated yet.', 'masterkasa' ) . '</p>';
			Page::button( 'masterkasa_reader_issue', __( 'Generate token for receipts and Z-reports', 'masterkasa' ), 'primary' );
			return;
		}
		$exp = Page::date( $view['expiresAt'] );
		if ( 'expiring' === $view['state'] ) {
			/* translators: %s: date. */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'The token expires on %s. Generate a new one and paste it into your bookkeeping, otherwise new receipts will stop arriving.', 'masterkasa' ), $exp ) ) . '</p></div>';
		} elseif ( 'expired' === $view['state'] ) {
			/* translators: %s: date. */
			echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( __( 'The token expired on %s. Bookkeeping no longer receives receipts — generate a new one.', 'masterkasa' ), $exp ) ) . '</p></div>';
		}
		/* translators: 1: issue date, 2: expiry date. */
		echo '<p>' . esc_html( sprintf( __( 'Token issued %1$s, valid until %2$s.', 'masterkasa' ), Page::date( $view['issuedAt'] ), $exp ) ) . '</p><div class="masterkasa-actions">';
		Page::button( 'masterkasa_reader_reissue', __( 'Generate again', 'masterkasa' ), 'secondary', array(), __( 'Generate a new token?', 'masterkasa' ) . "\n\n" . __( 'The current token will stop working right away. Paste the new one into your bookkeeping, otherwise receipts will stop arriving.', 'masterkasa' ) );
		Page::button( 'masterkasa_reader_revoke', __( 'Revoke access', 'masterkasa' ), 'delete', array(), __( 'Revoke bookkeeping access?', 'masterkasa' ) . "\n\n" . __( 'The token will stop working right away and bookkeeping will no longer see receipts and Z-reports. You can generate a new one at any time.', 'masterkasa' ) );
		echo '</div>';
	}
}
