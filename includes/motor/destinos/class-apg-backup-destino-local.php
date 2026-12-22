<?php
/**
 * Destination: a folder of the server.
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * A folder of the same server. Not a real backup on its own (the server is what may be lost), but
 * useful as a second copy, for tests, and on a server whose disk is a mounted NAS.
 */
final class APG_Backup_Destino_Local implements APG_Backup_Destino {

	/**
	 * Root folder, with a trailing slash.
	 *
	 * @var string
	 */
	private $root;

	/**
	 * Whether the folder was checked for its files that close it to the web.
	 *
	 * @var bool
	 */
	private $closed = false;

	/**
	 * What follows the name of every file on the disk: '' or SELLO.
	 *
	 * @var string
	 */
	private $suffix = '';

	/**
	 * Ending of every file of a sealed folder (the one where another website sends its backup):
	 * whatever its name, no file there ends in .php or is called .htaccess, .user.ini or
	 * web.config, so neither the web server nor PHP take any of them as their own.
	 */
	const SELLO = '.apgb';

	/**
	 * Files that close the folder to the web, at its root. Never listed as part of the backups.
	 */
	const CIERRE = array(
		'.htaccess'  => "# APG Backup Suite\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
		'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<authorization>\n\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n\t</system.webServer>\n</configuration>\n",
		'index.php'  => "<?php\n// Silence is golden.\n",
	);

	/**
	 * Builds the destination.
	 *
	 * @param array $config {
	 *     @type string $path   Absolute folder.
	 *     @type bool   $sealed Whether every file goes on the disk with SELLO after its name.
	 * }
	 * @throws APG_Backup_Error When there is no folder.
	 */
	public function __construct( array $config ) {
		$path = isset( $config['path'] ) ? rtrim( str_replace( '\\', '/', (string) $config['path'] ), '/' ) : '';
		if ( '' === $path ) {
			throw new APG_Backup_Error( 'destination_config', 'The folder of the destination is missing.' );
		}
		$this->root   = $path . '/';
		$this->suffix = empty( $config['sealed'] ) ? '' : self::SELLO;
	}

	/**
	 * Absolute path of a relative one, never outside the root.
	 *
	 * @param string $remote Relative path.
	 * @param bool   $file   Whether it is a file (it takes the ending of a sealed folder).
	 * @return string
	 * @throws APG_Backup_Error When it tries to leave the root.
	 */
	private function abs( $remote, $file = true ) {
		$remote = ltrim( str_replace( '\\', '/', (string) $remote ), '/' );
		if ( preg_match( '#(^|/)\.\.(/|$)#', $remote ) ) {
			throw new APG_Backup_Error( 'bad_path', 'Path outside the destination: ' . $remote );
		}
		return $this->root . $remote . ( $file && '' !== $remote ? $this->suffix : '' );
	}

	/**
	 * Writes the files that close a folder to the web, without replacing any that is there.
	 *
	 * @param string $root Folder, with a trailing slash.
	 * @return void
	 */
	public static function shut( $root ) {
		foreach ( self::CIERRE as $name => $content ) {
			if ( ! file_exists( $root . $name ) ) {
				@file_put_contents( $root . $name, $content ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Runs without WordPress too; a folder that cannot take them is still a destination.
			}
		}
	}

	/**
	 * Creates the folder of a file.
	 *
	 * @param string $file Absolute path.
	 * @return void
	 * @throws APG_Backup_Error When it cannot.
	 */
	private function mkdir_for( $file ) {
		$dir = dirname( $file );
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Runs without WordPress too.
			throw new APG_Backup_Error( 'destination_write', 'The folder cannot be created: ' . $dir );
		}
	}

	/**
	 * Closes the folder to the web, in case it is under the document root (WordPress in a
	 * subfolder puts the default one there): Apache and IIS stop serving it, and a listing of the
	 * folder shows nothing. Only in a folder that holds backups of this plugin, and nothing that
	 * is there is replaced: the folder may be shared with something else.
	 *
	 * @return void
	 */
	private function close() {
		if ( $this->closed ) {
			return;
		}
		if ( ! is_file( $this->abs( 'config.json' ) ) && ! is_file( $this->abs( 'README.txt' ) ) ) {
			return;
		}
		$this->closed = true;
		self::shut( $this->root );
	}

	/** {@inheritDoc} */
	public function test() {
		$probe = '.apg-backup-test-' . bin2hex( random_bytes( 4 ) );
		$this->put_contents( 'ok', $probe );
		$read = $this->get_contents( $probe );
		$this->delete( $probe );
		if ( 'ok' !== $read ) {
			throw new APG_Backup_Error( 'destination_write', 'The folder cannot be written: ' . $this->root );
		}
	}

