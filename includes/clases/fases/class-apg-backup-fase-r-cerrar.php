<?php
/**
 * Phase of a restore: close it.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Deletes the working files and notes how it went.
 */
final class APG_Backup_Fase_R_Cerrar implements APG_Backup_Fase {

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 */
	public function run( array &$state, $deadline ) {
		// The tables this restore put back, before their working list is deleted: anonymizing
		// touches those and nothing else.
		$restored = array();
		if ( ! empty( $state['args']['anonymize'] ) && ! empty( $state['work']['tables'] ) && is_file( $state['work']['tables'] ) ) {
			$restored = wp_list_pluck( (array) json_decode( (string) file_get_contents( $state['work']['tables'] ), true ), 'table' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Working file.
		}
		foreach ( $state['work'] as $file ) {
			foreach ( array( $file, $file . '.swap', $file . '.idx' ) as $f ) {
				if ( is_file( $f ) ) {
					wp_delete_file( $f );
				}
			}
		}
		// Working files of restored files left by a step that failed.
		foreach ( (array) glob( APG_Backup_Storage::dir( 'restore' ) . 'f-*.tmp' ) as $file ) {
			if ( is_string( $file ) ) {
				wp_delete_file( $file );
			}
		}


		APG_Backup_State::set(
			'last_restore',
			array(
				'snapshot' => $state['args']['snapshot'],
				'safety'   => isset( $state['args']['safety'] ) ? $state['args']['safety'] : '',
				'files'    => $state['args']['files'],
				'tables'   => $state['args']['tables'],
				'stats'    => $state['stats'],
				'finished' => time(),
			)
		);
		APG_Backup_Log::add( 'info', 'Restore finished', $state['stats'], $state['run'] );

		/**
		 * After a restore.
		 *
		 * @param array $state State of the restore.
		 */
		do_action( 'apg_backup_restaurada', $state );

		return true;
	}
}
