<?php
/**
 * Юнит-тесты без WordPress: классы установки не зависят от WP API.
 *
 * @package MasterKasa
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'AUTH_KEY', 'unit-test-auth-key' );
define( 'SECURE_AUTH_KEY', 'unit-test-secure-auth-key' );
require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require __DIR__ . '/wp-stubs.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Install/Enums.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Install/Schema.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Install/Options.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Crypto.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Kasa/Totp.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Kasa/KasaException.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Connect.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Setup.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Kasa/Client.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Admin/Messages.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Connection.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Webhook.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Kep/Confirm.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Settings/TaxLetters.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Settings/PaymentMethods.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Product/Fields.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Store.php';
foreach ( array( 'Receipts/Tape', 'Receipts/Delivery', 'Receipts/Links', 'Admin/Period', 'Admin/Guide', 'Admin/Banners', 'Privacy' ) as $mk_class ) {
	require dirname( __DIR__, 2 ) . '/masterkasa/src/' . $mk_class . '.php';
}
foreach ( array( 'Keys/Credentials', 'Keys/Verification', 'Registers/Registry', 'Registers/Shifts', 'Registers/TaxGroups', 'Registers/Wizard', 'Reader/Access', 'Dictionaries/Katottg', 'Mail/Outbox' ) as $mk_class ) {
	require dirname( __DIR__, 2 ) . '/masterkasa/src/' . $mk_class . '.php';
}
foreach ( array( 'Money', 'Ids', 'MapperError', 'Decide', 'Mapper', 'OrderSnapshot', 'Processor', 'FxError', 'Fx' ) as $mk_class ) {
	require dirname( __DIR__, 2 ) . '/masterkasa/src/Receipts/' . $mk_class . '.php';
}
require dirname( __DIR__, 2 ) . '/masterkasa/src/Events.php';
require dirname( __DIR__, 2 ) . '/masterkasa/src/Jobs.php';
foreach ( array( 'Ledger', 'Client', 'Invoices' ) as $mk_class ) {
	require dirname( __DIR__, 2 ) . '/masterkasa/src/Billing/' . $mk_class . '.php';
}
