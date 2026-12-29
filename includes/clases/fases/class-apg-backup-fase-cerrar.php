<?php
/**
 * Phase of a backup: close it.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Writes the snapshot of the run: the list of every file and table it holds.
 *
 * Every snapshot is complete: a backup of the database only carries the files of the last
 * snapshot, and a backup of the files only, its tables. So any snapshot restores the whole site
 * on its own, whichever schedule made it, and deleting one never breaks another.
 */
final class APG_Backup_Fase_Cerrar implements APG_Backup_Fase {

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 */
	public function run( array &$state, $deadline ) {
		$repo = APG_Backup_Destinos::of_job( $state );

		// Already published by a request that died before saving its state: what follows the
		// publication is repeated, the snapshot is never written again.
		$published = $state['work']['list'] . '.published';
		if ( is_file( $published ) ) {
			$manifest = json_decode( (string) $repo->read_snapshot( $state['run'] ), true );
			if ( is_array( $manifest ) ) {
				self::finish( $state, $manifest );
				return true;
			}
		}
		foreach ( array( 'files', 'tables' ) as $part ) {
			if ( ! is_file( $state['work'][ $part ] ) ) {
				throw new APG_Backup_Error( 'work_lost', 'The working files of the backup are gone: it starts again.' );
			}
		}

		$files  = 'db' === $state['what'] ? null : self::read_lines( $state['work']['files'], 0 );
		$tables = 'files' === $state['what'] ? null : self::read_lines( $state['work']['tables'], 'table' );

		// A backup of some paths only (before an update): the other files come from the last
		// snapshot, so this one is complete too.
		$only = isset( $state['args']['only'] ) ? (array) $state['args']['only'] : array();
		// Read once for all that needs it: on a big website it takes hundreds of MB of memory.
		$last = null;
		if ( $only && null !== $files ) {
			$last   = self::last_manifest( $repo );
			$merged = array();
			foreach ( $last ? $last['files'] : array() as $file ) {
				if ( ! self::under( $file[0], $only ) ) {
					$merged[ $file[0] ] = $file;
				}
			}
			foreach ( $files as $file ) {
				$merged[ $file[0] ] = $file;
			}
			ksort( $merged, SORT_STRING );
			$files = array_values( $merged );
			unset( $merged );
		}

		// The part this run did not make comes from the last snapshot.
		// Only the parts this destination still receives: what it stopped receiving is not
		// carried from backup to backup.
		// What this snapshot really holds: what this run made, and what it carries from the
		// last one (only parts the destination still receives, and only those the last one
		// really had). A part configured but never backed up is not claimed.
		$receives = isset( $state['dest_parts'] ) ? (array) $state['dest_parts'] : APG_Backup_Destinos::PARTES;
		$made     = isset( $state['parts'] ) ? (array) $state['parts'] : $receives;
		$previous = ( null === $files || null === $tables || $only || array_diff( $receives, $made ) ) ? ( null === $last ? self::last_manifest( $repo ) : $last ) : null;
		unset( $last );
		// A backup of some paths (before an update) makes a whole part only with the rest of it
		// carried from the last snapshot: a plugin alone is not "the plugins".
		if ( $only ) {
			$whole = $previous ? APG_Backup_Copias::coverage( $previous ) : array();
			$made  = array_values(
				array_filter(
					$made,
					function ( $part ) use ( $whole ) {
						return 'database' === $part || in_array( $part, $whole, true );
					}
				)
			);
		}
		$inherit = $previous ? array_values( array_diff( array_intersect( APG_Backup_Copias::coverage( $previous ), $receives ), $made ) ) : array();
		if ( null === $files ) {
			$files = array();
		}
		if ( null === $tables ) {
			$tables = array();
		}
		// One line per path; what this run made wins over what is carried.
		$by_path = array();
		foreach ( $files as $file ) {
			$by_path[ $file[0] ] = $file;
		}
		foreach ( $previous && $inherit ? $previous['files'] : array() as $file ) {
			if ( ! isset( $by_path[ $file[0] ] ) && in_array( APG_Backup_Fuentes::part( $file[0] ), $inherit, true ) ) {
				$by_path[ $file[0] ] = $file;
			}
		}
		ksort( $by_path, SORT_STRING );
		$files = array_values( $by_path );
		unset( $by_path );
		if ( $previous && in_array( 'database', $inherit, true ) && ! $tables ) {
			$tables = $previous['tables'];
		}
		foreach ( $tables as $k => $table ) {
			$tables[ $k ]['crypt'] = $repo->table_sealed( (array) $table );
		}
		$parts = array_values( array_unique( array_merge( $made, $inherit ) ) );
		unset( $previous );
		// Nothing of a part the destination does not receive (the paths carried before an update).
		$files = array_values(
			array_filter(
				$files,
				function ( $file ) use ( $receives ) {
					return in_array( APG_Backup_Fuentes::part( $file[0] ), $receives, true );
				}
			)
		);
		if ( ! in_array( 'database', $receives, true ) ) {
			$tables = array();
		}

		$manifest = array(
			'format'  => 2,
			'id'      => $state['run'],
			'created' => empty( $state['created'] ) ? gmdate( 'c' ) : $state['created'],
			'type'    => $state['what'],
			'parts'   => $parts,
			'reason'  => $state['reason'],
			'note'    => isset( $state['args']['note'] ) ? (string) $state['args']['note'] : '',
			'source'  => $state['source'],
			'stats'   => $state['stats'],
			'files'   => $files,
			'tables'  => $tables,
		);
		// A conversion is a backup put before the others: what the mirror holds is never it.
		if ( ! empty( $state['back'] ) ) {
			$manifest['converted'] = true;
			( new APG_Backup_Espejo( $repo, $state ) )->flush();
		}

		$repo->write_snapshot( $state['run'], wp_json_encode( $manifest ) );
		file_put_contents( $published, '1' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Working file.

		self::finish( $state, $manifest );
		return true;
	}

	/**
	 * What follows the publication of a snapshot; repeated whole when a request died after it.
	 *
	 * @param array $state    State.
	 * @param array $manifest Manifest published.
	 * @return void
	 */
	private static function finish( array $state, array $manifest ) {
		APG_Backup_Copias::remember( $state['repo'], $manifest );
		if ( ! empty( $state['back']['lookup'] ) ) {
			APG_Backup_Catalogo::forget( $state['back']['lookup'] );
		}
		// The working files go in the next phase, once this one is saved as done.
		APG_Backup_Log::add( 'info', 'Backup finished', $state['stats'], $state['run'] );
	}

	/**
	 * Whether a path is one of some paths or inside one of them.
	 *
	 * @param string $path  Path.
	 * @param array  $roots Paths.
	 * @return bool
	 */
	private static function under( $path, array $roots ) {
		foreach ( $roots as $root ) {
			if ( $path === $root || 0 === strpos( $path, rtrim( $root, '/' ) . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reads a JSON-lines file of the run, one line per key (the last one wins: a step that died
	 * after writing a line writes it again).
	 *
	 * @param string     $file File.
	 * @param int|string $key  Key of each line that identifies it.
	 * @return array
	 */
	private static function read_lines( $file, $key ) {
		$out = array();
		if ( ! is_file( $file ) ) {
			return $out;
		}
		$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Working file.
		while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Reading lines.
			$row = json_decode( $line, true );
			if ( is_array( $row ) && isset( $row[ $key ] ) ) {
				$out[ $row[ $key ] ] = $row;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Working file.
		ksort( $out, SORT_STRING );
		return array_values( $out );
	}

	/**
	 * Manifest of the last snapshot of the repository.
	 *
	 * @param APG_Backup_Repositorio $repo Repository.
	 * @return array|null
	 */
	public static function last_manifest( APG_Backup_Repositorio $repo ) {
		// The last one made here: a converted one, put before the others, never counts.
		foreach ( array_reverse( $repo->snapshots() ) as $id ) {
			$manifest = json_decode( (string) $repo->read_snapshot( $id ), true );
			if ( is_array( $manifest ) && empty( $manifest['converted'] ) ) {
				return $manifest;
			}
		}
		return null;
	}
}
