<?php
/**
 * Phase of a backup: the next destination.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * A backup goes to every destination switched on, each with its parts, one after another: when
 * one is finished (its snapshot written and its old backups cleared), the job goes back to the
 * first phase with the next one. At the end, the figures of all of them are added up for the
 * screens and the report.
 */
final class APG_Backup_Fase_Siguiente implements APG_Backup_Fase {

	/**
	 * What lives across the destinations; everything else belongs to one of them.
	 */
	const COMUN = array( 'args', 'targets', 't', 'point', 'by_dest', 'source' );

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 */
	public function run( array &$state, $deadline ) {
		// The working files of the destination just finished, and the mark of its publication.
		foreach ( isset( $state['work'] ) ? (array) $state['work'] : array() as $file ) {
			foreach ( array( $file, $file . '.published' ) as $f ) {
				if ( is_string( $f ) && is_file( $f ) ) {
					wp_delete_file( $f );
				}
			}
		}
		if ( ! isset( $state['targets'] ) ) {
			return true; // A job started before there were several destinations.
		}
		$state['by_dest'][ $state['dest'] ] = array(
			'parts' => isset( $state['parts'] ) ? $state['parts'] : array(),
			'stats' => isset( $state['stats'] ) ? $state['stats'] : array(),
		);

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

		// All done: one set of figures for the report, and the ID common to all of them.
		$total = array();
		foreach ( $state['by_dest'] as $done ) {
			foreach ( (array) $done['stats'] as $key => $value ) {
				if ( is_numeric( $value ) ) {
					$total[ $key ] = ( isset( $total[ $key ] ) ? $total[ $key ] : 0 ) + $value;
				} elseif ( is_array( $value ) ) {
					// Lists of tables: a repaired one is damaged only for the first destination.
					$total[ $key ] = array_values( array_unique( array_merge( isset( $total[ $key ] ) ? $total[ $key ] : array(), $value ) ) );
				}
			}
		}
		$state['stats'] = $total;
		$state['run']   = $state['point'];
		$args           = isset( $state['args'] ) ? (array) $state['args'] : array();
		$state['what']  = isset( $args['what'] ) ? $args['what'] : 'full';
		return true;
	}
}
