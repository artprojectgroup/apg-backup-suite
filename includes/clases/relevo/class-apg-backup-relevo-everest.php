<?php
/**
 * Switch from Everest Backup.
 *
 * Where everything lives: docs/importar/everest-backup.md.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Its settings are the option everest_backup_settings (schedule_backup, general, cloud). Its
 * backups are .ebwp files in wp-content/ebwp-backups (or ebwp-backups/{folder} in its clouds):
 * a line of metadata in JSON and then each file between "EBWPFILE_START:{path}" and
 * "EBWPFILE_END:{path}", its paths relative to wp-content; plain since 2.2.4, in one gzip before.
 * Its dump is one file a table (ebwp-files/ebwp-database/{table}.sql, one INSERT a row, escaped
 * as MySQL does) and its description, ebwp-files/ebwp-config.json.
 */
final class APG_Backup_Relevo_Everest extends APG_Backup_Relevo_Origen {

	/**
	 * Main file.
	 */
	const FILE = 'everest-backup/everest-backup.php';

	/**
	 * No other edition (its add-ons need it).
	 */
	const OTROS = array();

	/**
	 * Its tasks: one a frequency, scheduled even with its schedule off, and their retries.
	 */
	const CRON = array(
		'everest_backup_hourly_hook',
		'everest_backup_daily_hook',
		'everest_backup_weekly_hook',
		'everest_backup_monthly_hook',
		'everest_backup_yearly_hook',
		'everest_backup_hourly_hook_single_run_hook',
		'everest_backup_daily_hook_single_run_hook',
		'everest_backup_weekly_hook_single_run_hook',
		'everest_backup_monthly_hook_single_run_hook',
		'everest_backup_yearly_hook_single_run_hook',
	);

