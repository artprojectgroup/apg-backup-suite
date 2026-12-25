<?php
/**
 * Backup before updating a plugin, a theme or WordPress.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Just before WordPress downloads an update (from the screens, automatic updates, WP-CLI, MainWP
 * or WP Total Updater: they all go through the same upgrader), it backs up the folder of what is
 * going to change and the database, and waits for that backup to finish. Both are incremental,
 * so it usually takes seconds.
 *
 * The snapshot it makes is complete like any other: the rest of the files come from the last
 * snapshot. Restoring "the plugin X as it was before its update" is restoring the component
 * plugin:X (and, if the update changed data, the database) from that snapshot.
 *
 * A restore test that is running gives way: it is set aside and goes on after the backup.
 * If the backup cannot be made (another backup or a restore is running, the destination fails,
 * it takes too long), the update goes on and the log says why: an update is never blocked by
 * its backup.
 */
final class APG_Backup_Antes_Actualizar {

	/**
	 * Seconds an update from the screens or MainWP waits for its backup. The request is still
	 * open: many servers and proxies cut it long before 4 minutes (Cloudflare at about 100 s,
	 * nginx often at 60 s), and the download and the install have to fit in it too.
	 */
	const ESPERA_WEB = 45;

	/**
	 * Seconds an update from WP-CLI or the cron waits: no proxy in between.
	 */
	const ESPERA_FONDO = 240;

	/**
	 * Seconds of max_execution_time kept for the download and the install of the update.
	 */
	const MARGEN = 30;

	/**
	 * Packages already backed up in this request (a bulk update backs each one up once).
	 *
	 * @var array
	 */
	private static $done = array();

	/**
	 * Whether WordPress is putting the new files in place at this moment.
	 *
	 * @var bool
	 */
	private static $installing = false;

