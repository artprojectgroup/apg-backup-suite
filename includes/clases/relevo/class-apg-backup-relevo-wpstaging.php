<?php
/**
 * Switch from WP STAGING (its backups).
 *
 * Where everything lives: docs/importar/wp-staging.md.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Its schedules are the option wpstg_backup_schedules; each storage of its Pro, an option
 * wpstg_{storage} (its SFTP/FTP, rows of its table {prefix}wpstg_settings), its secrets
 * encrypted with AUTH_KEY and AUTH_SALT. Its backups are .wpstg files: a head of 512 bytes, each
 * file after a line of its own head, an index of lines and a line of metadata in JSON at the end;
 * its names begin with a mark of their root (wpstg_p_ plugins, wpstg_u_ uploads…). Its dump, a
 * .sql inside, with its prefix as {WPSTG_TMP_PREFIX} and its NULL and binary values marked.
 */
final class APG_Backup_Relevo_Wpstaging extends APG_Backup_Relevo_Origen {

	/**
	 * Main file.
	 */
	const FILE = 'wp-staging/wp-staging.php';

	/**
	 * Its Pro.
	 */
	const OTROS = array( 'wp-staging-pro/wp-staging-pro.php' );

	/**
	 * Its task of WP-Cron: one a schedule (its id in its argument).
	 */
	const CRON = array( 'wpstg_create_cron_backup', 'wpstg.backup.schedules.retry_email_report' );

