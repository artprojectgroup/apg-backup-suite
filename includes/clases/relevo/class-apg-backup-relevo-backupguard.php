<?php
/**
 * Switch from Backup Guard (before JetBackup 3).
 *
 * Where everything lives: docs/importar/backup-guard.md.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Its settings are the rows of its table {prefix}sg_config (ckey, cvalue) and its schedules
 * those of {prefix}sg_schedule (JSON in schedule_options and backup_options); its storages of
 * its paid editions keep their keys there too, the password of FTP encrypted with NONCE_SALT.
 * Its backups are a folder each, sg_backup_{YmdHis} (UTC), in uploads/backup-guard (or
 * uploads/jetbackup in its versions 2), with sg_backup_{YmdHis}.sgbp, its own archive (read by the common
 * reader of archives), and its dump beside it; the archive carries the dump too.
 * JetBackup 3, which took its place in the same folder of wordpress.org (backup), has its own
 * format: this class only takes the plugin of before (its folder com/).
 */
final class APG_Backup_Relevo_Backupguard extends APG_Backup_Relevo_Origen {

	/**
	 * Main file (the folder of wordpress.org that JetBackup 3 took later).
	 */
	const FILE = 'backup/backup.php';

	/**
	 * Its other editions: the free one of its own folder and the paid ones.
	 */
	const OTROS = array( 'backup-guard/backup-guard.php', 'backup-guard-gold/backup-guard-pro.php', 'backup-guard-platinum/backup-guard-pro.php', 'backup-guard-silver/backup-guard-pro.php' );

	/**
	 * Its scheduled tasks of WP-Cron: none that can be told (its schedules run by its own cron).
	 */
	const CRON = array();

	/**
	 * Its folders of backups in the uploads.
	 */
	const CARPETAS = array( 'backup-guard', 'jetbackup' );

	/**
	 * Hours of its intervals (0 hourly, 1 daily, 2 weekly, 3 monthly).
	 */
	const INTERVALOS = array( 1, 24, 168, 720 );

