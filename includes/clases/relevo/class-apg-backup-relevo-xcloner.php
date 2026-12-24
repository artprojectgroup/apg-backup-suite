<?php
/**
 * Switch from XCloner.
 *
 * Where everything lives: docs/importar/xcloner.md.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Its settings are options xcloner_* (its secrets encrypted with NONCE_KEY and NONCE_SALT); its
 * schedules, rows of {prefix}xcloner_scheduler with their parameters in JSON. Its backups are
 * tar archives (.tar, or .tgz in gzip of several members) named {name}[-enc][-partN]-{5 hex},
 * with a .csv of its parts when it splits them; their paths are relative to the folder of
 * WordPress, and its dump goes in xcloner-{5 hex}/database-backup.sql (one INSERT a row, every
 * value in quotes, escaped as MySQL does). Encrypted, the whole archive is, in pieces, with its
 * key kept in clear in its options.
 */
final class APG_Backup_Relevo_Xcloner extends APG_Backup_Relevo_Origen {

	/**
	 * Main file.
	 */
	const FILE = 'xcloner-backup-and-restore/xcloner.php';

	/**
	 * No other edition (its add-on of Google Drive is not a plugin of backups).
	 */
	const OTROS = array();

	/**
	 * Its tasks of WP-Cron are one a schedule (xcloner_scheduler_{id}): removed in deactivate().
	 */
	const CRON = array();

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'XCloner';
	}

	/**
	 * An option of its, as it reads it.
	 *
	 * @param string $key     Name without xcloner_.
	 * @param mixed  $fallback Value when it is not there.
	 * @return mixed
	 */
	private static function opt( $key, $fallback = '' ) {
		return get_option( 'xcloner_' . $key, $fallback );
	}

	/**
	 * A secret of its options: base64 of AES-256-CBC (in base64), key the sha256 in hexadecimal of
	 * NONCE_KEY, vector the first 16 of that of NONCE_SALT; as it is when it does not decrypt.
	 *
	 * @param string $key Name without xcloner_.
	 * @return string
	 */
	private static function secret( $key ) {
		$value = (string) self::opt( $key );
		if ( '' === $value || ! defined( 'NONCE_KEY' ) || ! defined( 'NONCE_SALT' ) ) {
			return $value;
		}
		$raw   = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- How it keeps it.
		$plain = false !== $raw && '' !== $raw ? openssl_decrypt( $raw, 'aes-256-cbc', hash( 'sha256', NONCE_KEY ), 0, substr( hash( 'sha256', NONCE_SALT ), 0, 16 ) ) : false;
		return false !== $plain && '' !== $plain ? $plain : $value;
	}

	/**
	 * Its schedules.
	 *
	 * @return array
	 */
	private static function schedules() {
		global $wpdb;
		$table = $wpdb->prefix . 'xcloner_scheduler';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of another plugin, read once.
			return array();
		}
		$rows = $wpdb->get_results( "SELECT * FROM `$table` ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Same; its name is ours.
		foreach ( (array) $rows as $i => $row ) {
			$params               = json_decode( (string) $row['params'], true );
			$rows[ $i ]['params'] = is_array( $params ) ? $params : array();
		}
		return (array) $rows;
	}

	/**
	 * Its folder of backups.
	 *
	 * @return string '' when it has none yet.
	 */
	private static function store() {
		$path = trim( (string) self::opt( 'store_path' ) );
		if ( '' === $path ) {
			return '';
		}
		$path = wp_normalize_path( $path );
		if ( 0 !== strpos( $path, '/' ) && ! preg_match( '#^[A-Za-z]:/#', $path ) ) {
			$path = trailingslashit( wp_normalize_path( ABSPATH ) ) . ltrim( $path, '/' );
		}
		return untrailingslashit( $path );
	}

	/**
	 * Whether it was set up.
	 *
	 * @return bool
	 */
	protected static function configured() {
		return '' !== self::store() || (bool) self::schedules();
	}

	/**
	 * Whether it is making a backup: it has no mark of it; its working folder (.xcloner-{5}), in
	 * its folder of backups or in the temporary one, changed in the last ten minutes.
	 *
	 * @return bool
	 */
	public static function busy() {
		$dirs = array_merge( '' !== self::store() ? (array) glob( self::store() . '/.xcloner-*', GLOB_ONLYDIR ) : array(), (array) glob( sys_get_temp_dir() . '/.xcloner-*', GLOB_ONLYDIR ) );
		clearstatcache(); // Its date as it is now, not as PHP kept it.
		foreach ( $dirs as $dir ) {
			if ( time() - (int) filemtime( $dir ) < 10 * MINUTE_IN_SECONDS ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Deactivates it and removes its tasks, one a schedule.
	 *
	 * @return bool
	 */
	public static function deactivate() {
		$done = parent::deactivate();
		if ( $done ) {
			foreach ( self::schedules() as $row ) {
				wp_clear_scheduled_hook( 'xcloner_scheduler_' . (int) $row['id'], array( (int) $row['id'] ) );
				wp_unschedule_hook( 'xcloner_scheduler_' . (int) $row['id'] );
			}
		}
		return $done;
	}

	/**
	 * Its exclusions: patterns of PHP against "/" and the path relative to the folder of
	 * WordPress; only those that are a folder or a name, or files of some extensions, are brought.
	 *
	 * @return string[]
	 */
	private static function patterns() {
		$v2    = self::opt( 'regex_exclude_v2', null );
		$lines = is_array( $v2 ) && isset( $v2['patterns'] ) ? $v2['patterns'] : self::opt( 'regex_exclude', '' );
		$out   = array();
		foreach ( preg_split( '/\R/', (string) $lines ) as $line ) {
			$line = trim( $line );
			if ( preg_match( '/^\(\.\*\)\\\\\.\(([a-z0-9|]+)\)\$$/i', $line, $m ) ) {
				foreach ( explode( '|', $m[1] ) as $ext ) {
					$out[] = '*.' . $ext;
				}
				continue;
			}
			$line  = (string) preg_replace( array( '/^\^/', '/^\(\.\*\)/', '/\(\.\*\)\$$/', '/\$$/' ), '', $line );
			$plain = str_replace( array( '\\/', '\\.', '\\-' ), array( '/', '.', '-' ), ltrim( $line, '\\/' ) );
			if ( '' === $plain || preg_match( '/[\\\\()\[\]{}|*+?^$]/', $plain ) ) {
				continue; // A true pattern: not brought.
			}
			$out[] = $plain;
		}
		return $out;
	}

	/**
	 * Its settings as settings of this plugin: the most frequent of its schedules switched on.
	 *
	 * @return array
	 */
	public static function settings() {
		global $wpdb;
		$s    = array();
		$best = null;
		foreach ( self::schedules() as $row ) {
			$hours = in_array( $row['recurrence'], array( 'single', 'profile' ), true ) ? 0 : self::schedule_hours( $row['recurrence'] );
			if ( 1 === (int) $row['status'] && $hours > 0 && ( null === $best || $hours < $best['hours'] ) ) {
				$best          = $row;
				$best['hours'] = $hours;
			}
		}
		$every            = null !== $best ? self::hours( $best['hours'] ) : 0;
		$s['files_every'] = $every;
		$s['db_every']    = $every;
		$params           = null !== $best ? $best['params'] : array();
		if ( $every > 1 && ! empty( $best['start_at'] ) && '0000-00-00 00:00:00' !== $best['start_at'] ) {
			$at              = ( new DateTimeImmutable( $best['start_at'], new DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() );
			$s['start_time'] = $at->format( 'H:i' );
			if ( $every >= 720 ) {
				$s['start_monthday'] = min( 28, (int) $at->format( 'j' ) );
			} elseif ( $every >= 168 ) {
				$s['start_weekday'] = (int) $at->format( 'N' );
			}
		}
		$keep = (int) self::opt( 'cleanup_retention_limit_archives', 0 );
		if ( $keep > 0 ) {
			$s['keep_last'] = min( 99, $keep );
		}
		$bp = isset( $params['backup_params'] ) ? (array) $params['backup_params'] : array();
		if ( ! empty( $bp['email_notification'] ) && ! self::opt( 'disable_email_notification' ) ) {
			$to = self::emails( $bp['email_notification'] );
			if ( '' !== $to ) {
				$s['report_email'] = $to;
				$s['report_on']    = 'always'; // It writes after every backup.
			}
		}
		// Its tables, when it chose some of this database: the others of this website are left out.
		$db = isset( $params['database'][ DB_NAME ] ) ? array_map( 'strval', (array) $params['database'][ DB_NAME ] ) : array();
		if ( $db ) {
			$all = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Its list of tables, once.
			$out = array_values( array_diff( $all, $db ) );
			if ( $out ) {
				$s['tables_exclude'] = implode( "\n", $out );
			}
		}
		$exclude = array();
		$paths   = array_merge( self::patterns(), isset( $params['excluded_files'] ) ? array_map( 'strval', (array) $params['excluded_files'] ) : array() );
		foreach ( $paths as $part ) {
			$part = trim( wp_normalize_path( $part ), '/' );
			if ( '' === $part || preg_match( '#(?:^|/)(?:backups(?:-[^/]*)?|xcloner-[^/]*)$#', $part ) ) {
				continue; // Its own folders.
			}
			if ( false === strpos( $part, '/' ) ) {
				$exclude[] = $part;
				continue;
			}
			$pattern = self::content_pattern( $part );
			if ( null !== $pattern ) {
				$exclude[] = $pattern;
			}
		}
		if ( $exclude ) {
			$s['exclude'] = self::exclude( array_values( array_unique( $exclude ) ) );
		}
		return $s;
	}

	/**
	 * Its storages switched on: FTP, SFTP, S3, Azure, Backblaze, WebDAV, and Google Drive,
	 * OneDrive and Dropbox (waiting for «Connect»); its folder of this server only when there is
	 * nothing else.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		$out     = array();
		$on      = function ( $name ) {
			return (bool) self::opt( $name . '_enable' );
		};
		// Those filled in and switched off come too, switched off. Not its clouds: without
		// their connection there is nothing in them to bring.
		$as       = function ( $name, $item ) use ( $on ) {
			return $on( $name ) ? $item : self::paused( $item );
		};
		$out[]    = $as( 'ftp', self::ftp( (string) self::opt( 'ftp_hostname' ), (int) self::opt( 'ftp_port', 21 ), (string) self::opt( 'ftp_username' ), self::secret( 'ftp_password' ), urldecode( (string) self::opt( 'ftp_path' ) ), (bool) self::opt( 'ftp_ssl_mode' ), (bool) self::opt( 'ftp_transfer_mode', 1 ) ) );
		$out[]    = $as( 'sftp', self::sftp( (string) self::opt( 'sftp_hostname' ), (int) self::opt( 'sftp_port', 22 ), (string) self::opt( 'sftp_username' ), self::secret( 'sftp_password' ), self::secret( 'sftp_private_key' ), trim( (string) self::opt( 'sftp_path' ), './' ) ) );
		$endpoint = (string) self::opt( 'aws_endpoint' );
		$out[]    = $as( 'aws', self::s3( (string) self::opt( 'aws_key' ), self::secret( 'aws_secret' ), (string) self::opt( 'aws_bucket_name' ), (string) self::opt( 'aws_prefix' ), (string) self::opt( 'aws_region' ), $endpoint, '' !== $endpoint && false === strpos( $endpoint, 'amazonaws.com' ) ) ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Tells an endpoint of AWS from one of another provider; nothing is loaded from it.
		if ( '' !== (string) self::opt( 'azure_account_name' ) && '' !== (string) self::opt( 'azure_container' ) ) {
			$config = array(
				'account'   => (string) self::opt( 'azure_account_name' ),
				'key'       => self::secret( 'azure_api_key' ),
				'container' => (string) self::opt( 'azure_container' ),
				'path'      => self::sub( '' ),
				'endpoint'  => '', // The destination puts its default address.
			);
			$out[]  = $as( 'azure', self::item( 'azure', $config['container'], $config, '' ) );
		}
		if ( '' !== (string) self::opt( 'backblaze_bucket_name' ) ) {
			$config = array(
				'access_key' => (string) self::opt( 'backblaze_account_id' ),
				'secret_key' => self::secret( 'backblaze_application_key' ),
				'bucket'     => (string) self::opt( 'backblaze_bucket_name' ),
				'endpoint'   => 's3.{region}.backblazeb2.com',
				'region'     => 'us-west-004',
				'path'       => self::sub( '' ),
			);
			$out[]  = $as( 'backblaze', self::item( 'backblaze', $config['bucket'], $config, '', array( 'b2' ) ) );
		}
		$parts = wp_parse_url( (string) self::opt( 'webdav_url' ) );
		if ( ! empty( $parts['host'] ) ) {
			$base   = trim( isset( $parts['path'] ) ? $parts['path'] : '', '/' );
			$folder = trim( $base . '/' . trim( (string) self::opt( 'webdav_target_folder' ), '/' ), '/' );
			$config = array(
				'url'      => ( isset( $parts['scheme'] ) && 'https' === strtolower( $parts['scheme'] ) ? 'https' : 'http' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . '/',
				'user'     => (string) self::opt( 'webdav_username' ),
				'password' => self::secret( 'webdav_password' ),
				'path'     => self::sub( $folder ),
			);
			$out[]  = $as( 'webdav', self::item( 'webdav', $parts['host'], $config, $folder ) );
		}
		if ( $on( 'gdrive' ) ) {
			// Its folder may be an identifier: then its backups are at the root of what is seen.
			$folder = trim( (string) self::opt( 'gdrive_target_folder' ) );
			$out[]  = self::cloud( 'gdrive', preg_match( '/^[A-Za-z0-9_-]{20,}$|[?&]id=/', $folder ) ? '/' : '/' . trim( $folder, '/' ) );
		}
		if ( $on( 'onedrive' ) ) {
			$out[] = self::cloud( 'onedrive', '/' . trim( (string) self::opt( 'onedrive_path' ), '/' ) );
		}
		if ( $on( 'dropbox' ) ) {
			$out[] = self::cloud( 'dropbox', '/' . trim( (string) self::opt( 'dropbox_prefix' ), '/' ) );
		}
		$out = array_values( array_filter( $out ) );
		if ( '' !== self::store() ) {
			$out[] = self::local( self::store() );
		}
		return self::local_only_alone( $out );
	}



}
