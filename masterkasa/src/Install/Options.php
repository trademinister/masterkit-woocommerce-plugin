<?php
/**
 * Names of the plugin options, transients and meta, and their default values.
 *
 * String keys are not written in the rest of the code: only these constants are used.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Registry of WordPress storage keys.
 */
final class Options {

	/** Database schema version (autoload). */
	const DB_VERSION = 'masterkasa_db_version';

	/** Schema installation failure: array( 'tables' => string[], 'error' => string, 'at' => int ). No option means the schema is in place. */
	const INSTALL_ERROR = 'masterkasa_install_error';

	/** Store settings (autoload). */
	const SETTINGS = 'masterkasa_settings';


	/**
	 * The offer block of the GET /v1/billing response and the request time: { offer: {...}, fetched_at }.
	 * The offer is the Kasa contract, not plugin billing: the option lives in the core (the balance cache
	 * is in the Billing module).
	 */
	const OFFER = 'masterkasa_offer';

	/**
	 * Transient prefix for a redirect to a Kasa page: + WP user ID. The value is { state, intent:
	 * connect|offer|confirm, verifier?, challenge_id?, action?, params?, after?, statement? }.
	 */
	const CONNECT_TRANSIENT_PREFIX = 'masterkasa_connect_';

	/** Prefix of a lock (register key issuing, setup): + name. Stored as an option, see Jobs::lock(). */
	const LOCK_TRANSIENT_PREFIX = 'masterkasa_lock_';

	/** Transient prefix for "webhook event already accepted": + sha1(eventId), 7 days. */
	const WEBHOOK_SEEN_PREFIX = 'masterkasa_hook_';

	/** Action Scheduler group of the plugin tasks. */
	const AS_GROUP = 'masterkasa';

	/** Transient prefix for a screen message: + WP user ID (deleted together with CONNECT_*). */
	const NOTICE_TRANSIENT_PREFIX = 'masterkasa_connect_notice_';

	/** Order meta: short receipt summary for the column and the filter (the source is the receipts table). */
	const ORDER_META_RECEIPTS = '_masterkasa_receipts';

	/** Product and variation meta: UKT ZED code. */
	const PRODUCT_META_UKTZED = '_masterkasa_uktzed';

	/** Product and variation meta: kind of excisable product. */
	const PRODUCT_META_EXCISE_KIND = '_masterkasa_excise_kind';

	/** Product and variation meta: name for the receipt. */
	const PRODUCT_META_RECEIPT_NAME = '_masterkasa_receipt_name';

	/**
	 * Default values of masterkasa_settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function default_settings() {
		return array(
			'mode'                     => Enums::RECEIPT_MODE[0],
			'auto_trigger'             => Enums::AUTO_TRIGGER[0],
			'tax_letter_map'           => array(),
			'active_register_id'       => null,
			'send_receipt_email'       => false,
			'send_receipt_sms'         => false,
			'shipping_item_name'       => 'Доставка',
			'print_uktzed'             => true,
			'print_sku'                => true,
			'print_variant_code'       => true,
			'print_barcode'            => true,
			'setup_mode_ack'           => false,
			'setup_dismissed'          => false,
			'first_fiscal_celebrated'  => false,
			'link_in_emails'           => false,
			'link_in_account'          => false,
			'fx_nbu'                   => false,
			'delete_data_on_uninstall' => false,
		);
	}

	/**
	 * All options the plugin creates (for uninstalling).
	 *
	 * @return string[]
	 */
	public static function all() {
		return array( self::DB_VERSION, self::SETTINGS, self::OFFER, self::INSTALL_ERROR );
	}

	/**
	 * All plugin meta keys (for uninstalling).
	 *
	 * @return string[]
	 */
	public static function meta_keys() {
		return array( self::ORDER_META_RECEIPTS, self::PRODUCT_META_UKTZED, self::PRODUCT_META_EXCISE_KIND, self::PRODUCT_META_RECEIPT_NAME );
	}
}