	/**
	 * Days of the month of its monthly schedule (1 first, 2 middle, 3 last), as JetBackup reads them.
	 */
	const DIAS = array(
		1 => 1,
		2 => 14,
		3 => 28,
	);

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'Backup Guard';
	}

	/**
	 * Its main files that exist, and in the folder "backup" only Backup Guard (JetBackup 3 has
	 * no folder com/).
	 *
	 * @return string[]
	 */
	protected static function files() {
		return array_values(
			array_filter(
				parent::files(),
				function ( $file ) {
					return self::FILE !== $file || is_dir( WP_PLUGIN_DIR . '/backup/com' );
				}
			)
		);
	}

	/**
	 * Name of one of its tables, when it is there.
	 *
	 * @param string $name sg_config, sg_schedule or sg_action.
	 * @return string '' when it is not.
	 */
	private static function table( $name ) {
		global $wpdb;
		$table = $wpdb->base_prefix . $name;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ? $table : ''; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A table of another plugin, read once.
	}

	/**
	 * Its settings, as it keeps them.
	 *
	 * @return array Key => value.
	 */
	private static function raw() {
		global $wpdb;
		$table = self::table( 'sg_config' );
		if ( '' === $table ) {
			return array();
		}
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT ckey, cvalue FROM `' . esc_sql( $table ) . '`', ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A table of another plugin, its name escaped.
			$out[ (string) $row['ckey'] ] = (string) $row['cvalue'];
		}
		return $out;
	}

	/**
	 * Its schedules.
	 *
	 * @return array Each one: schedule (array) and backup (array).
	 */
	private static function schedules() {
		global $wpdb;
		$table = self::table( 'sg_schedule' );
		if ( '' === $table ) {
			return array();
		}
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT * FROM `' . esc_sql( $table ) . '`', ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A table of another plugin, its name escaped.
			$when = isset( $row['schedule_options'] ) ? json_decode( (string) $row['schedule_options'], true ) : null;
			$what = isset( $row['backup_options'] ) ? json_decode( (string) $row['backup_options'], true ) : null;
			if ( is_array( $when ) && isset( $when['interval'] ) ) {
				$out[] = array(
					'schedule' => $when,
					'backup'   => is_array( $what ) ? $what : array(),
				);
			}
		}
		return $out;
	}

	/**
	 * Its folders of backups that exist.
	 *
	 * @return string[]
	 */
	private static function folders() {
		$up  = wp_get_upload_dir();
		$out = array();
		foreach ( self::CARPETAS as $name ) {
			$dir = untrailingslashit( wp_normalize_path( $up['basedir'] ) ) . '/' . $name;
			if ( is_dir( $dir ) ) {
				$out[] = $dir;
			}
		}
		return $out;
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
	 * Whether it is making a backup or a restore: a row of its table of actions in progress
	 * (status 1, the database, or 2, the files) touched in the last hour (UTC, as it writes it).
	 *
	 * @return bool
	 */
	public static function busy() {
		global $wpdb;
		$table = self::table( 'sg_action' );
		if ( '' === $table ) {
			return false;
		}
		$since = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . esc_sql( $table ) . '` WHERE status IN (1, 2) AND COALESCE(update_date, start_date) >= %s', $since ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A table of another plugin, its name escaped.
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
		$s = array();
		// Its schedules: the most frequent one (it ran them all).
		$best = null;
		foreach ( self::schedules() as $one ) {
			$i = (int) $one['schedule']['interval'];
			if ( isset( self::INTERVALOS[ $i ] ) && ( null === $best || self::INTERVALOS[ $i ] < self::INTERVALOS[ (int) $best['schedule']['interval'] ] ) ) {
				$best = $one;
			}
		}
		if ( null === $best ) {
			$s['files_every'] = 0;
			$s['db_every']    = 0;
		} else {
			$every            = self::INTERVALOS[ (int) $best['schedule']['interval'] ];
			$b                = $best['backup'];
			$s['files_every'] = ! isset( $b['SG_ACTION_BACKUP_FILES_AVAILABLE'] ) || ! empty( $b['SG_ACTION_BACKUP_FILES_AVAILABLE'] ) ? $every : 0;
			$s['db_every']    = ! isset( $b['SG_ACTION_BACKUP_DATABASE_AVAILABLE'] ) || ! empty( $b['SG_ACTION_BACKUP_DATABASE_AVAILABLE'] ) ? $every : 0;
			if ( $every > 1 && isset( $best['schedule']['intervalHour'] ) && '' !== (string) $best['schedule']['intervalHour'] ) {
				$s['start_time'] = sprintf( '%02d:00', min( 23, max( 0, (int) $best['schedule']['intervalHour'] ) ) );
			}
			$day = isset( $best['schedule']['dayOfInterval'] ) ? (int) $best['schedule']['dayOfInterval'] : 1;
			if ( 720 === $every ) {
				$s['start_monthday'] = isset( self::DIAS[ $day ] ) ? self::DIAS[ $day ] : 1;
			}
		}
		if ( ! empty( $o['SG_AMOUNT_OF_BACKUPS_TO_KEEP'] ) && (int) $o['SG_AMOUNT_OF_BACKUPS_TO_KEEP'] > 0 ) {
			$s['keep_last'] = min( 99, absint( $o['SG_AMOUNT_OF_BACKUPS_TO_KEEP'] ) );
		}
		if ( ! empty( $o['SG_NOTIFICATIONS_ENABLED'] ) ) {
			$to = self::emails( isset( $o['SG_NOTIFICATIONS_EMAIL_ADDRESS'] ) ? $o['SG_NOTIFICATIONS_EMAIL_ADDRESS'] : '' );
			if ( '' !== $to ) {
				$s['report_email'] = $to;
				$s['report_on']    = 'always'; // It writes after every backup, good or bad.
			}
		}
		if ( ! empty( $o['SG_TABLES_TO_EXCLUDE'] ) ) {
			$s['tables_exclude'] = implode( "\n", array_filter( array_map( 'trim', explode( ',', $o['SG_TABLES_TO_EXCLUDE'] ) ), 'strlen' ) );
		}
		$paths   = isset( $o['SG_PATHS_TO_EXCLUDE'] ) ? $o['SG_PATHS_TO_EXCLUDE'] : ( isset( $o['SG_BACKUP_FILE_PATHS_EXCLUDE'] ) ? $o['SG_BACKUP_FILE_PATHS_EXCLUDE'] : '' );
		$exclude = array();
		foreach ( explode( ',', (string) $paths ) as $part ) {
			$part = trim( wp_normalize_path( trim( $part ) ), '/' );
			// Its own folders, which it leaves out by default.
			if ( '' === $part || preg_match( '#(?:^|/)(?:plugins/(?:backup|backup-guard[^/]*)|uploads/(?:backup-guard|jetbackup))$#', $part ) ) {
				continue;
			}
			$pattern = self::content_pattern( $part );
			if ( null !== $pattern ) {
				$exclude[] = $pattern;
			}
		}
		if ( $exclude ) {
			$s['exclude'] = self::exclude( $exclude );
		}
		return $s;
	}

	/**
	 * The password of its FTP: base64 of the vector (16 bytes), 16 bytes more, and the text with
	 * AES-256-CBC, key the sha256 of NONCE_SALT (as JetBackup reads it, SGB\Migration).
	 *
	 * @param string $value Kept value.
	 * @return string
	 */
	public static function decrypt( $value ) {
		$raw = base64_decode( (string) $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- How it keeps it.
		if ( ! is_string( $raw ) || strlen( $raw ) <= 32 || ! defined( 'NONCE_SALT' ) ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 32 ), 'aes-256-cbc', hash( 'sha256', NONCE_SALT, true ), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
		return false === $plain ? '' : $plain;
	}

	/**
	 * Its folder of this server, and the storages of its paid editions: FTP or SFTP, Amazon S3,
	 * Dropbox, Google Drive and OneDrive (these three wait for «Connect»); pCloud and Box are not
	 * brought, and said.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		$o       = self::raw();
		$out     = array();
		foreach ( self::folders() as $dir ) {
			$out[] = self::local( $dir );
		}
		$v      = function ( $key ) use ( $o ) {
			return isset( $o[ $key ] ) ? trim( (string) $o[ $key ] ) : '';
		};
		$folder = trim( $v( 'SG_STORAGE_BACKUPS_FOLDER_NAME' ), '/.' );
		if ( '1' === $v( 'SG_STORAGE_FTP_CONNECTED' ) && '' !== $v( 'SG_FTP_HOST' ) ) {
			$path = trim( trim( $v( 'SG_FTP_ROOT_FOLDER' ), '/.' ) . '/' . $folder, '/' );
			$port = (int) $v( 'SG_FTP_PORT' );
			$pass = self::decrypt( $v( 'SG_FTP_PASSWORD' ) );
			if ( 'sftp' === $v( 'SG_STORAGE_CONNECTION_METHOD' ) ) {
				$out[] = self::sftp( $v( 'SG_FTP_HOST' ), $port ? $port : 22, $v( 'SG_FTP_USER' ), $pass, '', $path );
			} else {
				$out[] = self::ftp( $v( 'SG_FTP_HOST' ), $port ? $port : 21, $v( 'SG_FTP_USER' ), $pass, $path, false, '0' !== $v( 'SG_FTP_PASSIVE_MODE' ) );
			}
		}
		if ( '' !== $v( 'SG_AMAZON_KEY' ) && '' !== $v( 'SG_AMAZON_BUCKET' ) ) {
			$out[] = self::s3( $v( 'SG_AMAZON_KEY' ), $v( 'SG_AMAZON_SECRET_KEY' ), $v( 'SG_AMAZON_BUCKET' ), $folder, $v( 'SG_AMAZON_BUCKET_REGION' ) );
		}
		$clouds = array(
			'SG_DROPBOX_REFRESH_TOKEN'      => 'dropbox',
			'SG_GOOGLE_DRIVE_REFRESH_TOKEN' => 'gdrive',
			'SG_ONE_DRIVE_REFRESH_TOKEN'    => 'onedrive',
			'SG_BOX_REFRESH_TOKEN'          => 'box',
		);
		foreach ( $clouds as $key => $type ) {
			if ( '' !== $v( $key ) ) {
				$out[] = self::cloud( $type, '/' . $folder );
			}
		}
		if ( '' !== $v( 'SG_P_CLOUD_ACCESS_TOKEN' ) ) {
			$skipped[] = 'pcloud';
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
