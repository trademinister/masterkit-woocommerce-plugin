<?php
/**
 * Help "The tax office does not accept the key: what to do".
 * The steps about entering the token describe the Kasa page, where the token is entered.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin\Tabs;

defined( 'ABSPATH' ) || exit;

/**
 * KEP help.
 */
final class KepHelp {

	/**
	 * Help sections.
	 *
	 * @return array<string,array{title:string,sign:string,meaning:string,steps:string[],note?:string}>
	 */
	public static function sections() {
		return array(
			'NOT_IN_REGISTRY'       => array(
				'title'   => __( 'The tax office does not know your key yet', 'masterkasa' ),
				'sign'    => __( 'The tax office receipt says: “Invalid signature — the certificate is not in the register of registered certificates”. Or MasterKasa shows: “The certificate is not in the tax office registry”.', 'masterkasa' ),
				'meaning' => __( 'The key is new and the tax office has not added it to its registry yet. Until the key is in the registry, the tax office rejects everything signed with it: both receipts and register applications.', 'masterkasa' ),
				'steps'   => array(
					__( 'Right here, under the company details, a “Register the key with the tax office” block appears. Nothing else needs to be opened.', 'masterkasa' ),
					__( 'Say whose key it is: full name and tax ID of the owner and the role — “Director” for the personal key of the head or “Seal” for an electronic seal. Add a contact phone.', 'masterkasa' ),
					__( 'Click “Submit notice”. Through MasterKit Kasa, MasterKasa fills in the J1391105 (company) or F1391105 (sole trader) notice itself, signs it with this very DepositSign key and sends it to the tax office.', 'masterkasa' ),
					__( 'The notice status is shown right here: “Submitted” → “Registered”. The tax office usually sends receipt no. 2 within a few minutes, sometimes within one working day.', 'masterkasa' ),
					__( 'After the receipt, be patient: the tax office does not update the registry at once. From experience, the register state request starts working about 40 minutes later, and signing documents (receipts, applications) about 30 minutes after that. About an hour and a half in total.', 'masterkasa' ),
					__( 'During this time the errors “the certificate is not in the registry” or “no access to the PRRO” are normal. Change nothing and do not submit the notice again: MasterKasa checks the key itself for up to two days — every 15 minutes at first, then hourly — and shows when everything works.', 'masterkasa' ),
				),
				'note'    => __( 'If the tax office rejected the notice, the text of its answer appears next to the status. Fix the details in the same block and submit again.', 'masterkasa' ),
			),
			'CABINET_ACCESS_DENIED' => array(
				'title'   => __( 'The tax cabinet does not let this key in', 'masterkasa' ),
				'sign'    => __( 'MasterKasa shows: “The electronic cabinet rejected the signature”.', 'masterkasa' ),
				'meaning' => __( 'The cabinet did not recognise the key as a key of this taxpayer, or the key is invalid.', 'masterkasa' ),
				'steps'   => array(
					__( 'Make sure this is the key of the head or the electronic seal of exactly the company or sole trader whose store you are connecting.', 'masterkasa' ),
					__( 'Check the certificate expiry date: an expired key must be reissued at your certification centre (QTSP).', 'masterkasa' ),
					__( 'In the DepositSign cabinet, check that the token was created for this key and not for another one.', 'masterkasa' ),
					__( 'If the key is new, first go through the section “The tax office does not know your key yet”.', 'masterkasa' ),
				),
			),
			'TIN_MISMATCH'          => array(
				'title'   => __( 'A key of another taxpayer', 'masterkasa' ),
				'sign'    => __( 'MasterKasa shows: the tax number in the key does not match the company already connected.', 'masterkasa' ),
				'meaning' => __( 'One taxpayer is connected to one store. The key belongs to another company or another sole trader.', 'masterkasa' ),
				'steps'   => array(
					__( 'Connect the key of the head or the seal of the same company already shown in MasterKasa.', 'masterkasa' ),
					__( 'If the store really moved to another taxpayer, write to us and we will move the register correctly.', 'masterkasa' ),
				),
			),
			'KEY_REJECTED'          => array(
				'title'   => __( 'DepositSign did not sign the document', 'masterkasa' ),
				'sign'    => __( 'MasterKasa shows a signing error or “the details do not fit”.', 'masterkasa' ),
				'meaning' => __( 'The cloud key storage could not sign the document with these details.', 'masterkasa' ),
				'steps'   => array(
					__( 'Click “Replace token” and on the Kasa page check the Client ID, the token and the key password — they are easy to mix up or to copy with a space.', 'masterkasa' ),
					__( 'In the DepositSign cabinet, turn off two-factor confirmation (2FA) for this token. Otherwise every signature waits for your phone and automatic receipts are impossible.', 'masterkasa' ),
					__( 'Make sure the token is not revoked and has not expired. If needed, create a new token and replace it on the Kasa page.', 'masterkasa' ),
				),
			),
			'CABINET_UNAVAILABLE'   => array(
				'title'   => __( 'The tax cabinet is temporarily not answering', 'masterkasa' ),
				'sign'    => __( 'MasterKasa shows: “The electronic cabinet is unavailable”.', 'masterkasa' ),
				'meaning' => __( 'The tax office is not answering right now. Your key may be fine.', 'masterkasa' ),
				'steps'   => array(
					__( 'Change nothing — just check the key again in a few minutes.', 'masterkasa' ),
					__( 'If the cabinet does not answer for more than an hour, write to us: we will check the state of MasterKit Kasa and the connection to the tax office.', 'masterkasa' ),
				),
			),
		);
	}

