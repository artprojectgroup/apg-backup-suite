<?php
/**
 * Phase of a backup: prepare.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * Opens (or creates) the repository of the destination, rebuilds the local catalogue from it
 * when it knows nothing of it, and sets up the working files of the run.
 */
final class APG_Backup_Fase_Preparar implements APG_Backup_Fase {


	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 * @throws APG_Backup_Error When there is no destination or it cannot be opened.
	 */
	public function run( array &$state, $deadline ) {
		$args = isset( $state['args'] ) ? (array) $state['args'] : array();
		$what = isset( $args['what'] ) && in_array( $args['what'], array( 'full', 'files', 'db' ), true ) ? $args['what'] : 'full';

		// The first time: the destinations this backup goes to, and its ID, the same in all of
		// them, so the pieces of one backup are found together when it is restored.
		if ( ! isset( $state['targets'] ) ) {
			$needed = self::needed( $what, isset( $args['only'] ) ? (array) $args['only'] : array() );
			// Kept in the state only once complete: when opening a repository fails and the step is
			// retried, a half list would leave the backup without destinations.
			$targets = array();
			$by_repo = array();
			// A backup for one destination (a migration) goes only there, switched on or not.
			$list = isset( $args['dest'] ) ? array_filter( array( APG_Backup_Destinos::get( (string) $args['dest'] ) ) ) : APG_Backup_Destinos::targets();
			// A backup of the schedule of some destinations goes only to those.
			if ( ! isset( $args['dest'] ) && ! empty( $args['dests'] ) ) {
				$only = array_map( 'strval', (array) $args['dests'] );
				$list = array_filter(
					$list,
					function ( $target ) use ( $only ) {
						return in_array( $target['id'], $only, true );
					}
				);
			}
			foreach ( $list as $target ) {
				$receives = APG_Backup_Destinos::parts( $target );
				$parts    = array_values( array_intersect( $receives, $needed ) );
				if ( ! $parts ) {
					continue;
				}
				// Two destinations on the same repository (the same folder twice) are one: their
				// parts together, one snapshot.
				$repo_id = APG_Backup_Destinos::repository( $target )->id();
				if ( isset( $by_repo[ $repo_id ] ) ) {
					$k                = $by_repo[ $repo_id ];
					$targets[ $k ][1] = array_values( array_unique( array_merge( $targets[ $k ][1], $parts ) ) );
					$targets[ $k ][2] = array_values( array_unique( array_merge( $targets[ $k ][2], $receives ) ) );
					continue;
				}
				// What it receives is fixed for the whole job, whatever is changed meanwhile.
				$by_repo[ $repo_id ] = count( $targets );
				$targets[]           = array( $target['id'], $parts, $receives, $repo_id );
			}
			$state['targets'] = $targets;
			$state['t']       = 0;
			// A conversion keeps the date of the old backup in its ID.
			$state['point']   = empty( $args['convert']['created'] ) ? self::new_point() : gmdate( 'Ymd-His', (int) strtotime( $args['convert']['created'] ) ) . '-' . strtolower( wp_generate_password( 4, false, false ) );
			$state['by_dest'] = array();
		}
		if ( ! $state['targets'] ) {
			throw new APG_Backup_Error( 'no_destination', 'There is no destination for the backups.' );
		}
		list( $dest_id, $parts ) = $state['targets'][ $state['t'] ];
		$dest                    = APG_Backup_Destinos::get( $dest_id );
		if ( ! $dest ) {
			throw new APG_Backup_Error( 'no_destination', 'A destination of this backup was deleted while it ran.' );
		}

		$repo = APG_Backup_Destinos::repository( $dest );
		if ( isset( $state['targets'][ $state['t'] ][3] ) && $repo->id() !== $state['targets'][ $state['t'] ][3] ) {
			throw new APG_Backup_Error( 'destination_changed', 'A destination of this backup was changed while it ran.' );
		}
		// GDPR: when encryption is required, what goes to a destination without it stops here,
		// whatever started the backup (by hand, a schedule, before an update or a restore).
		if ( APG_Backup_Settings::get( 'require_encryption' ) && ! APG_Backup_Destinos::encrypts( $dest ) ) {
			throw new APG_Backup_Error( 'apg_backup_needs_encryption', 'Encryption is required and the backups of this destination are not encrypted.' );
		}

		// With or without encryption, as the destination says now; the whole job goes that way.
		APG_Backup_Destinos::apply_mode( $dest, $repo );
		$state['crypt'] = $repo->seals();

		// First backup on this destination from this server (or the catalogue was lost): learn
		// what the destination already holds, so nothing that is there is uploaded again.
		if ( APG_Backup_Catalogo::empty_for( $repo->id() ) ) {
			APG_Backup_Catalogo::rebuild( $repo );
		}

		$run      = $state['point'];
		$temp     = APG_Backup_Storage::dir( 'temp' );
		$has_db   = in_array( 'database', $parts, true );
		$has_file = (bool) array_diff( $parts, array( 'database' ) );

		$state['run']   = $run;
		$state['parts'] = $parts;
		// What the destination receives: its snapshot holds all of it, what this run did not
		// make coming from its last snapshot.
		$state['dest_parts'] = isset( $state['targets'][ $state['t'] ][2] ) ? $state['targets'][ $state['t'] ][2] : APG_Backup_Destinos::parts( $dest );
		$state['what']       = $has_db && $has_file ? 'full' : ( $has_db ? 'db' : 'files' );
		$state['reason']     = isset( $args['reason'] ) ? sanitize_key( $args['reason'] ) : 'manual';
		$state['repo']       = $repo->id();
		$state['dest']       = $dest['id'];
		$state['source']     = APG_Backup_Fuentes::source();
		$state['work'] = array(
			'list'   => $temp . $run . '-files.list',
			'files'  => $temp . $run . '-files.jsonl',
			'tables' => $temp . $run . '-tables.jsonl',
		);
		// Empty from the start: a working file that is missing later was lost, never "nothing".
		foreach ( $state['work'] as $file ) {
			if ( false === file_put_contents( $file, '' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Working file.
				throw new APG_Backup_Error( 'disk_write', 'The working files of the backup cannot be written.', true );
			}
		}
		$state['stats'] = array(
			'files'       => 0,
			'bytes'       => 0,
			'files_read'  => 0,
			'bytes_read'  => 0,
			'objects_new' => 0,
			'bytes_new'   => 0,
			'moved'       => 0,
			'deleted'     => 0,
			'tables'      => 0,
			'chunks_new'  => 0,
		);

		APG_Backup_Log::add(
			'info',
			'Backup prepared',
			array(
				'what'        => $state['what'],
				'destination' => $dest['label'],
				'parts'       => $parts,
			),
			$run
		);

		return true;
	}

	/**
	 * Parts a backup needs.
	 *
	 * @param string $what full, files or db.
	 * @param array  $only Paths, for a backup of some paths only (before an update).
	 * @return array
	 */
	public static function needed( $what, array $only ) {
		$files = array( 'uploads', 'plugins', 'themes', 'rest' );
		if ( $only ) {
			$files = array();
			foreach ( $only as $path ) {
				$files[] = 'abspath' === $path ? 'rest' : APG_Backup_Fuentes::part( $path );
			}
			$files = array_values( array_unique( $files ) );
		}
		if ( 'db' === $what ) {
			return array( 'database' );
		}
		if ( 'files' === $what ) {
			return $files;
		}
		return array_merge( array( 'database' ), $files );
	}

	/**
	 * ID of a new backup: its time and four characters. The IDs are sorted as text to know which
	 * backup is newer, so one made in the same second as the last one (the backups before a bulk
	 * update take less than a second each) gets a suffix after the last suffix, never a random one
	 * that could sort before it.
	 *
	 * @return string
	 */
	private static function new_point() {
		$last = (string) APG_Backup_State::get( 'last_point', '' );
		$id   = gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 4, false, false ) );
		if ( preg_match( '/^(\d{8}-\d{6})-([a-z0-9]{4})$/', $last, $m ) && strcmp( $id, $last ) <= 0 ) {
			$next = (int) base_convert( $m[2], 36, 10 ) + wp_rand( 1, 36 );
			$id   = $next < 1679616
				? $m[1] . '-' . str_pad( base_convert( (string) $next, 10, 36 ), 4, '0', STR_PAD_LEFT )
				: gmdate( 'Ymd-His', DateTimeImmutable::createFromFormat( 'Ymd-His', $m[1], new DateTimeZone( 'UTC' ) )->getTimestamp() + 1 ) . '-0000';
		}
		APG_Backup_State::set( 'last_point', $id );
		return $id;
	}
}
