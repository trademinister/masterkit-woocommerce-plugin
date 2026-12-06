<?php
/**
 * Small helpers for the plugin tables: table name, UTC time, parsing of Kasa dates.
 *
 * @package MasterKasa
 */

namespace MasterKasa;

use MasterKasa\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Table helper.
 */
final class Store {

	/**
	 * Full name of a plugin table.
	 *
	 * @param string $name Short name (registers, credentials…).
	 * @return string
	 */
	public static function t( $name ) {
		global $wpdb;
		return Schema::table_name( $wpdb->prefix, $name );
	}

	/**
	 * Current time, UTC, in the database format.
	 *
	 * @param int $offset Offset in seconds.
	 * @return string
	 */
	public static function now( $offset = 0 ) {
		return gmdate( 'Y-m-d H:i:s', time() + (int) $offset );
	}

	/**
	 * ISO 8601 date from Kasa → database format (UTC); empty or garbage → null.
	 *
	 * @param mixed $iso Date.
	 * @return string|null
	 */
	public static function dt( $iso ) {
		if ( ! is_string( $iso ) || '' === $iso ) {
			return null;
		}
		$ts = strtotime( $iso );
		return $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : null;
	}

	/**
	 * Database date (UTC) → timestamp; empty → 0.
	 *
	 * @param string|null $utc Date.
	 * @return int
	 */
	public static function ts( $utc ) {
		if ( ! $utc ) {
			return 0;
		}
		$ts = strtotime( $utc . ' UTC' );
		return $ts ? (int) $ts : 0;
	}

	/**
	 * Row by ID.
	 *
	 * @param string $table Short name.
	 * @param int    $id    Id.
	 * @return object|null
	 */
	public static function get( $table, $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::t( $table ), (int) $id ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Row by a column.
	 *
	 * @param string $table  Short name.
	 * @param string $column Column.
	 * @param string $value  Value.
	 * @return object|null
	 */
	public static function by( $table, $column, $value ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE %i = %s', self::t( $table ), $column, (string) $value ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Update a row by ID (updated_at is set to now).
	 *
	 * @param string              $table  Short name.
	 * @param int                 $id     Id.
	 * @param array<string,mixed> $fields Columns.
	 * @return void
	 */
	public static function update( $table, $id, array $fields ) {
		global $wpdb;
		$fields['updated_at'] = self::now();
		$wpdb->update( self::t( $table ), $fields, array( 'id' => (int) $id ) );
	}

	/**
	 * Insert a row (created_at and updated_at are set to now); returns the ID or 0.
	 *
	 * @param string              $table  Short name.
	 * @param array<string,mixed> $fields Columns.
	 * @return int
	 */
	public static function insert( $table, array $fields ) {
		global $wpdb;
		$fields['created_at'] = self::now();
		$fields['updated_at'] = $fields['created_at'];
		return false === $wpdb->insert( self::t( $table ), $fields ) ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * JSON array from a column; anything else → [].
	 *
	 * @param mixed $json Text.
	 * @return array<int|string,mixed>
	 */
	public static function json( $json ) {
		$v = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null;
		return is_array( $v ) ? $v : array();
	}
}