	/**
	 * The upgrader whose maintenance was lifted, until its files are ready to be put in place.
	 *
	 * @var WP_Upgrader|null
	 */
	private static $lifted = null;

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'before' ), 10, 4 );
		add_filter( 'upgrader_pre_install', array( __CLASS__, 'install_starts' ), PHP_INT_MAX );
		add_filter( 'upgrader_install_package_result', array( __CLASS__, 'install_ends' ), PHP_INT_MAX );
	}

	/**
	 * The new files are about to be put in place: the website closes now, if WordPress had closed
	 * it for this update.
	 *
	 * @param mixed $reply Left as it comes.
	 * @return mixed
	 */
	public static function install_starts( $reply ) {
		self::$installing = ! is_wp_error( $reply );
		if ( self::$installing && self::$lifted ) {
			self::$lifted->maintenance_mode( true );
		}
		self::$lifted = null;
		return $reply;
	}

	/**
	 * The new files are in place, or could not be.
	 *
	 * @param mixed $result Left as it comes.
	 * @return mixed
	 */
	public static function install_ends( $result ) {
		self::$installing = false;
		return $result;
	}

	/**
	 * Whether this request put the website in maintenance: WordPress writes in the file when it
	 * did. One from before (a panel of the hosting, by hand, another update) is not ours.
	 *
	 * @return bool
	 */
	private static function in_maintenance() {
		$file = ABSPATH . '.maintenance';
		clearstatcache( true, $file );
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return false;
		}
		$start = isset( $_SERVER['REQUEST_TIME'] ) ? (int) $_SERVER['REQUEST_TIME'] : time();
		return 1 === preg_match( '/\$upgrading\s*=\s*(\d+)/', (string) file_get_contents( $file ), $m ) && (int) $m[1] >= $start; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	}

	/**
	 * End of a request with an update: one that was cut after installing it, before WordPress
	 * opened the website again, left it in maintenance for 10 minutes. With the files half way it
	 * is left as it is.
	 *
	 * @return void
	 */
	public static function reopen() {
		if ( ! self::$installing && self::in_maintenance() ) {
			wp_delete_file( ABSPATH . '.maintenance' );
		}
	}

	/**
	 * Backs up before the download of an update.
	 *
	 * @param bool|WP_Error $reply      Whether to stop the download (left as it comes).
	 * @param string        $package    Package.
	 * @param WP_Upgrader   $upgrader   Upgrader.
	 * @param array         $hook_extra What is being updated.
	 * @return bool|WP_Error
	 */
	public static function before( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		// One lifted for an update that did not get to install is not closed by another upgrader.
		if ( self::$lifted !== $upgrader ) {
			self::$lifted = null;
		}
		if ( false !== $reply || ! APG_Backup_Settings::get( 'before_updates' ) || ! APG_Backup_Destinos::primary() || ! APG_Backup_Copias::allowed() ) {
			return $reply;
		}

		$target = self::target( $upgrader, (array) $hook_extra );
		if ( null === $target || isset( self::$done[ $target['key'] ] ) ) {
			return $reply;
		}
		self::$done[ $target['key'] ] = true;

		// The server cutting the connection must not stop the update half way: it ends anyway.
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		if ( ! has_action( 'shutdown', array( __CLASS__, 'reopen' ) ) ) {
			add_action( 'shutdown', array( __CLASS__, 'reopen' ), 200 );
		}

		// WordPress closes the website before asking for the package, and nothing changes until the
		// new files are downloaded and unpacked: the visitors keep it meanwhile, and
		// install_starts() closes it again. It closed a shop for the 41 seconds of a backup, the
		// server cut the request, and it stayed closed for 10 minutes (seen on two real sites
		// updated from MainWP). A download that fails leaves it open.
		self::$lifted = null;
		if ( $upgrader instanceof WP_Upgrader && self::in_maintenance() ) {
			$upgrader->maintenance_mode( false );
			self::$lifted = $upgrader;
		}
		self::back_up( $target, $upgrader );
		return $reply;
	}

	/**
	 * Makes the backup and waits for it, within what the request can bear.
	 *
	 * @param array            $target   What is being updated.
	 * @param WP_Upgrader|null $upgrader Upgrader.
	 * @return void
	 */
	private static function back_up( array $target, $upgrader ) {
		// All the wait counts: also that for a step of another job to end before this one starts.
		$until = microtime( true ) + self::wait_seconds();
		$job   = APG_Backup_Runner::start(
			'backup',
			array(
				'what'   => 'full',
				'reason' => 'before-update',
				'note'   => $target['label'],
				'only'   => $target['paths'],
			),
			true,
			(int) floor( $until - microtime( true ) )
		);
		if ( is_wp_error( $job ) ) {
			APG_Backup_Log::add( 'warning', 'No backup before the update: another job is running', array( 'update' => $target['label'] ) );
			return;
		}

		if ( $upgrader && isset( $upgrader->skin ) && method_exists( $upgrader->skin, 'feedback' ) ) {
			$upgrader->skin->feedback( __( 'Backing up before the update…', 'apg-backup-suite' ) );
		}

		// Step by step in this request: the update waits for its backup, within what the request
		// can bear. What is not done by then goes on in the background, like any backup.
		$why = 'time';
		while ( APG_Backup_Runner::busy() ) {
			$left = $until - microtime( true );
			if ( $left < 1 ) {
				break;
			}
			// A step no longer than what is left: one of the settings could go past the end.
			$step = APG_Backup_Runner::step( $left );
			if ( 'waiting' === $step ) {
				// The server is busy: it would wait a minute after another,
				// with the request open. The update does not.
				$why = 'busy';
				break;
			}
			if ( 'locked' === $step ) {
				// Another request (the loopback) runs this step: it moves on there.
				sleep( 1 );
			}
			$current = APG_Backup_Runner::current();
			if ( $current && $current['id'] !== $job['id'] ) {
				break;
			}
		}

		$last = APG_Backup_State::get( APG_Backup_Runner::OPTION_LAST );
		if ( ! $last || $last['id'] !== $job['id'] || 'done' !== $last['status'] ) {
			if ( 'busy' === $why ) {
				APG_Backup_Log::add( 'warning', 'The server is busy: the backup before the update goes on later, and the update does not wait for it', array( 'update' => $target['label'] ), $job['id'] );
			} else {
				APG_Backup_Log::add( 'warning', 'The backup before the update did not finish in time; the update goes on', array( 'update' => $target['label'] ), $job['id'] );
			}
		}
	}

	/**
	 * Seconds the update may wait for its backup: the least of its limit (shorter from the
	 * screens than from WP-CLI or the cron) and of what is left of max_execution_time, less what
	 * the download and the install need.
	 *
	 * @return float
	 */
	private static function wait_seconds() {
		$seconds = ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ? self::ESPERA_FONDO : self::ESPERA_WEB;
		$max     = (int) ini_get( 'max_execution_time' );
		if ( $max > 0 ) {
			$start   = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
			$seconds = min( $seconds, $max - ( microtime( true ) - $start ) - self::MARGEN );
		}
		/**
		 * Seconds an update waits for its backup before it goes on without it.
		 *
		 * @param float $seconds Seconds.
		 */
		return max( 0.0, (float) apply_filters( 'apg_backup_espera_antes_actualizar', $seconds ) );
	}

	/**
	 * What an update is about to change.
	 *
	 * @param WP_Upgrader|null $upgrader   Upgrader.
	 * @param array            $hook_extra What is being updated.
	 * @return array|null array( key, label, paths ), or null for what is not backed up
	 *                    (translations).
	 */
	private static function target( $upgrader, array $hook_extra ) {
		if ( ! empty( $hook_extra['plugin'] ) ) {
			$dir = dirname( $hook_extra['plugin'] );
			$dir = '.' === $dir ? $hook_extra['plugin'] : $dir;
			return array(
				'key'   => 'plugin:' . $dir,
				'label' => 'plugin:' . $dir,
				'paths' => array( self::plugin_path( $dir ) ),
			);
		}
		if ( ! empty( $hook_extra['theme'] ) ) {
			return array(
				'key'   => 'theme:' . $hook_extra['theme'],
				'label' => 'theme:' . $hook_extra['theme'],
				'paths' => array( 'content/themes/' . $hook_extra['theme'] ),
			);
		}
		if ( ! empty( $hook_extra['language_update'] ) || $upgrader instanceof Language_Pack_Upgrader ) {
			return null;
		}
		if ( $upgrader instanceof Core_Upgrader ) {
			return array(
				'key'   => 'core',
				'label' => 'core',
				'paths' => array( 'abspath' ),
			);
		}
		return null;
	}

	/**
	 * Path of a plugin in the backups.
	 *
	 * @param string $dir Folder of the plugin (or its file, for a plugin of one file).
	 * @return string
	 */
	private static function plugin_path( $dir ) {
		$roots = APG_Backup_Fuentes::roots();
		return ( isset( $roots['plugins'] ) ? 'plugins/' : 'content/plugins/' ) . $dir;
	}
}
