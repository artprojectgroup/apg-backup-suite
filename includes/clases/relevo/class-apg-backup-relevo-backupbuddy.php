<?php
/**
 * Switch from BackupBuddy / Solid Backups (Legacy).
 *
 * Where everything lives: docs/importar/mapa-relevo.md, §1.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Everything is in the option pb_backupbuddy of the main site, in plain text: its schedules
 * (each with a profile and its destinations), its profiles (what is backed up and excluded),
 * its limits and its e-mails. Its schedules run through Action Scheduler.
 */
final class APG_Backup_Relevo_Backupbuddy extends APG_Backup_Relevo_Origen {

	/**
	 * Main file.
	 */
	const FILE = 'backupbuddy/backupbuddy.php';

	/**
	 * Its scheduled tasks (WP-Cron and Action Scheduler).
	 */
	const CRON = array( 'backupbuddy_cron', 'itbub_cron_test' );

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'BackupBuddy';
	}

	/**
	 * Its settings.
	 *
	 * @return array
	 */
	private static function options() {
		$o = self::main_option( 'pb_backupbuddy' );
		return is_array( $o ) ? $o : array();
	}

	/**
	 * Whether it was set up.
	 *
	 * @return bool
	 */
	protected static function configured() {
		return (bool) self::options();
	}

	/**
	 * Whether it is making or restoring a backup now.
	 *
	 * @return bool
	 */
	public static function busy() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return false;
		}
		return as_has_scheduled_action( 'backupbuddy_cron', null, 'solid-backups-create' ) || as_has_scheduled_action( 'backupbuddy_cron', null, 'solid-backups-restore' );
	}

	/**
	 * Its schedules switched on, each with its kind (full, db, files…) and hours.
	 *
	 * @return array
	 */
	private static function schedules() {
		$o   = self::options();
		$out = array();
		foreach ( isset( $o['schedules'] ) ? (array) $o['schedules'] : array() as $schedule ) {
			if ( ! is_array( $schedule ) || ( isset( $schedule['on_off'] ) && '1' !== (string) $schedule['on_off'] ) ) {
				continue;
			}
			$profile = isset( $schedule['profile'], $o['profiles'][ $schedule['profile'] ] ) ? (array) $o['profiles'][ $schedule['profile'] ] : array();
			$out[]   = array(
				'type'    => isset( $profile['type'] ) ? (string) $profile['type'] : 'full',
				'profile' => $profile,
				'hours'   => self::schedule_hours( isset( $schedule['interval'] ) ? $schedule['interval'] : 'monthly' ),
				'first'   => isset( $schedule['first_run'] ) ? (int) $schedule['first_run'] : 0,
				'dests'   => array_filter( explode( '|', isset( $schedule['remote_destinations'] ) ? (string) $schedule['remote_destinations'] : '' ), 'strlen' ),
			);
		}
		// The most frequent first: the one with the files decides what is backed up.
		usort(
			$out,
			function ( $a, $b ) {
				return $a['hours'] <=> $b['hours'];
			}
		);
		return $out;
	}

	/**
	 * The schedule that sets what is backed up: the most frequent full one, or else the most
	 * frequent one.
	 *
	 * @return array|null
	 */
	private static function main_schedule() {
		$all = self::schedules();
		foreach ( $all as $schedule ) {
			if ( 'full' === $schedule['type'] ) {
				return $schedule;
			}
		}
		return $all ? $all[0] : null;
	}

	/**
	 * Settings of this plugin from its own.
	 *
	 * @return array
	 */
	public static function settings() {
		$o     = self::options();
		$s     = array();
		$files = 0;
		$db    = 0;
		foreach ( self::schedules() as $schedule ) {
			$skip_db  = ! empty( $schedule['profile']['skip_database_dump'] ) && '1' === (string) $schedule['profile']['skip_database_dump'];
			$has_db   = in_array( $schedule['type'], array( 'full', 'db' ), true ) && ! $skip_db;
			$has_file = 'db' !== $schedule['type'];
			if ( $has_db && ( ! $db || $schedule['hours'] < $db ) ) {
				$db = $schedule['hours'];
			}
			if ( $has_file && ( ! $files || $schedule['hours'] < $files ) ) {
				$files = $schedule['hours'];
			}
		}
		$main = self::main_schedule();
		if ( $main ) {
			$s['files_every'] = self::hours( $files );
			$s['db_every']    = self::hours( $db );
			if ( $main['first'] ) {
				$s['start_time'] = gmdate( 'H:i', $main['first'] + (int) round( (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) );
			}
			$profile  = $main['profile'];
			$defaults = isset( $o['profiles'][0] ) ? (array) $o['profiles'][0] : array();
			foreach ( array(
				'plugins' => 'exclude_plugins',
				'themes'  => 'exclude_themes',
				'uploads' => 'exclude_media',
			) as $part => $flag ) {
				if ( isset( $profile[ $flag ] ) ) {
					$s[ 'include_' . $part ] = '1' !== (string) $profile[ $flag ];
				}
			}
			$lines   = isset( $profile['excludes'] ) && '-1' !== (string) $profile['excludes'] ? (string) $profile['excludes'] : ( isset( $defaults['excludes'] ) ? (string) $defaults['excludes'] : '' );
			$exclude = array();
			foreach ( preg_split( '/\R/', $lines ) as $line ) {
				$pattern = self::content_pattern( ltrim( trim( $line ), '/' ) );
				if ( null !== $pattern ) {
					$exclude[] = $pattern;
				}
			}
			if ( $exclude ) {
				$s['exclude'] = self::exclude( $exclude );
			}
		}
		$keep = ! empty( $o['archive_limit'] ) ? absint( $o['archive_limit'] ) : ( ! empty( $o['archive_limit_full'] ) ? absint( $o['archive_limit_full'] ) : 0 );
		if ( $keep ) {
			$s['keep_last'] = $keep;
		}
		$errors = self::emails( isset( $o['email_notify_error'] ) ? $o['email_notify_error'] : '' );
		$done   = self::emails( isset( $o['email_notify_scheduled_complete'] ) ? $o['email_notify_scheduled_complete'] : '' );
		$to     = self::emails( array_merge( explode( ',', $errors ), explode( ',', $done ) ) );
		if ( '' !== $to ) {
			$s['report_email'] = $to;
			$s['report_on']    = '' !== $done ? 'always' : 'errors';
		}
		return $s;
	}

	/**
	 * Its destinations: those of its schedules switched on, or its local folder.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		$o       = self::options();
		$remote  = isset( $o['remote_destinations'] ) ? (array) $o['remote_destinations'] : array();
		$ids     = array();
		foreach ( self::schedules() as $schedule ) {
			$ids = array_merge( $ids, $schedule['dests'] );
		}
		$out = array();
		foreach ( array_unique( $ids ) as $id ) {
			if ( ! isset( $remote[ $id ] ) || ! is_array( $remote[ $id ] ) ) {
				continue;
			}
			$item = self::destination( $remote[ $id ], $o );
			if ( null === $item ) {
				$skipped[] = isset( $remote[ $id ]['type'] ) ? (string) $remote[ $id ]['type'] : '?';
				continue;
			}
			if ( ! empty( $remote[ $id ]['title'] ) && empty( $item['connect'] ) ) {
				$item['dest']['label'] = (string) $remote[ $id ]['title'];
			}
			$out[] = $item;
		}
		if ( ! $out ) {
			// Its backups on this server: wp-content/uploads/backupbuddy_backups/ or the folder set.
			$dir = isset( $o['backup_directory'] ) && '' !== (string) $o['backup_directory'] ? (string) $o['backup_directory'] : '';
			if ( '' === $dir ) {
				$up  = wp_upload_dir( null, false );
				$dir = trailingslashit( $up['basedir'] ) . 'backupbuddy_backups';
			}
			$out[] = self::local( $dir );
		}
		return $out;
	}

	/**
	 * One of its remote destinations.
	 *
	 * @param array $d Destination.
	 * @param array $o Its settings.
	 * @return array|null
	 */
	private static function destination( array $d, array $o ) {
		$v    = function ( $key ) use ( $d ) {
			return isset( $d[ $key ] ) ? trim( (string) $d[ $key ] ) : '';
		};
		$type = $v( 'type' );
		switch ( $type ) {
			case 'ftp':
				return self::ftp( $v( 'address' ), 0, $v( 'username' ), isset( $d['password'] ) ? (string) $d['password'] : '', $v( 'path' ), '1' === $v( 'ftps' ), '1' !== $v( 'active_mode' ) );
			case 'sftp':
				// Its private key, if any, is a file of the uploads of the main site; the password is then that of the key.
				$key = '';
				if ( ! empty( $o['log_serial'] ) ) {
					$up   = wp_upload_dir( null, false );
					$file = trailingslashit( $up['basedir'] ) . 'backupbuddy-sftp-key-' . sanitize_file_name( (string) $o['log_serial'] ) . '.txt';
					$key  = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file of the old plugin.
				}
				return self::sftp( $v( 'address' ), 0, $v( 'username' ), isset( $d['password'] ) ? (string) $d['password'] : '', $key, $v( 'path' ) );
			case 's33':
			case 's32':
				// Only Amazon: its "region" is a host (s3-eu-west-1.amazonaws.com).
				$region = preg_replace( '/\.amazonaws\.com(\.cn)?$/', '', $v( 'region' ) );
				$region = preg_replace( '/^s3[.-]?/', '', $region );
				return self::s3( $v( 'accesskey' ), isset( $d['secretkey'] ) ? (string) $d['secretkey'] : '', $v( 'bucket' ), trim( $v( 'directory' ), '/' ), '' === $region ? 'us-east-1' : $region );
			case 'local':
				return '' === $v( 'path' ) ? null : self::local( $v( 'path' ), trailingslashit( $v( 'path' ) ) . self::SUBCARPETA );
			case 'dropbox3':
			case 'dropbox2':
				return self::cloud( 'dropbox', 'BackupBuddy' );
			case 'gdrive2':
			case 'gdrive':
				return self::cloud( 'gdrive', 'BackupBuddy' );
			case 'onedrive':
				return self::cloud( 'onedrive', 'BackupBuddy' );
		}
		return null;
	}


}
