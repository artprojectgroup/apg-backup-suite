<?php
/**
 * Switch from Total Upkeep (BoldGrid Backup).
 *
 * Where everything lives: docs/importar/total-upkeep.md.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Its settings are the network option boldgrid_backup_settings: the days and the time of its one
 * schedule, how many backups it keeps, its e-mail, the tables and folders left out, its folder
 * (backup_directory) and its FTP/SFTP (remote.ftp), each value of a storage encrypted with
 * AES-256-CBC by the keys of wp-config.php. Its backups are one ZIP each,
 * boldgrid-backup-{site}-{id}-{Ymd-His}.zip (UTC), with the paths of the folder of WordPress, its
 * dump {DB_NAME}.{Ymd-His}.sql and its data in a .log beside it and inside it.
 */
final class APG_Backup_Relevo_Totalupkeep extends APG_Backup_Relevo_Origen {

	/**
	 * Main file.
	 */
	const FILE = 'boldgrid-backup/boldgrid-backup.php';

	/**
	 * Its paid add-on, which needs it.
	 */
	const OTROS = array( 'boldgrid-backup-premium/boldgrid-backup-premium.php' );

	/**
	 * Its scheduled tasks of WP-Cron (the lines it writes in the crontab of the server are removed
	 * by its own deactivation).
	 */
	const CRON = array( 'boldgrid_backup_wp_cron_backup', 'boldgrid_backup_wp_cron_restore', 'boldgrid_backup_wp_cron_run_jobs' );

