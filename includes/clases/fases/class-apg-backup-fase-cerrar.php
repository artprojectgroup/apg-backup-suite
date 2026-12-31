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
			self::finish( $state, $repo->snapshot_head( $state['run'] ) );
			return true;
		}
		foreach ( array( 'files', 'tables' ) as $part ) {
			if ( ! is_file( $state['work'][ $part ] ) ) {
				throw new APG_Backup_Error( 'work_lost', 'The working files of the backup are gone: it starts again.' );
			}
		}

		// The list is put together on the disk: that of a big website takes hundreds of MB in memory.
		$out = $state['work']['list'] . '.snapshot';
		if ( empty( $state['close'] ) || ! is_file( $out ) ) {
			$this->put_together( $repo, $state, $out );
			$state['close'] = true;
			$state['up']    = array();
		}
		APG_Backup_Destinos::raise( $state, $repo );
		if ( ! $repo->write_snapshot_file( $state['run'], $out, $state['up'], $deadline ) ) {
			return false;
		}
		file_put_contents( $published, '1' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Working file.

		self::finish( $state, $repo->snapshot_head( $state['run'] ) );
		wp_delete_file( $out );
		unset( $state['close'], $state['up'] );
		return true;
	}

	/**
	 * Writes the manifest of the backup in a file: what this run made and, of the last snapshot,
	 * what it did not make.
	 *
	 * @param APG_Backup_Repositorio $repo  Repository.
	 * @param array                  $state State.
	 * @param string                 $out   File.
	 * @return void
	 * @throws APG_Backup_Error When the disk is full.
	 */
	private function put_together( APG_Backup_Repositorio $repo, array $state, $out ) {
		$files  = 'db' === $state['what'] ? null : self::index( $state['work']['files'] );
		$tables = 'files' === $state['what'] ? null : self::read_lines( $state['work']['tables'], 'table' );

		// A backup of some paths only (before an update): the other files come from the last
		// snapshot, so this one is complete too.
		$only = isset( $state['args']['only'] ) ? (array) $state['args']['only'] : array();
		$rest = $only && null !== $files;

		// The part this run did not make comes from the last snapshot.
		// Only the parts this destination still receives: what it stopped receiving is not
		// carried from backup to backup.
		// What this snapshot really holds: what this run made, and what it carries from the
		// last one (only parts the destination still receives, and only those the last one
		// really had). A part configured but never backed up is not claimed.
		$receives = isset( $state['dest_parts'] ) ? (array) $state['dest_parts'] : APG_Backup_Destinos::PARTES;
		$made     = isset( $state['parts'] ) ? (array) $state['parts'] : $receives;
		$previous = null === $files || null === $tables || $only || array_diff( $receives, $made ) ? self::last_manifest( $repo ) : null;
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
		if ( null === $tables ) {
			$tables = array();
		}
		if ( $previous && in_array( 'database', $inherit, true ) && ! $tables ) {
			$tables = $previous['tables'];
		}
		foreach ( $tables as $k => $table ) {
			$tables[ $k ]['crypt'] = $repo->table_sealed( (array) $table );
		}
		if ( ! in_array( 'database', $receives, true ) ) {
			$tables = array();
		}

		$manifest = array(
			'format'  => 2,
			'id'      => $state['run'],
			'created' => empty( $state['created'] ) ? gmdate( 'c' ) : $state['created'],
			'type'    => $state['what'],
			'parts'   => array_values( array_unique( array_merge( $made, $inherit ) ) ),
			'reason'  => $state['reason'],
			'note'    => isset( $state['args']['note'] ) ? (string) $state['args']['note'] : '',
			'source'  => $state['source'],
			'stats'   => $state['stats'],
			'files'   => array(),
			'tables'  => $tables,
		);
		// A conversion is a backup put before the others: what the mirror holds is never it.
		if ( ! empty( $state['back'] ) ) {
			$manifest['converted'] = true;
			( new APG_Backup_Espejo( $repo, $state ) )->flush();
		}

		// What the last one had and is carried; what this run made wins over it.
		$carried = $previous && ( $rest || $inherit ) ? $this->carried( $repo, $previous['id'], $rest ? $only : null, $inherit ) : array();
		$json    = explode( '"files":[]', (string) wp_json_encode( $manifest ), 2 );
		$handle  = fopen( $out, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Working file.
		$ok      = $handle && 2 === count( $json ) && self::add( $handle, $json[0] . '"files":[' );
		$n       = 0;
		foreach ( $ok ? self::merge( null === $files ? array() : $files, $state['work']['files'], $carried ) : array() as $path => $line ) {
			// Nothing of a part the destination does not receive (the paths carried before an update).
			if ( in_array( APG_Backup_Fuentes::part( (string) $path ), $receives, true ) ) {
				$ok = self::add( $handle, ( $n ? ',' : '' ) . $line ) && $ok;
				++$n;
			}
		}
		$ok = $ok && self::add( $handle, ']' . $json[1] );
		$ok = $handle && fclose( $handle ) && $ok; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Working file.
		if ( ! $ok ) {
			wp_delete_file( $out );
			throw new APG_Backup_Error( 'disk_full', 'The list of the backup cannot be written whole (disk full or over quota).' );
		}
	}

	/**
	 * Writes a text whole.
	 *
	 * @param resource $handle File.
	 * @param string   $text   Text.
	 * @return bool
	 */
	private static function add( $handle, $text ) {
		return strlen( $text ) === (int) fwrite( $handle, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Working file.
	}

	/**
	 * The files of the last snapshot that this one carries, in its order: by path.
	 *
	 * @param APG_Backup_Repositorio $repo    Repository.
	 * @param string                 $id      ID of the last snapshot.
	 * @param array|null             $only    Paths this run backed up, whose rest is carried whole (null: none).
	 * @param array                  $inherit Parts carried whole.
	 * @return Generator Path => line, in JSON.
	 */
	private function carried( APG_Backup_Repositorio $repo, $id, $only, array $inherit ) {
		// They have always been written in order; if some were not, they are put in it here.
		$last   = null;
		$sorted = true;
		foreach ( $repo->snapshot_files( $id ) as $file ) {
			if ( null !== $last && strcmp( $last, (string) $file[0] ) >= 0 ) {
				$sorted = false;
				break;
			}
			$last = (string) $file[0];
		}
		$list = $repo->snapshot_files( $id );
		if ( ! $sorted ) {
			$list = array_column( iterator_to_array( $list, false ), null, 0 );
			ksort( $list, SORT_STRING );
		}
		foreach ( $list as $file ) {
			if ( ( null !== $only && ! self::under( $file[0], $only ) ) || ( $inherit && in_array( APG_Backup_Fuentes::part( $file[0] ), $inherit, true ) ) ) {
				yield $file[0] => (string) wp_json_encode( $file );
			}
		}
	}

	/**
	 * Two lists of files in one, by path.
	 *
	 * @param array    $index   Files of this run: path => where its line is in the file.
	 * @param string   $source  File with their lines.
	 * @param iterable $carried Files carried: path => line, by path.
	 * @return Generator Path => line, in JSON.
	 */
	private static function merge( array $index, $source, $carried ) {
		$handle = $index ? fopen( $source, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Working file.
		$read   = function ( $at ) use ( $handle ) {
			fseek( $handle, $at );
			return rtrim( (string) fgets( $handle ), "\r\n" );
		};
		$path   = key( $index );
		foreach ( $carried as $old => $line ) {
			while ( null !== $path && strcmp( (string) $path, (string) $old ) < 0 ) {
				yield $path => $read( current( $index ) );
				next( $index );
				$path = key( $index );
			}
			if ( null !== $path && (string) $path === (string) $old ) {
				continue; // This run made it: its turn comes with the next one, or after the last.
			}
			yield $old => $line;
		}
		while ( null !== $path ) {
			yield $path => $read( current( $index ) );
			next( $index );
			$path = key( $index );
		}
		if ( $handle ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Working file.
		}
	}

	/**
	 * Where the line of each file is in the list of the run, by path (the last one wins, as in
	 * read_lines()).
	 *
	 * @param string $file File.
	 * @return array Path => position.
	 */
	private static function index( $file ) {
		$out    = array();
		$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Working file.
		$at     = 0;
		while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Reading lines.
			$row = json_decode( $line, true );
			if ( is_array( $row ) && isset( $row[0] ) ) {
				$out[ $row[0] ] = $at;
			}
			$at += strlen( $line );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Working file.
		ksort( $out, SORT_STRING );
		return $out;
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
	 * Manifest of the last snapshot of the repository, without its files (snapshot_files()).
	 *
	 * @param APG_Backup_Repositorio $repo Repository.
	 * @return array|null
	 */
	public static function last_manifest( APG_Backup_Repositorio $repo ) {
		// The last one made here: a converted one, put before the others, never counts.
		foreach ( array_reverse( $repo->snapshots() ) as $id ) {
			$manifest = APG_Backup_Copias::head( $repo, $id );
			if ( empty( $manifest['converted'] ) ) {
				return $manifest;
			}
		}
		return null;
	}
}
