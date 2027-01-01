<?php
/**
 * Restore without WordPress, for the emergency restorer.
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.
// phpcs:disable WordPress.DB.RestrictedFunctions -- The emergency restorer works without WordPress: mysqli is its only connection.

/**
 * The same restore as the plugin, written for when WordPress does not start: plain PHP, mysqli
 * and the engine. It puts back the selected files (only those that differ) and the selected
 * tables (rebuilt aside and swapped in one RENAME), across as many requests as it takes; the
 * caller keeps the state between them.
 *
 * Selection: "plugins", "themes", "uploads", "content" (all of wp-content), "plugin:slug",
 * "theme:slug", "path:a/file/or/folder", "database" and "table:name".
 */
final class APG_Backup_Restaurador {

	/**
	 * Bytes of a file downloaded per request.
	 */
	const PIEZA = 8388608;

	/**
	 * Journals from which the map of the versions is kept between jobs (done_moves()).
	 */
	const MAPA_LARGO = 200;

	/**
	 * Repository.
	 *
	 * @var APG_Backup_Repositorio
	 */
	private $repo;

	/**
	 * Roots of this server: name => absolute folder.
	 *
	 * @var array
	 */
	private $roots;

	/**
	 * Connection to the database.
	 *
	 * @var mysqli|null
	 */
	private $db;

	/**
	 * Working folder.
	 *
	 * @var string
	 */
	private $work;

