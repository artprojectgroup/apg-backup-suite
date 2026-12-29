<?php
/**
 * Removes the settings, scheduled tasks and working folder of the plugin.
 *
 * The tables of the plugin (activity, catalogue of the destination) are kept unless the network
 * administrator asked to remove all data (Settings tab): reinstalling the plugin picks the history
 * up again. The backups themselves, on their destinations, are never touched: they belong to the
 * owner of the website, and deleting the plugin must not delete the only copy of a site.
 *
 * @package APG_Backup_Suite
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;


$apg_backup_ajustes = get_site_option( 'apg_backup_settings', array() );
$apg_backup_borrar  = is_array( $apg_backup_ajustes ) && ! empty( $apg_backup_ajustes['remove_data'] );

// The working folder: temporary files and the emergency restorer (its configuration holds the
// destination, encrypted: it goes with the plugin).
require_once __DIR__ . '/includes/clases/class-apg-backup-storage.php';
APG_Backup_Storage::destroy();

// wp-content/apg-claves/ is NOT deleted, on purpose: the key of the website is shared by every
// plugin of Art Project Group (includes/admin/clave-compartida.php), and deleting it with this
// one leaves unreadable the secrets of the others. Do not "fix" this.

// Network options: settings, destinations and their secrets, passphrase, keys.
foreach ( array(
	'apg_backup_settings',
	'apg_backup_version',
	'apg_backup_esquema',
	'apg_backup_carpeta',
	'apg_backup_clave_disparo',
	'apg_backup_destinos',
	'apg_backup_frase',
	'apg_backup_emergencia',
	'apg_backup_emergencia_entrada',
	'apg_backup_emergencia_enviada',
	'apg_backup_ultima_ok',
	'apg_backup_fallo_avisado',
	'apg_backup_relevo',
	'apg_backup_resumen',
	'apg_backup_wizard',
	'apg_backup_claves_migradas',
) as $apg_backup_opcion ) {
	delete_site_option( $apg_backup_opcion );
}


// Options and transients by prefix: on the network and on the main site (or the single website).
$apg_backup_prefijos = array( 'apg_backup_', '_site_transient_apg_backup_', '_site_transient_timeout_apg_backup_', '_transient_apg_backup_', '_transient_timeout_apg_backup_' );
if ( is_multisite() ) {
	foreach ( $apg_backup_prefijos as $apg_backup_prefijo ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Removing the plugin's own options by prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $apg_backup_prefijo ) . '%' ) );
	}
}
$apg_backup_opciones = is_multisite() ? $wpdb->get_blog_prefix( get_main_site_id() ) . 'options' : $wpdb->options;
foreach ( $apg_backup_prefijos as $apg_backup_prefijo ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own options by prefix.
	$wpdb->query( $wpdb->prepare( "DELETE FROM `{$apg_backup_opciones}` WHERE option_name LIKE %s OR option_name IN ( %s, %s )", $wpdb->esc_like( $apg_backup_prefijo ) . '%', 'external_updates-apg-backup-suite', 'apg_actualizador_limpio_apg-backup-suite' ) );
}

// Work tables of a restore that never finished: copies of tables, never the tables of a site.
foreach ( array( $wpdb->base_prefix . 'apgbr_', $wpdb->base_prefix . 'apgbo_', 'apgbe_', 'apgbo_', 'apgbs_' ) as $apg_backup_prefijo ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Listing the plugin's own work tables.
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $apg_backup_prefijo ) . '%' ) ) as $apg_backup_tabla ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own work tables.
		$wpdb->query( "DROP TABLE IF EXISTS `{$apg_backup_tabla}`" );
	}
}

// The tables of the plugin, only when asked to remove all data.
if ( $apg_backup_borrar ) {
	foreach ( array( 'log', 'state', 'mirror', 'moves', 'objects', 'files', 'chunks' ) as $apg_backup_tabla ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own tables.
		$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->base_prefix}apg_backup_{$apg_backup_tabla}`" );
	}
}

$apg_backup_eventos = array( 'apg_backup_programada', 'apg_backup_paso', 'apg_backup_limpia_registro', 'apg_backup_relevo_comprobar' );
foreach ( $apg_backup_eventos as $apg_backup_evento ) {
	wp_clear_scheduled_hook( $apg_backup_evento );
}

// The must-use plugin of the light steps.
$apg_backup_mu = trailingslashit( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins' ) . 'apg-backup-suite-ligero.php';
if ( file_exists( $apg_backup_mu ) && false !== strpos( (string) file_get_contents( $apg_backup_mu ), 'APG Backup Suite - light steps' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
	wp_delete_file( $apg_backup_mu );
}

wp_cache_flush();
