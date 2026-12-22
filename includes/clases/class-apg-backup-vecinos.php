<?php
/**
 * Agreement with the test environments of other APG plugins on the same website.
 *
 * APG Multisite Suite (2.0) makes test environments and pushes them to production. Both plugins
 * answer the common filter `apg_entornos_de_pruebas`, so neither writes in production while the
 * other is doing it. The agreement is in wp-content/plugins/INSTRUCCIONES-ENTORNO-DE-PRUEBAS-APG.md
 * and the name of the filter and its fields never change.
 *
 * Its test environments are listed by the test environment of the full version. Here, the jobs that are not
 * one: this class tells the others when one of its jobs writes in production (a restore, an import of a ZIP or of UpdraftPlus, and the backup
 * before them, after which the restore starts on its own), and it does not start one of those
 * while another plugin is pushing or restoring.
 *
 * @package APG_Backup_Suite
 */

// You should not access this file directly.
defined( 'ABSPATH' ) || exit;

/**
 * Agreement with the test environments of other APG plugins.
 */
final class APG_Backup_Vecinos {

	/**
	 * Name of this plugin in the list.
	 */
	const PLUGIN = 'apg-backup-suite';

	/**
	 * Tasks of the list that write in production or rebuild a copy (the same in every plugin).
	 */
	const WRITING = array( 'create', 'push', 'refresh', 'reset', 'delete', 'restore' );

	/**
	 * How long a task of another plugin counts as running: one that never ended is not waited for.
	 */
	const MAX_AGE = 900;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_filter( 'apg_entornos_de_pruebas', array( __CLASS__, 'mine' ) );
	}

	/**
	 * The job of this plugin that writes in production, for the list of every APG plugin.
	 *
	 * Fields of each entry, the same for every plugin: plugin (slug), kind (site, network, single
	 * or backup for a task that is not a test environment), production (ID of the site; 0 for the
	 * whole network or a single website), staging (ID or table prefix of the copy), address (URL
	 * of the copy), task (the task running now, '' when none) and since (timestamp of its start).
	 *
	 * @param array $entries Entries of the other plugins.
	 * @return array
	 */
	public static function mine( $entries ) {
		$entries = is_array( $entries ) ? $entries : array();
		$job     = APG_Backup_Runner::current();
		if ( $job && 'running' === $job['status'] && self::writes( $job ) ) {
			// A restore may touch tables of any site and the files of all: the whole website.
			$entries[] = array(
				'plugin'     => self::PLUGIN,
				'kind'       => 'backup',
				'production' => 0,
				'staging'    => '',
				'address'    => '',
				'task'       => 'restore',
				'since'      => (int) $job['started'],
			);
		}

		return $entries;
	}

	/**
	 * Whether a job writes in production: a restore, an import, or the backup before them.
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	public static function writes( array $job ) {
		if ( in_array( $job['type'], array( 'restore', 'import', 'updraft' ), true ) ) {
			return true;
		}
		$args = isset( $job['state']['args'] ) ? (array) $job['state']['args'] : array();
		return 'backup' === $job['type'] && isset( $args['reason'] ) && 'before-restore' === $args['reason'];
	}

	/**
	 * Whether a restore or an import can start now: no other APG plugin is writing in this
	 * website (a push of a test environment, a refresh, a restore) in the last 15 minutes.
	 *
	 * @return true|WP_Error
	 */
	public static function can_write() {
		foreach ( (array) apply_filters( 'apg_entornos_de_pruebas', array() ) as $entry ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Common filter of every APG plugin: its name never changes.
			if ( ! is_array( $entry ) || empty( $entry['plugin'] ) || empty( $entry['task'] ) ) {
				continue;
			}
			// Our own restores are not counted against themselves; our own test environment is: a
			// restore never starts in the middle of one of its pushes.
			if ( self::PLUGIN === $entry['plugin'] && ( 'backup' === ( isset( $entry['kind'] ) ? $entry['kind'] : '' ) || 'restore' === $entry['task'] ) ) {
				continue;
			}
			$recent = empty( $entry['since'] ) || (int) $entry['since'] > time() - self::MAX_AGE;
			if ( $recent && in_array( (string) $entry['task'], self::WRITING, true ) ) {
				return new WP_Error(
					'apg_backup_neighbour',
					/* translators: %s: name of a plugin. */
					sprintf( __( '%s is changing this website right now. Wait until it ends and try again.', 'apg-backup-suite' ), self::name( (string) $entry['plugin'] ) )
				);
			}
		}

		return true;
	}

	/**
	 * Name of a plugin from its slug.
	 *
	 * @param string $slug Slug.
	 * @return string
	 */
	private static function name( $slug ) {
		$names = array(
			'apg-multisite-suite' => 'APG Multisite Suite',
			'apg-backup-suite'    => __( 'The test environment of APG Backup Suite', 'apg-backup-suite' ),
		);
		return isset( $names[ $slug ] ) ? $names[ $slug ] : $slug;
	}
}
