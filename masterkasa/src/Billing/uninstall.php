<?php
/**
 * Plugin removal: the Billing module deletes its cache of Kasa data (included from the core uninstall.php).
 *
 * @package MasterKasa
 */

defined( 'ABSPATH' ) || exit;
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'masterkasa_billing_cache' );
delete_transient( 'masterkasa_billing_refresh_checked' );
delete_transient( 'masterkasa_billing_last_invoice' );

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- invoice QR codes: transients by prefix.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_masterkasa_inv_qr_' ) . '%', $wpdb->esc_like( '_transient_timeout_masterkasa_inv_qr_' ) . '%' ) );
