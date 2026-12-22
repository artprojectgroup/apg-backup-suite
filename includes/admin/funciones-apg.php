<?php
/**
 * Admin helpers: links of Art Project Group, settings link and assets.
 *
 * Shared by the full and the free version. What only the full version has (shop, support centre)
 * is inside the premium blocks that bin/genera-lite.py strips; the free version keeps
 * the links of the free plugins of Art Project Group (donation, rating and paid support).
 *
 * @package APG_Backup_Suite
 */

// You should not access this file directly.
defined( 'ABSPATH' ) || exit;

// Define variables. Global on purpose, see the settings in the main plugin file.
global $apg_backup;
$apg_backup = array(
	'plugin'     => 'APG Backup Suite',
	'plugin_uri' => 'apg-backup-suite',
	'plugin_url' => 'https://wordpress.org/plugins/apg-backup-suite/',
	'ajustes'    => 'settings.php?page=apg-backup-suite',
	'puntuacion' => 'https://wordpress.org/support/plugin/apg-backup-suite/reviews/',
	// Every address in Spanish and in English: apg_backup_enlace() picks the one of the reader.
	'enlaces'    => array(
		'web'           => array( 'https://artprojectgroup.es/', 'https://artprojectgroup.com/' ),
		'plugin_url'    => array( 'https://es.wordpress.org/plugins/apg-backup-suite/', 'https://wordpress.org/plugins/apg-backup-suite/' ),
		'documentacion' => array( 'https://artprojectgroup.es/documentacion/apg-backup-suite', 'https://artprojectgroup.com/documentation/apg-backup-suite' ),
		'donacion'      => array( 'https://artprojectgroup.es/tienda/donacion', 'https://artprojectgroup.com/shop/donation' ),
		'soporte'       => array( 'https://artprojectgroup.es/tienda/soporte-tecnico', 'https://artprojectgroup.com/shop/technical-support' ),
	),
);

/**
 * Address of Art Project Group in the language of the person who reads the screen: .es for
 * Spanish, .com for everything else.
 *
 * @param string $clave web, plugin_url, documentacion or soporte.
 * @return string
 */
function apg_backup_enlace( $clave ) {
	global $apg_backup;

	if ( ! isset( $apg_backup['enlaces'][ $clave ] ) ) {
		return '';
	}
	$par = $apg_backup['enlaces'][ $clave ];

	return ( 0 === strpos( get_user_locale(), 'es' ) ) ? $par[0] : $par[1];
}

/**
 * Rating of the plugin on WordPress.org, as stars that link to its reviews. The answer of the
 * WordPress.org API is kept one day.
 *
 * @return string
 */
