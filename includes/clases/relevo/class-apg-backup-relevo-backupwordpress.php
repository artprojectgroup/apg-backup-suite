<?php
/**
 * Switch from BackUpWordPress (its zips).
 *
 * Where everything lives: docs/importar/backupwordpress.md.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Its schedules are options hmbkp_schedule_{id} (type complete, file or database; its frequency,
 * its time, how many it keeps, what it leaves out and its e-mail). Its backups, zips in
 * wp-content/backupwordpress-{key}-backups (or in uploads, or HMBKP_PATH): the files of the website
 * as they are in its folder, and its dump database-{site}-{id}.sql at the root of the zip.
 */
final class APG_Backup_Relevo_Backupwordpress extends APG_Backup_Relevo_Origen {

	/**
	 * Main file.
	 */
	const FILE = 'backupwordpress/backupwordpress.php';

	/**
	 * Its scheduled task (one for each schedule, with its id).
	 */
	const CRON = array( 'hmbkp_schedule_hook' );

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'BackUpWordPress';
	}

	/**
	 * Its schedules, by their id.
	 *
	 * @return array
	 */
	private static function schedules() {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'hmbkp_schedule_' ) . '%' ) ) as $name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Its options by their beginning, read once.
			$value = get_option( (string) $name );
			if ( is_array( $value ) && 'hmbkp_schedule_hook' !== $name ) {
				$out[ substr( (string) $name, strlen( 'hmbkp_schedule_' ) ) ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Its folder of backups: HMBKP_PATH, or the one it made in wp-content or in uploads.
	 *
	 * @return string
	 */
	private static function store() {
		if ( defined( 'HMBKP_PATH' ) && is_string( HMBKP_PATH ) && '' !== HMBKP_PATH ) {
			return untrailingslashit( wp_normalize_path( HMBKP_PATH ) );
		}
		$up    = wp_upload_dir( null, false );
		$found = array_merge( (array) glob( WP_CONTENT_DIR . '/backupwordpress-*-backups', GLOB_ONLYDIR ), (array) glob( $up['basedir'] . '/backupwordpress-*-backups', GLOB_ONLYDIR ) );
		return $found ? untrailingslashit( wp_normalize_path( (string) $found[0] ) ) : '';
	}

	/**
	 * Whether it was set up: a schedule of its.
	 *
	 * @return bool
	 */
	protected static function configured() {
		return (bool) self::schedules() || '' !== self::store();
	}

	/**
	 * Whether it is backing up: the file .backup-{id}-running of its folder, younger than two hours.
	 *
	 * @return bool
	 */
	public static function busy() {
		$store = self::store();
		if ( '' === $store ) {
			return false;
		}
		clearstatcache();
		foreach ( (array) glob( $store . '/.backup-*-running' ) as $file ) {
			if ( (int) filemtime( (string) $file ) >= time() - 2 * HOUR_IN_SECONDS ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Settings of this plugin from its schedules: for its files and for its database, the most
	 * frequent one that saves them; its time, how many it keeps, what it leaves out, its e-mail.
	 *
	 * @return array
	 */
	public static function settings() {
		$known = array(
			'hourly'      => 1,
			'twicedaily'  => 12,
			'daily'       => 24,
			'weekly'      => 168,
			'fortnightly' => 336,
			'monthly'     => 720,
		);
		$best  = array(
			'files' => null,
			'db'    => null,
		);
		$keep  = 0;
		$out   = array(
			'files_every' => 0,
			'db_every'    => 0,
		);
		$skip  = array();
		$mails = array();
		foreach ( self::schedules() as $s ) {
			$every = isset( $s['reoccurrence'], $known[ $s['reoccurrence'] ] ) ? $known[ $s['reoccurrence'] ] : 0;
			$type  = isset( $s['type'] ) ? (string) $s['type'] : 'complete';
			if ( ! $every ) {
				continue;
			}
			foreach ( array(
				'files' => 'database' !== $type,
				'db'    => 'file' !== $type,
			) as $part => $has ) {
				if ( $has && ( null === $best[ $part ] || $every < $best[ $part ]['every'] ) ) {
					$best[ $part ] = array(
						'every' => $every,
						's'     => $s,
					);
				}
			}
			$keep = max( $keep, isset( $s['max_backups'] ) ? (int) $s['max_backups'] : 3 );
			foreach ( isset( $s['excludes'] ) ? (array) $s['excludes'] : array() as $rule ) {
				$pattern = self::content_pattern( (string) $rule );
				if ( null !== $pattern ) {
					$skip[] = $pattern;
				} elseif ( false === strpos( (string) $rule, '/' ) && '' !== trim( (string) $rule ) ) {
					$skip[] = trim( (string) $rule ); // A name or a pattern anywhere (*.log).
				}
			}
			if ( ! empty( $s['email']['email'] ) ) {
				$mails[] = (string) $s['email']['email'];
			}
		}
		foreach ( array(
			'files' => 'files_every',
			'db'    => 'db_every',
		) as $part => $key ) {
			if ( null !== $best[ $part ] ) {
				$out[ $key ] = self::hours( $best[ $part ]['every'] );
			}
		}
		$main = null !== $best['files'] ? $best['files'] : $best['db'];
		if ( $main && $main['every'] >= 24 && ! empty( $main['s']['schedule_start_time'] ) ) {
			$out['start_time'] = wp_date( 'H:i', (int) $main['s']['schedule_start_time'] );
			if ( $main['every'] >= 168 ) {
				$out['start_weekday'] = (int) wp_date( 'w', (int) $main['s']['schedule_start_time'] );
			}
		}
		if ( $keep ) {
			$out['keep_last'] = $keep;
		}
		if ( $skip ) {
			$out['exclude'] = self::exclude( $skip );
		}
		$mail = self::emails( implode( ',', $mails ) );
		if ( '' !== $mail ) {
			$out['report_email'] = $mail;
			$out['report_on']    = 'always';
		}
		return $out;
	}

	/**
	 * Its destination: its folder of backups (the services of its paid extensions, gone, are not
	 * brought).
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		$store   = self::store();
		return '' !== $store ? array( self::local( $store ) ) : array();
	}




}
