<?php
/**
 * Main class.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin into WordPress.
 */
final class APG_Backup {

	/**
	 * Instance.
	 *
	 * @var APG_Backup|null
	 */
	private static $instance = null;

	/**
	 * The instance.
	 *
	 * @return APG_Backup
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Use instance().
	 */
	private function __construct() {}

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public function run() {
		// After init: the upgrade writes the emergency file, which reads translated labels.
		add_action( 'init', array( $this, 'maybe_upgrade' ), 1 );

		APG_Backup_Runner::hooks();
		APG_Backup_Copias::hooks();
		APG_Backup_Tablas::hooks();
		APG_Backup_Restauracion::hooks();
		APG_Backup_Vecinos::hooks();
		APG_Backup_Relevo::hooks();
		APG_Backup_Programador::hooks();
		APG_Backup_Exportacion::hooks();
		APG_Backup_Prueba::hooks();
		APG_Backup_Regenerables::hooks();
		add_action( 'admin_init', array( 'APG_Backup_Textos', 'privacy_policy' ) );
		APG_Backup_Antes_Actualizar::hooks();
		APG_Backup_Emergencia::hooks();
		APG_Backup_Informes::hooks();
		APG_Backup_Proteccion::hooks();
		APG_Backup_Habilidades::hooks();
		APG_Backup_Health::register();
		APG_Backup_Barra::hooks();

		add_action( APG_Backup_Log::CRON_HOOK, array( 'APG_Backup_Log', 'clean' ) );
		add_action( APG_Backup_Log::CRON_HOOK, array( 'APG_Backup_Storage', 'clean_temp' ) );
		if ( ! wp_next_scheduled( APG_Backup_Log::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', APG_Backup_Log::CRON_HOOK );
		}

		if ( is_admin() ) {
			APG_Backup_Admin::instance()->run();
		}
	}

	/**
	 * Updates the tables and the folder after the plugin is updated: an update does not run the
	 * activation hook.
	 *
	 * @return void
	 */
	public function maybe_upgrade() {
		// The tables follow APG_BACKUP_ESQUEMA, not the version of the plugin: the version only
		// changes on a release, the tables may change between two.
		if ( (int) get_site_option( 'apg_backup_esquema' ) === APG_BACKUP_ESQUEMA && get_site_option( 'apg_backup_version' ) === APG_BACKUP_VERSION ) {
			return;
		}
		// One request at a time: right after an update several arrive at once, and each one emptied
		// the emergency folder that another was filling, until one of them died with a fatal error.
		// The others go on without waiting. Only "0" means taken: a server without named locks
		// answers nothing, and there the upgrade has to run all the same.
		global $wpdb;
		$lock = 'apg_backup_upgrade_' . md5( DB_NAME . $wpdb->base_prefix );
		if ( '0' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
			return;
		}
		try {
			$this->upgrade();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
		}
	}

	/**
	 * What maybe_upgrade() does, under its lock.
	 *
	 * @return void
	 */
	private function upgrade() {
		$from = (int) get_site_option( 'apg_backup_esquema' );
		APG_Backup_Log::install();
		APG_Backup_State::install();
		APG_Backup_Catalogo::install();
		// Schema 4: the backups are a mirror with its history (D-024). The catalogue of the packs
		// of objects of the development versions before it is of no use any more.
		if ( $from > 0 && $from < 4 ) {
			APG_Backup_Catalogo::drop_old();
		}
		// Schema 7: every backup of the last 48 hours and then one a day, instead of the latest 200.
		// Before the next one, which saves every setting and would make this one look done.
		if ( $from > 0 && $from < 7 ) {
			APG_Backup_Settings::thin_retention();
		}
		// Schema 8: with or without encryption, chosen in each destination.
		if ( $from > 0 && $from < 8 ) {
			APG_Backup_Destinos::choose_clear();
		}
		// Schema 6: the default retention reaches a whole year back.
		if ( $from > 0 && $from < 6 ) {
			APG_Backup_Settings::raise_retention();
		}
		APG_Backup_Storage::prepare();
		APG_Backup_Emergencia::install( true );
		// What other versions left on the disk goes at the end of the next job, not a day later.
		APG_Backup_State::delete( 'tidy' );
		update_site_option( 'apg_backup_version', APG_BACKUP_VERSION );
		update_site_option( 'apg_backup_esquema', APG_BACKUP_ESQUEMA );
	}
}
