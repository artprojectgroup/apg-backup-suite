<?php
/**
 * Phase of an export: the whole of it.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * Writes the files of the backup into a tar.gz and its tables into an sql.gz, object by object,
 * and packs both into the ZIP. Each step appends a new gzip member (a .gz of several members is
 * one valid .gz) and notes how long each file was when it closed it: a step cut in the middle is
 * cut off on the next one, which goes on from the last object written whole.
 */
final class APG_Backup_Fase_Exportar implements APG_Backup_Fase {

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 * @throws APG_Backup_Error When it cannot go on.
	 */
	public function run( array &$state, $deadline ) {
		if ( ! isset( $state['x'] ) ) {
			$this->plan( $state );
		}
		$x = &$state['x'];
		unset( $x['moves'] ); // Kept here before: see APG_Backup_Restaurador::moves().
		// Every call moves on at least one piece, whatever the time left: a step never ends
		// where it started.
		while ( $x['i'] < count( $x['items'] ) ) {
			if ( ! $this->item( $x, $x['items'][ $x['i'] ], $deadline ) ) {
				return false;
			}
			++$x['i'];
			$x['f'] = 0;
			$x['o'] = 0;
			$x['t'] = 0;
			$x['k'] = 0;
			if ( $x['i'] < count( $x['items'] ) && microtime( true ) >= $deadline ) {
				return false;
			}
		}
		$this->pack( $state );
		return true;
	}

