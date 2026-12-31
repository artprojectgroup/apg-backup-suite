<?php
/*
Plugin Name: APG Backup Suite
Version: 0.3.1
Plugin URI: https://wordpress.org/plugins/apg-backup-suite/
Description: Truly incremental backups of files and database to a folder of the server, FTP, Google Drive, Dropbox or Amazon S3, with an emergency restorer that works even when WordPress does not start.
Author URI: https://artprojectgroup.es/
Author: Art Project Group
License: GNU General Public License v3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html
Requires at least: 6.6
Requires PHP: 7.4
Text Domain: apg-backup-suite
Domain Path: /languages

@package APG_Backup_Suite
@category Core
@author Art Project Group
*/

// You should not access this file directly.
defined( 'ABSPATH' ) || exit;

// Define constants.
define( 'APG_BACKUP_DIRECCION', plugin_basename( __FILE__ ) );
define( 'APG_BACKUP_VERSION', '0.3.1' );
// Version of the tables and working files of the plugin. The plugin version does not change until
// a release, so updates of the tables follow this number instead: raise it whenever a table changes.
define( 'APG_BACKUP_ESQUEMA', 8 );
define( 'APG_BACKUP_FILE', __FILE__ );
define( 'APG_BACKUP_PATH', plugin_dir_path( __FILE__ ) );
define( 'APG_BACKUP_URL', plugin_dir_url( __FILE__ ) );

/**
 * Version of a stylesheet or script of the plugin: the version of the plugin and the time the
 * file last changed, so a browser never keeps an old copy after an update.
 *
 * @param string $file Path inside the plugin.
 * @return string
 */
