<?php
/**
 * Writing files of the website: the one door every restore goes through.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every file of the website that a job writes (restore, import of a ZIP, restore of
 * UpdraftPlus, migration from another website, staging and its push, "Previous version") asks
 * here first: allowed() applies the filter apg_backup_restaurar_fichero, put() puts a working
 * file in place only when it is allowed, and mode() applies apg_backup_restaurar_permisos before
 * a chmod. A file refused is skipped and written in the activity (refuse()); the job goes on.
 *
 * Outside a site that adds those filters nothing changes: both answer true.
 *
 * Not through here: the emergency restorer (it runs without WordPress, so it has no filters)
 * and the files the plugin writes with its own fixed content (its working folder, its
 * must-use plugin, the loader of the staging and its line of wp-config.php).
 */
final class APG_Backup_Escritura {

	/**
	 * Where a write comes from.
	 */
	const ORIGENES = array( 'restore', 'import', 'migration', 'staging', 'revert' );

	/**
	 * Files refused listed one by one in the activity in a job; the rest only count.
	 */
	const MAX_REGISTRO = 100;

	/**
	 * Path of a file of this website as the plugin names it: its root ("content" for
	 * wp-content, "abspath" for the folder of WordPress, and "plugins" or "uploads" only when
	 * they are outside wp-content), then the path inside it. A folder ends with "/". The same
	 * names as the browser of a backup and the selection "path:".
	 *
	 * @param string $abs    Absolute path.
	 * @param bool   $is_dir Whether it is a folder.
	 * @return string The path, or the absolute path normalized when it is under no root.
	 */
	public static function relative( $abs, $is_dir = false ) {
		$abs  = rtrim( wp_normalize_path( (string) $abs ), '/' );
		$best = '';
		$rel  = $abs;
		foreach ( APG_Backup_Fuentes::roots() as $name => $base ) {
			$base = rtrim( wp_normalize_path( (string) $base ), '/' );
			if ( '' !== $base && strlen( $base ) > strlen( $best ) && ( $abs === $base || 0 === strpos( $abs . '/', $base . '/' ) ) ) {
				$best = $base;
				$rel  = $name . substr( $abs, strlen( $base ) );
			}
		}
		return $rel . ( $is_dir ? '/' : '' );
	}

	/**
	 * Whether a file or folder of the website may be written (or, for a file that the backup
	 * does not have, deleted).
	 *
	 * @param string $abs    Absolute path of the target.
	 * @param string $origin One of ORIGENES.
	 * @param bool   $is_dir Whether it is a folder.
	 * @return bool
	 */
	public static function allowed( $abs, $origin, $is_dir = false ) {
		$origin = in_array( $origin, self::ORIGENES, true ) ? $origin : 'restore';
		// The key shared by the plugins of APG is never written by a job: an older backup that
		// still had it, or one of another website, would leave unreadable every secret here.
		$rel = self::relative( $abs, $is_dir );
		if ( 'content/apg-claves' === rtrim( $rel, '/' ) || 0 === strpos( $rel, 'content/apg-claves/' ) ) {
			return false;
		}
		/**
		 * Whether a job of APG Backup Suite may write a file or folder of the website: restore,
		 * import of a ZIP or of a backup of UpdraftPlus, migration from another website, staging
		 * (its copy and its push to production) and "Previous version". When it returns false
		 * the file is skipped and listed in the activity: it is not written, the file in place
		 * (if any) stays as it is and is not deleted, and the job goes on to the end. A refused
		 * piece sent by another website for a migration is answered with an error.
		 *
		 * @since 0.1.0
		 *
		 * @param bool   $allow  Whether it is written. Default true.
		 * @param string $rel    Path from its root as the plugin names it: "content/plugins/x/x.php",
		 *                       "content/uploads/2025/01/a.jpg", "abspath/index.php"; "plugins/…"
		 *                       or "uploads/…" when that folder is outside wp-content. A folder
		 *                       ends with "/".
		 * @param string $abs    Absolute path of the target.
		 * @param string $origin restore, import (a ZIP, from the computer or an address, or a
		 *                       backup of UpdraftPlus), migration (a backup of another website,
		 *                       also when it was received with a migration key), staging or
		 *                       revert ("Previous version" of a plugin or theme).
		 */
		return (bool) apply_filters( 'apg_backup_restaurar_fichero', true, self::relative( $abs, $is_dir ), wp_normalize_path( (string) $abs ), $origin );
	}

