<?php
/**
 * Switch from Backuply (free and Pro).
 *
 * Where everything lives: docs/importar/wpvivid-backuply.md, §1.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Files unpacked in the working folder, read in pieces.

/**
 * Its settings are options of the site where it is used (it knows nothing of networks): the
 * schedule (backuply_cron_settings), the exclusions, the e-mail and its locations, every password
 * in plain text. The free one has the whole engine; the Pro one adds protocols and the schedule.
 *
 * It has no hook of deactivation: what it registers as such is its uninstall, which deletes all
 * its settings. They are read on the activation of this plugin, while they are there; deactivating
 * it deletes nothing.
 *
 * Its backups are a .tar.gz (GNU tar, long names, several gzip members) with the files relative
 * to the folder of WordPress and its dump, softsql.sql, at the root; beside it a .info and a .log.
 */
final class APG_Backup_Relevo_Backuply extends APG_Backup_Relevo_Origen {

	/**
	 * Main file (the free one: the engine).
	 */
	const FILE = 'backuply/backuply.php';

	/**
	 * The Pro one.
	 */
	const OTROS = array( 'backuply-pro/backuply-pro.php' );

	/**
	 * Its scheduled tasks.
	 */
	const CRON = array(
		'backuply_auto_backup_cron',
		'backuply_backup_cron',
		'backuply_clean_tmp',
		'backuply_timeout_check',
		'backuply_update_quota',
		'backuply_pro_softwp_lic_updater',
	);

