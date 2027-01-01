<?php
/**
 * Phase of a backup: delete the old backups.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Deletes the backups the retention settings no longer keep, and then the versions in history/
 * that no backup kept needs any more (D-024).
 *
 * A version uploaded by the run C and moved to the history by the run T was the one in use from
 * C until T: only the backups S with C ≤ S < T have it (or from an older backup a conversion put
 * before C with that same version: its reach). When none of them is kept, it goes. The mirror is
 * never touched: it is the last backup.
 *
 * Once a week it also checks a sample of the mirror against the catalogue.
 */
final class APG_Backup_Fase_Retener implements APG_Backup_Fase {

	/**
	 * Files of the sample checked once a week.
	 */
	const MUESTRA = 3;

	/**
	 * Biggest file of the sample read whole.
	 */
	const MUESTRA_MAX = 8388608;

	/**
	 * Backups a test is reading or waiting to read: the test running or parked, and the first
	 * backup after the switch while its test is pending.
	 *
	 * @return string[]
	 */
	private static function tested_snapshots() {
		$ids = array();
		foreach ( array( APG_Backup_Runner::current(), APG_Backup_Runner::parked() ) as $job ) {
			if ( is_array( $job ) && isset( $job['type'] ) && 'verify' === $job['type'] && ! empty( $job['state']['args']['snapshot'] ) ) {
				$ids[] = (string) $job['state']['args']['snapshot'];
			}
		}
		$switch = APG_Backup_Relevo::state();
		if ( $switch && 'verify' === $switch['phase'] && ! empty( $switch['backup'] ) ) {
			$ids[] = (string) $switch['backup'];
		}
		return $ids;
	}

	/**
	 * Some backups and those their parts come from: a backup of the database alone is tested, and
	 * restored, with the files of the one before it. That one was deleted while the test waited,
	 * and the test failed for want of it (seen on a real site).
	 *
	 * @param string[] $ids IDs of the backups.
	 * @return string[]
	 */
	private static function with_sources( array $ids ) {
		$all = $ids;
		foreach ( array_unique( $ids ) as $id ) {
			$all = array_merge( $all, array_values( APG_Backup_Copias::sources_at( $id ) ) );
		}
		return array_values( array_unique( $all ) );
	}

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 */
	public function run( array &$state, $deadline ) {
		// A conversion set aside for this backup has versions on the destination that no backup
		// kept names yet (its history, and those it shares with the backup after it): nothing is
		// deleted until it ends. The next backup does it.
		$parked = APG_Backup_Runner::parked();
		if ( ! isset( $state['retain'] ) && $parked && isset( $parked['type'] ) && 'convert' === $parked['type'] ) {
			APG_Backup_Log::add( 'info', 'Old backups are not deleted while a conversion waits for this backup: the next one does it', array(), $state['run'] );
			return true;
		}

		$repo = APG_Backup_Destinos::of_job( $state );

		if ( ! isset( $state['retain'] ) ) {
			$keep = (array) APG_Backup_State::get( 'keep:' . $repo->id(), array() );
			$used = array();
			// The backup a test is about to read: a backup before an update parks the test and
			// runs first, and its retention deleted the backup the test then did not find (seen on
			// a real site, where the switch took it for a failed test and kept the old plugin on).
			$used = array_merge( $used, self::tested_snapshots() );
			// The backup a restore is about to put back is never deleted by the backup made before it.
			// Nor those of the rest of the chain, when each part comes from a different one.
			if ( ! empty( $state['args']['then']['snapshot'] ) ) {
				$then = (array) $state['args']['then'];
				foreach ( array_merge( array( $then ), isset( $then['chain'] ) ? (array) $then['chain'] : array() ) as $item ) {
					$used[] = (string) $item['snapshot'];
				}
			}
			$keep = array_merge( $keep, self::with_sources( $used ) );
			$list = array();
			foreach ( $repo->snapshots() as $id ) {
				$list[] = array( $id, self::time_of( $id ), in_array( $id, $keep, true ) );
			}
			$delete = APG_Backup_Retencion::to_delete( $list, APG_Backup_Settings::all(), time() );
			$delete = array_merge( $delete, self::over_space( $repo, $list, $delete, $keep, $state['run'] ) );
			$weekly = time() - (int) APG_Backup_State::get( 'sweep:' . $repo->id(), 0 ) > WEEK_IN_SECONDS;
			foreach ( $delete as $id ) {
				$repo->delete_snapshot( $id );
			}
			APG_Backup_Copias::forget( $repo->id(), $delete );
			$state['retain'] = array(
				'deleted' => $delete,
				// The histories are gone through when a backup was deleted, and once a week anyway
				// (a run that died after moving versions no backup ever needed).
				'runs'    => $delete || $weekly ? APG_Backup_Catalogo::move_runs( $repo->id() ) : array(),
				'kept'    => $repo->snapshots(),
				'weekly'  => $weekly,
				'gone'    => 0,
			);
		}
		$r = &$state['retain'];
		if ( ! empty( $r['pruned'] ) ) {
			return APG_Backup_Compacta::run( $repo, $state, $deadline );
		}

		while ( $r['runs'] ) {
			if ( microtime( true ) >= $deadline ) {
				return false;
			}
			if ( $this->prune_run( $repo, $r, (string) $r['runs'][0], $deadline ) ) {
				array_shift( $r['runs'] );
			}
		}

		if ( $r['weekly'] ) {
			APG_Backup_State::set( 'sweep:' . $repo->id(), time() );
			// The list of this website, as the destination has it: backups deleted there by other
			// means leave it.
			$there = array_flip( $r['kept'] );
			$gone  = array();
			foreach ( APG_Backup_Copias::all( $repo->id() ) as $item ) {
				if ( ! isset( $there[ $item['id'] ] ) ) {
					$gone[] = $item['id'];
				}
			}
			if ( $gone ) {
				APG_Backup_Copias::forget( $repo->id(), $gone );
			}
			if ( APG_Backup_Settings::get( 'verify_weekly' ) ) {
				self::sample( $repo, $state['run'] );
			}
			$r['weekly'] = false;
		}
		APG_Backup_Destinos::settle( APG_Backup_Destinos::get( (string) $state['dest'] ), $repo, $r['kept'] );
		APG_Backup_Regenerables::space( $repo->id(), true );

		if ( $r['deleted'] || $r['gone'] ) {
			$state['stats']['deleted_snapshots'] = count( $r['deleted'] );
			$state['stats']['deleted_versions']  = (int) $r['gone'];
			APG_Backup_Log::add(
				'info',
				'Old backups deleted',
				array(
					'snapshots' => $r['deleted'],
					'versions'  => (int) $r['gone'],
				),
				$state['run']
			);
		}
		$r['pruned'] = true;
		return APG_Backup_Compacta::run( $repo, $state, $deadline );
	}

