<?php
/**
 * Plugin data schema: the only place with CREATE TABLE.
 *
 * The SQL format is the one dbDelta() parses: one column per line, two spaces before PRIMARY KEY,
 * KEY/UNIQUE KEY instead of INDEX, no FOREIGN KEY. Time is UTC, money is integer kopecks.
 *
 * Relations between tables (dbDelta does not support FOREIGN KEY, the code maintains them):
 * - receipts.register_id            → registers.id
 * - receipts.sale_receipt_id        → receipts.receipt_id (sale receipt for a return)
 * - receipts.prepayment_receipt_id  → receipts.receipt_id (prepayment receipt)
 * - receipts.order_id / refund_id   → WooCommerce order and refund
 * - iban_payments.receipt_id        → receipts.receipt_id
 * - events.receipt_id               → receipts.receipt_id
 * - registers.credential_ref, dps_forms.credential_ref → credentials.credential_ref
 * - registers.trade_point_kasa_id, dps_forms.trade_point_id → trade_points.kasa_id
 * - the masterkasa_settings.active_register_id option → registers.id
 *
 * @package MasterKasa
 */

namespace MasterKasa\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Table definitions for dbDelta().
 */
final class Schema {

	/** Common table prefix after $wpdb->prefix. */
	const PREFIX = 'masterkasa_';

	/**
	 * Table names without prefixes, in creation order.
	 *
	 * @return string[]
	 */
	public static function tables() {
		return array(
			'connection',
			'registers',
			'receipts',
			'credentials',
			'trade_points',
			'dps_forms',
			'payment_methods',
			'iban_payments',
			'events',
			'mail',
			'nbu_rates',
		);
	}

	/**
	 * Full table name.
	 *
	 * @param string $db_prefix Database prefix ($wpdb->prefix).
	 * @param string $table     Name from tables().
	 * @return string
	 */
	public static function table_name( $db_prefix, $table ) {
		return $db_prefix . self::PREFIX . $table;
	}

	/**
	 * CREATE TABLE for every table.
	 *
	 * @param string $db_prefix       Database prefix ($wpdb->prefix).
	 * @param string $charset_collate Result of $wpdb->get_charset_collate().
	 * @return array<string,string> Table name without prefixes => SQL.
	 */
	public static function sql( $db_prefix, $charset_collate ) {
		$out = array();
		foreach ( self::columns() as $table => $body ) {
			$out[ $table ] = 'CREATE TABLE ' . self::table_name( $db_prefix, $table ) . " (\n" . $body . "\n) " . $charset_collate . ';';
		}
		return $out;
	}

