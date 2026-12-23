<?php
/**
 * Files that are made again by themselves.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * The stylesheets and scripts Avada and WPOptimizing generate, the data WPOptimizing downloads
 * and the error logs of PHP (APG_Backup_Escaner::REGENERABLES) are not backed up. On a real
 * network they were 3.1 of the 5.1 GB of its history: Avada writes its files again under another
 * name with every change, and each one stayed there while one backup needed it.
 *
 * A backup made before may still name them. A restore, an export and a test pass over them, so
 * what they take on the destinations can be freed at any time (the job "free") and every backup
 * goes on being whole. After a restore the ones of Avada on the server are deleted: they are of
 * the website as it was a moment ago, not of the database just put back, and Avada only writes
 * them when they are missing.
 *
 * Who wants them in the backups writes "!" and the path in Exclude: then nothing of this applies.
 */
final class APG_Backup_Regenerables {

	/**
	 * Name of the note of a clean-up asked for while another job was running.
	 */
	const QUEUED = 'free_queued';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_filter( 'apg_backup_tipos', array( __CLASS__, 'types' ) );
		add_action( 'apg_backup_restaurada', array( __CLASS__, 'restored' ) );
		add_action( 'admin_post_apg_backup_free', array( __CLASS__, 'action' ) );
		// Last: a job that goes with the one that ended (a restore after its backup) goes first.
		add_action( 'apg_backup_trabajo_terminado', array( __CLASS__, 'after_job' ), 99 );
	}

	/**
	 * Adds the job "free".
	 *
	 * @param array $types Types of job.
	 * @return array
	 */
	public static function types( $types ) {
		$types['free'] = array(
			'free' => 'APG_Backup_Fase_Liberar',
		);
		return $types;
	}

	/**
	 * What tells whether a path is one of these files and the settings leave it out.
	 *
	 * @return callable function( string $path ): bool. The path, from a root or on the destination.
	 */
	public static function rules() {
		$roots = APG_Backup_Fuentes::roots();
		$rules = new APG_Backup_Escaner( $roots, APG_Backup_Fuentes::exclusions() );
		$apart = isset( $roots['uploads'] );
		return function ( $path ) use ( $rules, $apart ) {
			if ( ! APG_Backup_Escaner::regenerates( $path ) ) {
				return false;
			}
			// On the destination (files/wp-content/…): back to the path from its root.
			$path = preg_replace( '#^files/#', 'abspath/', (string) $path );
			$path = preg_replace( '#^abspath/wp-content/#', 'content/', $path );
			// The uploads are a root of their own when they live outside wp-content.
			return $rules->excluded( $apart ? preg_replace( '#^content/uploads/#', 'uploads/', $path ) : $path );
		};
	}

	/**
	 * Bytes these files take on a destination, last backup and history. Counted once and kept:
	 * the catalogue of a big website has more than a hundred thousand versions.
	 *
	 * @param string $repo  Repository.
	 * @param bool   $fresh Count again.
	 * @return int
	 */
	public static function space( $repo, $fresh = false ) {
		$key  = 'regenerated:' . $repo;
		$rule = md5( (string) APG_Backup_Settings::get( 'exclude' ) );
		$have = APG_Backup_State::get( $key );
		if ( ! $fresh && is_array( $have ) && isset( $have[1] ) && $have[1] === $rule ) {
			return (int) $have[0];
		}
		$bytes = 0;
		$ours  = self::rules();
		foreach ( APG_Backup_Catalogo::regenerables( $repo ) as $row ) {
			if ( $ours( $row[0] ) ) {
				$bytes += (int) $row[1];
			}
		}
		APG_Backup_State::set( $key, array( $bytes, $rule ) );
		return $bytes;
	}

	/**
	 * Starts the job that frees them on every destination.
	 *
	 * @return array|WP_Error The job, or why it did not start.
	 */
	public static function start() {
		$job = APG_Backup_Runner::start( 'free' );
		if ( ! is_wp_error( $job ) ) {
			APG_Backup_State::delete( self::QUEUED );
		}
		return $job;
	}

	/**
	 * Whether a clean-up waits for the job that runs now.
	 *
	 * @return bool
	 */
	public static function queued() {
		return (bool) APG_Backup_State::get( self::QUEUED );
	}

	/**
	 * Starts the clean-up that was waiting. On a busy network one backup follows another, and the
	 * button, off while any of them ran, could hardly ever be pressed.
	 *
	 * @return void
	 */
	public static function after_job() {
		if ( self::queued() && ! APG_Backup_Runner::busy() ) {
			self::start(); // Taken by another job meanwhile: the note stays for the next end.
		}
	}

	/**
	 * The button of Home.
	 *
	 * @return void
	 */
	public static function action() {
		if ( ! current_user_can( apg_backup_capacidad() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'apg-backup-suite' ), 403 );
		}
		check_admin_referer( 'apg_backup_free' );
		$job  = self::start();
		$code = is_wp_error( $job ) ? $job->get_error_code() : 'free_started';
		if ( 'apg_backup_busy' === $code ) {
			APG_Backup_State::set( self::QUEUED, time() );
			$code = 'free_queued';
			self::after_job(); // The other job may have ended just now.
		}
		APG_Backup_Admin::redirect( 'home', $code );
	}

	/**
	 * After a restore: the generated files of Avada go, so that it writes them again from what
	 * was restored, and with them the caches of pages that name them.
	 *
	 * @param array $state State of the restore.
	 * @return void
	 */
	public static function restored( $state ) {
		$stats = isset( $state['stats'] ) ? (array) $state['stats'] : array();
		if ( empty( $stats['tables_written'] ) && empty( $stats['tables'] ) && empty( $stats['files_written'] ) ) {
			return;
		}
		self::forget_generated();
	}

	/**
	 * Deletes the stylesheets and scripts generated by Avada, of every site.
	 *
	 * @return int Files deleted.
	 */
	public static function forget_generated() {
		$roots = APG_Backup_Fuentes::roots();
		$base  = isset( $roots['uploads'] ) ? $roots['uploads'] : $roots['content'] . '/uploads';
		$ours  = self::rules();
		$gone  = 0;
		foreach ( array_merge( array( $base ), (array) glob( $base . '/sites/*', GLOB_ONLYDIR ) ) as $uploads ) {
			foreach ( array( 'fusion-styles', 'fusion-scripts' ) as $name ) {
				$folder = $uploads . '/' . $name;
				if ( ! is_dir( $folder ) || is_link( $folder ) || ! $ours( 'content/uploads' . substr( $folder, strlen( $base ) ) ) ) {
					continue;
				}
				$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $folder, FilesystemIterator::SKIP_DOTS ) );
				foreach ( $items as $item ) {
					if ( preg_match( '/\.(css|js)$/', $item->getFilename() ) ) {
						wp_delete_file( $item->getPathname() );
						++$gone;
					}
				}
			}
		}
		if ( $gone ) {
			// A page kept in a cache would ask for a stylesheet that is not there any more.
			if ( function_exists( 'wpoptimizing_flush_all_caches' ) ) {
				wpoptimizing_flush_all_caches();
			}
			if ( function_exists( 'fusion_reset_all_caches' ) ) {
				fusion_reset_all_caches();
			}
			wp_cache_flush();
			APG_Backup_Log::add( 'info', 'Generated styles and scripts deleted, to be made again', array( 'files' => $gone ) );
		}
		return $gone;
	}
}
