<?php
/**
 * Working folder of the plugin on the server.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * The plugin keeps its local cache, temporary files and the emergency restorer in one folder
 * inside wp-content, with a random name so nobody can guess its address, and closed to the web
 * on Apache, LiteSpeed and IIS. On nginx (Kinsta) a closed folder depends on the server, so
 * nothing that is kept there is readable from the web: the pieces of the database are encrypted
 * when the backups are, the SQL they are made from is a .php file that stops at its first line,
 * and both are deleted as soon as they are uploaded.
 *
 * The folder is excluded from every backup.
 */
final class APG_Backup_Storage {

	/**
	 * Option that keeps the name of the folder.
	 */
	const OPTION = 'apg_backup_carpeta';

	/**
	 * Subfolders.
	 */
	const SUBCARPETAS = array( 'temp', 'restore', 'emergency', 'received', 'import' );

	/**
	 * Biggest later copy of a name repeated in a zip that is read whole (before PHP 8.2).
	 */
	const ZIP_REPETIDA = 67108864;

	/**
	 * Absolute path of the folder, with a trailing slash.
	 *
	 * @return string
	 */
	public static function base() {
		static $new = '';

		$name = get_site_option( self::OPTION );
		if ( ! is_string( $name ) || ! preg_match( '/^apg-backup-suite-[a-z0-9]{12}$/', $name ) ) {
			// Asked again to the database itself: an object cache that hung up said there was none,
			// and each time another folder was made and the one in use left (seven on a real site).
			$name = self::saved_name();
		}
		if ( '' === $name && '' !== $new ) {
			$name = $new; // Not saved (the database does not answer): at least one for the whole request.
		}
		if ( '' === $name ) {
			$name = 'apg-backup-suite-' . strtolower( wp_generate_password( 12, false, false ) );
			$new  = $name;
			update_site_option( self::OPTION, $name );
		}
		// The staging of a single website shares wp-content with production: its own folder is
		// inside that of the staging, so it never writes in the one of production (its emergency
		// restorer, its temporary packs), and it goes when the staging is deleted.
		if ( defined( 'APG_BACKUP_STAGING' ) && ! is_multisite() ) {
			return trailingslashit( WP_CONTENT_DIR ) . 'apg-backup-staging/' . $name . '/';
		}
		return trailingslashit( WP_CONTENT_DIR ) . $name . '/';
	}

	/**
	 * Name of the folder, read from the database without the object cache.
	 *
	 * @return string '' when there is none.
	 */
	private static function saved_name() {
		global $wpdb;
		$name = is_multisite()
			? $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d", self::OPTION, get_current_network_id() ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See base().
			: $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See base().
		return is_string( $name ) && preg_match( '/^apg-backup-suite-[a-z0-9]{12}$/', $name ) ? $name : '';
	}

	/**
	 * Working folders of this plugin in wp-content that are not the one in use.
	 *
	 * @return array Paths.
	 */
	public static function others() {
		$base = self::base();
		$out  = array();
		foreach ( (array) glob( trailingslashit( WP_CONTENT_DIR ) . 'apg-backup-suite-*', GLOB_ONLYDIR ) as $dir ) {
			if ( is_string( $dir ) && ! is_link( $dir ) && preg_match( '/^apg-backup-suite-[a-z0-9]{12}$/', basename( $dir ) ) && basename( $dir ) !== basename( $base ) ) {
				$out[] = $dir;
			}
		}
		return $out;
	}

