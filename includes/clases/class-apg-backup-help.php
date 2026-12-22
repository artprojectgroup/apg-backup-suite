<?php
/**
 * Contextual help of the settings page: the native Help tab of WordPress, one panel per tab of
 * the plugin, explaining every section and setting. The full documentation lives on the website
 * and is linked from the sidebar.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds the help panels to the settings screen.
 */
class APG_Backup_Help {

	/**
	 * Adds the panel of the current tab. Hooked to load-{settings page}.
	 *
	 * @return void
	 */
	public static function add_tabs() {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		foreach ( self::get_panels( APG_Backup_Admin::current_tab() ) as $id => $panel ) {
			$screen->add_help_tab(
				array(
					'id'      => 'apg_backup_help_' . $id,
					'title'   => $panel['title'],
					'content' => self::render( $panel['items'] ),
				)
			);
		}

		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'More help', 'apg-backup-suite' ) . '</strong></p>' .
			'<p><a href="' . esc_url( apg_backup_enlace( 'documentacion' ) ) . '" target="_blank">' . esc_html__( 'Full documentation', 'apg-backup-suite' ) . '</a></p>' .
			self::sidebar_support()
		);
	}

	/**
	 * Support in the sidebar: the technical support of Art Project Group, or the support centre
	 * that comes with the full version.
	 *
	 * @return string
	 */
	private static function sidebar_support() {
		$html = '<p><a href="' . esc_url( apg_backup_enlace( 'soporte' ) ) . '" target="_blank">' . esc_html__( 'Technical support', 'apg-backup-suite' ) . '</a></p>';
		return $html;
	}

	/**
	 * Outputs a panel: a lead paragraph and a list of name => explanation, all plain text.
	 *
	 * @param array $items First item: lead text (string). Then name on the screen => explanation.
	 * @return string
	 */
	private static function render( array $items ) {
		$html = '';
		$list = '';
		foreach ( $items as $term => $text ) {
			if ( is_int( $term ) ) {
				$html .= '<p>' . esc_html( $text ) . '</p>';
			} else {
				$list .= '<li><strong>' . esc_html( $term ) . '</strong>: ' . esc_html( $text ) . '</li>';
			}
		}
		return $html . ( '' !== $list ? '<ul>' . $list . '</ul>' : '' );
	}

	/**
	 * The panel of a tab: one per tab, each section or setting by its name on the screen.
	 *
	 * @param string $tab Tab slug (APG_Backup_Admin::tabs()).
	 * @return array Panel ID => array( title, items ).
	 */
	public static function get_panels( $tab ) {
		$panels = self::panels();
		if ( ! isset( $panels[ $tab ] ) ) {
			$tab = 'home';
		}
		return array( $tab => $panels[ $tab ] );
	}

	/**
	 * Every panel.
	 *
	 * @return array Tab => array( title, items ).
	 */
	private static function panels() {
		$panels = array(
			'wizard'        => array(
				'title' => __( 'First steps', 'apg-backup-suite' ),
				'items' => array(
					__( 'Four questions to start backing up; everything can be changed later in Settings. It is offered in Home until the first backup.', 'apg-backup-suite' ),
					__( 'Where the backups go', 'apg-backup-suite' ) => __( 'a folder of this server, added at once, or another destination, whose form opens already chosen.', 'apg-backup-suite' ),
					__( 'How often', 'apg-backup-suite' ) => __( 'one clock for files and database, and the time of day.', 'apg-backup-suite' ),
					__( 'What goes in them', 'apg-backup-suite' ) => __( 'the folders of files; the database always goes.', 'apg-backup-suite' ),
					__( 'How they are protected', 'apg-backup-suite' ) => __( 'in the full version, a passphrase that encrypts the backups. Empty: not encrypted.', 'apg-backup-suite' ),
				),
			),
			'home'          => array(
				'title' => __( 'Home', 'apg-backup-suite' ),
				'items' => array(
					__( 'The state of the backups at a glance: whether something needs your attention, the last and the next backup, how many are kept and the space each destination holds.', 'apg-backup-suite' ),
					__( 'Last backup', 'apg-backup-suite' ) => __( 'when the last one finished and whether it went well.', 'apg-backup-suite' ),
					__( 'Next backup', 'apg-backup-suite' ) => __( 'when the schedule makes the next one.', 'apg-backup-suite' ),
					__( 'Free space', 'apg-backup-suite' ) => __( 'deletes from the destinations the files that are made again by themselves and that older backups still hold. No backup is deleted.', 'apg-backup-suite' ),
					__( 'Backups kept', 'apg-backup-suite' ) => __( 'how many restore points there are now, after the retention.', 'apg-backup-suite' ),
					__( 'Destinations', 'apg-backup-suite' ) => __( 'what the backups of this website take on each destination, after removing repeated data and compressing.', 'apg-backup-suite' ),
					__( 'Latest warnings', 'apg-backup-suite' ) => __( 'the last warnings and errors of the activity.', 'apg-backup-suite' ),
					__( 'Dashboard', 'apg-backup-suite' ) => __( 'the WordPress Dashboard shows a box with the last backup, the next ones and what needs your attention, to whoever can manage the backups.', 'apg-backup-suite' ),
				),
			),
			'backups'       => array(
				'title' => __( 'Backups', 'apg-backup-suite' ),
				'items' => array(
					__( 'Each backup copies only what changed since the last one, and still restores the whole website on its own.', 'apg-backup-suite' ),
					__( 'Back up now', 'apg-backup-suite' ) => __( 'a backup of files and database in the background, so you can leave the page. "Files only" and "Database only" make half of it; "Cancel" stops the one running.', 'apg-backup-suite' ),
					__( 'Backups made', 'apg-backup-suite' ) => __( 'every restore point with its date, content, destination, reason and new data. "Read the list again from the destination" after moving the website, or when the destination holds backups of another installation of it.', 'apg-backup-suite' ),
					__( 'Download…', 'apg-backup-suite' ) => __( 'the website as it was at that backup in one ZIP that opens without the plugin (files in tar.gz, database in SQL). It is kept a day.', 'apg-backup-suite' ),
					__( 'Restore…', 'apg-backup-suite' )  => __( 'opens the backup: everything as it was at that moment, each part from the newest backup that holds it, and the screen says which. Choose all the files of the website, the whole database or both.', 'apg-backup-suite' ),
					__( 'Back up the current state first (recommended)', 'apg-backup-suite' ) => __( 'a backup of now before the restore, so it can be undone.', 'apg-backup-suite' ),
				),
			),
			'activity'      => array(
				'title' => __( 'Activity', 'apg-backup-suite' ),
				'items' => array(
					__( 'What every backup and restore did, newest first, with its warnings and errors. Open a job to see all its steps.', 'apg-backup-suite' ),
					__( 'Filter', 'apg-backup-suite' ) => __( 'by level, by job (backups, restores, outside a job) and by dates, with the entries per page you want.', 'apg-backup-suite' ),
					__( 'Search the activity', 'apg-backup-suite' ) => __( 'finds a word in the messages and their details.', 'apg-backup-suite' ),
					__( 'Export to CSV what is shown', 'apg-backup-suite' ) => __( 'the rows of the filters of now, for a spreadsheet or the support.', 'apg-backup-suite' ),
					__( 'Keeping the activity', 'apg-backup-suite' ) => __( '"Delete the activity older than" so many days, once a day. The activity is never in the backups, so a restore does not erase it.', 'apg-backup-suite' ),
					__( 'Delete all the activity', 'apg-backup-suite' ) => __( 'empties it at once; it cannot be undone.', 'apg-backup-suite' ),
				),
			),
			'destinations'  => array(
				'title' => __( 'Destinations', 'apg-backup-suite' ),
				'items' => array(
					__( 'Where the backups go: one destination, which receives the whole website. Use one folder per website: two websites never share one.', 'apg-backup-suite' ),
					__( 'Add destination', 'apg-backup-suite' ) => __( 'FTP or FTPS (a NAS, a hosting account), Amazon S3, Google Drive, Dropbox or a folder of this server, with a mounted NAS (if the server is lost, so is that copy). Uploads resume where they stopped. To change it, delete it and add another one.', 'apg-backup-suite' ),
					__( 'Save and connect', 'apg-backup-suite' ) => __( 'for Google Drive and Dropbox: takes you to the provider to allow access. The plugin only sees its own folder, and the files go from the website to the cloud directly.', 'apg-backup-suite' ),
					__( 'State', 'apg-backup-suite' ) => __( '"Send the backups here": switched off, the destination keeps its backups but receives no new ones.', 'apg-backup-suite' ),
					__( 'Test', 'apg-backup-suite' )  => __( 'writes, reads and deletes a small file on the destination.', 'apg-backup-suite' ),
					__( 'Delete this destination', 'apg-backup-suite' ) => __( 'removes it from the list; the backups on it are not deleted.', 'apg-backup-suite' ),
				),
			),
			'schedule'      => array(
				'title' => __( 'Schedule', 'apg-backup-suite' ),
				'items' => array(
					__( 'How often a backup of files and database is made. Every backup is a complete restore point, but after the first one only what changed is copied.', 'apg-backup-suite' ),
					__( 'Backups', 'apg-backup-suite' )    => __( 'how often files and database are backed up: daily, weekly or only by hand.', 'apg-backup-suite' ),
					__( 'Start time', 'apg-backup-suite' ) => __( 'daily and longer schedules start at this time, in the time zone of the site.', 'apg-backup-suite' ),
					__( 'Day of the week', 'apg-backup-suite' ) => __( 'for weekly and fortnightly backups, or a week after the last one.', 'apg-backup-suite' ),
					__( 'Before updates', 'apg-backup-suite' ) => __( 'backs up a plugin, theme or WordPress and the database right before it is updated, also from the automatic updates, WP-CLI and MainWP.', 'apg-backup-suite' ),
				),
			),
			'content'       => array(
				'title' => __( 'What to back up', 'apg-backup-suite' ),
				'items' => array(
					__( 'The database is backed up whole, every table of every site, except the tables left out. The files can leave out the core, the configuration or folders.', 'apg-backup-suite' ),
					__( 'Folders', 'apg-backup-suite' ) => __( 'plugins, themes, uploads, other folders of wp-content, wp-config.php and .htaccess, and the core of WordPress.', 'apg-backup-suite' ),
					__( 'Exclude', 'apg-backup-suite' ) => __( 'one per line: a folder or file name, a path inside wp-content or a pattern such as *.log. Files that are made again by themselves (styles and scripts of Avada and WPOptimizing, error_log) are always left out, unless you write them with ! in front.', 'apg-backup-suite' ),
					__( 'Leave out files bigger than', 'apg-backup-suite' ) => __( 'videos, dumps or archives left by other plugins; 0 for no limit. Those left out are listed in the activity.', 'apg-backup-suite' ),
					__( 'Tables left out', 'apg-backup-suite' ) => __( 'not backed up at all, and a restore leaves them as they are.', 'apg-backup-suite' ),
				),
			),
			'retention'     => array(
				'title' => __( 'Retention', 'apg-backup-suite' ),
				'items' => array(
					__( 'The latest backups are kept. The space that no backup uses any more is freed after each backup.', 'apg-backup-suite' ),
					__( 'Latest backups kept', 'apg-backup-suite' ) => __( 'the newest ones, whatever their date.', 'apg-backup-suite' ),
				),
			),
			'notifications' => array(
				'title' => __( 'Reports and alerts', 'apg-backup-suite' ),
				'items' => array(
					__( 'A report by e-mail after a backup or a restore.', 'apg-backup-suite' ),
					__( 'Send to', 'apg-backup-suite' ) => __( 'e-mail addresses separated by commas; empty, the address of the administrator.', 'apg-backup-suite' ),
					__( 'Send', 'apg-backup-suite' )    => __( 'never, only when something fails, or after every backup.', 'apg-backup-suite' ),
				),
			),
			'performance'   => array(
				'title' => __( 'Server load', 'apg-backup-suite' ),
				'items' => array(
					__( 'A backup works in short steps that resume where they stopped, so it never hits the time limits of the host.', 'apg-backup-suite' ),
					__( 'Seconds per step', 'apg-backup-suite' ) => __( 'how long a step works; shorter steps load the server less.', 'apg-backup-suite' ),
					__( 'Low load', 'apg-backup-suite' ) => __( 'a pause between steps.', 'apg-backup-suite' ),
					__( 'Light steps', 'apg-backup-suite' ) => __( 'the steps load only this plugin, with a small must-use plugin that does nothing in any other request.', 'apg-backup-suite' ),
					__( 'While a backup runs', 'apg-backup-suite' ) => __( 'the automatic updates wait for it to finish, so a backup never mixes two versions of a plugin.', 'apg-backup-suite' ),
				),
			),
			'security'      => array(
				'title' => __( 'Security and emergency', 'apg-backup-suite' ),
				'items' => array(
					__( 'The way back when WordPress does not start, and how the plugin sees the address of a visitor behind a proxy.', 'apg-backup-suite' ),
					__( 'While a restore runs', 'apg-backup-suite' ) => __( 'visitors see a maintenance page; administrators see the website.', 'apg-backup-suite' ),
					__( 'Proxy or CDN', 'apg-backup-suite' ) => __( 'if the website is behind Cloudflare, another CDN or a load balancer, choose the header it sends with the address of the visitor, so the limits of attempts lock that visitor and not the proxy. "None" when visitors reach the server directly.', 'apg-backup-suite' ),
					__( 'Trusted proxies', 'apg-backup-suite' ) => __( 'the addresses of your proxies, one per line; empty, those of your own network and, with Cloudflare, its ranges. The header of any other address is ignored. Below the box, your address as the plugin sees it.', 'apg-backup-suite' ),
					__( 'Emergency restore', 'apg-backup-suite' ) => __( 'a page that restores plugins, themes, files or the database without WordPress when the website does not open. Its "Address" and its "Key" go by e-mail as soon as there is a destination and whenever the key changes; "Send them again" sends them once more, and "New key" makes the old one useless.', 'apg-backup-suite' ),
					__( 'Restore on a new hosting', 'apg-backup-suite' ) => __( '"Download the restorer" gives a ZIP with the folder apg-restore for an empty hosting: upload it, create an empty database and open /apg-restore/ with the emergency key. It brings WordPress when needed, puts back the files and the database, writes wp-config.php and deletes itself. After a new emergency key, download it again.', 'apg-backup-suite' ),
				),
			),
			'privacy'       => array(
				'title' => __( 'Privacy (GDPR)', 'apg-backup-suite' ),
				'items' => array(
					__( 'The backups hold personal data, so the GDPR applies to them too.', 'apg-backup-suite' ),
					__( 'Privacy policy', 'apg-backup-suite' ) => __( 'a text about the backups is suggested in the policy guide of WordPress.', 'apg-backup-suite' ),
				),
			),
			'advanced'      => array(
				'title' => __( 'Advanced', 'apg-backup-suite' ),
				'items' => array(
					__( 'What most websites never need to touch.', 'apg-backup-suite' ),
					__( 'Remove all data', 'apg-backup-suite' ) => __( 'when the plugin is deleted, also the activity and the catalogue. The backups on the destinations are never touched.', 'apg-backup-suite' ),
				),
			),
		);
		return $panels;
	}

}