	/**
	 * Its exclusions of folders by default (Boldgrid_Backup_Admin_Folder_Exclusion).
	 */
	const POR_DEFECTO = array( '.git', 'node_modules', 'wp-content/cache', '*.zip', '*.gz', '*.tar', '*.tgz', '*.7z', '*.rar', '*.wpress', '*.tmp' );

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'Total Upkeep';
	}

	/**
	 * Its settings, as it keeps them (of the network).
	 *
	 * @return array
	 */
	private static function raw() {
		$s = get_site_option( 'boldgrid_backup_settings', array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * A value of a storage decrypted (Boldgrid_Backup_Admin_Crypt::crypt(): AES-256-CBC, key the
	 * sha256 in hex of AUTH_KEY, vector the first 16 characters of that of SECURE_AUTH_KEY, in
	 * base64, and again in base64). A value it did not encrypt (a boolean) stays as it is.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function decrypt( $value ) {
		if ( ! is_string( $value ) || '' === $value || ! defined( 'AUTH_KEY' ) || ! defined( 'SECURE_AUTH_KEY' ) ) {
			return $value;
		}
		$key = hash( 'sha256', AUTH_KEY );
		$iv  = substr( hash( 'sha256', SECURE_AUTH_KEY ), 0, 16 );
		// Base64 twice: that of OpenSSL (options 0) and its own.
		$plain = openssl_decrypt( (string) base64_decode( $value, true ), 'AES-256-CBC', $key, 0, $iv ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- How it keeps them.
		return false === $plain ? $value : $plain;
	}

	/**
	 * Its folder of backups.
	 *
	 * @return string
	 */
	private static function folder() {
		$s = self::raw();
		return isset( $s['backup_directory'] ) && '' !== trim( (string) $s['backup_directory'] ) ? untrailingslashit( wp_normalize_path( (string) $s['backup_directory'] ) ) : '';
	}

	/**
	 * Whether it was set up.
	 *
	 * @return bool
	 */
	protected static function configured() {
		return (bool) self::raw();
	}

	/**
	 * Whether it is making a backup: its mark of a backup in progress (in_progress of its
	 * settings, when it began), of the last hour.
	 *
	 * @return bool
	 */
	public static function busy() {
		$s     = self::raw();
		$since = isset( $s['in_progress'] ) ? (int) $s['in_progress'] : 0;
		return $since > 0 && time() - $since < HOUR_IN_SECONDS;
	}

	/**
	 * Its settings as settings of this plugin.
	 *
	 * @return array
	 */
	public static function settings() {
		$o = self::raw();
		if ( ! $o ) {
			return array();
		}
		$s    = array();
		$days = 0;
		foreach ( array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' ) as $day ) {
			$days += empty( $o['schedule'][ 'dow_' . $day ] ) ? 0 : 1;
		}
		// One schedule for all: every day it runs, or once a week; several days, every day.
		$every            = 0 === $days ? 0 : ( 1 === $days ? 168 : 24 );
		$s['files_every'] = $every;
		$s['db_every']    = $every;
		if ( $days && isset( $o['schedule']['tod_h'], $o['schedule']['tod_m'] ) ) {
			$h = (int) $o['schedule']['tod_h'] % 12;
			if ( isset( $o['schedule']['tod_a'] ) && 'PM' === strtoupper( (string) $o['schedule']['tod_a'] ) ) {
				$h += 12;
			}
			$s['start_time'] = sprintf( '%02d:%02d', $h, min( 59, (int) $o['schedule']['tod_m'] ) );
		}
		if ( ! empty( $o['retention_count'] ) ) {
			$s['keep_last'] = min( 99, absint( $o['retention_count'] ) );
		}
		$to = self::emails( isset( $o['notification_email'] ) ? $o['notification_email'] : '' );
		if ( '' !== $to ) {
			$s['report_email'] = $to;
			$s['report_on']    = ! isset( $o['notifications']['backup'] ) || ! empty( $o['notifications']['backup'] ) ? 'always' : 'errors';
		}
		if ( ! empty( $o['exclude_tables'] ) && is_array( $o['exclude_tables'] ) ) {
			$s['tables_exclude'] = implode( "\n", array_map( 'strval', $o['exclude_tables'] ) );
		}
		$exclude = array();
		foreach ( explode( ',', isset( $o['folder_exclusion_exclude'] ) ? (string) $o['folder_exclusion_exclude'] : '' ) as $part ) {
			$part = trim( wp_normalize_path( trim( $part ) ), '/' );
			if ( '' === $part || in_array( $part, self::POR_DEFECTO, true ) ) {
				continue;
			}
			if ( preg_match( '/^\*\.[A-Za-z0-9]+$/', $part ) || false === strpos( $part, '/' ) ) {
				$exclude[] = $part; // "*.log", or "logs": every file or folder of that name.
			} else {
				$pattern = self::content_pattern( $part );
				if ( null !== $pattern ) {
					$exclude[] = $pattern;
				}
			}
		}
		if ( $exclude ) {
			$s['exclude'] = self::exclude( $exclude );
		}
		return $s;
	}

	/**
	 * Its folder, and its FTP or SFTP when it is switched on. Its paid storages (Amazon S3,
	 * Google Drive, DreamObjects) are not in the corpus: they are not brought, and said.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		$o       = self::raw();
		$out     = array();
		if ( '' !== self::folder() ) {
			$out[] = self::local( self::folder() );
		}
		$remote = isset( $o['remote'] ) && is_array( $o['remote'] ) ? $o['remote'] : array();
		foreach ( $remote as $key => $config ) {
			if ( 'local' === $key || ! is_array( $config ) || empty( $config['enabled'] ) ) {
				continue;
			}
			if ( 'ftp' !== $key ) {
				$skipped[] = (string) $key;
				continue;
			}
			$c      = array_map( array( __CLASS__, 'decrypt' ), $config );
			$type   = isset( $c['type'] ) ? (string) $c['type'] : 'sftp';
			$folder = isset( $c['folder_name'] ) && '' !== (string) $c['folder_name'] ? (string) $c['folder_name'] : 'boldgrid_backup'; // Its first version, without a folder of its own.
			$host   = isset( $c['host'] ) ? (string) $c['host'] : '';
			$user   = isset( $c['user'] ) ? (string) $c['user'] : '';
			$pass   = isset( $c['pass'] ) ? (string) $c['pass'] : '';
			$port   = isset( $c['port'] ) ? (int) $c['port'] : 0;
			if ( '' === $host ) {
				continue;
			}
			$out[] = 'sftp' === $type
				? self::sftp( $host, $port ? $port : 22, $user, $pass, '', $folder )
				: self::ftp( $host, $port ? $port : 21, $user, $pass, $folder, 'ftpes' === $type, ! isset( $c['ftp_mode'] ) || 'active' !== $c['ftp_mode'] );
		}
		// Its folder of this server only when there is nothing else.
		$remote = array_filter(
			$out,
			function ( $item ) {
				return 'local' !== $item['dest']['type'];
			}
		);
		return $remote ? array_values( $remote ) : $out;
	}




}
