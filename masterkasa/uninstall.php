<?php
/**
 * Plugin uninstall.
 *
 * Always erases secrets (Kasa keys). Tables, options and meta are deleted only if the merchant enabled
 * delete_data_on_uninstall: by default the link between an order and its fiscal receipt stays on the
 * site. The plugin does not touch the fiscal archive in Kasa.
 *
 * @package MasterKasa
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Install/Enums.php';
require_once __DIR__ . '/src/Install/Schema.php';
require_once __DIR__ . '/src/Install/Options.php';

use MasterKasa\Install\Options;
use MasterKasa\Install\Schema;

/*
 * The plugin's own tables: WordPress has no API for them. Names are Schema constants passed through
 * %i; DROP TABLE is the point of uninstalling.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/**
 * Uninstall on the current site.
 *
 * @return void
 */
function masterkasa_uninstall_site() {
	global $wpdb;

	$exists = static function ( $table ) use ( $wpdb ) {
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	};

	// Secrets: always.
	$connection = Schema::table_name( $wpdb->prefix, 'connection' );
	if ( $exists( $connection ) ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $connection ) );
	}
	$registers = Schema::table_name( $wpdb->prefix, 'registers' );
	if ( $exists( $registers ) ) {
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET register_key_cipher = NULL, register_key_id = NULL', $registers ) );
	}
	// Plugin transients (redirects to Kasa, messages, accepted webhook events) and locks.
	$wpdb->query(
		$wpdb->prepare(
			'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
			$wpdb->options,
			$wpdb->esc_like( '_transient_masterkasa_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_masterkasa_' ) . '%',
			$wpdb->esc_like( Options::LOCK_TRANSIENT_PREFIX ) . '%'
		)
	);
	delete_option( Options::OFFER );
	// Separable modules (a build without them does not contain these files) erase their own Kasa data.
	$masterkasa_modules = glob( __DIR__ . '/src/*/uninstall.php' );
	foreach ( is_array( $masterkasa_modules ) ? $masterkasa_modules : array() as $masterkasa_module_uninstall ) {
		include $masterkasa_module_uninstall;
	}
	// Plugin tasks: without keys they have nothing to do anyway. The Action Scheduler tables may not exist yet.
	if ( function_exists( 'as_unschedule_all_actions' ) && $exists( $wpdb->prefix . 'actionscheduler_actions' ) ) {
		as_unschedule_all_actions( '', array(), Options::AS_GROUP );
	}
	wp_cache_flush();

	$settings = get_option( Options::SETTINGS );
	// Strictly true: the string "false" after a site migration must not erase merchant data.
	if ( ! is_array( $settings ) || true !== ( isset( $settings['delete_data_on_uninstall'] ) ? $settings['delete_data_on_uninstall'] : false ) ) {
		return;
	}

	foreach ( Schema::tables() as $table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Schema::table_name( $wpdb->prefix, $table ) ) );
	}
	foreach ( Options::all() as $option ) {
		delete_option( $option );
	}
	foreach ( Options::meta_keys() as $meta_key ) {
		delete_metadata( 'post', 0, $meta_key, '', true );
		if ( $exists( $wpdb->prefix . 'wc_orders_meta' ) ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $wpdb->prefix . 'wc_orders_meta', $meta_key ) );
		}
	}
}

if ( is_multisite() ) {
	$masterkasa_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $masterkasa_site_ids as $masterkasa_site_id ) {
		switch_to_blog( (int) $masterkasa_site_id );
		masterkasa_uninstall_site();
		restore_current_blog();
	}
} else {
	masterkasa_uninstall_site();
}
