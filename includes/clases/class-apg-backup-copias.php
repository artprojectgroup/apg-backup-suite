<?php
/**
 * Backups: starting them and keeping the list of those made.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * Registers the job "backup" with its phases, starts backups and keeps, per repository, a short
 * summary of every snapshot so the screens never have to download a manifest to list them.
 */
final class APG_Backup_Copias {

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_filter( 'apg_backup_tipos', array( __CLASS__, 'types' ) );
	}

	/**
	 * Adds the job "backup".
	 *
	 * @param array $types Types of job.
	 * @return array
	 */
	public static function types( $types ) {
		$types['backup'] = array(
			'prepare'  => 'APG_Backup_Fase_Preparar',
			'scan'     => 'APG_Backup_Fase_Escanear',
			'files'    => 'APG_Backup_Fase_Archivos',
			'database' => 'APG_Backup_Fase_Bd',
			'finish'   => 'APG_Backup_Fase_Cerrar',
			'retain'   => 'APG_Backup_Fase_Retener',
			'next'     => 'APG_Backup_Fase_Siguiente',
		);
		return $types;
	}

	/**
	 * Whether new backups can be made here. Restores never depend on it.
	 *
	 * @return bool
	 */
	public static function allowed() {
		return true;
	}

	/**
	 * Starts a backup.
	 *
	 * @param string $what   full, files or db.
	 * @param string $reason manual, scheduled, before-update…
	 * @param string $note   Note shown with the backup.
	 * @param string $dest   Only to this destination, switched on or not ('' for all those switched on).
	 * @param array  $dests  Only to these of the destinations switched on (a schedule of their own).
	 * @return array|WP_Error The job, or why it did not start.
	 */
	public static function start( $what = 'full', $reason = 'manual', $note = '', $dest = '', array $dests = array() ) {
		if ( '' === $dest && ! APG_Backup_Destinos::primary() ) {
			return new WP_Error( 'apg_backup_no_destination', __( 'Add a destination for the backups first.', 'apg-backup-suite' ) );
		}
		// GDPR: when encryption is required, no backup leaves without it (a sending to another
		// website has its own passphrase, derived from its key).
		$own_phrase = '' !== $dest && APG_Backup_Destinos::get( $dest ) && ! empty( APG_Backup_Destinos::get( $dest )['config']['passphrase'] );
		if ( APG_Backup_Settings::get( 'require_encryption' ) && '' === APG_Backup_Destinos::active_passphrase() && ! $own_phrase ) {
			return new WP_Error( 'apg_backup_needs_encryption', __( 'Encryption is required in Privacy and there is no passphrase: set one in Destinations. No backup was made.', 'apg-backup-suite' ) );
		}
		$args = array(
			'what'   => $what,
			'reason' => $reason,
			'note'   => $note,
		);
		if ( '' !== $dest ) {
			if ( ! APG_Backup_Destinos::get( $dest ) ) {
				return new WP_Error( 'apg_backup_no_destination', __( 'Add a destination for the backups first.', 'apg-backup-suite' ) );
			}
			$args['dest'] = $dest;
		} elseif ( $dests ) {
			$args['dests'] = array_values( array_map( 'strval', $dests ) );
		}
		// A conversion of old backups gives way and goes on afterwards. Somebody may be waiting for the
		// answer (the screen, MainWP): there, not a whole step of the conversion.
		$aside = APG_Backup_Runner::busy() && ! APG_Backup_Runner::in_the_way();
		return APG_Backup_Runner::start( 'backup', $args, $aside, in_array( $reason, array( 'scheduled', 'changes' ), true ) ? null : 25 );
	}

	/**
	 * Notes a finished snapshot in the local list.
	 *
	 * @param string $repo     ID of the repository.
	 * @param array  $manifest Manifest.
	 * @return void
	 */
	public static function remember( $repo, array $manifest ) {
		// One line per backup: noted again (a close repeated after a request died, or a restore
		// that read it from the destination), it replaces the old line.
		$list  = array_values(
			array_filter(
				self::all( $repo ),
				function ( $item ) use ( $manifest ) {
					return ! isset( $item['id'] ) || $item['id'] !== $manifest['id'];
				}
			)
		);
		$modes = array();
		foreach ( (array) $manifest['tables'] as $table ) {
			$modes[ isset( $table['crypt'] ) ? ( $table['crypt'] ? 'crypt' : 'clear' ) : 'unknown' ] = true;
		}
		$list[] = array(
			'id'      => $manifest['id'],
			'created' => $manifest['created'],
			'type'    => $manifest['type'],
			'parts'   => self::coverage( $manifest ),
			'reason'  => $manifest['reason'],
			'note'    => $manifest['note'],
			'stats'   => $manifest['stats'],
			'files'   => isset( $manifest['count'] ) ? (int) $manifest['count'] : count( $manifest['files'] ),
			'tables'  => count( $manifest['tables'] ),
			// How its database is: crypt, clear, or both; unknown in the backups made before it was noted.
			'db'      => array_keys( $modes ),
			'site'    => isset( $manifest['source']['url'] ) ? untrailingslashit( (string) $manifest['source']['url'] ) : '',
		);
		APG_Backup_State::set( 'snapshots:' . $repo, $list );
	}

	/**
	 * Parts a snapshot really holds: what it says, or, for a snapshot made before the
	 * destinations had parts, what is in it.
	 *
	 * @param array $manifest Manifest.
	 * @return array
	 */
	public static function coverage( array $manifest ) {
		if ( isset( $manifest['parts'] ) ) {
			return array_values( (array) $manifest['parts'] );
		}
		$parts = empty( $manifest['tables'] ) ? array() : array( 'database' );
		foreach ( (array) $manifest['files'] as $file ) {
			$parts[ APG_Backup_Fuentes::part( $file[0] ) ] = true;
		}
		$out = array();
		foreach ( $parts as $k => $v ) {
			$out[] = is_int( $k ) ? $v : $k;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Backups of every destination, put together by their ID (one backup that went to several
	 * destinations is one line), newest first. Only from what is noted here: no destination is
	 * asked.
	 *
	 * @return array ID => the item of the first destination, plus "dests" (destination => parts),
	 *               "parts" (all of them) and "kept".
	 */
	public static function points() {
		$points = array();
		foreach ( APG_Backup_Destinos::all() as $dest ) {
			$repo = (string) APG_Backup_State::get( 'repo:' . $dest['id'], '' );
			if ( '' === $repo ) {
				continue;
			}
			$keep  = (array) APG_Backup_State::get( 'keep:' . $repo, array() );
			$notes = (array) APG_Backup_State::get( 'notes:' . $repo, array() );
			foreach ( self::all( $repo ) as $item ) {
				// A note written on the screen wins over the one the backup was made with.
				if ( isset( $notes[ $item['id'] ] ) ) {
					$item['note']   = (string) $notes[ $item['id'] ];
					$item['edited'] = true;
				}
				// Noted before the destinations had parts: those backups were whole.
				$parts = isset( $item['parts'] ) ? (array) $item['parts'] : APG_Backup_Destinos::PARTES;
				$id    = $item['id'];
				if ( ! isset( $points[ $id ] ) ) {
					$points[ $id ]           = $item;
					$points[ $id ]['dests']  = array();
					$points[ $id ]['parts']  = array();
					$points[ $id ]['kept']   = false;
					$points[ $id ]['files']  = 0;
					$points[ $id ]['tables'] = 0;
					$points[ $id ]['stats']  = array( 'bytes_new' => 0 );
				}
				// Files of parts not counted yet (a destination that repeats parts is a copy).
				if ( array_diff( array_diff( $parts, array( 'database' ) ), $points[ $id ]['parts'] ) ) {
					$points[ $id ]['files'] += (int) $item['files'];
				}
				if ( in_array( 'database', $parts, true ) && ! in_array( 'database', $points[ $id ]['parts'], true ) ) {
					$points[ $id ]['tables'] = (int) $item['tables'];
				}
				$points[ $id ]['stats']['bytes_new']  += isset( $item['stats']['bytes_new'] ) ? (int) $item['stats']['bytes_new'] : 0;
				$points[ $id ]['dests'][ $dest['id'] ] = $parts;
				$points[ $id ]['parts']                = array_values( array_unique( array_merge( $points[ $id ]['parts'], $parts ) ) );
				$points[ $id ]['kept']                 = $points[ $id ]['kept'] || in_array( $id, $keep, true );
			}
		}
		krsort( $points, SORT_STRING );
		return $points;
	}

	/**
	 * The backups of a day and, around it, the closest one before and after: what a restore of
	 * that day can use.
	 *
	 * @param array  $points Backups, newest first (points()).
	 * @param string $day    Day, YYYY-MM-DD in the time zone of the website.
	 * @return array array( day => backups of the day, before => backup or null, after => backup or null ).
	 */
	public static function around( array $points, $day ) {
		$out = array(
			'day'    => array(),
			'before' => null,
			'after'  => null,
		);
		foreach ( $points as $item ) {
			$its = wp_date( 'Y-m-d', strtotime( $item['created'] ) );
			if ( $its === $day ) {
				$out['day'][] = $item;
			} elseif ( $its > $day ) {
				$out['after'] = $item; // Newest first: the last one seen is the closest.
			} else {
				$out['before'] = $item;
				break;
			}
		}
		return $out;
	}

	/**
	 * Where each part of the website was at the moment of a backup: the backup itself for the
	 * parts it holds, and for the others the newest earlier backup that holds them. A backup of
	 * the database alone, or of one plugin before an update, still gives the whole website as it
	 * was then. The IDs start with the date, so their order is the order in time.
	 *
	 * @param string $id ID of the backup.
	 * @return array Part => ID of the backup it comes from; a part no backup up to then holds is
	 *               missing.
	 */
	public static function sources_at( $id ) {
		$points = self::points();
		if ( ! isset( $points[ $id ] ) ) {
			return array();
		}
		// Only the history of the same website: the same address (when the line knows it) and
		// the same kind of destination, its own or one received from another website, so a
		// moment never mixes this website with another one, nor before and after a migration.
		$site     = isset( $points[ $id ]['site'] ) ? (string) $points[ $id ]['site'] : '';
		$received = self::received_only( $points[ $id ] );
		$sources  = array();
		foreach ( $points as $pid => $point ) {
			if ( strcmp( (string) $pid, (string) $id ) > 0 ) {
				continue; // Newer than the moment chosen.
			}
			$other = isset( $point['site'] ) ? (string) $point['site'] : '';
			if ( ( '' !== $site && '' !== $other && $site !== $other ) || self::received_only( $point ) !== $received ) {
				continue;
			}
			foreach ( (array) $point['parts'] as $part ) {
				if ( ! isset( $sources[ $part ] ) ) {
					$sources[ $part ] = (string) $pid;
				}
			}
			if ( count( $sources ) === count( APG_Backup_Destinos::PARTES ) ) {
				break;
			}
		}
		return $sources;
	}

	/**
	 * The backups of the same history as one (the same website, its own or received), newest
	 * first, as sources_at() takes them.
	 *
	 * @param string $id ID of a backup.
	 * @return array IDs.
	 */
	public static function history( $id ) {
		$points = self::points();
		if ( ! isset( $points[ $id ] ) ) {
			return array();
		}
		$site     = isset( $points[ $id ]['site'] ) ? (string) $points[ $id ]['site'] : '';
		$received = self::received_only( $points[ $id ] );
		$out      = array();
		foreach ( $points as $pid => $point ) {
			$other = isset( $point['site'] ) ? (string) $point['site'] : '';
			if ( ( '' === $site || '' === $other || $site === $other ) && self::received_only( $point ) === $received ) {
				$out[] = (string) $pid;
			}
		}
		rsort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Whether a backup is only on destinations of what was received from another website.
	 *
	 * @param array $point Line of points().
	 * @return bool
	 */
	private static function received_only( array $point ) {
		foreach ( array_keys( (array) $point['dests'] ) as $dest_id ) {
			$dest = APG_Backup_Destinos::get( (string) $dest_id );
			if ( ! $dest || 'received' !== $dest['type'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Manifest of the whole website at the moment of a backup: its own files and tables, and
	 * those of the parts it does not hold from the backups sources_at() names.
	 *
	 * @param string $id ID of the backup.
	 * @return array The manifest of the backup, its files and tables replaced, plus "sources"
	 *               (part => ID of the backup).
	 * @throws APG_Backup_Error When one of them cannot be read.
	 */
	public static function manifest_at( $id ) {
		$base  = self::head_at( $id );
		$files = iterator_to_array( self::files_at( $base ), false );
		usort(
			$files,
			function ( $a, $b ) {
				return strcmp( $a[0], $b[0] );
			}
		);
		$base['files'] = $files;
		return $base;
	}

	/**
	 * What manifest_at() returns, without its files: files_at() gives them one by one.
	 *
	 * @param string $id ID of the backup.
	 * @return array With "from", where its files are: array( destination, backup, parts ).
	 * @throws APG_Backup_Error When one of them cannot be read.
	 */
	public static function head_at( $id ) {
		$base    = self::manifest( $id );
		$sources = self::sources_at( $id );
		if ( ! $sources ) {
			$base['sources'] = array_fill_keys( self::coverage( $base ), $id );
			return $base;
		}
		$from = array();
		$db   = array();
		foreach ( array_unique( array_merge( array( (string) $id ), array_map( 'strval', array_values( $sources ) ) ) ) as $src ) {
			$one = $src === (string) $id ? $base : self::manifest( $src );
			foreach ( $one['from'] as $give ) {
				$give[2] = array_values( array_intersect( $give[2], array_keys( array_map( 'strval', $sources ), $src, true ) ) );
				if ( $give[2] ) {
					$from[] = $give;
				}
			}
			if ( isset( $sources['database'] ) && (string) $sources['database'] === $src ) {
				$db = (array) $one['tables'];
			}
		}
		$base['tables']  = $db;
		$base['from']    = $from;
		$base['sources'] = $sources;
		return $base;
	}

	/**
	 * The files of a head_at(), one by one.
	 *
	 * @param array $head What head_at() returned.
	 * @return Generator Lines of the manifests.
	 */
	public static function files_at( array $head ) {
		foreach ( $head['from'] as $give ) {
			$repo = APG_Backup_Destinos::repository( APG_Backup_Destinos::get( $give[0] ), false );
			foreach ( $repo->snapshot_files( $give[1] ) as $file ) {
				if ( in_array( APG_Backup_Fuentes::part( $file[0] ), $give[2], true ) ) {
					yield $file;
				}
			}
		}
	}

	/**
	 * A backup of a destination without its files, always with the parts it holds.
	 *
	 * @param APG_Backup_Repositorio $repo  Repository.
	 * @param string                 $id    ID of the backup.
	 * @return array
	 * @throws APG_Backup_Error When it cannot be read.
	 */
	public static function head( APG_Backup_Repositorio $repo, $id ) {
		$head = $repo->snapshot_head( $id );
		if ( ! isset( $head['parts'] ) ) {
			// Made before the destinations had parts: what is in it.
			$parts = empty( $head['tables'] ) ? array() : array( 'database' => true );
			foreach ( $repo->snapshot_files( $id ) as $file ) {
				$parts[ APG_Backup_Fuentes::part( $file[0] ) ] = true;
			}
			$head['parts'] = array_keys( $parts );
		}
		return $head;
	}

	/**
	 * Manifest of a backup without its files, put together from every destination that has a part
	 * of it, each part from the destination the restore will take it from.
	 *
	 * @param string $id ID of the backup.
	 * @return array With "from": see head_at().
	 * @throws APG_Backup_Error When it cannot be read.
	 */
	public static function manifest( $id ) {
		$merged = null;
		foreach ( APG_Backup_Fase_R_Preparar::targets( $id ) as $target ) {
			list( $dest_id, $parts ) = $target;
			$repo                    = APG_Backup_Destinos::repository( APG_Backup_Destinos::get( $dest_id ), false );
			try {
				$one = self::head( $repo, $id );
			} catch ( APG_Backup_Error $e ) {
				// Gone from that destination (deleted there by hand, or by another installation):
				// it leaves the list here too.
				if ( 'no_snapshot' === $e->codigo() ) {
					self::forget( $repo->id(), array( $id ) );
				}
				throw $e;
			}
			if ( null === $merged ) {
				$merged           = $one;
				$merged['from']   = array();
				$merged['tables'] = array();
			}
			$merged['from'][] = array( $dest_id, (string) $id, array_values( (array) $parts ) );
			if ( in_array( 'database', $parts, true ) ) {
				$merged['tables'] = $one['tables'];
			}
		}
		if ( null === $merged ) {
			throw new APG_Backup_Error( 'no_snapshot', 'That backup is not on any destination.' );
		}
		return $merged;
	}

	/**
	 * Snapshots of a repository known locally, oldest first.
	 *
	 * @param string $repo ID of the repository.
	 * @return array
	 */
	public static function all( $repo ) {
		$list = APG_Backup_State::get( 'snapshots:' . $repo, array() );
		return is_array( $list ) ? $list : array();
	}

	/**
	 * Writes the note of a backup, in every destination that holds it. It is kept apart from the
	 * list read from the destination, so reading the list again never loses it.
	 *
	 * @param string $id   ID of the backup.
	 * @param string $note Note ('' to go back to the one it was made with).
	 * @return bool Whether the backup is known.
	 */
	public static function set_note( $id, $note ) {
		$points = self::points();
		if ( ! isset( $points[ $id ] ) ) {
			return false;
		}
		$note = mb_substr( trim( sanitize_text_field( (string) $note ) ), 0, 200 );
		foreach ( array_keys( $points[ $id ]['dests'] ) as $dest_id ) {
			$repo  = (string) APG_Backup_State::get( 'repo:' . $dest_id, '' );
			$notes = (array) APG_Backup_State::get( 'notes:' . $repo, array() );
			if ( '' === $note ) {
				unset( $notes[ $id ] );
			} else {
				$notes[ $id ] = $note;
			}
			APG_Backup_State::set( 'notes:' . $repo, $notes );
		}
		return true;
	}

	/**
	 * Forgets snapshots from the local list (after the retention deleted them).
	 *
	 * @param string $repo ID of the repository.
	 * @param array  $ids  IDs.
	 * @return void
	 */
	public static function forget( $repo, array $ids ) {
		$list = array_values(
			array_filter(
				self::all( $repo ),
				function ( $item ) use ( $ids ) {
					return ! in_array( $item['id'], $ids, true );
				}
			)
		);
		APG_Backup_State::set( 'snapshots:' . $repo, $list );
		$notes = (array) APG_Backup_State::get( 'notes:' . $repo, array() );
		if ( array_intersect_key( $notes, array_flip( $ids ) ) ) {
			APG_Backup_State::set( 'notes:' . $repo, array_diff_key( $notes, array_flip( $ids ) ) );
		}
	}

	/**
	 * State of the current job, for the screens and WP-CLI.
	 *
	 * @return array
	 */
	public static function status() {
		$out  = self::status_text();
		$idle = $out['running'] ? APG_Backup_Runner::idle_since() : 0;
		if ( $idle ) {
			/* translators: %s: time without moving on */
			$out['text'] .= ' ' . sprintf( __( 'It has not moved on for %s.', 'apg-backup-suite' ), human_time_diff( $idle ) );
		}
		return $out;
	}

	/**
	 * The texts of status(), without saying whether the job stands still.
	 *
	 * @return array
	 */
	private static function status_text() {
		$job  = APG_Backup_Runner::current();
		$last = APG_Backup_State::get( APG_Backup_Runner::OPTION_LAST );
		$out  = array(
			'running' => false,
			'blocked' => APG_Backup_Runner::in_the_way(), // No backup can be asked for now.
			'text'    => '',
			'last'    => '',
		);
		if ( $job && 'running' === $job['status'] ) {
			$phase          = isset( $job['phases'][ $job['phase'] ] ) ? $job['phases'][ $job['phase'] ] : '';
			$out['running'] = true;
			if ( 'verify' === $job['type'] && isset( $job['state']['v']['moves_n'] ) && empty( $job['state']['v']['moves_ok'] ) ) {
				// With thousands of them it takes a while, and no file is checked yet.
				$out['text'] = sprintf(
					/* translators: 1: time running, 2: how many lists were read */
					__( 'Restore test running (%1$s): reading the lists of files of the destination, %2$s so far.', 'apg-backup-suite' ),
					human_time_diff( (int) $job['started'] ),
					number_format_i18n( (int) $job['state']['v']['moves_n'] )
				);
				return $out + array( 'last' => '' );
			}
			if ( 'verify' === $job['type'] ) {
				$out['text'] = sprintf(
					/* translators: 1: time running, 2: files checked */
					__( 'Restore test running (%1$s): %2$d files checked.', 'apg-backup-suite' ),
					human_time_diff( (int) $job['started'] ),
					( isset( $job['state']['v']['files'] ) ? (int) $job['state']['v']['files'] : 0 ) + ( isset( $job['state']['v']['wrong'] ) ? (int) $job['state']['v']['wrong'] : 0 )
				);
				return $out + array( 'last' => '' );
			}
			if ( 'free' === $job['type'] ) {
				$out['text'] = sprintf(
					/* translators: 1: time running, 2: files deleted, 3: size freed */
					__( 'Freeing space (%1$s): %2$s files deleted, %3$s freed.', 'apg-backup-suite' ),
					human_time_diff( (int) $job['started'] ),
					number_format_i18n( isset( $job['state']['free']['files'] ) ? (int) $job['state']['free']['files'] : 0 ),
					size_format( isset( $job['state']['free']['bytes'] ) ? (int) $job['state']['free']['bytes'] : 0, 1 )
				);
				return $out + array( 'last' => '' );
			}
			if ( 'fetch' === $job['type'] ) {
				$out['text'] = sprintf(
					/* translators: 1: time running, 2: size brought */
					__( 'Bringing a ZIP to import (%1$s): %2$s so far.', 'apg-backup-suite' ),
					human_time_diff( (int) $job['started'] ),
					size_format( isset( $job['state']['f']['have'] ) ? (int) $job['state']['f']['have'] : 0, 1 )
				);
				return $out + array( 'last' => '' );
			}
			if ( 'export' === $job['type'] ) {
				$out['text'] = sprintf(
					/* translators: 1: time running, 2: files written */
					__( 'Export running (%1$s): %2$d files written.', 'apg-backup-suite' ),
					human_time_diff( (int) $job['started'] ),
					isset( $job['state']['x']['n'] ) ? (int) $job['state']['x']['n'] : 0
				);
				return $out + array( 'last' => '' );
			}
			$running = in_array( $job['type'], array( 'restore', 'updraft', 'import' ), true )
				/* translators: 1: phase, 2: time running */
				? __( 'Restore running: %1$s (%2$s).', 'apg-backup-suite' )
				/* translators: 1: phase, 2: time running */
				: __( 'Backup running: %1$s (%2$s).', 'apg-backup-suite' );
			$out['text'] = sprintf(
				$running,
				self::phase_label( $phase ),
				human_time_diff( (int) $job['started'] )
			);
			if ( ! empty( $job['state']['targets'] ) && count( $job['state']['targets'] ) > 1 && isset( $job['state']['t'] ) ) {
				$target       = APG_Backup_Destinos::get( $job['state']['targets'][ $job['state']['t'] ][0] );
				$out['text'] .= ' ' . sprintf(
					/* translators: 1: number of the destination, 2: number of destinations, 3: name of the destination */
					__( 'Destination %1$d of %2$d: %3$s.', 'apg-backup-suite' ),
					(int) $job['state']['t'] + 1,
					count( $job['state']['targets'] ),
					$target ? $target['label'] : '?'
				);
			}
			if ( isset( $job['state']['stats'] ) && 'backup' === $job['type'] ) {
				$s            = $job['state']['stats'];
				$out['text'] .= ' ' . sprintf(
					/* translators: 1: files read, 2: size of the new data */
					__( '%1$d files read, %2$s new.', 'apg-backup-suite' ),
					(int) $s['files_read'],
					size_format( (int) $s['bytes_new'] )
				);
			}
			// The last step did nothing but wait: they come once a minute.
			$load  = APG_Backup_State::get( 'load_now' );
			$hours = APG_Backup_Runner::hours_wait( $job );
			if ( $hours ) {
				$out['text'] .= ' ' . sprintf(
					/* translators: %s: time of the day */
					__( 'It is waiting for the hours of the settings: it goes on at %s.', 'apg-backup-suite' ),
					wp_date( get_option( 'time_format' ), time() + $hours )
				);
			} elseif ( is_array( $load ) && isset( $load[3] ) && $load[0] === $job['id'] && $load[1] > time() - APG_Backup_Runner::WAIT_SHOWN && $load[1] > (int) $job['updated'] ) {
				$out['text'] .= ' ' . sprintf(
					/* translators: 1: load of the server, 2: limit of the settings */
					__( 'It is waiting now: the load of the server is %1$d%%, above the limit of %2$d%%.', 'apg-backup-suite' ),
					(int) $load[2],
					(int) $load[3]
				);
			} elseif ( APG_Backup_Runner::waits_turn( $job ) ) {
				$out['text'] .= ' ' . __( 'It is waiting now for its turn: another website of this server is working.', 'apg-backup-suite' );
			}
		}
		if ( is_array( $last ) && ! empty( $last['id'] ) ) {
			$ago   = human_time_diff( (int) ( isset( $last['finished'] ) ? $last['finished'] : $last['updated'] ) );
			$texts = 'verify' === $last['type']
				? array(
					/* translators: %s: time ago */
					'done'      => __( 'Last restore test: passed %s ago.', 'apg-backup-suite' ),
					/* translators: %s: time ago */
					'failed'    => __( 'Last restore test: found problems %s ago.', 'apg-backup-suite' ),
					/* translators: %s: time ago */
					'cancelled' => __( 'Last restore test: cancelled %s ago.', 'apg-backup-suite' ),
				)
				: ( 'export' === $last['type']
				? array(
					/* translators: %s: time ago */
					'done'      => __( 'Last export: finished %s ago.', 'apg-backup-suite' ),
					/* translators: %s: time ago */
					'failed'    => __( 'Last export: failed %s ago.', 'apg-backup-suite' ),
					/* translators: %s: time ago */
					'cancelled' => __( 'Last export: cancelled %s ago.', 'apg-backup-suite' ),
				)
				: ( in_array( $last['type'], array( 'restore', 'updraft', 'import' ), true )
				? array(
					/* translators: %s: time ago */
					'done'      => __( 'Last restore: finished %s ago.', 'apg-backup-suite' ),
					/* translators: %s: time ago */
					'failed'    => __( 'Last restore: failed %s ago.', 'apg-backup-suite' ),
					/* translators: %s: time ago */
					'cancelled' => __( 'Last restore: cancelled %s ago.', 'apg-backup-suite' ),
				)
				: array(
					/* translators: %s: time ago */
					'done'      => __( 'Last backup: finished %s ago.', 'apg-backup-suite' ),
					/* translators: %s: time ago */
					'failed'    => __( 'Last backup: failed %s ago.', 'apg-backup-suite' ),
					/* translators: %s: time ago */
					'cancelled' => __( 'Last backup: cancelled %s ago.', 'apg-backup-suite' ),
				) ) );
			if ( 'free' === $last['type'] ) {
				$texts = array(
					/* translators: %s: time ago */
					'done'      => __( 'Last space clean-up: finished %s ago.', 'apg-backup-suite' ),
					/* translators: %s: time ago */
					'failed'    => __( 'Last space clean-up: failed %s ago.', 'apg-backup-suite' ),
					/* translators: %s: time ago */
					'cancelled' => __( 'Last space clean-up: cancelled %s ago.', 'apg-backup-suite' ),
				);
			}
			// Not backups: said as the last backup, one of these that failed looked like a backup
			// that failed (seen with an old backup of UpdraftPlus whose password was missing).
			if ( 'fetch' === $last['type'] ) {
				$texts = array(
					/* translators: %s: time ago */
					'done'      => __( 'Last ZIP brought to import: finished %s ago.', 'apg-backup-suite' ),
					/* translators: %s: time ago */
					'failed'    => __( 'Last ZIP brought to import: failed %s ago.', 'apg-backup-suite' ),
					/* translators: %s: time ago */
					'cancelled' => __( 'Last ZIP brought to import: cancelled %s ago.', 'apg-backup-suite' ),
				);
			}
			$out['last'] = sprintf( isset( $texts[ $last['status'] ] ) ? $texts[ $last['status'] ] : $texts['done'], $ago );
			if ( 'failed' === $last['status'] ) {
				$out['last'] .= ' ' . APG_Backup_Textos::failure( $last['error'] );
			}
		}
		return $out;
	}

	/**
	 * Name of a phase.
	 *
	 * @param string $phase Phase.
	 * @return string
	 */
	public static function phase_label( $phase ) {
		$labels = array(
			'prepare'  => __( 'preparing', 'apg-backup-suite' ),
			'scan'     => __( 'listing files', 'apg-backup-suite' ),
			'files'    => __( 'copying files', 'apg-backup-suite' ),
			'database' => __( 'copying the database', 'apg-backup-suite' ),
			'finish'   => __( 'closing', 'apg-backup-suite' ),
			'retain'   => __( 'deleting old backups', 'apg-backup-suite' ),
			'next'     => __( 'going to the next destination', 'apg-backup-suite' ),
			'r-next'   => __( 'going to the next destination', 'apg-backup-suite' ),
			'compare'  => __( 'comparing with the website', 'apg-backup-suite' ),
			'fetch'    => __( 'downloading', 'apg-backup-suite' ),
			'tables'   => __( 'restoring tables', 'apg-backup-suite' ),
			'tidy'     => __( 'tidying up', 'apg-backup-suite' ),
		);
		return isset( $labels[ $phase ] ) ? $labels[ $phase ] : $phase;
	}
}
