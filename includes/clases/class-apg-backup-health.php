<?php
/**
 * Checks of the plugin in Site Health.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * One test in Tools > Site Health (main site of the network): a destination, a recent backup,
 * the last job without errors, the secrets readable (and, in the full version, its license).
 */
final class APG_Backup_Health {

	/**
	 * Bytes of the working folder above which the checks say so.
	 */
	const WORK_MAX = 2147483648;

	/**
	 * Registers the test.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'site_status_tests', array( __CLASS__, 'site_status_tests' ) );
	}

	/**
	 * Adds the test.
	 *
	 * @param array $tests Tests.
	 * @return array
	 */
	public static function site_status_tests( $tests ) {
		if ( is_main_site() ) {
			$tests['direct']['apg_backup_suite'] = array(
				'label' => __( 'APG Backup Suite', 'apg-backup-suite' ),
				'test'  => array( __CLASS__, 'site_status_result' ),
			);
		}
		return $tests;
	}

	/**
	 * Result of the test.
	 *
	 * @return array
	 */
	public static function site_status_result() {
		$worst = 'good';
		$items = '';
		foreach ( self::checks() as $check ) {
			if ( 'critical' === $check['status'] || ( 'recommended' === $check['status'] && 'good' === $worst ) ) {
				$worst = $check['status'];
			}
			if ( 'good' !== $check['status'] ) {
				$items .= '<li><strong>' . esc_html( $check['label'] ) . '</strong>: ' . esc_html( $check['description'] ) . '</li>';
			}
		}

		return array(
			'label'       => 'good' === $worst ? __( 'The backups of APG Backup Suite are up to date', 'apg-backup-suite' ) : __( 'The backups of APG Backup Suite need your attention', 'apg-backup-suite' ),
			'status'      => $worst,
			'badge'       => array(
				'label' => __( 'Backups', 'apg-backup-suite' ),
				'color' => 'good' === $worst ? 'blue' : 'red',
			),
			'description' => '' === $items ? '<p>' . esc_html__( 'There is a destination and a recent backup.', 'apg-backup-suite' ) . '</p>' : '<ul>' . $items . '</ul>',
			'actions'     => '<p><a href="' . esc_url( APG_Backup_Textos::url_backups() ) . '">' . esc_html__( 'Open APG Backup Suite', 'apg-backup-suite' ) . '</a></p>',
			'test'        => 'apg_backup_suite',
		);
	}

	/**
	 * When the last backup ended or, from versions that did not note it, began (0 = never).
	 * Without the ones before an update, which do not go to every destination.
	 *
	 * @return int
	 */
	public static function last_backup() {
		return max( (int) APG_Backup_State::get( 'last_files', 0 ), (int) APG_Backup_State::get( 'last_db', 0 ), (int) APG_Backup_State::get( 'last_done', 0 ) );
	}

	/**
	 * Text of the last backup, with the one made before an update when it is newer: without it
	 * the screen said «4 days ago» while the list showed one of that same day.
	 *
	 * @param int $last When the last backup was (0 = never).
	 * @return string
	 */
	private static function last_text( $last ) {
		$before = (int) APG_Backup_State::get( 'last_before', 0 );
		if ( ! $last ) {
			/* translators: %s: time ago */
			return $before ? sprintf( __( 'The only backup is the one made before an update, %s ago.', 'apg-backup-suite' ), human_time_diff( $before ) ) : __( 'No backup has been made yet.', 'apg-backup-suite' );
		}
		if ( $before > $last ) {
			/* translators: 1: time ago, 2: time ago */
			return sprintf( __( 'The last backup was %1$s ago, not counting the one made before an update, %2$s ago.', 'apg-backup-suite' ), human_time_diff( $last ), human_time_diff( $before ) );
		}
		/* translators: %s: time ago */
		return sprintf( __( 'The last backup was %s ago.', 'apg-backup-suite' ), human_time_diff( $last ) );
	}

