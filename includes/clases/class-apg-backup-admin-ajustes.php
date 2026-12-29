<?php
/**
 * Sections of the settings.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every group of settings has its own screen in the side menu, with its own form: saving one
 * sends only its fields (the settings are merged with what is saved), so a section can never
 * reset another. Each field has its label, each description is tied to its field with
 * aria-describedby, and each group of check boxes is a fieldset with its legend.
 */
final class APG_Backup_Admin_Ajustes {

	/**
	 * Part of the tab on screen, chosen in its sub-menu.
	 *
	 * @var string
	 */
	private static $part = '';

	/**
	 * Sections, in the order of the menu.
	 *
	 * @return array Slug => array( title, icon ).
	 */
	public static function sections() {
		return array(
			'schedule'      => array( __( 'Schedule', 'apg-backup-suite' ), 'calendar-alt' ),
			'content'       => array( __( 'What to back up', 'apg-backup-suite' ), 'portfolio' ),
			'retention'     => array( __( 'Retention', 'apg-backup-suite' ), 'archive' ),
			'notifications' => array( __( 'Reports and alerts', 'apg-backup-suite' ), 'email-alt' ),
			'performance'   => array( __( 'Server load', 'apg-backup-suite' ), 'performance' ),
			'security'      => array( __( 'Security and emergency', 'apg-backup-suite' ), 'shield' ),
			'privacy'       => array( __( 'Privacy (GDPR)', 'apg-backup-suite' ), 'privacy' ),
			'advanced'      => array( __( 'Advanced', 'apg-backup-suite' ), 'admin-tools' ),
		);
	}

	/**
	 * Outputs a section.
	 *
	 * @param string $tab Slug of the section.
	 * @return void
	 */
	public static function render( $tab ) {
		$sections = self::sections();
		if ( ! isset( $sections[ $tab ] ) ) {
			return;
		}
		echo '<h2>' . esc_html( $sections[ $tab ][0] ) . '</h2>';
		self::subnav( $tab, self::parts( $tab ) );
		$method = 'section_' . $tab;
		self::$method( APG_Backup_Settings::all() );
	}

	/**
	 * Parts of a tab, each with its own form, in the order of its sub-menu. A tab with one part
	 * has no sub-menu.
	 *
	 * @param string $tab Slug of the section.
	 * @return array Key => label.
	 */
	public static function parts( $tab ) {
		$parts = array(
			'content'  => array(
				'files'    => __( 'Files', 'apg-backup-suite' ),
				'database' => __( 'Database', 'apg-backup-suite' ),
			),
			'security' => array(
				'emergency' => __( 'Emergency restore', 'apg-backup-suite' ),
				'visitors'  => __( 'Visitors and proxy', 'apg-backup-suite' ),
			),
			'privacy'  => array(
				'policy' => __( 'Privacy policy', 'apg-backup-suite' ),
			),
			'advanced' => array(
				'uninstall' => __( 'Uninstall', 'apg-backup-suite' ),
			),
		);
		return isset( $parts[ $tab ] ) ? $parts[ $tab ] : array();
	}

