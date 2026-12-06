<?php
/**
 * No NBU rate: network, empty response, unknown currency, future date.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

defined( 'ABSPATH' ) || exit;

/**
 * There is no rate, so the receipt is not created (reason FX_RATE).
 */
final class FxError extends \RuntimeException {

	/**
	 * Currency.
	 *
	 * @var string
	 */
	public $currency;

	/**
	 * Settlement date Y-m-d.
	 *
	 * @var string
	 */
	public $date;

	/**
	 * Error.
	 *
	 * @param string $currency Currency.
	 * @param string $date     Date.
	 * @param string $message  Text for the log.
	 */
	public function __construct( $currency, $date, $message ) {
		parent::__construct( $message );
		$this->currency = (string) $currency;
		$this->date     = (string) $date;
	}
}
