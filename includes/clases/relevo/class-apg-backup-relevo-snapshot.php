<?php
/**
 * Switch from Snapshot Pro (WPMU DEV).
 *
 * Where everything lives: docs/importar/mapa-relevo.md, §5.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Snapshot keeps its backups, their schedule and their retention in the cloud of WPMU DEV: here
 * only its exclusions and its e-mail are read (network options). Its schedule goes on in WPMU DEV
 * even with the plugin off, so the notice of the switch says to stop it there.
 */
final class APG_Backup_Relevo_Snapshot extends APG_Backup_Relevo_Origen {

	/**
	 * Main file.
	 */
	const FILE = 'snapshot-backups/snapshot-backups.php';

	/**
	 * Its scheduled tasks (it has no deactivation hook).
	 */
	const CRON = array( 'snapshot4_handle_schedules', 'snapshot4_add_empty_index', 'snapshot4_clean_log_files', 'snapshot4_retry_region_migration', 'snapshot_delete_old_user_action_logs' );

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'Snapshot';
	}

	/**
	 * Whether it was set up.
	 *
	 * @return bool
	 */
	protected static function configured() {
		return false !== get_site_option( 'snapshot_global_exclusions', false ) || false !== get_site_option( 'snapshot_email_settings', false ) || false !== get_site_option( 'snapshot_excluded_tables', false );
	}

	/**
	 * Whether it is making a backup now.
	 *
	 * @return bool
	 */
	public static function busy() {
		return (bool) get_site_option( 'snapshot_running_backup', false );
	}

	/**
	 * Settings of this plugin from its own: exclusions and e-mail.
	 *
	 * @return array
	 */
	public static function settings() {
		$s       = array();
		$exclude = array();
		foreach ( (array) get_site_option( 'snapshot_global_exclusions', array() ) as $text ) {
			$text = trim( (string) $text );
			// Pieces of a path, compared without case: a path of the server, or an extension.
			if ( preg_match( '/^\.([A-Za-z0-9]+)$/', $text, $m ) ) {
				$exclude[] = '*.' . $m[1];
				continue;
			}
			$pattern = self::content_pattern( $text );
			if ( null === $pattern && 0 === strpos( ltrim( $text, '/' ), 'wp-content/' ) ) {
				$pattern = substr( ltrim( $text, '/' ), 11 );
			}
			if ( null !== $pattern && '' !== trim( $pattern, '/' ) ) {
				$exclude[] = trim( $pattern, '/' );
			}
		}
		if ( $exclude ) {
			$s['exclude'] = self::exclude( $exclude );
		}
		$mail = get_site_option( 'snapshot_email_settings' );
		if ( is_array( $mail ) ) {
			$to = array();
			foreach ( isset( $mail['on_fail_recipients'] ) ? (array) $mail['on_fail_recipients'] : array() as $who ) {
				if ( is_array( $who ) && isset( $who['email'] ) ) {
					$to[] = $who['email'];
				}
			}
			$to = self::emails( $to ? $to : get_site_option( 'admin_email' ) );
			if ( empty( $mail['on_fail_send'] ) ) {
				$s['report_on'] = 'never';
			} elseif ( '' !== $to ) {
				$s['report_email'] = $to;
				$s['report_on']    = ! empty( $mail['notify_on_complete'] ) ? 'always' : 'errors';
			}
		}
		return $s;
	}

	/**
	 * It has no destination here: its backups are in the cloud of WPMU DEV.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array( __( 'the cloud of WPMU DEV (stop the schedule of Snapshot in its Hub too)', 'apg-backup-suite' ) );
		return array();
	}
}
