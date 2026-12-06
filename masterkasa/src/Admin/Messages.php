<?php
/**
 * Error texts for the merchant: code → translated string. The only place where an error code
 * (from the plugin, or from Kasa without the user field) becomes text on the screen. English
 * exception literals never reach the screen.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin;

use MasterKasa\Kasa\KasaException;

defined( 'ABSPATH' ) || exit;

/**
 * Code map.
 */
final class Messages {

	/**
	 * Text by code; null when the code is not in the map.
	 *
	 * @param string $code Code.
	 * @return string|null
	 */
	public static function text( $code ) {
		switch ( $code ) {
			case 'CONNECT_CANCELLED':
			case 'access_denied':
				return __( 'Cancelled on the Kasa page.', 'masterkasa' );
			case 'CONNECT_STATE_INVALID':
				return __( 'The link has expired, was already used or was opened by another user. Start again.', 'masterkasa' );
			case 'CONNECT_CODE_MISSING':
				return __( 'Kasa did not return a connection code. Click “Connect to Kasa” again.', 'masterkasa' );
			case 'CONNECT_CODE_INVALID':
				return __( 'Kasa did not accept the connection code (it is valid for 10 minutes and only once). Click “Connect to Kasa” again.', 'masterkasa' );
			case 'CONNECT_RESPONSE_INVALID':
				return __( 'Kasa returned an incomplete response. Try again in a minute.', 'masterkasa' );
			case 'NETWORK':
				return __( 'Kasa is not reachable from this site. Check that the server can make outgoing HTTPS requests and try again.', 'masterkasa' );
			case 'NOT_CONNECTED':
				return __( 'The site is not connected to Kasa.', 'masterkasa' );
			case 'CONNECTION_ROW_MISSING':
				return __( 'Plugin data is missing. Deactivate and activate the plugin.', 'masterkasa' );
			case 'MFA_ALREADY_ENROLLED':
			case 'MFA_NOT_ENROLLED':
				return __( 'The Kasa key of this site has lost its confirmation secret. Connect to Kasa again.', 'masterkasa' );
			case 'MFA_SECRET_MISSING':
			case 'MFA_TOKEN_MISSING':
				return __( 'Kasa did not confirm the access key of this site. Try again in a minute.', 'masterkasa' );
			case 'MFA_CODE_REPLAY':
			case 'MFA_LOCKED':
				return __( 'Kasa is busy confirming the access key. Try again in a minute.', 'masterkasa' );
			case 'TEST_REGISTER_NOT_FOUND':
				return __( 'The test register was not found in Kasa after creation. Try again.', 'masterkasa' );
			case 'REGISTER_KEY_MISSING':
				return __( 'Kasa did not return a register key. Try again.', 'masterkasa' );
			case 'KASA_API_URL_MOVED':
				return __( 'The Kasa address configured on this site answers with a redirect. Ask the site administrator to check the MASTERKASA_API_URL constant in wp-config.php.', 'masterkasa' );
			case 'SOURCE_NOT_ALLOWED':
			case 'ACCESS_LOST':
				return __( 'Kasa no longer accepts the access key of this site: the site was disconnected or connected again from another place. Connect to Kasa again.', 'masterkasa' );
			case 'RATE_LIMITED':
				return __( 'Kasa temporarily limited requests from this server. The plugin will try again later.', 'masterkasa' );
			case 'SITE_URL_CHANGED':
				return __( 'The site address has changed since it was connected to Kasa. Choose what happened in the notice at the top of the page.', 'masterkasa' );
			case 'OFFER_ACCEPT_REQUIRED':
				return __( 'Kasa asks to accept the new version of the public offer before creating registers. Click “Accept the new offer version”.', 'masterkasa' );
			case 'KEP_CHALLENGE_NOT_SIGNED':
				return __( 'The action was not confirmed on the Kasa page. Start again.', 'masterkasa' );
			case 'KEP_CHALLENGE_USED':
				return __( 'This confirmation was already used. Start again.', 'masterkasa' );
			case 'KEP_CHALLENGE_EXPIRED':
			case 'KEP_CHALLENGE_NOT_FOUND':
				return __( 'The confirmation has expired (it is valid for 15 minutes). Start again.', 'masterkasa' );
			case 'KEP_CHALLENGE_MISMATCH':
				return __( 'The confirmed action does not match the request. Start again.', 'masterkasa' );
			case 'KEP_CHALLENGE_PRINCIPAL_MISMATCH':
				return __( 'The confirmation was issued to another access key (the site was connected again). Start again.', 'masterkasa' );
			case 'KEP_CONFIRMATION_REQUIRED':
				return __( 'Kasa requires confirming this action on its page. Start again.', 'masterkasa' );
			case 'CONFIRM_BUSY':
				return __( 'Another confirmation of this action is not finished yet. Finish it on the Kasa page or start again.', 'masterkasa' );
			case 'BUSY':
				return __( 'This action is already running. Wait a minute and refresh the page.', 'masterkasa' );
			case 'NOT_SITE_TENANT':
				return __( 'This Kasa organization is not connected through a website. Contact MasterKit support.', 'masterkasa' );
			case 'NO_REGISTER':
				return __( 'Register not found.', 'masterkasa' );
			case 'REGISTER_KEY_PENDING':
				return __( 'The register key is not issued yet: confirm it on the Connection tab, or wait — setup issues it in the background.', 'masterkasa' );
			case 'SHIFT_FAILED':
				return __( 'The register shift was closing when the receipt arrived, and Kasa refused the receipt. Kasa keeps this refusal for the receipt, so a retry returns the same answer; contact MasterKit support.', 'masterkasa' );
			case 'RETRY_NOT_USEFUL':
				return __( 'Retry will not help yet: first replace the signing key token or password on the Kasa page.', 'masterkasa' );
			case 'RETRY_NOT_ALLOWED':
				return __( 'Kasa does not allow retrying this receipt.', 'masterkasa' );
			case 'REGISTER_NOT_READY':
				return __( 'Register not ready', 'masterkasa' );
			case 'OFFER_NOT_ACCEPTED':
				return __( 'Kasa asks to accept the new version of the public offer before a fiscal register works. Click “Accept the new offer version” on the Overview tab.', 'masterkasa' );
			case 'SITE_OWNER_NOT_PINNED':
			case 'KEP_OWNER_NOT_PINNED':
				return __( 'Connect a DepositSign key first.', 'masterkasa' );
			case 'CREDENTIAL_PAGE_REQUIRED':
				return __( 'The DepositSign token is entered only on the Kasa page. Use the “Connect a DepositSign key” button.', 'masterkasa' );
			case 'CREDENTIAL_IN_USE':
				return __( 'A register of this key still has an open shift or an offline session. Wait a minute until the shift closes and try again.', 'masterkasa' );
			case 'CREDENTIAL_NOT_FOUND':
				return __( 'The key was not found. Refresh the page.', 'masterkasa' );
			case 'CREDENTIAL_NOT_TWIN':
				return __( 'This key is not a duplicate of another one.', 'masterkasa' );
			case 'CREDENTIAL_DISCONNECTED':
				return __( 'Signing is disconnected: connect a DepositSign key so that the register issues receipts again.', 'masterkasa' );
			case 'REGISTRAR_OWNED_BY_OTHER_TENANT':
				/* translators: %s: support email. */
				return sprintf( __( 'This register is already connected in another MasterKit Kasa account — for example, in another store or app. Disconnect it there and try again, or write to us at %s and we\'ll move it.', 'masterkasa' ), Page::SUPPORT_EMAIL );
			case 'REGISTRAR_SIGNER_CHANGE_REQUIRED':
				return __( 'This register is already connected with another key. To sign with a different one, use «Change signer» in the register row.', 'masterkasa' );
			case 'REGISTRAR_TAX_GROUPS_BUSY':
				return __( 'The shift is open or documents are still in progress — close the shift and try again.', 'masterkasa' );
			case 'TAX_GROUPS_INVALID':
				return __( 'The group set is empty — keep or add at least one group.', 'masterkasa' );
			case 'TEST_REGISTER':
				return __( 'The test register cannot be closed.', 'masterkasa' );
			case 'NO_TRADE_POINT':
				return __( 'The trade point of this register is unknown: update the data from the tax cabinet.', 'masterkasa' );
			case 'READER_BUSY':
				return __( 'The token is already being generated — wait a moment.', 'masterkasa' );
			case 'READER_NOT_READY':
				return __( 'The store is not connected to MasterKit Kasa yet.', 'masterkasa' );
			case 'KEP_SIGNER_NOT_ALLOWED':
				return __( 'Kasa accepts confirmations only from the signer who connected the first key (for a company — the director). An electronic seal cannot confirm this action: sign with the personal key of that signer.', 'masterkasa' );
			case 'KEP_SERVER_SIGN_FAILED':
				return __( 'Kasa could not sign the application with the saved key. If the key is the company seal and the first key was the director\'s, Kasa accepts only the director\'s signature: choose the director\'s key in “Sign with key”.', 'masterkasa' );
			case 'TOO_MANY_KEYS':
				return __( 'Kasa allows at most three valid access keys. Wait until the old key is revoked and try again.', 'masterkasa' );
		}
		return null;
	}

