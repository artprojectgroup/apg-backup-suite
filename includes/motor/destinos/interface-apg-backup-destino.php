<?php
/**
 * A place where the backups are kept.
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

/**
 * What the engine needs from a destination: files under one root folder, by relative path.
 *
 * Big uploads go in pieces across requests: put() takes a state array, sends what fits before the
 * deadline and returns whether the file is complete; the caller keeps the state and calls again.
 * Every method throws APG_Backup_Error; temporary failures (a timeout, a busy server) say so, and
 * the runner retries them.
 *
 * Paths always use "/" and never start with it. A destination never touches anything outside its
 * root folder.
 */
interface APG_Backup_Destino {

	/**
	 * Checks that the destination can be reached and written.
	 *
	 * @return void
	 * @throws APG_Backup_Error When it cannot.
	 */
	public function test();

	/**
	 * Uploads a local file, resuming where the last call stopped.
	 *
	 * @param string $local    Local file.
	 * @param string $remote   Path on the destination.
	 * @param array  $state    State of the upload, changed in place. Empty on the first call.
	 * @param float  $deadline microtime( true ) at which to return.
	 * @return bool Whether the file is complete.
	 * @throws APG_Backup_Error When it fails.
	 */
	public function put( $local, $remote, array &$state, $deadline );

	/**
	 * Writes a small file in one go.
	 *
	 * @param string $content Content.
	 * @param string $remote  Path on the destination.
	 * @return void
	 * @throws APG_Backup_Error When it fails.
	 */
	public function put_contents( $content, $remote );

	/**
	 * Reads a whole small file.
	 *
	 * @param string $remote Path on the destination.
	 * @return string|null Its content, or null when it does not exist.
	 * @throws APG_Backup_Error When it fails.
	 */
	public function get_contents( $remote );

	/**
	 * Reads a part of a file.
	 *
	 * @param string $remote Path on the destination.
	 * @param int    $offset First byte. Negative: counted from the end.
	 * @param int    $length Bytes.
	 * @return string
	 * @throws APG_Backup_Error When it fails.
	 */
	public function get_range( $remote, $offset, $length );

	/**
	 * Downloads a whole file to a local one.
	 *
	 * @param string $remote Path on the destination.
	 * @param string $local  Local file.
	 * @return void
	 * @throws APG_Backup_Error When it fails.
	 */
	public function download( $remote, $local );

	/**
	 * Size of a file.
	 *
	 * @param string $remote Path on the destination.
	 * @return int|null Bytes, or null when it does not exist.
	 * @throws APG_Backup_Error When it fails.
	 */
	public function size( $remote );

	/**
	 * Files of a folder, recursively.
	 *
	 * @param string $dir Folder on the destination ('' for the root).
	 * @return array Paths, relative to the root of the destination.
	 * @throws APG_Backup_Error When it fails.
	 */
	public function listing( $dir );

	/**
	 * Deletes a file. Deleting a file that does not exist is not an error.
	 *
	 * @param string $remote Path on the destination.
	 * @return void
	 * @throws APG_Backup_Error When it fails.
	 */
	public function delete( $remote );

	/**
	 * Moves a file inside the destination, on the server itself: nothing goes through this
	 * website. Creates the folders of the target and replaces it when it exists.
	 *
	 * @param string $from Path of the file.
	 * @param string $to   New path.
	 * @return bool False when the file does not exist (a request that died after moving it).
	 * @throws APG_Backup_Error When it fails.
	 */
	public function move( $from, $to );
}