	/**
	 * What comes from where: each part of the moment of the backup, from the destination that
	 * holds it.
	 *
	 * @param array $state State.
	 * @return void
	 * @throws APG_Backup_Error When a part is on no destination.
	 */
	private function plan( array &$state ) {
		$args                 = $state['args'];
		$files                = array( 'uploads', 'plugins', 'themes', 'rest' );
		$needed               = 'db' === $args['what'] ? array( 'database' ) : ( 'files' === $args['what'] ? $files : array_merge( array( 'database' ), $files ) );
		$items                = APG_Backup_Exportacion::items( $args['snapshot'], $needed );
		$state['run']         = 'x' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 4, false, false ) );
		$base                 = APG_Backup_Storage::dir( 'temp' ) . 'export-' . $state['run'];
		$state['x']           = array(
			'items' => $items,
			'i'     => 0,
			'f'     => 0,
			'o'     => 0,
			't'     => 0,
			'k'     => 0,
			'n'     => 0,
			'tar'   => $base . '-files.tar.gz',
			'sql'   => $base . '-database.sql.gz',
			'zip'   => $base . '.zip',
			'size'  => array(
				'tar' => 0,
				'sql' => 0,
			),
			'site'  => is_multisite() && ! empty( $args['site'] ) ? (int) $args['site'] : 0,
		);
		$state['x']['shared'] = $state['x']['site'] ? APG_Backup_Exportacion::shared_uploads( $state['x']['site'] ) : false;
		$state['stats']       = array(
			'files'  => 0,
			'tables' => 0,
			'bytes'  => 0,
		);
	}

	/**
	 * Opens one of the gzip files where the last step left it whole.
	 *
	 * @param array  $x    State of the export.
	 * @param string $kind tar or sql.
	 * @return resource
	 * @throws APG_Backup_Error When it cannot.
	 */
	private function open( array $x, $kind ) {
		$path = $x[ $kind ];
		clearstatcache( true, $path );
		if ( is_file( $path ) && filesize( $path ) !== $x['size'][ $kind ] ) {
			$h = fopen( $path, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Working file.
			if ( ! $h || ! ftruncate( $h, $x['size'][ $kind ] ) ) {
				throw new APG_Backup_Error( 'work_lost', 'A working file of the export cannot be cut back.' );
			}
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Working file.
		} elseif ( ! is_file( $path ) && $x['size'][ $kind ] > 0 ) {
			throw new APG_Backup_Error( 'work_lost', 'A working file of the export is gone: it starts again.' );
		}
		$gz = gzopen( $path, 'ab6' );
		if ( ! $gz ) {
			throw new APG_Backup_Error( 'disk_full', 'The export cannot be written.' );
		}
		return $gz;
	}

	/**
	 * Writes into a gzip file, all of it or an error: a disk that is full never leaves a cut
	 * export that looks whole.
	 *
	 * @param resource $gz   Handle.
	 * @param string   $data Bytes.
	 * @return void
	 * @throws APG_Backup_Error When it is not written whole.
	 */
	private static function write( $gz, $data ) {
		if ( '' !== $data && strlen( $data ) !== (int) gzwrite( $gz, $data ) ) {
			throw new APG_Backup_Error( 'disk_full', 'The export cannot be written: the disk may be full.' );
		}
	}

	/**
	 * Closes one of the gzip files and notes its length.
	 *
	 * @param array    $x    State of the export.
	 * @param string   $kind tar or sql.
	 * @param resource $gz   Handle.
	 * @return void
	 */
	private function close( array &$x, $kind, $gz ) {
		if ( ! gzclose( $gz ) ) {
			throw new APG_Backup_Error( 'disk_full', 'The export cannot be written: the disk may be full.' );
		}
		clearstatcache( true, $x[ $kind ] );
		$x['size'][ $kind ] = (int) filesize( $x[ $kind ] );
	}

	/**
	 * Writes, from where it stopped, what one destination gives.
	 *
	 * @param array $x        State of the export.
	 * @param array $item     What it gives.
	 * @param float $deadline Deadline.
	 * @return bool Whether it is finished.
	 * @throws APG_Backup_Error When it fails.
	 */
	private function item( array &$x, array $item, $deadline ) {
		$dest = APG_Backup_Destinos::get( $item['dest'] );
		if ( ! $dest ) {
			throw new APG_Backup_Error( 'no_destination', 'A destination of this backup was deleted.' );
		}
		$repo = APG_Backup_Destinos::repository( $dest, false );
		if ( '' !== $item['repo'] && $repo->id() !== $item['repo'] ) {
			throw new APG_Backup_Error( 'destination_changed', 'A destination of this job was changed while it ran.' );
		}
		// Where every version is, from the journals of the destination, as a restore reads it.
		$moves    = APG_Backup_Restaurador::moves( $repo, $x );
		$manifest = json_decode( $repo->read_snapshot( $item['src'] ), true );
		if ( ! is_array( $manifest ) ) {
			throw new APG_Backup_Error( 'corrupt_snapshot', 'The backup cannot be read: ' . $item['src'] );
		}
		if ( ! isset( $x['source'] ) && isset( $manifest['source'] ) ) {
			$x['source'] = APG_Backup_Exportacion::source_of( (array) $manifest['source'], $x['site'] );
		}

		// The files, into the tar.
		if ( $item['files'] && $x['f'] < count( $manifest['files'] ) ) {
			$gz   = $this->open( $x, 'tar' );
			$done = 0;
			$made = APG_Backup_Regenerables::rules();
			while ( $x['f'] < count( $manifest['files'] ) ) {
				if ( $done && microtime( true ) >= $deadline ) {
					$this->close( $x, 'tar', $gz );
					return false;
				}
				$file = $manifest['files'][ $x['f'] ];
				$name = $x['site'] ? APG_Backup_Exportacion::site_path( $file[0], $x['site'], ! empty( $x['shared'] ) ) : $file[0];
				if ( null === $name || $made( $file[0] ) || ! in_array( APG_Backup_Fuentes::part( $file[0] ), $item['files'], true ) ) {
					++$x['f'];
					continue;
				}
				$remote  = in_array( (string) $file[3], array( 'd', 'l' ), true ) ? '' : APG_Backup_Repositorio::file_path( $file[0] );
				$file[0] = $name;
				if ( ! $this->file( $gz, $repo, $file, $remote, $x, $deadline, $moves ) ) {
					$this->close( $x, 'tar', $gz );
					return false;
				}
				++$x['f'];
				$x['o'] = 0;
				++$x['n'];
				++$done;
			}
			$this->close( $x, 'tar', $gz );
		}

		// The tables, into the SQL.
		if ( $item['db'] && $x['t'] < count( $manifest['tables'] ) ) {
			$gz = $this->open( $x, 'sql' );
			if ( 0 === $x['size']['sql'] ) {
				self::write( $gz, '-- APG Backup Suite: database of the backup ' . $item['src'] . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n" );
			}
			$done = 0;
			while ( $x['t'] < count( $manifest['tables'] ) ) {
				if ( $done && microtime( true ) >= $deadline ) {
					$this->close( $x, 'sql', $gz );
					return false;
				}
				$table = $manifest['tables'][ $x['t'] ];
				$base  = isset( $manifest['source']['base_prefix'] ) ? (string) $manifest['source']['base_prefix'] : '';
				$name  = $x['site'] ? APG_Backup_Exportacion::site_table( $table['table'], $x['site'], $base ) : $table['table'];
				// A database outside WordPress stays out of a website taken elsewhere.
				$name = APG_Backup_Fuentes::external( $table['table'] ) ? null : $name;
				if ( null === $name ) {
					++$x['t'];
					$x['k'] = 0;
					continue;
				}
				if ( ! $this->table( $gz, $repo, $table, $x, $deadline, $name, $base, $moves ) ) {
					$this->close( $x, 'sql', $gz );
					return false;
				}
				++$x['t'];
				$x['k'] = 0;
				++$done;
			}
			$this->close( $x, 'sql', $gz );
		}
		APG_Backup_Restaurador::forget_moves( $x );
		return true;
	}

	/**
	 * One file of the manifest into the tar, read from the destination in pieces: $x['o'] counts
	 * the bytes already written.
	 *
	 * @param resource               $gz       Tar.
	 * @param APG_Backup_Repositorio $repo     Repository.
	 * @param array                  $file     Line of the manifest, with the name in the export.
	 * @param string                 $remote   Where it was put on the destination.
	 * @param array                  $x        State of the export.
	 * @param float                  $deadline Deadline.
	 * @param array                  $moves    Moves.
	 * @return bool Whether it is whole.
	 * @throws APG_Backup_Error When it is not on the destination.
	 */
	private function file( $gz, APG_Backup_Repositorio $repo, array $file, $remote, array &$x, $deadline, array $moves ) {
		$kind = (string) $file[3];
		if ( 'd' === $kind ) {
			self::write( $gz, APG_Backup_Exportacion::tar_header( rtrim( $file[0], '/' ) . '/', 0, (int) $file[2], '5', '755' ) );
			return true;
		}
		if ( 'l' === $kind ) {
			self::write( $gz, APG_Backup_Exportacion::tar_header( $file[0], 0, (int) $file[2], '2', '777', isset( $file[4] ) ? (string) $file[4] : '' ) );
			return true;
		}
		$size = (int) $file[1];
		if ( 0 === $x['o'] ) {
			self::write( $gz, APG_Backup_Exportacion::tar_header( $file[0], $size, (int) $file[2], '0', preg_match( '/^[0-7]{3,4}$/', $kind ) ? $kind : '644' ) );
		}
		$where = APG_Backup_Repositorio::locate( $remote, isset( $file[5] ) ? (string) $file[5] : '', $moves );
		if ( $where !== $remote && null === $repo->destino()->size( $where ) ) {
			$where = $remote;
		}
		while ( $x['o'] < $size ) {
			$len  = min( APG_Backup_Restaurador::PIEZA, $size - $x['o'] );
			$data = $repo->destino()->get_range( $where, $x['o'], $len );
			if ( strlen( $data ) !== $len ) {
				throw new APG_Backup_Error( 'object_missing', 'A file of the backup is not whole on the destination: ' . $where );
			}
			self::write( $gz, $data );
			$x['o'] += $len;
			if ( $x['o'] < $size && microtime( true ) >= $deadline ) {
				return false;
			}
		}
		$pad = $size % 512;
		if ( $pad ) {
			self::write( $gz, str_repeat( "\0", 512 - $pad ) );
		}
		return true;
	}

	/**
	 * One table of the manifest into the SQL, file by file: $x['k'] counts the files of rows
	 * written.
	 *
	 * @param resource               $gz       SQL.
	 * @param APG_Backup_Repositorio $repo     Repository.
	 * @param array                  $t        Line of the table.
	 * @param array                  $x        State of the export.
	 * @param float                  $deadline Deadline.
	 * @param string                 $name     Name of the table in the export.
	 * @param string                 $base     Prefix of the tables of the backup.
	 * @param array                  $moves    Moves.
	 * @return bool Whether it is whole.
	 * @throws APG_Backup_Error When a file is missing.
	 */
	private function table( $gz, APG_Backup_Repositorio $repo, array $t, array &$x, $deadline, $name, $base, array $moves ) {
		$q     = array( 'APG_Backup_Volcado', 'q' );
		$files = APG_Backup_Volcado::files_of( $repo, $t );
		if ( ! $files ) {
			throw new APG_Backup_Error( 'object_missing', 'A table of the backup has no files: ' . $t['table'] );
		}
		if ( 0 === $x['k'] ) {
			$create = APG_Backup_Volcado::create_of( APG_Backup_Volcado::read( $repo, $t['table'], $files[0], $moves ) );
			if ( $name !== $t['table'] ) {
				$create = preg_replace( '/^(\s*CREATE TABLE(?: IF NOT EXISTS)?\s+)`(?:[^`]|``)+`/i', '$1' . call_user_func( $q, $name ), $create );
			}
			self::write( $gz, "\n-- " . $name . "\nDROP TABLE IF EXISTS " . call_user_func( $q, $name ) . ";\n" . $create . ";\n" );
			$x['k'] = 1;
		}
		$head = 'INSERT INTO ' . call_user_func( $q, $name ) . ' (' . implode( ',', array_map( $q, (array) $t['columns'] ) ) . ') VALUES ';
		while ( $x['k'] < count( $files ) ) {
			$rows = APG_Backup_Volcado::rows( APG_Backup_Volcado::read( $repo, $t['table'], $files[ $x['k'] ], $moves ), count( (array) $t['columns'] ) );
			$sql = array();
			foreach ( (array) $rows as $row ) {
				$sql[] = '(' . implode( ',', array_map( array( 'APG_Backup_Exportacion', 'sql_value' ), (array) $row ) ) . ')';
				if ( count( $sql ) >= 200 ) {
					self::write( $gz, $head . implode( ",\n", $sql ) . ";\n" );
					$sql = array();
				}
			}
			if ( $sql ) {
				self::write( $gz, $head . implode( ",\n", $sql ) . ";\n" );
			}
			++$x['k'];
			if ( $x['k'] < count( $files ) && microtime( true ) >= $deadline ) {
				return false;
			}
		}
		return true;
	}


	/**
	 * Closes the tar, packs everything into the ZIP and notes it ready.
	 *
	 * @param array $state State.
	 * @return void
	 * @throws APG_Backup_Error When the ZIP cannot be made.
	 */
	private function pack( array &$state ) {
		$x = &$state['x'];
		if ( $x['size']['tar'] > 0 ) {
			$gz = $this->open( $x, 'tar' );
			self::write( $gz, str_repeat( "\0", 1024 ) ); // The end of a tar: two empty blocks.
			$this->close( $x, 'tar', $gz );
		}
		$password = isset( $state['args']['password'] ) ? (string) APG_Backup_Destinos::decrypt( $state['args']['password'] ) : '';
		// Asked for with a password and it cannot be read (the salts changed): never a ZIP in clear.
		if ( ! empty( $state['args']['encrypt'] ) && '' === $password ) {
			throw new APG_Backup_Error( 'no_encrypt', 'The password of the ZIP cannot be read: prepare the download again.' );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $x['zip'], ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new APG_Backup_Error( 'disk_full', 'The ZIP cannot be written.' );
		}
		$entries = array(
			'README.txt' => null,
		);
		if ( $x['size']['tar'] > 0 ) {
			$entries['files.tar.gz'] = $x['tar'];
		}
		if ( $x['size']['sql'] > 0 ) {
			$entries['database.sql.gz'] = $x['sql'];
		}
		$zip->addFromString( 'README.txt', self::readme( $state ) );
		// What the import needs to put it back on another website: where it came from.
		$entries[ APG_Backup_Exportacion::META ] = null;
		$zip->addFromString(
			APG_Backup_Exportacion::META,
			wp_json_encode(
				array(
					'format'   => 1,
					'plugin'   => APG_BACKUP_VERSION,
					'snapshot' => $state['args']['snapshot'],
					'created'  => time(),
					'what'     => $state['args']['what'],
					'site'     => $x['site'],
					'source'   => isset( $x['source'] ) ? $x['source'] : array(),
				)
			)
		);
		foreach ( $entries as $name => $path ) {
			if ( null !== $path ) {
				$zip->addFile( $path, $name );
				$zip->setCompressionName( $name, ZipArchive::CM_STORE ); // Already compressed.
			}
			if ( '' !== $password && ! $zip->setEncryptionName( $name, ZipArchive::EM_AES_256, $password ) ) {
				$zip->close();
				wp_delete_file( $x['zip'] );
				throw new APG_Backup_Error( 'no_zip_encryption', 'The ZIP cannot be encrypted on this server.' );
			}
		}
		if ( ! $zip->close() ) {
			throw new APG_Backup_Error( 'disk_full', 'The ZIP cannot be finished.' );
		}
		foreach ( array( $x['tar'], $x['sql'] ) as $path ) {
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}
		unset( $state['args']['password'] ); // Never kept after the job.
		$state['stats']['bytes'] = (int) filesize( $x['zip'] );
		$state['stats']['files'] = (int) $x['n'];
		APG_Backup_Exportacion::remember(
			$state['run'],
			array(
				'path'      => $x['zip'],
				'snapshot'  => $state['args']['snapshot'],
				'what'      => $state['args']['what'],
				'site'      => $x['site'],
				'size'      => $state['stats']['bytes'],
				'encrypted' => '' !== $password,
				'created'   => time(),
			)
		);
		APG_Backup_Log::add(
			'info',
			'Backup exported',
			array(
				'snapshot' => $state['args']['snapshot'],
				'bytes'    => $state['stats']['bytes'],
			),
			$state['run']
		);
	}

	/**
	 * README of the ZIP.
	 *
	 * @param array $state State.
	 * @return string
	 */
	private static function readme( array $state ) {
		return 'APG Backup Suite — backup ' . $state['args']['snapshot'] . ' of ' . network_home_url() . "\n\n"
			. "files.tar.gz     The files, as they were then. Folders: abspath/ is the folder of WordPress,\n"
			. "                 content/ is wp-content (plugins/ and uploads/ when they are outside it).\n"
			. "database.sql.gz  The database: CREATE TABLE and INSERT, for MySQL or MariaDB\n"
			. "                 (gunzip < database.sql.gz | mysql -u USER -p DATABASE).\n\n"
			. ( $state['x']['site'] ? "This is one site of the network as a website of its own: its tables with the prefix of a\n"
				. "single website, its users only, and its uploads in uploads/. wp-config.php is not included.\n\n" : '' )
			. "To put it back on a website with APG Backup Suite, upload this ZIP in Migrate, \"Restore a\n"
			. "downloaded backup\": addresses, folders and prefix change to those of that website.\n";
	}
}