	/**
	 * Builds the restorer.
	 *
	 * @param APG_Backup_Repositorio $repo  Repository.
	 * @param array                  $roots Roots of this server.
	 * @param mysqli|null            $db    Connection (needed for the database).
	 * @param string                 $work  Working folder.
	 */
	public function __construct( APG_Backup_Repositorio $repo, array $roots, $db, $work ) {
		$this->repo  = $repo;
		$this->roots = $roots;
		$this->db    = $db;
		$this->work  = rtrim( $work, '/' ) . '/';
		if ( ! is_dir( $this->work ) ) {
			@mkdir( $this->work, 0755, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- No WordPress here.
		}
	}

	/**
	 * State of a new restore.
	 *
	 * @param string $snapshot  ID of the snapshot.
	 * @param array  $selection What to restore.
	 * @param bool   $own       Whether the files of this plugin are restored too (a website put
	 *                          back on an empty hosting, where the plugin is not running).
	 * @return array
	 */
	public function start( $snapshot, array $selection, $own = false ) {
		$this->repo->keep_in( $this->work );
		$manifest = $this->repo->snapshot_head( $snapshot );

		// One line per file: the list of a big website did not fit in the memory of many hostings.
		$count = 0;
		$ok    = true;
		$list  = fopen( $this->work . 'files.jsonl', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- No WordPress here.
		foreach ( $list ? $this->repo->snapshot_files( $snapshot ) : array() as $file ) {
			// Made again by the website itself, and maybe no longer on the destination.
			if ( APG_Backup_Escaner::regenerates( $file[0] ) ) {
				continue;
			}
			if ( 'l' !== $file[3] && $this->selected( $file[0], $selection ) && ( $own || 0 !== strpos( $file[0], 'content/plugins/apg-backup-suite' ) ) ) {
				$line = json_encode( $file ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress here.
				$ok   = strlen( $line ) === (int) fwrite( $list, $line ) && $ok; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- No WordPress here.
				++$count;
			}
		}
		if ( ! $list || ! fclose( $list ) || ! $ok ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- No WordPress here.
			throw new APG_Backup_Error( 'disk_full', 'The list of the files to restore cannot be written.' );
		}
		@unlink( $this->work . 'snapshot-' . APG_Backup_Repositorio::safe( $snapshot ) . '.json.gz' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Working file.

		$tables = array();
		foreach ( $manifest['tables'] as $t ) {
			// The tables of a database outside WordPress are put back only from the website.
			if ( ! preg_match( '/^apgx-[a-z0-9]{8}\./', (string) $t['table'] ) && ( in_array( 'database', $selection, true ) || in_array( 'table:' . $t['table'], $selection, true ) ) ) {
				$tables[] = $t;
			}
		}
		file_put_contents( $this->work . 'tables.json', json_encode( $tables ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress here.

		return array(
			'snapshot' => $snapshot,
			'stage'    => 'moves',
			'i'        => 0,
			'j'        => 0,
			'k'        => 0,
			'files'    => $count,
			'at'       => 0,
			'tables'   => count( $tables ),
			'written'  => 0,
			'done'     => false,
		);
	}

	/**
	 * Whether a path is selected.
	 *
	 * @param string $path      Path.
	 * @param array  $selection Selection.
	 * @return bool
	 */
	private function selected( $path, array $selection ) {
		foreach ( $selection as $item ) {
			$prefix = null;
			if ( 'content' === $item ) {
				$prefix = 'content';
			} elseif ( 'plugins' === $item ) {
				$prefix = 'content/plugins';
			} elseif ( 'themes' === $item ) {
				$prefix = 'content/themes';
			} elseif ( 'uploads' === $item ) {
				$prefix = 'content/uploads';
			} elseif ( 0 === strpos( $item, 'plugin:' ) ) {
				$prefix = 'content/plugins/' . substr( $item, 7 );
			} elseif ( 0 === strpos( $item, 'theme:' ) ) {
				$prefix = 'content/themes/' . substr( $item, 6 );
			} elseif ( 0 === strpos( $item, 'path:' ) ) {
				$prefix = rtrim( substr( $item, 5 ), '/' );
				if ( '' === $prefix ) {
					$prefix = null;
				}
			}
			if ( null !== $prefix && ( $path === $prefix || 0 === strpos( $path, $prefix . '/' ) || ( 'plugins' === $item && 0 === strpos( $path, 'plugins/' ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Works until the deadline.
	 *
	 * @param array $state    State, changed in place.
	 * @param float $deadline Deadline.
	 * @return void
	 */
	public function run( array &$state, $deadline ) {
		if ( 'moves' === $state['stage'] ) {
			// Where every version is, straight from the journals on the destination: no catalogue here.
			$moves            = new APG_Backup_Mapa( $this->work . 'moves.map', $this->repo->id() );
			$whole            = $moves->update( $this->repo, $deadline );
			$state['moves_n'] = $moves->count();
			if ( ! $whole ) {
				return;
			}
			$state['stage'] = 'files';
		} else {
			$moves = new APG_Backup_Mapa( $this->work . 'moves.map', $this->repo->id() );
			if ( ! $moves->whole() ) {
				$moves->update( $this->repo, INF );
			}
		}

		if ( 'files' === $state['stage'] ) {
			$list = fopen( $this->work . 'files.jsonl', 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- No WordPress here.
			if ( ! $list ) {
				throw new APG_Backup_Error( 'work_lost', 'The list of the files to restore is gone.' );
			}
			fseek( $list, $state['at'] );
			while ( $state['i'] < $state['files'] && microtime( true ) < $deadline ) {
				$file = json_decode( (string) fgets( $list ), true );
				if ( ! is_array( $file ) ) {
					throw new APG_Backup_Error( 'work_lost', 'The list of the files to restore is not whole.' );
				}
				$this->restore_file( $file, $moves, $state );
				++$state['i'];
				$state['at'] = ftell( $list );
			}
			fclose( $list ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- No WordPress here.
			if ( $state['i'] < $state['files'] ) {
				return;
			}
			$state['stage'] = 'tables';
		}

		if ( 'tables' === $state['stage'] ) {
			$tables = json_decode( (string) file_get_contents( $this->work . 'tables.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- No WordPress here.
			if ( $tables && ! $this->db ) {
				throw new APG_Backup_Error( 'no_database', 'The database cannot be reached.' );
			}
			while ( $state['j'] < count( $tables ) && microtime( true ) < $deadline ) {
				if ( $this->restore_table( $tables[ $state['j'] ], $moves, $state, $deadline ) ) {
					++$state['j'];
					$state['k'] = 0;
				}
			}
			if ( $state['j'] < count( $tables ) ) {
				return;
			}
			$this->swap( $tables );
			$state['fk_failed'] = $this->foreign_keys( $tables, $moves );
			$state['stage']     = 'done';
			$state['done']      = true;
			foreach ( array( 'files.jsonl', 'tables.json', 'moves.map', 'moves.map.idx' ) as $f ) {
				@unlink( $this->work . $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Working files.
			}
		}
	}

	/**
	 * The CREATE TABLE of a table of the backup, with the working name, only when it is one plain
	 * CREATE TABLE as SHOW CREATE TABLE writes it. It comes from the destination, which is not
	 * trusted for this: another statement, a second one, a CREATE … SELECT or LIKE, or files of
	 * the server (DATA DIRECTORY) are refused before the database sees them.
	 *
	 * @param string $sql CREATE TABLE of the backup.
	 * @param string $tmp Working name.
	 * @return string
	 * @throws APG_Backup_Error When it is not a plain CREATE TABLE.
	 */
	public static function create_sql( $sql, $tmp ) {
		$sql = trim( (string) $sql );
		if ( ! preg_match( '/^CREATE TABLE `(?:[^`]|``)+` \(\n/', $sql ) ) {
			throw new APG_Backup_Error( 'corrupt_table', 'The structure of a table of the backup is not a CREATE TABLE.' );
		}
		// What is outside quotes, names and comments.
		$bare = preg_replace( "/'(?:[^'\\\\]|\\\\.|'')*'|\"(?:[^\"\\\\]|\\\\.)*\"|`(?:[^`]|``)*`/s", "''", $sql );
		if ( null === $bare || false !== strpos( $bare, ';' ) || false !== strpos( $bare, '/*' ) || false !== strpos( $bare, '--' ) || false !== strpos( $bare, '#' )
			|| preg_match( '/\b(SELECT|UNION|LIKE|DIRECTORY|INTO|PROCEDURE|TRIGGER|VIEW|DROP|GRANT|LOAD_FILE|CONNECTION|INSERT_METHOD)\b/i', $bare )
			|| ! self::engines_ok( $bare ) ) {
			throw new APG_Backup_Error( 'corrupt_table', 'The structure of a table of the backup holds something that is not a CREATE TABLE.' );
		}
		return preg_replace( '/^CREATE TABLE `(?:[^`]|``)+`/', 'CREATE TABLE ' . APG_Backup_Volcado::q( $tmp ), $sql, 1 );
	}

	/**
	 * Whether every ENGINE of a CREATE TABLE (with what is quoted already blanked out) is one that
	 * keeps its rows on this server. MEMORY (HEAP) is one: plugins create tables of it on purpose
	 * (Wordfence, wfls_role_counts), and refusing it failed every restore test of their sites.
	 * What reaches another server or swallows the rows (FEDERATED, CONNECT, BLACKHOLE…) stays out.
	 * A name in quotes is blank by then, so it is refused too: MySQL takes ENGINE='MEMORY' as well
	 * as ENGINE=MEMORY, and SHOW CREATE TABLE never writes it so.
	 *
	 * @param string $bare CREATE TABLE without the content of its quotes.
	 * @return bool
	 */
	private static function engines_ok( $bare ) {
		preg_match_all( '/\bENGINE\b\s*=?\s*([^\s,)]*)/i', $bare, $found );
		foreach ( $found[1] as $engine ) {
			if ( ! in_array( strtolower( $engine ), array( 'innodb', 'myisam', 'aria', 'memory', 'heap' ), true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a line taken out of a CREATE TABLE is a plain foreign key.
	 *
	 * @param string $fk Line.
	 * @return bool
	 */
	public static function foreign_key_ok( $fk ) {
		return (bool) preg_match( '/^CONSTRAINT `(?:[^`]|``)+` FOREIGN KEY \((?:`(?:[^`]|``)+`(?:, ?)?)+\) REFERENCES `(?:[^`]|``)+` \((?:`(?:[^`]|``)+`(?:, ?)?)+\)(?: ON (?:DELETE|UPDATE) (?:CASCADE|SET NULL|SET DEFAULT|RESTRICT|NO ACTION))*$/', trim( (string) $fk ) );
	}

	/**
	 * Working file of a restored file: in the working folder (closed to the web, with a random
	 * name), never next to the file, where wp-config.php.apgtmp could be downloaded.
	 *
	 * @param string $abs  File.
	 * @param string $work Working folder.
	 * @return string
	 */
	public static function temp_for( $abs, $work ) {
		return rtrim( $work, '/' ) . '/f-' . sha1( $abs ) . '.tmp';
	}

	/**
	 * Downloads the next piece of a file of the backup to its working file: from the history
	 * where a later backup moved it, or from the mirror.
	 *
	 * @param APG_Backup_Repositorio $repo  Repository.
	 * @param array                  $cur   File being restored, changed in place: file (line of
	 *                                      the manifest), tmp, bytes, and where, once known.
	 * @param array|APG_Backup_Mapa $moves Moves (APG_Backup_Repositorio::load_moves()).
	 * @return bool Whether it is whole (and, when the backup has its SHA-1, checked).
	 * @throws APG_Backup_Error When it is not on the destination, or not the one of the backup.
	 */
	public static function fetch_piece( APG_Backup_Repositorio $repo, array &$cur, $moves ) {
		$file = $cur['file'];
		$size = (int) $file[1];
		if ( empty( $cur['where'] ) ) {
			$remote = APG_Backup_Repositorio::file_path( $file[0] );
			$where  = APG_Backup_Repositorio::locate( $remote, isset( $file[5] ) ? (string) $file[5] : '', $moves );
			// A journal written before a move that never happened: it is still in the mirror.
			if ( $where !== $remote && null === $repo->destino()->size( $where ) ) {
				$where = $remote;
			}
			$cur['where'] = $where;
		}
		if ( (int) $cur['bytes'] < $size ) {
			$len  = min( self::PIEZA, $size - (int) $cur['bytes'] );
			try {
				$data = $repo->destino()->get_range( $cur['where'], (int) $cur['bytes'], $len );
			} catch ( APG_Backup_Error $e ) {
				// Most destinations say the same of a file that is not there and of a cut: asked
				// for its size, one that answers tells them apart, and it is not tried for hours.
				if ( $e->temporal() && null === $repo->destino()->size( $cur['where'] ) ) {
					throw new APG_Backup_Error( 'object_missing', 'A file of the backup is not on the destination: ' . $cur['where'] );
				}
				throw $e;
			}
			if ( strlen( $data ) !== $len ) {
				throw new APG_Backup_Error( 'object_missing', 'A file of the backup is not whole on the destination: ' . $cur['where'] );
			}
			$cur['bytes'] = self::append( $cur['tmp'], $data, (int) $cur['bytes'] );
			if ( (int) $cur['bytes'] < $size ) {
				return false;
			}
		}
		if ( ! empty( $file[4] ) && sha1_file( $cur['tmp'] ) !== $file[4] ) {
			throw new APG_Backup_Error( 'corrupt_file', 'A file on the destination is not the one of the backup: ' . $cur['where'] );
		}
		return true;
	}

	/**
	 * Adds a piece to a working file at a known position: whatever is after it (a piece written
	 * by a step that died before saving its state) is cut first, and every byte is checked.
	 *
	 * @param string $tmp  Working file.
	 * @param string $data Piece.
	 * @param int    $at   Bytes already confirmed.
	 * @return int Bytes confirmed now.
	 * @throws APG_Backup_Error When the disk refuses it (full, quota): the file in place is kept.
	 */
	public static function append( $tmp, $data, $at ) {
		// Less than what the state confirms (the working file is gone, or was already put in
		// place by a request that died before saving): never filled with zeros, the file starts
		// again from its first piece.
		clearstatcache( true, $tmp );
		if ( (int) $at > 0 && ( ! is_file( $tmp ) || filesize( $tmp ) < (int) $at ) ) {
			throw new APG_Backup_Error( 'restart_file', 'A restored file starts again: its working file is shorter than its state.', true );
		}
		$h = @fopen( $tmp, 'c+b' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Reported below.
		if ( ! $h ) {
			throw new APG_Backup_Error( 'disk_write', 'A working file cannot be opened: ' . basename( $tmp ) );
		}
		$ok = ftruncate( $h, (int) $at ) && 0 === fseek( $h, (int) $at );
		$n  = 0;
		while ( $ok && $n < strlen( $data ) ) {
			$w = fwrite( $h, substr( $data, $n ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Checked byte by byte.
			if ( false === $w || 0 === $w ) {
				$ok = false;
				break;
			}
			$n += $w;
		}
		$ok = fflush( $h ) && $ok;
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
		clearstatcache( true, $tmp );
		if ( ! $ok || filesize( $tmp ) !== (int) $at + strlen( $data ) ) {
			throw new APG_Backup_Error( 'disk_full', 'The disk did not take a restored file whole (full or over quota). The file in place was kept.' );
		}
		return (int) $at + strlen( $data );
	}

	/**
	 * Puts a whole working file in place of the file, only when it has the size of the backup.
	 *
	 * @param string $tmp  Working file.
	 * @param string $abs  File.
	 * @param int    $size Size in the backup.
	 * @return void
	 * @throws APG_Backup_Error When it cannot (the file in place is kept).
	 */
	public static function place( $tmp, $abs, $size ) {
		clearstatcache( true, $tmp );
		if ( ! is_file( $tmp ) || filesize( $tmp ) !== (int) $size ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Working file.
			throw new APG_Backup_Error( 'disk_write', 'A restored file came out incomplete; the file in place was kept.', true );
		}
		if ( @rename( $tmp, $abs ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- Reported below.
			return;
		}
		// Another disk: a copy next to it with a random name, then the swap, still in one step.
		$side = $abs . '.' . bin2hex( random_bytes( 8 ) ) . '.apgtmp';
		$ok   = @copy( $tmp, $side ) && filesize( $side ) === (int) $size && @rename( $side, $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- Reported below.
		@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Working file.
		if ( ! $ok ) {
			@unlink( $side ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Working file.
			throw new APG_Backup_Error( 'disk_write', 'A file cannot be restored: ' . basename( $abs ) );
		}
	}

	/**
	 * Restores one file, unless it is already equal.
	 *
	 * @param array $file  Line of the manifest.
	 * @param array|APG_Backup_Mapa $moves Moves.
	 * @param array $state State.
	 * @return void
	 */
	private function restore_file( array $file, $moves, array &$state ) {
		$abs = APG_Backup_Escaner::resolve( $this->roots, $file[0] );
		if ( null === $abs ) {
			return; // Outside the roots: never written.
		}

		if ( 'd' === $file[3] ) {
			if ( ! is_dir( $abs ) ) {
				@mkdir( $abs, 0755, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- No WordPress here.
			}
			return;
		}
		if ( is_file( $abs ) && filesize( $abs ) === (int) $file[1] && ! empty( $file[4] ) && sha1_file( $abs ) === $file[4] ) {
			return;
		}

		if ( ! is_dir( dirname( $abs ) ) ) {
			@mkdir( dirname( $abs ), 0755, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- No WordPress here.
		}
		$cur = array(
			'file'  => $file,
			'tmp'   => self::temp_for( $abs, $this->work ),
			'bytes' => self::append( self::temp_for( $abs, $this->work ), '', 0 ),
		);
		try {
			while ( ! self::fetch_piece( $this->repo, $cur, $moves ) ) {
				continue;
			}
		} catch ( APG_Backup_Error $e ) {
			@unlink( $cur['tmp'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Working file.
			throw $e;
		}
		$tmp = $cur['tmp'];
		if ( preg_match( '/^[0-7]{3,4}$/', (string) $file[3] ) && function_exists( 'chmod' ) ) { // Disabled by some hosts.
			@chmod( $tmp, octdec( $file[3] ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- No WordPress here.
		}
		@touch( $tmp, (int) $file[2] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_touch -- No WordPress here: the date of the file in the backup.
		self::place( $tmp, $abs, (int) $file[1] );
		++$state['written'];
	}

	/**
	 * Rebuilds a table aside, file by file.
	 *
	 * @param array $t        Line of the table.
	 * @param array|APG_Backup_Mapa $moves    Moves.
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool Whether the table is whole.
	 */
	private function restore_table( array $t, $moves, array &$state, $deadline ) {
		$tmp = $this->work_name( $t['table'] );
		$db  = $this->db;

		mysqli_query( $db, "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
		mysqli_query( $db, 'SET SESSION FOREIGN_KEY_CHECKS = 0' );

		// Every file of the table, the structure first: $state['k'] counts those of rows.
		$files = APG_Backup_Volcado::files_of( $this->repo, $t );
		if ( ! $files ) {
			throw new APG_Backup_Error( 'corrupt_snapshot', 'A table of the backup has no files: ' . $t['table'] );
		}
		$state['k'] = max( 1, (int) $state['k'] );

		// Rows the state does not know (a request that died before saving it): from the start.
		if ( $state['k'] > 1 ) {
			$res  = mysqli_query( $db, 'SELECT COUNT(*) FROM ' . APG_Backup_Volcado::q( $tmp ) );
			$have = $res ? mysqli_fetch_row( $res ) : null;
			if ( ! $have || (int) $have[0] !== (int) ( isset( $state['rows'] ) ? $state['rows'] : -1 ) ) {
				$state['k'] = 1;
			}
		}
		if ( 1 === $state['k'] ) {
			$state['rows'] = 0;
			$sql           = APG_Backup_Volcado::create_of( APG_Backup_Volcado::read( $this->repo, $t['table'], $files[0], $moves ) );
			$sql           = preg_replace( '/^\s*CONSTRAINT\s+`(?:[^`]|``)+`\s+FOREIGN KEY.*$\n?/mi', '', $sql );
			$sql           = preg_replace( '/,(\s*\n\))/', '$1', $sql );
			$sql           = self::create_sql( $sql, $tmp );
			mysqli_query( $db, 'DROP TABLE IF EXISTS ' . APG_Backup_Volcado::q( $tmp ) );
			if ( ! mysqli_query( $db, $sql ) ) {
				throw new APG_Backup_Error( 'table_create', 'A table cannot be created: ' . $t['table'] . ' (' . mysqli_error( $db ) . ')' );
			}
		}

		$head = 'INSERT INTO ' . APG_Backup_Volcado::q( $tmp ) . ' (' . implode( ',', array_map( array( 'APG_Backup_Volcado', 'q' ), $t['columns'] ) ) . ') VALUES ';
		while ( $state['k'] < count( $files ) && microtime( true ) < $deadline ) {
			$rows = APG_Backup_Volcado::rows( APG_Backup_Volcado::read( $this->repo, $t['table'], $files[ $state['k'] ], $moves ), count( $t['columns'] ) );
			$sql  = array();
			$size = 0;
			foreach ( (array) $rows as $row ) {
				$values = array();
				foreach ( (array) $row as $v ) {
					$values[] = null === $v ? 'NULL' : "'" . mysqli_real_escape_string( $db, (string) $v ) . "'";
				}
				$sql[] = '(' . implode( ',', $values ) . ')';
				$size += strlen( end( $sql ) );
				if ( $size > 1048576 ) {
					$this->insert( $head, $sql, $t['table'] );
					$sql  = array();
					$size = 0;
				}
			}
			if ( $sql ) {
				$this->insert( $head, $sql, $t['table'] );
			}
			$state['rows'] = ( isset( $state['rows'] ) ? (int) $state['rows'] : 0 ) + count( (array) $rows );
			++$state['k'];
		}
		return $state['k'] >= count( $files );
	}

	/**
	 * Runs one INSERT.
	 *
	 * @param string $head  Start.
	 * @param array  $rows  Rows.
	 * @param string $table Table.
	 * @return void
	 * @throws APG_Backup_Error When it fails.
	 */
	private function insert( $head, array $rows, $table ) {
		if ( ! mysqli_query( $this->db, $head . implode( ',', $rows ) ) ) {
			throw new APG_Backup_Error( 'table_rows', 'Rows cannot be written in ' . $table . ': ' . mysqli_error( $this->db ) );
		}
	}

	/**
	 * Swaps the rebuilt tables in.
	 *
	 * @param array $tables Tables.
	 * @return void
	 * @throws APG_Backup_Error When it fails.
	 */
	private function swap( array $tables ) {
		if ( ! $tables ) {
			return;
		}
		$db   = $this->db;
		$live = array();
		$res  = mysqli_query( $db, 'SHOW TABLES' );
		while ( $res && ( $row = mysqli_fetch_row( $res ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Reading rows.
			$live[ $row[0] ] = true;
		}
		$pairs = array();
		$old   = array();
		foreach ( $tables as $t ) {
			if ( isset( $live[ $t['table'] ] ) ) {
				$o       = 'apgbo_' . substr( md5( $t['table'] ), 0, 16 );
				$pairs[] = APG_Backup_Volcado::q( $t['table'] ) . ' TO ' . APG_Backup_Volcado::q( $o );
				$old[]   = $o;
			}
			$pairs[] = APG_Backup_Volcado::q( $this->work_name( $t['table'] ) ) . ' TO ' . APG_Backup_Volcado::q( $t['table'] );
		}
		mysqli_query( $db, 'SET SESSION FOREIGN_KEY_CHECKS = 0' );
		foreach ( $old as $o ) {
			mysqli_query( $db, 'DROP TABLE IF EXISTS ' . APG_Backup_Volcado::q( $o ) );
		}
		if ( ! mysqli_query( $db, 'RENAME TABLE ' . implode( ', ', $pairs ) ) ) {
			throw new APG_Backup_Error( 'table_swap', 'The tables cannot be put in place: ' . mysqli_error( $db ) );
		}
		foreach ( $old as $o ) {
			mysqli_query( $db, 'DROP TABLE IF EXISTS ' . APG_Backup_Volcado::q( $o ) );
		}
	}

	/**
	 * Puts back the foreign keys of the restored tables (taken out to fill them in any order).
	 *
	 * @param array $tables Tables.
	 * @param array|APG_Backup_Mapa $moves  Moves.
	 * @return array Foreign keys that could not be put back ("table: key"), for the screen.
	 */
	private function foreign_keys( array $tables, $moves ) {
		$failed = array();
		foreach ( $tables as $t ) {
			$files = APG_Backup_Volcado::files_of( $this->repo, $t );
			$sql   = $files ? APG_Backup_Volcado::create_of( APG_Backup_Volcado::read( $this->repo, $t['table'], $files[0], $moves ) ) : '';
			if ( ! preg_match_all( '/^\s*(CONSTRAINT\s+`(?:[^`]|``)+`\s+FOREIGN KEY.*?),?\s*$/mi', $sql, $m ) ) {
				continue;
			}
			foreach ( $m[1] as $fk ) {
				if ( ! self::foreign_key_ok( $fk ) || ! mysqli_query( $this->db, 'ALTER TABLE ' . APG_Backup_Volcado::q( $t['table'] ) . ' ADD ' . trim( $fk ) ) ) {
					$failed[] = $t['table'] . ': ' . substr( trim( $fk ), 0, 120 );
				}
			}
		}
		return $failed;
	}

	/**
	 * Working name of a table.
	 *
	 * @param string $table Table.
	 * @return string
	 */
	private function work_name( $table ) {
		return 'apgbe_' . substr( md5( $table ), 0, 16 );
	}

	/**
	 * The map open in this request: array( file, map ).
	 *
	 * @var array
	 */
	private static $moves = array( '', null );

	/**
	 * Gets ready the map of where every version is, from the journals of the destination, for a
	 * job that reads a backup. In as many steps as it takes: until it is whole, the job does
	 * nothing else. The map is of the destination, not of the job: a long one is kept, and the next
	 * job only reads the journals written since (done_moves()).
	 *
	 * @param APG_Backup_Repositorio $repo     Repository.
	 * @param array                  $s        State of the job, which keeps the name of the file and
	 *                                         how many journals it has: that is what tells that a job
	 *                                         moves on.
	 * @param float                  $deadline Deadline.
	 * @return bool Whether it is whole.
	 */
	public static function moves_ready( APG_Backup_Repositorio $repo, array &$s, $deadline ) {
		$file = APG_Backup_Storage::dir( 'temp' ) . 'moves-' . APG_Backup_Repositorio::safe( $repo->id() ) . '.map';
		$mine = ! empty( $s['moves_ok'] ) && isset( $s['moves_file'] ) && $file === $s['moves_file'];
		if ( $mine && $file === self::$moves[0] && is_file( $file ) ) {
			return true;
		}
		self::$moves     = array( '', null );
		$map             = new APG_Backup_Mapa( $file, $repo->id() );
		$s['moves_file'] = $file;
		$s['moves_ok']   = ( $mine && $map->whole() ) || $map->update( $repo, $deadline );
		$s['moves_n']    = $map->count();
		self::$moves     = array( $file, $map );
		return $s['moves_ok'];
	}

	/**
	 * The map a job got ready with moves_ready().
	 *
	 * @param APG_Backup_Repositorio $repo Repository.
	 * @param string                 $file Its file.
	 * @return array|APG_Backup_Mapa
	 * @throws APG_Backup_Error When it is gone.
	 */
	public static function moves( APG_Backup_Repositorio $repo, $file ) {
		if ( $file !== self::$moves[0] ) {
			// A restore that was running when the plugin was updated from before 0.3.2 has it as JSON.
			if ( '.json' === substr( $file, -5 ) ) {
				$map = APG_Backup_Storage::read_json( $file );
			} else {
				$map = new APG_Backup_Mapa( $file, $repo->id() );
				if ( ! $map->whole() ) {
					// Never an empty map: everything would be looked for where it no longer is.
					$map->update( $repo, INF );
				}
			}
			self::$moves = array( $file, $map );
		}
		return self::$moves[1];
	}

	/**
	 * The job ends with the map: one that is made in a moment is deleted, and one of hundreds of
	 * journals, which takes minutes or an hour to read again from the destination, is left for the
	 * next job. The cleaning of the temporary folder takes it a day after its last use.
	 *
	 * @param array $s State of the job.
	 * @return void
	 */
	public static function done_moves( array &$s ) {
		self::forget_moves( $s, ! isset( $s['moves_n'] ) || $s['moves_n'] < self::MAPA_LARGO );
	}

	/**
	 * Has the map looked at again: the next moves_ready() reads the journals that are new.
	 *
	 * @param array $s     State of the job.
	 * @param bool  $again Whether all of it is made again.
	 * @return void
	 */
	public static function forget_moves( array &$s, $again = false ) {
		self::$moves = array( '', null );
		if ( $again && ! empty( $s['moves_file'] ) ) {
			APG_Backup_Mapa::delete( (string) $s['moves_file'] );
		}
		unset( $s['moves_file'], $s['moves_ok'], $s['moves_n'] );
	}

	/**
	 * Runs one statement of a restore on the connection of WordPress, without the check of
	 * $wpdb on the text of the query: a row that WordPress itself saved with bytes that are not
	 * valid in the charset of its column (seen on apg_options of artprojectgroup.es) makes
	 * $wpdb refuse the whole statement ("contains invalid data"), when the database takes it
	 * as it took it the first time. Without mysqli (another driver), through $wpdb.
	 *
	 * @param string    $sql Statement.
	 * @param wpdb|null $db  Connection: that of WordPress when none is given.
	 * @return string Empty when it worked, or the error of the database.
	 */
	public static function raw( $sql, $db = null ) {
		$wpdb = null === $db ? $GLOBALS['wpdb'] : $db;
		// What $wpdb->prepare() wrote for each "%" goes back, as the filter of $wpdb->query() does.
		$sql = $wpdb->remove_placeholder_escape( $sql );
		if ( $wpdb->dbh instanceof mysqli ) {
			return mysqli_query( $wpdb->dbh, $sql ) ? '' : ( mysqli_error( $wpdb->dbh ) ? mysqli_error( $wpdb->dbh ) : 'unknown error' ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- See above: the check of $wpdb refuses rows the database takes.
		}
		return false === $wpdb->query( $sql ) ? (string) $wpdb->last_error : ''; // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Statement of a dump, checked by the caller.
	}
}
