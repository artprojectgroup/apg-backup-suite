<?php
/**
 * Switch from All-in-One WP Migration.
 *
 * Where everything lives: docs/importar/all-in-one-wp-migration.md.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * The free plugin has no schedule and no destination but its folder (wp-content/ai1wm-backups,
 * or the one of the option ai1wm_backups_path): its schedules and its clouds are paid
 * extensions. Its backups are one .wpress each, named after the website and the date
 * (example-com-20261205-013000-abcdefghijkl.wpress, local time): package.json with the website,
 * database.sql with SERVMASK_PREFIX_ for the prefix, and wp-content.
 */
final class APG_Backup_Relevo_Ai1wm extends APG_Backup_Relevo_Origen {

	/**
	 * Main file.
	 */
	const FILE = 'all-in-one-wp-migration/all-in-one-wp-migration.php';

	/**
	 * Its scheduled tasks.
	 */
	const CRON = array( 'ai1wm_storage_cleanup', 'ai1wm_cleanup_cron' );

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'All-in-One WP Migration';
	}

	/**
	 * Folder of its backups.
	 *
	 * @return string
	 */
	private static function folder() {
		$path = (string) self::main_option( 'ai1wm_backups_path', '' );
		if ( '' === $path || ! is_dir( dirname( $path ) ) ) {
			$path = WP_CONTENT_DIR . '/ai1wm-backups';
		}
		return untrailingslashit( wp_normalize_path( $path ) );
	}

	/**
	 * Whether it has a folder of backups.
	 *
	 * @return bool
	 */
	protected static function configured() {
		return is_dir( self::folder() );
	}

	/**
	 * Whether it is making a backup or a restore: a working folder of its own, changed in the last
	 * minutes (it deletes them when it ends).
	 *
	 * @return bool
	 */
	public static function busy() {
		$storage = WP_PLUGIN_DIR . '/' . dirname( self::FILE ) . '/storage';
		foreach ( (array) glob( $storage . '/*', GLOB_ONLYDIR ) as $dir ) {
			if ( time() - (int) filemtime( $dir ) < 10 * MINUTE_IN_SECONDS ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * No setting to bring: the free plugin makes backups only by hand.
	 *
	 * @return array
	 */
	public static function settings() {
		return array();
	}

	/**
	 * Its folder, the only destination of the free plugin.
	 *
	 * @param array $skipped Destinations not brought (none).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		return array( self::local( self::folder() ) );
	}



}
