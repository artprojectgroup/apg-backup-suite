<?php
/**
 * Settings of the backups.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * One network option holds every setting: on a network the backups are of the whole network, so
 * the settings are too. On a single site the network option is the site option, so the same code
 * works on both.
 *
 * Every value goes through sanitize() on its way in, and get() always merges the defaults, so a
 * setting added in a later version has a value on sites that saved their settings before it
 * existed.
 */
final class APG_Backup_Settings {

	/**
	 * Name of the option.
	 */
	const OPTION = 'apg_backup_settings';

	/**
	 * How often a scheduled backup may run, in hours. 0 = manual only.
	 */
	const FRECUENCIAS = array( 0, 1, 2, 4, 8, 12, 24, 168, 336, 720 );

	/**
	 * Limits of the load of the server a step waits above (%; 0 = not checked).
	 */
	const CARGAS = array( 0, 50, 75, 100, 150, 200 );

	/**
	 * Settings cached for the request.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		$defaults = array(
			// Schedule: files and database each on their own clock, as UpdraftPlus does.
			'files_every'        => 24,
			'db_every'           => 24,
			'start_time'         => '00:00',
			// Day of the weekly and fortnightly backups (1 Monday … 7 Sunday; 0: a week after the last one).
			'start_weekday'      => 0,
			// Day of the monthly backups (1–28; 0: a month after the last one).
			'start_monthday'     => 0,
			// Cron expressions of the files and of the database, when their frequency is -1.
			'files_cron'         => '',
			'db_cron'            => '',
			// What goes into a backup: all of WordPress, the core too, so that a backup alone
			// rebuilds the website on an empty server.
			'include_core'       => true,
			'include_config'     => true,
			'include_plugins'    => true,
			'include_themes'     => true,
			'include_uploads'    => true,
			'include_others'     => true,
			'exclude'            => "cache\n*.log\nupgrade\nupgrade-temp-backup\n",
			// Tables whose structure only is backed up (logs, sessions, caches).
			'tables_no_data'     => '',
			// Tables left out of the backups (without the prefix; patterns such as wsal_* work too).
			'tables_exclude'     => '',
			// Tables of the same database without the prefix of WordPress that are backed up too.
			'tables_other'       => '',
			// Files bigger than this many MB are left out (0: no limit).
			'max_file_mb'        => 0,
			// Rows left out of the tables of WordPress: revisions of the entries, transients (a cache
			// WordPress rebuilds) and spam or deleted comments.
			'skip_revisions'     => true,
			'skip_transients'    => true,
			'skip_spam'          => true,
			// The MyISAM and Aria tables are checked before they are copied, and a damaged one repaired.
			'check_tables'       => true,
			// Retention: the latest N backups, plus one a day / week / month for as long. Always one
			// at least a year old: the month in course counts, so 12 months reach 10 or 11 back, and
			// 14 are needed. The latest 200 are for the free version, which has nothing else; the
			// full one keeps every backup of the last 48 hours and a few whatever their age (below).
			'keep_last'          => 200,
			'keep_hours'         => 0,
			'keep_daily'         => 30,
			'keep_weekly'        => 26,
			'keep_monthly'       => 14,
			// Load: the length of every step, and a pause between steps.
			'step_seconds'       => 60,
			'low_load'           => false,
			// Scheduled backups only run between these hours ('' = any time): at night by default,
			// when the website has the fewest visits.
			'window_from'        => '00:00',
			'window_to'          => '07:00',
			// A step waits while the load of the server per processor is above this (%; 0 = off).
			'max_load'           => 50,
			// Steps run with only this plugin loaded (a must-use plugin).
			'light_steps'        => true,
			// Automatic updates wait while a backup runs.
			'block_updates'      => true,
			// Visitors see a maintenance page while a restore runs.
			'maintenance'        => true,
			// Proxy in front of the website (a CDN, a load balancer): the header that carries the address
			// of the visitor, and the addresses of the proxies whose header is trusted. With no header,
			// the limits of attempts act on the address of the connection.
			'proxy_header'       => '',
			'trusted_proxies'    => '',
			// The external trigger also takes its key in the address (?key=), for the services that
			// only call an address: off, because the address with the key stays in their logs.
			'trigger_url_key'    => false,
			// Restores and deleting a destination ask for the password of the user.
			// The backups on the destination are checked every week.
			'verify_weekly'      => true,
			// Backup before updating plugins, themes and core.
			'before_updates'     => true,
			// GDPR: no backup without encryption, and none older than this many days (0 = no limit).
			'require_encryption' => false,
			// A test of the restore of the newest backup every this many days (0 = only by hand).
			'test_every'         => 30,
			'max_age_days'       => 0,
			// Most space the backups of this website may take on each destination, in GB (0 = no limit).
			'max_space_gb'       => 0,
			// Backup a few minutes after the content changes (0 = off): minutes after the first change.
			// On by default, at 5 minutes: being incremental, it takes seconds (the free version keeps it off).
			'after_changes'      => 5,
			// Reports.
			'report_email'       => '',
			'report_on'          => 'errors',
			// The report of a failure carries the whole activity of the job, without keys.
			'report_attach_log'  => true,
			// A summary of the backups of the period (never, weekly on Mondays, monthly on the 1st).
			'summary'            => 'never',
			// The database of the first backup of the day or week, by e-mail (never, daily, weekly),
			// if its encrypted ZIP is not bigger than email_copy_mb.
			'email_copy'         => 'never',
			'email_copy_mb'      => 10,
			// Slack, Discord, Microsoft Teams or any address that takes JSON.
			'webhook_url'        => '',
			// Warn when there is no backup in this many days (0 = never).
			'alert_days'         => 3,
			// Log rows are kept this many days.
			'log_days'           => 60,
			// Uninstalling removes the tables of the plugin too.
			'remove_data'        => false,
		);
		return $defaults;
	}

	/**
	 * Raises the retention saved on a website that still has the defaults of before (7 days, 4
	 * weeks and 12 months) to the ones of now: every setting is saved together, so a new default
	 * never reached them. A retention somebody changed is left as it is, and this only keeps more.
	 *
	 * @return bool Whether it changed.
	 */
	public static function raise_retention() {
		$saved = get_site_option( self::OPTION, array() );
		$old   = array(
			'keep_daily'   => 7,
			'keep_weekly'  => 4,
			'keep_monthly' => 12,
		);
		if ( ! is_array( $saved ) ) {
			return false;
		}
		foreach ( $old as $key => $value ) {
			if ( ! isset( $saved[ $key ] ) || (int) $saved[ $key ] !== $value ) {
				return false;
			}
		}
		self::save( array_intersect_key( self::defaults(), $old ) );
		return true;
	}