	/**
	 * Bodies of CREATE TABLE.
	 *
	 * @return array<string,string>
	 */
	private static function columns() {
		$t = array();

		// Connection to Kasa. One row (id = 1): tasks and screens update its fields separately.
		$t['connection'] = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
tenant_id varchar(64) DEFAULT NULL,
site_url varchar(255) DEFAULT NULL,
owner_email varchar(255) DEFAULT NULL,
owner_confirmed tinyint(1) NOT NULL DEFAULT 0,
api_access varchar(16) DEFAULT NULL,
admin_principal_id varchar(64) DEFAULT NULL,
admin_api_key_cipher text,
admin_key_expires_at datetime DEFAULT NULL,
totp_secret_cipher text,
mfa_token_cipher text,
mfa_token_expires_at datetime DEFAULT NULL,
owner_tax_id varchar(16) DEFAULT NULL,
owner_name text,
kasa_webhook_id varchar(64) DEFAULT NULL,
kasa_webhook_secret_cipher text,
hook_token varchar(64) NOT NULL,
setup_status varchar(24) NOT NULL DEFAULT 'NONE',
setup_error text,
setup_attempts int(10) unsigned NOT NULL DEFAULT 0,
setup_next_at datetime DEFAULT NULL,
cabinet_synced_at datetime DEFAULT NULL,
registry_synced_at datetime DEFAULT NULL,
company_name text,
company_short_name text,
tax_office_code varchar(16) DEFAULT NULL,
tax_office_name text,
cabinet_objects int(11) DEFAULT NULL,
cabinet_prro int(11) DEFAULT NULL,
cabinet_error_code varchar(64) DEFAULT NULL,
cabinet_error text,
reader_key_id varchar(64) DEFAULT NULL,
reader_principal_id varchar(64) DEFAULT NULL,
reader_key_issued_at datetime DEFAULT NULL,
reader_key_expires_at datetime DEFAULT NULL,
connected_at datetime DEFAULT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY tenant_id (tenant_id),
UNIQUE KEY hook_token (hook_token),
KEY setup (setup_status,setup_next_at)";

		// Registers.
		$t['registers'] = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
registrar_id varchar(64) DEFAULT NULL,
fiscal_number varchar(64) NOT NULL,
local_number varchar(64) NOT NULL,
name varchar(255) NOT NULL,
environment varchar(16) NOT NULL,
source varchar(16) NOT NULL,
status varchar(16) NOT NULL DEFAULT 'PENDING',
connected tinyint(1) NOT NULL DEFAULT 0,
trade_point_kasa_id varchar(64) DEFAULT NULL,
point_name text,
point_address text,
credential_ref varchar(191) DEFAULT NULL,
cashier_name varchar(255) DEFAULT NULL,
tax_groups longtext NOT NULL,
default_tax_letter varchar(8) NOT NULL DEFAULT 'Б',
shipping_tax_letter varchar(8) DEFAULT NULL,
register_key_cipher text,
register_key_id varchar(64) DEFAULT NULL,
register_key_expires_at datetime DEFAULT NULL,
key_confirm_required tinyint(1) NOT NULL DEFAULT 0,
last_state longtext,
last_state_at datetime DEFAULT NULL,
shift_opened_at datetime DEFAULT NULL,
shift_closed_at datetime DEFAULT NULL,
last_error text,
connect_attempts int(10) unsigned NOT NULL DEFAULT 0,
connect_retry_at datetime DEFAULT NULL,
closed_at datetime DEFAULT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY fiscal_number (fiscal_number),
KEY status (status)";

		// Receipts. receipt_id is a UUID v5, the idempotency key in Kasa.
		$t['receipts'] = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
receipt_id char(36) NOT NULL,
type varchar(8) NOT NULL,
order_id bigint(20) unsigned NOT NULL,
order_number varchar(64) NOT NULL DEFAULT '',
refund_id bigint(20) unsigned NOT NULL DEFAULT 0,
transaction_id varchar(100) NOT NULL DEFAULT '',
partial_type varchar(16) DEFAULT NULL,
prepayment_receipt_id char(36) DEFAULT NULL,
excise_labels longtext,
error_details longtext,
sale_receipt_id char(36) DEFAULT NULL,
kasa_receipt_id varchar(64) DEFAULT NULL,
register_id bigint(20) unsigned DEFAULT NULL,
register_env varchar(16) DEFAULT NULL,
trigger_source varchar(32) NOT NULL,
status varchar(16) NOT NULL DEFAULT 'PENDING',
skip_reason varchar(64) DEFAULT NULL,
total_kop bigint(20) NOT NULL DEFAULT 0,
customer_label varchar(255) DEFAULT NULL,
gateway varchar(100) DEFAULT NULL,
payload longtext,
line_map longtext,
fiscal_number varchar(64) DEFAULT NULL,
local_number varchar(64) DEFAULT NULL,
issued_at datetime DEFAULT NULL,
fiscalization_mode varchar(16) DEFAULT NULL,
delivery_status varchar(32) DEFAULT NULL,
links longtext,
tape_text longtext,
warnings longtext,
email_delivery varchar(16) DEFAULT NULL,
email_delivery_checked_at datetime DEFAULT NULL,
operation_id varchar(64) DEFAULT NULL,
attempts int(10) unsigned NOT NULL DEFAULT 0,
next_attempt_at datetime DEFAULT NULL,
last_error text,
last_error_code varchar(64) DEFAULT NULL,
last_action varchar(16) DEFAULT NULL,
locked_until datetime DEFAULT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY receipt_id (receipt_id),
UNIQUE KEY order_doc (order_id,type,refund_id,transaction_id),
KEY queue (status,next_attempt_at),
KEY email (email_delivery,issued_at),
KEY status_created (status,created_at),
KEY created_at (created_at),
KEY order_number (order_number)";

		// Signing keys. The DepositSign token and password are stored only in Kasa.
		$t['credentials'] = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
credential_ref varchar(191) NOT NULL,
provider varchar(32) NOT NULL DEFAULT 'depositsign',
key_kind varchar(32) DEFAULT NULL,
fingerprint varchar(128) DEFAULT NULL,
owner_tax_id varchar(16) DEFAULT NULL,
full_name text,
not_after datetime DEFAULT NULL,
status varchar(16) NOT NULL DEFAULT 'ACTIVE',
dps_status varchar(16) DEFAULT NULL,
dps_checked_at datetime DEFAULT NULL,
registry_answer varchar(16) DEFAULT NULL,
cabinet_access tinyint(1) DEFAULT NULL,
sign_error_code varchar(64) DEFAULT NULL,
sign_error_at datetime DEFAULT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY credential_ref (credential_ref),
KEY status (status)";

		// Points of sale.
		$t['trade_points'] = 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
kasa_id varchar(64) NOT NULL,
name text NOT NULL,
tax_object_id varchar(64) DEFAULT NULL,
address text,
status varchar(32) NOT NULL,
source varchar(16) NOT NULL,
submission_id varchar(64) DEFAULT NULL,
receipt_text longtext,
form longtext,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY kasa_id (kasa_id),
KEY status (status)';

		// Tax service forms. Every application is a target for polling its replies.
		$t['dps_forms'] = 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
kind varchar(24) NOT NULL,
kasa_id varchar(64) NOT NULL,
trade_point_id varchar(64) DEFAULT NULL,
credential_ref varchar(191) DEFAULT NULL,
action varchar(32) DEFAULT NULL,
local_number varchar(64) DEFAULT NULL,
name varchar(255) DEFAULT NULL,
prro_type varchar(32) DEFAULT NULL,
fiscal_number varchar(64) DEFAULT NULL,
status varchar(32) NOT NULL,
submission_id varchar(64) DEFAULT NULL,
receipt_text longtext,
last_error text,
poll_after datetime DEFAULT NULL,
poll_attempts int(10) unsigned NOT NULL DEFAULT 0,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY kind_kasa (kind,kasa_id),
KEY poll (status,poll_after),
KEY kind_status (kind,status)';

		// Payment methods. gateway is the WooCommerce gateway ID.
		$t['payment_methods'] = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
gateway varchar(100) NOT NULL,
fiscalize tinyint(1) NOT NULL DEFAULT 0,
means varchar(32) NOT NULL,
means_name varchar(255) DEFAULT NULL,
card_channel varchar(16) DEFAULT NULL,
money_received varchar(16) NOT NULL DEFAULT 'payment',
acknowledged tinyint(1) NOT NULL DEFAULT 0,
`manual` tinyint(1) NOT NULL DEFAULT 0,
postpaid tinyint(1) NOT NULL DEFAULT 0,
updated_by bigint(20) unsigned DEFAULT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY gateway (gateway)";

		// IBAN payments.
		$t['iban_payments'] = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
order_id bigint(20) unsigned NOT NULL,
order_number varchar(64) NOT NULL DEFAULT '',
amount_kop bigint(20) NOT NULL,
paid_at datetime NOT NULL,
reference varchar(255) DEFAULT NULL,
marked_by bigint(20) unsigned DEFAULT NULL,
kind varchar(16) NOT NULL,
receipt_id char(36) DEFAULT NULL,
deleted_at datetime DEFAULT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY order_id (order_id),
KEY created_at (created_at)";

		// Event log.
		$t['events'] = 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
receipt_id char(36) DEFAULT NULL,
event varchar(64) NOT NULL,
payload longtext,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY created_at (created_at),
KEY receipt (receipt_id,created_at)';

		// Outgoing mail. Sent with wp_mail() from a task; dedupe_key prevents sending twice.
		$t['mail'] = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
recipient varchar(255) NOT NULL,
subject varchar(255) NOT NULL,
body longtext NOT NULL,
kind varchar(32) NOT NULL,
dedupe_key varchar(191) NOT NULL,
status varchar(16) NOT NULL DEFAULT 'PENDING',
attempts int(10) unsigned NOT NULL DEFAULT 0,
next_attempt_at datetime DEFAULT NULL,
last_error text,
sent_at datetime DEFAULT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY dedupe_key (dedupe_key),
KEY queue (status,next_attempt_at),
KEY created_at (created_at)";

		// NBU exchange rates. The rate is in millionths of a hryvnia.
		$t['nbu_rates'] = 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
currency char(3) NOT NULL,
rate_date date NOT NULL,
rate_micro bigint(20) NOT NULL,
source varchar(32) NOT NULL,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY currency_date (currency,rate_date)';

		return $t;
	}
}
