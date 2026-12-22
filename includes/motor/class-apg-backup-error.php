<?php
/**
 * Error of the engine.
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

/**
 * The engine throws this instead of returning WP_Error, because it also runs without WordPress.
 * The code says what failed in a way the screens can translate; the message is for the log.
 */
class APG_Backup_Error extends Exception {

	/**
	 * Code of the error (destination_unreachable, wrong_passphrase, corrupt_pack…).
	 *
	 * @var string
	 */
	private $codigo;

	/**
	 * Whether trying again later may work (a timeout, a full queue), or it will fail the same way.
	 *
	 * @var bool
	 */
	private $temporal;

	/**
	 * Builds the error.
	 *
	 * @param string $codigo   Code of the error.
	 * @param string $mensaje  Message for the log.
	 * @param bool   $temporal Whether trying again may work.
	 */
	public function __construct( $codigo, $mensaje, $temporal = false ) {
		parent::__construct( $mensaje );
		$this->codigo   = (string) $codigo;
		$this->temporal = (bool) $temporal;
	}

	/**
	 * Code of the error.
	 *
	 * @return string
	 */
	public function codigo() {
		return $this->codigo;
	}

	/**
	 * Whether trying again may work.
	 *
	 * @return bool
	 */
	public function temporal() {
		return $this->temporal;
	}
}
