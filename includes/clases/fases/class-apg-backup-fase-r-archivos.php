<?php
/**
 * Phase of a restore: write the files.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * Writes every file of the list of work: first to a working file in the working folder (closed to
 * the web), piece by piece at the position saved in the state, and only when it has the size of
 * the backup, over the real one, in one rename. A restore cut halfway, or a full disk, never
 * leaves half a file in place.
 * Permissions and dates are those of the backup.
 *
 * Then, inside the plugins, themes and folders of uploads that were restored, the files that did
 * not exist in the backup are deleted: restoring a plugin to before an update must also remove
 * what the update added.
 */
final class APG_Backup_Fase_R_Archivos implements APG_Backup_Fase {

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 */
	public function run( array &$state, $deadline ) {
		if ( ! isset( $state['write'] ) ) {
			$state['write'] = array(
				'offset'  => 0,
				'current' => null,
				'extras'  => false,
			);
		}
		$w = &$state['write'];

		$repo    = APG_Backup_Destinos::of_job( $state );
		$moves   = APG_Backup_Restaurador::moves( $repo, (string) $state['work']['moves'] );
		$escaner = new APG_Backup_Escaner( APG_Backup_Fuentes::roots() );

		while ( microtime( true ) < $deadline ) {
			if ( null === $w['current'] ) {
				$handle = fopen( $state['work']['todo'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Working file.
				fseek( $handle, $w['offset'] );
				$line = fgets( $handle );
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Working file.
				if ( false === $line ) {
					break;
				}
				$w['offset'] += strlen( $line );
				$file         = json_decode( $line, true );
				$abs          = is_array( $file ) ? $escaner->safe( $file[0] ) : null;
				if ( null === $abs ) {
					continue;
				}
				$origin = isset( $state['origin'] ) ? $state['origin'] : 'restore';
				if ( 'd' === $file[3] ) {
					if ( null === APG_Backup_Escritura::folder( $abs, $origin ) ) {
						APG_Backup_Escritura::refuse( $state, $abs, $origin, true );
					}
					continue;
				}
				// The plan has only what the filter allowed; it is asked again (it may have
				// changed since), before anything is fetched or made for it.
				if ( ! APG_Backup_Escritura::allowed( $abs, $origin ) ) {
					APG_Backup_Escritura::refuse( $state, $abs, $origin );
					continue;
				}
				wp_mkdir_p( dirname( $abs ) );
				$w['current'] = array(
					'file'  => $file,
					'abs'   => $abs,
					'tmp'   => APG_Backup_Restaurador::temp_for( $abs, APG_Backup_Storage::dir( 'restore' ) ),
					'bytes' => 0,
				);
				APG_Backup_Restaurador::append( $w['current']['tmp'], '', 0 );
			}

			$cur = &$w['current'];
			if ( empty( $cur['whole'] ) ) {
				// Piece by piece, at the position confirmed in the state: a piece written by a
				// step that died before saving is cut, never added twice.
				$before = (int) $cur['bytes'];
				try {
					$whole = APG_Backup_Restaurador::fetch_piece( $repo, $cur, $moves );
				} catch ( APG_Backup_Error $e ) {
					if ( 'restart_file' !== $e->codigo() ) {
						throw $e;
					}
					$cur['bytes'] = APG_Backup_Restaurador::append( $cur['tmp'], '', 0 );
					continue;
				}
				$state['stats']['bytes_fetched'] += (int) $cur['bytes'] - $before;
				$cur['whole']                     = $whole;
				continue;
			}

			// Whole: in place.
			$tmp = $cur['tmp'];
			// Its working file is gone: put in place by a request that died before saving, or
			// lost. Downloaded again from its first piece.
			clearstatcache( true, $tmp );
			if ( ! is_file( $tmp ) ) {
				$cur['whole'] = false;
				$cur['bytes'] = APG_Backup_Restaurador::append( $tmp, '', 0 );
				continue;
			}
			if ( preg_match( '/^[0-7]{3,4}$/', (string) $cur['file'][3] ) ) {
				APG_Backup_Escritura::mode( $cur['abs'], octdec( $cur['file'][3] ), $tmp );
			}
			@touch( $tmp, (int) $cur['file'][2] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_touch -- The date of the file in the backup; some hosts forbid it.
			$origin = isset( $state['origin'] ) ? $state['origin'] : 'restore';
			if ( APG_Backup_Escritura::put( $tmp, $cur['abs'], (int) $cur['file'][1], $origin ) ) {
				++$state['stats']['files_written'];
			} else {
				APG_Backup_Escritura::refuse( $state, $cur['abs'], $origin );
			}
			unset( $cur );
			$w['current'] = null;
		}

		if ( null !== $w['current'] || microtime( true ) >= $deadline ) {
			return false;
		}

		if ( ! $w['extras'] ) {
			$this->delete_extras( $state, $escaner );
			$w['extras'] = true;
		}
		return true;
	}

	/**
	 * Whether a folder above a path is excluded (a file inside an excluded cache folder).
	 *
	 * @param string             $path   Path.
	 * @param APG_Backup_Escaner $reglas Scanner with the exclusions.
	 * @return bool
	 */
	private function under_excluded( $path, APG_Backup_Escaner $reglas ) {
		$parts = explode( '/', $path );
		while ( count( $parts ) > 1 ) {
			array_pop( $parts );
			if ( $reglas->excluded( implode( '/', $parts ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Deletes, inside the plugins, themes and folders of uploads restored, the files that the
	 * backup did not have.
	 *
	 * @param array              $state   State.
	 * @param APG_Backup_Escaner $escaner Scanner with the roots.
	 * @return void
	 */
	private function delete_extras( array &$state, APG_Backup_Escaner $escaner ) {
		$folders = array();
		$kept    = array();
		$whole   = array_values(
			array_filter(
				(array) $state['args']['files'],
				function ( $item ) {
					return 0 !== strpos( $item, 'path:' );
				}
			)
		);
		$handle  = fopen( $state['work']['plan'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Working file.
		while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Reading lines.
			$file = json_decode( $line, true );
			if ( ! is_array( $file ) ) {
				continue;
			}
			$kept[ $file[0] ] = true;
			// A file chosen alone ("path:") never empties the rest of its plugin or folder.
			if ( ! APG_Backup_Restauracion::file_selected( $file[0], $whole ) ) {
				continue;
			}
			if ( preg_match( '#^((?:content/)?plugins/[^/]+|content/themes/[^/]+|(?:content/)?uploads/(?:\d{4}|sites/\d+))(/|$)#', $file[0], $m ) ) {
				$folders[ $m[1] ] = true;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Working file.

		$origin = isset( $state['origin'] ) ? $state['origin'] : 'restore';

		// What the backups exclude was never in them: it is not "extra", it stays.
		$reglas = new APG_Backup_Escaner( APG_Backup_Fuentes::roots(), APG_Backup_Fuentes::exclusions() );

		foreach ( array_keys( $folders ) as $folder ) {
			$base = $escaner->safe( $folder );
			if ( ! $base || ! is_dir( $base ) ) {
				continue;
			}
			$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $items as $item ) {
				$path = $folder . substr( str_replace( '\\', '/', $item->getPathname() ), strlen( rtrim( $base, '/' ) ) );
				if ( isset( $kept[ $path ] ) || $reglas->excluded( $path ) || $this->under_excluded( $path, $reglas ) ) {
					continue;
				}
				// A path the filter refuses is never touched: neither written nor deleted.
				if ( ! APG_Backup_Escritura::allowed( $item->getPathname(), $origin, $item->isDir() && ! $item->isLink() ) ) {
					continue;
				}
				if ( $item->isDir() && ! $item->isLink() ) {
					@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Only when empty.
				} else {
					wp_delete_file( $item->getPathname() );
					++$state['stats']['files_deleted'];
				}
			}
		}
	}
}