	/**
	 * Changes the default retention of before (the latest 200) for the one of now on a website
	 * that still has it: with a backup after each change, 200 were ten days of some twenty a day,
	 * and a third of the history of a real network was only for those in between. A retention
	 * somebody changed is left as it is, without the hours it did not have.
	 *
	 * @return bool Whether it changed.
	 */
	public static function thin_retention() {
		$saved = get_site_option( self::OPTION, array() );
		if ( ! is_array( $saved ) || ! isset( $saved['keep_last'] ) || isset( $saved['keep_hours'] ) ) {
			return false;
		}
		$new = array( 'keep_hours' => 0 );
		self::save( $new );
		return true;
	}

	/**
	 * Every setting as saved, defaults merged.
	 *
	 * @return array
	 */
	public static function stored() {
		if ( null === self::$cache ) {
			$saved       = get_site_option( self::OPTION, array() );
			self::$cache = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		}
		return self::$cache;
	}

	/**
	 * Every setting as it applies: in the free version (and in the full one when it works as the
	 * free one) only what the free version does. What is saved is kept as it is (stored()), so it
	 * works again as soon as the full version does.
	 *
	 * @return array
	 */
	public static function all() {
		$settings = self::stored();
		return self::free( $settings );
	}

	/**
	 * What the free version does with the settings (docs/funcionalidades-gratis-premium.md).
	 *
	 * @param array $settings Settings as saved.
	 * @return array
	 */
	private static function free( array $settings ) {
		// A daily or weekly backup at a fixed time, of files and database alike (a cron expression
		// becomes daily).
		foreach ( array( 'files_every', 'db_every' ) as $key ) {
			$hours            = (int) $settings[ $key ];
			$settings[ $key ] = 0 === $hours ? 0 : ( $hours <= 24 ? 24 : 168 );
		}
		$fixed = array(
			'start_monthday'     => 0,
			'files_cron'         => '',
			'db_cron'            => '',
			'window_from'        => '',
			'window_to'          => '',
			'max_load'           => 0,
			'after_changes'      => 0,
			'test_every'         => 0,
			'tables_no_data'     => '',
			'tables_other'       => '',
			'skip_revisions'     => false,
			'skip_transients'    => false,
			'skip_spam'          => false,
			'check_tables'       => false,
			'report_attach_log'  => false,
			'summary'            => 'never',
			'email_copy'         => 'never',
			'webhook_url'        => '',
			'alert_days'         => 0,
			'verify_weekly'      => false,
			'require_encryption' => false,
		);
		// The latest backups, by number.
		$retention = array(
			'keep_hours'   => 0,
			'keep_daily'   => 0,
			'keep_weekly'  => 0,
			'keep_monthly' => 0,
			'max_age_days' => 0,
			'max_space_gb' => 0,
		);
		return array_merge( $settings, $fixed, $retention );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Name of the setting.
	 * @return mixed Its value, or null when it does not exist.
	 */
	public static function get( $key ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : null;
	}

	/**
	 * Saves the settings, sanitized. Keys not sent keep their value.
	 *
	 * @param array $input Raw values.
	 * @return array The settings saved.
	 */
	public static function save( array $input ) {
		$settings = array_merge( self::stored(), self::sanitize( $input ) );
		update_site_option( self::OPTION, $settings );
		self::$cache = $settings;

		/**
		 * After the settings of the backups are saved.
		 *
		 * @param array $settings The settings saved.
		 */
		do_action( 'apg_backup_settings_saved', $settings );

		return $settings;
	}

	/**
	 * Sanitizes the values that were sent, and only those.
	 *
	 * @param array $input Raw values.
	 * @return array
	 */
	public static function sanitize( array $input ) {
		$defaults = self::defaults();
		$clean    = array();

		// One clock for files and database (the schedule of the free version).
		if ( isset( $input['every'] ) ) {
			$input['files_every'] = $input['every'];
			$input['db_every']    = $input['every'];
			unset( $input['every'] );
		}

		foreach ( $input as $key => $value ) {
			if ( ! array_key_exists( $key, $defaults ) ) {
				continue;
			}

			switch ( $key ) {
				case 'files_every':
				case 'db_every':
					// -1: by a cron expression (files_cron, db_cron).
					$value         = '-1' === (string) $value ? -1 : absint( $value );
					$clean[ $key ] = -1 === $value || in_array( $value, self::FRECUENCIAS, true ) ? $value : $defaults[ $key ];
					break;

				case 'files_cron':
				case 'db_cron':
					$clean[ $key ] = APG_Backup_Cron::clean( is_string( $value ) ? $value : '' );
					break;

				case 'test_every':
					$value         = absint( $value );
					$clean[ $key ] = in_array( $value, array( 0, 7, 30 ), true ) ? $value : 30;
					break;

				case 'max_age_days':
					$clean[ $key ] = min( 3650, absint( $value ) );
					break;

				case 'max_space_gb':
					$clean[ $key ] = min( 1000000, absint( $value ) );
					break;

				case 'after_changes':
					$value         = absint( $value );
					$clean[ $key ] = in_array( $value, array( 0, 5, 15, 30, 60 ), true ) ? $value : 0;
					break;

				case 'start_time':
					$clean[ $key ] = preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $value ) ? (string) $value : $defaults[ $key ];
					break;

				case 'exclude':
					$lines         = preg_split( '/\R/', sanitize_textarea_field( (string) $value ) );
					$lines         = array_filter( array_map( 'trim', $lines ), 'strlen' );
					$clean[ $key ] = implode( "\n", array_unique( $lines ) );
					break;

				case 'keep_last':
					$clean[ $key ] = min( 1000, max( 1, absint( $value ) ) );
					break;

				case 'keep_hours':
					$clean[ $key ] = min( 8760, absint( $value ) );
					break;

				case 'keep_daily':
				case 'keep_weekly':
				case 'keep_monthly':
					$clean[ $key ] = min( 1000, absint( $value ) );
					break;

				case 'step_seconds':
					$clean[ $key ] = min( 120, max( 5, absint( $value ) ) );
					break;

				case 'log_days':
					$clean[ $key ] = min( 3650, max( 1, absint( $value ) ) );
					break;

				case 'report_email':
					$emails        = array_filter( array_map( 'sanitize_email', explode( ',', (string) $value ) ), 'is_email' );
					$clean[ $key ] = implode( ',', $emails );
					break;

				case 'tables_no_data':
				case 'tables_exclude':
				case 'tables_other':
				case 'extra_folders':
					$lines         = preg_split( '/\R/', sanitize_textarea_field( (string) $value ) );
					$lines         = array_filter( array_map( 'trim', $lines ), 'strlen' );
					$clean[ $key ] = implode( "\n", array_unique( $lines ) );
					break;

				case 'window_from':
				case 'window_to':
					$clean[ $key ] = preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $value ) ? (string) $value : '';
					break;

				case 'max_load':
					$value         = absint( $value );
					$clean[ $key ] = in_array( $value, self::CARGAS, true ) ? $value : 0;
					break;

				case 'webhook_url':
					$url           = esc_url_raw( trim( (string) $value ), array( 'https' ) );
					$clean[ $key ] = $url && wp_http_validate_url( $url ) ? $url : '';
					break;

				case 'start_weekday':
					$clean[ $key ] = min( 7, absint( $value ) );
					break;

				case 'start_monthday':
					$clean[ $key ] = min( 28, absint( $value ) );
					break;


				case 'proxy_header':
					$clean[ $key ] = isset( APG_Backup_Red::CABECERAS[ $value ] ) ? (string) $value : '';
					break;

				case 'trusted_proxies':
					$clean[ $key ] = implode( "\n", APG_Backup_Red::proxy_list( sanitize_textarea_field( (string) $value ) ) );
					break;

				case 'max_file_mb':
					$clean[ $key ] = min( 102400, absint( $value ) );
					break;

				case 'alert_days':
					$clean[ $key ] = min( 60, absint( $value ) );
					break;

				case 'email_copy':
					$clean[ $key ] = in_array( $value, array( 'never', 'daily', 'weekly' ), true ) ? $value : 'never';
					break;

				case 'email_copy_mb':
					$clean[ $key ] = max( 1, min( 25, absint( $value ) ) );
					break;

				case 'report_on':
					$clean[ $key ] = in_array( $value, array( 'never', 'errors', 'always' ), true ) ? $value : $defaults[ $key ];
					break;

				case 'summary':
					$clean[ $key ] = in_array( $value, array( 'never', 'weekly', 'monthly' ), true ) ? $value : $defaults[ $key ];
					break;

				default:
					// Every other setting is a checkbox.
					$clean[ $key ] = ! empty( $value ) && 'no' !== $value;
			}
		}

		return $clean;
	}

	/**
	 * The address of the visitor, behind the proxy set in the Security tab if there is one. Every
	 * limit of attempts of the plugin reads it from here.
	 *
	 * @return string
	 */
	public static function client_ip() {
		return APG_Backup_Red::client_ip(
			$_SERVER, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only REMOTE_ADDR and the chosen header are read, and each is validated as an IP address.
			(string) self::get( 'proxy_header' ),
			preg_split( '/\R/', (string) self::get( 'trusted_proxies' ) )
		);
	}

	/**
	 * Forgets the cached settings (tests and other requests that changed them).
	 *
	 * @return void
	 */
	public static function flush() {
		self::$cache = null;
	}
}
