<?php
/**
 * Phase of the job "free".
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Deletes from every destination the files that are made again by themselves
 * (APG_Backup_Regenerables): the versions of the histories and those of the last backup. No
 * backup is deleted and none stops being whole.
 *
 * Each version is deleted on the destination first and forgotten after: a request that dies in
 * between repeats that deletion, which does nothing the second time.
 */
final class APG_Backup_Fase_Liberar implements APG_Backup_Fase {

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 */
	public function run( array &$state, $deadline ) {
		if ( ! isset( $state['free'] ) ) {
			$state['free'] = array(
				'dests' => array_values( wp_list_pluck( APG_Backup_Destinos::all(), 'id' ) ),
				'runs'  => null,
				'files' => 0,
				'bytes' => 0,
			);
		}
		$f    = &$state['free'];
		$ours = APG_Backup_Regenerables::rules();

		while ( $f['dests'] ) {
			$dest = APG_Backup_Destinos::get( $f['dests'][0] );
			// Never used, or deleted meanwhile: nothing of it is known here.
			$id = $dest ? (string) APG_Backup_State::get( 'repo:' . $dest['id'], '' ) : '';
			if ( '' !== $id ) {
				$repo = APG_Backup_Destinos::repository( $dest, false );
				if ( null === $f['runs'] ) {
					$f['runs'] = APG_Backup_Catalogo::move_runs( $repo->id() );
				}
				while ( $f['runs'] ) {
					if ( ! $this->history( $repo, (string) $f['runs'][0], $f, $ours, $deadline ) ) {
						return false;
					}
					array_shift( $f['runs'] );
				}
				if ( ! $this->mirror( $repo, $f, $ours, $deadline ) ) {
					return false;
				}
				APG_Backup_Regenerables::space( $repo->id(), true );
			}
			array_shift( $f['dests'] );
			$f['runs'] = null;
		}
		$state['stats'] = array(
			'files' => $f['files'],
			'bytes' => $f['bytes'],
		);
		APG_Backup_Log::add( 'info', 'Space freed on the destinations', $state['stats'] );
		return true;
	}

	/**
	 * The versions a run moved to its history.
	 *
	 * @param APG_Backup_Repositorio $repo     Repository.
	 * @param string                 $run      Run.
	 * @param array                  $f        Work of the phase, changed in place.
	 * @param callable               $ours     APG_Backup_Regenerables::rules().
	 * @param float                  $deadline Deadline.
	 * @return bool Whether the run is done.
	 */
	private function history( APG_Backup_Repositorio $repo, $run, array &$f, callable $ours, $deadline ) {
		foreach ( APG_Backup_Catalogo::moves_of( $repo->id(), $run, null, true ) as $page ) {
			$gone = array();
			$late = false;
			foreach ( $page as $entry ) {
				if ( ! $ours( $entry[0] ) ) {
					continue;
				}
				if ( microtime( true ) >= $deadline ) {
					$late = true;
					break;
				}
				$repo->destino()->delete( APG_Backup_Repositorio::history_path( $entry[0], $run ) );
				$gone[] = $entry;
				++$f['files'];
				$f['bytes'] += (int) $entry[3];
			}
			APG_Backup_Catalogo::forget_moves( $repo->id(), $gone );
			if ( $late ) {
				return false;
			}
		}
		if ( ! APG_Backup_Catalogo::has_moves( $repo->id(), $run ) ) {
			// Its journals go with the last of its versions, as the retention does.
			$journals = $repo->journal_files();
			foreach ( isset( $journals[ $run ] ) ? $journals[ $run ] : array() as $file ) {
				$repo->destino()->delete( $file );
			}
		}
		return true;
	}

	/**
	 * Those of the last backup.
	 *
	 * @param APG_Backup_Repositorio $repo     Repository.
	 * @param array                  $f        Work of the phase, changed in place.
	 * @param callable               $ours     APG_Backup_Regenerables::rules().
	 * @param float                  $deadline Deadline.
	 * @return bool Whether it is done.
	 */
	private function mirror( APG_Backup_Repositorio $repo, array &$f, callable $ours, $deadline ) {
		$gone = array();
		$done = true;
		foreach ( APG_Backup_Catalogo::regenerables( $repo->id(), true ) as $row ) {
			if ( ! $ours( $row[0] ) ) {
				continue;
			}
			if ( microtime( true ) >= $deadline ) {
				$done = false;
				break;
			}
			$repo->destino()->delete( $row[0] );
			$gone[] = $row[0];
			++$f['files'];
			$f['bytes'] += (int) $row[1];
		}
		APG_Backup_Catalogo::forget_mirror( $repo->id(), $gone );
		return $done;
	}
}
