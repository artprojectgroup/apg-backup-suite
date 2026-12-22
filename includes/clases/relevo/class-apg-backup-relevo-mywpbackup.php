<?php
/**
 * Switch from My WP Backup (Pro and free).
 *
 * Where everything lives: docs/importar/mapa-relevo.md, §2.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Its jobs are a network option (my-wp-backup-jobs), in plain text, each with its schedule (simple
 * or a cron expression), what it backs up, its filters, its retention, its destinations and its
 * e-mail. The job that sets the settings is the most frequent scheduled one with files.
 */
final class APG_Backup_Relevo_Mywpbackup extends APG_Backup_Relevo_Origen {

	/**
	 * Main file (Pro).
	 */
	const FILE = 'my-wp-backup-pro/my-wp-backup-pro.php';

	/**
	 * The free edition.
	 */
	const OTROS = array( 'my-wp-backup/my-wp-backup.php' );

	/**
	 * Its scheduled tasks (its own deactivation never removes them).
	 */
	const CRON = array( 'wp_backup_run_scheduled_job', 'wp_backup_run_job', 'wp_backup_restore_backup' );

	/**
	 * Hours of its simple schedules.
	 */
	const SIMPLE = array(
		'hourly'      => 1,
		'twicedaily'  => 12,
		'daily'       => 24,
		'weekly'      => 168,
		'fortnightly' => 336,
		'monthly'     => 720,
	);

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'My WP Backup';
	}

	/**
	 * Its jobs.
	 *
	 * @return array
	 */
	private static function jobs() {
		$jobs = get_site_option( 'my-wp-backup-jobs' );
		return is_array( $jobs ) ? array_filter( $jobs, 'is_array' ) : array();
	}

	/**
	 * Whether it was set up.
	 *
	 * @return bool
	 */
	protected static function configured() {
		return (bool) self::jobs();
	}

	/**
	 * Whether it is making a backup now.
	 *
	 * @return bool
	 */
	public static function busy() {
		if ( false !== get_transient( 'my-wp-backup-running' ) || false !== get_site_transient( 'my-wp-backup-running' ) ) {
			return true;
		}
		foreach ( (array) _get_cron_array() as $hooks ) {
			if ( isset( $hooks['wp_backup_run_job'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Hours and time of a job.
	 *
	 * @param array $job Job.
	 * @return array array( hours (0 by hand), time or '' ).
	 */
	private static function when( array $job ) {
		if ( ! isset( $job['schedule_type'] ) || 'cron' !== $job['schedule_type'] ) {
			return array( 0, '' );
		}
		if ( isset( $job['cron_type'] ) && 'advanced' === $job['cron_type'] ) {
			return self::cron( isset( $job['schedule_advanced'] ) ? $job['schedule_advanced'] : '' );
		}
		$simple = isset( $job['schedule_simple'] ) ? (string) $job['schedule_simple'] : 'daily';
		$time   = '';
		$next   = isset( $job['id'] ) ? wp_next_scheduled( 'wp_backup_run_scheduled_job', array( array( $job['id'] ) ) ) : false;
		if ( $next ) {
			$time = wp_date( 'H:i', $next );
		}
		return array( isset( self::SIMPLE[ $simple ] ) ? self::SIMPLE[ $simple ] : 24, $time );
	}

	/**
	 * The job that sets the settings: the most frequent scheduled one with files, or else the
	 * most frequent scheduled one, or else the first.
	 *
	 * @return array|null
	 */
	private static function main_job() {
		$best = null;
		$hrs  = 0;
		foreach ( self::jobs() as $job ) {
			list( $hours ) = self::when( $job );
			$files         = ! isset( $job['backup_files'] ) || '1' === (string) $job['backup_files'];
			$score         = $hours ? ( $files ? $hours : 100000 + $hours ) : 1000000;
			if ( null === $best || $score < $hrs ) {
				$best = $job;
				$hrs  = $score;
			}
		}
		return $best;
	}

	/**
	 * Settings of this plugin from its own.
	 *
	 * @return array
	 */
	public static function settings() {
		$job = self::main_job();
		if ( ! $job ) {
			return array();
		}
		$s                    = array();
		list( $hours, $time ) = self::when( $job );
		$s['files_every']     = ! isset( $job['backup_files'] ) || '1' === (string) $job['backup_files'] ? self::hours( $hours ) : 0;
		$s['db_every']        = ! isset( $job['export_db'] ) || '1' === (string) $job['export_db'] ? self::hours( $hours ) : 0;
		if ( '' !== $time ) {
			$s['start_time'] = $time;
		}
		if ( isset( $job['backup_uploads'] ) ) {
			$s['include_uploads'] = '1' === (string) $job['backup_uploads'];
		}
		$exclude = array();
		foreach ( (array) ( isset( $job['file_filters'] ) ? $job['file_filters'] : array() ) as $filter ) {
			$filter = trim( (string) $filter );
			if ( preg_match( '#^\*\*/(\*\.[A-Za-z0-9]+)$#', $filter, $m ) ) {
				$exclude[] = $m[1];
			} elseif ( preg_match( '#^\*\*/([^*/]+)$#', $filter, $m ) ) {
				$exclude[] = $m[1];
			} else {
				$pattern = self::content_pattern( $filter );
				if ( null !== $pattern ) {
					$exclude[] = $pattern;
				}
			}
		}
		if ( $exclude ) {
			$s['exclude'] = self::exclude( $exclude );
		}
		if ( ! empty( $job['last_full'] ) ) {
			$s['keep_last'] = absint( $job['last_full'] );
		}
		$reports = isset( $job['rep_destination'] ) ? (array) $job['rep_destination'] : array();
		$to      = in_array( 'mail', $reports, true ) ? self::emails( isset( $job['reporter_options']['mail']['address'] ) ? $job['reporter_options']['mail']['address'] : '' ) : '';
		if ( '' !== $to ) {
			// It only mails a backup that ends well; here a report of every backup is the closest.
			$s['report_email'] = $to;
			$s['report_on']    = 'always';
		}
		return $s;
	}

	/**
	 * The destinations of its main job.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		$job     = self::main_job();
		if ( ! $job ) {
			return array();
		}
		$options = isset( $job['destination_options'] ) ? (array) $job['destination_options'] : array();
		$out     = array();
		foreach ( (array) ( isset( $job['destination'] ) ? $job['destination'] : array() ) as $type ) {
			$type = (string) $type;
			$d    = isset( $options[ $type ] ) ? (array) $options[ $type ] : array();
			$v    = function ( $key ) use ( $d ) {
				return isset( $d[ $key ] ) ? trim( (string) $d[ $key ] ) : '';
			};
			// Its backups go to "<folder>My WP Backup/<id>/".
			$folder = $v( 'folder' );
			$old    = rtrim( $folder, '/' ) . ( '' === trim( $folder, '/' ) ? '' : '/' ) . 'My WP Backup';
			$item   = null;
			switch ( $type ) {
				case 'ftp':
					$item = self::ftp( $v( 'host' ), (int) $v( 'port' ), $v( 'username' ), isset( $d['password'] ) ? (string) $d['password'] : '', $old, '1' === $v( 'ssl' ), true );
					break;
				case 'sftp':
					$item = self::sftp( $v( 'host' ), (int) $v( 'port' ), $v( 'username' ), isset( $d['password'] ) ? (string) $d['password'] : '', isset( $d['private_key'] ) ? (string) $d['private_key'] : '', $old );
					break;
				case 's3':
					$item = self::s3( $v( 'access_key' ), isset( $d['secret_key'] ) ? (string) $d['secret_key'] : '', $v( 'bucket' ), 'My WP Backup', $v( 'region' ) );
					break;
				case 'dropbox':
				case 'onedrive':
					$item = self::cloud( $type, 'My WP Backup' );
					break;
				case 'googledrive':
					$item = self::cloud( 'gdrive', 'My WP Backup' );
					break;
			}
			if ( null === $item ) {
				$skipped[] = ucfirst( $type );
				continue;
			}
			$out[] = $item;
		}
		if ( ! $out ) {
			// Only on this server: ABSPATH/my-wp-backup or the folder set.
			$o     = get_site_option( 'my-wp-backup-options' );
			$dir   = is_array( $o ) && ! empty( $o['backup_dir'] ) ? (string) $o['backup_dir'] : 'my-wp-backup';
			$out[] = self::local( 0 === strpos( $dir, '/' ) ? $dir : ABSPATH . $dir );
		}
		return $out;
	}



}
