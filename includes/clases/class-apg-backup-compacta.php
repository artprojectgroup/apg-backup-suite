<?php
/**
 * Room saved on the destinations.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * At the end of a backup, what the backups made before 0.3.0 keep twice or without compressing on a
 * destination: a little after each one, never a whole job of its own, so that neither the website
 * nor the destination notices.
 *
 * - The list of every backup, compressed: that of a website with 300,000 files is 61 MB, and there
 *   is one per backup.
 * - The versions of the histories that are the same as the file of the mirror: only that one stays,
 *   and the journal of the run says so (APG_Backup_Repositorio::kept_as()).
 */
final class APG_Backup_Compacta {

	/**
	 * Seconds of each backup it takes at most.
	 */
	const TIEMPO = 40;

	/**
	 * Lists compressed after each backup.
	 */
	const LISTAS = 5;

	/**
	 * Versions looked for at once.
	 */
	const LOTE = 200;

	/**
	 * Works until the deadline.
	 *
	 * @param APG_Backup_Repositorio $repo     Repository.
	 * @param array                  $state    State of the backup.
	 * @param float                  $deadline Deadline.
	 * @return bool Whether it is finished for this backup.
	 */
	public static function run( APG_Backup_Repositorio $repo, array &$state, $deadline ) {
		if ( ! isset( $state['compact'] ) ) {
			$state['compact'] = array(
				'lists' => array_slice( $repo->plain_snapshots(), 0, self::LISTAS ),
				'up'    => array(),
				'spent' => 0,
				'files' => 0,
				'bytes' => 0,
			);
		}
		$c     = &$state['compact'];
		$start = microtime( true );
		$until = min( $deadline, $start + max( 0, self::TIEMPO - $c['spent'] ) );
		$ended = false;
		try {
			if ( $c['lists'] || APG_Backup_Catalogo::repeated( $repo->id(), 1 ) ) {
				APG_Backup_Destinos::raise( $state, $repo );
			} else {
				$ended = true;
			}
			while ( ! $ended && $c['lists'] && microtime( true ) < $until ) {
				// Until the deadline of the step: an upload half done is not left for the next backup.
				if ( ! $repo->compress_snapshot( $c['lists'][0], $c['up'], $deadline ) ) {
					return false;
				}
				$c['up'] = array();
				array_shift( $c['lists'] );
			}
			while ( ! $ended && microtime( true ) < $until ) {
				$ended = ! self::repeated( $repo, $c, $until );
			}
		} catch ( APG_Backup_Error $e ) {
			// The backup is made: this is tried again after the next one.
			APG_Backup_Log::add( 'debug', 'Room on the destination not saved now', array( 'error' => $e->getMessage() ), $state['run'] );
			$ended = true;
		}
		$c['spent'] += microtime( true ) - $start;
		if ( ! $ended && $c['spent'] < self::TIEMPO ) {
			return false;
		}
		if ( $c['files'] ) {
			APG_Backup_Log::add(
				'info',
				'Repeated files deleted from the destination',
				array(
					'files' => $c['files'],
					'bytes' => $c['bytes'],
				),
				$state['run']
			);
		}
		unset( $state['compact'] );
		return true;
	}

	/**
	 * Deletes some versions of the histories that are the same as the file of the mirror.
	 *
	 * In this order, so that a request that dies halfway leaves nothing without its file: the one of
	 * the mirror is there; the retention knows it is needed by the older backups too; the journal
	 * says which one is kept; and only then the other is deleted.
	 *
	 * @param APG_Backup_Repositorio $repo  Repository.
	 * @param array                  $c     Work, changed in place.
	 * @param float                  $until When to stop.
	 * @return bool Whether there may be more.
	 * @throws APG_Backup_Error When the destination fails.
	 */
	private static function repeated( APG_Backup_Repositorio $repo, array &$c, $until ) {
		$rows = APG_Backup_Catalogo::repeated( $repo->id(), self::LOTE );
		$runs = array();
		$size = array();
		foreach ( $rows as $row ) {
			if ( microtime( true ) >= $until ) {
				break;
			}
			if ( ! array_key_exists( $row[0], $size ) ) {
				$size[ $row[0] ] = $repo->destino()->size( $row[0] );
			}
			if ( $size[ $row[0] ] !== $row[5] ) {
				continue; // Not what the catalogue says, or no answer: this one is kept.
			}
			APG_Backup_Catalogo::extend_reach( $repo->id(), array( $row[0] => $row[4] ), $row[3] );
			$runs[ $row[2] ][] = $row;
		}
		foreach ( $runs as $run => $list ) {
			$entries = array();
			foreach ( $list as $row ) {
				$entries[] = array( $row[0], $row[1], $row[4] );
			}
			$repo->write_journal( (string) $run, (int) floor( microtime( true ) * 1000 ), $entries );
			foreach ( $list as $row ) {
				$repo->destino()->delete( APG_Backup_Repositorio::history_path( $row[0], (string) $run ) );
				APG_Backup_Catalogo::set_same( $repo->id(), $row[0], $row[1], $row[4] );
				++$c['files'];
				$c['bytes'] += $row[5];
			}
		}
		return $runs && count( $rows ) >= self::LOTE;
	}
}
