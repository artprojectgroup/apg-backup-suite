<?php
/**
 * Switch from WP Time Capsule (its mirror of the website in its cloud).
 *
 * Where everything lives: docs/importar/wp-time-capsule.md.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * It keeps no archives: it uploads the files of the website one by one to its cloud, under
 * wp-time-capsule/{its site}/ as they are in the folder of WordPress, and its dump beside them,
 * in wp-content/uploads/tCapsule/backups/{database}-backup.sql (in gzip, and encrypted as
 * UpdraftPlus does when that is on). Its versions before the last one live in the versions of the
 * cloud, which only its own service reads: the mirror as it is now is converted, as one backup.
 * Its settings, in its own table {prefix}wptc_options.
 */
final class APG_Backup_Relevo_Wptc extends APG_Backup_Relevo_Origen {

	/**
	 * Main file.
	 */
	const FILE = 'wp-time-capsule/wp-time-capsule.php';

	/**
	 * Its folder in the clouds.
	 */
	const CARPETA = 'wp-time-capsule';

	/**
	 * Its dump, in the mirror (its folder of work, uploads/tCapsule, as it uploads it: without its
	 * secret, maybe in gzip and encrypted).
	 */
	const VOLCADO = '#^((?:.*/)?)[^/]+/uploads/tCapsule/backups/[^/]+-backup\.sql(?:\.gz)?(?:\.crypt)?$#';

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'WP Time Capsule';
	}

	/**
	 * A setting of its own table ('' when it is not there).
	 *
	 * @param string $name Setting.
	 * @return string
	 */
	private static function opt( $name ) {
		global $wpdb;
		$table = $wpdb->base_prefix . 'wptc_options';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The table of another plugin, read once.
			return '';
		}
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT value FROM `{$table}` WHERE name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Its table, of the prefix of this website.
	}

	/**
	 * Whether it was set up: a cloud chosen.
	 *
	 * @return bool
	 */
	protected static function configured() {
		return '' !== self::opt( 'default_repo' );
	}

	/**
	 * Whether it is backing up or restoring.
	 *
	 * @return bool
	 */
	public static function busy() {
		return in_array( self::opt( 'in_progress' ), array( '1', 'true' ), true ) || in_array( self::opt( 'in_progress_restore' ), array( '1', 'true' ), true );
	}

	/**
	 * Settings of this plugin from its own: its frequency (daily, or the ones of its plans), its
	 * time and the extensions it leaves out.
	 *
	 * @return array
	 */
	public static function settings() {
		$known = array(
			'every_1_hour'   => 1,
			'every_6_hours'  => 6,
			'every_12_hours' => 12,
			'daily'          => 24,
		);
		$slot  = self::opt( 'backup_slot' );
		$hours = self::hours( isset( $known[ $slot ] ) ? $known[ $slot ] : 24 );
		$out   = array(
			'files_every' => $hours,
			'db_every'    => $hours,
		);
		$time  = self::opt( 'schedule_time_str' );
		if ( $hours >= 24 && '' !== $time && false !== strtotime( $time ) ) {
			$out['start_time'] = gmdate( 'H:i', (int) strtotime( '1970-01-01 ' . $time . ' UTC' ) );
		}
		$exts = array();
		foreach ( preg_split( '/[\s,]+/', self::opt( 'user_excluded_extenstions' ) ) as $ext ) {
			$ext = ltrim( strtolower( (string) $ext ), '*.' );
			if ( preg_match( '/^[a-z0-9]+$/', $ext ) ) {
				$exts[] = '*.' . $ext;
			}
		}
		if ( $exts ) {
			$out['exclude'] = self::exclude( $exts );
		}
		return $out;
	}

	/**
	 * Its cloud: Amazon S3, Wasabi and Backblaze with its keys; Dropbox and Google Drive waiting
	 * for «Connect». Its folder, wp-time-capsule/{its site}.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		$folder  = self::CARPETA . '/' . trim( self::opt( 'dropbox_location' ), '/' );
		$item    = null;
		switch ( self::opt( 'default_repo' ) ) {
			case 's3':
				$item = self::s3( self::opt( 'as3_access_key' ), self::opt( 'as3_secure_key' ), self::opt( 'as3_bucket_name' ), $folder, self::opt( 'as3_bucket_region' ) );
				break;
			case 'wasabi':
				$region = self::opt( 'wasabi_bucket_region' );
				$item   = self::s3( self::opt( 'wasabi_access_key' ), self::opt( 'wasabi_secure_key' ), self::opt( 'wasabi_bucket_name' ), $folder, $region, 's3.' . ( '' !== $region ? $region . '.' : '' ) . 'wasabisys.com' );
				break;
			case 'backblaze':
				$region = self::opt( 'backblaze_bucket_region' );
				$item   = self::s3( self::opt( 'backblaze_access_key' ), self::opt( 'backblaze_secure_key' ), self::opt( 'backblaze_bucket_name' ), $folder, $region, 's3.' . $region . '.backblazeb2.com' );
				break;
			case 'dropbox':
				$item = self::cloud( 'dropbox', $folder );
				break;
			case 'g_drive':
				$item = self::cloud( 'gdrive', $folder );
				break;
		}
		return $item ? array( $item ) : array();
	}




}
