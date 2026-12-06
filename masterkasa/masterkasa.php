<?php
/**
 * Plugin Name:          MasterKasa
 * Plugin URI:           https://github.com/trademinister/masterkit-woocommerce-plugin
 * Description:          Ukrainian fiscal receipts (PRRO) for WooCommerce orders and refunds through the MasterKit Kasa service.
 * Version:              1.0.0
 * Requires at least:    7.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 11.2
 * WC tested up to:      11.3
 * Author:               Trademinister
 * Author URI:           https://kasa.masterkit.ua
 * Text Domain:          masterkasa
 * Domain Path:          /languages
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package MasterKasa
 */

defined( 'ABSPATH' ) || exit;

define( 'MASTERKASA_VERSION', '1.0.0' );
define( 'MASTERKASA_DB_VERSION', '5' );
define( 'MASTERKASA_FILE', __FILE__ );

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'MasterKasa\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

register_activation_hook( __FILE__, array( \MasterKasa\Install\Installer::class, 'activate' ) );

\MasterKasa\Plugin::init();
