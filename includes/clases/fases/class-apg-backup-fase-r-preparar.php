<?php
/**
 * Phase of a restore: prepare.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * Reads the snapshot and writes what the selection takes of it to the working files.
 */
final class APG_Backup_Fase_R_Preparar implements APG_Backup_Fase {

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 * @throws APG_Backup_Error When the backup cannot be read or belongs to another website.
	 */
	public function run( array &$state, $deadline ) {
		global $wpdb;

		$args = $state['args'];

		// The first time: which destination each part comes from. A backup that went to several
		// destinations has its parts in them; each part is taken from the first one that has it.
		// Each destination is read before anything is touched: what it really holds, from its
		// manifest, and which repository it is, so a destination changed later is noticed.
		if ( ! isset( $state['targets'] ) ) {
			$state['targets'] = self::targets( (string) $args['snapshot'], true );
			$state['t']       = 0;
			$state['by_dest'] = array();
			// All of the selection, or nothing: a restore never ends "done" without a part.
			$missing = self::missing_in( $state['targets'], (array) $args['files'], (array) $args['tables'] );
			if ( isset( $args['parts'] ) ) {
				$missing = array_intersect( $missing, (array) $args['parts'] );
			}
			if ( $missing ) {
				throw new APG_Backup_Error( 'parts_missing', 'Some parts of that backup are on no destination now.' );
			}
		}
		if ( ! $state['targets'] ) {
			throw new APG_Backup_Error( 'no_snapshot', 'That backup is not on any destination.' );
		}
		list( $dest_id, $assigned ) = $state['targets'][ $state['t'] ];
		// One step of a restore at a moment: only the parts this backup gives (the others come
		// from other backups, before or after it in the same job).
		if ( isset( $args['parts'] ) ) {
			$assigned = array_values( array_intersect( $assigned, (array) $args['parts'] ) );
		}
		$dest = APG_Backup_Destinos::get( $dest_id );
		if ( ! $dest ) {
			throw new APG_Backup_Error( 'no_destination', 'A destination of this backup was deleted.' );
		}
		$repo = APG_Backup_Destinos::repository( $dest, false );
		if ( ! empty( $state['targets'][ $state['t'] ][2] ) && $repo->id() !== $state['targets'][ $state['t'] ][2] ) {
			throw new APG_Backup_Error( 'destination_changed', 'A destination of this job was changed while it ran.' );
		}
		$manifest = $repo->snapshot_head( $args['snapshot'] );
		if ( empty( $manifest['format'] ) ) {
			throw new APG_Backup_Error( 'corrupt_snapshot', 'The backup cannot be read: ' . $args['snapshot'] );
		}
		// Another prefix of tables only for the whole database (a migration): the shared tables of
		// a network or a single site cannot be mixed with tables of another prefix.
		if ( $args['tables'] && in_array( 'database', $assigned, true ) && $manifest['source']['base_prefix'] !== $wpdb->base_prefix && ! in_array( 'all', $args['tables'], true ) ) {
			throw new APG_Backup_Error( 'other_prefix', 'The database of this backup uses another prefix of tables.' );
		}

		$rid  = 'r' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 4, false, false ) );
		$temp = APG_Backup_Storage::dir( 'restore' );

		$state['run']  = $rid;
		$state['repo'] = $repo->id();
		$state['dest'] = $dest['id'];
		$state['work'] = array(
			'plan'   => $temp . $rid . '-plan.jsonl',
			'todo'   => $temp . $rid . '-todo.jsonl',
			'moves'  => $temp . $rid . '-moves.json',
			'tables' => $temp . $rid . '-tables.json',
		);
		// Where each version is: what the journals on the destination say, never only the
		// catalogue of this server (another installation may have made backups there).
		APG_Backup_Storage::write( $state['work']['moves'], wp_json_encode( (object) $repo->load_moves() ) );
		$state['stats'] = array(
			'files'          => 0,
			'files_written'  => 0,
			'files_same'     => 0,
			'files_deleted'  => 0,
			'tables'         => 0,
			'tables_written' => 0,
			'tables_same'    => 0,
			'bytes_fetched'  => 0,
			'refused'        => 0,
		);

		// A backup of another website: restoring it is a migration, which only the full version
		// does. Its configuration (wp-config.php, .htaccess…) never replaces the one of this
		// website; the database it points to is this one.
		$other_site   = APG_Backup_Fuentes::is_other_site( (array) $manifest['source'] );
		$puede_migrar = false;
		if ( $other_site && ! $puede_migrar ) {
			throw new APG_Backup_Error( 'other_site', 'This backup was made on another website (another address, folders or prefix of tables): restoring it here is a migration.' );
		}

		// Where the files come from, for the filter of every file written (APG_Backup_Escritura).
		$state['origin'] = isset( $args['origin'] ) && 'revert' === $args['origin'] ? 'revert' : ( $other_site ? 'migration' : 'restore' );
		$escaner         = new APG_Backup_Escaner( APG_Backup_Fuentes::roots() );

		// Files of the selection, never the plugin itself nor its working folder.
		$own   = array( 'content/plugins/' . dirname( APG_BACKUP_DIRECCION ), 'plugins/' . dirname( APG_BACKUP_DIRECCION ), 'content/' . basename( rtrim( APG_Backup_Storage::base(), '/' ) ) );
		$lines = '';
		$at    = APG_Backup_Storage::write( $state['work']['plan'], '' );
		$made  = APG_Backup_Regenerables::rules();
		foreach ( $args['files'] ? $repo->snapshot_files( $args['snapshot'] ) : array() as $file ) {
			// The entry file of the emergency restorer is of this installation, never of the backup.
			if ( 0 === strpos( $file[0], 'content/apg-backup-emergencia-' ) ) {
				continue;
			}
			// Made again by the website itself, and maybe no longer on the destination.
			if ( $made( $file[0] ) ) {
				continue;
			}
			foreach ( $own as $skip ) {
				if ( $file[0] === $skip || 0 === strpos( $file[0], $skip . '/' ) ) {
					continue 2;
				}
			}
			if ( $other_site && 'config' === APG_Backup_Fuentes::component( $file[0] ) ) {
				continue;
			}
			if ( in_array( APG_Backup_Fuentes::part( $file[0] ), $assigned, true ) && APG_Backup_Restauracion::file_selected( $file[0], $args['files'] ) ) {
				// Refused by the filter: out of the plan, so it is not compared, written nor
				// counted as a difference (the deletion of extras asks the filter too).
				$abs = 'l' !== $file[3] ? $escaner->safe( $file[0] ) : null;
				if ( null !== $abs && ! APG_Backup_Escritura::allowed( $abs, $state['origin'], 'd' === $file[3] ) ) {
					APG_Backup_Escritura::refuse( $state, $abs, $state['origin'], 'd' === $file[3] );
					continue;
				}
				$lines .= wp_json_encode( $file ) . "\n";
				++$state['stats']['files'];
				if ( strlen( $lines ) > MB_IN_BYTES ) {
					$at    = APG_Backup_Storage::write( $state['work']['plan'], $lines, $at );
					$lines = '';
				}
			}
		}
		APG_Backup_Storage::write( $state['work']['plan'], $lines, $at );
		APG_Backup_Storage::write( $state['work']['todo'], '' );

		$tables = array();
		foreach ( $args['tables'] && in_array( 'database', $assigned, true ) ? $manifest['tables'] : array() as $table ) {
			if ( APG_Backup_Restauracion::table_selected( $table, $args['tables'] ) ) {
				$tables[] = $table;
			}
		}
		$state['migrate'] = null;
		APG_Backup_Storage::write( $state['work']['tables'], wp_json_encode( $tables ) );
		if ( is_file( $state['work']['tables'] . '.swap' ) ) {
			wp_delete_file( $state['work']['tables'] . '.swap' ); // Of a destination before this one: these tables are not swapped yet.
		}
		$state['stats']['tables'] = count( $tables );

		// Restoring a site of the network: its rows of the shared tables are needed too.
		$state['network_tables']         = array();
		$state['stats']['users_created'] = 0;
		$state['stats']['roles_removed'] = 0;
		if ( APG_Backup_Fase_R_Sitio::sites( $args['tables'] ) ) {
			foreach ( $manifest['tables'] as $table ) {
				foreach ( array( 'users', 'usermeta', 'blogs', 'blogmeta' ) as $name ) {
					if ( $wpdb->base_prefix . $name === $table['table'] ) {
						$state['network_tables'][ $name ] = $table;
					}
				}
			}
		}

		// What the restore of the database must not take back.
		$state['own'] = $tables ? APG_Backup_Restauracion::own_options() : array();

		// Nothing of the selection comes from this destination: on to the next one.
		if ( ! $state['stats']['files'] && ! $tables && ! $state['network_tables'] && $state['t'] + 1 < count( $state['targets'] ) ) {
			$state['goto'] = 'next';
		}

		APG_Backup_Log::add(
			'info',
			'Restore prepared',
			array(
				'snapshot' => $args['snapshot'],
				'files'    => $state['stats']['files'],
				'tables'   => count( $tables ),
			),
			$rid
		);

		return true;
	}

	/**
	 * Destinations a backup is restored from, each with the parts it gives.
	 *
	 * @param string $snapshot ID of the backup.
	 * @param bool   $verify   Whether each destination is asked (the start of a restore): only
	 *                         those that have it count, with the parts its manifest really holds
	 *                         and the identity of their repository. Without it, the list of this
	 *                         website is enough (the screens).
	 * @return array List of array( destination, parts[, repository] ).
	 */
	public static function targets( $snapshot, $verify = false ) {
		$points = APG_Backup_Copias::points();
		$where  = isset( $points[ $snapshot ] ) ? $points[ $snapshot ]['dests'] : array();
		$repos  = array();
		if ( ! $where || $verify ) {
			// Not noted here (made by another installation, or the list was lost), or about to be
			// restored: the destinations are asked which of them have it, and what it holds.
			$noted = $where;
			$where = array();
			foreach ( APG_Backup_Destinos::all() as $dest ) {
				if ( $noted && ! isset( $noted[ $dest['id'] ] ) ) {
					continue;
				}
				try {
					$repo     = APG_Backup_Destinos::repository( $dest, false );
					$manifest = APG_Backup_Copias::head( $repo, $snapshot );
				} catch ( APG_Backup_Error $e ) {
					if ( $noted && 'no_snapshot' === $e->codigo() && isset( $repo ) ) {
						APG_Backup_Copias::forget( $repo->id(), array( $snapshot ) );
					}
					unset( $repo );
					continue;
				}
				if ( ! empty( $manifest['format'] ) ) {
					APG_Backup_Copias::remember( $repo->id(), $manifest );
					$where[ $dest['id'] ] = APG_Backup_Copias::coverage( $manifest );
					$repos[ $dest['id'] ] = $repo->id();
				}
				unset( $repo );
			}
		}
		$out      = array();
		$assigned = array();
		foreach ( APG_Backup_Destinos::all() as $dest ) {
			if ( ! isset( $where[ $dest['id'] ] ) ) {
				continue;
			}
			$give = array_values( array_diff( $where[ $dest['id'] ], $assigned ) );
			if ( $give ) {
				$out[]    = isset( $repos[ $dest['id'] ] ) ? array( $dest['id'], $give, $repos[ $dest['id'] ] ) : array( $dest['id'], $give );
				$assigned = array_merge( $assigned, $give );
			}
		}
		return $out;
	}

	/**
	 * Parts a selection of a restore needs.
	 *
	 * @param array $files  Selection of files.
	 * @param array $tables Selection of tables.
	 * @return array
	 */
	public static function needed( array $files, array $tables ) {
		$parts = $tables ? array( 'database' ) : array();
		foreach ( $files as $item ) {
			if ( 'all' === $item ) {
				$parts = array_merge( $parts, array( 'uploads', 'plugins', 'themes', 'rest' ) );
			} elseif ( 'plugins' === $item || 0 === strpos( $item, 'plugin:' ) ) {
				$parts[] = 'plugins';
			} elseif ( 'themes' === $item || 0 === strpos( $item, 'theme:' ) ) {
				$parts[] = 'themes';
			} elseif ( 0 === strpos( $item, 'uploads' ) || 0 === strpos( $item, 'site:' ) ) {
				$parts[] = 'uploads';
			} elseif ( 0 === strpos( $item, 'path:' ) ) {
				$parts[] = APG_Backup_Fuentes::part( substr( $item, 5 ) );
			} else {
				$parts[] = 'rest';
			}
		}
		return array_values( array_unique( $parts ) );
	}

	/**
	 * What of a selection no destination has in that backup (an empty list: all of it is there).
	 *
	 * @param string $snapshot ID of the backup.
	 * @param array  $files    Selection of files.
	 * @param array  $tables   Selection of tables.
	 * @return array Parts missing.
	 */
	public static function missing( $snapshot, array $files, array $tables ) {
		return self::missing_in( self::targets( $snapshot ), $files, $tables );
	}

	/**
	 * What of a selection some destinations do not give.
	 *
	 * @param array $targets What targets() returned.
	 * @param array $files   Selection of files.
	 * @param array $tables  Selection of tables.
	 * @return array Parts missing.
	 */
	public static function missing_in( array $targets, array $files, array $tables ) {
		$have = array();
		foreach ( $targets as $target ) {
			$have = array_merge( $have, $target[1] );
		}
		return array_values( array_diff( self::needed( $files, $tables ), $have ) );
	}
}