function apg_backup_version_de( $file ) {
	$time = @filemtime( APG_BACKUP_PATH . ltrim( $file, '/' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing file keeps the version alone.

	return APG_BACKUP_VERSION . ( $time ? '.' . $time : '' );
}

/**
 * Points the translation loader at the bundled languages folder (WordPress 6.6+).
 *
 * @param string $path   Resolved language directory, or '' when none was found.
 * @param string $domain Text domain being loaded.
 * @return string
 */
function apg_backup_lang_dir_for_domain( $path, $domain ) {
	if ( 'apg-backup-suite' === $domain && ( ! $path || untrailingslashit( $path ) === untrailingslashit( APG_BACKUP_PATH ) ) ) {
		return APG_BACKUP_PATH . 'languages/';
	}
	return $path;
}
add_filter( 'lang_dir_for_domain', 'apg_backup_lang_dir_for_domain', 10, 2 );

/**
 * Spanish for the other languages of Spain and the Spanish of other countries, as long as there is
 * no translation of their own: a website in Catalan got its e-mails and screens in English.
 *
 * @param string $file   File of the translation.
 * @param string $domain Text domain being loaded.
 * @return string
 */
function apg_backup_lang_fallback( $file, $domain ) {
	if ( 'apg-backup-suite' !== $domain || ! preg_match( '/apg-backup-suite-(ca|gl|eu|ast|arg|oci|bal|es)(_\w+)?\.(mo|l10n\.php)$/', (string) $file ) || is_file( $file ) || is_file( preg_replace( '/\.mo$/', '.l10n.php', $file ) ) ) {
		return $file;
	}
	return APG_BACKUP_PATH . 'languages/apg-backup-suite-es_ES.mo';
}
add_filter( 'load_textdomain_mofile', 'apg_backup_lang_fallback', 10, 2 );

/**
 * Language the texts of this plugin are being shown in. Not determine_locale(): another plugin
 * can change it while the screen, already translated, stays in its language.
 *
 * @return string
 */
function apg_backup_screen_locale() {
	/* translators: do not translate the words: write the code of the language of this translation, such as es_ES. */
	$locale = _x( 'en_US', 'code of the language of this translation', 'apg-backup-suite' );
	return 'en_US' === $locale ? determine_locale() : $locale;
}

/**
 * Answers the AJAX requests of the screens in the language of the screen. Some plugins of
 * languages change the locale of the requests to admin-ajax.php, and on a real site a window in
 * Spanish showed its result in English. Switching the locale is not enough: WordPress has one
 * current locale for everybody, and those plugins, or any translation loaded later, change it
 * back. The texts of this plugin are taken from its own file (apg_backup_ajax_text()).
 *
 * @return void
 */
function apg_backup_ajax_locale() {
	global $apg_backup_ajax_translations;
	$apg_backup_ajax_translations = null;
	// phpcs:disable WordPress.Security.NonceVerification -- Only chooses the language of the answer, among those of the plugin.
	if ( ! wp_doing_ajax() || ! isset( $_GET['apg_backup_locale'], $_REQUEST['action'] ) || ! is_string( $_GET['apg_backup_locale'] ) || ! is_string( $_REQUEST['action'] ) || 0 !== strpos( sanitize_key( $_REQUEST['action'] ), 'apg_backup_' ) ) {
		return;
	}
	$locale = sanitize_locale_name( sanitize_text_field( wp_unslash( $_GET['apg_backup_locale'] ) ) );
	// phpcs:enable
	$same = determine_locale() === $locale;
	if ( 'en_US' !== $locale ) {
		$translations = new WP_Translation_Controller();
		$loaded       = false;
		foreach ( array( APG_BACKUP_PATH . 'languages/', WP_LANG_DIR . '/plugins/' ) as $folder ) {
			foreach ( array( '.l10n.php', '.mo' ) as $extension ) {
				$file = $folder . 'apg-backup-suite-' . $locale . $extension;
				if ( ! $loaded && is_file( $file ) ) {
					$loaded = $translations->load_file( $file, 'apg-backup-suite', $locale );
				}
			}
		}
		if ( ! $loaded ) {
			return;
		}
		$apg_backup_ajax_translations = array( $translations, $locale, $same );
	}
	if ( ! $same ) {
		switch_to_locale( $locale );
	}
}
add_action( 'admin_init', 'apg_backup_ajax_locale', 0 );

/**
 * A text of this plugin in the language of the screen, during its AJAX requests.
 *
 * @param string   $translation What WordPress found.
 * @param string[] $texts       Original text, or its singular and plural.
 * @param string   $context     Context.
 * @param int      $number      Number, for a plural.
 * @return string
 */
function apg_backup_ajax_text( $translation, array $texts, $context = '', $number = 1 ) {
	global $apg_backup_ajax_translations;
	// In the same language, what WordPress found is kept: it can be a translation of the user.
	if ( ! $apg_backup_ajax_translations || ( $apg_backup_ajax_translations[2] && ! in_array( $translation, $texts, true ) ) ) {
		return $translation;
	}
	list( $translations, $locale ) = $apg_backup_ajax_translations;

	$own = isset( $texts[1] )
		? $translations->translate_plural( $texts, (int) $number, (string) $context, 'apg-backup-suite', $locale )
		: $translations->translate( $texts[0], (string) $context, 'apg-backup-suite', $locale );
	return false === $own ? $translation : $own;
}
// Before the white label, which changes the name in the text already translated.
add_filter(
	'gettext_apg-backup-suite',
	function ( $translation, $text ) {
		return apg_backup_ajax_text( $translation, array( $text ) );
	},
	0,
	2
);
add_filter(
	'gettext_with_context_apg-backup-suite',
	function ( $translation, $text, $context ) {
		return apg_backup_ajax_text( $translation, array( $text ), $context );
	},
	0,
	3
);
add_filter(
	'ngettext_apg-backup-suite',
	function ( $translation, $single, $plural, $number ) {
		return apg_backup_ajax_text( $translation, array( $single, $plural ), '', $number );
	},
	0,
	4
);
add_filter(
	'ngettext_with_context_apg-backup-suite',
	function ( $translation, $single, $plural, $number, $context ) {
		return apg_backup_ajax_text( $translation, array( $single, $plural ), $context, $number );
	},
	0,
	5
);

/*
 * Network-wide settings. Declared global on purpose: WordPress is not always loaded at global
 * scope (WP-CLI, the activation sandbox), and a file-scope variable would then be local and the
 * code that reads it would see nothing.
 */
global $apg_backup_settings;
$apg_backup_settings = get_site_option( 'apg_backup_settings', array() );
if ( ! is_array( $apg_backup_settings ) ) {
	$apg_backup_settings = array();
}

// Engine: plain PHP, no WordPress. The emergency restorer loads these same files.
require_once APG_BACKUP_PATH . 'includes/motor/cargador.php';

// Encryption of the stored secrets, links of Art Project Group and assets.
// The key shared by the plugins of APG, before the encryption that uses it.
require_once APG_BACKUP_PATH . 'includes/admin/clave-compartida.php';
require_once APG_BACKUP_PATH . 'includes/admin/cifrado.php';
require_once APG_BACKUP_PATH . 'includes/admin/funciones-apg.php';

// WordPress side.
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-textos.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-settings.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-storage.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-escritura.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-proteccion.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-barra.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-habilidades.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-log.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-state.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-runner.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-catalogo.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-compacta.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-fuentes.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-destinos.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-espejo.php';
require_once APG_BACKUP_PATH . 'includes/clases/fases/class-apg-backup-fase-preparar.php';
require_once APG_BACKUP_PATH . 'includes/clases/fases/class-apg-backup-fase-escanear.php';
require_once APG_BACKUP_PATH . 'includes/clases/fases/class-apg-backup-fase-archivos.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-tablas.php';
require_once APG_BACKUP_PATH . 'includes/clases/fases/class-apg-backup-fase-bd.php';
require_once APG_BACKUP_PATH . 'includes/clases/fases/class-apg-backup-fase-cerrar.php';
require_once APG_BACKUP_PATH . 'includes/clases/fases/class-apg-backup-fase-retener.php';
require_once APG_BACKUP_PATH . 'includes/clases/fases/class-apg-backup-fase-siguiente.php';
require_once APG_BACKUP_PATH . 'includes/clases/fases/class-apg-backup-fase-r-siguiente.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-retencion.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-regenerables.php';
require_once APG_BACKUP_PATH . 'includes/clases/fases/class-apg-backup-fase-liberar.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-programador.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-cron.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-copias.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-antes-actualizar.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-emergencia.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-informes.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-diagnostico.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-health.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-restauracion.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-vecinos.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-relevo.php';
require_once APG_BACKUP_PATH . 'includes/clases/relevo/class-apg-backup-relevo-updraft.php';
require_once APG_BACKUP_PATH . 'includes/clases/relevo/class-apg-backup-relevo-origen.php';
foreach ( array( 'wpvivid', 'duplicator', 'backuply', 'akeeba', 'backupbuddy', 'mywpbackup', 'snapshot', 'backwpup', 'ai1wm', 'totalupkeep', 'backupmigration', 'backupguard', 'jetbackup', 'xcloner', 'everest', 'wpstaging', 'primemover', 'wptc', 'backupwordpress', 'wpdbbackup' ) as $apg_backup_origen ) {
	require_once APG_BACKUP_PATH . 'includes/clases/relevo/class-apg-backup-relevo-' . $apg_backup_origen . '.php';
}
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-exportacion.php';
require_once APG_BACKUP_PATH . 'includes/clases/fases/class-apg-backup-fase-exportar.php';
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-prueba.php';
require_once APG_BACKUP_PATH . 'includes/clases/fases/class-apg-backup-fase-verificar.php';
foreach ( array( 'preparar', 'comparar', 'archivos', 'tablas', 'sitio', 'cerrar' ) as $apg_backup_fase ) {
	require_once APG_BACKUP_PATH . 'includes/clases/fases/class-apg-backup-fase-r-' . $apg_backup_fase . '.php';
}
unset( $apg_backup_fase );
require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup.php';
if ( is_admin() ) {
	require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-admin.php';
	require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-help.php';
	require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-admin-copias.php';
	require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-admin-destinos.php';
	require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-admin-actividad.php';
	require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-admin-ajustes.php';
	require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-admin-inicio.php';
	require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-admin-asistente.php';
	require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-admin-exportar.php';
}

// The limit of the license route of every APG plugin counts the visitor behind the proxy set
// in the Security tab, not the CDN in front of the site. With no proxy header chosen there, the
// route finds the visitor on its own (own network and Cloudflare): that answer stays.
add_filter(
	'apg_plugin_ip_cliente',
	static function ( $ip ) {
		return '' === (string) APG_Backup_Settings::get( 'proxy_header' ) ? $ip : APG_Backup_Settings::client_ip();
	}
);

/**
 * Capability that manages the backups: the super admin on a network, an administrator on a
 * single site. A backup holds every site of the network, so no site administrator sees it.
 *
 * @return string
 */
function apg_backup_capacidad() {
	return is_multisite() ? 'manage_network_options' : 'manage_options';
}

/**
 * Capability needed to do something with the backups: view, run, restore or download.
 *
 * The full version gives each one to other roles too (permissions by role, through
 * user_has_cap); the free one leaves everything to the administrators.
 *
 * @param string $what view, run, restore or download.
 * @return string
 */
function apg_backup_capacidad_de( $what ) {
	$capacidad = apg_backup_capacidad();
	return $capacidad;
}

/**
 * Whether the current user may do something with the backups: view, run, restore or download.
 * The administrators always may.
 *
 * @param string $what view, run, restore or download.
 * @return bool
 */
function apg_backup_puede( $what ) {
	return current_user_can( apg_backup_capacidad_de( $what ) );
}

/**
 * Sets the plugin up on activation.
 *
 * @return void
 */
function apg_backup_activacion() {
	$en_red = false;
	if ( is_multisite() && ! $en_red ) {
		deactivate_plugins( plugin_basename( __FILE__ ), true, true );
		wp_die( esc_html__( 'This version of APG Backup Suite works on single websites, not on networks.', 'apg-backup-suite' ), '', array( 'back_link' => true ) );
	}
	APG_Backup_Log::install();
	APG_Backup_State::install();
	APG_Backup_Catalogo::install();
	APG_Backup_Storage::prepare();
	APG_Backup_Proteccion::mu_sync();
	update_site_option( 'apg_backup_version', APG_BACKUP_VERSION );
	// Whoever comes from another backup plugin (UpdraftPlus…) brings its settings (D-019).
	APG_Backup_Relevo::on_activation();
}
register_activation_hook( __FILE__, 'apg_backup_activacion' );

/**
 * Stops the scheduled tasks on deactivation. Nothing is deleted: that is uninstall.php.
 *
 * @return void
 */
function apg_backup_desactivacion() {
	wp_clear_scheduled_hook( 'apg_backup_programada' );
	wp_clear_scheduled_hook( 'apg_backup_paso' );
	wp_clear_scheduled_hook( 'apg_backup_limpia_registro' );
	wp_clear_scheduled_hook( APG_Backup_Relevo::CRON_HOOK );
	APG_Backup_Proteccion::mu_remove();
}
register_deactivation_hook( __FILE__, 'apg_backup_desactivacion' );

/**
 * Boots the plugin once every plugin has been loaded.
 *
 * @return void
 */
function apg_backup_inicia() {
	APG_Backup_Destinos::oauth_boot();
	APG_Backup::instance()->run();
}
add_action( 'plugins_loaded', 'apg_backup_inicia' );

/**
 * MainWP (child side): only while the MainWP Child is active.
 *
 * @return void
 */
function apg_backup_carga_mainwp() {
	if ( defined( 'MAINWP_CHILD_FILE' ) || class_exists( 'MainWP\Child\MainWP_Child', false ) ) {
		require_once APG_BACKUP_PATH . 'includes/integraciones/class-apg-backup-mainwp.php';
		APG_Backup_MainWP::hooks();
	}
}
add_action( 'plugins_loaded', 'apg_backup_carga_mainwp' );
