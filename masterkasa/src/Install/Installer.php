<?php
/**
 * Schema installation and migration.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Install;

defined( 'ABSPATH' ) || exit;

/*
 * Access to the plugin's own tables through $wpdb: WordPress has no API for them, so
 * DirectQuery/NoCaching are expected. Table names are Schema constants passed through %i, values go
 * through prepare() placeholders.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Creation of tables, the connection row and default options.
 */
final class Installer {

	/**
	 * Activation hook. A network activation installs the schema on every site.
	 *
	 * @param bool $network_wide Whether the activation is network-wide.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::install();
				restore_current_blog();
			}
			return;
		}
		self::install();
	}

	/**
	 * New site of the network: the schema is installed if the plugin is network-active.
	 *
	 * @param \WP_Site $site New site.
	 * @return void
	 */
	public static function on_new_site( $site ) {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( MASTERKASA_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install();
		restore_current_blog();
	}

	/**
	 * Catch-up migration: updating from a zip file does not trigger activation.
	 *
	 * @return void
	 */
	public static function maybe_migrate() {
		if ( (string) get_option( Options::DB_VERSION ) === MASTERKASA_DB_VERSION ) {
			return;
		}
		// After a failure the installation is repeated at most once every 5 minutes, not on every request.
		$failed = get_option( Options::INSTALL_ERROR );
		if ( is_array( $failed ) && isset( $failed['at'] ) && time() - (int) $failed['at'] < 5 * MINUTE_IN_SECONDS ) {
			return;
		}
		self::install();
	}

	/**
	 * Tables, the connection row and options of the current site. A repeated call changes nothing.
	 *
	 * @return string[] Messages of dbDelta about the changes.
	 */
	public static function install() {
		$changes = self::apply_schema();
		$failed  = self::create_missing();
		if ( $failed ) {
			// The schema version is not saved: maybe_migrate() will repeat the installation and the screen will show the reason.
			update_option( Options::INSTALL_ERROR, $failed, false );
			return $changes;
		}
		delete_option( Options::INSTALL_ERROR );
		self::ensure_connection_row();
		// add_option does not overwrite an existing value.
		add_option( Options::SETTINGS, Options::default_settings() );
		update_option( Options::DB_VERSION, MASTERKASA_DB_VERSION );
		return $changes;
	}

	/**
	 * Tables missing after dbDelta are created once more, one by one: dbDelta does not return the error,
	 * and the next query resets $wpdb->last_error. The database error is read right after its own CREATE.
	 *
	 * @return array{tables: string[], error: string, at: int}|null Null if all tables are in place.
	 */
	private static function create_missing() {
		global $wpdb;
		$tables = array();
		$error  = '';
		foreach ( Schema::sql( $wpdb->prefix, $wpdb->get_charset_collate() ) as $name => $sql ) {
			if ( self::table_exists( Schema::table_name( $wpdb->prefix, $name ) ) ) {
				continue;
			}
			$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- CREATE TABLE from Schema, no user data.
			$last = (string) $wpdb->last_error;
			if ( ! self::table_exists( Schema::table_name( $wpdb->prefix, $name ) ) ) {
				$tables[] = Schema::table_name( $wpdb->prefix, $name );
				$error    = '' === $error ? $last : $error;
			}
		}
		return $tables ? array(
			'tables' => $tables,
			'error'  => $error,
			'at'     => time(),
		) : null;
	}

	/**
	 * The table exists (case-insensitive: lower_case_table_names).
	 *
	 * @phpstan-impure Reads the database: the result changes after CREATE.
	 *
	 * @param string $table Full name.
	 * @return bool
	 */
	private static function table_exists( $table ) {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check.
		return is_string( $found ) && 0 === strcasecmp( $found, $table );
	}

	/**
	 * Run dbDelta on the whole schema.
	 *
	 * @return string[] Messages of dbDelta about the changes (empty if the schema matches).
	 */
	public static function apply_schema() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		return dbDelta( array_values( Schema::sql( $wpdb->prefix, $wpdb->get_charset_collate() ) ) );
	}

	/**
	 * The only connection row (id = 1) with an opaque token of the webhook URL.
	 *
	 * @return void
	 */
	private static function ensure_connection_row() {
		global $wpdb;
		$table  = Schema::table_name( $wpdb->prefix, 'connection' );
		$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', $table, 1 ) );
		if ( null !== $exists ) {
			return;
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert(
			$table,
			array(
				'id'           => 1,
				'hook_token'   => bin2hex( random_bytes( 32 ) ),
				'setup_status' => Enums::SETUP_STATUS[0],
				'created_at'   => $now,
				'updated_at'   => $now,
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);
	}
}
