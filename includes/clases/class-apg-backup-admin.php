<?php
/**
 * Screens of the plugin.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Menu, settings screen and the handler that saves it. On a network the screens live in the
 * network administration; on a single site, in its administration.
 */
final class APG_Backup_Admin {

	/**
	 * Slug of the main screen.
	 */
	const PAGE = 'apg-backup-suite';

	/**
	 * Transient of the notice of the next screen, per user.
	 */
	const NOTICE_TRANSIENT = 'apg_backup_aviso_';

	/**
	 * Hook suffix of the page.
	 *
	 * @var string
	 */
	public $hook_suffix = '';

	/**
	 * Instance.
	 *
	 * @var APG_Backup_Admin|null
	 */
	private static $instance = null;

	/**
	 * The instance.
	 *
	 * @return APG_Backup_Admin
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
		add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_apg_backup_save_settings', array( $this, 'save_settings' ) );
		add_action( 'admin_post_apg_backup_regenerate_emergency', array( $this, 'regenerate_emergency' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		APG_Backup_Admin_Copias::hooks();
		APG_Backup_Admin_Actividad::hooks();
		APG_Backup_Admin_Exportar::hooks();
		APG_Backup_Admin_Destinos::hooks();
		APG_Backup_Admin_Asistente::hooks();
		APG_Backup_Admin_Inicio::hooks();
	}

	/**
	 * Text of a message or an error code, for the screens.
	 *
	 * @param string $code     Code.
	 * @param string $fallback Text when the code is not known.
	 * @return string
	 */
	public static function error_text( $code, $fallback ) {
		return APG_Backup_Textos::error( $code, $fallback );
	}

	/**
	 * Tabs of the page.
	 *
	 * @return array Slug => name.
	 */
	public static function tabs() {
		$tabs = array();
		foreach ( self::side_menu() as $group ) {
			foreach ( $group['items'] as $tab => $item ) {
				$tabs[ $tab ] = $item[0];
			}
		}
		return $tabs;
	}

	/**
	 * Side menu: the screens in groups, each with its name and its Dashicon.
	 *
	 * @return array List of array( label, items => slug => array( name, icon ) ).
	 */
	public static function side_menu() {
		// The sections of the settings fill the menu: also when only this class is loaded (WP-CLI,
		// code that asks for the address of a tab).
		require_once __DIR__ . '/class-apg-backup-admin-ajustes.php';
		$settings = array(
			'destinations' => array( __( 'Destinations', 'apg-backup-suite' ), 'cloud-upload' ),
		);
		foreach ( APG_Backup_Admin_Ajustes::sections() as $tab => $section ) {
			$settings[ $tab ] = $section;
		}
		// Another role than the administrators (permissions by role): only the backups and the activity.
		if ( ! current_user_can( apg_backup_capacidad() ) ) {
			return array(
				array(
					'label' => __( 'Backups', 'apg-backup-suite' ),
					'items' => array(
						'home'     => array( __( 'Home', 'apg-backup-suite' ), 'dashboard' ),
						'backups'  => array( __( 'Backups', 'apg-backup-suite' ), 'backup' ),
						'activity' => array( __( 'Activity', 'apg-backup-suite' ), 'list-view' ),
					),
				),
			);
		}
		return array(
			array(
				'label' => __( 'Backups', 'apg-backup-suite' ),
				'items' => array(
					'home'     => array( __( 'Home', 'apg-backup-suite' ), 'dashboard' ),
					'backups'  => array( __( 'Backups', 'apg-backup-suite' ), 'backup' ),
					'activity' => array( __( 'Activity', 'apg-backup-suite' ), 'list-view' ),
				),
			),
			array(
				'label' => __( 'Settings', 'apg-backup-suite' ),
				'items' => $settings,
			),
		);
	}

	/**
	 * Address of a tab of the page.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args Query arguments.
	 * @return string
	 */
	public static function url( $tab = 'backups', array $args = array() ) {
		$base = is_multisite() ? network_admin_url( 'settings.php' ) : admin_url( 'options-general.php' );
		return add_query_arg(
			array_merge(
				array(
					'page' => self::PAGE,
					'tab'  => $tab,
				),
				$args
			),
			$base
		);
	}

