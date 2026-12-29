<?php
/**
 * Phase of a restore: compare with what there is now.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Finds what really has to be written. A file of the selection whose content on disk is the one
 * of the backup (same size, same objects) is left alone; a table whose every block has the
 * fingerprint of the backup too. The rest goes to the list of work, and the objects it needs to
 * the list of objects to fetch.
 */
final class APG_Backup_Fase_R_Comparar implements APG_Backup_Fase {

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 */
	public function run( array &$state, $deadline ) {
		if ( ! isset( $state['compare'] ) ) {
			$state['compare'] = array(
				'offset' => 0,
				'tables' => false,
				'todo'   => 0,
			);
		}
		$c = &$state['compare'];

		$escaner = new APG_Backup_Escaner( APG_Backup_Fuentes::roots() );
		$handle  = fopen( $state['work']['plan'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Working file.
		fseek( $handle, $c['offset'] );

		$todo = '';
		while ( microtime( true ) < $deadline ) {
			$line = fgets( $handle );
			if ( false === $line ) {
				break;
			}
			$c['offset'] += strlen( $line );
			$file         = json_decode( $line, true );
			$abs          = is_array( $file ) ? $escaner->safe( $file[0] ) : null;
			if ( null === $abs ) {
				continue;
			}

			if ( 'd' === $file[3] ) {
				if ( ! is_dir( $abs ) ) {
					$todo .= $line;
				}
				continue;
			}
			if ( 'l' === $file[3] ) {
				continue; // Links are not restored: they may point anywhere on the old server.
			}

			if ( $this->same( $abs, $file ) ) {
				// Same content: only the permissions may need putting back.
				if ( preg_match( '/^[0-7]{3,4}$/', (string) $file[3] ) && ( fileperms( $abs ) & 0777 ) !== octdec( $file[3] ) ) {
					APG_Backup_Escritura::mode( $abs, octdec( $file[3] ) );
				}
				++$state['stats']['files_same'];
				continue;
			}
			$todo .= $line;
		}
		$ended = false === fgets( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Working file.

		// After what the saved state confirms: a step that died after writing is never counted twice.
		$c['todo'] = APG_Backup_Storage::write( $state['work']['todo'], $todo, isset( $c['todo'] ) ? $c['todo'] : 0 );

		if ( ! $ended ) {
			return false;
		}

		// Tables: the whole list in one go (one query per table).
		if ( ! $c['tables'] ) {
			$tables = APG_Backup_Storage::read_json( $state['work']['tables'] );
			$keep   = array();
			foreach ( (array) $tables as $table ) {
				// In a migration the rows change on the way: an equal table is not "the same".
				if ( empty( $state['migrate'] ) && $this->table_same( $table ) ) {
					++$state['stats']['tables_same'];
					continue;
				}
				$keep[] = $table;
			}
			APG_Backup_Storage::write( $state['work']['tables'], wp_json_encode( $keep ) );
			$c['tables'] = true;
		}

		APG_Backup_Log::add(
			'info',
			'Restore compared',
			array(
				'files_same'  => $state['stats']['files_same'],
				'tables_same' => $state['stats']['tables_same'],
			),
			$state['run']
		);
		return true;
	}

	/**
	 * Whether a file of the website is the one of the backup: by its SHA-1, or, for a file the
	 * backup has none of (too big to read twice, or changed while it was uploaded), by its size
	 * and date.
	 *
	 * @param string $abs  Absolute path.
	 * @param array  $file Line of the manifest.
	 * @return bool
	 */
	private function same( $abs, array $file ) {
		clearstatcache( true, $abs );
		if ( ! is_file( $abs ) || filesize( $abs ) !== (int) $file[1] ) {
			return false;
		}
		if ( empty( $file[4] ) ) {
			return (int) filemtime( $abs ) === (int) $file[2];
		}
		return @sha1_file( $abs ) === $file[4]; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable: not the same.
	}

	/**
	 * Whether a table is now as in the backup.
	 *
	 * @param array $table Line of the table in the manifest.
	 * @return bool
	 */
	private function table_same( array $table ) {
		// A damaged one is not read to compare it: that is what stops the database.
		if ( '' !== APG_Backup_Tablas::why_bad( $table['table'] ) ) {
			return false;
		}
		$db = APG_Backup_Fuentes::conn( $table['table'] );
		// The structure first: a column or an index added since the backup must go back too.
		$suppress = $db->suppress_errors( true );
		$create   = $db->get_row( 'SHOW CREATE TABLE ' . APG_Backup_Volcado::q( APG_Backup_Fuentes::real_table( $table['table'] ) ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted.
		$db->suppress_errors( $suppress );
		if ( ! $create || ! isset( $table['structure'][0] ) || sha1( APG_Backup_Fase_Bd::create_of( (string) $create[1], APG_Backup_Fuentes::real_table( $table['table'] ), $table['table'] ) ) !== $table['structure'][0] ) {
			return false;
		}
		$now = APG_Backup_Fase_Bd::fingerprints( $table['table'], $table['columns'], $table['col'], $table['step'], isset( $table['out'] ) ? array_values( array_filter( (array) $table['out'], 'is_string' ) ) : array() );
		if ( null === $now ) {
			return false;
		}
		$then = array();
		foreach ( $table['blocks'] as $block ) {
			$then[ (string) $block[0] ] = $block[1];
		}
		ksort( $now );
		ksort( $then );
		return $now === $then;
	}
}
