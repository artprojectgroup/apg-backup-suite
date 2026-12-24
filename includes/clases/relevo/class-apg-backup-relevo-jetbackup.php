<?php
/**
 * Switch from JetBackup 3 (its format of its own, not that of Backup Guard).
 *
 * Where everything lives: docs/importar/jetbackup.md.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Its keys are constants of a class in plugins/backup/config/config.php; its data, documents of
 * SleekDB (a JSON file each) in {wp-content}/{uploads}/{MAIN_DATA_FOLDER}/{DB_MAIN_FOLDER}: its
 * jobs, schedules, destinations (their options encrypted with ENCRYPTION_KEY) and settings. Its
 * backups are folders job_1_{24 hex}/snap_{Y-m-d}_{His}_{24 hex} (UTC) on each destination, with
 * meta/meta.json, files/files.tar[.gz] (a tar, its paths relative to the folder above wp-content,
 * with no blocks of zeros at its end), database/{table}.sql[.gz] (one dump of mysqldump-php per
 * table, escaped as MySQL does), config/ and log/.
 */
final class APG_Backup_Relevo_Jetbackup extends APG_Backup_Relevo_Origen {

	/**
	 * Main file (the folder of wordpress.org that Backup Guard had before).
	 */
	const FILE = 'backup/backup.php';

	/**
	 * No other edition.
	 */
	const OTROS = array();

	/**
	 * No scheduled task of WP-Cron: it runs by the heartbeat of the administration, its own URL of
	 * cron or the crontab of the server.
	 */
	const CRON = array();

