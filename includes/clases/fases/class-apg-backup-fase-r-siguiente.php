<?php
/**
 * Phase of a restore: the next destination.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * A backup that went to several destinations is restored from all of them, one after another,
 * each with the parts it gives (see APG_Backup_Fase_R_Preparar::targets()). At the end, the
 * figures of all of them are added up for the screens and the report.
 */
final class APG_Backup_Fase_R_Siguiente implements APG_Backup_Fase {

	/**
	 * What lives across the destinations; everything else belongs to one of them.
	 */
	const COMUN = array( 'args', 'targets', 't', 'by_dest' );

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 */
	public function run( array &$state, $deadline ) {
		if ( ! isset( $state['targets'] ) ) {
			return true;
		}
		$state['by_dest'][ $state['dest'] ] = isset( $state['stats'] ) ? $state['stats'] : array();

		// Working files of a destination that was skipped (nothing of the selection was in it).
		foreach ( isset( $state['work'] ) ? (array) $state['work'] : array() as $file ) {
			foreach ( is_string( $file ) ? array( $file, $file . '.swap', $file . '.idx' ) : array() as $f ) {
				if ( is_file( $f ) ) {
					wp_delete_file( $f );
				}
			}
		}

		if ( $state['t'] + 1 < count( $state['targets'] ) ) {
			foreach ( array_keys( $state ) as $key ) {
				if ( ! in_array( $key, self::COMUN, true ) ) {
					unset( $state[ $key ] );
				}
			}
			++$state['t'];
			$state['goto'] = 'prepare';
			return true;
		}

		$total = array();
		foreach ( $state['by_dest'] as $stats ) {
			foreach ( (array) $stats as $key => $value ) {
				if ( is_numeric( $value ) ) {
					$total[ $key ] = ( isset( $total[ $key ] ) ? $total[ $key ] : 0 ) + $value;
				}
			}
		}
		$state['stats'] = $total;
		$last           = (array) APG_Backup_State::get( 'last_restore', array() );
		$last['stats']  = $total;
		APG_Backup_State::set( 'last_restore', $last );
		return true;
	}
}