	/**
	 * Leaves a notice for the next screen of the current user and goes to a tab.
	 *
	 * @param string $tab  Tab.
	 * @param string $code Code of the notice (see APG_Backup_Textos), or ''.
	 * @param array  $args Query arguments.
	 * @return void
	 */
	public static function redirect( $tab, $code = '', array $args = array() ) {
		if ( '' !== $code ) {
			set_site_transient( self::NOTICE_TRANSIENT . get_current_user_id(), $code, MINUTE_IN_SECONDS );
		}
		// Back to the part of the tab where the form was (its sub-menu, ?sec=…), not to the first.
		if ( ! isset( $args['sec'] ) ) {
			$from = (string) wp_parse_url( (string) wp_get_referer(), PHP_URL_QUERY );
			parse_str( $from, $query );
			if ( isset( $query['tab'], $query['sec'] ) && $tab === $query['tab'] && is_string( $query['sec'] ) && '' !== sanitize_key( $query['sec'] ) ) {
				$args['sec'] = sanitize_key( $query['sec'] );
			}
		}
		wp_safe_redirect( self::url( $tab, $args ) );
		exit;
	}

	/**
	 * Shows, once, the notice left for the current user.
	 *
	 * @return void
	 */
	private function render_saved_notice() {
		$key  = self::NOTICE_TRANSIENT . get_current_user_id();
		$code = get_site_transient( $key );
		if ( ! $code ) {
			return;
		}
		delete_site_transient( $key );

		$text = APG_Backup_Textos::error( (string) $code, '' );
		if ( '' === $text ) {
			return;
		}
		$ok = in_array( $code, array( 'saved', 'log_cleared', 'updraft_started', 'updraft_started_now', 'import_started', 'import_started_now', 'import_deleted', 'test_started', 'export_started', 'export_deleted', 'key_created', 'receiving_stopped', 'migration_started', 'started', 'restore_started', 'restore_started_now', 'cancelled', 'resynced', 'free_started', 'free_queued', 'dest_saved', 'dest_deleted', 'phrase', 'phrase_partial', 'phrase_removed', 'phrase_retired', 'phrase_again', 'phrase_restored', 'key_changed', 'emergency_sent', 'oauth_connected', 'host_key_saved', 'note_saved', 'settings_imported', 'import_fetch_started', 'staging_started', 'staging_undone', 'staging_sync_on', 'staging_sync_off', 'wizard_destination', 'external_db_saved', 'external_db_deleted', 'replace_preview_started', 'replace_started', 'pull_key_created', 'pull_key_stopped', 'pull_started' ), true );
		echo '<div class="notice ' . esc_attr( $ok ? 'notice-success' : 'notice-warning' ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Adds the page: Network Admin > Settings on a network, Settings on a single website.
	 *
	 * @return void
	 */
	public function menu() {
		$this->hook_suffix = (string) add_submenu_page(
			is_multisite() ? 'settings.php' : 'options-general.php',
			__( 'APG Backup Suite', 'apg-backup-suite' ),
			__( 'APG Backup Suite', 'apg-backup-suite' ),
			apg_backup_capacidad_de( 'view' ),
			self::PAGE,
			array( $this, 'render_page' )
		);

		// The native Help tab of WordPress explains the current tab.
		if ( '' !== $this->hook_suffix ) {
			add_action( 'load-' . $this->hook_suffix, array( 'APG_Backup_Help', 'add_tabs' ) );
		}
	}

	/**
	 * Current tab.
	 *
	 * @return string
	 */
	public static function current_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'home'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation.
		// The old single Settings tab (links in e-mails, bookmarks) opens its first section.
		if ( 'settings' === $tab ) {
			$tab = 'schedule';
		}
		// The assistant is a screen of its own, not in the menu: Home opens it.
		if ( 'wizard' === $tab && current_user_can( apg_backup_capacidad() ) ) {
			return $tab;
		}
		return isset( self::tabs()[ $tab ] ) ? $tab : 'home';
	}

	/**
	 * Outputs the page.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! apg_backup_puede( 'view' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'apg-backup-suite' ), 403 );
		}
		global $apg_backup;

		$tab   = self::current_tab();
		$marca = false;
		?>
		<div class="wrap apg-backup<?php echo $marca ? ' apg-backup-marca' : ''; ?>">
			<?php // The same head as APG Multisite Suite and WPOptimizing: the title, then the notices. ?>
			<h1 class="wp-heading-inline"><?php esc_html_e( 'APG Backup Suite Options', 'apg-backup-suite' ); ?></h1>
			<hr class="wp-header-end" />
			<?php $this->render_saved_notice(); ?>
			<p><?php esc_html_e( 'Truly incremental backups of files and database: only what changed is copied, and you restore the whole website or just a plugin, a table or a site of the network.', 'apg-backup-suite' ); ?></p>
			<?php // The info box is a column on the right, as in WPOptimizing, and goes under the content on a phone. ?>
			<div class="apg-backup-page">
			<?php if ( ! $marca ) : ?>
			<aside class="apg-backup-aside"><?php require APG_BACKUP_PATH . 'includes/cuadro-informacion.php'; ?></aside>
			<?php endif; ?>
			<div id="formulario">
				<?php if ( ! $marca ) : ?>
				<div class="cabecera"><a href="<?php echo esc_url( apg_backup_enlace( 'plugin_url' ) ); ?>" title="<?php echo esc_attr( $apg_backup['plugin'] ); ?>" target="_blank"><img src="<?php echo esc_url( APG_BACKUP_URL . 'assets/images/cabecera.jpg' ); ?>" class="imagen" alt="<?php echo esc_attr( $apg_backup['plugin'] ); ?>" /></a></div>
					<?php
				endif;
				?>
				<?php
				?>
				<?php if ( APG_Backup_Destinos::secrets_lost() ) : ?>
					<div class="notice notice-error inline"><p><?php esc_html_e( 'The passwords, keys and passphrase saved can no longer be read: the secret keys of wp-config.php changed, or the key file wp-content/apg-claves/claves.php is missing. If you can put that file back, everything comes back with it. If not, in Destinations, enter again first the password of each destination and then the passphrase: the backups already made are not affected.', 'apg-backup-suite' ); ?></p></div>
				<?php endif; ?>
				<div class="apg-backup-layout">
					<?php
					// The folded menu is drawn folded from the start: applied here, before the menu
					// is painted, it never shows open and then folds on its own.
					wp_print_inline_script_tag( '(function(){var l=document.currentScript&&document.currentScript.parentNode;if(!l){return;}l.classList.add("apg-backup-js");try{if("collapsed"===localStorage.getItem("apgBackupMenu")){l.classList.add("is-collapsed");}}catch(e){}}());' );
					$this->render_tabs( $tab );
					?>
					<div class="apg-backup-content" id="apg-backup-content" tabindex="-1">
						<?php
						if ( 'destinations' === $tab ) {
							APG_Backup_Admin_Destinos::render_tab();
						} elseif ( isset( APG_Backup_Admin_Ajustes::sections()[ $tab ] ) ) {
							APG_Backup_Admin_Ajustes::render( $tab );
						} elseif ( 'activity' === $tab ) {
							APG_Backup_Admin_Actividad::render_tab();
						} elseif ( 'wizard' === $tab ) {
							APG_Backup_Admin_Asistente::render_tab();
						} elseif ( 'home' === $tab ) {
							APG_Backup_Admin_Inicio::render_tab();
						} else {
							APG_Backup_Admin_Copias::render_tab();
						}
						?>
					</div>
				</div>
			</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Outputs the tabs.
	 *
	 * @param string $current Current tab.
	 * @return void
	 */
	private function render_tabs( $current ) {
		$label = '';
		foreach ( self::side_menu() as $group ) {
			if ( isset( $group['items'][ $current ] ) ) {
				$label = $group['items'][ $current ][0];
			}
		}
		// The menu of WPOptimizing: on a computer the screens on the left and a button at the foot
		// that folds them to their icons (remembered); on a phone a dark button with the name of
		// the screen that opens them in a list. Without JavaScript the menu is simply always open.
		echo '<nav class="apg-backup-sidebar" aria-label="' . esc_attr__( 'APG Backup Suite', 'apg-backup-suite' ) . '">';
		echo '<a class="screen-reader-text skip-link" href="#apg-backup-content">' . esc_html__( 'Skip to the content', 'apg-backup-suite' ) . '</a>';
		echo '<button type="button" class="apg-backup-mobile-toggle" aria-expanded="false" aria-controls="apg-backup-menu"><span class="dashicons dashicons-menu" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Menu:', 'apg-backup-suite' ) . ' </span>' . esc_html( $label ) . '</button>';
		echo '<div class="apg-backup-menu" id="apg-backup-menu">';
		foreach ( self::side_menu() as $i => $group ) {
			$label_id = 'apg-backup-nav-' . $i;
			echo '<div class="apg-backup-nav-group"><span class="apg-backup-nav-label" id="' . esc_attr( $label_id ) . '">' . esc_html( $group['label'] ) . '</span><ul aria-labelledby="' . esc_attr( $label_id ) . '">';
			foreach ( $group['items'] as $tab => $item ) {
				printf(
					'<li><a class="%1$s" href="%2$s"%3$s title="%5$s"><span class="dashicons dashicons-%4$s" aria-hidden="true"></span><span class="apg-backup-nav-text">%5$s</span></a></li>',
					esc_attr( 'apg-backup-nav-item' . ( $tab === $current ? ' is-active' : '' ) ),
					esc_url( self::url( $tab ) ),
					$tab === $current ? ' aria-current="page"' : '',
					esc_attr( $item[1] ),
					esc_html( $item[0] )
				);
			}
			echo '</ul></div>';
		}
		echo '</div>';
		echo '<button type="button" class="apg-backup-sidebar-toggle" aria-expanded="true" aria-controls="apg-backup-menu" hidden><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span><span class="apg-backup-nav-text">' . esc_html__( 'Collapse the menu', 'apg-backup-suite' ) . '</span></button>';
		echo '</nav>';
	}