	/**
	 * The sub-menu of a tab with several parts, as in WPOptimizing: a link per part, and only
	 * the part chosen on screen (?sec=…), so that each form stands alone. Unknown or missing:
	 * the first part. After saving, APG_Backup_Admin::redirect() comes back to the same part.
	 *
	 * @param string $tab   Slug of the tab.
	 * @param array  $parts Key => label.
	 * @return string The part on screen.
	 */
	public static function subnav( $tab, array $parts ) {
		$keys = array_map( 'strval', array_keys( $parts ) );
		$sec  = isset( $_GET['sec'] ) && is_string( $_GET['sec'] ) ? sanitize_key( wp_unslash( $_GET['sec'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses which part to show.

		self::$part = in_array( $sec, $keys, true ) ? $sec : ( $keys ? $keys[0] : '' );
		if ( count( $keys ) > 1 ) {
			echo '<ul class="subsubsub apg-backup-subsubsub">';
			foreach ( $parts as $key => $label ) {
				printf(
					'<li><a href="%s"%s>%s</a></li>',
					esc_url( APG_Backup_Admin::url( $tab, array( 'sec' => $key ) ) ),
					self::$part === (string) $key ? ' class="current" aria-current="page"' : '',
					esc_html( $label )
				);
			}
			echo '</ul><br class="clear">';
		}
		return self::$part;
	}

	/**
	 * Whether a part is the one on screen.
	 *
	 * @param string $part Key of the part.
	 * @return bool
	 */
	public static function is( $part ) {
		return self::$part === $part;
	}

	/**
	 * Opens the form of a section.
	 *
	 * @param string $tab Slug of the section, where saving goes back.
	 * @return void
	 */
	private static function open( $tab ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="apg-backup-section-form">';
		echo '<input type="hidden" name="action" value="apg_backup_save_settings"><input type="hidden" name="apg_backup_tab" value="' . esc_attr( $tab ) . '">';
		echo APG_Backup_Admin::nonce( 'apg_backup_save_settings' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().
		echo '<table class="form-table apg-backup-table" role="presentation">';
	}

	/**
	 * Closes the form of a section.
	 *
	 * @return void
	 */
	private static function close() {
		echo '</table>';
		submit_button( __( 'Save changes', 'apg-backup-suite' ) );
		echo '</form>';
	}

	/**
	 * Description of a field, with the ID its field points to.
	 *
	 * @param string $id   ID of the field.
	 * @param string $text Text (plain).
	 * @return void
	 */
	private static function help( $id, $text ) {
		echo '<p class="description" id="' . esc_attr( $id . '-help' ) . '">' . esc_html( $text ) . '</p>';
	}

	/**
	 * A row with a single check box: the heading is the legend of its fieldset.
	 *
	 * @param array  $s       Settings.
	 * @param string $key     Setting.
	 * @param string $heading Heading of the row.
	 * @param string $label   Text of the box.
	 * @param string $help    Description, or ''.
	 * @return void
	 */
	private static function check_row( array $s, $key, $heading, $label, $help = '' ) {
		$id = 'apg-backup-' . str_replace( '_', '-', $key );
		echo '<tr><th scope="row">' . esc_html( $heading ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html( $heading ) . '</legend>';
		echo '<label for="' . esc_attr( $id ) . '"><input type="hidden" name="apg_backup[' . esc_attr( $key ) . ']" value="no"><input type="checkbox" id="' . esc_attr( $id ) . '" name="apg_backup[' . esc_attr( $key ) . ']" value="yes"' . checked( ! empty( $s[ $key ] ), true, false ) . ( '' !== $help ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : '' ) . '> ' . esc_html( $label ) . '</label>';
		if ( '' !== $help ) {
			self::help( $id, $help );
		}
		echo '</fieldset></td></tr>';
	}

	/**
	 * A row with a number and its unit, the unit inside the label for screen readers.
	 *
	 * @param array  $s       Settings.
	 * @param string $key     Setting.
	 * @param string $heading Heading (label).
	 * @param int    $min     Minimum.
	 * @param int    $max     Maximum.
	 * @param string $unit    Unit shown after the field, or ''.
	 * @param string $help    Description, or ''.
	 * @return void
	 */
	private static function number_row( array $s, $key, $heading, $min, $max, $unit = '', $help = '' ) {
		$id = 'apg-backup-' . str_replace( '_', '-', $key );
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $heading ) . ( '' !== $unit ? '<span class="screen-reader-text"> (' . esc_html( $unit ) . ')</span>' : '' ) . '</label></th><td>';
		echo '<span class="apg-backup-with-unit"><input type="number" min="' . esc_attr( $min ) . '" max="' . esc_attr( $max ) . '" step="1" id="' . esc_attr( $id ) . '" name="apg_backup[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $s[ $key ] ) . '"' . ( '' !== $help ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : '' ) . '>';
		if ( '' !== $unit ) {
			echo '<span class="apg-backup-unit" aria-hidden="true">' . esc_html( $unit ) . '</span>';
		}
		echo '</span>';
		if ( '' !== $help ) {
			self::help( $id, $help );
		}
		echo '</td></tr>';
	}

	/**
	 * A row with a select.
	 *
	 * @param array  $s       Settings.
	 * @param string $key     Setting.
	 * @param string $heading Heading (label).
	 * @param array  $options Value => text.
	 * @param string $help    Description, or ''.
	 * @return void
	 */
	private static function select_row( array $s, $key, $heading, array $options, $help = '' ) {
		$id = 'apg-backup-' . str_replace( '_', '-', $key );
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $heading ) . '</label></th><td>';
		echo '<select id="' . esc_attr( $id ) . '" name="apg_backup[' . esc_attr( $key ) . ']" class="apg-backup-select"' . ( '' !== $help ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : '' ) . '>';
		foreach ( $options as $value => $text ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $s[ $key ], (string) $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select>';
		if ( '' !== $help ) {
			self::help( $id, $help );
		}
		echo '</td></tr>';
	}

	/**
	 * A list of the hours of the day, every quarter of an hour, for one end of the window.
	 *
	 * @param string $id    ID of the list.
	 * @param string $key   Setting.
	 * @param string $value Value saved (HH:MM or '').
	 * @param string $label Label for screen readers.
	 * @return void
	 */
	private static function time_select( $id, $key, $value, $label ) {
		$times = array();
		for ( $minute = 0; $minute < 1440; $minute += 15 ) {
			$times[] = sprintf( '%02d:%02d', intdiv( $minute, 60 ), $minute % 60 );
		}
		// An hour saved by an older screen or imported with another minute stays in the list.
		if ( '' !== $value && ! in_array( $value, $times, true ) ) {
			$times[] = $value;
			sort( $times );
		}
		echo '<label for="' . esc_attr( $id ) . '" class="screen-reader-text">' . esc_html( $label ) . '</label>';
		echo '<select id="' . esc_attr( $id ) . '" name="apg_backup[' . esc_attr( $key ) . ']" class="apg-backup-select" aria-describedby="apg-backup-window-help">';
		echo '<option value=""' . selected( $value, '', false ) . '>' . esc_html__( 'Any time', 'apg-backup-suite' ) . '</option>';
		foreach ( $times as $time ) {
			echo '<option value="' . esc_attr( $time ) . '"' . selected( $value, $time, false ) . '>' . esc_html( $time ) . '</option>';
		}
		echo '</select>';
	}


	/**
	 * Schedule.
	 *
	 * @param array $s Settings.
	 * @return void
	 */
	private static function section_schedule( array $s ) {
		$every = APG_Backup_Programador::frequencies();
		$intro = __( 'Every backup is a complete restore point, but only the first one copies everything: the next ones copy only what changed since the previous one, so backing up often costs seconds. The schedule says how often a restore point of files and database is made.', 'apg-backup-suite' );
		echo '<p>' . esc_html( $intro ) . '</p>';
		self::open( 'schedule' );
			// One clock for files and database: manual, daily or weekly.
			self::select_row( array( 'every' => $s['files_every'] ), 'every', __( 'Backups', 'apg-backup-suite' ), array_intersect_key( $every, array_flip( array( 0, 24, 168 ) ) ) );
		echo '<tr><th scope="row"><label for="apg-backup-start-time">' . esc_html__( 'Start time', 'apg-backup-suite' ) . '</label></th><td>';
		echo '<input type="time" id="apg-backup-start-time" name="apg_backup[start_time]" value="' . esc_attr( $s['start_time'] ) . '" aria-describedby="apg-backup-start-time-help">';
		self::help( 'apg-backup-start-time', __( 'Daily and longer schedules start at this time, in the time zone of the site.', 'apg-backup-suite' ) );
		echo '</td></tr>';
		global $wp_locale;
		$days = array( 0 => __( 'A week after the last one', 'apg-backup-suite' ) );
		for ( $d = 1; $d <= 7; $d++ ) {
			$days[ $d ] = $wp_locale ? $wp_locale->get_weekday( $d % 7 ) : (string) $d;
		}
		self::select_row( $s, 'start_weekday', __( 'Day of the week', 'apg-backup-suite' ), $days, __( 'For weekly and fortnightly backups.', 'apg-backup-suite' ) );
		self::check_row( $s, 'before_updates', __( 'Before updates', 'apg-backup-suite' ), __( 'Back up a plugin, theme or WordPress before updating it', 'apg-backup-suite' ), __( 'Also from the automatic updates, WP-CLI and MainWP. Only what is updated and the database are copied, so it takes seconds.', 'apg-backup-suite' ) );
		self::close();
	}


	/**
	 * What to back up: files, the database of WordPress and, in the full version, other
	 * databases, each in its own part with its own button.
	 *
	 * @param array $s Settings.
	 * @return void
	 */
	private static function section_content( array $s ) {
		$checks = array(
			'include_plugins' => __( 'Plugins', 'apg-backup-suite' ),
			'include_themes'  => __( 'Themes', 'apg-backup-suite' ),
			'include_uploads' => __( 'Uploads', 'apg-backup-suite' ),
			'include_others'  => __( 'Other folders of wp-content (mu-plugins, languages…)', 'apg-backup-suite' ),
			'include_config'  => __( 'wp-config.php and .htaccess', 'apg-backup-suite' ),
			'include_core'    => __( 'WordPress core files', 'apg-backup-suite' ),
		);
		if ( self::is( 'files' ) ) {
			self::content_files( $s, $checks );
		}
		if ( self::is( 'database' ) ) {
			self::content_database( $s );
		}
	}

	/**
	 * What to back up: the files.
	 *
	 * @param array $s      Settings.
	 * @param array $checks Folders: setting => label.
	 * @return void
	 */
	private static function content_files( array $s, array $checks ) {
		echo '<h3>' . esc_html__( 'Files', 'apg-backup-suite' ) . '</h3>';
		self::open( 'content' );
		echo '<tr><th scope="row">' . esc_html__( 'Folders', 'apg-backup-suite' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Folders', 'apg-backup-suite' ) . '</legend>';
		foreach ( $checks as $key => $label ) {
			$id = 'apg-backup-' . str_replace( '_', '-', $key );
			echo '<label for="' . esc_attr( $id ) . '"><input type="hidden" name="apg_backup[' . esc_attr( $key ) . ']" value="no"><input type="checkbox" id="' . esc_attr( $id ) . '" name="apg_backup[' . esc_attr( $key ) . ']" value="yes"' . checked( ! empty( $s[ $key ] ), true, false ) . '> ' . esc_html( $label ) . '</label><br>';
		}
		echo '</fieldset></td></tr>';
		echo '<tr><th scope="row"><label for="apg-backup-exclude">' . esc_html__( 'Exclude', 'apg-backup-suite' ) . '</label></th><td>';
		echo '<textarea id="apg-backup-exclude" name="apg_backup[exclude]" rows="5" cols="50" class="code" aria-describedby="apg-backup-exclude-help">' . esc_textarea( $s['exclude'] ) . '</textarea>';
		self::help( 'apg-backup-exclude', __( 'One per line: a folder or file name, a path inside wp-content, a pattern such as *.log, or a regular expression between ~ such as ~\.(zip|bak)$~.', 'apg-backup-suite' ) );
		self::help( 'apg-backup-exclude-made', __( 'Files that are made again by themselves are always left out: the styles and scripts Avada and WPOptimizing generate, the data WPOptimizing downloads and the error_log files. To back one up, write it with ! in front, such as !uploads/fusion-styles.', 'apg-backup-suite' ) );
		echo '</td></tr>';
		self::number_row( $s, 'max_file_mb', __( 'Leave out files bigger than', 'apg-backup-suite' ), 0, 102400, __( 'MB', 'apg-backup-suite' ), __( 'Videos, dumps or archives left by other plugins. 0: no limit. The files left out are listed in the activity of each backup.', 'apg-backup-suite' ) );
		self::close();
	}

	/**
	 * What to back up: the database of WordPress.
	 *
	 * @param array $s Settings.
	 * @return void
	 */
	private static function content_database( array $s ) {
		echo '<h3>' . esc_html__( 'Database', 'apg-backup-suite' ) . '</h3>';
		echo '<p>' . esc_html__( 'The database is backed up whole, every table of every site, except the tables left out here.', 'apg-backup-suite' ) . '</p>';
		self::open( 'content' );
		echo '<tr><th scope="row"><label for="apg-backup-tables-exclude">' . esc_html__( 'Tables left out', 'apg-backup-suite' ) . '</label></th><td>';
		echo '<textarea id="apg-backup-tables-exclude" name="apg_backup[tables_exclude]" rows="3" cols="50" class="code" aria-describedby="apg-backup-tables-exclude-help">' . esc_textarea( $s['tables_exclude'] ) . '</textarea>';
		self::help( 'apg-backup-tables-exclude', __( 'One per line, without the prefix (a pattern such as statistics_*, or a regular expression between ~, works too): not backed up at all, and a restore leaves them as they are.', 'apg-backup-suite' ) );
		echo '</td></tr>';
		self::close();
	}


	/**
	 * Retention.
	 *
	 * @param array $s Settings.
	 * @return void
	 */
	private static function section_retention( array $s ) {
		$intro = __( 'The latest backups are kept. The space that no backup uses any more is freed after each backup.', 'apg-backup-suite' );
		echo '<p>' . esc_html( $intro ) . '</p>';
		self::open( 'retention' );
		$help = '';
		self::number_row( $s, 'keep_last', __( 'Latest backups kept', 'apg-backup-suite' ), 1, 1000, __( 'backups', 'apg-backup-suite' ), $help );
		self::close();
	}


	/**
	 * Reports and alerts.
	 *
	 * @param array $s Settings.
	 * @return void
	 */
	private static function section_notifications( array $s ) {
		self::open( 'notifications' );
		echo '<tr><th scope="row"><label for="apg-backup-report-email">' . esc_html__( 'Send to', 'apg-backup-suite' ) . '</label></th><td>';
		echo '<input type="text" id="apg-backup-report-email" name="apg_backup[report_email]" value="' . esc_attr( $s['report_email'] ) . '" class="regular-text" placeholder="' . esc_attr( get_site_option( 'admin_email' ) ) . '" autocomplete="email" aria-describedby="apg-backup-report-email-help">';
		self::help( 'apg-backup-report-email', __( 'E-mail addresses separated by commas. Empty: the address of the administrator.', 'apg-backup-suite' ) );
		echo '</td></tr>';
		self::select_row(
			$s,
			'report_on',
			__( 'Send', 'apg-backup-suite' ),
			array(
				'never'  => __( 'Never', 'apg-backup-suite' ),
				'errors' => __( 'Only when something fails', 'apg-backup-suite' ),
				'always' => __( 'After every backup', 'apg-backup-suite' ),
			)
		);
		self::close();
	}


	/**
	 * Server load.
	 *
	 * @param array $s Settings.
	 * @return void
	 */
	private static function section_performance( array $s ) {
		echo '<p>' . esc_html__( 'A backup works in short steps that resume where they stopped, so it never hits the time limits of the host.', 'apg-backup-suite' ) . '</p>';
		self::open( 'performance' );
		self::number_row( $s, 'step_seconds', __( 'Seconds per step', 'apg-backup-suite' ), 5, 120, __( 'seconds', 'apg-backup-suite' ), __( 'Shorter steps load the server less.', 'apg-backup-suite' ) );
		self::check_row( $s, 'low_load', __( 'Low load', 'apg-backup-suite' ), __( 'Pause between steps', 'apg-backup-suite' ) );
		self::check_row( $s, 'light_steps', __( 'Light steps', 'apg-backup-suite' ), __( 'Load only APG Backup Suite in the requests that run the steps', 'apg-backup-suite' ), __( 'Less memory and time for every step. It uses a small must-use plugin that does nothing in any other request. WPOptimizing 0.4.0 or later stays in them too: both share the work on the database.', 'apg-backup-suite' ) );
		self::check_row( $s, 'block_updates', __( 'While a backup runs', 'apg-backup-suite' ), __( 'Automatic updates wait for it to finish', 'apg-backup-suite' ) );
		self::close();
	}

	/**
	 * Security and emergency, in three parts: the emergency restore (first: it is what must be
	 * written down), the visitors during a restore and behind a proxy, and the permissions of
	 * other roles.
	 *
	 * @param array $s Settings.
	 * @return void
	 */
	private static function section_security( array $s ) {
		if ( self::is( 'emergency' ) ) {
			self::emergency();
		}
		if ( self::is( 'visitors' ) ) {
			self::visitors( $s );
		}
	}

	/**
	 * Security: the maintenance page during a restore and the proxy in front of the website.
	 *
	 * @param array $s Settings.
	 * @return void
	 */
	private static function visitors( array $s ) {
		echo '<h3>' . esc_html__( 'Visitors and proxy', 'apg-backup-suite' ) . '</h3>';
		self::open( 'security' );
		self::check_row( $s, 'maintenance', __( 'While a restore runs', 'apg-backup-suite' ), __( 'Visitors see a maintenance page (administrators see the website)', 'apg-backup-suite' ) );
		self::select_row(
			$s,
			'proxy_header',
			__( 'Proxy or CDN', 'apg-backup-suite' ),
			array(
				''                 => __( 'None: visitors reach the server directly', 'apg-backup-suite' ),
				'cf-connecting-ip' => 'Cloudflare (CF-Connecting-IP)',
				'x-forwarded-for'  => 'X-Forwarded-For',
				'x-real-ip'        => 'X-Real-IP',
			),
			__( 'The limits of attempts (emergency restore, migration, license) lock the address of the visitor. Behind a CDN or a load balancer every visitor arrives with the address of the proxy, so choose the header that proxy sends; it only counts when the request comes from a trusted proxy.', 'apg-backup-suite' )
		);
		echo '<tr><th scope="row"><label for="apg-backup-trusted-proxies">' . esc_html__( 'Trusted proxies', 'apg-backup-suite' ) . '</label></th><td>';
		echo '<textarea id="apg-backup-trusted-proxies" name="apg_backup[trusted_proxies]" rows="3" cols="50" class="code" aria-describedby="apg-backup-trusted-proxies-help">' . esc_textarea( $s['trusted_proxies'] ) . '</textarea>';
		self::help( 'apg-backup-trusted-proxies', __( 'Addresses or ranges of your proxies, one per line (203.0.113.7, 10.0.0.0/8). Empty: the proxies of your own network and, with Cloudflare, its published ranges. Ranges wider than /8 (IPv4) or /16 (IPv6) are not saved.', 'apg-backup-suite' ) );
		/* translators: %s: IP address */
		echo '<p class="description">' . esc_html( sprintf( __( 'Your address as the plugin sees it now: %s', 'apg-backup-suite' ), APG_Backup_Settings::client_ip() ) ) . '</p>';
		echo '</td></tr>';
		self::close();
	}

	/**
	 * The emergency restore: its address and key, sent by e-mail as soon as it works so that
	 * they are written down outside the website, a new key and the restorer for a new hosting.
	 *
	 * @return void
	 */
	private static function emergency() {
		echo '<h3>' . esc_html__( 'Emergency restore', 'apg-backup-suite' ) . '</h3>';
		echo '<p>' . esc_html__( 'When the website does not even open its administration (a plugin that breaks everything, an update gone wrong), this page restores plugins, themes, files or the database without WordPress. The address and the key go by e-mail as soon as there is a destination and whenever the key changes: keep that e-mail, or save them in a password manager. Without the key it does nothing.', 'apg-backup-suite' ) . '</p>';
		if ( ! APG_Backup_Destinos::primary() ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Available once there is a destination.', 'apg-backup-suite' ) . '</p></div>';
			return;
		}
		echo '<table class="form-table apg-backup-table" role="presentation">';
		echo '<tr><th scope="row"><label for="apg-backup-emergency-url">' . esc_html__( 'Address', 'apg-backup-suite' ) . '</label></th><td><input type="text" readonly id="apg-backup-emergency-url" class="code" value="' . esc_attr( APG_Backup_Emergencia::url() ) . '" data-apg-backup-select></td></tr>';
		echo '<tr><th scope="row"><label for="apg-backup-emergency-key">' . esc_html__( 'Key', 'apg-backup-suite' ) . '</label></th><td>';
		echo '<input type="text" readonly id="apg-backup-emergency-key" class="code" value="' . esc_attr( APG_Backup_Emergencia::key() ) . '" data-apg-backup-select>';
		echo '</td></tr>';
		$to = APG_Backup_Settings::get( 'report_email' );
		$to = $to ? $to : get_site_option( 'admin_email' );
		echo '<tr><th scope="row">' . esc_html__( 'By e-mail', 'apg-backup-suite' ) . '</th><td>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="apg-backup-action-row"><input type="hidden" name="action" value="apg_backup_send_emergency">';
		echo APG_Backup_Admin::nonce( 'apg_backup_send_emergency' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().
		submit_button( __( 'Send them again', 'apg-backup-suite' ), 'secondary', 'apg_send_emergency', false, array( 'aria-describedby' => 'apg-backup-emergency-mail-help' ) );
		/* translators: %s: e-mail addresses */
		echo '<p class="description" id="apg-backup-emergency-mail-help">' . esc_html( sprintf( __( 'The address and the key, to %s (the addresses of Reports and alerts).', 'apg-backup-suite' ), $to ) ) . '</p>';
		echo '</form></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'New key', 'apg-backup-suite' ) . '</th><td>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="apg-backup-confirm apg-backup-action-row" data-confirm="' . esc_attr__( 'Change the emergency key? The current one stops working.', 'apg-backup-suite' ) . '"><input type="hidden" name="action" value="apg_backup_regenerate_emergency">';
		echo APG_Backup_Admin::nonce( 'apg_backup_regenerate_emergency' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().
		submit_button( __( 'Change the key', 'apg-backup-suite' ), 'secondary', 'apg_new_emergency_key', false, array( 'aria-describedby' => 'apg-backup-emergency-new-help' ) );
		echo '<p class="description" id="apg-backup-emergency-new-help">' . esc_html__( 'The current key stops working and the new one goes by e-mail. Do it if someone else may have seen it.', 'apg-backup-suite' ) . '</p>';
		echo '</form></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Restore on a new hosting', 'apg-backup-suite' ) . '</th><td>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="apg-backup-action-row"><input type="hidden" name="action" value="apg_backup_standalone">';
		echo APG_Backup_Admin::nonce( 'apg_backup_standalone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().
		submit_button( __( 'Download the restorer', 'apg-backup-suite' ), 'secondary', 'apg_standalone', false, array( 'aria-describedby' => 'apg-backup-standalone-help' ) );
		$standalone_help = __( 'When the hosting is lost: a ZIP with the folder apg-restore. Upload it to the folder of the website on a new hosting, create an empty database and open /apg-restore/. With the emergency key it brings WordPress when the backup does not hold it, puts back the files and the database, writes wp-config.php and deletes itself.', 'apg-backup-suite' );
		echo '<p class="description" id="apg-backup-standalone-help">' . esc_html( $standalone_help ) . ' ' . esc_html__( 'It opens with the key of today: after a new key, download it again.', 'apg-backup-suite' ) . '</p>';
		echo '</form></td></tr></table>';
	}

	/**
	 * Privacy: what the GDPR asks of the backups of personal data.
	 *
	 * @param array $s Settings.
	 * @return void
	 */
	private static function section_privacy( array $s ) {
		$intro = '<p>' . esc_html__( 'The backups hold the personal data of the website (customers, orders, users, comments), so the GDPR applies to them too: they must be protected, kept only as long as needed, and not used where they are not needed.', 'apg-backup-suite' ) . '</p>';
		if ( ! self::is( 'policy' ) ) {
			return;
		}
		echo $intro; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		echo '<h3>' . esc_html__( 'Privacy policy', 'apg-backup-suite' ) . '</h3>';
		/* translators: %s: name of the screen */
		echo '<p>' . esc_html( sprintf( __( 'A text about the backups is suggested in %s, to add to the privacy policy of the website.', 'apg-backup-suite' ), __( 'Settings › Privacy › Policy guide', 'apg-backup-suite' ) ) ) . '</p>';
	}


	/**
	 * Advanced: what the plugin leaves when it is deleted (and, in the full version, the external
	 * trigger and the export of the settings).
	 *
	 * @param array $s Settings.
	 * @return void
	 */
	private static function section_advanced( array $s ) {
		if ( ! self::is( 'uninstall' ) ) {
			return;
		}

		echo '<h3>' . esc_html__( 'Uninstall', 'apg-backup-suite' ) . '</h3>';
		self::open( 'advanced' );
		self::check_row( $s, 'remove_data', __( 'Remove all data', 'apg-backup-suite' ), __( 'Delete the activity and the catalogue of the destinations when the plugin is deleted', 'apg-backup-suite' ), __( 'The settings, the destinations and the working folder are always deleted. The backups on the destinations are never touched.', 'apg-backup-suite' ) );
		self::close();
	}

}