	/**
	 * Renders the help; the section of the problem comes first and expanded.
	 *
	 * @param string|null $focus Problem.
	 * @return void
	 */
	public static function render( $focus = null ) {
		$sections = self::sections();
		if ( $focus && isset( $sections[ $focus ] ) ) {
			$sections = array( $focus => $sections[ $focus ] ) + $sections;
		}
		echo '<details class="masterkasa-kep-help" id="masterkasa-kep-help"' . ( $focus && isset( $sections[ $focus ] ) ? ' open' : '' ) . '><summary><strong>' . esc_html__( 'The tax office does not accept the key: what to do', 'masterkasa' ) . '</strong></summary>';
		echo '<p>' . esc_html__( 'MasterKasa checks your key at once: through MasterKit Kasa it goes to the taxpayer\'s Electronic cabinet with it and looks whether the tax office knows it. Everything happens here, in the plugin — no need to open the cabinet separately. Find your situation below.', 'masterkasa' ) . '</p>';
		foreach ( $sections as $id => $sec ) {
			$open = $id === $focus;
			echo '<div data-kep-help="' . esc_attr( $id ) . '" class="masterkasa-kep-section' . ( $open ? ' is-open' : '' ) . '">';
			echo '<h3>' . esc_html( $sec['title'] ) . '</h3>';
			echo '<p><strong>' . esc_html__( 'Sign', 'masterkasa' ) . ':</strong> ' . esc_html( $sec['sign'] ) . '</p>';
			echo '<p><strong>' . esc_html__( 'What it means', 'masterkasa' ) . ':</strong> ' . esc_html( $sec['meaning'] ) . '</p>';
			echo '<p><strong>' . esc_html__( 'What to do', 'masterkasa' ) . ':</strong></p><ol>';
			foreach ( $sec['steps'] as $step ) {
				echo '<li>' . esc_html( $step ) . '</li>';
			}
			echo '</ol>';
			if ( ! empty( $sec['note'] ) ) {
				echo '<p class="description">' . esc_html( $sec['note'] ) . '</p>';
			}
			echo '</div>';
		}
		echo '<p>' . esc_html__( 'When everything is done, click “Check the key again”. Nothing has to be entered again.', 'masterkasa' ) . '</p></details>';
	}
}
