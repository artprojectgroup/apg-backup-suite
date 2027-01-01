<?php
/**
 * Phase of the test of a restore.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * Reads every piece of the backup, as a restore would, and writes nothing. Each call moves on at
 * least one piece; the problems are gathered (up to fifty) instead of stopping at the first, so
 * the result says how much of the backup is sound.
 */
final class APG_Backup_Fase_Verificar implements APG_Backup_Fase {

	/**
	 * Problems kept.
	 */
	const MAX_PROBLEMAS = 50;

	/**
	 * Versions already tested, by repository and backup: array( MD5 of "path|since|sha1" => true ).
	 *
	 * @var array
	 */
	private static $known = array();

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 * @throws APG_Backup_Error When the backup cannot be read at all, or has problems.
	 */
	public function run( array &$state, $deadline ) {
		if ( ! isset( $state['v'] ) ) {
			$state['run'] = 'v' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 4, false, false ) );
			$state['v']   = array(
				// The parts the website had at that moment: a destination that only takes the
				// database has no files to test, and that is not a problem of the backup.
				'items'    => APG_Backup_Exportacion::items( $state['args']['snapshot'], array_keys( APG_Backup_Copias::sources_at( $state['args']['snapshot'] ) ) ),
				'i'        => 0,
				'f'        => 0,
				't'        => 0,
				'k'        => 0,
				'files'    => 0,
				'tables'   => 0,
				'objects'  => 0,
				'bytes'    => 0,
				'known'    => 0,
				'problems' => array(),
			);
		}
		$v = &$state['v'];
		unset( $v['moves'] ); // Kept here before: see APG_Backup_Restaurador::moves().
		$done  = 0;
		$count = count( $v['items'] );
		while ( $v['i'] < $count ) {
			$item = $v['items'][ $v['i'] ];
			$dest = APG_Backup_Destinos::get( $item['dest'] );
			if ( ! $dest ) {
				throw new APG_Backup_Error( 'no_destination', 'A destination of this backup was deleted.' );
			}
			$repo = APG_Backup_Destinos::repository( $dest, false );
			if ( '' !== $item['repo'] && $repo->id() !== $item['repo'] ) {
				throw new APG_Backup_Error( 'destination_changed', 'A destination of this job was changed while it ran.' );
			}
			if ( ! APG_Backup_Restaurador::moves_ready( $repo, $v, $deadline ) ) {
				return false;
			}
			// From the destination the first time, which is what is being tested; the next steps
			// take the copy that read left in the working folder.
			$fresh     = empty( $v['read'] );
			$manifest  = $repo->snapshot_head( $item['src'], $fresh );
			$v['read'] = true;
			$tables    = $item['db'] ? (array) $manifest['tables'] : array();
			// From the one it stopped at, and never all of them in memory.
			$files = $item['files'] && $v['f'] < $manifest['count'] ? $repo->snapshot_files( $item['src'], (int) $v['f'] ) : array();
			$known = empty( $state['args']['known'] ) ? array() : self::known( $repo, (string) $state['args']['known'], $v );
			$nt    = count( $tables );
			$made  = APG_Backup_Regenerables::rules();
			foreach ( $files as $file ) {
				if ( $done && microtime( true ) >= $deadline ) {
					return false;
				}
				if ( ! in_array( APG_Backup_Fuentes::part( $file[0] ), $item['files'], true ) || in_array( (string) $file[3], array( 'd', 'l' ), true ) || $made( $file[0] ) ) {
					++$v['f'];
					continue;
				}
				// The same version of the same file, already read whole by the test of the
				// backup it shares it with: one version is one file on the destination, written
				// once and never again (it only moves, and the restore finds it by its journal).
				if ( $known && isset( $file[5] ) && isset( $known[ md5( $file[0] . '|' . $file[5] . '|' . $file[4], true ) ] ) ) {
					++$v['f'];
					++$v['known'];
					continue;
				}
				if ( ! $this->file( $repo, $file, $v, $deadline ) ) {
					return false;
				}
				++$v['f'];
				$v['cur'] = null;
				++$done;
			}
			while ( $v['t'] < $nt ) {
				if ( $done && microtime( true ) >= $deadline ) {
					return false;
				}
				if ( ! $this->table( $repo, $tables[ $v['t'] ], $v, $deadline ) ) {
					return false;
				}
				++$v['t'];
				$v['k'] = 0;
				++$done;
			}
			if ( ! $this->recheck( $repo, $item, $tables, $v, $deadline, $done ) ) {
				return false;
			}
			APG_Backup_Restaurador::done_moves( $v );
			unset( $v['read'] );
			++$v['i'];
			$v['f']    = 0;
			$v['t']    = 0;
			$v['from'] = count( $v['problems'] );
		}

		$result = array(
			'snapshot' => $state['args']['snapshot'],
			'finished' => time(),
			'ok'       => ! $v['problems'],
			'files'    => $v['files'],
			'tables'   => $v['tables'],
			'objects'  => $v['objects'],
			'bytes'    => $v['bytes'],
			'known'    => isset( $v['known'] ) ? $v['known'] : 0,
			'problems' => $v['problems'],
			'resend'   => isset( $v['resend'] ) ? $v['resend'] : 0,
		);
		APG_Backup_State::set( APG_Backup_Prueba::ESTADO, $result );
		$state['stats'] = array_diff_key( $result, array_flip( array( 'problems', 'snapshot', 'finished' ) ) );
		if ( $v['problems'] ) {
			APG_Backup_Log::add(
				'error',
				'Restore test found problems',
				array(
					'snapshot' => $result['snapshot'],
					'problems' => count( $v['problems'] ),
					'resend'   => isset( $v['resend'] ) ? $v['resend'] : 0,
				),
				$state['run']
			);
			throw new APG_Backup_Error( 'test_failed', 'The test of the restore found problems in the backup.' );
		}
		APG_Backup_Log::add(
			'info',
			'Restore test passed',
			array(
				'snapshot' => $result['snapshot'],
				'files'    => $v['files'],
				'tables'   => $v['tables'],
				'bytes'    => $v['bytes'],
				'known'    => $result['known'],
			),
			$state['run']
		);
		return true;
	}

	/**
	 * The versions of the files of a backup that passed its test.
	 *
	 * Converting old backups one after another, each one shares almost every file with the one
	 * before: a test that read them all again took hours for each one (a NAS at home through
	 * FTPS, seen on a real site), only to read what had just been read. If that backup cannot be
	 * read (deleted since), every file is read.
	 *
	 * @param APG_Backup_Repositorio $repo  Repository.
	 * @param string                 $known ID of the backup.
	 * @param array                  $v     State of the test.
	 * @return array array( MD5 of "path|since|sha1" => true ).
	 * @throws APG_Backup_Error When the destination does not answer now.
	 */
	private static function known( APG_Backup_Repositorio $repo, $known, array &$v ) {
		$key = $repo->id() . '|' . $known;
		if ( ! isset( self::$known[ $key ] ) ) {
			self::$known[ $key ] = array();
			try {
				foreach ( $repo->snapshot_files( $known ) as $file ) {
					if ( isset( $file[5] ) && ! in_array( (string) $file[3], array( 'd', 'l' ), true ) ) {
						self::$known[ $key ][ md5( $file[0] . '|' . $file[5] . '|' . $file[4], true ) ] = true;
					}
				}
			} catch ( APG_Backup_Error $e ) {
				if ( $e->temporal() ) {
					unset( self::$known[ $key ] );
					throw $e;
				}
				self::$known[ $key ] = array();
				if ( empty( $v['known_lost'] ) ) {
					$v['known_lost'] = true;
					APG_Backup_Log::add( 'info', 'The backup tested before is no longer there: every file is read', array( 'backup' => $known ) );
				}
			}
		}
		return self::$known[ $key ];
	}

	/**
	 * Reads again, with the destination as it is now, what this destination of the test found
	 * wrong, and keeps only what is still wrong.
	 *
	 * A test can take hours, and the backups that run meanwhile move old versions to the history.
	 * The map of where each one is, taken before, then sends the test where a version no longer
	 * is: on a real shop seven files of a plugin updated during the test came out
	 * «damaged» while the backup was sound. A real fault is found again; a wrong address is not.
	 *
	 * @param APG_Backup_Repositorio $repo     Repository.
	 * @param array                  $item     What is tested of the backup.
	 * @param array                  $tables   Tables of the manifest.
	 * @param array                  $v        State of the test.
	 * @param float                  $deadline Deadline.
	 * @param int                    $done     Pieces read in this call.
	 * @return bool Whether it is finished.
	 */
	private function recheck( APG_Backup_Repositorio $repo, array $item, array $tables, array &$v, $deadline, &$done ) {
		if ( ! isset( $v['doubt'] ) ) {
			// The problems of this destination: those of the ones before it are already checked.
			$from  = isset( $v['from'] ) ? (int) $v['from'] : 0;
			$doubt = array_slice( $v['problems'], $from );
			if ( ! $doubt ) {
				return true;
			}
			$v['doubt']    = $doubt;
			$v['d']        = 0;
			$v['problems'] = array_slice( $v['problems'], 0, $from );
			$v['cur']      = null;
			$v['k']        = 0;
			APG_Backup_Restaurador::forget_moves( $v, true );
			APG_Backup_Log::add( 'info', 'The test reads again what it found wrong', array( 'problems' => count( $doubt ) ) );
			if ( ! APG_Backup_Restaurador::moves_ready( $repo, $v, $deadline ) ) {
				return false;
			}
		}
		$by_path  = array();
		$by_table = array();
		$wrong    = array_flip( array_column( $v['doubt'], 1 ) );
		foreach ( $item['files'] ? $repo->snapshot_files( $item['src'] ) : array() as $file ) {
			if ( isset( $wrong[ $file[0] ] ) ) {
				$by_path[ $file[0] ] = $file;
			}
		}
		foreach ( $tables as $i => $t ) {
			$by_table[ $t['table'] ] = $i;
		}
		$count = count( $v['doubt'] );
		while ( $v['d'] < $count ) {
			if ( $done && microtime( true ) >= $deadline ) {
				return false;
			}
			list( $kind, $what ) = $v['doubt'][ $v['d'] ];
			if ( isset( $by_path[ $what ] ) ) {
				if ( ! $this->file( $repo, $by_path[ $what ], $v, $deadline ) ) {
					return false;
				}
				$v['cur'] = null;
			} elseif ( isset( $by_table[ $what ] ) ) {
				if ( ! $this->table( $repo, $tables[ $by_table[ $what ] ], $v, $deadline ) ) {
					return false;
				}
				$v['k'] = 0;
			} else {
				$this->problem( $v, $what, $kind );
			}
			++$v['d'];
			++$done;
		}
		unset( $v['doubt'], $v['d'] );
		return true;
	}

	/**
	 * Notes a problem.
	 *
	 * @param array  $v    State of the test.
	 * @param string $what What is wrong.
	 * @param string $kind missing, damaged or size.
	 * @return void
	 */
	private function problem( array &$v, $what, $kind ) {
		if ( count( $v['problems'] ) < self::MAX_PROBLEMAS ) {
			$v['problems'][] = array( $kind, $what );
		}
	}

	/**
	 * Notes a piece that cannot be read, with the reason in the activity, and has the next backup
	 * send it again. Every one, also those that no longer fit in the list of problems.
	 *
	 * @param APG_Backup_Repositorio $repo   Repository.
	 * @param APG_Backup_Error       $e      Failure.
	 * @param array                  $v      State of the test.
	 * @param string                 $what   File or table.
	 * @param string                 $remote Path on the destination.
	 * @param string                 $since  Run that uploaded it.
	 * @return void
	 */
	private function bad( APG_Backup_Repositorio $repo, APG_Backup_Error $e, array &$v, $what, $remote, $since ) {
		// One that only failed to be read now may be sound: it is not sent again for that.
		if ( ! $e->temporal() && '' !== $since && APG_Backup_Catalogo::lost( $repo->id(), $remote, $since ) ) {
			$v['resend'] = isset( $v['resend'] ) ? $v['resend'] + 1 : 1;
		}
		if ( isset( $v['doubt'] ) && count( $v['problems'] ) < 10 ) {
			APG_Backup_Log::add(
				'warning',
				'A piece of the backup is not right on the destination',
				array(
					'what'  => $what,
					'error' => $e->getMessage(),
				)
			);
		}
		$this->problem( $v, $what, 'object_missing' === $e->codigo() ? 'missing' : 'damaged' );
	}

	/**
	 * Whether a failure is of the destination at this moment, and not of the backup: the piece is
	 * read again later, as any other job does, instead of being noted as damaged (seen on real
	 * sites, with the NAS not answering for a while). When the same piece fails three times and
	 * the destination does give the backup itself, it is that piece that cannot be read.
	 *
	 * @param APG_Backup_Repositorio $repo Repository.
	 * @param APG_Backup_Error       $e    Failure.
	 * @param array                  $v    State of the test.
	 * @param string                 $what File or table.
	 * @return bool
	 */
	private static function later( APG_Backup_Repositorio $repo, APG_Backup_Error $e, array &$v, $what ) {
		if ( ! $e->temporal() ) {
			return false;
		}
		$tries      = isset( $v['tries'] ) && $v['tries'][0] === $what ? (int) $v['tries'][1] + 1 : 1;
		$v['tries'] = array( $what, $tries );
		if ( $tries < 3 ) {
			return true;
		}
		try {
			$repo->read_snapshot( $v['items'][ $v['i'] ]['src'], true );
		} catch ( APG_Backup_Error $gone ) {
			return true;
		}
		return false;
	}

	/**
	 * Reads a file of the backup, in pieces, from where it stopped, and checks its size and
	 * its SHA-1 as a restore would. Nothing is written but a working file, deleted at the end.
	 *
	 * @param APG_Backup_Repositorio $repo     Repository.
	 * @param array                  $file     Line of the manifest.
	 * @param array                  $v        State of the test.
	 * @param float                  $deadline Deadline.
	 * @return bool Whether it is finished.
	 * @throws APG_Backup_Error When the destination does not answer now.
	 */
	private function file( APG_Backup_Repositorio $repo, array $file, array &$v, $deadline ) {
		APG_Backup_Http::trace( 'file: ' . $file[0], (int) $file[1] > MB_IN_BYTES );
		if ( empty( $v['cur'] ) ) {
			$tmp      = APG_Backup_Storage::dir( 'temp' ) . 'test-' . md5( $file[0] ) . '.part';
			$v['cur'] = array(
				'file'  => $file,
				'tmp'   => $tmp,
				'bytes' => APG_Backup_Restaurador::append( $tmp, '', 0 ),
			);
		}
		try {
			do {
				$whole = APG_Backup_Restaurador::fetch_piece( $repo, $v['cur'], APG_Backup_Restaurador::moves( $repo, (string) $v['moves_file'] ) );
				++$v['objects'];
			} while ( ! $whole && microtime( true ) < $deadline );
		} catch ( APG_Backup_Error $e ) {
			if ( 'restart_file' === $e->codigo() ) {
				$v['cur'] = null; // Its working file is gone: read again from its first piece.
				return false;
			}
			if ( self::later( $repo, $e, $v, $file[0] ) ) {
				throw $e;
			}
			wp_delete_file( $v['cur']['tmp'] );
			// Checked too, for the status: with thousands missing it looked stopped.
			if ( ! isset( $v['doubt'] ) ) {
				$v['wrong'] = isset( $v['wrong'] ) ? $v['wrong'] + 1 : 1;
			}
			$this->bad( $repo, $e, $v, $file[0], APG_Backup_Repositorio::file_path( $file[0] ), isset( $file[5] ) ? (string) $file[5] : '' );
			return true;
		}
		if ( ! $whole ) {
			return false;
		}
		wp_delete_file( $v['cur']['tmp'] );
		++$v['files'];
		$v['bytes'] += (int) $file[1];
		return true;
	}

	/**
	 * Reads every file of a table, from where it stopped: the structure must be one a restore
	 * takes, and every row must have the columns of the table.
	 *
	 * @param APG_Backup_Repositorio $repo     Repository.
	 * @param array                  $t        Line of the table.
	 * @param array                  $v        State of the test.
	 * @param float                  $deadline Deadline.
	 * @return bool Whether it is finished.
	 * @throws APG_Backup_Error When the destination does not answer now.
	 */
	private function table( APG_Backup_Repositorio $repo, array $t, array &$v, $deadline ) {
		APG_Backup_Http::trace( 'table: ' . $t['table'] );
		$files = APG_Backup_Volcado::files_of( $repo, $t );
		if ( ! $files ) {
			$this->problem( $v, $t['table'], 'missing' );
			return true;
		}
		$columns = count( (array) $t['columns'] );
		$count   = count( $files );
		$sound   = empty( $v['broken'] );
		while ( $v['k'] < $count ) {
			$piece = $files[ $v['k'] ];
			try {
				$sql = APG_Backup_Volcado::read( $repo, $t['table'], $piece, APG_Backup_Restaurador::moves( $repo, (string) $v['moves_file'] ) );
				if ( 0 === $v['k'] ) {
					// The same checks a restore makes: a structure it would refuse fails the test.
					$create = APG_Backup_Volcado::create_of( $sql );
					$create = preg_replace( '/,(\s*\n\))/', '$1', preg_replace( '/^\s*CONSTRAINT\s+`(?:[^`]|``)+`\s+FOREIGN KEY.*$\n?/mi', '', $create ) );
					APG_Backup_Restaurador::create_sql( $create, 'apgb_test' );
				} else {
					APG_Backup_Volcado::rows( $sql, $columns );
				}
				$v['bytes'] += strlen( $sql );
			} catch ( APG_Backup_Error $e ) {
				if ( self::later( $repo, $e, $v, $t['table'] ) ) {
					throw $e;
				}
				if ( $sound ) {
					$this->bad( $repo, $e, $v, $t['table'], $piece[0], $piece[1] );
				} elseif ( ! $e->temporal() && APG_Backup_Catalogo::lost( $repo->id(), $piece[0], $piece[1] ) ) {
					$v['resend'] = isset( $v['resend'] ) ? $v['resend'] + 1 : 1;
				}
				// The table is one problem, but the rest of its files is read too: the next backup
				// has to send again every one that is missing, not only the first.
				$sound       = false;
				$v['broken'] = true;
			}
			++$v['objects'];
			++$v['k'];
			if ( $v['k'] < $count && microtime( true ) >= $deadline ) {
				return false;
			}
		}
		unset( $v['broken'] );
		if ( ! $sound ) {
			return true;
		}
		++$v['tables'];
		return true;
	}
}