	/** {@inheritDoc} */
	public function put( $local, $remote, array &$state, $deadline ) {
		$this->close();
		$target = $this->abs( $remote );
		$this->mkdir_for( $target );
		$part = $target . '.part';

		// Without a warning of PHP: a folder that cannot be written is said once, as an error of the job.
		$in  = @fopen( $local, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Reported below.
		$out = $in ? @fopen( $part, empty( $state['offset'] ) ? 'wb' : 'ab' ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Reported below.
		if ( ! $in || ! $out ) {
			if ( $in ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local file.
			}
			throw new APG_Backup_Error( 'destination_write', 'The file cannot be copied: ' . $remote, true );
		}

		$offset = isset( $state['offset'] ) ? (int) $state['offset'] : 0;
		fseek( $in, $offset );
		while ( ! feof( $in ) && microtime( true ) < $deadline ) {
			$data = (string) fread( $in, 4194304 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Local file.
			if ( '' === $data ) {
				break;
			}
			if ( false === @fwrite( $out, $data ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Reported below.
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local file.
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local file.
				throw new APG_Backup_Error( 'destination_write', 'The file cannot be copied: ' . $remote, true );
			}
			$offset += strlen( $data );
		}
		$done = feof( $in ) || $offset >= filesize( $local );
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local file.
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local file.

		$state['offset'] = $offset;
		// A copy that cannot take its name is not done: it was said done before.
		if ( $done && ! @rename( $part, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- Reported below.
			throw new APG_Backup_Error( 'destination_write', 'The file cannot be copied: ' . $remote, true );
		}
		return $done;
	}

	/** {@inheritDoc} */
	public function put_contents( $content, $remote ) {
		$target = $this->abs( $remote );
		$this->mkdir_for( $target );
		if ( false === @file_put_contents( $target . '.part', $content ) || ! @rename( $target . '.part', $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.rename_rename -- Runs without WordPress too; reported below.
			throw new APG_Backup_Error( 'destination_write', 'The file cannot be written: ' . $remote, true );
		}
		$this->close();
	}

	/** {@inheritDoc} */
	public function get_contents( $remote ) {
		$file = $this->abs( $remote );
		if ( ! is_file( $file ) ) {
			return null;
		}
		$content = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		if ( false === $content ) {
			throw new APG_Backup_Error( 'destination_read', 'The file cannot be read: ' . $remote, true );
		}
		return $content;
	}

	/** {@inheritDoc} */
	public function get_range( $remote, $offset, $length ) {
		$file   = $this->abs( $remote );
		$handle = is_file( $file ) ? fopen( $file, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local file.
		if ( ! $handle ) {
			throw new APG_Backup_Error( 'destination_read', 'The file cannot be read: ' . $remote, true );
		}
		fseek( $handle, (int) $offset, $offset < 0 ? SEEK_END : SEEK_SET );
		$data = '';
		while ( strlen( $data ) < $length && ! feof( $handle ) ) {
			$data .= (string) fread( $handle, $length - strlen( $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Local file.
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local file.
		return $data;
	}

	/** {@inheritDoc} */
	public function download( $remote, $local ) {
		if ( ! @copy( $this->abs( $remote ), $local ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
			throw new APG_Backup_Error( 'destination_read', 'The file cannot be read: ' . $remote, true );
		}
	}

	/** {@inheritDoc} */
	public function size( $remote ) {
		$file = $this->abs( $remote );
		clearstatcache( true, $file );
		return is_file( $file ) ? (int) filesize( $file ) : null;
	}

	/** {@inheritDoc} */
	public function listing( $dir ) {
		$base = $this->abs( $dir, false );
		if ( ! is_dir( $base ) ) {
			return array();
		}
		$files = array();
		$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $items as $item ) {
			if ( $item->isFile() && '.part' !== substr( $item->getFilename(), -5 ) ) {
				$file = ltrim( substr( str_replace( '\\', '/', $item->getPathname() ), strlen( $this->root ) ), '/' );
				if ( '' !== $this->suffix ) {
					// In a sealed folder only what has the ending is a file of the backups.
					if ( substr( $file, -strlen( $this->suffix ) ) !== $this->suffix ) {
						continue;
					}
					$file = substr( $file, 0, -strlen( $this->suffix ) );
				}
				if ( ! isset( self::CIERRE[ $file ] ) ) {
					$files[] = $file;
				}
			}
		}
		sort( $files );
		return $files;
	}

	/** {@inheritDoc} */
	public function delete( $remote ) {
		$file = $this->abs( $remote );
		if ( is_file( $file ) && ! @unlink( $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Reported below.
			throw new APG_Backup_Error( 'destination_write', 'The file cannot be deleted: ' . $remote, true );
		}
	}

	/** {@inheritDoc} */
	public function move( $from, $to ) {
		$source = $this->abs( $from );
		$target = $this->abs( $to );
		if ( ! is_file( $source ) ) {
			return false;
		}
		$this->mkdir_for( $target );
		if ( ! @rename( $source, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- Reported below.
			throw new APG_Backup_Error( 'destination_write', 'The file cannot be moved: ' . $from, true );
		}
		return true;
	}
}
