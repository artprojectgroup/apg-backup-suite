<?php
/**
 * Restores: what to put back, and the safety backup before it.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * A restore takes a snapshot and a selection:
 *
 * - files: "all", or components ("plugin:akismet", "theme:astra", "uploads", "uploads:2025",
 *   "mu-plugins", "core", "config", "content", "site:3" for the uploads of a site of the network).
 * - tables: "all", names of tables, "site:3" (the tables of a site), or "network" (the shared ones).
 *   The tables of a database outside WordPress go back only by name or with "extdb:<id>".
 *
 * Before restoring, a backup of the current state is made (it is incremental, so it takes
 * seconds): a restore can always be undone by restoring that backup.
 *
 * Only what differs is written: a file already equal to the one in the backup, or a table whose
 * every block has the fingerprint of the backup, is left alone.
 */
final class APG_Backup_Restauracion {

	/**
	 * Network options of the plugin that a restore of the database never takes back: the
	 * destinations, the passphrase, the settings and the key of the trigger are those of now.
	 */
	const OPCIONES_PROPIAS = array( 'apg_backup_settings', 'apg_backup_destinos', 'apg_backup_frase', 'apg_backup_carpeta', 'apg_backup_clave_disparo', 'apg_backup_version' );

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_filter( 'apg_backup_tipos', array( __CLASS__, 'types' ) );
		add_action( 'apg_backup_trabajo_terminado', array( __CLASS__, 'after_job' ) );
	}

	/**
	 * Adds the job "restore".
	 *
	 * @param array $types Types of job.
	 * @return array
	 */
	public static function types( $types ) {
		$types['restore'] = array(
			'prepare' => 'APG_Backup_Fase_R_Preparar',
			'compare' => 'APG_Backup_Fase_R_Comparar',
			'files'   => 'APG_Backup_Fase_R_Archivos',
			'tables'  => 'APG_Backup_Fase_R_Tablas',
			'site'    => 'APG_Backup_Fase_R_Sitio',
			'finish'  => 'APG_Backup_Fase_R_Cerrar',
			'next'    => 'APG_Backup_Fase_R_Siguiente',
		);
		return $types;
	}

	/**
	 * Starts a restore from one backup, of what that backup holds.
	 *
	 * @param string $snapshot ID of the snapshot.
	 * @param array  $files    Selection of files (see the class).
	 * @param array  $tables   Selection of tables (see the class).
	 * @param bool   $safety    Whether to make a backup of the current state first.
	 * @param bool   $anonymize Whether to anonymize the personal data of the tables restored.
	 * @param string $origin    "revert" for "Previous version" (the origin the filter of each
	 *                          file written receives, see APG_Backup_Escritura); else "restore".
	 * @return array|WP_Error The job, or why it did not start.
	 */
	public static function start( $snapshot, array $files, array $tables, $safety = true, $anonymize = false, $origin = 'restore' ) {
		$args = self::args( $snapshot, $files, $tables, $anonymize );
		if ( 'revert' === $origin ) {
			$args['origin'] = 'revert';
		}
		if ( '' === $args['snapshot'] || ( ! $args['files'] && ! $args['tables'] ) ) {
			return new WP_Error( 'apg_backup_nothing', __( 'Choose what to restore.', 'apg-backup-suite' ) );
		}
		$missing = APG_Backup_Fase_R_Preparar::missing( $args['snapshot'], $args['files'], $args['tables'] );
		if ( $missing ) {
			return self::missing_error( $missing );
		}
		return self::launch( array( $args ), $safety );
	}

	/**
	 * Starts a restore of the website as it was at the moment of a backup: each part of the
	 * selection from the backup that held it then (APG_Backup_Copias::sources_at()), one after
	 * another in the same job, after one backup of the current state.
	 *
	 * @param string $snapshot ID of the backup that marks the moment.
	 * @param array  $files    Selection of files (see the class).
	 * @param array  $tables   Selection of tables (see the class).
	 * @param bool   $safety    Whether to make a backup of the current state first.
	 * @param bool   $anonymize Whether to anonymize the personal data of the tables restored.
	 * @return array|WP_Error The job, or why it did not start.
	 */
	public static function start_at( $snapshot, array $files, array $tables, $safety = true, $anonymize = false ) {
		$args = self::args( $snapshot, $files, $tables, $anonymize );
		if ( '' === $args['snapshot'] || ( ! $args['files'] && ! $args['tables'] ) ) {
			return new WP_Error( 'apg_backup_nothing', __( 'Choose what to restore.', 'apg-backup-suite' ) );
		}
		$sources = APG_Backup_Copias::sources_at( $args['snapshot'] );
		if ( ! $sources ) {
			return self::start( $snapshot, $files, $tables, $safety, $anonymize ); // Not in the list here: as it is.
		}
		$groups = array();
		$absent = array();
		foreach ( APG_Backup_Fase_R_Preparar::needed( $args['files'], $args['tables'] ) as $part ) {
			if ( isset( $sources[ $part ] ) ) {
				$groups[ $sources[ $part ] ][] = $part;
			} else {
				$absent[] = $part;
			}
		}
		if ( $absent ) {
			return self::missing_error( $absent );
		}
		// The oldest backup first, the moment chosen last: what is written last is the newest.
		ksort( $groups, SORT_STRING );
		$list = array();
		foreach ( $groups as $src => $parts ) {
			$item = self::args( $src, array_diff( $parts, array( 'database' ) ) ? $args['files'] : array(), in_array( 'database', $parts, true ) ? $args['tables'] : array(), $anonymize && in_array( 'database', $parts, true ) );
			if ( (string) $src !== $args['snapshot'] || count( $groups ) > 1 ) {
				$item['parts'] = array_values( $parts );
			}
			$missing = array_intersect( APG_Backup_Fase_R_Preparar::missing( $item['snapshot'], $item['files'], $item['tables'] ), $parts );
			if ( $missing ) {
				return self::missing_error( $missing );
			}
			$list[] = $item;
		}
		return self::launch( $list, $safety, $args['snapshot'] );
	}

	/**
	 * Arguments of a restore, cleaned.
	 *
	 * @param string $snapshot ID of the snapshot.
	 * @param array  $files    Selection of files.
	 * @param array  $tables    Selection of tables.
	 * @param bool   $anonymize Whether to anonymize the personal data afterwards.
	 * @return array
	 */
	private static function args( $snapshot, array $files, array $tables, $anonymize = false ) {
		$args = array(
			'snapshot' => preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $snapshot ),
			'files'    => array_values( array_map( 'strval', $files ) ),
			'tables'   => array_values( array_map( 'strval', $tables ) ),
		);
		if ( $anonymize && $args['tables'] ) {
			$args['anonymize'] = true;
		}
		return $args;
	}

	/**
	 * Error of parts that no destination gives.
	 *
	 * @param array $missing Parts.
	 * @return WP_Error
	 */
	private static function missing_error( array $missing ) {
		$names = array_intersect_key( APG_Backup_Destinos::part_labels(), array_flip( $missing ) );
		/* translators: %s: parts of a backup */
		return new WP_Error( 'parts_missing', sprintf( __( 'Those parts of that backup are on no destination now: %s. Add the destination that has them again, or read the list again.', 'apg-backup-suite' ), implode( ', ', $names ) ) );
	}

	/**
	 * Starts the first restore of a list (the others follow it, see after_job()), after the
	 * backup of the current state when asked.
	 *
	 * @param array  $list   Arguments of each restore.
	 * @param bool   $safety Whether to make a backup of the current state first.
	 * @param string $moment ID of the backup chosen, for the note of the backup before.
	 * @return array|WP_Error The job, or why it did not start.
	 */
	private static function launch( array $list, $safety, $moment = '' ) {
		$free = APG_Backup_Vecinos::can_write();
		if ( is_wp_error( $free ) ) {
			return $free;
		}
		$first = array_shift( $list );
		if ( $list ) {
			$first['chain'] = $list;
		}
		$files  = false;
		$tables = false;
		foreach ( array_merge( array( $first ), $list ) as $item ) {
			$files  = $files || (bool) $item['files'];
			$tables = $tables || (bool) $item['tables'];
		}
		// The backup before the restore is a backup like any other; the restore itself never
		// depends on whether backups can be made.
		if ( $safety && APG_Backup_Copias::allowed() && APG_Backup_Destinos::primary() ) {
			return APG_Backup_Runner::start(
				'backup',
				array(
					'what'   => $files && $tables ? 'full' : ( $files ? 'files' : 'db' ),
					'reason' => 'before-restore',
					'note'   => '' !== $moment ? $moment : $first['snapshot'],
					'then'   => $first,
				)
			);
		}
		return APG_Backup_Runner::start( 'restore', $first );
	}

	/**
	 * Starts the restore once its safety backup is done.
	 *
	 * @param array $job Job that ended.
	 * @return void
	 */
	public static function after_job( array $job ) {
		// The next backup of a restore at a moment: only after the one before ended well.
		if ( 'restore' === $job['type'] && ! empty( $job['state']['args']['chain'] ) ) {
			if ( 'done' !== $job['status'] ) {
				APG_Backup_Log::add( 'error', 'Restore stopped: a part before it did not finish', array(), $job['id'] );
				return;
			}
			$chain = $job['state']['args']['chain'];
			$next  = array_shift( $chain );
			if ( $chain ) {
				$next['chain'] = $chain;
			}
			if ( ! empty( $job['state']['args']['safety'] ) ) {
				$next['safety'] = $job['state']['args']['safety'];
			}
			APG_Backup_Runner::start( 'restore', $next );
			return;
		}
		if ( 'backup' !== $job['type'] || empty( $job['state']['args']['then'] ) ) {
			return;
		}
		if ( 'done' !== $job['status'] ) {
			APG_Backup_Log::add( 'error', 'Restore not started: the backup before it failed', array(), $job['id'] );
			return;
		}
		$then           = $job['state']['args']['then'];
		$then['safety'] = $job['state']['run'];
		APG_Backup_Runner::start( 'restore', $then );
	}

	/**
	 * Whether a file of the manifest is selected.
	 *
	 * @param string $path      Path.
	 * @param array  $selection Selection of files.
	 * @return bool
	 */
	public static function file_selected( $path, array $selection ) {
		if ( in_array( 'all', $selection, true ) ) {
			return true;
		}
		$component = APG_Backup_Fuentes::component( $path );
		if ( in_array( $component, $selection, true ) ) {
			return true;
		}
		// "path:x": a file, or a folder with everything in it, chosen in the browser of the backup.
		foreach ( $selection as $item ) {
			if ( 0 === strpos( $item, 'path:' ) ) {
				$item = substr( $item, 5 );
				if ( '' !== $item && ( $path === $item || 0 === strpos( $path, rtrim( $item, '/' ) . '/' ) ) ) {
					return true;
				}
			}
		}
		// "uploads" takes every year and every site; a folder of a component goes with it.
		if ( 0 === strpos( $component, 'uploads:' ) && in_array( 'uploads', $selection, true ) ) {
			return true;
		}
		if ( 0 === strpos( $component, 'site:' ) && in_array( 'uploads', $selection, true ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether a table of the manifest is selected.
	 *
	 * @param array $table     Line of the table in the manifest.
	 * @param array $selection Selection of tables.
	 * @return bool
	 */
	public static function table_selected( array $table, array $selection ) {
		if ( in_array( $table['table'], $selection, true ) ) {
			return true;
		}
		// A database outside WordPress is never part of "the whole database".
		if ( APG_Backup_Fuentes::external( $table['table'] ) ) {
			return in_array( 'extdb:' . substr( (string) $table['table'], 5, 8 ), $selection, true );
		}
		if ( in_array( 'all', $selection, true ) ) {
			return true;
		}
		if ( in_array( 'site:' . (int) $table['scope'], $selection, true ) ) {
			return true;
		}
		return 0 === (int) $table['scope'] && in_array( 'network', $selection, true );
	}

	/**
	 * Network options of the plugin, to put back after a restore of the database.
	 *
	 * @return array
	 */
	public static function own_options() {
		$out = array();
		foreach ( self::OPCIONES_PROPIAS as $name ) {
			$out[ $name ] = get_site_option( $name );
		}
		return $out;
	}

	/**
	 * Puts back the options of the plugin and keeps it active after a restore of the database.
	 *
	 * @param array $options What own_options() returned before the restore.
	 * @return void
	 */
	public static function put_back( array $options ) {
		wp_cache_flush();
		foreach ( $options as $name => $value ) {
			if ( false === $value ) {
				delete_site_option( $name );
			} else {
				update_site_option( $name, $value );
			}
		}

		if ( is_multisite() ) {
			$active = (array) get_site_option( 'active_sitewide_plugins', array() );
			if ( ! isset( $active[ APG_BACKUP_DIRECCION ] ) ) {
				$active[ APG_BACKUP_DIRECCION ] = time();
				update_site_option( 'active_sitewide_plugins', $active );
			}
		} else {
			$active = (array) get_option( 'active_plugins', array() );
			if ( ! in_array( APG_BACKUP_DIRECCION, $active, true ) ) {
				$active[] = APG_BACKUP_DIRECCION;
				update_option( 'active_plugins', $active );
			}
		}
	}
}
