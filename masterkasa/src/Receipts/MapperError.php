<?php
/**
 * The order data does not add up to a receipt: the row is skipped with a reason.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

defined( 'ABSPATH' ) || exit;

/**
 * Mapping error. No command was created in Kasa, so the body can be rebuilt.
 */
class MapperError extends \Exception {

	/**
	 * Code: TOTAL_MISMATCH, EMPTY_RECEIPT, CURRENCY, RETURN_UNMATCHED, RETURN_AMOUNT_MISMATCH,
	 * EXCISE_LABELS_REQUIRED, TAX_GROUPS_UNKNOWN, TAX_LETTER_UNKNOWN.
	 *
	 * @var string
	 */
	public $error_code;

	/**
	 * Details.
	 *
	 * @var array<string,mixed>
	 */
	public $details;

	/**
	 * Constructor.
	 *
	 * @param string              $code    Code.
	 * @param string              $message Message (Ukrainian text).
	 * @param array<string,mixed> $details Details.
	 */
	public function __construct( $code, $message, array $details = array() ) {
		parent::__construct( $message );
		$this->error_code = (string) $code;
		$this->details    = $details;
	}
}