	/**
	 * Seconds without news after which a backup or a restore of it is dead (BACKUPLY_TIMEOUT_TIME).
	 */
	const PLAZO = 300;

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'Backuply';
	}

	/**
	 * One of its options: of the main site or, on a network where it is empty, of the first site
	 * that has it.
	 *
	 * @param string $key Option.
	 * @return mixed false when no site has it.
	 */
	private static function option( $key ) {
		$value = self::main_option( $key, false );
		if ( ( false === $value || '' === $value || array() === $value ) && is_multisite() ) {
			foreach ( get_sites(
				array(
					'number' => 200,
					'fields' => 'ids',
				)
			) as $id ) {
				$other = get_blog_option( (int) $id, $key, false );
				if ( false !== $other && '' !== $other && array() !== $other ) {
					return $other;
				}
			}
		}
		return $value;
	}

	/**
	 * An option that is a list.
	 *
	 * @param string $key Option.
	 * @return array
	 */
	private static function list_option( $key ) {
		$value = self::option( $key );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Whether it was set up.
	 *
	 * @return bool
	 */
	protected static function configured() {
		foreach ( array( 'backuply_cron_settings', 'backuply_settings', 'backuply_remote_backup_locs', 'backuply_notify_email_address', 'backuply_excludes' ) as $key ) {
			if ( false !== self::option( $key ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether it is making a backup or a restore now (news in the last five minutes).
	 *
	 * @return bool
	 */
	public static function busy() {
		$status = self::list_option( 'backuply_status' );
		if ( ! empty( $status['last_update'] ) && time() - (int) $status['last_update'] < self::PLAZO ) {
			return true;
		}
		$file = WP_CONTENT_DIR . '/backuply/restoration/restoration.php';
		return file_exists( $file ) && time() - (int) filemtime( $file ) < self::PLAZO;
	}

	/**
	 * Hours of its schedule and time ("HH:MM" or '').
	 *
	 * @param array $cron backuply_cron_settings.
	 * @return array array( hours, time ).
	 */
	private static function when( array $cron ) {
		$schedule = isset( $cron['backuply_cron_schedule'] ) ? (string) $cron['backuply_cron_schedule'] : '';
		if ( 'custom' === $schedule ) {
			// A cron of the system that calls its URL: its five fields.
			$fields = isset( $cron['backuply_custom_cron'] ) ? (array) $cron['backuply_custom_cron'] : array();
			return self::cron( implode( ' ', array_map( 'strval', $fields ) ) );
		}
		$known = array(
			'backuply_thirty_min' => 0.5,
			'backuply_one_hour'   => 1,
			'backuply_two_hours'  => 2,
			'backuply_daily'      => 24,
			'backuply_weekly'     => 168,
			'backuply_monthly'    => 720,
		);
		$hours = isset( $known[ $schedule ] ) ? $known[ $schedule ] : ( '' === $schedule ? 0 : self::schedule_hours( $schedule ) );
		$time  = '';
		$next  = $hours ? wp_next_scheduled( 'backuply_auto_backup_cron' ) : false;
		if ( $next ) {
			// No fixed time: that of its next run, in the time of the website.
			$time = gmdate( 'H:i', (int) $next + (int) round( (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) );
		}
		return array( $hours > 0 && $hours < 1 ? 1 : $hours, $time );
	}

	/**
	 * Settings of this plugin from its own.
	 *
	 * @return array
	 */
	public static function settings() {
		$cron                 = self::list_option( 'backuply_cron_settings' );
		$s                    = array();
		list( $hours, $time ) = self::when( $cron );
		$s['files_every']     = ! empty( $cron['backup_dir'] ) ? self::hours( $hours ) : 0;
		$s['db_every']        = ! empty( $cron['backup_db'] ) ? self::hours( $hours ) : 0;
		if ( ( $s['files_every'] || $s['db_every'] ) && preg_match( '/^\d\d:\d\d$/', $time ) ) {
			$s['start_time'] = $time;
		}
		// The whole folder of WordPress: its core and wp-config.php too.
		foreach ( array( 'core', 'config', 'plugins', 'themes', 'uploads', 'others' ) as $part ) {
			$s[ 'include_' . $part ] = true;
		}
		// Its exclusions: exact paths and extensions. Pieces of a name (beginning, end,
		// anywhere) have no safe equivalent; nor do its tables.
		$ex      = self::list_option( 'backuply_excludes' );
		$exclude = array();
		foreach ( isset( $ex['exact'] ) ? (array) $ex['exact'] : array() as $path ) {
			$pattern = self::content_pattern( (string) $path );
			if ( null !== $pattern ) {
				$exclude[] = $pattern;
			}
		}
		foreach ( isset( $ex['extension'] ) ? (array) $ex['extension'] : array() as $ext ) {
			$ext = trim( (string) $ext, ". \t" );
			if ( preg_match( '/^[A-Za-z0-9]+$/', $ext ) ) {
				$exclude[] = '*.' . $ext;
			}
		}
		if ( $exclude ) {
			$s['exclude'] = self::exclude( $exclude );
		}
		if ( isset( $cron['backup_rotation'] ) && (int) $cron['backup_rotation'] > 0 ) {
			$s['keep_last'] = (int) $cron['backup_rotation'];
		}
		// One address, told when a backup ends well and when it fails.
		$to = self::emails( (string) self::option( 'backuply_notify_email_address' ) );
		if ( '' !== $to ) {
			$s['report_email'] = $to;
			$s['report_on']    = 'always';
		} else {
			$s['report_on'] = 'never';
		}
		return $s;
	}

	/**
	 * Its locations: that of its schedule and that of its backups by hand, or all of them; the
	 * folder of this server when there is none.
	 *
	 * @param array $skipped Names of its locations with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		$locs    = self::list_option( 'backuply_remote_backup_locs' );
		$cron    = self::list_option( 'backuply_cron_settings' );
		$manual  = self::list_option( 'backuply_settings' );
		$ids     = array();
		foreach ( array( $cron, $manual ) as $set ) {
			if ( isset( $set['backup_location'] ) && '' !== (string) $set['backup_location'] ) {
				$ids[] = (string) $set['backup_location'];
			}
		}
		$ids = $ids ? array_values( array_unique( $ids ) ) : array_map( 'strval', array_keys( $locs ) );
		$out = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $locs[ $id ] ) || ! is_array( $locs[ $id ] ) ) {
				continue;
			}
			$item = self::destination( $locs[ $id ] );
			if ( null === $item ) {
				$skipped[] = ! empty( $locs[ $id ]['name'] ) ? (string) $locs[ $id ]['name'] : ( isset( $locs[ $id ]['protocol'] ) ? (string) $locs[ $id ]['protocol'] : 'Backuply' );
				continue;
			}
			if ( ! empty( $locs[ $id ]['name'] ) && empty( $item['connect'] ) ) {
				$item['dest']['label'] = (string) $locs[ $id ]['name'];
			}
			$out[] = $item;
		}
		if ( ! $out ) {
			// Its backups on this server: wp-content/backuply/backups-{random}.
			$dirs  = glob( WP_CONTENT_DIR . '/backuply/backups-*', GLOB_ONLYDIR );
			$out[] = self::local( $dirs ? $dirs[0] : WP_CONTENT_DIR . '/backuply' );
		}
		return $out;
	}

	/**
	 * One location.
	 *
	 * @param array $d Location.
	 * @return array|null
	 */
	private static function destination( array $d ) {
		$v    = function ( $key ) use ( $d ) {
			return isset( $d[ $key ] ) && ! is_array( $d[ $key ] ) ? trim( (string) $d[ $key ] ) : '';
		};
		$pass = isset( $d['ftp_pass'] ) ? (string) $d['ftp_pass'] : '';
		$old  = $v( 'backup_loc' );
		switch ( $v( 'protocol' ) ) {
			case 'ftp':
				return self::ftp( $v( 'server_host' ), (int) $v( 'port' ), $v( 'ftp_user' ), $pass, $old, false, true );
			case 'softftpes':
				// ftp_ssl_connect(): explicit FTPS, always passive.
				return self::ftp( $v( 'server_host' ), (int) $v( 'port' ), $v( 'ftp_user' ), $pass, $old, true, true );
			case 'softsftp':
				// Only old locations keep a private key; its password is then that of the key.
				$key = isset( $d['private_key'] ) ? (string) $d['private_key'] : '';
				return self::sftp( $v( 'server_host' ), (int) $v( 'port' ), $v( 'ftp_user' ), '' !== $key && isset( $d['passphrase'] ) ? (string) $d['passphrase'] : $pass, $key, $old );
			case 'webdav':
				$host = $v( 'server_host' );
				if ( '' === $host ) {
					return null;
				}
				$host = preg_replace( '#^https?://#i', '', $host );
				$port = (int) $v( 'port' );
				// Without a port it saved 21: that of FTP, never of WebDAV.
				$port = 21 === $port ? 0 : $port;
				$url  = ( 80 === $port ? 'http' : 'https' ) . '://' . $host . ( $port && ! in_array( $port, array( 80, 443 ), true ) ? ':' . $port : '' ) . '/';
				return self::item(
					'webdav',
					$host,
					array(
						'url'      => $url,
						'user'     => $v( 'ftp_user' ),
						'password' => $pass,
						'path'     => self::sub( $old ),
					),
					$old
				);
			case 'aws':
			case 'caws':
				// The class puts its folder "Backuply" before the path.
				$endpoint = $v( 'aws_endpoint' );
				$path     = 'Backuply' . $old;
				if ( 'aws' === $v( 'protocol' ) && ( '' === $endpoint || preg_match( '/(^|\.)amazonaws\.com$/', $endpoint ) ) ) {
					return self::s3( $v( 'aws_accessKey' ), isset( $d['aws_secretKey'] ) ? (string) $d['aws_secretKey'] : '', $v( 'aws_bucketname' ), $path, $v( 'aws_region' ) );
				}
				if ( '' === $endpoint ) {
					return null;
				}
				// A virtual host when the bucket can be one; a path when not (MinIO, an IP).
				$bucket = $v( 'aws_bucketname' );
				$style  = (bool) preg_match( '/[.A-Z]/', $bucket ) || (bool) preg_match( '/^\d{1,3}(\.\d{1,3}){3}(:\d+)?$/', $endpoint );
				return self::s3( $v( 'aws_accessKey' ), isset( $d['aws_secretKey'] ) ? (string) $d['aws_secretKey'] : '', $bucket, $path, $v( 'aws_region' ), 'https://' . preg_replace( '#^https?://#i', '', $endpoint ), $style );
			case 'gdrive':
				return self::cloud( 'gdrive', $old );
			case 'dropbox':
				return self::cloud( 'dropbox', $old );
			case 'onedrive':
				return self::cloud( 'onedrive', $old );
		}
		// pCloud (by its own app) and Backuply Cloud: no equivalent here.
		return null;
	}




}
