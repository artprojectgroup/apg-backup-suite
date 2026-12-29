<?php
/**
 * What protects the website while a backup or a restore runs.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * - Light steps: a must-use plugin makes the requests that run a step of a backup load only this
 *   plugin, not the other plugins of the website (a WooCommerce or a page builder can double the
 *   memory and the time of every step). It does nothing in any other request.
 * - Automatic updates wait while a backup runs, so a backup never mixes two versions of a plugin.
 * - While a restore runs, visitors see a maintenance page (503, so search engines come back
 *   later), and administrators see the website as it is.
 */
final class APG_Backup_Proteccion {

	/**
	 * First version of WPOptimizing that works together with this plugin on the database.
	 */
	const WPO_DESDE = '0.4.0';

	/**
	 * Name of the must-use plugin.
	 */
	const MU = 'apg-backup-suite-ligero.php';

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_filter( 'automatic_updater_disabled', array( __CLASS__, 'updates' ) );
		add_action( 'apg_backup_trabajo_empezado', array( __CLASS__, 'started' ) );
		add_action( 'apg_backup_trabajo_terminado', array( __CLASS__, 'finished' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maintenance' ), 0 );
		add_action( 'apg_backup_settings_saved', array( __CLASS__, 'mu_sync' ) );
		add_action( 'admin_init', array( __CLASS__, 'mu_sync' ) );
		add_action( APG_Backup_Log::CRON_HOOK, array( __CLASS__, 'clean_lists' ) );
	}

	/**
	 * Daily: deletes the lists of files of the restore screen older than a day.
	 *
	 * @return void
	 */
	public static function clean_lists() {
		foreach ( (array) glob( APG_Backup_Storage::dir( 'temp' ) . 'files-*.txt' ) as $file ) {
			if ( is_string( $file ) && time() - (int) filemtime( $file ) > DAY_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Stops the automatic updates while a backup runs.
	 *
	 * @param bool $disabled Disabled.
	 * @return bool
	 */
	public static function updates( $disabled ) {
		if ( $disabled || ! APG_Backup_Settings::get( 'block_updates' ) ) {
			return $disabled;
		}
		$job = APG_Backup_Runner::current();
		return $job && 'running' === $job['status'] && 'backup' === $job['type'];
	}

	/**
	 * Path of the mark of the maintenance (a file: the database is being replaced, it cannot tell).
	 *
	 * @return string
	 */
	private static function mark() {
		return APG_Backup_Storage::base() . 'mantenimiento';
	}

	/**
	 * A job started: a restore puts the website in maintenance.
	 *
	 * @param array $job Job.
	 * @return void
	 */
	public static function started( array $job ) {
		if ( in_array( $job['type'], array( 'restore', 'updraft', 'import' ), true ) && APG_Backup_Settings::get( 'maintenance' ) ) {
			// The time, and the job it belongs to: only that job takes it away when it ends.
			file_put_contents( self::mark(), time() . "\n" . ( isset( $job['id'] ) ? $job['id'] : '' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Working folder.
		}
	}

	/**
	 * A job finished: the maintenance ends.
	 *
	 * @param array $job Job.
	 * @return void
	 */
	public static function finished( array $job ) {
		// A job of a chain starts the next one before this hook runs for it: the mark of the next
		// one stays (it is not this job's), so the website is closed during the whole chain.
		if ( ! file_exists( self::mark() ) ) {
			return;
		}
		$lines = explode( "\n", (string) file_get_contents( self::mark() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Working folder.
		if ( ! isset( $lines[1] ) || $lines[1] === ( isset( $job['id'] ) ? (string) $job['id'] : '' ) ) {
			wp_delete_file( self::mark() );
		}
	}

	/**
	 * The maintenance page, for visitors, while a restore runs (6 hours at most: a restore that
	 * died never leaves the website closed).
	 *
	 * @return void
	 */
	public static function maintenance() {
		$mark = self::mark();
		if ( ! file_exists( $mark ) ) {
			return;
		}
		if ( time() - (int) file_get_contents( $mark ) > 6 * HOUR_IN_SECONDS ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Working folder.
			wp_delete_file( $mark );
			return;
		}
		if ( current_user_can( apg_backup_capacidad() ) ) {
			return;
		}
		header( 'Retry-After: 600' );
		wp_die(
			esc_html__( 'The website is being restored and will be back in a few minutes.', 'apg-backup-suite' ),
			esc_html__( 'Maintenance', 'apg-backup-suite' ),
			array( 'response' => 503 )
		);
	}

	/**
	 * Path of the must-use plugin.
	 *
	 * @return string
	 */
	private static function mu_path() {
		return trailingslashit( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins' ) . self::MU;
	}

	/**
	 * Secret of the light steps: written into the must-use plugin, so it can check a request
	 * before WordPress loads anything, and used by the runner to sign its requests.
	 *
	 * @return string
	 */
	public static function mu_secret() {
		$secret = (string) APG_Backup_State::get( 'ligero_clave', '' );
		if ( ! preg_match( '/^[0-9a-f]{64}$/', $secret ) ) {
			$secret = bin2hex( random_bytes( 32 ) );
			APG_Backup_State::set( 'ligero_clave', $secret );
		}
		return $secret;
	}

	/**
	 * Signature of the request of a step of a job, for the must-use plugin.
	 *
	 * @param string $job_id Job.
	 * @return string
	 */
	public static function mu_signature( $job_id ) {
		return hash_hmac( 'sha256', 'apg_backup_ligero|' . $job_id, self::mu_secret() );
	}

	/**
	 * Content of the must-use plugin, for this copy of the plugin.
	 *
	 * @return string
	 */
	private static function mu_code() {
		return "<?php\n"
			. "/**\n"
			. " * Plugin Name: APG Backup Suite - light steps\n"
			. " * Description: The requests that run a step of a backup of APG Backup Suite load only APG Backup Suite (and WPOptimizing, if it is active). It does nothing in any other request. Written and deleted by APG Backup Suite.\n"
			. ' * Version: ' . APG_BACKUP_VERSION . "\n"
			. " *\n"
			. " * @package APG_Backup_Suite\n"
			. " */\n\n"
			. "defined( 'ABSPATH' ) || exit;\n\n"
			. "// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- Checked with the signature of the job below.\n"
			. "// Only a request signed for a job of less than a day: nobody else can load WordPress without its plugins.\n"
			. "if ( defined( 'DOING_AJAX' ) && DOING_AJAX && isset( \$_POST['action'], \$_POST['job'], \$_POST['light'] ) && '" . APG_Backup_Runner::AJAX . "' === \$_POST['action']\n"
			. "\t&& is_string( \$_POST['job'] ) && is_string( \$_POST['light'] ) && preg_match( '/^(\\\\d{14})-[a-z0-9]{6}$/', \$_POST['job'], \$apg_backup_m )\n"
			. "\t&& abs( time() - (int) gmmktime( (int) substr( \$apg_backup_m[1], 8, 2 ), (int) substr( \$apg_backup_m[1], 10, 2 ), (int) substr( \$apg_backup_m[1], 12, 2 ), (int) substr( \$apg_backup_m[1], 4, 2 ), (int) substr( \$apg_backup_m[1], 6, 2 ), (int) substr( \$apg_backup_m[1], 0, 4 ) ) ) < 86400\n"
			. "\t&& hash_equals( hash_hmac( 'sha256', 'apg_backup_ligero|' . \$_POST['job'], '" . self::mu_secret() . "' ), \$_POST['light'] ) ) {\n"
			. "\t\$apg_backup_ligero = " . var_export( APG_BACKUP_DIRECCION, true ) . ";\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes a literal.
			// WPOptimizing stays too, from the version that shares the damaged tables and the turns on the
			// database with this plugin: left out of the steps, neither knew of the other.
			. "\t\$apg_backup_otro   = 'wpoptimizing/wpoptimizing.php';\n"
			. "\t\$apg_backup_v      = is_readable( WP_PLUGIN_DIR . '/' . \$apg_backup_otro ) ? get_file_data( WP_PLUGIN_DIR . '/' . \$apg_backup_otro, array( 'v' => 'Version' ) ) : array( 'v' => '0' );\n"
			. "\t\$apg_backup_quedan = version_compare( \$apg_backup_v['v'], '" . self::WPO_DESDE . "', '>=' ) ? array( \$apg_backup_ligero, \$apg_backup_otro ) : array( \$apg_backup_ligero );\n"
			. "\tadd_filter( 'option_active_plugins', function ( \$plugins ) use ( \$apg_backup_ligero, \$apg_backup_quedan ) {\n"
			. "\t\treturn in_array( \$apg_backup_ligero, (array) \$plugins, true ) ? array_values( array_intersect( \$plugins, \$apg_backup_quedan ) ) : \$plugins;\n"
			. "\t} );\n"
			. "\tadd_filter( 'site_option_active_sitewide_plugins', function ( \$plugins ) use ( \$apg_backup_ligero, \$apg_backup_quedan ) {\n"
			. "\t\treturn isset( \$plugins[ \$apg_backup_ligero ] ) ? array_intersect_key( \$plugins, array_flip( \$apg_backup_quedan ) ) : \$plugins;\n"
			. "\t} );\n"
			. "}\n";
	}

	/**
	 * Writes, updates or deletes the must-use plugin as the setting says. Quietly: a server where
	 * mu-plugins cannot be written just runs the steps with every plugin.
	 *
	 * @return void
	 */
	public static function mu_sync() {
		$path = self::mu_path();
		$want = (bool) APG_Backup_Settings::get( 'light_steps' );
		if ( ! $want ) {
			self::mu_remove();
			return;
		}
		$code = self::mu_code();
		if ( file_exists( $path ) && (string) file_get_contents( $path ) === $code ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
			return;
		}
		if ( wp_mkdir_p( dirname( $path ) ) && wp_is_writable( dirname( $path ) ) ) {
			file_put_contents( $path, $code ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Must-use plugin of this plugin.
		}
	}

	/**
	 * Deletes the must-use plugin (deactivation, uninstall, setting off).
	 *
	 * @return void
	 */
	public static function mu_remove() {
		$path = self::mu_path();
		if ( file_exists( $path ) && false !== strpos( (string) file_get_contents( $path ), 'APG Backup Suite - light steps' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
			wp_delete_file( $path );
		}
	}
}