	/**
	 * Notes a file refused by the filter: one more in the stats of the job (key "refused") and,
	 * up to MAX_REGISTRO in a job, a line in the activity.
	 *
	 * @param array  $state  State of the job (stats and run), changed in place.
	 * @param string $abs    Absolute path of the target.
	 * @param string $origin One of ORIGENES.
	 * @param bool   $is_dir Whether it is a folder.
	 * @return void
	 */
	public static function refuse( array &$state, $abs, $origin, $is_dir = false ) {
		if ( ! isset( $state['stats'] ) || ! is_array( $state['stats'] ) ) {
			$state['stats'] = array();
		}
		$state['stats']['refused'] = ( isset( $state['stats']['refused'] ) ? (int) $state['stats']['refused'] : 0 ) + 1;
		$run                       = isset( $state['run'] ) ? (string) $state['run'] : '';
		if ( $state['stats']['refused'] <= self::MAX_REGISTRO ) {
			APG_Backup_Log::add(
				'warning',
				'File not written: a filter refused it',
				array(
					'path'   => self::relative( $abs, $is_dir ),
					'origin' => in_array( $origin, self::ORIGENES, true ) ? $origin : 'restore',
				),
				$run
			);
		} elseif ( self::MAX_REGISTRO + 1 === $state['stats']['refused'] ) {
			APG_Backup_Log::add( 'warning', 'More files refused by a filter are not listed', array(), $run );
		}
	}

	/**
	 * Puts a whole working file in place of a file of the website, when the filter allows it.
	 * Refused, the working file is deleted and the file in place stays.
	 *
	 * @param string $tmp    Working file.
	 * @param string $abs    Target.
	 * @param int    $size   Size it must have.
	 * @param string $origin One of ORIGENES.
	 * @return bool Whether it was put in place.
	 * @throws APG_Backup_Error When it cannot be written (APG_Backup_Restaurador::place()).
	 */
	public static function put( $tmp, $abs, $size, $origin ) {
		if ( ! self::allowed( $abs, $origin ) ) {
			if ( is_file( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return false;
		}
		APG_Backup_Restaurador::place( $tmp, $abs, (int) $size );
		return true;
	}

	/**
	 * Copies a file to the website, when the filter allows it.
	 *
	 * @param string $from   Source.
	 * @param string $to     Target.
	 * @param string $origin One of ORIGENES.
	 * @return bool|null True when copied, false when the copy failed, null when refused.
	 */
	public static function copy( $from, $to, $origin ) {
		if ( ! self::allowed( $to, $origin ) ) {
			return null;
		}
		return copy( $from, $to ); // phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- A restore or a push writes the files of the website.
	}

	/**
	 * Makes a folder of the website, when the filter allows it.
	 *
	 * @param string $abs    Folder.
	 * @param string $origin One of ORIGENES.
	 * @return bool|null True when it is there, false when it could not be made, null when refused.
	 */
	public static function folder( $abs, $origin ) {
		if ( is_dir( $abs ) ) {
			return true;
		}
		if ( ! self::allowed( $abs, $origin, true ) ) {
			return null;
		}
		return wp_mkdir_p( $abs );
	}

	/**
	 * Changes the permissions of a file of the website to those of the backup, when the filter
	 * allows it.
	 *
	 * @param string      $abs   File of the website the permissions are for.
	 * @param int         $mode  Permissions (e.g. 0644).
	 * @param string|null $apply File to change, when not $abs: the working file that will take
	 *                           its place.
	 * @return bool Whether they were changed.
	 */
	public static function mode( $abs, $mode, $apply = null ) {
		/**
		 * Whether a restore puts back the permissions a file had in the backup. When it returns
		 * false they stay as they are (those of a new file, for a file the restore writes).
		 *
		 * @since 0.1.0
		 *
		 * @param bool   $allow Whether they are changed. Default true.
		 * @param string $abs   Absolute path of the file of the website.
		 * @param int    $mode  Permissions of the backup, as a number (0644 is 420).
		 */
		if ( ! apply_filters( 'apg_backup_restaurar_permisos', true, wp_normalize_path( (string) $abs ), (int) $mode ) ) {
			return false;
		}
		if ( ! function_exists( 'chmod' ) ) { // Disabled by the host: the file keeps the permissions it has.
			return false;
		}
		return @chmod( null === $apply ? $abs : $apply, (int) $mode ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Some hosts forbid it.
	}
}
