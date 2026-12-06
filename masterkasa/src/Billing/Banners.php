<?php
/**
 * Module banners through the core filters masterkasa_banners / masterkasa_banner
 * (order: the low balance goes last).
 *
 * @package MasterKasa
 */

namespace MasterKasa\Billing;

use MasterKasa\Admin\Page;

defined( 'ABSPATH' ) || exit;

/**
 * Low balance, the Balance link in the insufficient funds banner, the offer restriction text.
 */
final class Banners {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'masterkasa_banners', array( __CLASS__, 'pick' ), 10, 2 );
		add_filter( 'masterkasa_banner', array( __CLASS__, 'banner' ), 10, 4 );
	}

	/**
	 * Low balance, when the core has nothing to show.
	 *
	 * @param string|null         $pick Key.
	 * @param array<string,mixed> $s    Core state.
	 * @return string|null
	 */
	public static function pick( $pick, $s ) {
		if ( null !== $pick || empty( $s['connected'] ) ) {
			return $pick;
		}
		$o = Cache::get()['overview'];
		return is_array( $o ) && ! empty( $o['lowBalance']['below'] ) ? 'low_balance' : $pick;
	}

	/**
	 * Texts and links.
	 *
	 * @param array<string,string> $b       tone, text, after.
	 * @param string               $pick    Key.
	 * @param array<string,mixed>  $s       State.
	 * @param bool                 $actions Plugin page.
	 * @return array<string,string>
	 */
	public static function banner( $b, $pick, $s, $actions ) {
		unset( $s, $actions );
		$b    = (array) $b;
		$link = '<a class="button button-primary" href="' . esc_url( Page::url( Module::TAB ) ) . '">' . esc_html__( 'Open Balance', 'masterkasa' ) . '</a>';
		switch ( $pick ) {
			case 'waiting_funds':
				$b['after'] = $link;
				break;
			case 'offer_restricted':
				$b['text'] = trim( (string) $b['text'] . ' ' . __( 'Top-ups and new registers are unavailable until the offer is accepted.', 'masterkasa' ) );
				break;
			case 'low_balance':
				$o         = (array) Cache::get()['overview'];
				$b['tone'] = 'warning';
				$b['text'] = sprintf(
					/* translators: 1: balance, 2: warning threshold. */
					__( 'The Kasa balance is low: %1$s UAH (warning threshold %2$s UAH). Top it up so receipts keep going.', 'masterkasa' ),
					(string) ( $o['balance'] ?? '0.00' ),
					(string) ( $o['lowBalance']['threshold'] ?? '0.00' )
				);
				$b['after'] = $link;
				break;
		}
		return $b;
	}
}