	/**
	 * Deletes the working folders nobody has used for a week.
	 *
	 * @return void
	 */
	private static function clean_others() {
		// The staging of a website shares wp-content with it: there, the other folder is that of production.
		if ( defined( 'APG_BACKUP_STAGING' ) ) {
			return;
		}
		foreach ( self::others() as $dir ) {
			$last = 0;
			foreach ( array_merge( array( $dir ), (array) glob( $dir . '/*' ), (array) glob( $dir . '/*/*' ) ) as $path ) {
				$last = max( $last, (int) @filemtime( (string) $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Deleted meanwhile.
			}
			if ( $last < time() - WEEK_IN_SECONDS ) {
				self::remove( $dir );
				APG_Backup_Log::add( 'info', 'A working folder no longer in use was deleted', array( 'folder' => basename( $dir ) ) );
			}
		}
	}

	/**
	 * The stream of one entry of a zip, by its position in the zip.
	 *
	 * By its name, ZipArchive gives the first entry with that name. UpdraftPlus adds a file again
	 * when it resumes a zip, so one path can be there twice: read by name, the first copy came
	 * where the size of the second was expected, and the file was taken for one that did not fit.
	 * Read by position, each copy is itself, and the last one written is the one that stays, as
	 * when the zip is unpacked by hand.
	 *
	 * Before PHP 8.2, getStream() opens the zip again through zip:// and never gets the password
	 * given to setPassword(): an encrypted entry could not be read (PHP 7.4, 5/12/2026). The
	 * password then goes in the context of zip://.
	 *
	 * @param ZipArchive $zip      Zip open.
	 * @param int        $index    Position of the entry.
	 * @param string     $password Password of an encrypted zip ('' for none).
	 * @return resource|false
	 */
	public static function zip_stream( ZipArchive $zip, $index, $password = '' ) {
		$index = (int) $index;
		if ( method_exists( $zip, 'getStreamIndex' ) ) {
			return $zip->getStreamIndex( $index ); // PHP 8.2 and later.
		}
		$stat = $zip->statIndex( $index );
		if ( ! is_array( $stat ) ) {
			return false;
		}
		if ( $zip->locateName( (string) $stat['name'] ) === $index ) {
			if ( '' !== (string) $password && ! empty( $stat['encryption_method'] ) ) {
				$context = stream_context_create( array( 'zip' => array( 'password' => (string) $password ) ) );
				return @fopen( 'zip://' . $zip->filename . '#' . $stat['name'], 'rb', false, $context ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged -- An entry of a zip, read as a stream; a wrong password is told by the caller.
			}
			return $zip->getStream( (string) $stat['name'] );
		}
		// Before PHP 8.2, a later copy of a name repeated can only be read whole: within a limit.
		if ( (int) $stat['size'] > self::ZIP_REPETIDA ) {
			return false;
		}
		$data = $zip->getFromIndex( $index );
		$tmp  = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A stream in memory.
		if ( false === $data || ! $tmp ) {
			return false;
		}
		fwrite( $tmp, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- A stream in memory.
		rewind( $tmp );
		return $tmp;
	}

	/**
	 * Absolute path of a subfolder, with a trailing slash, created when missing.
	 *
	 * @param string $sub One of SUBCARPETAS.
	 * @return string
	 */
	public static function dir( $sub ) {
		if ( ! in_array( $sub, self::SUBCARPETAS, true ) ) {
			$sub = 'temp';
		}
		$path = self::base() . $sub . '/';
		if ( ! is_dir( $path ) ) {
			self::prepare();
		}
		return $path;
	}

	/**
	 * Creates the folder and its subfolders, closed to the web.
	 *
	 * @return bool Whether the folder can be written.
	 */
	public static function prepare() {
		$base = self::base();

		foreach ( array_merge( array( '' ), self::SUBCARPETAS ) as $sub ) {
			$path = $base . $sub;
			if ( ! is_dir( $path ) && ! wp_mkdir_p( $path ) ) {
				return false;
			}
			self::close( trailingslashit( $path ) );
		}

		return wp_is_writable( $base );
	}

	/**
	 * Closes a folder to the web.
	 *
	 * @param string $path Folder, with a trailing slash.
	 * @return void
	 */
	private static function close( $path ) {
		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "# APG Backup Suite\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<authorization>\n\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n\t</system.webServer>\n</configuration>\n",
		);

		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $path . $name ) ) {
				file_put_contents( $path . $name, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Small files in the folder of the plugin; WP_Filesystem may need credentials that a scheduled task does not have.
			}
		}
	}

	/**
	 * Writes a working file and checks every byte: a full disk or a quota stops the job instead
	 * of leaving a list cut short that a later phase would take as whole.
	 *
	 * @param string   $file File.
	 * @param string   $data Content.
	 * @param int|null $at   Null to replace the file; otherwise the bytes of it already confirmed,
	 *                       after which $data goes (whatever a request that died left after them
	 *                       is cut first).
	 * @return int Bytes of the file now.
	 * @throws APG_Backup_Error When the disk refuses it.
	 */
	public static function write( $file, $data, $at = null ) {
		$data = (string) $data;
		if ( null === $at ) {
			if ( strlen( $data ) !== (int) file_put_contents( $file, $data ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Working file of a job; WP_Filesystem may need credentials that a scheduled task does not have.
				throw new APG_Backup_Error( 'disk_write', 'A working file cannot be written: ' . basename( $file ), true );
			}
			return strlen( $data );
		}
		$handle = fopen( $file, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- See above.
		$ok     = $handle && ftruncate( $handle, (int) $at ) && 0 === fseek( $handle, (int) $at ) && ( '' === $data || strlen( $data ) === (int) fwrite( $handle, $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- See above.
		if ( $handle ) {
			$ok = fflush( $handle ) && $ok;
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
		}
		if ( ! $ok ) {
			throw new APG_Backup_Error( 'disk_write', 'A working file cannot be written: ' . basename( $file ), true );
		}
		return (int) $at + strlen( $data );
	}

	/**
	 * Reads a working file written as JSON: gone or damaged, the job stops.
	 *
	 * @param string $file File.
	 * @return array
	 * @throws APG_Backup_Error When it is gone or is not whole.
	 */
	public static function read_json( $file ) {
		$data = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Working file.
		if ( ! is_array( $data ) ) {
			throw new APG_Backup_Error( 'work_lost', 'A working file of the job is gone or damaged: ' . basename( $file ) );
		}
		return $data;
	}

	/**
	 * Empties the working folders (temp, restore, and cache, which no version uses now) of
	 * files older than a day: those of a job that was cut short with no chance to tidy up. The
	 * files of the job that runs and of the one set aside stay, however old they are: a
	 * conversion can go on for days.
	 *
	 * @return void
	 */
	public static function clean_temp() {
		$busy = array();
		foreach ( array( APG_Backup_Runner::OPTION, APG_Backup_Runner::OPTION_PARKED ) as $slot ) {
			$job = APG_Backup_State::get( $slot );
			if ( is_array( $job ) ) {
				$busy += array_flip( self::work_files( $job ) );
			}
		}
		// The local copies of the lists of the backups: the last one used of each destination, which
		// the next backup reads, and those a job is using. As text (those of before 0.3.0), none.
		$lists = array();
		foreach ( (array) glob( self::dir( 'temp' ) . 'snapshot-*' ) as $file ) {
			if ( is_string( $file ) && filemtime( $file ) < time() - HOUR_IN_SECONDS ) {
				$lists[ $file ] = filemtime( $file );
			}
		}
		arsort( $lists );
		$seen = array();
		foreach ( array_keys( $lists ) as $file ) {
			$repo = preg_replace( '/-\d{8}-\d{6}-[a-z0-9]{4}\.json(\.gz)?$/', '', basename( $file ) );
			if ( isset( $seen[ $repo ] ) || '.gz' !== substr( $file, -3 ) ) {
				wp_delete_file( $file );
			} else {
				$seen[ $repo ] = true;
			}
		}
		foreach ( array( 'temp', 'restore' ) as $sub ) {
			foreach ( (array) glob( self::dir( $sub ) . '*' ) as $file ) {
				$file = wp_normalize_path( $file );
				if ( is_file( $file ) && ! in_array( basename( $file ), array( 'index.php', '.htaccess', 'web.config' ), true ) && ! isset( $busy[ $file ] ) && filemtime( $file ) < time() - DAY_IN_SECONDS ) {
					wp_delete_file( $file );
				}
			}
		}
		self::clean_conversions();
		self::clean_others();
		APG_Backup_State::set( 'tidy', array( time(), self::used() ) );
	}

	/**
	 * Deletes what conversions that no job goes on with left: their folders in restore/ and their
	 * tables aside. Each can take as much as the website.
	 *
	 * @return void
	 */
	public static function clean_conversions() {
		global $wpdb;
		$runs   = array();
		$tables = array();
		// What there is first, and whose it is afterwards: a conversion is noted before it makes its
		// folder. The running job is looked at twice, for one that is set aside or comes back meanwhile.
		$dirs  = (array) glob( self::dir( 'restore' ) . 'convert-*', GLOB_ONLYDIR );
		$aside = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( 'apgbc' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Working tables of this plugin.
		foreach ( array( APG_Backup_Runner::OPTION, APG_Backup_Runner::OPTION_PARKED, APG_Backup_Runner::OPTION ) as $slot ) {
			$job = APG_Backup_State::get( $slot );
			if ( is_array( $job ) && isset( $job['state']['c']['base'] ) ) {
				$runs[] = basename( (string) $job['state']['c']['base'] );
			}
			if ( is_array( $job ) && ! empty( $job['state']['u']['work'] ) ) {
				$tables[] = (string) $job['state']['u']['work'];
			}
		}
		foreach ( $dirs as $dir ) {
			if ( is_string( $dir ) && ! in_array( basename( $dir ), $runs, true ) ) {
				self::delete_inside( $dir );
				APG_Backup_Log::add( 'info', 'What an old conversion left was deleted', array( 'folder' => basename( $dir ) ) );
			}
		}
		foreach ( $aside as $table ) {
			if ( preg_match( '/^(apgbc[a-z0-9]{4}_)/', (string) $table, $m ) && ! in_array( $m[1], $tables, true ) ) {
				$wpdb->query( 'DROP TABLE IF EXISTS `' . str_replace( '`', '``', $table ) . '`' ); // phpcs:ignore WordPress.DB -- See above; the name comes from the database.
			}
		}
	}

	/**
	 * Free room a disk is always left with: a twentieth of it, between 1 and 5 GB.
	 *
	 * @param string $dir Folder.
	 * @return float Bytes.
	 */
	public static function margin( $dir ) {
		$total = function_exists( 'disk_total_space' ) ? @disk_total_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not every host tells.
		/**
		 * Filters the free room, in bytes, that the works that can wait leave on the disk.
		 *
		 * @param float  $margin Bytes.
		 * @param string $dir    Folder.
		 */
		return (float) apply_filters( 'apg_backup_margen_disco', min( 5 * GB_IN_BYTES, max( GB_IN_BYTES, (float) $total / 20 ) ), $dir );
	}

	/**
	 * Whether some bytes fit in a folder and leave the disk its margin.
	 *
	 * @param string $dir   Folder.
	 * @param float  $bytes Bytes.
	 * @return bool Also when the host does not tell.
	 */
	public static function fits( $dir, $bytes ) {
		$dir = (string) $dir;
		while ( '' !== $dir && ! is_dir( $dir ) && dirname( $dir ) !== $dir ) {
			$dir = dirname( $dir );
		}
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not every host tells.
		return false === $free || $free >= (float) $bytes + self::margin( $dir );
	}

	/**
	 * Bytes of the working folder.
	 *
	 * @return float
	 */
	public static function used() {
		$bytes = 0.0;
		$base  = self::base();
		if ( ! is_dir( $base ) ) {
			return $bytes;
		}
		$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD );
		foreach ( $items as $item ) {
			$stat = @lstat( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Deleted meanwhile.
			// A second name of a file of the website takes no room.
			$bytes += $stat && $stat['nlink'] < 2 ? (float) $stat['size'] : 0;
		}
		return $bytes;
	}

	/**
	 * Once a day, at the end of a job too: a website whose scheduled tasks do not run never
	 * tidied up.
	 *
	 * @return void
	 */
	public static function tidy_up() {
		$last = (array) APG_Backup_State::get( 'tidy', array() );
		if ( isset( $last[0] ) && time() - (int) $last[0] < DAY_IN_SECONDS ) {
			return;
		}
		self::clean_temp();
	}

	/**
	 * The working files of a job: every path its state holds inside temp/ or restore/, and the
	 * files there named after its run.
	 *
	 * @param array $job Job.
	 * @return array Paths, normalized.
	 */
	public static function work_files( array $job ) {
		$roots = array( wp_normalize_path( self::base() . 'temp/' ), wp_normalize_path( self::base() . 'restore/' ) );
		$found = array();
		$state = isset( $job['state'] ) && is_array( $job['state'] ) ? $job['state'] : array();
		array_walk_recursive(
			$state,
			function ( $value ) use ( $roots, &$found ) {
				if ( ! is_string( $value ) || '' === $value || false !== strpos( $value, '..' ) ) {
					return;
				}
				$path = wp_normalize_path( $value );
				foreach ( $roots as $root ) {
					if ( 0 === strpos( $path, $root ) && strlen( $path ) > strlen( $root ) ) {
						$found[ $path ] = true;
					}
				}
			}
		);
		$run = isset( $state['run'] ) ? (string) $state['run'] : '';
		if ( preg_match( '/^[a-z]?\d{8}-\d{6}-[a-z0-9]{4}$/', $run ) ) {
			foreach ( $roots as $root ) {
				foreach ( (array) glob( $root . '*' . $run . '*' ) as $file ) {
					$found[ wp_normalize_path( $file ) ] = true;
				}
			}
		}
		return array_keys( $found );
	}

	/**
	 * Deletes the working files of a job that did not finish well (cancelled or failed): it
	 * will never go on from them, and a retry starts again.
	 *
	 * @param array $job Job.
	 * @return void
	 */
	public static function drop_work( array $job ) {
		$run = isset( $job['state']['run'] ) ? (string) $job['state']['run'] : '';
		foreach ( self::work_files( $job ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
				if ( is_file( $file . '.idx' ) ) { // Of a map of versions (APG_Backup_Mapa).
					wp_delete_file( $file . '.idx' );
				}
			} elseif ( '' !== $run && is_dir( $file ) && false !== strpos( basename( $file ), $run ) ) {
				// A folder of its own (named after its run), never a shared one.
				self::delete_inside( $file );
			}
		}
	}

	/**
	 * Deletes the folder and everything in it (uninstall).
	 *
	 * @return void
	 */
	public static function destroy() {
		foreach ( self::entries() as $entry ) {
			wp_delete_file( $entry );
		}
		$name = get_site_option( self::OPTION );
		if ( ! is_string( $name ) || ! preg_match( '/^apg-backup-suite-[a-z0-9]{12}$/', $name ) ) {
			return;
		}
		self::remove( trailingslashit( WP_CONTENT_DIR ) . $name );
		delete_site_option( self::OPTION );
	}

	/**
	 * Entry files of the emergency restorer in wp-content (APG_Backup_Emergencia::entry()).
	 *
	 * The restorer lives in the working folder, which is closed to the web; what answers is a
	 * file of its own name in wp-content that loads it, so its address never tells the name of
	 * the working folder (on a server that ignores .htaccess, that name is what keeps the
	 * temporary files out of reach).
	 *
	 * @return string[]
	 */
	public static function entries() {
		$out = array();
		foreach ( (array) glob( trailingslashit( WP_CONTENT_DIR ) . 'apg-backup-emergencia-*.php' ) as $file ) {
			if ( preg_match( '/^apg-backup-emergencia-[a-z0-9]{16}\.php$/', basename( (string) $file ) ) ) {
				$out[] = (string) $file;
			}
		}
		return $out;
	}

	/**
	 * Deletes a folder of work and its contents, only inside the folder of the plugin.
	 *
	 * @param string $dir Folder.
	 * @return void
	 */
	public static function delete_inside( $dir ) {
		$dir  = rtrim( wp_normalize_path( (string) $dir ), '/' );
		$base = rtrim( wp_normalize_path( self::base() ), '/' );
		if ( '' !== $dir && 0 === strpos( $dir, $base . '/' ) && false === strpos( $dir, '/../' ) ) {
			self::remove( $dir );
		}
	}

	/**
	 * Deletes a file, a link or a folder with everything inside. A link is removed, never followed.
	 *
	 * @param string $dir Path.
	 * @return void
	 */
	public static function remove( $dir ) {
		if ( is_link( $dir ) || is_file( $dir ) ) {
			wp_delete_file( $dir );
			return;
		}
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST,
			// A folder that another request deletes meanwhile is one less to delete, not a fatal error.
			RecursiveIteratorIterator::CATCH_GET_CHILD
		);
		foreach ( $items as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Emptied first; WP_Filesystem is not loaded in every request that ends a job, nor during uninstall.
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- See above.
	}
}
