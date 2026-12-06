<?php
/**
 * "Setup guide" and the wizard: steps connect → test → key → register → mode, the condition of each is
 * an observable fact. A step that cannot be completed is not in the list:
 * the Billing module adds the balance through the masterkasa_setup_steps filter.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin;

use MasterKasa\Connection;
use MasterKasa\Keys\Credentials;
use MasterKasa\Keys\Verification;
use MasterKasa\Registers\Registry;
use MasterKasa\Settings\Settings;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Setup steps.
 */
final class Guide {

	/** Step order. */
	const ORDER = array( 'connect', 'test', 'key', 'register', 'mode' );

	/**
	 * Steps by facts (no database, for tests).
	 *
	 * @param array<string,bool> $facts connected, test, key, register, mode.
	 * @return array<string,bool> Step → done.
	 */
	public static function steps_from( array $facts ) {
		$out = array();
		foreach ( self::ORDER as $id ) {
			$out[ $id ] = ! empty( $facts[ $id ] );
		}
		/**
		 * Steps of the "Setup guide": step → done. The Billing module adds balance.
		 *
		 * @since 0.7.0
		 * @param array<string,bool> $out   Steps.
		 * @param array<string,bool> $facts Facts.
		 */
		return (array) apply_filters( 'masterkasa_setup_steps', $out, $facts );
	}

	/**
	 * Facts from the plugin database.
	 *
	 * @return array<string,bool>
	 */
	public static function facts() {
		global $wpdb;
		$row    = Connection::get();
		$active = Credentials::active();
		$key    = false;
		$latest = $active ? end( $active ) : null;
		$reg    = Connection::is_connected() ? Registry::active() : null;
		$test   = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE register_env = %s AND status = %s', Store::t( 'receipts' ), 'LOCAL', 'ISSUED' ) );
		if ( $latest ) {
			$v   = Verification::read( (string) $latest->credential_ref );
			$key = null !== $v['company'] && null === $v['problem'];
		}
		return array(
			'connect'  => Connection::is_connected() && $row && 'READY' === $row->setup_status,
			'test'     => $test,
			'key'      => $key,
			'register' => $reg && 'PRODUCTION' === $reg->environment && 'READY' === $reg->status,
			'mode'     => true === Settings::get( 'setup_mode_ack' ),
		);
	}

	/**
	 * Steps as of now.
	 *
	 * @return array<string,bool>
	 */
	public static function steps() {
		return self::steps_from( self::facts() );
	}

	/**
	 * Everything is done.
	 *
	 * @param array<string,bool> $steps Steps.
	 * @return bool
	 */
	public static function complete( array $steps ) {
		return ! in_array( false, $steps, true );
	}

	/**
	 * First unfinished step; null when everything is done.
	 *
	 * @param array<string,bool> $steps Steps.
	 * @return string|null
	 */
	public static function first_open( array $steps ) {
		foreach ( $steps as $id => $done ) {
			if ( ! $done ) {
				return $id;
			}
		}
		return null;
	}

	/**
	 * Title and text of the step.
	 *
	 * @param string $id Step.
	 * @return array{0:string,1:string}
	 */
	public static function text( $id ) {
		switch ( $id ) {
			case 'connect':
				return array( __( 'Connect to MasterKit Kasa', 'masterkasa' ), __( 'Kasa opens its page: confirm your email with a code from a letter and accept the public offer. A free test register appears right after.', 'masterkasa' ) );
			case 'test':
				return array( __( 'Print a test receipt', 'masterkasa' ), __( 'The test register is already connected. Try it — it is free and not fiscal.', 'masterkasa' ) );
			case 'key':
				return array( __( 'Connect your DepositSign key', 'masterkasa' ), __( 'Your cloud key signs receipts. The token is entered on the Kasa page and stays only in Kasa; connecting it is your consent.', 'masterkasa' ) );
			case 'register':
				return array( __( 'Choose a fiscal register', 'masterkasa' ), __( 'Use one from your tax cabinet or create a new one right here.', 'masterkasa' ) );
			case 'mode':
				return array( __( 'Decide when receipts are created', 'masterkasa' ), __( 'Manually with a button, or automatically on paid or completed orders.', 'masterkasa' ) );
		}
		/**
		 * Title and text of a module step.
		 *
		 * @since 0.7.0
		 * @param array{0:string,1:string} $text Title and text.
		 * @param string                   $id   Step.
		 */
		return (array) apply_filters( 'masterkasa_setup_step_text', array( $id, '' ), $id );
	}

	/**
	 * First fiscal receipt celebration: the earliest one issued on a production register, until it is closed.
	 *
	 * @return object|null Receipt row.
	 */
	public static function first_fiscal() {
		global $wpdb;
		if ( true === Settings::get( 'first_fiscal_celebrated' ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE register_env = %s AND status = %s ORDER BY issued_at ASC LIMIT 1', Store::t( 'receipts' ), 'PRODUCTION', 'ISSUED' ) );
		return is_object( $row ) ? $row : null;
	}
}
