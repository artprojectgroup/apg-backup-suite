<?php
/**
 * Exporting a backup to one file to download.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * A backup as one ZIP that opens without the plugin, to keep it offline or hand it over: the
 * files in files.tar.gz and the database in database.sql.gz (CREATE TABLE and INSERT, for any
 * MySQL or MariaDB), from the website as it was at the moment of the backup
 * (APG_Backup_Copias::sources_at()). With a password the ZIP is encrypted with AES-256.
 *
 * It is a job of its own, in resumable steps (APG_Backup_Fase_Exportar). The file is kept a day
 * in the working folder (APG_Backup_Storage::clean_temp()) and downloaded from the screen.
 */
final class APG_Backup_Exportacion {

	/**
	 * File inside the ZIP that says where it came from, for the import of the full version.
	 */
	const META = 'backup.json';

	/**
	 * State: exports ready, ID of the job => array( path, snapshot, what, site, size, encrypted, created ).
	 */
	const ESTADO = 'exports';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_filter( 'apg_backup_tipos', array( __CLASS__, 'types' ) );
		add_action( 'apg_backup_trabajo_terminado', array( __CLASS__, 'forget_password' ) );
	}

	/**
	 * The password of a ZIP never stays in the state of the last job, whatever its end.
	 *
	 * @param array $job Job that ended.
	 * @return void
	 */
	public static function forget_password( array $job ) {
		if ( 'export' !== $job['type'] ) {
			return;
		}
		$last = APG_Backup_State::get( APG_Backup_Runner::OPTION_LAST );
		if ( is_array( $last ) && isset( $last['state']['args']['password'] ) ) {
			unset( $last['state']['args']['password'] );
			APG_Backup_State::set( APG_Backup_Runner::OPTION_LAST, $last );
		}
	}

	/**
	 * Adds the job "export".
	 *
	 * @param array $types Types of job.
	 * @return array
	 */
	public static function types( $types ) {
		$types['export'] = array(
			'export' => 'APG_Backup_Fase_Exportar',
		);
		return $types;
	}

	/**
	 * Starts an export.
	 *
	 * @param string $snapshot ID of the backup.
	 * @param string $what     full, files or db.
	 * @param string $password Password of the ZIP ('' for none).
	 * @param int    $site     In a network, a site to export as a website of its own (0: all).
	 * @param array  $extra    More arguments of the job (email: the copy by e-mail).
	 * @return array|WP_Error The job, or why it did not start.
	 */
	public static function start( $snapshot, $what = 'full', $password = '', $site = 0, array $extra = array() ) {
		// The free version downloads the whole website, without a password.
		$whole = true;
		if ( $whole ) {
			$what     = 'full';
			$password = '';
			$site     = 0;
		}
		$snapshot = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $snapshot );
		$what     = in_array( $what, array( 'full', 'files', 'db' ), true ) ? $what : 'full';
		$site     = is_multisite() ? absint( $site ) : 0;
		if ( '' === $snapshot || ! isset( APG_Backup_Copias::points()[ $snapshot ] ) ) {
			return new WP_Error( 'apg_backup_nothing', __( 'Choose what to restore.', 'apg-backup-suite' ) );
		}
		if ( $site && ! get_site( $site ) ) {
			return new WP_Error( 'site_missing', __( 'That site is not in the network any more.', 'apg-backup-suite' ) );
		}
		if ( '' !== $password && ( ! defined( 'ZipArchive::EM_AES_256' ) || ! method_exists( 'ZipArchive', 'setEncryptionName' ) ) ) {
			return new WP_Error( 'no_zip_encryption', __( 'This server cannot encrypt ZIP files (PHP without libzip 1.2 or newer): export without a password, or keep the backups encrypted on the destinations.', 'apg-backup-suite' ) );
		}
		// GDPR: with encryption required, a whole copy never leaves in a ZIP without a password.
		if ( '' === $password && APG_Backup_Settings::get( 'require_encryption' ) ) {
			return new WP_Error( 'export_needs_password', __( 'Encryption is required in Privacy: give the ZIP a password.', 'apg-backup-suite' ) );
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'no_zip', __( 'This server cannot make ZIP files (PHP without the zip extension).', 'apg-backup-suite' ) );
		}
		$args = array(
			'snapshot' => $snapshot,
			'what'     => $what,
			'site'     => $site,
		);
		if ( '' !== $password ) {
			$args['encrypt']  = true; // Asked for: the job fails rather than make it without.
			$args['password'] = APG_Backup_Destinos::encrypt( $password );
			if ( '' === $args['password'] ) {
				return new WP_Error( 'no_encrypt', __( 'This server cannot encrypt (PHP without OpenSSL or AES-256-GCM): passwords and keys are never kept in clear, so nothing was saved.', 'apg-backup-suite' ) );
			}
		}
		return APG_Backup_Runner::start( 'export', $args + array_intersect_key( $extra, array( 'email' => true ) ) );
	}

	/**
	 * What to read, and from where, to have some parts of the website as they were at the
	 * moment of a backup: for each backup that holds them then (APG_Backup_Copias::sources_at()),
	 * the destination that gives them. Used by the export and by the test of a restore.
	 *
	 * @param string $snapshot ID of the backup.
	 * @param array  $needed   Parts.
	 * @return array List of array( dest, repo, src, files => parts of files, db => bool ).
	 * @throws APG_Backup_Error When a part is on no destination.
	 */
	public static function items( $snapshot, array $needed ) {
		$sources = APG_Backup_Copias::sources_at( $snapshot );
		$left    = array();
		foreach ( $needed as $part ) {
			if ( ! isset( $sources[ $part ] ) ) {
				throw new APG_Backup_Error( 'parts_missing', 'No backup up to that moment holds a part.' );
			}
			$left[ $part ] = $sources[ $part ];
		}
		$items = array();
		foreach ( array_unique( array_values( $left ) ) as $src ) {
			foreach ( APG_Backup_Fase_R_Preparar::targets( $src, true ) as $target ) {
				$mine = array();
				foreach ( (array) $target[1] as $part ) {
					if ( isset( $left[ $part ] ) && $left[ $part ] === $src ) {
						$mine[] = $part;
						unset( $left[ $part ] );
					}
				}
				if ( $mine ) {
					$items[] = array(
						'dest'  => $target[0],
						'repo'  => isset( $target[2] ) ? $target[2] : '',
						'src'   => $src,
						'files' => array_values( array_diff( $mine, array( 'database' ) ) ),
						'db'    => in_array( 'database', $mine, true ),
					);
				}
			}
		}
		if ( $left ) {
			throw new APG_Backup_Error( 'parts_missing', 'Some parts of that backup are on no destination now.' );
		}
		return $items;
	}

	/**
	 * Exports ready to download, those whose file is still there.
	 *
	 * @return array
	 */
	public static function ready() {
		$out = array();
		foreach ( (array) APG_Backup_State::get( self::ESTADO, array() ) as $id => $item ) {
			if ( is_array( $item ) && ! empty( $item['path'] ) && is_file( $item['path'] ) ) {
				$out[ $id ] = $item;
			}
		}
		if ( count( $out ) !== count( (array) APG_Backup_State::get( self::ESTADO, array() ) ) ) {
			APG_Backup_State::set( self::ESTADO, $out );
		}
		return $out;
	}

	/**
	 * Notes an export ready.
	 *
	 * @param string $id   ID of the job.
	 * @param array  $item Data.
	 * @return void
	 */
	public static function remember( $id, array $item ) {
		$list        = self::ready();
		$list[ $id ] = $item;
		APG_Backup_State::set( self::ESTADO, $list );
	}

	/**
	 * Deletes an export.
	 *
	 * @param string $id ID of the job.
	 * @return void
	 */
	public static function forget( $id ) {
		$list = self::ready();
		if ( isset( $list[ $id ] ) ) {
			wp_delete_file( $list[ $id ]['path'] );
			unset( $list[ $id ] );
			APG_Backup_State::set( self::ESTADO, $list );
		}
	}

	/**
	 * Where the export says it came from: the origin of the backup or, for a site of a network
	 * exported as a website of its own, that site as if it were one.
	 *
	 * @param array $source Origin in the manifest of the backup.
	 * @param int   $site   Site exported alone (0: all).
	 * @return array
	 */
	public static function source_of( array $source, $site ) {
		$uploads = wp_upload_dir( null, false );
		if ( ! $site ) {
			$source['uploads_url'] = $uploads['baseurl'];
			return $source;
		}
		$source['url']         = get_home_url( $site );
		$source['site_url']    = get_site_url( $site );
		$source['uploads_url'] = untrailingslashit( get_site_url( $site ) ) . '/wp-content/uploads';
		$source['multisite']   = false;
		$source['subdomain']   = false;
		$source['sites']       = array();
		$source['from_site']   = (int) $site;
		return $source;
	}

	/**
	 * Whether the uploads of a site are not in uploads/sites/N, but in a folder shared by the
	 * sites of the network (a plugin that filters upload_dir).
	 *
	 * @param int $site Site.
	 * @return bool
	 */
	public static function shared_uploads( $site ) {
		if ( ! is_multisite() || $site <= 1 ) {
			return false;
		}
		switch_to_blog( (int) $site );
		$up = wp_upload_dir( null, false );
		restore_current_blog();
		return ! preg_match( '#/sites/' . (int) $site . '/?$#', wp_normalize_path( $up['basedir'] ) );
	}


	/**
	 * Path in the export of a file of the backup, for a site exported as a website of its own:
	 * its uploads (uploads/sites/N) go to uploads/, those of the other sites are left out, and so
	 * is the configuration of the network (wp-config.php names the network). Null: left out.
	 *
	 * When the sites of the network share one folder of uploads (a plugin that filters
	 * upload_dir), the site takes those of that folder, as the main site does.
	 *
	 * @param string $path   Path of the backup.
	 * @param int    $site   Site.
	 * @param bool   $shared Whether its uploads are not in uploads/sites/N.
	 * @return string|null
	 */
	public static function site_path( $path, $site, $shared = false ) {
		if ( 'config' === APG_Backup_Fuentes::component( $path ) ) {
			return null;
		}
		if ( ! preg_match( '#^((?:content/)?uploads)(/.*)?$#', $path, $m ) ) {
			return $path;
		}
		$rest = isset( $m[2] ) ? $m[2] : '';
		if ( preg_match( '#^/sites/(\d+)(/.*)?$#', $rest, $n ) ) {
			return (int) $n[1] === (int) $site && 1 !== (int) $site && ! $shared ? $m[1] . ( isset( $n[2] ) ? $n[2] : '' ) : null;
		}
		return 1 === (int) $site || $shared ? $path : ( '' === $rest ? $path : null );
	}

	/**
	 * Name in the export of a table of the backup, for a site exported as a website of its own:
	 * its tables with the prefix of the network, and users and usermeta; nothing else. Null:
	 * left out.
	 *
	 * @param string $table Table.
	 * @param int    $site  Site.
	 * @param string $base  Prefix of the network.
	 * @return string|null
	 */
	public static function site_table( $table, $site, $base ) {
		if ( '' === $base || 0 !== strpos( $table, $base ) ) {
			return null;
		}
		$rest = substr( $table, strlen( $base ) );
		if ( in_array( $rest, array( 'users', 'usermeta' ), true ) ) {
			return $table;
		}
		if ( 1 === (int) $site ) {
			return preg_match( '/^\d+_/', $rest ) || in_array( $rest, APG_Backup_Fuentes::network_tables(), true ) ? null : $table;
		}
		$own = (int) $site . '_';
		return 0 === strpos( $rest, $own ) && '' !== substr( $rest, strlen( $own ) ) ? $base . substr( $rest, strlen( $own ) ) : null;
	}


	/**
	 * Escapes a value for an SQL file, without a connection (the escaping of MySQL).
	 *
	 * @param string|null $value Value.
	 * @return string
	 */
	public static function sql_value( $value ) {
		if ( null === $value ) {
			return 'NULL';
		}
		return "'" . strtr(
			(string) $value,
			array(
				'\\'   => '\\\\',
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"'"    => "\\'",
				'"'    => '\\"',
				"\x1a" => '\\Z',
			)
		) . "'";
	}

	/**
	 * A header of tar (ustar; a longer name goes in a pax header before it).
	 *
	 * @param string $name  Path inside the archive.
	 * @param int    $size  Bytes.
	 * @param int    $mtime Date.
	 * @param string $type  0 file, 5 folder, 2 link.
	 * @param string $mode  Permissions, octal.
	 * @param string $link  Target of a link.
	 * @return string
	 */
	public static function tar_header( $name, $size, $mtime, $type = '0', $mode = '644', $link = '' ) {
		$out = '';
		// Over 8 GB the size does not fit in its 11 octal digits: it goes in the pax header and
		// the ustar field says 0, as GNU tar and bsdtar write it.
		$big = $size > 8589934591;
		if ( strlen( $name ) > 99 || strlen( $link ) > 99 || $big ) {
			$pax = self::pax( 'path', $name ) . ( '' !== $link ? self::pax( 'linkpath', $link ) : '' ) . ( $big ? self::pax( 'size', (string) $size ) : '' );
			$out = self::block( 'PaxHeader/' . substr( md5( $name ), 0, 16 ), strlen( $pax ), $mtime, 'x', '644', '' ) . str_pad( $pax, (int) ( ceil( strlen( $pax ) / 512 ) * 512 ), "\0" );
		}
		return $out . self::block( substr( $name, 0, 99 ), $big ? 0 : $size, min( max( 0, (int) $mtime ), 8589934591 ), $type, $mode, substr( $link, 0, 99 ) );
	}

	/**
	 * A record of a pax header.
	 *
	 * @param string $key   Key.
	 * @param string $value Value.
	 * @return string
	 */
	private static function pax( $key, $value ) {
		$body = ' ' . $key . '=' . $value . "\n";
		$len  = strlen( $body ) + 1;
		while ( strlen( $len . $body ) !== $len ) {
			$len = strlen( $len . $body );
		}
		return $len . $body;
	}

	/**
	 * One block of 512 bytes of a tar header.
	 *
	 * @param string $name  Name.
	 * @param int    $size  Bytes.
	 * @param int    $mtime Date.
	 * @param string $type  Type.
	 * @param string $mode  Permissions.
	 * @param string $link  Link.
	 * @return string
	 */
	private static function block( $name, $size, $mtime, $type, $mode, $link ) {
		$h   = str_pad( $name, 100, "\0" )
			. str_pad( sprintf( '%07o', octdec( $mode ) & 0777 ), 8, "\0" )
			. str_pad( '0000000', 8, "\0" )
			. str_pad( '0000000', 8, "\0" )
			. str_pad( sprintf( '%011o', $size ), 12, "\0" )
			. str_pad( sprintf( '%011o', max( 0, $mtime ) ), 12, "\0" )
			. '        '
			. $type
			. str_pad( $link, 100, "\0" )
			. "ustar\0" . '00'
			. str_pad( '', 32, "\0" ) . str_pad( '', 32, "\0" )
			. str_pad( '', 8, "\0" ) . str_pad( '', 8, "\0" )
			. str_pad( '', 155, "\0" );
		$h   = str_pad( $h, 512, "\0" );
		$sum = 0;
		for ( $i = 0; $i < 512; $i++ ) {
			$sum += ord( $h[ $i ] );
		}
		return substr_replace( $h, sprintf( '%06o', $sum ) . "\0 ", 148, 8 );
	}
}
