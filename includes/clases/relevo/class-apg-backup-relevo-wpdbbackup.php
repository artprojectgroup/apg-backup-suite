<?php
/**
 * Switch from WP Database Backup (its zips).
 *
 * Where everything lives: docs/importar/wp-database-backup.md.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Its settings are options of its own (wp_db_backup_options with its automatic backups, how many
 * it keeps, the tables and folders it leaves out, its destinations). Its backups, zips in
 * uploads/db-backup: {site}_{Y_m_d}_{time}_{9 hexadecimal}_wpdb.zip (the database alone) or
 * _wpall.zip (files, database or both), with its dump {name}.sql at the root of the zip and the
 * files as they are in the folder of the website.
 */
final class APG_Backup_Relevo_Wpdbbackup extends APG_Backup_Relevo_Origen {

	/**
	 * Main file.
	 */
	const FILE = 'wp-database-backup/wp-database-backup.php';

	/**
	 * Its scheduled tasks: the database alone, the full backup, and the steps of the full backup.
	 */
	const CRON = array( 'wpdbbkp_db_backup_event', 'wpdbkup_event_fullbackup', 'wpdbbkp_backup_files_cron' );

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'WP Database Backup';
	}

	/**
	 * Its folder of backups: uploads/db-backup, or the name set in its option.
	 *
	 * @return string
	 */
	private static function store() {
		$name = get_option( 'wp_db_backup_backups_dir' );
		$name = is_string( $name ) && '' !== trim( $name, '/ ' ) ? trim( $name, '/ ' ) : 'db-backup';
		$up   = wp_upload_dir( null, false );
		return untrailingslashit( wp_normalize_path( $up['basedir'] ) ) . '/' . $name;
	}

	/**
	 * Whether it was set up: its settings, or its list of backups.
	 *
	 * @return bool
	 */
	protected static function configured() {
		return false !== get_option( 'wp_db_backup_options', false ) || false !== get_option( 'wp_db_backup_backups', false );
	}

	/**
	 * Whether it is backing up: its full backup marked active, or its lock of ten minutes.
	 *
	 * @return bool
	 */
	public static function busy() {
		return 'active' === get_option( 'wpdbbkp_backupcron_status' ) || 'active' === get_transient( 'wpdbbkp_backup_status' );
	}

	/**
	 * Settings of this plugin from its own: its automatic backup (what it saves, how often and at
	 * what time), how many it keeps, the tables and folders it leaves out, its e-mail.
	 *
	 * @return array
	 */
	public static function settings() {
		$o     = get_option( 'wp_db_backup_options' );
		$o     = is_array( $o ) ? $o : array();
		$known = array(
			'hourly'     => 1,
			'twicedaily' => 12,
			'daily'      => 24,
			'weekly'     => 168,
			'monthly'    => 720,
		);
		$every = ! empty( $o['enable_autobackups'] ) && isset( $o['autobackup_frequency'], $known[ $o['autobackup_frequency'] ] ) ? $known[ $o['autobackup_frequency'] ] : 0;
		$type  = isset( $o['autobackup_type'] ) ? (string) $o['autobackup_type'] : '';
		$out   = array(
			'files_every' => in_array( $type, array( 'full', 'files' ), true ) ? self::hours( $every ) : 0,
			'db_every'    => in_array( $type, array( 'full', 'db' ), true ) ? self::hours( $every ) : 0,
		);
		if ( $out['files_every'] || $out['db_every'] ) {
			if ( $every >= 24 ) {
				// Its database alone at 23:59; the full one at its time, or at 22:59.
				$time              = isset( $o['autobackup_full_time'] ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $o['autobackup_full_time'] ) ? (string) $o['autobackup_full_time'] : '22:59';
				$out['start_time'] = 'db' === $type ? '23:59' : $time;
			}
			if ( 168 === $every ) {
				$out['start_weekday'] = 0; // Its weekly one starts on Sunday.
			} elseif ( 720 === $every ) {
				$out['start_monthday'] = 1;
			}
		}
		$keep = (int) get_option( 'wp_local_db_backup_count' );
		if ( $keep > 0 ) {
			$out['keep_last'] = $keep;
		}
		$tables = get_option( 'wp_db_exclude_table' );
		if ( is_array( $tables ) && $tables ) {
			$out['tables_exclude'] = implode( "\n", array_map( 'strval', $tables ) );
		}
		$skip = array();
		$own  = basename( self::store() );
		foreach ( explode( '|', (string) get_option( 'wp_db_backup_exclude_dir', '' ) ) as $rule ) {
			$rule = trim( str_replace( '\\', '/', $rule ), '/ ' );
			if ( '' === $rule || $rule === $own || 'backwpup' === $rule ) {
				continue; // Its own folder, and the one it adds itself.
			}
			$pattern = self::content_pattern( $rule );
			if ( null !== $pattern ) {
				$skip[] = $pattern;
			} elseif ( false === strpos( $rule, '/' ) ) {
				$skip[] = $rule; // A name anywhere (.git).
			}
		}
		if ( $skip ) {
			$out['exclude'] = self::exclude( $skip );
		}
		if ( 1 === (int) get_option( 'wp_db_backup_destination_Email' ) ) {
			$mail = self::emails( (string) get_option( 'wp_db_backup_email_id', '' ) );
			if ( '' !== $mail ) {
				$out['report_email'] = $mail;
				$out['report_on']    = 'always';
			}
		}
		return $out;
	}

	/**
	 * Its destinations: its folder; the other folder it copies to; FTP, SFTP, Amazon S3, S3
	 * compatible; Dropbox and Google Drive waiting for «Connect». Backblaze (its own API, with the
	 * id of the bucket and not its name) and its own cloud are not brought.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		$out     = array( self::local( self::store() ) );
		$path    = (string) get_option( 'wp_db_local_backup_path', '' );
		if ( 1 === (int) get_option( 'wp_db_local_backup' ) && '' !== trim( $path ) ) {
			$out[] = self::local( wp_normalize_path( $path ) );
		}
		if ( 1 === (int) get_option( 'wp_db_backup_destination_FTP' ) ) {
			$out[] = self::ftp( get_option( 'backupbreeze_ftp_host' ), (int) get_option( 'backupbreeze_ftp_port' ), get_option( 'backupbreeze_ftp_user' ), get_option( 'backupbreeze_ftp_pass' ), (string) get_option( 'backupbreeze_ftp_subdir', '' ), false );
		}
		$sftp = get_option( 'wp_db_backup_sftp_details' );
		if ( 1 === (int) get_option( 'wp_db_backup_destination_SFTP' ) && is_array( $sftp ) ) {
			$key   = isset( $sftp['auth_type'], $sftp['sftp_key'] ) && 'key' === $sftp['auth_type'] ? (string) base64_decode( (string) $sftp['sftp_key'] ) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Its private key, kept so by it.
			$out[] = self::sftp( isset( $sftp['host'] ) ? $sftp['host'] : '', isset( $sftp['port'] ) ? (int) $sftp['port'] : 0, isset( $sftp['username'] ) ? $sftp['username'] : '', '' === $key && isset( $sftp['password'] ) ? $sftp['password'] : '', $key, isset( $sftp['directory'] ) ? (string) $sftp['directory'] : '' );
		}
		if ( 1 === (int) get_option( 'wp_db_backup_destination_s3' ) ) {
			$out[] = self::s3( get_option( 'wpdb_dest_amazon_s3_bucket_key' ), get_option( 'wpdb_dest_amazon_s3_bucket_secret' ), get_option( 'wpdb_dest_amazon_s3_bucket' ), '' );
		}
		if ( 1 === (int) get_option( 'wp_db_backup_destination_generics3' ) ) {
			$out[] = self::s3( get_option( 'wpdb_dest_generics3_bucket_key' ), get_option( 'wpdb_dest_generics3_bucket_secret' ), get_option( 'wpdb_dest_generics3_bucket' ), '', '', (string) get_option( 'wpdb_dest_generics3_endpoint', '' ) );
		}
		if ( get_option( 'wpdb_dropboxtoken' ) ) {
			$out[] = self::cloud( 'dropbox', (string) get_option( 'wpdb_dropbbox_dir', '' ) );
		}
		if ( get_option( 'wpdb_google_drive_token' ) ) {
			$out[] = self::cloud( 'gdrive', '' );
		}
		if ( 1 === (int) get_option( 'wp_db_backup_destination_bb' ) ) {
			$skipped[] = 'Backblaze';
		}
		if ( 1 === (int) get_option( 'wp_db_backup_destination_cd' ) ) {
			$skipped[] = 'CloudDrive';
		}
		return array_values( array_filter( $out ) );
	}




}
