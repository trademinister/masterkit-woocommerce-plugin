<?php
/**
 * Allowed values of string enumerations.
 *
 * Values are stored as strings: a number instead of a string silently turns into 0.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Sets of values for enumeration columns.
 */
final class Enums {

	/** Receipt issuing mode. */
	const RECEIPT_MODE = array( 'MANUAL', 'AUTO' );

	/** Event that triggers an automatic receipt. */
	const AUTO_TRIGGER = array( 'PAID', 'FULFILLED', 'PAID_OR_FULFILLED' );

	/**
	 * Connection state. The organization is created on the Kasa side, so the first state after NONE is
	 * `CONNECTED`. `SITE_URL_CHANGED`: the site address does not match the address of the connection (a
	 * copy or a move); `ACCESS_LOST`: Kasa rejected the administrator key (403 SOURCE_NOT_ALLOWED or 401),
	 * background calls are stopped until reconnection.
	 */
	const SETUP_STATUS = array( 'NONE', 'CONNECTED', 'TEST_REGISTER_READY', 'WEBHOOK_REGISTERED', 'READY', 'FAILED', 'SITE_URL_CHANGED', 'ACCESS_LOST' );

	/** Signing key status. */
	const CREDENTIAL_STATUS = array( 'ACTIVE', 'FROZEN', 'DELETED', 'ERROR' );

	/** Source of a point of sale. */
	const TRADE_POINT_SOURCE = array( 'APP', 'DPS_SYNC' );

	/** Kind of application to the tax service. */
	const FORM_KIND = array( 'TRADE_POINT', 'TRADE_POINT_CLOSE', 'REGISTRATION', 'SIGNER', 'KEP_NOTICE' );

	/** Register environment. */
	const REGISTER_ENV = array( 'PRODUCTION', 'LOCAL' );

	/** Where the register comes from. */
	const REGISTER_SOURCE = array( 'APP', 'CABINET' );

	/** Register status. */
	const REGISTER_STATUS = array( 'PENDING', 'READY', 'BLOCKED', 'CLOSING', 'CLOSED', 'ERROR' );

	/** Receipt type. */
	const RECEIPT_TYPE = array( 'SALE', 'RETURN' );

	/**
	 * Receipt status. `WAITING_FUNDS`: there is no money on the Kasa balance (402
	 * BILLING_INSUFFICIENT_FUNDS), repeated with the same receipt_id after a top-up.
	 */
	const RECEIPT_STATUS = array( 'PENDING', 'SUBMITTED', 'ISSUED', 'FAILED', 'RECONCILE', 'SKIPPED', 'WAITING_SHIFT', 'NEEDS_REVIEW', 'WAITING_FUNDS' );
}
