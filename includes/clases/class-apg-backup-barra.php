<?php
/**
 * The menu of the plugin in the toolbar, as UpdraftPlus and WPOptimizing have it: a direct way
 * into each screen from anywhere, the front end included.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Toolbar menu.
 */
class APG_Backup_Barra {

	/**
	 * Id of the parent node.
	 */
	const NODE = 'apg-backup-suite';

	/**
	 * Registers the hooks. Loaded on every request: the toolbar shows on the front end too.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( 'admin_bar_menu', array( __CLASS__, 'menu' ), 100 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'style' ), 100 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'style' ), 100 );
	}

	/**
	 * The menu: the screens the user may open, with the same names and icons as the side menu
	 * of the plugin. Nothing runs from here: every item is a link, and the actions (back up,
	 * restore) stay behind their buttons and confirmations.
	 *
	 * @param WP_Admin_Bar $bar Toolbar.
	 * @return void
	 */
	public static function menu( $bar ) {
		if ( ! apg_backup_puede( 'view' ) ) {
			return;
		}
		// The admin classes are only loaded on the admin screens; the addresses and the menu are there.
		require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-admin.php';

		$bar->add_node(
			array(
				'id'    => self::NODE,
				'title' => '<span class="ab-icon dashicons dashicons-backup" aria-hidden="true"></span><span class="ab-label">' . esc_html__( 'APG Backup Suite', 'apg-backup-suite' ) . '</span>',
				'href'  => APG_Backup_Admin::url( 'home' ),
				'meta'  => array( 'title' => __( 'Backups', 'apg-backup-suite' ) ),
			)
		);

		$items = array();
		foreach ( APG_Backup_Admin::side_menu() as $i => $group ) {
			if ( 0 === $i ) {
				// Home, Backups, Migrate, Test environment and Activity: each its own item.
				$items = $group['items'];
				continue;
			}
			// The settings are many screens: Destinations, and the first of the rest as «Settings».
			foreach ( $group['items'] as $tab => $item ) {
				if ( 'destinations' === $tab ) {
					$items[ $tab ] = $item;
					continue;
				}
				$items[ $tab ] = array( __( 'Settings', 'apg-backup-suite' ), 'admin-generic' );
				break;
			}
		}

		foreach ( $items as $tab => $item ) {
			$bar->add_node(
				array(
					'parent' => self::NODE,
					'id'     => self::NODE . '-' . $tab,
					'title'  => '<span class="ab-icon dashicons dashicons-' . esc_attr( $item[1] ) . '" aria-hidden="true"></span><span class="apg-backup-ab-text">' . esc_html( $item[0] ) . '</span>',
					'href'   => APG_Backup_Admin::url( $tab ),
				)
			);
		}
	}

	/**
	 * The CSS of the menu, on core's own toolbar style, so it loads wherever the toolbar does.
	 *
	 * @return void
	 */
	public static function style() {
		if ( ! is_admin_bar_showing() || ! apg_backup_puede( 'view' ) ) {
			return;
		}
		$top = '#wpadminbar #wp-admin-bar-' . self::NODE;
		$sub = $top . ' .ab-sub-wrapper';
		$css = $top . '>.ab-item .ab-icon.dashicons{font-family:dashicons!important;top:2px;font-size:18px}'
			. $top . '>.ab-item .ab-icon.dashicons::before{font-family:dashicons!important;content:"\f321"}'
			// Rows of the submenu: icon and text centred. !important: the phone toolbar forces .ab-icon to 52x46 / 40px.
			. $sub . ' .ab-item{display:flex;align-items:center;gap:6px}'
			. $sub . ' .ab-icon{flex:0 0 20px;width:20px!important;height:20px!important;margin:0!important;padding:0!important;float:none;top:0;opacity:.85;color:inherit;text-align:center}'
			. $sub . ' .dashicons,' . $sub . ' .dashicons::before{font:18px/20px dashicons!important;width:20px;height:20px}'
			. $sub . '{width:max-content}'
			// Phone: WordPress hides the menus of plugins; this one stays, icon only, its submenu to the right.
			. '@media screen and (max-width:782px){'
			. $top . '{display:block!important;position:relative}'
			. $top . '>.ab-item .ab-label{display:none}'
			. $top . '>.ab-item .ab-icon.dashicons{width:52px;height:46px;top:0;margin:0;font-size:32px;line-height:46px;text-align:center}'
			. $top . '>.ab-item .ab-icon.dashicons::before{font-size:32px;line-height:46px}'
			. $sub . '{left:auto!important;right:0!important}'
			. '}';
		wp_enqueue_style( 'dashicons' );
		wp_add_inline_style( 'admin-bar', $css );
	}
}