function apg_backup_puntuacion() {
	global $apg_backup;

	$plugin = get_site_transient( 'apg_backup_puntuacion' );
	if ( false === $plugin ) {
		$respuesta = wp_remote_get( 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=' . rawurlencode( $apg_backup['plugin_uri'] ), array( 'timeout' => 5 ) );
		$plugin    = is_wp_error( $respuesta ) ? array() : (array) json_decode( wp_remote_retrieve_body( $respuesta ), true );
		set_site_transient( 'apg_backup_puntuacion', $plugin, DAY_IN_SECONDS );
	}

	ob_start();
	wp_star_rating(
		array(
			'rating' => isset( $plugin['rating'] ) ? (float) $plugin['rating'] : 0,
			'type'   => 'percent',
			'number' => isset( $plugin['num_ratings'] ) ? (int) $plugin['num_ratings'] : 0,
		)
	);
	$estrellas = (string) ob_get_clean();

	/* translators: %s: plugin name. */
	return '<a href="' . esc_url( $apg_backup['puntuacion'] . '#new-post' ) . '" target="_blank" class="estrellas" title="' . esc_attr( sprintf( __( 'Please, rate %s', 'apg-backup-suite' ), $apg_backup['plugin'] ) ) . '">' . $estrellas . '</a>';
}

/**
 * Adds plugin row links.
 *
 * @param array  $enlaces Links.
 * @param string $archivo Plugin file.
 * @return array
 */
function apg_backup_enlaces( $enlaces, $archivo ) {
	global $apg_backup;

	if ( APG_BACKUP_DIRECCION === $archivo ) {
		$enlaces[] = '<a href="' . esc_url( apg_backup_enlace( 'plugin_url' ) ) . '" target="_blank" title="' . esc_attr( $apg_backup['plugin'] ) . '"><strong class="artprojectgroup">APG</strong></a>';
		$enlaces[] = '<a href="' . esc_url( apg_backup_enlace( 'documentacion' ) ) . '" target="_blank" title="' . esc_attr__( 'Documentation of ', 'apg-backup-suite' ) . esc_attr( $apg_backup['plugin'] ) . '">' . esc_html__( 'Documentation', 'apg-backup-suite' ) . '</a>';
		$enlaces[] = '<a href="https://www.facebook.com/artprojectgroup" title="' . esc_attr__( 'Follow us on ', 'apg-backup-suite' ) . 'Facebook" target="_blank"><span class="genericon genericon-facebook-alt"></span></a> <a href="https://x.com/artprojectgroup" title="' . esc_attr__( 'Follow us on ', 'apg-backup-suite' ) . 'X" target="_blank"><span class="genericon genericon-x-alt"></span></a> <a href="https://es.linkedin.com/in/artprojectgroup" title="' . esc_attr__( 'Follow us on ', 'apg-backup-suite' ) . 'LinkedIn" target="_blank"><span class="genericon genericon-linkedin"></span></a>';
		$enlaces[] = '<a href="https://profiles.wordpress.org/artprojectgroup/" title="' . esc_attr__( 'More plugins on ', 'apg-backup-suite' ) . 'WordPress" target="_blank"><span class="genericon genericon-wordpress"></span></a>';
		$enlaces[] = '<a href="mailto:info@artprojectgroup.es" title="' . esc_attr__( 'Contact us by ', 'apg-backup-suite' ) . 'e-mail"><span class="genericon genericon-mail"></span></a>';
		// The free plugins of Art Project Group ask for a donation and a rating.
		if ( isset( $apg_backup['puntuacion'] ) ) {
			array_unshift( $enlaces, '<a href="' . esc_url( apg_backup_enlace( 'donacion' ) ) . '" target="_blank" title="' . esc_attr__( 'Make a donation by ', 'apg-backup-suite' ) . 'APG"><span class="genericon genericon-cart"></span></a>' );
			$enlaces[] = apg_backup_puntuacion();
		}
	}

	return $enlaces;
}
add_filter( 'plugin_row_meta', 'apg_backup_enlaces', 10, 2 );

/**
 * Adds the settings link in the network plugin list.
 *
 * @param array $enlaces Links.
 * @return array
 */
function apg_backup_enlace_de_ajustes( $enlaces ) {
	global $apg_backup;

	array_unshift(
		$enlaces,
		'<a href="' . esc_url( APG_Backup_Textos::url_backups() ) . '" title="' . esc_attr__( 'Settings of ', 'apg-backup-suite' ) . esc_attr( $apg_backup['plugin'] ) . '">' . esc_html__( 'Settings', 'apg-backup-suite' ) . '</a>'
	);
	// The full version comes with one year in the support centre; the free one links to the
	// technical support that Art Project Group sells.
	$enlaces[] = '<a href="' . esc_url( apg_backup_enlace( 'soporte' ) ) . '" target="_blank" title="' . esc_attr__( 'Support of ', 'apg-backup-suite' ) . esc_attr( $apg_backup['plugin'] ) . '">' . esc_html__( 'Support', 'apg-backup-suite' ) . '</a>';

	return $enlaces;
}
add_filter( 'network_admin_plugin_action_links_' . APG_BACKUP_DIRECCION, 'apg_backup_enlace_de_ajustes' );
add_filter( 'plugin_action_links_' . APG_BACKUP_DIRECCION, 'apg_backup_enlace_de_ajustes' );


/**
 * Colour of the primary buttons of the admin colour scheme of the current user, read from the
 * stylesheet of the scheme (core or added by a plugin).
 *
 * @return string Hex colour.
 */
function apg_backup_color_del_esquema() {
	global $_wp_admin_css_colors;

	$scheme = (string) get_user_option( 'admin_color' );
	$scheme = '' !== $scheme && isset( $_wp_admin_css_colors[ $scheme ] ) ? $scheme : 'fresh';
	$color  = '#2271b1';
	if ( 'fresh' === $scheme || empty( $_wp_admin_css_colors[ $scheme ]->url ) ) {
		return $color;
	}

	$cache = get_site_transient( 'apg_backup_color_' . $scheme );
	if ( is_string( $cache ) && preg_match( '/^#[0-9a-f]{3,6}$/i', $cache ) ) {
		return $cache;
	}

	$url  = (string) strtok( (string) $_wp_admin_css_colors[ $scheme ]->url, '?' );
	$path = 0 === strpos( $url, admin_url() ) ? ABSPATH . 'wp-admin/' . substr( $url, strlen( admin_url() ) ) : ( 0 === strpos( $url, content_url() ) ? WP_CONTENT_DIR . substr( $url, strlen( content_url() ) ) : '' );
	$css  = '' !== $path && is_readable( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local stylesheet.
	if ( preg_match( '/\.wp-core-ui \.button-primary\s*\{[^}]*?background(?:-color)?\s*:\s*(#[0-9a-f]{3,6})/i', $css, $match ) ) {
		$color = $match[1];
	} elseif ( isset( $_wp_admin_css_colors[ $scheme ]->colors[2] ) ) {
		$color = (string) $_wp_admin_css_colors[ $scheme ]->colors[2];
	}
	set_site_transient( 'apg_backup_color_' . $scheme, $color, WEEK_IN_SECONDS );

	return $color;
}

/**
 * Enqueues the admin styles on the plugin screens.
 *
 * @param string $hook_suffix Current admin page.
 * @return void
 */
function apg_backup_estilo( $hook_suffix ) {
	if ( 'plugins.php' !== $hook_suffix && false === strpos( (string) $hook_suffix, 'page_apg-backup-suite' ) ) {
		return;
	}

	wp_enqueue_style( 'apg_backup_hoja_de_estilo', plugins_url( 'assets/css/style.css', APG_BACKUP_DIRECCION ), array(), apg_backup_version_de( 'assets/css/style.css' ) );
	// The colour of the admin colour scheme of the user: the native variable when WordPress
	// defines it, otherwise the colour of the primary buttons of that scheme.
	wp_add_inline_style( 'apg_backup_hoja_de_estilo', ':root{--apg-backup-accent:var(--wp-admin-theme-color,' . apg_backup_color_del_esquema() . ');}' );
}
add_action( 'admin_enqueue_scripts', 'apg_backup_estilo' );
