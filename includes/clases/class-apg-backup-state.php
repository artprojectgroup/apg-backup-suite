<?php
/**
 * State shared between requests, outside the object cache.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * A small key/value table read and written straight from the database.
 *
 * The state of a running job is written by one request and read by the next one, which may be a
 * different PHP process: a loopback, WP-Cron, WP-CLI. With a persistent object cache (Redis on
 * Kinsta, Memcached, APCu…) an option can be served stale to one of them, or each of them can use
 * a different store, and a job would then run a step twice or never see that it was cancelled.
 * This table never goes through the cache, so every request sees the same state. Its reads are
 * also written so that drop-ins memoising identical queries skip them (see get()).
 *
 * The table is excluded from the backups: restoring the database must not bring back an old job.
 */
final class APG_Backup_State {

	/**
	 * Name of the table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->base_prefix . 'apg_backup_state';
	}

	/**
	 * Creates or updates the table.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				name varchar(64) NOT NULL,
				value longtext NOT NULL,
				updated datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				PRIMARY KEY  (name)
			) {$charset};"
		);
	}

	/**
	 * Reads a value.
	 *
	 * @param string $name    Name.
	 * @param mixed  $default Value when it does not exist.
	 * @return mixed
	 */
	public static function get( $name, $default = null ) {
		global $wpdb;

		$table = self::table();

		// CONNECTION_ID() makes the query non-deterministic on purpose: database drop-ins that
		// memoise identical SELECTs within a request (and the query cache of old MySQL) skip it,
		// so a long request (a step, WP-CLI) sees what another process wrote a moment ago.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT value, CONNECTION_ID() AS fresh FROM {$table} WHERE name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table, never cached on purpose.

		if ( null === $raw ) {
			return $default;
		}
		$value = json_decode( $raw, true );
		return null === $value && 'null' !== $raw ? $default : $value;
	}

	/**
	 * Writes a value.
	 *
	 * @param string $name  Name.
	 * @param mixed  $value Value, anything json_encode() keeps.
	 * @return void
	 */
	public static function set( $name, $value ) {
		global $wpdb;

		$table = self::table();
		// A state that cannot be written whole stops the job: a step that goes on from a state
		// that was not saved would repeat or lose work.
		$json = wp_json_encode( $value );
		if ( false === $json ) {
			throw new APG_Backup_Error( 'state_write', 'The state of the job cannot be encoded: ' . json_last_error_msg() );
		}
		$ok = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table, never cached on purpose.
			$wpdb->prepare(
				"INSERT INTO {$table} (name, value, updated) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE value = VALUES(value), updated = VALUES(updated)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
				$name,
				$json,
				current_time( 'mysql', true )
			)
		);
		if ( false === $ok ) {
			throw new APG_Backup_Error( 'state_write', 'The state of the job cannot be saved: ' . $wpdb->last_error, true );
		}
	}

	/**
	 * Deletes a value.
	 *
	 * @param string $name Name.
	 * @return void
	 */
	public static function delete( $name ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'name' => $name ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
	}
}