	/**
	 * Backups to delete on top of the rules so the destination keeps under the space limit.
	 *
	 * @param APG_Backup_Repositorio $repo   Repository.
	 * @param array                  $list   Backups: array( id, time, kept forever ).
	 * @param array                  $delete IDs the rules already delete.
	 * @param array                  $keep   IDs never deleted.
	 * @param string                 $run    Run, for the log.
	 * @return array IDs.
	 */
	private static function over_space( APG_Backup_Repositorio $repo, array $list, array $delete, array $keep, $run ) {
		$limit = (int) APG_Backup_Settings::get( 'max_space_gb' ) * GB_IN_BYTES;
		if ( $limit <= 0 ) {
			return array();
		}
		$left                 = array_diff( array_column( $list, 0 ), $delete );
		$space                = APG_Backup_Catalogo::space( $repo->id() );
		list( $more, $after ) = APG_Backup_Retencion::by_space( $left, $keep, APG_Backup_Catalogo::move_groups( $repo->id() ), $space[0], $limit );
		if ( $after > $limit ) {
			APG_Backup_Log::add(
				'warning',
				'The backups take more than the space limit and no more can be deleted',
				array(
					'used'  => size_format( $after ),
					'limit' => size_format( $limit ),
				),
				$run
			);
		}
		return $more;
	}

	/**
	 * Deletes the versions a run moved to its history that no backup kept needs.
	 *
	 * @param APG_Backup_Repositorio $repo     Repository.
	 * @param array                  $r        Work of the phase, changed in place.
	 * @param string                 $run      Run that moved them.
	 * @param float                  $deadline Deadline.
	 * @return bool Whether the run is done.
	 */
	private function prune_run( APG_Backup_Repositorio $repo, array &$r, $run, $deadline ) {
		// Asked once per run, and kept while it takes several steps.
		if ( ! isset( $r['unused'] ) || $run !== $r['unused'][0] ) {
			$unused = array();
			foreach ( APG_Backup_Catalogo::reaches( $repo->id(), $run ) as $reach ) {
				if ( ! self::needed( $r['kept'], $reach, $run ) ) {
					$unused[] = $reach;
				}
			}
			$r['unused'] = array( $run, $unused );
		}
		foreach ( APG_Backup_Catalogo::moves_of( $repo->id(), $run, $r['unused'][1] ) as $page ) {
			$gone = array();
			$late = false;
			foreach ( $page as $entry ) {
				if ( microtime( true ) >= $deadline ) {
					$late = true;
					break;
				}
				if ( ! $entry[4] ) { // With another one kept for it, there is nothing there.
					$repo->destino()->delete( APG_Backup_Repositorio::history_path( $entry[0], $run ) );
				}
				$gone[] = $entry;
			}
			APG_Backup_Catalogo::forget_moves( $repo->id(), $gone );
			$r['gone'] += count( $gone );
			if ( $late ) {
				return false;
			}
		}
		unset( $r['unused'] );

		// Its journals go with the last of its versions: nothing they name is left.
		if ( ! APG_Backup_Catalogo::has_moves( $repo->id(), $run ) ) {
			$journals = $repo->journal_files();
			foreach ( isset( $journals[ $run ] ) ? $journals[ $run ] : array() as $file ) {
				$repo->destino()->delete( $file );
			}
		}
		return true;
	}