	/**
	 * Its frequencies (everest_backup_{name}) in hours.
	 */
	const CICLOS = array(
		'hourly'  => 1,
		'daily'   => 24,
		'weekly'  => 168,
		'monthly' => 720,
		'yearly'  => 8760,
	);

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'Everest Backup';
	}

	/**
	 * Its settings.
	 *
	 * @return array
	 */
	private static function options() {
		$o = get_option( 'everest_backup_settings', array() );
		return is_array( $o ) ? $o : array();
	}

	/**
	 * Its folder of backups.
	 *
	 * @return string
	 */
	private static function store() {
		return wp_normalize_path( untrailingslashit( WP_CONTENT_DIR ) . '/ebwp-backups' );
	}

	/**
	 * Whether it was set up: its settings, or a backup of its.
	 *
	 * @return bool
	 */
	protected static function configured() {
		return (bool) self::options() || (bool) glob( self::store() . '/*.ebwp' );
	}

	/**
	 * Whether it is making a backup: its lock (.LOCKFILE not empty, with .PROCSTAT beside it,
	 * younger than its 4 hours), its mark of a scheduled one or of an upload to its cloud.
	 *
	 * @return bool
	 */
	public static function busy() {
		if ( get_transient( 'everest_backup_doing_scheduled_backup' ) || false !== get_option( 'everest_backup_upload_cloud_backup_auth_code', false ) ) {
			return true;
		}
		$lock = self::store() . '/.LOCKFILE';
		clearstatcache();
		if ( ! is_file( $lock ) || ! is_file( self::store() . '/.PROCSTAT' ) || ! filesize( $lock ) ) {
			return false;
		}
		$hex  = trim( (string) file_get_contents( $lock ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Its lock, a local file.
		$data = ctype_xdigit( $hex ) && 0 === strlen( $hex ) % 2 ? json_decode( (string) hex2bin( $hex ), true ) : null;
		$time = is_array( $data ) && isset( $data['time'] ) ? (int) $data['time'] : (int) filemtime( $lock );
		return time() - $time < 4 * HOUR_IN_SECONDS;
	}

	/**
	 * Settings of this plugin: its schedule (on), its time, the parts it leaves out, its e-mail
	 * and the extensions it leaves out.
	 *
	 * @return array
	 */
	public static function settings() {
		$o        = self::options();
		$schedule = isset( $o['schedule_backup'] ) && is_array( $o['schedule_backup'] ) ? $o['schedule_backup'] : array();
		$general  = isset( $o['general'] ) && is_array( $o['general'] ) ? $o['general'] : array();
		$s        = array();

		$cycle = isset( $schedule['cron_cycle'] ) ? preg_replace( '/^everest_backup_/', '', (string) $schedule['cron_cycle'] ) : '';
		$every = ! empty( $schedule['enable'] ) && isset( self::CICLOS[ $cycle ] ) ? self::hours( self::CICLOS[ $cycle ] ) : 0;
		$files = 0;
		foreach ( array( 'plugins', 'themes', 'media', 'content' ) as $part ) {
			$files += empty( $schedule[ 'ignore_' . $part ] ) ? 1 : 0;
		}
		$s['files_every'] = $files ? $every : 0;
		$s['db_every']    = empty( $schedule['ignore_database'] ) ? $every : 0;
		if ( $every && isset( $schedule['cron_cycle_time'] ) && preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', (string) $schedule['cron_cycle_time'], $t ) ) {
			$s['start_time'] = sprintf( '%02d:%02d', (int) $t[1], (int) $t[2] );
		}

		if ( ! empty( $schedule['notify'] ) ) {
			$mail = isset( $general['admin_email'] ) && '' !== (string) $general['admin_email'] ? (string) $general['admin_email'] : (string) self::main_option( 'admin_email', '' );
			$mail = self::emails( $mail );
			if ( '' !== $mail ) {
				$s['report_email'] = $mail;
				$s['report_on']    = 'always';
			}
		}

		$patterns = array();
		foreach ( explode( ',', isset( $general['exclude_files_by_extension'] ) ? (string) $general['exclude_files_by_extension'] : '' ) as $ext ) {
			$ext = trim( ltrim( trim( $ext ), '.*' ) );
			if ( '' !== $ext && preg_match( '/^[A-Za-z0-9_-]+$/', $ext ) ) {
				$patterns[] = '*.' . $ext;
			}
		}
		if ( $patterns ) {
			$s['exclude'] = self::exclude( $patterns );
		}
		return $s;
	}

	/**
	 * Its destinations: its folder, or the folder of its cloud (ebwp-backups/{its folder}) where
	 * it saved them; Google Drive, Dropbox and OneDrive wait for "Connect". Its other clouds keep
	 * their keys in their add-ons and are skipped.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped  = array();
		$o        = self::options();
		$save     = isset( $o['schedule_backup']['save_to'] ) ? str_replace( '-', '_', (string) $o['schedule_backup']['save_to'] ) : 'server';
		$clouds   = array(
			'google_drive' => 'gdrive',
			'dropbox'      => 'dropbox',
			'onedrive'     => 'onedrive',
		);
		$names    = array(
			'pcloud'        => 'pCloud',
			'aws_amazon_s3' => 'Amazon S3',
			'backblaze'     => 'Backblaze',
		);
		$out      = array();
		$settings = isset( $o['cloud'] ) && is_array( $o['cloud'] ) ? $o['cloud'] : array();
		foreach ( array_keys( $clouds + $names ) as $key ) {
			$cloud = isset( $settings[ $key ] ) ? $settings[ $key ] : ( isset( $settings[ str_replace( '_', '-', $key ) ] ) ? $settings[ str_replace( '_', '-', $key ) ] : null );
			if ( $key !== $save && ! is_array( $cloud ) ) {
				continue;
			}
			if ( isset( $names[ $key ] ) ) {
				$skipped[] = $names[ $key ];
				continue;
			}
			$folder = is_array( $cloud ) && ! empty( $cloud['backup_location'] ) ? (string) $cloud['backup_location'] : '';
			$out[]  = self::cloud( $clouds[ $key ], trim( 'ebwp-backups/' . trim( $folder, '/' ), '/' ) );
		}
		if ( ! $out ) {
			$out[] = self::local( self::store() );
		}
		return $out;
	}



}