	/**
	 * Its frequencies (names of WP-Cron) in hours.
	 */
	const CICLOS = array(
		'wpstg_hourly'          => 1,
		'wpstg_six_hours'       => 6,
		'wpstg_twelve_hours'    => 12,
		'wpstg_daily'           => 24,
		'wpstg_basic_daily'     => 24,
		'wpstg_every_two_days'  => 48,
		'wpstg_weekly'          => 168,
		'weekly'                => 168,
		'wpstg_every_two_weeks' => 336,
		'wpstg_montly'          => 720,
		'monthly'               => 720,
	);

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'WP STAGING';
	}

	/**
	 * Its folder of backups.
	 *
	 * @return string
	 */
	private static function store() {
		$up = wp_upload_dir( null, false );
		return wp_normalize_path( untrailingslashit( (string) $up['basedir'] ) . '/wp-staging/backups' );
	}

	/**
	 * Its schedules.
	 *
	 * @return array
	 */
	private static function schedules() {
		$all = get_option( 'wpstg_backup_schedules', array() );
		return is_array( $all ) ? array_values( array_filter( $all, 'is_array' ) ) : array();
	}

	/**
	 * Whether it was set up: its schedules, or a backup of its.
	 *
	 * @return bool
	 */
	protected static function configured() {
		return (bool) self::schedules() || (bool) glob( self::store() . '/*.wpstg' );
	}

	/**
	 * Whether it is making a backup: its lock (the time it took it, younger than two minutes) or
	 * its job running.
	 *
	 * @return bool
	 */
	public static function busy() {
		$job = get_transient( 'wpstg_current_job' );
		if ( is_array( $job ) && isset( $job['status'] ) && 'running' === $job['status'] ) {
			return true;
		}
		$up   = wp_upload_dir( null, false );
		$lock = untrailingslashit( (string) $up['basedir'] ) . '/wp-staging/.wpstg_process_locked';
		clearstatcache();
		$time = is_file( $lock ) ? trim( (string) file_get_contents( $lock ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Its lock, a local file.
		return ctype_digit( $time ) && (int) $time >= time() - 2 * MINUTE_IN_SECONDS;
	}

	/**
	 * A secret of its options: "!wpstg!!ssl!" and base64url of a vector and AES-256-CTR (base64)
	 * of the value and the salt; "!wpstg!!b64!", a XOR with the key and the salt. As it is
	 * otherwise.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function secret( $value ) {
		$value = (string) $value;
		$key   = defined( 'WPSTG_ENCRYPTION_KEY' ) && is_string( WPSTG_ENCRYPTION_KEY ) && '' !== WPSTG_ENCRYPTION_KEY ? WPSTG_ENCRYPTION_KEY : ( defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : '' );
		$salt  = defined( 'WPSTG_ENCRYPTION_SALT' ) && is_string( WPSTG_ENCRYPTION_SALT ) && '' !== WPSTG_ENCRYPTION_SALT ? WPSTG_ENCRYPTION_SALT : ( defined( 'AUTH_SALT' ) ? (string) AUTH_SALT : '' );
		if ( '' === $key || '' === $salt || ! preg_match( '/^!wpstg!!(ssl|b64)!([A-Za-z0-9\-_]+)$/', $value, $m ) ) {
			return $value;
		}
		$raw = (string) base64_decode( str_replace( array( '-', '_' ), array( '+', '/' ), $m[2] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Its own encoding.
		if ( 'ssl' === $m[1] ) {
			$plain = openssl_decrypt( substr( $raw, 16 ), 'aes-256-ctr', $key, 0, substr( $raw, 0, 16 ) );
			return false !== $plain && substr( $plain, -strlen( $salt ) ) === $salt ? substr( $plain, 0, -strlen( $salt ) ) : $value;
		}
		$pad = (string) base64_decode( $key . $salt ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Its own pad.
		if ( '' === $pad ) {
			return $value;
		}
		$out  = '';
		$size = strlen( $raw );
		for ( $i = 0; $i < $size; $i++ ) {
			$out .= chr( ord( $raw[ $i ] ) ^ ord( $pad[ $i % strlen( $pad ) ] ) );
		}
		$head = substr( $key . $salt, 0, 12 );
		return 0 === strpos( $out, $head ) ? substr( $out, strlen( $head ) ) : $value;
	}

	/**
	 * The schedule taken: the most frequent one not paused.
	 *
	 * @return array|null
	 */
	private static function schedule() {
		$best = null;
		foreach ( self::schedules() as $s ) {
			$name = isset( $s['schedule'] ) ? preg_replace( '/^(wpstg_weekly)_\d$/', '$1', (string) $s['schedule'] ) : '';
			if ( ! empty( $s['isPaused'] ) || ! isset( self::CICLOS[ $name ] ) ) {
				continue;
			}
			if ( null === $best || self::CICLOS[ $name ] < self::CICLOS[ $best['_name'] ] ) {
				$best          = $s;
				$best['_name'] = $name;
			}
		}
		return $best;
	}

	/**
	 * Settings of this plugin: its schedule, its time and day, how many it keeps, the parts it
	 * leaves out, its folders left out and its reports.
	 *
	 * @return array
	 */
	public static function settings() {
		$s     = array();
		$sched = self::schedule();
		$every = $sched ? self::hours( self::CICLOS[ $sched['_name'] ] ) : 0;
		$files = false;
		foreach ( array( 'Plugins', 'MuPlugins', 'Themes', 'Uploads', 'OtherWpContentFiles' ) as $part ) {
			$files = $files || ! empty( $sched[ 'isExporting' . $part ] );
		}
		$s['files_every'] = $files ? $every : 0;
		$s['db_every']    = $sched && ! empty( $sched['isExportingDatabase'] ) ? $every : 0;
		if ( $sched ) {
			$time = isset( $sched['time'] ) ? (array) $sched['time'] : array();
			if ( $every >= 24 && isset( $time[0], $time[1] ) ) {
				$s['start_time'] = sprintf( '%02d:%02d', min( 23, (int) $time[0] ), min( 59, (int) $time[1] ) );
			}
			if ( preg_match( '/^wpstg_weekly_([1-7])$/', (string) $sched['schedule'], $d ) ) {
				$s['start_weekday'] = (int) $d[1];
			}
			if ( isset( $sched['rotation'] ) && (int) $sched['rotation'] > 0 ) {
				$s['keep_last'] = (int) $sched['rotation'];
			}
			$patterns = array();
			foreach ( isset( $sched['backupExcludedDirectories'] ) ? (array) $sched['backupExcludedDirectories'] : array() as $dir ) {
				$dir = wp_normalize_path( (string) $dir );
				if ( '' !== $dir && false === strpos( $dir, 'wp-staging' ) ) {
					$patterns[] = self::content_pattern( $dir );
				}
			}
			$patterns = array_values( array_filter( $patterns ) );
			if ( $patterns ) {
				$s['exclude'] = self::exclude( $patterns );
			}
		}
		$mail = self::emails( (string) get_option( 'wpstg_backup_schedules_report_email', '' ) );
		if ( '' !== $mail && ( 'true' === get_option( 'wpstg_backup_schedules_send_error_report' ) || 'true' === get_option( 'wpstg_backup_schedules_send_general_report' ) ) ) {
			$s['report_email'] = $mail;
			$s['report_on']    = 'true' === get_option( 'wpstg_backup_schedules_send_general_report' ) ? 'always' : 'errors';
		}
		return $s;
	}

	/**
	 * An option of a storage of its, its secrets decrypted.
	 *
	 * @param string $id Its name (amazon-s3, sftp…).
	 * @return array
	 */
	private static function storage( $id ) {
		$o = get_option( 'wpstg_' . $id, array() );
		if ( ( ! is_array( $o ) || ! $o ) && 0 === strpos( $id, 'sftp' ) ) {
			global $wpdb;
			$table = $wpdb->prefix . 'wpstg_settings';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Its own table, read once.
				$row = $wpdb->get_var( $wpdb->prepare( "SELECT setting_value FROM `$table` WHERE setting_key = %s", 'sftp_profile_' . $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Same; its name is ours.
				$o   = null !== $row ? maybe_unserialize( $row ) : array();
			}
		}
		if ( ! is_array( $o ) ) {
			return array();
		}
		foreach ( array( 'accessKey', 'secretKey', 'username', 'password', 'key', 'passphrase', 'accessToken', 'refreshToken', 'googleClientId', 'googleClientSecret' ) as $field ) {
			if ( isset( $o[ $field ] ) && is_string( $o[ $field ] ) ) {
				$o[ $field ] = self::secret( $o[ $field ] );
			}
		}
		return $o;
	}

	/**
	 * Its destinations: those of its schedule (if not, those set up); its folder only without
	 * others. Google Drive, Dropbox and OneDrive wait for "Connect"; pCloud is skipped.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		$sched   = self::schedule();
		$ids     = $sched && isset( $sched['storages'] ) ? (array) $sched['storages'] : array();
		if ( ! $ids ) {
			foreach ( array( 'amazon-s3', 'wasabi-s3', 'digitalocean-spaces', 'generic-s3', 'sftp', 'google-drive', 'dropbox', 'one-drive', 'pcloud' ) as $id ) {
				$o = self::storage( $id );
				if ( ! empty( $o['isAuthenticated'] ) ) {
					$ids[] = $id;
				}
			}
		}
		$out = array();
		foreach ( array_unique( array_map( 'strval', $ids ) ) as $id ) {
			if ( 'localStorage' === $id ) {
				continue;
			}
			$o      = self::storage( $id );
			$folder = isset( $o['folderName'] ) && '' !== (string) $o['folderName'] ? (string) $o['folderName'] : 'wpstaging-backups';
			$item   = null;
			switch ( preg_replace( '/-\d+$/', '', $id ) ) {
				case 'amazon-s3':
				case 'wasabi-s3':
				case 'digitalocean-spaces':
				case 'generic-s3':
					$parts    = explode( '/', trim( isset( $o['location'] ) ? (string) $o['location'] : '', '/' ), 2 );
					$region   = isset( $o['region'] ) ? (string) $o['region'] : '';
					$endpoint = isset( $o['endpoint'] ) ? (string) $o['endpoint'] : '';
					if ( 'wasabi-s3' === $id ) {
						$endpoint = 's3.' . ( '' !== $region ? $region . '.' : '' ) . 'wasabisys.com';
					} elseif ( 'digitalocean-spaces' === $id ) {
						$endpoint = ( '' !== $region ? $region . '.' : '' ) . 'digitaloceanspaces.com';
					}
					$endpoint = (string) preg_replace( '#^https?://#i', '', $endpoint );
					if ( '' !== $parts[0] ) {
						$item = self::s3( isset( $o['accessKey'] ) ? (string) $o['accessKey'] : '', isset( $o['secretKey'] ) ? (string) $o['secretKey'] : '', $parts[0], isset( $parts[1] ) ? $parts[1] : '', $region, $endpoint, ! empty( $o['usePathStyleEndpoint'] ) );
					}
					break;
				case 'sftp':
					$location = isset( $o['location'] ) && '' !== (string) $o['location'] ? (string) $o['location'] : 'wpstaging-backups';
					$host     = isset( $o['host'] ) ? (string) $o['host'] : '';
					if ( '' === $host ) {
						break;
					}
					if ( isset( $o['ftpType'] ) && 'ftp' === $o['ftpType'] ) {
						$item = self::ftp( $host, isset( $o['port'] ) ? (int) $o['port'] : 21, isset( $o['username'] ) ? (string) $o['username'] : '', isset( $o['password'] ) ? (string) $o['password'] : '', $location, ! empty( $o['ssl'] ), ! isset( $o['passive'] ) || ! empty( $o['passive'] ) );
					} else {
						$item = self::sftp( $host, isset( $o['port'] ) ? (int) $o['port'] : 22, isset( $o['username'] ) ? (string) $o['username'] : '', isset( $o['password'] ) ? (string) $o['password'] : '', ! empty( $o['useSshKey'] ) && isset( $o['key'] ) ? (string) $o['key'] : '', $location );
					}
					break;
				case 'google-drive':
					$item = self::cloud( 'gdrive', $folder );
					break;
				case 'dropbox':
					$item = self::cloud( 'dropbox', $folder );
					break;
				case 'one-drive':
					$item = self::cloud( 'onedrive', $folder );
					break;
				case 'pcloud':
					$skipped[] = 'pCloud';
					break;
			}
			if ( $item ) {
				$out[] = $item;
			}
		}
		if ( ! $out ) {
			$out[] = self::local( self::store() );
		}
		return $out;
	}



}