	/**
	 * Whether a backup kept has a version that backups have from $since (its reach) and that
	 * $run moved: one of them is at or after $since and before $run.
	 *
	 * @param array  $kept  IDs of the backups kept, sorted.
	 * @param string $since Run that uploaded the version.
	 * @param string $run   Run that moved it.
	 * @return bool
	 */
	public static function needed( array $kept, $since, $run ) {
		$lo = 0;
		$hi = count( $kept );
		while ( $lo < $hi ) {
			$mid = ( $lo + $hi ) >> 1;
			if ( strcmp( $kept[ $mid ], $since ) < 0 ) {
				$lo = $mid + 1;
			} else {
				$hi = $mid;
			}
		}
		return $lo < count( $kept ) && strcmp( $kept[ $lo ], $run ) < 0;
	}

	/**
	 * Checks a few files of the mirror: that they are there, and that their content is the one
	 * the catalogue knows (a file by its SHA-1, a piece of the database by opening it).
	 *
	 * @param APG_Backup_Repositorio $repo Repository.
	 * @param string                 $run  Run, for the log.
	 * @return void
	 */
	private static function sample( APG_Backup_Repositorio $repo, $run ) {
		$missing = 0;
		$damaged = 0;
		$sample  = APG_Backup_Catalogo::sample( $repo->id(), self::MUESTRA, self::MUESTRA_MAX );
		foreach ( $sample as $row ) {
			try {
				$data = $repo->destino()->get_contents( $row[0] );
				if ( null === $data ) {
					++$missing;
					APG_Backup_Catalogo::lost( $repo->id(), $row[0], $row[3] ); // The next backup sends it again.
				} elseif ( 0 === strpos( $row[0], 'database/' ) ) {
					if ( preg_match( '#^database/([^/]+)/([^/]+)\.sql\.gz(\.crypt)?$#', $row[0], $m ) ) {
						$repo->open_db( $data, $m[1], $m[2], ! empty( $m[3] ) );
					}
				} elseif ( '' !== $row[2] && sha1( $data ) !== $row[2] ) {
					++$damaged;
					APG_Backup_Catalogo::lost( $repo->id(), $row[0], $row[3] );
				}
			} catch ( APG_Backup_Error $e ) {
				if ( $e->temporal() ) {
					// The destination does not answer now, which says nothing of the backups: no
					// alert, and they are looked at again after the next one.
					APG_Backup_Log::add( 'warning', 'The backups on the destination could not be checked now', array( 'code' => $e->codigo() ), $run );
					return;
				}
				++$damaged;
				APG_Backup_Catalogo::lost( $repo->id(), $row[0], $row[3] );
			}
		}
		APG_Backup_State::set( 'verified:' . $repo->id(), array( time(), $missing, $damaged ) );
		if ( $missing || $damaged ) {
			APG_Backup_Log::add(
				'error',
				'The backups on the destination are damaged',
				array(
					'missing_files' => $missing,
					'damaged_files' => $damaged,
				),
				$run
			);
			APG_Backup_Informes::alert( 'damaged', array( $missing, $damaged ) );
		} else {
			APG_Backup_Log::add( 'info', 'Backups on the destination checked', array( 'sample' => count( $sample ) ), $run );
		}
	}

	/**
	 * Time of a snapshot from its ID.
	 *
	 * @param string $id ID.
	 * @return int
	 */
	public static function time_of( $id ) {
		$date = DateTimeImmutable::createFromFormat( 'Ymd-His', substr( $id, 0, 15 ), new DateTimeZone( 'UTC' ) );
		return $date ? $date->getTimestamp() : 0;
	}
}