	/**
	 * Loads the script of the page (the stylesheet is loaded by
	 * apg_backup_estilo(), as in every plugin of APG).
	 *
	 * @param string $hook Screen.
	 * @return void
	 */
	public function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'page_apg-backup-suite' ) ) {
			return;
		}
		wp_enqueue_script( 'apg-backup-suite-admin', APG_BACKUP_URL . 'assets/js/admin.js', array(), apg_backup_version_de( 'assets/js/admin.js' ), true );
		wp_localize_script(
			'apg-backup-suite-admin',
			'apgBackup',
			array(
				// With the language of this screen: see apg_backup_ajax_locale().
				'ajax'     => add_query_arg( 'apg_backup_locale', apg_backup_screen_locale(), admin_url( 'admin-ajax.php' ) ),
				'nonce'    => wp_create_nonce( 'apg_backup_admin' ),
				'testing'  => __( 'Testing…', 'apg-backup-suite' ),
				/* translators: %s: name of the destination */
				'tested'   => __( 'Test of "%s"', 'apg-backup-suite' ),
				'no_reply' => __( 'The test got no answer in time: this website does not reach the server of the destination. Check the address, the port and its firewall.', 'apg-backup-suite' ),
				'copied'   => __( 'Copied.', 'apg-backup-suite' ),
				'eye'      => array(
					'show' => __( 'Show what is written', 'apg-backup-suite' ),
					'hide' => __( 'Hide what is written', 'apg-backup-suite' ),
				),
				'menu'     => array(
					'collapse' => __( 'Collapse the menu', 'apg-backup-suite' ),
					'expand'   => __( 'Expand the menu', 'apg-backup-suite' ),
				),
				'upload'   => array(
					'choose' => __( 'Choose a ZIP downloaded from APG Backup Suite.', 'apg-backup-suite' ),
					/* translators: %s: percentage */
					'going'  => __( 'Uploading… %s%%', 'apg-backup-suite' ),
					'done'   => __( 'Uploaded. The page reloads to show it.', 'apg-backup-suite' ),
					'failed' => __( 'The upload stopped: try again, it goes on where it was.', 'apg-backup-suite' ),
				),
				'explorer' => array(
					/* translators: %s: path of a folder */
					'open'     => __( 'Open the folder %s', 'apg-backup-suite' ),
					/* translators: %s: path of a file or folder */
					'choose'   => __( 'Choose %s', 'apg-backup-suite' ),
					/* translators: %s: path of a file or folder */
					'remove'   => __( 'Remove %s', 'apg-backup-suite' ),
					/* translators: %s: number of files */
					'files'    => __( '%s files', 'apg-backup-suite' ),
					'up'       => __( 'Up one folder', 'apg-backup-suite' ),
					'loading'  => __( 'Loading…', 'apg-backup-suite' ),
					'empty'    => __( 'This folder is empty.', 'apg-backup-suite' ),
					'none'     => __( 'Nothing in the backup has that name.', 'apg-backup-suite' ),
					/* translators: %s: number of items */
					'more'     => __( '%s more: open a folder or search to see them.', 'apg-backup-suite' ),
					/* translators: %s: number of items */
					'found'    => __( '%s found.', 'apg-backup-suite' ),
					/* translators: %s: number of items */
					'shown'    => __( '%s items in this folder.', 'apg-backup-suite' ),
					/* translators: %s: number of items */
					'chosen'   => __( '(%s)', 'apg-backup-suite' ),
					'folder'   => __( 'whole folder', 'apg-backup-suite' ),
					/* translators: %s: path of a file */
					'versions' => __( 'Versions of %s', 'apg-backup-suite' ),
					'vbutton'  => __( 'Versions', 'apg-backup-suite' ),
					/* translators: 1: number of backups, 2: total */
					'vlooking' => __( 'Looking in the backups… %1$s of %2$s', 'apg-backup-suite' ),
					/* translators: %s: number of versions */
					'vfound'   => __( '%s versions.', 'apg-backup-suite' ),
					/* translators: 1: number of backups, 2: oldest date, 3: newest date */
					'vrange'   => __( '%1$s backups, from %2$s to %3$s', 'apg-backup-suite' ),
					/* translators: %s: date of the backup */
					'vone'     => __( '1 backup, %s', 'apg-backup-suite' ),
					'vmissing' => __( 'Not in the backup', 'apg-backup-suite' ),
					'vthis'    => __( 'In this backup: tick it above', 'apg-backup-suite' ),
					'vrestore' => __( 'Restore this version', 'apg-backup-suite' ),
					'vunread'  => __( 'A backup could not be read', 'apg-backup-suite' ),
					'same'     => __( 'Same', 'apg-backup-suite' ),
					'changed'  => __( 'Changed', 'apg-backup-suite' ),
					'gone'     => __( 'Not here', 'apg-backup-suite' ),
					'error'    => __( 'The list could not be read. Reload the page.', 'apg-backup-suite' ),
				),
			)
		);
		self::enqueue_selectwoo();
	}

	/**
	 * Nonce field of a form, without an ID.
	 *
	 * @param string $action Action of the nonce.
	 * @return string HTML.
	 */
	public static function nonce( $action ) {
		// wp_nonce_field() gives every nonce the ID _wpnonce: with several forms on one screen
		// the IDs repeat, which breaks the document for assistive technologies. Nothing reads it
		// by its ID, so it goes.
		return str_replace( ' id="_wpnonce"', '', wp_nonce_field( $action, '_wpnonce', true, false ) );
	}

	/**
	 * Searchable selectors (.apg-backup-select) with SelectWoo.
	 *
	 * The network admin rarely has WooCommerce loaded: the copy already registered is used first,
	 * then the one of WooCommerce if it is installed, and only then the copy shipped with the
	 * plugin, so a single SelectWoo is ever loaded. Without JavaScript the native select works.
	 *
	 * @return void
	 */
	public static function enqueue_selectwoo() {
		$woo_js  = WP_PLUGIN_DIR . '/woocommerce/assets/js/selectWoo/selectWoo.full.min.js';
		$woo_css = WP_PLUGIN_DIR . '/woocommerce/assets/css/select2.css';

		if ( ! wp_script_is( 'selectWoo', 'registered' ) && ! wp_script_is( 'select2', 'registered' ) ) {
			if ( file_exists( $woo_js ) ) {
				wp_register_script( 'selectWoo', plugins_url( 'woocommerce/assets/js/selectWoo/selectWoo.full.min.js' ), array( 'jquery' ), '1.0.6', true );
			} else {
				$min = ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) ? '' : '.min';
				wp_register_script( 'selectWoo', APG_BACKUP_URL . 'assets/vendor/selectwoo/selectWoo.full' . $min . '.js', array( 'jquery' ), '1.0.10', true );
			}
		}
		if ( ! wp_style_is( 'select2', 'registered' ) ) {
			if ( file_exists( $woo_css ) ) {
				wp_register_style( 'select2', plugins_url( 'woocommerce/assets/css/select2.css' ), array(), '4.0.3' );
			} else {
				wp_register_style( 'select2', APG_BACKUP_URL . 'assets/vendor/selectwoo/select2.css', array(), '1.0.10' );
			}
		}

		$handle = wp_script_is( 'selectWoo', 'registered' ) ? 'selectWoo' : 'select2';
		wp_enqueue_style( 'select2' );
		wp_enqueue_script( 'apg-backup-selectores', APG_BACKUP_URL . 'assets/js/selectores.js', array( 'jquery', $handle ), apg_backup_version_de( 'assets/js/selectores.js' ), true );
		wp_localize_script(
			'apg-backup-selectores',
			'apg_backup_selectores',
			array(
				'noResults'     => __( 'No matches found', 'apg-backup-suite' ),
				'searching'     => __( 'Searching…', 'apg-backup-suite' ),
				/* translators: %d: number of characters. */
				'inputTooShort' => __( 'Type %d more characters', 'apg-backup-suite' ),
				'removeAll'     => __( 'Remove all', 'apg-backup-suite' ),
				'removeItem'    => __( 'Remove item', 'apg-backup-suite' ),
				'search'        => __( 'Search', 'apg-backup-suite' ),
			)
		);
	}

	/**
	 * Saves the settings screen.
	 *
	 * @return void
	 */
	public function save_settings() {
		if ( ! current_user_can( apg_backup_capacidad() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'apg-backup-suite' ), 403 );
		}
		check_admin_referer( 'apg_backup_save_settings' );

		$input = isset( $_POST['apg_backup'] ) && is_array( $_POST['apg_backup'] ) ? wp_unslash( $_POST['apg_backup'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized key by key in APG_Backup_Settings::sanitize().
		APG_Backup_Settings::save( $input );

		// A form of another tab (the days of the activity) goes back to it.
		$tab = isset( $_POST['apg_backup_tab'] ) ? sanitize_key( wp_unslash( $_POST['apg_backup_tab'] ) ) : 'settings';
		self::redirect( isset( self::tabs()[ $tab ] ) ? $tab : 'settings', 'saved' );
	}

	/**
	 * Replaces the emergency key.
	 *
	 * @return void
	 */
	public function regenerate_emergency() {
		if ( ! current_user_can( apg_backup_capacidad() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'apg-backup-suite' ), 403 );
		}
		check_admin_referer( 'apg_backup_regenerate_emergency' );
		APG_Backup_Emergencia::regenerate();
		// The new key goes by e-mail now, from the button a person pressed, and not later from
		// a screen (where the automatic mail waits an hour after the last one).
		APG_Backup_Emergencia::mail_now();
		self::redirect( 'security', 'key_changed' );
	}

}