	/**
	 * Hours of each type of its schedules (1 hourly, 2 daily, 3 weekly, 4 monthly).
	 */
	const TIPOS = array(
		1 => 1,
		2 => 24,
		3 => 168,
		4 => 720,
	);

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'JetBackup';
	}

	/**
	 * Its main file, only when it is JetBackup 3 (its folder src/JetBackup).
	 *
	 * @return string[]
	 */
	protected static function files() {
		return is_dir( WP_PLUGIN_DIR . '/backup/src/JetBackup' ) ? parent::files() : array();
	}

	/**
	 * Its keys (config.php), read without running it: "const KEY = 'value';".
	 *
	 * @return array
	 */
	private static function config() {
		$file = WP_PLUGIN_DIR . '/backup/config/config.php';
		$text = is_file( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of another plugin, read and not run.
		$out  = array();
		if ( preg_match_all( "/const\\s+([A-Z0-9_]+)\\s*=\\s*(?:'((?:[^'\\\\]|\\\\.)*)'|([^;]*));/", $text, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $one ) {
				$out[ $one[1] ] = isset( $one[3] ) && '' !== $one[3] ? trim( $one[3] ) : htmlspecialchars_decode( stripslashes( $one[2] ), ENT_QUOTES );
			}
		}
		if ( ! $out && defined( 'DB_PASSWORD' ) ) {
			// Its copy in the database, encrypted with the password of the database: it rebuilds config.php from it.
			$data = self::decrypt( (string) get_option( 'jetbackup_config', '' ), DB_PASSWORD );
			$data = '' !== $data ? @unserialize( $data, array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- How it keeps it; no class is built.
			foreach ( is_array( $data ) ? $data : array() as $key => $value ) {
				if ( is_scalar( $value ) ) {
					$out[ 'JET_2FA_ENABLED' === $key ? $key : (string) preg_replace( '/^JET_/', '', (string) $key ) ] = (string) $value;
				}
			}
		}
		return $out;
	}

	/**
	 * Its folder of data.
	 *
	 * @return string '' when it is not known.
	 */
	private static function data_dir() {
		$c = self::config();
		if ( ! empty( $c['ALTERNATE_DATA_FOLDER'] ) && 'null' !== $c['ALTERNATE_DATA_FOLDER'] ) {
			return untrailingslashit( wp_normalize_path( $c['ALTERNATE_DATA_FOLDER'] ) );
		}
		if ( empty( $c['MAIN_DATA_FOLDER'] ) ) {
			return '';
		}
		$up = wp_get_upload_dir();
		// Its folder above wp-content, then "wp-content" and the name of the folder of uploads.
		return untrailingslashit( wp_normalize_path( dirname( WP_CONTENT_DIR ) ) ) . '/wp-content/' . basename( (string) $up['basedir'] ) . '/' . $c['MAIN_DATA_FOLDER'];
	}

	/**
	 * The documents of one of its collections of SleekDB.
	 *
	 * @param string $name jobs, schedules, destinations, settings, queue.
	 * @return array _id => document.
	 */
	private static function collection( $name ) {
		$c   = self::config();
		$dir = self::data_dir();
		if ( '' === $dir || empty( $c['DB_MAIN_FOLDER'] ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) glob( $dir . '/' . $c['DB_MAIN_FOLDER'] . '/' . $name . '/data/*.json' ) as $file ) {
			$doc = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A document of another plugin.
			if ( ! is_array( $doc ) && is_file( $file . '.swap' ) ) {
				$doc = json_decode( (string) file_get_contents( $file . '.swap' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Its copy of a write cut, as SleekDB reads it.
			}
			if ( is_array( $doc ) ) {
				$out[ isset( $doc['_id'] ) ? (int) $doc['_id'] : count( $out ) ] = $doc;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * A value it encrypted (Encryption\Crypt): base64 of the vector, "|", base64 of AES-256-CBC
	 * and "|v2"; before, AES-128-CTR with a fixed vector. The key is the text itself.
	 *
	 * @param string $value Kept value.
	 * @param string $key   Key.
	 * @return string '' when it cannot be read.
	 */
	public static function decrypt( $value, $key ) {
		$value = (string) $value;
		if ( '|v2' === substr( $value, -3 ) ) {
			$parts = explode( '|', $value );
			$plain = 3 === count( $parts ) ? openssl_decrypt( (string) base64_decode( $parts[1] ), 'aes-256-cbc', (string) $key, OPENSSL_RAW_DATA, (string) base64_decode( $parts[0] ) ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- How it keeps it.
		} else {
			$plain = openssl_decrypt( (string) base64_decode( $value ), 'aes-128-ctr', (string) $key, OPENSSL_RAW_DATA, '1234567891011121' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- How it kept it before.
		}
		return false === $plain ? '' : trim( $plain );
	}

	/**
	 * Its job of the website: the default one, or the first one switched on.
	 *
	 * @return array
	 */
	private static function job() {
		$best = array();
		foreach ( self::collection( 'jobs' ) as $job ) {
			if ( 1 !== (int) ( isset( $job['type'] ) ? $job['type'] : 0 ) || ! empty( $job['hidden'] ) ) {
				continue;
			}
			if ( ! empty( $job['default'] ) && ! empty( $job['enabled'] ) ) {
				return $job;
			}
			if ( ! $best || ( empty( $best['enabled'] ) && ! empty( $job['enabled'] ) ) ) {
				$best = $job;
			}
		}
		return $best;
	}

	/**
	 * Its settings of a section.
	 *
	 * @param string $name Section (notifications, general…).
	 * @return array
	 */
	private static function section( $name ) {
		foreach ( self::collection( 'settings' ) as $doc ) {
			if ( isset( $doc['_setting_id'] ) && $name === $doc['_setting_id'] ) {
				return $doc;
			}
		}
		return array();
	}

	/**
	 * Whether it was set up.
	 *
	 * @return bool
	 */
	protected static function configured() {
		return (bool) self::job() || (bool) self::collection( 'destinations' );
	}

	/**
	 * Whether it is making a backup: an item of its queue of the type backup (1) not ended (its
	 * status under 100).
	 *
	 * @return bool
	 */
	public static function busy() {
		foreach ( self::collection( 'queue' ) as $item ) {
			if ( 1 === (int) ( isset( $item['type'] ) ? $item['type'] : 0 ) && isset( $item['status'] ) && (int) $item['status'] < 100 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Its settings as settings of this plugin.
	 *
	 * @return array
	 */
	public static function settings() {
		$job = self::job();
		if ( ! $job ) {
			return array();
		}
		$s         = array();
		$schedules = self::collection( 'schedules' );
		$best      = null;
		$keep      = 0;
		foreach ( isset( $job['schedules'] ) ? (array) $job['schedules'] : array() as $item ) {
			$id    = isset( $item['_id'] ) ? (int) $item['_id'] : 0;
			$sched = isset( $schedules[ $id ] ) ? $schedules[ $id ] : null;
			$type  = $sched && isset( $sched['type'] ) ? (int) $sched['type'] : 0;
			if ( ! isset( self::TIPOS[ $type ] ) ) {
				continue; // By hand, after another job, imported.
			}
			$hours = self::TIPOS[ $type ];
			$int   = isset( $sched['intervals'] ) ? $sched['intervals'] : null;
			if ( 1 === $type ) {
				$hours = self::hours( max( 1, (int) $int ) );
			} elseif ( 2 === $type && is_array( $int ) && 1 === count( $int ) ) {
				$hours = 168; // One day of the week only.
			}
			if ( null === $best || $hours < $best['hours'] ) {
				$best = array(
					'hours' => $hours,
					'type'  => $type,
					'int'   => $int,
				);
				$keep = isset( $item['retain'] ) ? (int) $item['retain'] : 0;
			}
		}
		$contains         = isset( $job['backup_contains'] ) ? (int) $job['backup_contains'] : 3;
		$every            = null !== $best && ! empty( $job['enabled'] ) ? $best['hours'] : 0;
		$s['files_every'] = $contains & 1 ? $every : 0;
		$s['db_every']    = $contains & 2 ? $every : 0;
		if ( $every > 1 && ! empty( $job['schedule_time'] ) && preg_match( '/^(\d{1,2}):(\d{2})$/', (string) $job['schedule_time'], $t ) ) {
			$s['start_time'] = sprintf( '%02d:%02d', min( 23, (int) $t[1] ), min( 59, (int) $t[2] ) );
		}
		if ( $every && 3 === $best['type'] ) {
			$s['start_weekday'] = 0 === (int) $best['int'] ? 7 : min( 7, max( 1, (int) $best['int'] ) ); // 0 Sunday … 6 Saturday.
		} elseif ( $every && 2 === $best['type'] && is_array( $best['int'] ) && 1 === count( $best['int'] ) ) {
			$s['start_weekday'] = min( 7, max( 1, (int) reset( $best['int'] ) ) ); // 1 … 7.
		} elseif ( $every && 4 === $best['type'] && is_array( $best['int'] ) && $best['int'] ) {
			$s['start_monthday'] = min( 28, max( 1, (int) min( $best['int'] ) ) );
		}
		if ( $keep > 0 ) {
			$s['keep_last'] = min( 99, $keep );
		}
		$n = self::section( 'notifications' );
		if ( ! isset( $n['EMAILS'] ) || ! empty( $n['EMAILS'] ) ) {
			$to = self::emails( ! empty( $n['ALTERNATE_EMAIL'] ) && is_email( $n['ALTERNATE_EMAIL'] ) ? $n['ALTERNATE_EMAIL'] : get_site_option( 'admin_email' ) );
			if ( '' !== $to ) {
				$s['report_email'] = $to;
				$s['report_on']    = 'errors'; // Of its levels, the critical one is sent at once.
			}
		}
		if ( ! empty( $job['database_excludes'] ) && is_array( $job['database_excludes'] ) ) {
			$s['tables_exclude'] = implode( "\n", array_map( 'strval', $job['database_excludes'] ) );
		}
		$exclude = array();
		foreach ( isset( $job['excludes'] ) ? (array) $job['excludes'] : array() as $part ) {
			$part = trim( wp_normalize_path( (string) $part ) );
			if ( '' === $part || preg_match( '#(?:^|/)(?:jetbackup-[^/]*|plugins/backup)/?$#', $part ) ) {
				continue; // Its own folders.
			}
			if ( false === strpos( trim( $part, '/' ), '/' ) ) {
				$exclude[] = trim( $part, '/' ); // "*.log", "cache": every file or folder of that name.
				continue;
			}
			$pattern = self::content_pattern( untrailingslashit( wp_normalize_path( dirname( WP_CONTENT_DIR ) ) ) . '/' . ltrim( $part, '/' ) );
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
	 * The destinations of its job (or all of them, when it has none): its folder of this server,
	 * FTP, SFTP, S3 (and its JetStorage), Google Drive, OneDrive, Dropbox and Box (waiting for
	 * «Connect»); pCloud is not brought, and said.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		$c       = self::config();
		$job     = self::job();
		$ids     = isset( $job['destinations'] ) ? array_map( 'intval', (array) $job['destinations'] ) : array();
		$out     = array();
		foreach ( self::collection( 'destinations' ) as $id => $d ) {
			$paused = isset( $d['enabled'] ) && empty( $d['enabled'] );
			$type   = strtolower( isset( $d['type'] ) ? (string) $d['type'] : '' );
			$before = count( $out );
			// Those switched off come switched off, also when its job still names them.
			if ( $paused ? 'local' === $type : ( $ids && ! in_array( (int) $id, $ids, true ) ) ) {
				continue;
			}
			$path = isset( $d['path'] ) ? (string) $d['path'] : '/';
			$o    = json_decode( self::decrypt( isset( $d['options'] ) ? $d['options'] : '', isset( $c['ENCRYPTION_KEY'] ) ? $c['ENCRYPTION_KEY'] : '' ), true );
			$o    = is_array( $o ) ? $o : array();
			$v    = function ( $key, $fallback = '' ) use ( $o ) {
				return isset( $o[ $key ] ) && ! is_array( $o[ $key ] ) ? (string) $o[ $key ] : (string) $fallback;
			};
			$sub  = trim( wp_normalize_path( $path ), '/.' );
			switch ( $type ) {
				case 'local':
					if ( '' !== self::data_dir() && ! empty( $c['BACKUPS_FOLDER'] ) ) {
						$out[] = self::local( rtrim( self::data_dir() . '/' . $c['BACKUPS_FOLDER'] . '/' . $sub, '/' ) );
					}
					break;
				case 'ftp':
					$out[] = self::ftp( $v( 'server' ), (int) $v( 'port', 21 ), $v( 'username' ), $v( 'password' ), $sub, ! empty( $o['ssl'] ), ! isset( $o['passive_mode'] ) || ! empty( $o['passive_mode'] ) );
					break;
				case 'sftp':
					$out[] = self::sftp( $v( 'host' ), (int) $v( 'port', 22 ), $v( 'username' ), $v( 'password' ), $v( 'privatekey' ), $sub );
					break;
				case 's3':
				case 'jetstorage':
					if ( '' !== $v( 'quick_access_code' ) ) {
						$code = json_decode( (string) @gzdecode( (string) base64_decode( $v( 'quick_access_code' ) ) ), true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- How it keeps it; a broken one is left out.
						$o    = array_merge( $o, is_array( $code ) ? $code : array() );
					}
					$region   = $v( 'region' );
					$endpoint = 'jetstorage' === $type ? $region . '.storage.jetbackup.com' : str_replace( '{region}', $region, $v( 'endpoint' ) );
					$virtual  = false !== strpos( $endpoint, '{bucket}' );
					$endpoint = (string) preg_replace( '#^\{bucket\}\.#', '', $endpoint );
					$out[]    = self::s3( $v( 'access_key' ), $v( 'secret_key' ), $v( 'bucket' ), $sub, $region, $endpoint, ! $virtual );
					break;
				case 'googledrive':
					$out[] = self::cloud( 'gdrive', '/' . $sub );
					break;
				case 'onedrive':
					$out[] = self::cloud( 'onedrive', '/' . $sub );
					break;
				case 'dropbox':
					$out[] = self::cloud( 'dropbox', '/' . $sub );
					break;
				case 'box':
					$out[] = self::cloud( 'box', '/' . $sub );
					break;
				default:
					if ( '' !== $type ) {
						$skipped[] = $type;
					}
			}
			if ( $paused && count( $out ) > $before ) {
				$out[ $before ] = self::paused( $out[ $before ] );
			}
		}
		// Its folder of this server only when there is nothing else.
		return self::local_only_alone( array_values( array_filter( $out ) ) );
	}




}
