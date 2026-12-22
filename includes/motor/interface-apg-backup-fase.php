<?php
/**
 * A phase of a job.
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

/**
 * A backup or a restore is a list of phases (scan, pack, upload, database…). The runner calls the
 * current phase again and again, each time until the deadline, and moves to the next one when it
 * says it is done. Everything a phase needs to resume lives in the state it is given: a phase
 * keeps nothing in memory between calls, because each call may be a different request.
 */
interface APG_Backup_Fase {

	/**
	 * Works until the deadline or until the phase is finished.
	 *
	 * @param array $state    State of the job, shared by every phase. Changed in place.
	 * @param float $deadline microtime( true ) at which the phase must return.
	 * @return bool Whether the phase is finished.
	 * @throws APG_Backup_Error When the job cannot go on.
	 */
	public function run( array &$state, $deadline );
}