	/**
	 * Receipt status in words (including WAITING_FUNDS).
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = array(
			'PENDING'       => __( 'In queue', 'masterkasa' ),
			'SUBMITTED'     => __( 'Signing', 'masterkasa' ),
			'ISSUED'        => __( 'Fiscalized', 'masterkasa' ),
			'FAILED'        => __( 'Failed', 'masterkasa' ),
			'RECONCILE'     => __( 'Checking', 'masterkasa' ),
			'SKIPPED'       => __( 'Skipped', 'masterkasa' ),
			'WAITING_SHIFT' => __( 'Waiting for shift', 'masterkasa' ),
			'NEEDS_REVIEW'  => __( 'Needs review', 'masterkasa' ),
			'WAITING_FUNDS' => __( 'Waiting for a top-up', 'masterkasa' ),
			'NONE'          => __( 'No receipt', 'masterkasa' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : (string) $status;
	}

	/**
	 * Skip reason in words (WooCommerce has its own texts).
	 *
	 * @param string $reason Reason.
	 * @return string
	 */
	public static function skip_label( $reason ) {
		$labels = array(
			'GATEWAY'                => __( 'Receipts are off for this payment method', 'masterkasa' ),
			'CURRENCY'               => __( 'Not in hryvnias', 'masterkasa' ),
			'FX_RATE'                => __( 'No NBU rate', 'masterkasa' ),
			'NO_ACTIVE_REGISTER'     => __( 'No active register', 'masterkasa' ),
			'REGISTER_NOT_READY'     => __( 'Register not ready', 'masterkasa' ),
			'OFFER_NOT_ACCEPTED'     => __( 'The new public offer of Kasa is not accepted', 'masterkasa' ),
			'SITE_URL_CHANGED'       => __( 'The site address has changed since connecting to Kasa', 'masterkasa' ),
			'TAX_GROUPS_UNKNOWN'     => __( 'The register\'s tax groups are unknown — check them in Settings', 'masterkasa' ),
			'TAX_LETTER_UNKNOWN'     => __( 'The tax group letter is not among the register\'s groups — check tax groups in Settings', 'masterkasa' ),
			'CANCELLED'              => __( 'Order cancelled', 'masterkasa' ),
			'NOT_PAID'               => __( 'Not paid yet', 'masterkasa' ),
			'TOTAL_MISMATCH'         => __( 'Lines do not add up to the order total', 'masterkasa' ),
			'EMPTY_RECEIPT'          => __( 'Nothing to fiscalize', 'masterkasa' ),
			'RETURN_UNMATCHED'       => __( 'Refund lines not found in the sale receipt', 'masterkasa' ),
			'RETURN_AMOUNT_MISMATCH' => __( 'Refund amount differs from the lines', 'masterkasa' ),
			'NO_SALE_RECEIPT'        => __( 'The sale was not fiscalized', 'masterkasa' ),
			'ORDER_NOT_FOUND'        => __( 'Order not found', 'masterkasa' ),
			'EXCISE_LABELS_REQUIRED' => __( 'Excise stamps needed', 'masterkasa' ),
			'NO_REFUND'              => __( 'WooCommerce has no refund for this order. Refund the customer first — the receipt covers the amount actually returned', 'masterkasa' ),
			'MANUAL_MODE'            => __( 'Manual mode', 'masterkasa' ),
			'TRIGGER'                => __( 'Different trigger', 'masterkasa' ),
			'ACCESS_LOST'            => __( 'Access to Kasa lost', 'masterkasa' ),
		);
		return isset( $labels[ $reason ] ) ? $labels[ $reason ] : (string) $reason;
	}

