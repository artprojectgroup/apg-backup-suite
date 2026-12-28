<?php
/**
 * Scheduler of the backups.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every quarter of an hour (WP-Cron, or each call of the external trigger) it checks whether the
 * files or the database are due, and starts one backup with whatever is: both at once is one
 * "full" backup. Schedules of a day or longer start at the time of the settings, in the time zone
 * of the site.
 */
final class APG_Backup_Programador {

	/**
	 * Event that checks.
	 */
	const CRON_HOOK = 'apg_backup_programada';

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 15 minutes is the point.
		add_action( self::CRON_HOOK, array( __CLASS__, 'tick' ) );
		add_action( 'apg_backup_disparo', array( __CLASS__, 'tick' ) );
		add_action( 'apg_backup_trabajo_terminado', array( __CLASS__, 'done' ) );
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'apg_backup_15min', self::CRON_HOOK );
		}
	}

	/**
	 * Adds the interval of 15 minutes.
	 *
	 * @param array $schedules Intervals.
	 * @return array
	 */
	public static function schedules( $schedules ) {
		$schedules['apg_backup_15min'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes (APG Backup Suite)', 'apg-backup-suite' ),
		);
		return $schedules;
	}

	/**
	 * Starts what is due.
	 *
	 * @return void
	 */
	public static function tick() {
		if ( ! APG_Backup_Runner::in_the_way() ) {
			self::start_due();
		}
		// Whatever runs, the backup just started included, keeps its next step.
		APG_Backup_Runner::revive();
	}

	/**
	 * Starts the backup that is due, if any.
	 *
	 * @return void
	 */
	private static function start_due() {
		if ( ! APG_Backup_Destinos::primary() || ! APG_Backup_Copias::allowed() ) {
			return;
		}
		// Destinations with a schedule of their own get their backups apart; the rest, the
		// backups of the schedule of the plugin.
		$own    = array();
		$follow = array();
		foreach ( APG_Backup_Destinos::targets() as $dest ) {
			if ( APG_Backup_Destinos::every( $dest ) ) {
				$own[] = $dest;
			} else {
				$follow[] = $dest['id'];
			}
		}
		$files = $follow && self::due( 'files' );
		$db    = $follow && self::due( 'db' );
		$only  = array();
		if ( $files || $db ) {
			$what = $files && $db ? 'full' : ( $files ? 'files' : 'db' );
			$only = $own ? $follow : array();
		} else {
			foreach ( $own as $dest ) {
				if ( time() >= self::next( (int) APG_Backup_State::get( 'last_dest_' . $dest['id'], 0 ), APG_Backup_Destinos::every( $dest ) ) ) {
					$what = 'full'; // What it receives is chosen in the destination.
					$only = array( $dest['id'] );
					break;
				}
			}
			if ( ! $only ) {
				return;
			}
		}
		// Out of its hours the backup is not started yet: waiting, it would keep the place of
		// backups before updates, of the tests and of the switch from the old plugin.
		if ( APG_Backup_Runner::window_wait( 'scheduled' ) ) {
			return;
		}
		APG_Backup_Copias::start( $what, 'scheduled', '', '', $only );
	}

	/**
	 * Seconds the scheduled tasks of WordPress are late, by the event of this class, which comes
	 * every 15 minutes (0: they run). Where the visits run them (no DISABLE_WP_CRON) a website
	 * nobody visits at night is late every morning and nothing is wrong: only a whole day counts.
	 *
	 * @return int
	 */
	public static function late() {
		$other = is_multisite() && ! is_main_site();
		if ( $other ) {
			switch_to_blog( get_main_site_id() );
		}
		$next = (int) wp_next_scheduled( self::CRON_HOOK );
		if ( $other ) {
			restore_current_blog();
		}
		$late = $next ? time() - $next : 0;
		return $late > ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? HOUR_IN_SECONDS : DAY_IN_SECONDS ) ? $late : 0;
	}

	/**
	 * How often a backup can be made, in hours (0: only by hand).
	 *
	 * @return array Hours => label.
	 */
	public static function frequencies() {
		return array(
			0   => __( 'Manual only', 'apg-backup-suite' ),
			1   => __( 'Every hour', 'apg-backup-suite' ),
			2   => __( 'Every 2 hours', 'apg-backup-suite' ),
			4   => __( 'Every 4 hours', 'apg-backup-suite' ),
			8   => __( 'Every 8 hours', 'apg-backup-suite' ),
			12  => __( 'Every 12 hours', 'apg-backup-suite' ),
			24  => __( 'Daily', 'apg-backup-suite' ),
			168 => __( 'Weekly', 'apg-backup-suite' ),
			336 => __( 'Fortnightly', 'apg-backup-suite' ),
			720 => __( 'Monthly', 'apg-backup-suite' ),
		);
	}

	/**
	 * Whether a part is due.
	 *
	 * @param string $part files or db.
	 * @param int    $now  Now (for tests).
	 * @return bool
	 */
	public static function due( $part, $now = 0 ) {
		$next = self::next_of( $part );
		return null !== $next && ( $now ? $now : time() ) >= $next;
	}

	/**
	 * When a part of the schedule of the plugin is due next.
	 *
	 * @param string $part files or db.
	 * @return int|null Timestamp (0: as soon as possible), or null when it is made only by hand.
	 */
	public static function next_of( $part ) {
		$hours = (int) APG_Backup_Settings::get( 'files' === $part ? 'files_every' : 'db_every' );
		$last  = (int) APG_Backup_State::get( 'last_' . $part, 0 );
		if ( 0 === $hours ) {
			return null;
		}
		if ( -1 === $hours ) {
			// A cron expression: the first minute it matches after the last backup. One that is
			// not valid any more (written by hand in the options) works as daily.
			$at = $last ? APG_Backup_Cron::next( (string) APG_Backup_Settings::get( 'files' === $part ? 'files_cron' : 'db_cron' ), $last ) : 0;
			return null === $at ? self::next( $last, 24 ) : $at;
		}
		return self::next( $last, $hours );
	}

	/**
	 * When a backup due at a time can start: one already due, out of the hours of the settings,
	 * waits for them, and the screens said «as soon as possible».
	 *
	 * @param int $when Timestamp.
	 * @return int Timestamp.
	 */
	public static function in_hours( $when ) {
		$wait = $when <= time() ? APG_Backup_Runner::window_wait( 'scheduled' ) : 0;
		return $wait ? time() + $wait : (int) $when;
	}

	/**
	 * When a part is due next.
	 *
	 * @param int $last  Last successful backup of that part (0: never).
	 * @param int $hours Hours between backups.
	 * @return int Timestamp.
	 */
	public static function next( $last, $hours ) {
		if ( ! $last ) {
			return 0;
		}
		// Ten minutes of margin: a backup that started a little late does not push the next one.
		$earliest = $last + $hours * HOUR_IN_SECONDS - 10 * MINUTE_IN_SECONDS;
		if ( $hours < 24 ) {
			return $earliest;
		}

		// Daily or longer: the first start time at least an hour after the last backup, a day less
		// than the interval (daily: the next start time; weekly: the one six days later).
		$earliest      = $last + ( $hours - 24 ) * HOUR_IN_SECONDS + HOUR_IN_SECONDS;
		list( $h, $m ) = array_map( 'intval', explode( ':', (string) APG_Backup_Settings::get( 'start_time' ) ) );
		$zone          = wp_timezone();

		// A day chosen: weekly and fortnightly on a day of the week, monthly on a day of the month.
		// The first such day once a day has passed (eight for fortnightly), so it never repeats on
		// the same day, and a month never goes without its backup (days 1–28 only).
		$weekday  = (int) APG_Backup_Settings::get( 'start_weekday' );
		$monthday = (int) APG_Backup_Settings::get( 'start_monthday' );
		$on_week  = $weekday && in_array( (int) $hours, array( 168, 336 ), true );
		$on_month = $monthday && 720 === (int) $hours;
		if ( $on_week || $on_month ) {
			$earliest = $last + ( 336 === (int) $hours ? 8 : 1 ) * DAY_IN_SECONDS - 10 * MINUTE_IN_SECONDS;
		}
		$day = ( new DateTimeImmutable( '@' . $earliest ) )->setTimezone( $zone )->setTime( $h, $m );
		for ( $i = 0; $i < 400; $i++ ) {
			$fits = ( ! $on_week || (int) $day->format( 'N' ) === $weekday ) && ( ! $on_month || (int) $day->format( 'j' ) === $monthday );
			if ( $fits && $day->getTimestamp() >= $earliest ) {
				break;
			}
			$day = $day->modify( '+1 day' );
		}
		return $day->getTimestamp();
	}

	/**
	 * Notes the backups that finished.
	 *
	 * @param array $job Job.
	 * @return void
	 */
	public static function done( array $job ) {
		// A backup before an update, or one sent to another website, is not the backup of the
		// schedule: it did not go to the destinations of every day.
		if ( 'backup' !== $job['type'] || 'done' !== $job['status'] ) {
			return;
		}
		if ( in_array( isset( $job['state']['reason'] ) ? $job['state']['reason'] : '', array( 'before-update', 'migration' ), true ) ) {
			// It counts for the rest before a backup after changes: on a real site one
			// began two seconds after the backup before an update.
			$ended = empty( $job['finished'] ) ? time() : (int) $job['finished'];
			APG_Backup_State::set( 'last_apart', array( $ended, max( 0, $ended - (int) $job['started'] ) ) );
			if ( 'before-update' === $job['state']['reason'] ) {
				APG_Backup_State::set( 'last_before', $ended );
			}
			return;
		}
		// The schedule counts from the start of a backup; what is shown, from its end: one that
		// took two days was «2 days ago» the minute it finished.
		APG_Backup_State::set( 'last_done', empty( $job['finished'] ) ? time() : (int) $job['finished'] );
		APG_Backup_State::set( 'last_took', max( 0, ( empty( $job['finished'] ) ? time() : (int) $job['finished'] ) - (int) $job['started'] ) );
		// Each destination with a schedule of its own that received it counts from now.
		$own = array();
		foreach ( isset( $job['state']['targets'] ) ? (array) $job['state']['targets'] : array() as $target ) {
			$dest = APG_Backup_Destinos::get( (string) $target[0] );
			if ( $dest && APG_Backup_Destinos::every( $dest ) ) {
				APG_Backup_State::set( 'last_dest_' . $dest['id'], (int) $job['started'] );
				$own[] = $dest['id'];
			}
		}
		// A backup only for those destinations is not one of the schedule of the plugin.
		$only = isset( $job['state']['args']['dests'] ) ? (array) $job['state']['args']['dests'] : array();
		if ( $only && ! array_diff( $only, $own ) ) {
			return;
		}
		$what = isset( $job['state']['what'] ) ? $job['state']['what'] : 'full';
		if ( 'db' !== $what ) {
			APG_Backup_State::set( 'last_files', (int) $job['started'] );
		}
		if ( 'files' !== $what ) {
			APG_Backup_State::set( 'last_db', (int) $job['started'] );
		}
	}
}
