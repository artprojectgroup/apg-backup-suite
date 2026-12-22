<?php
/**
 * Switch from BackWPup (free and Pro).
 *
 * Where everything lives: docs/importar/backwpup.md.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Its jobs are a network option (backwpup_jobs), each with what it backs up (DBDUMP, FILE…), a
 * cron expression, its destinations and its e-mail. Its passwords and keys are encrypted with a
 * key of the database ($BackWPup$OSSL$, AES-256-CTR). Its backups are one archive (zip, tar or
 * tar.gz) with the paths relative to the folder of WordPress and, in its root, the dump and a
 * manifest.json.
 */
final class APG_Backup_Relevo_Backwpup extends APG_Backup_Relevo_Origen {

	/**
	 * Main file.
	 */
	const FILE = 'backwpup/backwpup.php';

	/**
	 * The Pro edition.
	 */
	const OTROS = array( 'backwpup-pro/backwpup.php' );

	/**
	 * Its scheduled tasks.
	 */
	const CRON = array( 'backwpup_cron', 'backwpup_check_cleanup' );

	/**
	 * Folders it leaves out by default (not a choice of the user), by root.
	 */
	const POR_DEFECTO = array(
		'content' => array( 'cache', 'wflogs', 'logs', 'upgrade', 'w3tc', 'updraft', 'ai1wm-backups', 'snapshots', 'wp-clone', 'ithemes-security', 'backwpup-restore' ),
		'plugins' => array( 'backwpup', 'backwpup-pro' ),
		'themes'  => array(),
		'uploads' => array( 'backwpup' ),
	);

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'BackWPup';
	}

	/**
	 * Its jobs, by id.
	 *
	 * @return array
	 */
	private static function jobs() {
		$out = array();
		foreach ( (array) get_site_option( 'backwpup_jobs', array() ) as $key => $job ) {
			if ( is_array( $job ) && empty( $job['tempjob'] ) ) {
				$out[ isset( $job['jobid'] ) ? (int) $job['jobid'] : (int) $key ] = $job;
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
		return (bool) self::jobs();
	}

	/**
	 * Its hash: six hexadecimals, in the names of its backups and of its folders.
	 *
	 * @return string
	 */
	private static function hash() {
		$hash = (string) get_site_option( 'backwpup_cfg_hash', '' );
		return preg_match( '/^[0-9a-f]{6}$/', $hash ) ? $hash : '';
	}

	/**
	 * Whether it is making a backup now: its working file.
	 *
	 * @return bool
	 */
	public static function busy() {
		$hash = self::hash();
		if ( '' === $hash ) {
			return false;
		}
		$up    = wp_upload_dir( null, false );
		$files = array( trailingslashit( $up['basedir'] ) . 'backwpup/' . $hash . '/temp/backwpup-working.php' );
		if ( defined( 'WP_TEMP_DIR' ) ) {
			$files[] = trailingslashit( (string) WP_TEMP_DIR ) . 'backwpup/' . $hash . '/backwpup-working.php';
		}
		foreach ( $files as $file ) {
			if ( is_file( $file ) && filemtime( $file ) > time() - DAY_IN_SECONDS ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A value of a job, decrypted when it is a password or a key.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function decrypt( $value ) {
		$value  = (string) $value;
		$prefix = '$BackWPup$';
		if ( 0 !== strpos( $value, $prefix ) ) {
			return $value;
		}
		$rest = substr( $value, strlen( $prefix ) );
		foreach ( array( 'OSSL$', 'ENC1$' ) as $kind ) {
			if ( 0 !== strpos( $rest, $kind ) ) {
				continue;
			}
			$rest = substr( $rest, strlen( $kind ) );
			if ( 0 === strpos( $rest, '$0' ) ) {
				// Encrypted with its own constant.
				if ( ! defined( 'BACKWPUP_ENC_KEY' ) ) {
					return '';
				}
				$key  = md5( (string) constant( 'BACKWPUP_ENC_KEY' ) );
				$rest = substr( $rest, 2 );
			} else {
				$key = md5( DB_NAME . DB_USER . DB_PASSWORD );
			}
			$raw = base64_decode( $rest, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Its format.
			if ( false === $raw ) {
				return '';
			}
			if ( 'OSSL$' === $kind ) {
				if ( ! function_exists( 'openssl_decrypt' ) ) {
					return '';
				}
				$plain = openssl_decrypt( (string) substr( $raw, 16 ), 'AES-256-CTR', $key, OPENSSL_RAW_DATA, (string) substr( $raw, 0, 16 ) );
			} else {
				// Each byte minus the byte of the key before it (its own way).
				$plain = '';
				$len   = strlen( $key );
				$count = strlen( $raw );
				for ( $i = 0; $i < $count; $i++ ) {
					$plain .= chr( ord( $raw[ $i ] ) - ord( substr( $key, ( $i % $len ) - 1, 1 ) ) );
				}
			}
			return false === $plain ? '' : trim( stripslashes( (string) $plain ), "\0" );
		}
		return ''; // Mcrypt, gone with PHP 7.2.
	}

	/**
	 * Hours and time of a job: 0 when it only runs by hand or by a link.
	 *
	 * @param array $job Job.
	 * @return array array( hours, time or '' ).
	 */
	private static function when( array $job ) {
		if ( ! isset( $job['activetype'] ) || 'wpcron' !== $job['activetype'] ) {
			return array( 0, '' );
		}
		return self::cron( isset( $job['cron'] ) ? $job['cron'] : '0 0 1 * *' );
	}

	/**
	 * What a job backs up.
	 *
	 * @param array $job Job.
	 * @return array array( files, database ).
	 */
	private static function kinds( array $job ) {
		$types = isset( $job['type'] ) ? (array) $job['type'] : array( 'DBDUMP', 'FILE', 'WPPLUGIN' );
		return array( in_array( 'FILE', $types, true ), in_array( 'DBDUMP', $types, true ) );
	}

	/**
	 * The job that sets the settings: the most frequent scheduled one with files, or else the
	 * most frequent scheduled one, or else the first.
	 *
	 * @return array|null
	 */
	private static function main_job() {
		$best  = null;
		$score = 0;
		foreach ( self::jobs() as $job ) {
			list( $hours ) = self::when( $job );
			list( $files ) = self::kinds( $job );
			$s             = $hours ? ( $files ? $hours : 100000 + $hours ) : 1000000;
			if ( null === $best || $s < $score ) {
				$best  = $job;
				$score = $s;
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
		$s     = array();
		$files = 0;
		$db    = 0;
		foreach ( self::jobs() as $one ) {
			list( $hours )         = self::when( $one );
			list( $has_f, $has_d ) = self::kinds( $one );
			if ( $hours && $has_f && ( ! $files || $hours < $files ) ) {
				$files = $hours;
			}
			if ( $hours && $has_d && ( ! $db || $hours < $db ) ) {
				$db = $hours;
			}
		}
		$s['files_every'] = self::hours( $files );
		$s['db_every']    = self::hours( $db );
		list( , $time )   = self::when( $job );
		if ( '' !== $time ) {
			$s['start_time'] = $time;
		}
		foreach ( array( 'plugins', 'themes', 'uploads' ) as $part ) {
			if ( isset( $job[ 'backup' . $part ] ) ) {
				$s[ 'include_' . $part ] = (bool) $job[ 'backup' . $part ];
			}
		}
		$exclude = array();
		foreach ( preg_split( '/[\r\n,]+/', isset( $job['fileexclude'] ) ? (string) $job['fileexclude'] : '' ) as $part ) {
			$part = trim( $part );
			if ( preg_match( '/^\.[A-Za-z0-9]+$/', $part ) ) {
				$exclude[] = '*' . $part; // ".log": every file that ends so.
			} elseif ( '' !== trim( $part, '/' ) && false === strpos( trim( $part, '/' ), '/' ) ) {
				$exclude[] = trim( $part, '/' ); // "/logs/": every folder of that name.
			}
		}
		$up    = wp_upload_dir( null, false );
		$roots = array(
			'content' => WP_CONTENT_DIR,
			'plugins' => WP_PLUGIN_DIR,
			'themes'  => get_theme_root(),
			'uploads' => $up['basedir'],
		);
		foreach ( $roots as $root => $dir ) {
			$key = 'content' === $root ? 'backupcontentexcludedirs' : 'backup' . $root . 'excludedirs';
			foreach ( isset( $job[ $key ] ) ? (array) $job[ $key ] : array() as $folder ) {
				$folder = trim( (string) $folder, '/' );
				if ( '' === $folder || in_array( $folder, self::POR_DEFECTO[ $root ], true ) ) {
					continue;
				}
				$pattern = self::content_pattern( trailingslashit( $dir ) . $folder );
				if ( null !== $pattern ) {
					$exclude[] = $pattern;
				}
			}
		}
		if ( $exclude ) {
			$s['exclude'] = self::exclude( $exclude );
		}
		$dests = isset( $job['destinations'] ) ? (array) $job['destinations'] : array( 'FOLDER' );
		$keys  = array(
			'FOLDER'  => 'maxbackups',
			'FTP'     => 'ftpmaxbackups',
			'S3'      => 's3maxbackups',
			'DROPBOX' => 'dropboxmaxbackups',
		);
		foreach ( $dests as $dest ) {
			if ( isset( $keys[ $dest ], $job[ $keys[ $dest ] ] ) && absint( $job[ $keys[ $dest ] ] ) ) {
				$s['keep_last'] = absint( $job[ $keys[ $dest ] ] );
				break;
			}
		}
		$to = self::emails( isset( $job['mailaddresslog'] ) ? $job['mailaddresslog'] : '' );
		if ( '' !== $to ) {
			$s['report_email'] = $to;
			$s['report_on']    = ! isset( $job['mailerroronly'] ) || ! empty( $job['mailerroronly'] ) ? 'errors' : 'always';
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
		$v   = function ( $key, $default = '' ) use ( $job ) {
			return isset( $job[ $key ] ) && ! is_array( $job[ $key ] ) ? trim( (string) $job[ $key ] ) : $default;
		};
		$out = array();
		foreach ( isset( $job['destinations'] ) ? (array) $job['destinations'] : array( 'FOLDER' ) as $type ) {
			$item = null;
			switch ( (string) $type ) {
				case 'FOLDER':
					$item = self::local( self::folder( $v( 'backupdir' ) ) );
					break;
				case 'FTP':
					if ( '1' === $v( 'ftpssh' ) ) {
						$item = self::sftp( $v( 'ftphost' ), (int) $v( 'ftphostport', '22' ), $v( 'ftpuser' ), self::decrypt( $v( 'ftppass' ) ), self::decrypt( $v( 'ftpsshprivkey' ) ), $v( 'ftpdir' ) );
					} else {
						$item = self::ftp( $v( 'ftphost' ), (int) $v( 'ftphostport', '21' ), $v( 'ftpuser' ), self::decrypt( $v( 'ftppass' ) ), $v( 'ftpdir' ), '1' === $v( 'ftpssl' ), '0' !== $v( 'ftppasv', '1' ) );
					}
					break;
				case 'S3':
					$item = self::s3( $v( 's3accesskey' ), self::decrypt( $v( 's3secretkey' ) ), $v( 's3bucket' ), $v( 's3dir' ), $v( 's3region' ), $v( 's3base_url' ), '1' === $v( 's3base_pathstylebucket' ) );
					break;
				case 'DROPBOX':
					$item = self::cloud( 'dropbox', $v( 'dropboxdir' ) );
					break;
				case 'GDRIVE':
					$item = self::cloud( 'gdrive', $v( 'gdrivedir' ) );
					break;
				case 'ONEDRIVE':
					$item = self::cloud( 'onedrive', $v( 'onedrivedir' ) );
					break;
			}
			if ( null === $item ) {
				if ( 'EMAIL' !== $type ) {
					$skipped[] = (string) $type;
				}
				continue;
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Its local folder: relative to wp-content, or its default one.
	 *
	 * @param string $dir Folder set.
	 * @return string
	 */
	private static function folder( $dir ) {
		$dir = str_replace( '\\', '/', (string) $dir );
		if ( '' === $dir ) {
			$up = wp_upload_dir( null, false );
			return trailingslashit( $up['basedir'] ) . 'backwpup/' . self::hash() . '/backups';
		}
		if ( '/' !== $dir[0] && ! preg_match( '#^[A-Za-z]+:/#', $dir ) ) {
			$dir = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) . $dir;
		}
		return untrailingslashit( $dir );
	}


}
