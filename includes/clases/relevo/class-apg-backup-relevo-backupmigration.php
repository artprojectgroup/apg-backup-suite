<?php
/**
 * Switch from Backup Migration (BackupBliss).
 *
 * Where everything lives: docs/importar/backup-migration.md.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Its settings are the option bmi_settings (a serialized array of keys such as "CRON:TYPE"; a
 * JSON string in some versions; before them, the file wp-content/backup-migration-config.php):
 * one schedule, how many backups it keeps, what goes in, the names, paths and tables left out,
 * its folder (STORAGE::LOCAL::PATH, the backups in its subfolder backups) and its FTP, whose
 * access is in the options bmi_pro_ftp_*. Its backups are one ZIP each (a tar with Pro), named
 * by its template BACKUP:NAME (BM_%Y-%m-%d_%H_%i_%s_%hash, the date in UTC), with the files
 * under wordpress/, the dump as one file per table in db_tables/ (each table with the time of
 * the backup before its name) or as bmi_database_backup.sql, and bmi_backup_manifest.json.
 */
final class APG_Backup_Relevo_Backupmigration extends APG_Backup_Relevo_Origen {

	/**
	 * Main file.
	 */
	const FILE = 'backup-backup/backup-backup.php';

	/**
	 * Its paid add-on, which needs it.
	 */
	const OTROS = array( 'backup-backup-pro/backup-backup-pro.php' );

	/**
	 * Its scheduled tasks of WP-Cron.
	 */
	const CRON = array( 'bmi_do_backup_right_now', 'bmi_handle_cron_check', 'bmi_watchdog_cron', 'bmip_keepalive_cron' );

	/**
	 * Its exclusions of names by default (includes/htaccess/default.json): text, where (1 any
	 * part, 2 start, 3 end) and of what (1 files, 2 folders).
	 */
	const POR_DEFECTO = array( 'wp-clone|1|1', 'wp-clone|1|2', 'backwpup|1|2', '.git|2|2', '.cpmh3129|2|2', 'error_log|2|2', 'node_modules|2|2', 'mysql.sql|3|1', 'debug.log|3|1', '.part|3|1', '.tmp|3|1', '.zip|3|1', '.tr|3|1', '.gz|3|1', '.sgbp|3|1', '.wpress|3|1' );

