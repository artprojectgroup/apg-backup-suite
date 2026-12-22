<?php
/**
 * Switch from Prime Mover (its .wprime packages).
 *
 * Where everything lives: docs/importar/prime-mover.md.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Its packages are tar files (its own copy of splitbrain/php-archive) in
 * uploads/prime-mover-export-files/{blog}/; everything inside one folder of its own, other in each
 * package: its dump {blog}.sql (mysqldump-php), footprint.json (its prefix, its address and its
 * folder), plugins/, themes/, languages/ and {blog}/ (its uploads). Its automatic backups, its
 * Dropbox and its Google Drive are of its Pro, in no corpus: only by hand.
 */
final class APG_Backup_Relevo_Primemover extends APG_Backup_Relevo_Origen {

	/**
	 * Main file.
	 */
	const FILE = 'prime-mover/prime-mover.php';

	/**
	 * Its Pro.
	 */
	const OTROS = array( 'prime-mover-pro/prime-mover.php' );

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'Prime Mover';
	}

	/**
	 * Its folder of packages.
	 *
	 * @return string
	 */
	private static function store() {
		$up = wp_upload_dir( null, false );
		return wp_normalize_path( untrailingslashit( (string) $up['basedir'] ) . '/prime-mover-export-files' );
	}

	/**
	 * Whether it was set up: its settings, or a package of its.
	 *
	 * @return bool
	 */
	protected static function configured() {
		return false !== get_site_option( 'prime_mover_control_panel_settings' ) || (bool) glob( self::store() . '/*/*.wprime' );
	}

	/**
	 * Whether it is moving a website: its lock of migration, younger than two hours.
	 *
	 * @return bool
	 */
	public static function busy() {
		$up   = wp_upload_dir( null, false );
		$lock = untrailingslashit( (string) $up['basedir'] ) . '/prime-mover-lock-files/.prime_mover_doing_migration';
		clearstatcache();
		return is_file( $lock ) && (int) filemtime( $lock ) >= time() - 2 * HOUR_IN_SECONDS;
	}

	/**
	 * Settings of this plugin: it makes its packages by hand (its automatic ones are of its Pro).
	 *
	 * @return array
	 */
	public static function settings() {
		return array(
			'files_every' => 0,
			'db_every'    => 0,
		);
	}

	/**
	 * Its destination: its folder of packages.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		return array( self::local( self::store() ) );
	}



}