	/**
	 * Checks.
	 *
	 * @return array List of array( label, tab, status, description ): tab is the screen that fixes it ('' when none does).
	 */
	public static function checks() {
		$checks = array();

		$checks[] = array(
			'label'       => __( 'Destination', 'apg-backup-suite' ),
			'tab'         => 'destinations',
			'status'      => APG_Backup_Destinos::primary() ? 'good' : 'critical',
			'description' => __( 'There is no destination: no backup is being made.', 'apg-backup-suite' ),
		);

		// Without the extension, the hashes and the encryption of every piece run in the
		// sodium_compat of WordPress, in plain PHP: hundreds of times slower. On a real site an 8 MB
		// piece took more than a whole step and the backup never moved on.
		$checks[] = array(
			'label'       => __( 'PHP sodium extension', 'apg-backup-suite' ),
			'tab'         => '', // Fixed on the server, not on a screen of the plugin.
			'status'      => extension_loaded( 'sodium' ) ? 'good' : 'critical',
			'description' => __( 'PHP on this server does not have the sodium extension: backups run very slowly and big files may never be copied. Enable it in the control panel of your hosting (among the extensions of the PHP version), or ask its technical support to enable it.', 'apg-backup-suite' ),
		);

		// What can wait (a conversion) stops before the disk is full, but the website does not.
		$dir  = WP_CONTENT_DIR;
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not every host tells.
		if ( false !== $free && $free < APG_Backup_Storage::margin( $dir ) ) {
			$checks[] = array(
				'label'       => __( 'Disk space', 'apg-backup-suite' ),
				'tab'         => '', // Fixed on the server, not on a screen of the plugin.
				'status'      => 'recommended',
				/* translators: %s: size */
				'description' => sprintf( __( 'Only %s are free on the disk of the server. If it fills up, the website and its database stop working: free some space or ask your hosting for more.', 'apg-backup-suite' ), size_format( $free, 1 ) ),
			);
		}
		$tidy = (array) APG_Backup_State::get( 'tidy', array() );
		if ( isset( $tidy[1] ) && (float) $tidy[1] > self::WORK_MAX ) {
			$checks[] = array(
				'label'       => __( 'Working folder', 'apg-backup-suite' ),
				'tab'         => '',
				'status'      => 'recommended',
				/* translators: %s: size */
				'description' => sprintf( __( 'The working files of the plugin take %s on this server. They go when the work that is running ends; if this notice is still here in a couple of days, contact support.', 'apg-backup-suite' ), size_format( (float) $tidy[1], 1 ) ),
			);
		}

		$last = self::last_backup();
		// Destinations with a schedule of their own count their own backups.
		foreach ( APG_Backup_Destinos::targets() as $dest ) {
			if ( APG_Backup_Destinos::every( $dest ) ) {
				$last = max( $last, (int) APG_Backup_State::get( 'last_dest_' . $dest['id'], 0 ) );
			}
		}
		$every = 0;
		foreach ( array( 'files', 'db' ) as $part ) {
			$hours = (int) APG_Backup_Settings::get( $part . '_every' );
			// A cron expression: the time between two of its next matches.
			if ( -1 === $hours ) {
				$first = APG_Backup_Cron::next( (string) APG_Backup_Settings::get( $part . '_cron' ), time() );
				$then  = null === $first ? null : APG_Backup_Cron::next( (string) APG_Backup_Settings::get( $part . '_cron' ), $first );
				$hours = null === $then ? 24 : (int) ceil( ( $then - $first ) / HOUR_IN_SECONDS );
			}
			$every = max( $every, $hours );
		}
		// When every destination has a schedule of its own, the longest of them.
		$own = array_map( array( 'APG_Backup_Destinos', 'every' ), APG_Backup_Destinos::targets() );
		if ( $own && ! in_array( 0, $own, true ) ) {
			$every = max( $own );
		}
		$limit    = ( $every > 0 ? 2 * $every : 7 * 24 ) * HOUR_IN_SECONDS;
		$checks[] = array(
			'label'       => __( 'Last backup', 'apg-backup-suite' ),
			'tab'         => 'backups',
			'status'      => $last && time() - $last <= $limit ? 'good' : 'recommended',
			'description' => self::last_text( $last ),
		);

		$doubled = APG_Backup_Relevo::doubled();
		if ( $doubled ) {
			$checks[] = array(
				'label'       => __( 'Another backup plugin', 'apg-backup-suite' ),
				'tab'         => '', // Fixed on the screen of the plugins, not on one of this plugin.
				'status'      => 'recommended',
				/* translators: %s: names of plugins */
				'description' => sprintf( __( 'Scheduled backups are also being made by %s: twice the load on the server and twice the space. Deactivate it in Plugins if you do not need it.', 'apg-backup-suite' ), implode( ', ', $doubled ) ),
			);
		}

		$bad = array_keys( APG_Backup_Tablas::bad_tables() );
		if ( $bad ) {
			$checks[] = array(
				'label'       => __( 'Damaged tables', 'apg-backup-suite' ),
				'tab'         => 'home',
				'status'      => 'critical',
				/* translators: %s: names of tables */
				'description' => sprintf( __( 'These tables of the database are damaged and the backups cannot read them: %s.', 'apg-backup-suite' ), implode( ', ', $bad ) ),
			);
		}

		$idle = APG_Backup_Runner::idle_since();
		if ( $idle ) {
			$checks[] = array(
				'label'       => __( 'Job running', 'apg-backup-suite' ),
				'tab'         => 'activity',
				'status'      => 'recommended',
				/* translators: %s: time without moving on */
				'description' => sprintf( __( 'The job that is running has not moved on for %s: see the activity, or cancel it and start it again.', 'apg-backup-suite' ), human_time_diff( $idle ) ),
			);
		}

		$late = APG_Backup_Programador::late();
		if ( $late ) {
			$checks[] = array(
				'label'       => __( 'Scheduled tasks', 'apg-backup-suite' ),
				'tab'         => '', // Fixed on the server, not on a screen of the plugin.
				'status'      => 'recommended',
				/* translators: %s: time without running */
				'description' => sprintf( __( 'The scheduled tasks of WordPress have not run for %s, so the backups do not start on time. Create a cron in the control panel of your hosting that opens wp-cron.php every 5 minutes, or check the one there is.', 'apg-backup-suite' ), human_time_diff( time() - $late ) ),
			);
		}

		$job      = APG_Backup_State::get( APG_Backup_Runner::OPTION_LAST );
		$checks[] = array(
			'label'       => __( 'Last job', 'apg-backup-suite' ),
			'tab'         => 'activity',
			'status'      => is_array( $job ) && 'failed' === $job['status'] ? 'recommended' : 'good',
			'description' => is_array( $job ) ? APG_Backup_Textos::failure( $job['error'] ) : '',
		);

		$checks[] = array(
			'label'       => __( 'Passwords and keys', 'apg-backup-suite' ),
			'tab'         => 'destinations',
			'status'      => APG_Backup_Destinos::secrets_lost() ? 'critical' : 'good',
			'description' => __( 'The passwords saved can no longer be read (the secret keys of wp-config.php changed, or wp-content/apg-claves/claves.php is missing): enter again the password of each destination, and then the passphrase.', 'apg-backup-suite' ),
		);

		$checks[] = array(
			'label'       => __( 'Encryption', 'apg-backup-suite' ),
			'tab'         => 'privacy',
			// A passphrase that cannot be read is not "no encryption": the backups are still
			// encrypted, and the check above already asks for it again.
			'status'      => '' !== APG_Backup_Destinos::active_passphrase() || ( APG_Backup_Destinos::passphrase_lost() && ! APG_Backup_Destinos::retired() ) ? 'good' : 'recommended',
			'description' => __( 'The backups are not encrypted: whoever has access to a destination can read the personal data in them.', 'apg-backup-suite' ),
		);

		return $checks;
	}
}