	/**
	 * Its template of names by default.
	 */
	const NOMBRE = 'BM_%Y-%m-%d_%H_%i_%s_%hash';

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'Backup Migration';
	}

	/**
	 * Its settings, as it keeps them (BMI_Config_V2): the option, or the file of its old versions.
	 *
	 * @return array
	 */
	private static function raw() {
		$s = self::main_option( 'bmi_settings', array() );
		if ( is_string( $s ) && '' !== $s ) {
			$s = json_decode( $s, true );
		}
		if ( ! is_array( $s ) || ! $s ) {
			$file = WP_CONTENT_DIR . '/backup-migration-config.php';
			$text = is_file( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Its old file of settings, read as it reads it.
			if ( 0 === strpos( $text, '<?php //' ) ) {
				$text = substr( $text, 8 );
			}
			$s = json_decode( $text, true );
		}
		return is_array( $s ) ? $s : array();
	}

	/**
	 * A value of its settings that it keeps as true or 'true'.
	 *
	 * @param array  $s   Settings.
	 * @param string $key Key.
	 * @param bool   $def When it is not there.
	 * @return bool
	 */
	private static function on( array $s, $key, $def ) {
		if ( ! array_key_exists( $key, $s ) ) {
			return $def;
		}
		return true === $s[ $key ] || 'true' === $s[ $key ] || 1 === $s[ $key ] || '1' === $s[ $key ];
	}

	/**
	 * Its folder of backups: STORAGE::LOCAL::PATH (by default wp-content/backup-migration-{10
	 * characters}, written into its settings at its first use) and its subfolder backups.
	 *
	 * @return string
	 */
	private static function folder() {
		$s    = self::raw();
		$path = isset( $s['STORAGE::LOCAL::PATH'] ) ? trim( (string) $s['STORAGE::LOCAL::PATH'] ) : '';
		if ( '' === $path || 'default' === $path ) {
			$good = self::main_option( 'bmi_settings_last_known_good', array() );
			$path = is_array( $good ) && isset( $good['STORAGE::LOCAL::PATH'] ) && 'default' !== $good['STORAGE::LOCAL::PATH'] ? trim( (string) $good['STORAGE::LOCAL::PATH'] ) : '';
		}
		if ( '' === $path ) {
			$found = glob( WP_CONTENT_DIR . '/backup-migration-*', GLOB_ONLYDIR );
			$path  = $found ? (string) $found[0] : '';
		}
		return '' === $path ? '' : untrailingslashit( wp_normalize_path( $path ) ) . '/backups';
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
	 * Whether it is making a backup: its mark .running in its folder, of the last hour.
	 *
	 * @return bool
	 */
	public static function busy() {
		$mark = self::folder() . '/.running';
		return '/.running' !== $mark && is_file( $mark ) && time() - (int) filemtime( $mark ) < HOUR_IN_SECONDS;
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
		if ( self::on( $o, 'CRON:ENABLED', false ) ) {
			$type  = isset( $o['CRON:TYPE'] ) ? (string) $o['CRON:TYPE'] : 'week';
			$hours = array(
				'day'   => 24,
				'week'  => 168,
				'month' => 720,
			);
			$every = self::hours( isset( $hours[ $type ] ) ? $hours[ $type ] : 0 );
			$h     = isset( $o['CRON:HOUR'] ) ? (int) $o['CRON:HOUR'] : 8;
			$m     = isset( $o['CRON:MINUTE'] ) ? (int) $o['CRON:MINUTE'] : 0;
			// What goes in: without files or without the database, that part only by hand.
			$s['files_every'] = self::on( $o, 'BACKUP:FILES', true ) ? $every : 0;
			$s['db_every']    = self::on( $o, 'BACKUP:DATABASE', true ) ? $every : 0;
			$s['start_time']  = sprintf( '%02d:%02d', min( 23, max( 0, $h ) ), min( 59, max( 0, $m ) ) );
			if ( 'week' === $type && isset( $o['CRON:WEEK'] ) ) {
				$s['start_weekday'] = min( 7, max( 1, (int) $o['CRON:WEEK'] ) ); // 1 Monday … 7 Sunday, as here.
			} elseif ( 'month' === $type && isset( $o['CRON:DAY'] ) ) {
				$s['start_monthday'] = min( 28, max( 1, (int) $o['CRON:DAY'] ) );
			}
			if ( ! empty( $o['CRON:KEEP'] ) ) {
				$s['keep_last'] = min( 99, absint( $o['CRON:KEEP'] ) );
			}
		} else {
			$s['files_every'] = 0;
			$s['db_every']    = 0;
		}
		$s['include_plugins'] = self::on( $o, 'BACKUP:FILES::PLUGINS', true );
		$s['include_themes']  = self::on( $o, 'BACKUP:FILES::THEMES', true );
		$s['include_uploads'] = self::on( $o, 'BACKUP:FILES::UPLOADS', true );
		$s['include_others']  = self::on( $o, 'BACKUP:FILES::OTHERS', true );
		$s['include_core']    = self::on( $o, 'BACKUP:FILES::WP', false );
		if ( self::on( $o, 'OTHER:EMAIL:NOTIS', true ) ) {
			$to = self::emails( ! empty( $o['OTHER:EMAIL'] ) ? $o['OTHER:EMAIL'] : get_bloginfo( 'admin_email' ) );
			if ( '' !== $to ) {
				$s['report_email'] = $to;
				$s['report_on']    = 'errors'; // It writes when a scheduled backup fails.
			}
		}
		if ( self::on( $o, 'BACKUP:DATABASE:EXCLUDE', false ) && ! empty( $o['BACKUP:DATABASE:EXCLUDE:LIST'] ) && is_array( $o['BACKUP:DATABASE:EXCLUDE:LIST'] ) ) {
			$s['tables_exclude'] = implode( "\n", array_map( 'strval', $o['BACKUP:DATABASE:EXCLUDE:LIST'] ) );
		}
		$exclude = self::names( $o );
		foreach ( array( 'FPATHS', 'DPATHS' ) as $kind ) {
			if ( ! self::on( $o, 'BACKUP:FILES::FILTER:' . $kind, false ) || empty( $o[ 'BACKUP:FILES::FILTER:' . $kind . ':IN' ] ) || ! is_array( $o[ 'BACKUP:FILES::FILTER:' . $kind . ':IN' ] ) ) {
				continue;
			}
			foreach ( $o[ 'BACKUP:FILES::FILTER:' . $kind . ':IN' ] as $path ) {
				$path    = str_replace( '***ABSPATH***', untrailingslashit( ABSPATH ), (string) $path );
				$pattern = self::content_pattern( wp_normalize_path( $path ) );
				if ( null !== $pattern ) {
					$exclude[] = $pattern;
				}
			}
		}
		if ( $exclude ) {
			$s['exclude'] = self::exclude( $exclude );
		}
		return $s;
	}

	/**
	 * Its exclusions of names that are not those of the factory, as patterns of names: any part
	 * "*text*", start "text*", end "*text" (of a file or of a folder: here a name is either).
	 *
	 * @param array $o Its settings.
	 * @return string[]
	 */
	private static function names( array $o ) {
		$out = array();
		if ( ! self::on( $o, 'BACKUP:FILES::FILTER:NAMES', true ) || empty( $o['BACKUP:FILES::FILTER:NAMES:IN'] ) || ! is_array( $o['BACKUP:FILES::FILTER:NAMES:IN'] ) ) {
			return $out;
		}
		foreach ( $o['BACKUP:FILES::FILTER:NAMES:IN'] as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['txt'] ) || '' === trim( (string) $row['txt'] ) ) {
				continue;
			}
			$txt = trim( (string) $row['txt'] );
			$pos = isset( $row['pos'] ) ? (string) $row['pos'] : '1';
			$whr = isset( $row['whr'] ) ? (string) $row['whr'] : '1';
			if ( in_array( $txt . '|' . $pos . '|' . $whr, self::POR_DEFECTO, true ) || false !== strpos( $txt, '/' ) ) {
				continue;
			}
			$quoted = addcslashes( $txt, '*?[]\\' );
			$out[]  = '2' === $pos ? $quoted . '*' : ( '3' === $pos ? '*' . $quoted : '*' . $quoted . '*' );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Its folder, and its FTP when it is switched on (passive, without TLS, as it connects). Its
	 * other storages (Google Drive, Dropbox, OneDrive, pCloud, BackupBliss and those of Pro) are
	 * not brought, and said.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		$o       = self::raw();
		$out     = array();
		if ( '' !== self::folder() ) {
			$out[] = self::local( self::folder() );
		}
		if ( self::on( $o, 'STORAGE::EXTERNAL::FTP', false ) ) {
			$host = (string) self::main_option( 'bmi_pro_ftp_host', '' );
			$port = (int) self::main_option( 'bmi_pro_ftp_port', 21 );
			$dir  = (string) self::main_option( 'bmi_pro_ftp_backup_dir', '' );
			if ( '' !== trim( $host ) ) {
				$out[] = self::ftp( trim( $host ), $port ? $port : 21, (string) self::main_option( 'bmi_pro_ftp_username', '' ), (string) self::main_option( 'bmi_pro_ftp_password', '' ), $dir, false, true );
			}
		}
		foreach ( array( 'GDRIVE', 'ONEDRIVE', 'DROPBOX', 'PCLOUD', 'AWS', 'WASABI', 'SFTP', 'BACKUPBLISS' ) as $name ) {
			if ( self::on( $o, 'STORAGE::EXTERNAL::' . $name, false ) ) {
				$skipped[] = strtolower( $name );
			}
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