	/**
	 * Key problem.
	 *
	 * @param string $problem Code.
	 * @return string
	 */
	public static function key_problem( $problem ) {
		$t = array(
			'NOT_IN_REGISTRY'       => __( 'The tax office does not know this key yet — receipts and forms would be rejected. Open Help: it takes one short form.', 'masterkasa' ),
			'CABINET_ACCESS_DENIED' => __( 'The tax cabinet did not accept this key. Open Help to see why.', 'masterkasa' ),
			'CABINET_UNAVAILABLE'   => __( 'The tax cabinet is not answering right now. Try again in a few minutes.', 'masterkasa' ),
			'TIN_MISMATCH'          => __( 'This key belongs to a different taxpayer than the one already connected.', 'masterkasa' ),
			'KEY_REJECTED'          => __( 'DepositSign could not sign with these details. Replace the token on the Kasa page.', 'masterkasa' ),
			'TWO_FACTOR'            => __( 'This key asks for a confirmation on every signature, so it cannot sign automatically. Turn that off in DepositSign or use another key.', 'masterkasa' ),
			'MFA_REQUIRED'          => __( 'MasterKit Kasa did not accept the automatic confirmation. Try again in a minute.', 'masterkasa' ),
		);
		return isset( $t[ $problem ] ) ? $t[ $problem ] : __( 'The key could not be checked.', 'masterkasa' );
	}

