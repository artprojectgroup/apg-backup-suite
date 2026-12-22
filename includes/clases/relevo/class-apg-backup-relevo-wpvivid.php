<?php
/**
 * Switch from WPvivid Backup (free and Pro).
 *
 * Where everything lives: docs/importar/wpvivid-backuply.md, §2.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Its settings are options of the main site: the schedule (one in the free one, several in the
 * Pro one), its storages (wpvivid_upload_setting, the passwords in base64 when is_encrypt), the
 * ones in use (wpvivid_user_history), the retention and the encryption of the database (Pro),
 * and the e-mail. Neither the free one nor the Pro one has a hook of deactivation: their
 * scheduled tasks, one per schedule in the Pro one, are every task of WP-Cron named wpvivid_*.
 *
 * Its backups are zips named [{prefix}_]{id}_{Y-m-d-H-i}_backup_{kind}[.partNNN].zip, each with
 * its description (wpvivid_package_info.json); a combined one holds the zips of each kind.
 */
final class APG_Backup_Relevo_Wpvivid extends APG_Backup_Relevo_Origen {

	/**
	 * Main file (the free one, which the Pro one needs).
	 */
	const FILE = 'wpvivid-backuprestore/wpvivid-backuprestore.php';

	/**
	 * The Pro one.
	 */
	const OTROS = array( 'wpvivid-backup-pro/wpvivid-backup-pro.php' );

