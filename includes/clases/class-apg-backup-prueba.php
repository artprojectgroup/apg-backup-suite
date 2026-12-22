<?php
/**
 * Test of a restore.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * A backup is only worth what can be restored from it. The test reads, from its destinations,
 * every piece the website needs to come back as it was at that moment (APG_Backup_Copias::
 * sources_at()), decrypts it and checks its fingerprint; every file must add up to its size and
 * every row of every table must have its columns. Nothing of the website is written, so it can
 * run on the live website at any time: it is the restore without its last step.
 *
 * The first backup after a switch from another plugin is tested before that plugin is
 * deactivated (APG_Backup_Relevo). The full version also tests by hand from the list of backups,
 * or on its own every week or month on the newest backup; a test with problems fails the job, so
 * the report of errors and the webhook say so at once.
 */
final class APG_Backup_Prueba {

	/**
	 * State: the last test, array( snapshot, finished, ok, files, tables, objects, bytes, problems ).
	 */
	const ESTADO = 'test_restore';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_filter( 'apg_backup_tipos', array( __CLASS__, 'types' ) );
	}

	/**
	 * Adds the job "verify".
	 *
	 * @param array $types Types of job.
	 * @return array
	 */
	public static function types( $types ) {
		$types['verify'] = array(
			'verify' => 'APG_Backup_Fase_Verificar',
		);
		return $types;
	}

	/**
	 * Starts a test.
	 *
	 * @param string $snapshot ID of the backup ('' for the newest).
	 * @param string $known    ID of a backup that passed its test: the files this one shares
	 *                         with it, the same version of the same path, are not read again
	 *                         ('' to read every file). See APG_Backup_Fase_Verificar.
	 * @return array|WP_Error The job, or why it did not start.
	 */
	public static function start( $snapshot = '', $known = '' ) {
		$points = APG_Backup_Copias::points();
		if ( '' === $snapshot ) {
			$snapshot = (string) key( $points );
		}
		$snapshot = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $snapshot );
		if ( '' === $snapshot || ! isset( $points[ $snapshot ] ) ) {
			return new WP_Error( 'apg_backup_nothing', __( 'There are no backups to test yet.', 'apg-backup-suite' ) );
		}
		$args  = array( 'snapshot' => $snapshot );
		$known = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $known );
		if ( '' !== $known && $known !== $snapshot ) {
			$args['known'] = $known;
		}
		return APG_Backup_Runner::start( 'verify', $args );
	}

	/**
	 * The last test, or null.
	 *
	 * @return array|null
	 */
	public static function last() {
		$last = APG_Backup_State::get( self::ESTADO );
		return is_array( $last ) ? $last : null;
	}

}