	/**
	 * Register status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function register_state( $status ) {
		$t = array(
			'PENDING' => __( 'Not connected', 'masterkasa' ),
			'READY'   => __( 'Ready', 'masterkasa' ),
			'BLOCKED' => __( 'Blocked', 'masterkasa' ),
			'CLOSING' => __( 'Closing', 'masterkasa' ),
			'CLOSED'  => __( 'Closed', 'masterkasa' ),
			'ERROR'   => __( 'Error', 'masterkasa' ),
		);
		return isset( $t[ $status ] ) ? $t[ $status ] : (string) $status;
	}

	/**
	 * Shift state.
	 *
	 * @param string $state open | closed | unknown.
	 * @return string
	 */
	public static function shift_state( $state ) {
		if ( 'open' === $state ) {
			return __( 'Shift open', 'masterkasa' );
		}
		return 'closed' === $state ? __( 'Shift closed — the register is taking a nap', 'masterkasa' ) : __( 'Shift status unknown', 'masterkasa' );
	}

	/**
	 * Application status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function form_status( $status ) {
		$t = array(
			'draft'      => __( 'Draft', 'masterkasa' ),
			'confirmed'  => __( 'Signed', 'masterkasa' ),
			'submitted'  => __( 'Submitted', 'masterkasa' ),
			'sent'       => __( 'Submitted', 'masterkasa' ),
			'accepted'   => __( 'Accepted', 'masterkasa' ),
			'registered' => __( 'Registered', 'masterkasa' ),
			'rejected'   => __( 'Rejected', 'masterkasa' ),
			'closed'     => __( 'Closed', 'masterkasa' ),
		);
		return isset( $t[ $status ] ) ? $t[ $status ] : (string) $status;
	}

	/**
	 * Application kind.
	 *
	 * @param string $kind Kind.
	 * @return string
	 */
	public static function form_kind( $kind ) {
		$t = array(
			'TRADE_POINT'       => __( '20-ОПП trade point', 'masterkasa' ),
			'TRADE_POINT_CLOSE' => __( '20-ОПП closing', 'masterkasa' ),
			'REGISTRATION'      => __( '1-ПРРО register', 'masterkasa' ),
			'SIGNER'            => __( '5-ПРРО cashier/seal', 'masterkasa' ),
			'KEP_NOTICE'        => __( 'Key notice', 'masterkasa' ),
		);
		return isset( $t[ $kind ] ) ? $t[ $kind ] : (string) $kind;
	}

	/**
	 * Key status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function key_status( $status ) {
		$t = array(
			'ACTIVE'  => __( 'Active', 'masterkasa' ),
			'FROZEN'  => __( 'Frozen', 'masterkasa' ),
			'DELETED' => __( 'Deleted', 'masterkasa' ),
			'ERROR'   => __( 'Error', 'masterkasa' ),
		);
		return isset( $t[ $status ] ) ? $t[ $status ] : (string) $status;
	}

	/**
	 * Wizard field error.
	 *
	 * @param string $code required | taxId | phone | katottg.
	 * @return string
	 */
	public static function validation( $code ) {
		$t = array(
			'taxId'   => __( '10-digit tax number or passport series and number', 'masterkasa' ),
			'phone'   => __( 'Digits, +, brackets and hyphens only', 'masterkasa' ),
			'katottg' => __( 'UA and 17 digits', 'masterkasa' ),
		);
		return isset( $t[ $code ] ) ? $t[ $code ] : __( 'Required', 'masterkasa' );
	}

	/**
	 * Exception text: from the map, otherwise a generic text with the code and the request ID for support.
	 *
	 * @param KasaException $e Error.
	 * @return string
	 */
	public static function for_exception( KasaException $e ) {
		$text = self::text( $e->error_code );
		if ( null === $text && 'access_lost' === $e->classify() ) {
			$text = self::text( 'ACCESS_LOST' );
		}
		if ( null !== $text ) {
			return $text;
		}
		if ( $e->correlation_id ) {
			/* translators: 1: error code from Kasa, 2: request ID for support. */
			return sprintf( __( 'Kasa returned an error %1$s (request %2$s).', 'masterkasa' ), $e->error_code, $e->correlation_id );
		}
		/* translators: %s: error code from Kasa. */
		return sprintf( __( 'Kasa returned an error %s.', 'masterkasa' ), $e->error_code );
	}
}