	/**
	 * Its fixed scheduled tasks; those of each schedule of the Pro one are found by their name.
	 */
	const CRON = array(
		'wpvivid_main_schedule_event',
		'wpvivid_resume_schedule_event',
		'wpvivid_clean_backing_up_data_event',
		'wpvivid_task_monitor_event',
		'wpvivid_clean_backup_record_event',
		'wpvivid_backup_2_schedule_event',
		'wpvivid_task_monitor_event_2',
		'wpvivid_clean_backup_2_data_event',
		'wpvivid_clean_remote_schedule_event',
		'wpvivid_clean_remote_schedule_single_event',
		'wpvivid_dashboard_update_event',
		'wpvivid_auto_update_schedule',
	);

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'WPvivid';
	}

	/**
	 * One of its options, of the main site, as a list.
	 *
	 * @param string $key Option.
	 * @return array
	 */
	private static function opt( $key ) {
		$value = self::main_option( $key, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Whether it was set up.
	 *
	 * @return bool
	 */
	protected static function configured() {
		foreach ( array( 'wpvivid_schedule_setting', 'wpvivid_schedule_addon_setting', 'wpvivid_upload_setting', 'wpvivid_common_setting' ) as $key ) {
			if ( false !== self::main_option( $key, false ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether it is making a backup or a restore now.
	 *
	 * @return bool
	 */
	public static function busy() {
		foreach ( self::opt( 'wpvivid_task_list' ) as $task ) {
			$str = is_array( $task ) && isset( $task['status']['str'] ) ? (string) $task['status']['str'] : '';
			if ( in_array( $str, array( 'running', 'no_responds' ), true ) ) {
				return true;
			}
		}
		$restore = self::opt( 'wpvivid_restore_task' );
		return isset( $restore['status'] ) && ! in_array( (string) $restore['status'], array( 'completed', 'error', '' ), true );
	}

	/**
	 * Deactivates it and removes every task of WP-Cron of it: one per schedule of the Pro one
	 * (wpvivid_schedule_event{uniqid}), its incremental ones, all named wpvivid_*.
	 *
	 * @return bool Whether it was deactivated.
	 */
	public static function deactivate() {
		$done = parent::deactivate();
		if ( $done ) {
			foreach ( self::cron_hooks() as $hook ) {
				wp_unschedule_hook( $hook );
			}
		}
		return $done;
	}

	/**
	 * Its tasks in WP-Cron, by their name.
	 *
	 * @return string[]
	 */
	public static function cron_hooks() {
		$hooks = array();
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( 0 === strpos( (string) $hook, 'wpvivid_' ) ) {
					$hooks[ $hook ] = true;
				}
			}
		}
		return array_keys( $hooks );
	}

	/**
	 * The password of its encrypted databases (Pro), kept in plain text ('' when it does not
	 * encrypt): the new backups stay encrypted, and the old ones are opened with it.
	 *
	 * @return string
	 */
	public static function passphrase() {
		$common = self::opt( 'wpvivid_common_setting' );
		return ! empty( $common['encrypt_db'] ) && '1' === (string) $common['encrypt_db'] && ! empty( $common['encrypt_db_password'] ) ? (string) $common['encrypt_db_password'] : '';
	}

	/**
	 * Hours of one of its recurrences.
	 *
	 * @param string $type Recurrence.
	 * @return float
	 */
	private static function recurrence( $type ) {
		$known = array(
			'wpvivid_hourly'      => 1,
			'wpvivid_2hours'      => 2,
			'wpvivid_4hours'      => 4,
			'wpvivid_6hours'      => 6,
			'wpvivid_8hours'      => 8,
			'wpvivid_12hours'     => 12,
			'wpvivid_daily'       => 24,
			'wpvivid_2days'       => 48,
			'wpvivid_3days'       => 72,
			'wpvivid_weekly'      => 168,
			'wpvivid_fortnightly' => 336,
			'wpvivid_monthly'     => 720,
			'onceday'             => 24,
			'montly'              => 720,
		);
		return isset( $known[ $type ] ) ? (float) $known[ $type ] : self::schedule_hours( $type );
	}

	/**
	 * Its schedules switched on, the most frequent first: those of the Pro one, or that of the
	 * free one.
	 *
	 * @return array
	 */
	private static function schedules() {
		$raw = array();
		$pro = self::opt( 'wpvivid_schedule_addon_setting' );
		if ( $pro ) {
			if ( ! empty( self::main_option( 'wpvivid_enable_schedules', false ) ) ) {
				foreach ( $pro as $schedule ) {
					if ( is_array( $schedule ) && isset( $schedule['status'] ) && 'Active' === $schedule['status'] ) {
						$raw[] = $schedule;
					}
				}
			}
		} else {
			$free = self::opt( 'wpvivid_schedule_setting' );
			if ( ! empty( $free['enable'] ) ) {
				$raw[] = $free;
			}
		}
		$out = array();
		foreach ( $raw as $schedule ) {
			$backup = isset( $schedule['backup'] ) && is_array( $schedule['backup'] ) ? $schedule['backup'] : array();
			$parts  = array();
			if ( isset( $backup['backup_files'] ) ) {
				$what  = (string) $backup['backup_files'];
				$files = in_array( $what, array( 'files+db', 'files' ), true );
				$db    = in_array( $what, array( 'files+db', 'db' ), true );
			} else {
				// Custom (Pro): its parts one by one.
				$select = isset( $backup['backup_select'] ) ? (array) $backup['backup_select'] : array();
				$db     = ! empty( $select['db'] );
				foreach ( array(
					'core'    => 'core',
					'plugin'  => 'plugins',
					'themes'  => 'themes',
					'uploads' => 'uploads',
					'content' => 'others',
				) as $key => $part ) {
					$parts[ $part ] = ! empty( $select[ $key ] );
				}
				$files = in_array( true, $parts, true );
			}
			$out[] = array(
				'hours'  => self::recurrence( isset( $schedule['type'] ) ? (string) $schedule['type'] : '' ),
				'time'   => ! empty( $schedule['start_time'] ) ? gmdate( 'H:i', (int) $schedule['start_time'] + (int) round( (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) ) : '',
				'files'  => $files,
				'db'     => $db,
				'parts'  => $parts,
				'backup' => $backup,
			);
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $a['hours'] <=> $b['hours'];
			}
		);
		return $out;
	}

	/**
	 * Settings of this plugin from its own.
	 *
	 * @return array
	 */
	public static function settings() {
		$s     = array();
		$all   = self::schedules();
		$files = 0;
		$db    = 0;
		$main  = null;
		foreach ( $all as $schedule ) {
			if ( $schedule['files'] && ( ! $files || $schedule['hours'] < $files ) ) {
				$files = $schedule['hours'];
			}
			if ( $schedule['db'] && ( ! $db || $schedule['hours'] < $db ) ) {
				$db = $schedule['hours'];
			}
			if ( null === $main && $schedule['files'] && $schedule['db'] ) {
				$main = $schedule; // The most frequent full one sets the rest.
			}
		}
		$main             = null !== $main ? $main : ( $all ? $all[0] : null );
		$s['files_every'] = self::hours( $files );
		$s['db_every']    = self::hours( $db );
		if ( $main && preg_match( '/^\d\d:\d\d$/', $main['time'] ) ) {
			$s['start_time'] = $main['time'];
		}
		if ( $main && $main['parts'] ) {
			foreach ( $main['parts'] as $part => $on ) {
				$s[ 'include_' . $part ] = $on;
			}
		}
		// Its exclusions (Pro, by schedule): folders by their name or path, and extensions.
		$b       = $main ? $main['backup'] : array();
		$exclude = array();
		$lists   = array(
			'exclude_themes'  => 'themes/',
			'exclude_plugins' => 'plugins/',
			'exclude_uploads' => 'uploads/',
			'exclude_content' => '',
		);
		foreach ( $lists as $key => $before ) {
			foreach ( isset( $b[ $key ] ) ? (array) $b[ $key ] : array() as $path ) {
				$path = trim( str_replace( '\\', '/', (string) $path ), '/' );
				if ( '' !== $path && false === strpos( $path, '..' ) ) {
					$exclude[] = $before . $path;
				}
			}
		}
		foreach ( array( 'exclude_themes_files', 'exclude_plugins_files', 'exclude_uploads_files', 'exclude_content_files' ) as $key ) {
			foreach ( isset( $b[ $key ] ) ? (array) $b[ $key ] : array() as $regex ) {
				if ( preg_match( '/^\.\*\\\\\.([A-Za-z0-9]+)\$$/', (string) $regex, $m ) ) {
					$exclude[] = '*.' . $m[1];
				}
			}
		}
		if ( $exclude ) {
			$s['exclude'] = self::exclude( $exclude );
		}
		// Retention: of its local backups, or of the remote ones when it keeps none here.
		$common = self::opt( 'wpvivid_common_setting' );
		$keep   = isset( $common['max_backup_count'] ) ? (int) $common['max_backup_count'] : 0;
		if ( $main && isset( $main['backup']['local'] ) && ! $main['backup']['local'] && ! empty( $common['max_remote_backup_count'] ) ) {
			$keep = (int) $common['max_remote_backup_count'];
		}
		if ( $keep > 0 ) {
			$s['keep_last'] = $keep;
		}
		// E-mail: the Pro one keeps each address with its own switch.
		$pro   = self::opt( 'wpvivid_email_setting_addon' );
		$email = $pro ? $pro : self::opt( 'wpvivid_email_setting' );
		if ( $email ) {
			$to = array();
			foreach ( isset( $email['send_to'] ) ? (array) $email['send_to'] : array() as $key => $value ) {
				if ( $pro ) {
					if ( is_array( $value ) && isset( $value['email_enable'] ) && '1' === (string) $value['email_enable'] ) {
						$to[] = (string) $key;
					}
				} else {
					$to[] = (string) $value;
				}
			}
			$to = self::emails( $to );
			if ( empty( $email['email_enable'] ) || '' === $to ) {
				$s['report_on'] = 'never';
			} else {
				$s['report_email'] = $to;
				$s['report_on']    = ! empty( $email['always'] ) ? 'always' : 'errors';
			}
		}
		return $s;
	}

	/**
	 * Its storages in use, or the folder of this server when there is none.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		$remotes = self::opt( 'wpvivid_upload_setting' );
		$history = self::opt( 'wpvivid_user_history' );
		$ids     = isset( $history['remote_selected'] ) ? array_map( 'strval', (array) $history['remote_selected'] ) : array();
		$out     = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $remotes[ $id ] ) || ! is_array( $remotes[ $id ] ) ) {
				continue;
			}
			$type = isset( $remotes[ $id ]['type'] ) ? (string) $remotes[ $id ]['type'] : '';
			if ( 'send_to_site' === $type ) {
				continue; // A migration, not a storage.
			}
			$item = self::destination( $remotes[ $id ] );
			if ( null === $item ) {
				$skipped[] = ! empty( $remotes[ $id ]['name'] ) ? (string) $remotes[ $id ]['name'] : $type;
				continue;
			}
			if ( ! empty( $remotes[ $id ]['name'] ) && empty( $item['connect'] ) ) {
				$item['dest']['label'] = (string) $remotes[ $id ]['name'];
			}
			$out[] = $item;
		}
		if ( ! $out ) {
			// Its backups on this server: wp-content/wpvividbackups or the folder set.
			$local = self::opt( 'wpvivid_local_setting' );
			$path  = ! empty( $local['path'] ) ? trim( (string) $local['path'], '/' ) : 'wpvividbackups';
			$out[] = self::local( WP_CONTENT_DIR . '/' . $path );
		}
		return $out;
	}

	/**
	 * One storage.
	 *
	 * @param array $d Storage.
	 * @return array|null
	 */
	private static function destination( array $d ) {
		$v      = function ( $key ) use ( $d ) {
			return isset( $d[ $key ] ) && ! is_array( $d[ $key ] ) ? trim( (string) $d[ $key ] ) : '';
		};
		$secret = function ( $key ) use ( $d ) {
			$value = isset( $d[ $key ] ) ? (string) $d[ $key ] : '';
			if ( isset( $d['is_encrypt'] ) && 1 === (int) $d['is_encrypt'] ) {
				$plain = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Its format: the secret in base64.
				$value = false === $plain ? $value : $plain;
			}
			return $value;
		};
		// The Pro one keeps its backups in its root folder and a folder of its own below.
		$join = function () {
			$parts = array();
			foreach ( func_get_args() as $part ) {
				$part = trim( str_replace( '\\', '/', (string) $part ), '/' );
				if ( '' !== $part ) {
					$parts[] = $part;
				}
			}
			return implode( '/', $parts );
		};
		switch ( $v( 'type' ) ) {
			case 'ftp':
				$address = '' !== $v( 'server' ) ? $v( 'server' ) : $v( 'host' );
				$path    = isset( $d['root_path'] ) ? $join( $v( 'path' ), $v( 'root_path' ), $v( 'custom_path' ) ) : $v( 'path' );
				return self::ftp( $address, (int) $v( 'port' ), $v( 'username' ), $secret( 'password' ), $path, ! empty( $d['use_ftps'] ), ! isset( $d['passive'] ) || ! empty( $d['passive'] ) );
			case 'sftp':
				$path = isset( $d['root_path'] ) ? $join( $v( 'path' ), $v( 'root_path' ), $v( 'custom_path' ) ) : $v( 'path' );
				return self::sftp( $v( 'host' ), (int) $v( 'port' ), $v( 'username' ), $secret( 'password' ), '', $path );
			case 'amazons3':
				$bucket = $v( 'bucket' );
				$path   = isset( $d['root_path'] ) ? $join( $v( 'root_path' ), $v( 'path' ) ) : $v( 'path' );
				if ( '' === $bucket && preg_match( '#^s3://([^/]+)/?(.*)$#', $v( 's3Path' ), $m ) ) {
					$bucket = $m[1];
					$path   = $m[2];
				}
				// It keeps no region: asked to the bucket on the first check.
				return self::s3( $v( 'access' ), $secret( 'secret' ), $bucket, $path );
			case 's3compat':
			case 'wasabi':
				$bucket = $v( 'bucket' );
				$path   = isset( $d['root_path'] ) ? $join( $v( 'root_path' ), $v( 'path' ) ) : $v( 'path' );
				if ( '' === $bucket && preg_match( '#^s3generic://([^/]+)/?(.*)$#', $v( 's3directory' ), $m ) ) {
					$bucket = $m[1];
					$path   = $m[2];
				}
				$host = preg_replace( '#^https?://#i', '', rtrim( $v( 'endpoint' ), '/' ) );
				if ( '' === $host ) {
					return null;
				}
				if ( 'wasabi' === $v( 'type' ) ) {
					$region = preg_match( '/^s3\.([a-z0-9-]+)\.wasabisys\.com$/', $host, $m ) ? $m[1] : 'us-east-1';
				} else {
					$region = (string) strtok( $host, '.' ); // Its rule: the first label (nyc3).
				}
				return self::s3( $v( 'access' ), $secret( 'secret' ), $bucket, $path, $region, 'https://' . $host );
			case 'b2':
				if ( '' === $v( 'appkeyid' ) || '' === $v( 'bucket' ) ) {
					return null;
				}
				$path   = $join( $v( 'root_path' ), $v( 'path' ) );
				$region = preg_match( '#^https://s3\.([a-z0-9-]+)\.backblazeb2\.com#', $v( 's3ApiUrl' ), $m ) ? $m[1] : '';
				$config = array(
					'access_key' => $v( 'appkeyid' ),
					'secret_key' => isset( $d['appkey'] ) ? (string) $d['appkey'] : '',
					'bucket'     => $v( 'bucket' ),
					'endpoint'   => 's3.{region}.backblazeb2.com',
					'region'     => '' !== $region ? $region : 'us-west-004',
					'path'       => self::sub( $path ),
				);
				return self::item( 'backblaze', $v( 'bucket' ), $config, $path, '' !== $region ? array() : array( 'b2' ) );
			case 'dropbox':
				return self::cloud( 'dropbox', $join( $v( 'root_path' ), $v( 'path' ) ) );
			case 'googledrive':
				return self::cloud( 'gdrive', $join( $v( 'root_path' ), '' !== $v( 'path' ) ? $v( 'path' ) : 'wpvividbackups' ) );
			case 'onedrive':
				return self::cloud( 'onedrive', $join( $v( 'root_path' ), $v( 'path' ) ) );
		}
		// pCloud (by its own app): no equivalent here.
		return null;
	}



}
