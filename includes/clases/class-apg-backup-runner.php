<?php
/**
 * Runner of the jobs: backups and restores, in short steps that resume.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs one job at a time across as many requests as it takes.
 *
 * A job is a list of phases (APG_Backup_Fase). Each request runs the current phase until the
 * step is spent (the setting "seconds per step"), saves the state and asks for the next request.
 * No request ever runs long enough to hit the time limit of the host, and a request that dies
 * halfway (a timeout, a restart of PHP) only loses its own step: the next one starts again from
 * the last saved state.
 *
 * The next request is asked for in two ways, because neither is always available:
 *
 * - A request of the site to itself (loopback), answered at once and run in the background.
 * - A scheduled event a little later, the watchdog: if the loopback never arrives, WP-Cron (or a
 *   real cron calling wp-cron.php, or the external trigger) carries on.
 *
 * The job is kept in APG_Backup_State, never in an option: see there why.
 *
 * Only one step runs at a time: a lock of the database (GET_LOCK) is held during the step. The
 * database frees it by itself if the request dies, so a crashed step never blocks the job.
 */
final class APG_Backup_Runner {

	/**
	 * Name of the current job in APG_Backup_State.
	 */
	const OPTION = 'job';

	/**
	 * Name of the last finished job in APG_Backup_State, for the screens.
	 */
	const OPTION_LAST = 'last_job';

	/**
	 * State key of a request to cancel (the ID of the job).
	 */
	const OPTION_CANCEL = 'cancel';

	/**
	 * State key of a job set aside for a more urgent one, taken up again when that one ends.
	 */
	const OPTION_PARKED = 'parked';

	/**
	 * Types of job that give way to an urgent one: they only read, or (free) delete what no backup needs, so stopping them between two
	 * steps and going on later changes nothing. A restore test of a big site lasts hours, and while
	 * it ran every update went on without its backup (seen on a real site: six, the core among them).
	 */
	const YIELDS = array( 'verify', 'free' );

	/**
	 * Phases in which a conversion of an old backup gives way too: until it writes its snapshot,
	 * what it puts on the destination goes only to the history of its own run (backwards), never
	 * to the mirror a backup reads and changes. A backup in between does not delete old backups
	 * while it waits (APG_Backup_Fase_Retener), so nothing it relies on goes. Seen on a real site:
	 * eight updates without their backup, one of them the core, while the old backups converted.
	 */
	const YIELDS_CONVERT = array( 'fetch', 'prepare', 'scan', 'files', 'database' );

	/**
	 * Watchdog event.
	 */
	const CRON_HOOK = 'apg_backup_paso';

	/**
	 * AJAX action of the loopback.
	 */
	const AJAX = 'apg_backup_paso';

	/**
	 * Seconds after which the watchdog takes over.
	 */
	const WATCHDOG = 90;

	/**
	 * Seconds a step may last beyond its own length before PHP ends it: far more than any
	 * single call to a destination needs, so only one that hangs reaches it.
	 */
	const STEP_LIMIT = 300;

	/**
	 * State: the step that is running, array( job, when it began, whether nudge() already asked
	 * for another ). Gone when the step ends; still there with the lock free, the step was cut.
	 */
	const OPTION_OPEN = 'step_open';

	/**
	 * State: where the step that is running was (the last thing said to APG_Backup_Http::$rastro)
	 * and the error PHP ended it with, if it told: for the activity, when it is cut.
	 */
	const OPTION_WHERE = 'step_where';

	/**
	 * Seconds after which the screen takes a step whose lock is free for one that was cut.
	 */
	const CUT_AFTER = 10;

	/**
	 * Times a temporary error is retried before the job fails.
	 */
	const MAX_RETRIES = 5;

	/**
	 * State: how long the job has been standing still, array( job, fingerprint of its work, steps
	 * that left it as it was, since when, how many of them were cut ). See still().
	 */
	const OPTION_STILL = 'still';

	/**
	 * Steps in a row that leave the job as it was, and seconds they have to span, before it is
	 * stopped. Both: many quick cuts while a server restarts are not a job that cannot go on.
	 */
	const STILL_STEPS = 10;
	const STILL_TIME  = 3600;

	/**
	 * Steps cut in a row at the same place for lack of memory after which a job is stopped.
	 */
	const MEMORY_STEPS = 5;

	/**
	 * Types stopped when they stand still. Stopping one of these changes nothing on the website; a
	 * restore, a replacement or a copy of a test environment is left to go on, and only said.
	 */
	const STILL_STOPS = array( 'backup', 'verify', 'convert', 'export', 'free', 'fetch' );

	/**
	 * Seconds late the event of the next step may be before a visit takes it (see tend()).
	 */
	const LATE = 60;

	/**
	 * State: the turn of this website among those of its server, array( job, first time it had to
	 * wait, last time it had to wait, last time it got it ). See turn().
	 */
	const OPTION_TURN = 'turn_wait';

	/**
	 * Seconds waiting for the turn after which a step queues for it instead of only looking, and
	 * after which it works without it: nobody should hold it that long.
	 */
	const TURN_QUEUE = 120;
	const TURN_MOST  = 7200;

	/**
	 * Seconds after which a wait (the load, the turn) is no longer said to go on. Many servers run
	 * the scheduled tasks every five minutes: with two, the wait showed only now and then.
	 */
	const WAIT_SHOWN = 360;

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'step' ) );
		add_action( 'wp_ajax_' . self::AJAX, array( __CLASS__, 'ajax' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX, array( __CLASS__, 'ajax' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'tend' ) );
		// After the plugins that replace the cron of WordPress: they answer first.
		add_filter( 'pre_unschedule_event', array( __CLASS__, 'gone' ), PHP_INT_MAX, 4 );
	}

	/**
	 * Types of job and their phases.
	 *
	 * @return array Type => list of phase name => class name (or factory callable).
	 */
	public static function types() {
		/**
		 * Types of job and their phases, in order.
		 *
		 * @param array $types Type => array( phase name => class name or callable returning an
		 *                     APG_Backup_Fase ).
		 */
		return (array) apply_filters( 'apg_backup_tipos', array() );
	}

	/**
	 * The current job, or null.
	 *
	 * @return array|null
	 */
	public static function current() {
		$job = APG_Backup_State::get( self::OPTION );
		return is_array( $job ) && ! empty( $job['id'] ) ? $job : null;
	}

	/**
	 * The job set aside for a more urgent one, or null.
	 *
	 * Not one that is running again or has already ended: when the server goes down just after a
	 * job takes its place back, its row here can outlive the crash (the database loses its last
	 * writes), and with the place taken by a job that was over, no conversion gave way any more and
	 * no backup was made (seen on a real site, for a whole night). It is not deleted here: start()
	 * writes it an instant before the new job, and read then it would be lost.
	 *
	 * @return array|null
	 */
	public static function parked() {
		$parked = APG_Backup_State::get( self::OPTION_PARKED );
		if ( ! is_array( $parked ) || empty( $parked['id'] ) ) {
			return null;
		}
		foreach ( array( self::OPTION, self::OPTION_LAST ) as $slot ) {
			$job = APG_Backup_State::get( $slot );
			if ( is_array( $job ) && isset( $job['id'] ) && $job['id'] === $parked['id'] ) {
				return null;
			}
		}
		return $parked;
	}

	/**
	 * Whether a job is running.
	 *
	 * @return bool
	 */
	public static function busy() {
		$job = self::current();
		return $job && 'running' === $job['status'];
	}

	/**
	 * Whether a job is running that a backup of the website has to wait for: any but the test of a
	 * backup or a conversion of an old one that can be set aside (YIELDS_CONVERT). The test of a
	 * real shop with 110,000 files took four days, and no backup was made in them. The old backups
	 * of a real site took days to convert, one after another, and in all that time no scheduled
	 * backup was made nor could one be asked for by hand: only those before an update.
	 *
	 * @return bool
	 */
	public static function in_the_way() {
		if ( ! self::busy() ) {
			return false;
		}
		$job = self::current();
		// Nor a scheduled backup that only waits for its hours: start() sets it aside for any job.
		return ( ! in_array( $job['type'], array( 'convert', 'verify' ), true ) && ! self::waits_window( $job ) ) || ! self::yields( $job ) || self::parked() || self::cancelled( $job );
	}

	/**
	 * Starts a job.
	 *
	 * @param string $type    Type of job (a key of types()).
	 * @param array  $args    Arguments, kept in the state as $state['args'].
	 * @param bool   $urgent  Whether a running job of YIELDS is set aside for this one (it goes on
	 *                        when this one ends).
	 * @param int    $patience Most seconds an urgent job waits for the step that is running (null =
	 *                        a whole step): an update waits less, with the site in maintenance.
	 * @return array|WP_Error The job, or why it did not start.
	 */
	public static function start( $type, array $args = array(), $urgent = false, $patience = null ) {
		$types = self::types();
		if ( empty( $types[ $type ] ) ) {
			return new WP_Error( 'apg_backup_unknown_type', __( 'Unknown type of job.', 'apg-backup-suite' ) );
		}
		// Checking that nothing runs and writing the new job happen under the lock of the steps:
		// a scheduled backup started by WP-Cron and a manual one started at the same instant
		// would otherwise both see "free" and overwrite each other.
		global $wpdb;
		$lock = self::lock_name();
		// An urgent job waits for the step that is running to end: a step lasts "seconds per step".
		$wait = $urgent ? (int) APG_Backup_Settings::get( 'step_seconds' ) + 30 : 5;
		if ( $urgent && null !== $patience ) {
			$wait = max( 0, min( $wait, (int) $patience ) );
		}
		if ( ! (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, $wait ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
			return new WP_Error( 'apg_backup_busy', __( 'Another backup or restore is running. Wait for it to finish or cancel it.', 'apg-backup-suite' ) );
		}
		try {
			$current = self::current();
			if ( self::busy() ) {
				// A scheduled backup that only waits for its hours gives way to any job, not only to an
				// urgent one: on a real shop it took the slot back at the end of a backup
				// before an update, and the test of the switch, started right after, found it busy.
				$yields = $urgent ? self::yields( $current ) : self::waits_window( $current );
				if ( ! $yields || self::parked() || self::cancelled( $current ) ) {
					return new WP_Error( 'apg_backup_busy', __( 'Another backup or restore is running. Wait for it to finish or cancel it.', 'apg-backup-suite' ) );
				}
				APG_Backup_State::set( self::OPTION_PARKED, $current );
				APG_Backup_Log::add( 'info', 'The job gives way to a more urgent one and goes on after it', array( 'type' => $type ), $current['id'] );
			}
			$job = self::create( $type, $args );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
		}

		APG_Backup_Log::add( 'info', 'Job started', array( 'type' => $type ), $job['id'] );
		/**
		 * A backup or a restore started.
		 *
		 * @param array $job Job.
		 */
		do_action( 'apg_backup_trabajo_empezado', $job );
		self::kick( $job );

		return $job;
	}

	/**
	 * Whether a running job may be set aside for an urgent one: one that only reads, or a
	 * conversion before it writes its snapshot.
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	public static function yields( array $job ) {
		$type = isset( $job['type'] ) ? (string) $job['type'] : '';
		if ( in_array( $type, self::YIELDS, true ) ) {
			return true;
		}
		// A scheduled backup that waits for its hours and has not taken a step yet has written
		// nothing. On a real shop one started at 09:35 with hours from 01:00 to 07:00
		// kept the place all day, and every backup before an update was refused.
		if ( self::waits_window( $job ) ) {
			return true;
		}
		$phase = isset( $job['phases'], $job['phase'] ) && isset( $job['phases'][ (int) $job['phase'] ] ) ? (string) $job['phases'][ (int) $job['phase'] ] : '';
		return 'convert' === $type && in_array( $phase, self::YIELDS_CONVERT, true );
	}

	/**
	 * Whether a job is a scheduled backup that waits for its hours and has not taken a step yet:
	 * it has written nothing, so any other job may set it aside.
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	public static function waits_window( array $job ) {
		$reason = isset( $job['state']['args']['reason'] ) ? (string) $job['state']['args']['reason'] : '';
		return isset( $job['type'] ) && 'backup' === $job['type'] && empty( $job['steps'] ) && self::window_wait( $reason ) > 0;
	}

	/**
	 * Writes a new job.
	 *
	 * @param string $type Type.
	 * @param array  $args Arguments.
	 * @return array
	 */
	private static function create( $type, array $args ) {
		$types = self::types();
		$job   = array(
			'id'      => gmdate( 'YmdHis' ) . '-' . strtolower( wp_generate_password( 6, false, false ) ),
			'type'    => $type,
			'phases'  => array_keys( $types[ $type ] ),
			'phase'   => 0,
			'status'  => 'running',
			'started' => time(),
			'updated' => time(),
			'steps'   => 0,
			'retries' => 0,
			'error'   => '',
			'state'   => array( 'args' => $args ),
		);
		APG_Backup_State::set( self::OPTION, $job );
		return $job;
	}

	/**
	 * Cancels the running job. The phase that is running finishes its step and stops.
	 *
	 * @param string $id Only this job ('' for whichever runs).
	 * @return bool Whether a job was cancelled.
	 */
	public static function cancel( $id = '' ) {
		global $wpdb;
		$job = self::current();
		if ( ! $job || 'running' !== $job['status'] || ( '' !== (string) $id && (string) $job['id'] !== (string) $id ) ) {
			return false;
		}
		// The request stays until the job really stops: a step running now sees it after its
		// current phase call and closes the job itself; it can never bring it back.
		APG_Backup_State::set( self::OPTION_CANCEL, $job['id'] );
		APG_Backup_Log::add( 'warning', 'Job cancelled', array(), $job['id'] );

		$lock = self::lock_name();
		if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
			try {
				// Only the job that was asked to stop: another one started meanwhile goes on.
				$asked = $job['id'];
				$job   = self::current();
				if ( $job && 'running' === $job['status'] && $job['id'] === $asked ) {
					$job['status'] = 'cancelled';
					self::finish( $job );
				}
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
			}
		}
		return true;
	}

	/**
	 * Whether the job was asked to stop.
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	private static function cancelled( array $job ) {
		return (string) APG_Backup_State::get( self::OPTION_CANCEL, '' ) === (string) $job['id'];
	}

	/**
	 * From here to the end of this request, every change to the scheduled tasks starts from the
	 * list as it is in the database.
	 *
	 * WordPress keeps all of them in one option, read once per request and written whole. A step
	 * lasts twenty seconds or more: what it wrote at its end was the list of its beginning, and
	 * the tasks that wp-cron had run meanwhile, of WordPress or of any plugin, were due again
	 * (seen on real sites: everything overdue for as long as a job of ours ran).
	 *
	 * @return void
	 */
	public static function fresh_cron() {
		foreach ( array( 'pre_schedule_event', 'pre_reschedule_event', 'pre_unschedule_event', 'pre_clear_scheduled_hook', 'pre_unschedule_hook' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'reread_cron' ), 1 );
		}
	}

	/**
	 * Forgets the list of scheduled tasks this request has in memory, before it is changed.
	 *
	 * @param mixed $pre What the filter got.
	 * @return mixed The same.
	 */
	public static function reread_cron( $pre ) {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'cron', 'options' );
		return $pre;
	}

	/**
	 * An event of ours that WordPress is about to take away and is no longer there. wp-cron.php goes
	 * through the list it read when it began, and meanwhile a step asked for by the website itself
	 * has taken the event away and scheduled the next one. With its old list, WordPress wrote it
	 * whole and the next step was lost until revive(); with the new one there was nothing to write
	 * and it noted «could_not_set» in the error log. So: read the list again, and if the event is
	 * gone it is already done.
	 *
	 * @param mixed  $pre       What the filter got (null: nobody has answered).
	 * @param int    $timestamp Time of the event.
	 * @param string $hook      Hook of the event.
	 * @param array  $args      Its arguments.
	 * @return mixed The same, or true if the event is gone.
	 */
	public static function gone( $pre, $timestamp, $hook, $args ) {
		if ( null !== $pre || 0 !== strpos( (string) $hook, 'apg_backup_' ) ) {
			return $pre;
		}
		self::reread_cron( null );
		return wp_get_scheduled_event( $hook, $args, $timestamp ) ? null : true;
	}

	/**
	 * Asks for the next step: the loopback now, and the watchdog a little later.
	 *
	 * @param array $job Job.
	 * @return void
	 */
	public static function kick( array $job ) {
		self::fresh_cron();
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_schedule_single_event( time() + self::WATCHDOG, self::CRON_HOOK );

		// In low-load mode the steps are spaced out: only the watchdog carries on.
		if ( APG_Backup_Settings::get( 'low_load' ) ) {
			return;
		}
		self::call( $job );
	}

	/**
	 * The request of the site to itself that runs a step.
	 *
	 * @param array $job Job.
	 * @return void
	 */
	private static function call( array $job ) {
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of WordPress core.
				'body'      => array(
					'action' => self::AJAX,
					'job'    => $job['id'],
					'key'    => self::key( $job['id'] ),
					'light'  => APG_Backup_Settings::get( 'light_steps' ) ? APG_Backup_Proteccion::mu_signature( $job['id'] ) : '',
				),
			)
		);
	}

	/**
	 * Takes up a job whose next step is late: on a visit to the website, whoever makes it, and when
	 * MainWP asks. The watchdog is an event of WP-Cron, and on servers with DISABLE_WP_CRON and
	 * no cron of their own (seen on several real sites) nobody runs it: one step cut by the server
	 * and the job stood still for days. With the cron working the event is never late, and all this
	 * costs is a look at the list of events, which WordPress has already loaded.
	 *
	 * @return bool Whether it asked for the step.
	 */
	public static function tend() {
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( ! $next || $next > time() - self::LATE || wp_doing_cron() ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only to leave alone the request that is already a step.
		if ( wp_doing_ajax() && isset( $_POST['action'] ) && self::AJAX === $_POST['action'] ) {
			return false;
		}
		$job = self::current();
		if ( ! $job || 'running' !== $job['status'] || time() - (int) APG_Backup_State::get( 'tended', 0 ) < self::LATE ) {
			return false;
		}
		APG_Backup_State::set( 'tended', time() );
		self::fresh_cron();
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_schedule_single_event( time() + self::WATCHDOG, self::CRON_HOOK );
		// Also in low-load mode: its steps are spaced by this same event, and it is already late.
		self::call( $job );
		return true;
	}

	/**
	 * Notes whether the last step left the job as it was, cut or not. A step that dies is taken up
	 * again and one that ends without moving on is followed by another: with nobody counting, a
	 * job could repeat the same step for ever and look as if it were copying (seen on real sites:
	 * days on the same file).
	 *
	 * @param array $job Job, before its next step.
	 * @param bool  $cut Whether the last step was cut.
	 * @return array array( job, fingerprint, steps, since, cuts ).
	 */
	private static function still( array $job, $cut ) {
		$print = md5( $job['phase'] . '|' . wp_json_encode( $job['state'] ) );
		$still = APG_Backup_State::get( self::OPTION_STILL );
		if ( ! is_array( $still ) || ! isset( $still[4] ) || $still[0] !== $job['id'] || $still[1] !== $print ) {
			$still = array( $job['id'], $print, 0, time(), 0 );
		} else {
			++$still[2];
			$still[4] += $cut ? 1 : 0;
		}
		APG_Backup_State::set( self::OPTION_STILL, $still );
		return $still;
	}

	/**
	 * Since when the job that is running does not move on, for the screens and the notices.
	 *
	 * @return int Time (0: it moves on, it waits on purpose, or nothing runs).
	 */
	public static function idle_since() {
		$job = self::current();
		if ( ! $job || 'running' !== $job['status'] || ! empty( $job['retries'] ) || self::hours_wait( $job ) ) {
			return 0;
		}
		$load = APG_Backup_State::get( 'load_now' );
		if ( self::waits_turn( $job ) || ( is_array( $load ) && isset( $load[1] ) && $load[0] === $job['id'] && $load[1] > time() - self::WAIT_SHOWN ) ) {
			return 0;
		}
		$since = (int) $job['updated'];
		$still = APG_Backup_State::get( self::OPTION_STILL );
		if ( is_array( $still ) && isset( $still[4] ) && $still[0] === $job['id'] && $still[2] >= 3 ) {
			$since = min( $since, (int) $still[3] );
		}
		return time() - $since >= self::STILL_TIME ? $since : 0;
	}


	/**
	 * Takes up a running job whose next step is no longer scheduled. On a real site the event of the
	 * watchdog vanished from the cron of WordPress (the cron array saved again by another request)
	 * and the job waited for ever; the scheduler, every 15 minutes, puts it back.
	 *
	 * @return void
	 */
	public static function revive() {
		if ( self::busy() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::CRON_HOOK );
		}
	}

	/**
	 * Asks for a new step at once when the server cut the last one halfway: the lock of a request
	 * that dies is freed with its connection to the database, but its mark stays. Without this
	 * the job stood still until the watchdog, a minute or more (seen on LiteSpeed). Once per
	 * step: if the loopback does not arrive either, the watchdog and the screen carry on.
	 *
	 * @return bool Whether it asked for it.
	 */
	public static function nudge() {
		global $wpdb;

		$open = APG_Backup_State::get( self::OPTION_OPEN );
		$job  = self::current();
		if ( ! is_array( $open ) || ! isset( $open[1] ) || ! empty( $open[2] ) || ! $job || 'running' !== $job['status'] || $open[0] !== $job['id'] || time() - (int) $open[1] < self::CUT_AFTER ) {
			return false;
		}
		if ( APG_Backup_Settings::get( 'low_load' ) || 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', self::lock_name() ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
			return false;
		}
		APG_Backup_State::set( self::OPTION_OPEN, array( $open[0], $open[1], 1 ) );
		self::kick( $job );
		return true;
	}

	/**
	 * Whether the step that was asked for never came: some hosts (and WordPress Playground) do not
	 * let a website call itself, and then each step waited a whole minute for the screen. A step
	 * takes the lock and leaves its mark as soon as it begins, so with no mark and nothing saved
	 * for CUT_AFTER seconds nobody is working. If the call only comes late, it finds the lock
	 * taken. A job that waits on purpose (low load, a retry, its hours, a busy server) is not one.
	 *
	 * @return bool
	 */
	public static function forsaken() {
		$job = self::current();
		if ( ! $job || 'running' !== $job['status'] || ! empty( $job['retries'] ) || time() - (int) $job['updated'] < self::CUT_AFTER ) {
			return false;
		}
		$open = APG_Backup_State::get( self::OPTION_OPEN );
		if ( APG_Backup_Settings::get( 'low_load' ) || ( is_array( $open ) && isset( $open[0] ) && $open[0] === $job['id'] ) ) {
			return false;
		}
		if ( self::waits_turn( $job ) ) {
			return false;
		}
		if ( 'backup' !== $job['type'] ) {
			return true;
		}
		$load = APG_Backup_State::get( 'load_now' );
		if ( is_array( $load ) && isset( $load[1] ) && $load[0] === $job['id'] && $load[1] > time() - MINUTE_IN_SECONDS ) {
			return false;
		}
		return ! self::hours_wait( $job );
	}

	/**
	 * Whether this request is inside a step.
	 *
	 * @var bool
	 */
	private static $inside = false;

	/**
	 * The last place noted in this step: the same one is not written again.
	 *
	 * @var string
	 */
	private static $at = '';

	/**
	 * Who ended the request from the website itself (wp_die), without an error of PHP.
	 *
	 * @var string
	 */
	private static $ended = '';

	/**
	 * Errors that end a request.
	 */
	const FATAL = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR );

	/**
	 * Notes where the step is, and the error PHP ends the request with. A process that crashes
	 * runs nothing more, so with no error noted the place is all there is to know.
	 *
	 * @return void
	 */
	private static function watch() {
		static $ready = false;

		self::$inside = true;
		self::$at     = '';
		self::$ended  = '';

		// After a fatal error, a silenced warning of whatever another plugin does on shutdown takes
		// its place in error_get_last(), and the activity said that nothing had failed. From then
		// on no warning is noted; until then everything goes on as it was.
		$before = null;
		$before = set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Only while the step runs, see unwatch().
			static function () use ( &$before ) {
				$last = error_get_last();
				if ( $last && in_array( (int) $last['type'], self::FATAL, true ) ) {
					return true;
				}
				return $before ? call_user_func_array( $before, func_get_args() ) : false;
			}
		);
		if ( $ready ) {
			return;
		}
		$ready = true;

		// Something of the website may end the request in the middle of a step with a page of its
		// own, and PHP sees no error: the object cache of Redis does it when it loses its server.
		foreach ( array( 'wp_die_ajax_handler', 'wp_die_json_handler', 'wp_die_handler' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'note_die' ), 9999 );
		}
		add_action( 'redis_object_cache_error', array( __CLASS__, 'note_cache' ), 10, 2 );

		APG_Backup_Http::$rastro = static function ( $where, $now = true ) {
			static $noted = 0.0;
			if ( self::$inside && (string) $where !== self::$at ) {
				self::$at = (string) $where;
				// A write in the database for each small file was half of those of a first backup.
				if ( ! $now && microtime( true ) - $noted < 1 ) {
					return;
				}
				$noted = microtime( true );
				APG_Backup_State::set(
					self::OPTION_WHERE,
					array(
						'where'  => (string) $where,
						'memory' => size_format( memory_get_usage( true ) ),
					)
				);
			}
		};
		register_shutdown_function(
			static function () {
				if ( ! self::$inside ) {
					return;
				}
				$error = error_get_last();
				$fatal = $error && in_array( (int) $error['type'], self::FATAL, true );
				$ended = '' === self::$ended ? 'exit' : self::$ended;
				APG_Backup_State::set(
					self::OPTION_WHERE,
					( '' === self::$at ? array() : array( 'where' => self::$at ) ) + (array) APG_Backup_State::get( self::OPTION_WHERE, array() ) + array(
						'php'   => $fatal ? substr( strtok( (string) $error['message'], "\n" ), 0, 200 ) . ' (' . basename( (string) $error['file'] ) . ':' . (int) $error['line'] . ')' : $ended,
						'peak'  => size_format( memory_get_peak_usage( true ) ),
						'limit' => (string) ini_get( 'memory_limit' ),
					)
				);
			}
		);
	}

	/**
	 * The step ended by itself: warnings are again of whoever had them.
	 *
	 * @return void
	 */
	private static function unwatch() {
		if ( self::$inside ) {
			self::$inside = false;
			restore_error_handler();
		}
	}

	/**
	 * Notes what the website says when it ends the request in the middle of a step.
	 *
	 * @param callable $handler Who shows the message.
	 * @return callable
	 */
	public static function note_die( $handler ) {
		if ( ! self::$inside ) {
			return $handler;
		}
		return static function ( $message, $title = '', $args = array() ) use ( $handler ) {
			if ( '' === self::$ended ) {
				$text        = is_wp_error( $message ) ? $message->get_error_message() : ( is_scalar( $message ) ? (string) $message : '' );
				$text        = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( str_replace( '<', ' <', $text ) ) ) );
				self::$ended = 'wp_die' . ( '' === $text ? '' : ': ' . mb_substr( $text, 0, 200 ) );
			}
			call_user_func( $handler, $message, $title, $args );
		};
	}

	/**
	 * Notes that the object cache lost its server, before it ends the request.
	 *
	 * @param mixed  $error   Exception.
	 * @param string $message Its message.
	 * @return void
	 */
	public static function note_cache( $error, $message = '' ) {
		if ( self::$inside ) {
			self::$ended = 'object cache error: ' . mb_substr( wp_strip_all_tags( (string) $message ), 0, 200 );
		}
	}

	/**
	 * Key of the loopback of a job: nobody else can make the site run a step.
	 *
	 * @param string $job_id ID of the job.
	 * @return string
	 */
	private static function key( $job_id ) {
		return hash_hmac( 'sha256', 'apg_backup_paso|' . $job_id, wp_salt( 'auth' ) );
	}

	/**
	 * Answers the loopback and runs the step after closing the connection.
	 *
	 * @return void
	 */
	public static function ajax() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Authenticated with an HMAC of the job: the loopback has no user and no nonce.
		$job_id = isset( $_POST['job'] ) ? sanitize_text_field( wp_unslash( $_POST['job'] ) ) : '';
		$key    = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		// phpcs:enable

		$job = self::current();
		if ( ! $job || $job['id'] !== $job_id || ! hash_equals( self::key( $job_id ), $key ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}

		// Hosts may disable it, and then it does not exist (PHP 8): the step runs anyway.
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			// LiteSpeed has its own, as WordPress knows for its cron: the loopback hangs up after a
			// second, and a step still tied to that connection may be ended by the server.
			litespeed_finish_request();
		}

		self::step();
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * Runs one step of the current job.
	 *
	 * Who drives a job in a loop (an update waiting for its backup, WP-CLI) needs to know whether
	 * the step did anything: with the server busy, or the step taken by another request, it comes
	 * back at once, and calling it again straight away only spins and loads the server more.
	 *
	 * @param float $budget Most seconds the step may take (0 = those of the settings). It is
	 *                      also what the cron passes ('' with no arguments).
	 * @return string 'worked', 'waiting' (it has to wait: the server busy, out of its hours),
	 *                'locked' (another request runs the step) or 'idle' (no job running).
	 */
	public static function step( $budget = 0 ) {
		global $wpdb;

		self::fresh_cron();
		$job = self::current();
		if ( ! $job || 'running' !== $job['status'] ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			return 'idle';
		}

		$lock = self::lock_name();
		if ( ! (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
			// Another request is running the step. The watchdog stays scheduled: if that request
			// dies (a hosting that kills it, a connection that never answers), this event was the
			// one that would have taken the job up again, and it has just been spent.
			if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( time() + self::WATCHDOG + (int) APG_Backup_Settings::get( 'step_seconds' ), self::CRON_HOOK );
			}
			return 'locked';
		}

		// The state may have changed while waiting for the lock.
		$job = self::current();

		// The watchdog first: if this step dies (a timeout, a fatal error, PHP restarted), it is
		// what takes the job up again.
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_schedule_single_event( time() + self::WATCHDOG + (int) APG_Backup_Settings::get( 'step_seconds' ), self::CRON_HOOK );

		// Outside the hours of the scheduled backups, with the server busy, or while another website
		// of the server has the turn: wait, without work.
		$wait = $job && 'running' === $job['status'] ? self::wait( $job ) : 0;
		if ( ! $wait && $job && 'running' === $job['status'] && ! self::turn( $job ) ) {
			$wait = MINUTE_IN_SECONDS;
		}
		if ( $wait ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			wp_schedule_single_event( time() + $wait, self::CRON_HOOK );
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
			return 'waiting';
		}

		try {
			if ( $job && 'running' === $job['status'] ) {
				$open  = APG_Backup_State::get( self::OPTION_OPEN );
				$where = (array) APG_Backup_State::get( self::OPTION_WHERE, array() );
				$cut   = is_array( $open ) && isset( $open[1] ) && $open[0] === $job['id'];
				if ( $cut ) {
					APG_Backup_Log::add( 'info', 'The last step was cut halfway: the job goes on', array( 'seconds' => time() - (int) $open[1] ) + $where, $job['id'] );
				}
				$still = self::still( $job, $cut );
				// Out of memory at the same place, time after time: neither waiting nor shorter steps
				// give it more, and an hour of them only loads the server.
				$memory = $cut && $still[4] >= self::MEMORY_STEPS && isset( $where['php'] ) && false !== stripos( (string) $where['php'], 'allowed memory size' );
				if ( ( $memory || ( $still[2] >= self::STILL_STEPS && time() - $still[3] >= self::STILL_TIME ) ) && in_array( $job['type'], self::STILL_STOPS, true ) ) {
					$job['status'] = 'failed';
					$job['error']  = $memory ? 'no_memory' : ( $still[4] >= $still[2] / 2 ? 'step_cut' : 'no_progress' );
					APG_Backup_Log::add(
						'error',
						'The job was stopped: it did not move on',
						array(
							'steps' => $still[2],
							'cuts'  => $still[4],
						) + $where,
						$job['id']
					);
					APG_Backup_State::delete( self::OPTION_OPEN );
					self::finish( $job );
				} else {
					// Cut twice at the same place: the server gives a request less time than the
					// step takes. Shorter steps, each time by half, save what they do before that.
					if ( $still[4] >= 2 ) {
						$short  = max( 5, (int) APG_Backup_Settings::get( 'step_seconds' ) / 2 ** min( 4, $still[4] - 1 ) );
						$budget = (float) $budget > 0 ? min( (float) $budget, $short ) : $short;
					}
					APG_Backup_State::delete( self::OPTION_WHERE );
					APG_Backup_State::set( self::OPTION_OPEN, array( $job['id'], time(), 0 ) );
					// Read now, while the step begins: this option was first asked for after the long
					// queries of a table, and an object cache that had hung up by then ended the step.
					APG_Backup_Storage::base();
					self::watch();
					$job = self::run_step( $job, (float) $budget );
					self::unwatch();
					APG_Backup_State::delete( self::OPTION_OPEN );
				}
			}
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::turn_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
		}

		if ( $job && 'running' === $job['status'] ) {
			if ( ! empty( $job['retries'] ) ) {
				// After a failure the next try waits: 1, 2, 4, 8 and 15 minutes. Straight away, a
				// destination that refuses at once spent every retry in a second (seen on a real
				// site), and a server that blocks repeated connections got more of them.
				wp_clear_scheduled_hook( self::CRON_HOOK );
				wp_schedule_single_event( time() + self::retry_wait( (int) $job['retries'] ), self::CRON_HOOK );
			} else {
				self::kick( $job );
			}
		} else {
			APG_Backup_Storage::tidy_up(); // The slot is free already: whatever this takes, nothing waits for it.
		}
		return 'worked';
	}

	/**
	 * Seconds to wait before the next try of a job that failed.
	 *
	 * @param int $retries Tries already failed.
	 * @return int
	 */
	public static function retry_wait( $retries ) {
		return min( 15, 2 ** max( 0, $retries - 1 ) ) * MINUTE_IN_SECONDS;
	}

	/**
	 * Seconds until the hours of the settings in which a scheduled backup works (0 = now, or a
	 * backup that is not scheduled, or no hours set). A window that crosses midnight works too.
	 *
	 * @param string $reason Why the backup runs (scheduled, manual, before-update...).
	 * @return int
	 */
	public static function window_wait( $reason ) {
		if ( 'scheduled' !== $reason ) {
			return 0;
		}
		$s = APG_Backup_Settings::all();
		if ( '' === $s['window_from'] || '' === $s['window_to'] || $s['window_from'] === $s['window_to'] ) {
			return 0;
		}
		$now  = (int) wp_date( 'G' ) * 60 + (int) wp_date( 'i' );
		$from = (int) substr( $s['window_from'], 0, 2 ) * 60 + (int) substr( $s['window_from'], 3, 2 );
		$to   = (int) substr( $s['window_to'], 0, 2 ) * 60 + (int) substr( $s['window_to'], 3, 2 );
		$in   = $from < $to ? ( $now >= $from && $now < $to ) : ( $now >= $from || $now < $to );
		if ( $in ) {
			return 0;
		}
		return max( 60, ( ( $from - $now + 1440 ) % 1440 ) * 60 );
	}

	/**
	 * Seconds until a job goes on, out of the hours of the settings (0 = it does not wait for
	 * them). Seen on real sites: a scheduled backup caught by the end of its hours with only the old
	 * backups left to delete kept the place until midnight, and no backup after changes was made in
	 * all day.
	 *
	 * - With everything on the destination, it ends: only its list and the old backups are left.
	 * - With backups after changes, those already work at any hour, and this one keeps them from
	 *   being made: it ends too, unless it is the first one, which can take days.
	 *
	 * @param array $job Job.
	 * @return int
	 */
	public static function hours_wait( array $job ) {
		if ( ! isset( $job['type'] ) || 'backup' !== $job['type'] ) {
			return 0;
		}
		$wait = self::window_wait( isset( $job['state']['args']['reason'] ) ? (string) $job['state']['args']['reason'] : '' );
		if ( ! $wait || empty( $job['steps'] ) ) {
			return $wait;
		}
		$phase = isset( $job['phases'], $job['phase'], $job['phases'][ (int) $job['phase'] ] ) ? (string) $job['phases'][ (int) $job['phase'] ] : '';
		if ( in_array( $phase, array( 'finish', 'retain', 'next' ), true ) ) {
			return 0;
		}
		return $wait;
	}

	/**
	 * Seconds a step has to wait before working (0 = it works now).
	 *
	 * - A scheduled backup works only in the hours of the settings (a window that crosses midnight,
	 *   22:00 to 06:00, works too). Backups started by hand, before updates and restores do not wait.
	 * - Any backup waits a minute while the load of the server per processor is above the limit
	 *   (only where PHP can read it), up to an hour in all: then it goes on anyway.
	 *
	 * @param array $job Job.
	 * @return int
	 */
	private static function wait( array $job ) {
		if ( 'backup' !== $job['type'] ) {
			return 0;
		}
		$window = self::hours_wait( $job );
		if ( $window ) {
			return $window;
		}

		$max = (int) APG_Backup_Settings::get( 'max_load' );
		// A value that is not one of the list is what the screen shows: not checked. On
		// a real shop a 2 had reached the database (from where is not known), the
		// screen said «Do not check», and every job waited up to an hour above «2%».
		if ( ! in_array( $max, APG_Backup_Settings::CARGAS, true ) ) {
			$max = 0;
		}
		// The load is per processor: where their number cannot be read, it is not checked
		// (taking one processor would make a server with several wait for nothing).
		if ( $max && self::processors() && function_exists( 'sys_getloadavg' ) && ( time() - (int) $job['started'] ) < HOUR_IN_SECONDS ) {
			$load = sys_getloadavg();
			$pct  = is_array( $load ) ? (int) round( $load[0] / self::processors() * 100 ) : 0;
			if ( $pct > $max ) {
				// For the screen: without it the backup seemed to be copying all this time.
				APG_Backup_State::set( 'load_now', array( $job['id'], time(), $pct, $max ) );
				// Once per job and once every 15 minutes: the activity says why the backup waits,
				// instead of a backup that seems stuck "preparing".
				$aviso = 'load_wait:' . $job['id'];
				if ( (int) APG_Backup_State::get( $aviso, 0 ) < time() - 15 * MINUTE_IN_SECONDS ) {
					APG_Backup_State::set( $aviso, time() );
					APG_Backup_Log::add(
						'info',
						'The server is busy: the backup waits',
						array(
							'load'  => $pct . '%',
							'limit' => $max . '%',
						),
						$job['id']
					);
				}
				return MINUTE_IN_SECONDS;
			}
		}
		return 0;
	}

	/**
	 * Takes the turn of the server for a step. The websites of a server are accounts that see
	 * nothing of each other, but they share its MySQL, and a named lock is one for all its users: only
	 * one website of ours works at a time (seen on a real server: 16 at once, each within its limit
	 * of load when it began, and MySQL restarted). It is held during the step, so it never stays
	 * behind; between steps the one that works usually takes it again, and the first that has waited
	 * for a while queues for it, so a backup of days does not leave the others without theirs.
	 *
	 * Backups asked for by hand or before an update or a restore, and the jobs somebody looks at,
	 * take it if it is free and work anyway if it is not.
	 *
	 * @param array $job Job.
	 * @return bool Whether the step may work.
	 */
	private static function turn( array $job ) {
		global $wpdb;

		// Before MySQL 5.7.5 a connection holds only one lock: this one would free that of the jobs.
		if ( false === stripos( (string) $wpdb->db_server_info(), 'mariadb' ) && version_compare( (string) $wpdb->db_version(), '5.7.5', '<' ) ) {
			return true;
		}
		/**
		 * Whether the websites of the same server take turns to work.
		 *
		 * @param bool  $turns Whether they do.
		 * @param array $job   Job.
		 */
		if ( ! apply_filters( 'apg_backup_turno_servidor', true, $job ) ) {
			return true;
		}
		$reason = isset( $job['state']['args']['reason'] ) ? (string) $job['state']['args']['reason'] : '';
		$waits  = 'backup' === $job['type'] ? in_array( $reason, array( 'scheduled', 'changes' ), true ) : in_array( $job['type'], array( 'verify', 'convert' ), true );
		$state  = APG_Backup_State::get( self::OPTION_TURN );
		$state  = is_array( $state ) && isset( $state[3] ) && $state[0] === $job['id'] ? $state : null;
		$queue  = $waits && $state && time() - $state[1] >= self::TURN_QUEUE ? min( 30, (int) APG_Backup_Settings::get( 'step_seconds' ) + 5 ) : 0;
		// Only one website queues at a time: whoever waits keeps its PHP in memory, and with all the
		// crons of a server at the same minute that was every website of it. The rest look and leave.
		$first = $queue && (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::turn_name() . '_q' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
		$got   = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::turn_name(), $first ? $queue : 0 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
		if ( $first ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::turn_name() . '_q' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
		}

		// Null: this database has no named locks to share.
		if ( null === $got || (int) $got || ! $waits ) {
			if ( $state ) {
				$state[3] = time();
				APG_Backup_State::set( self::OPTION_TURN, $state );
			}
			return true;
		}
		if ( ! $state ) {
			$state = array( $job['id'], time(), 0, 0 );
			APG_Backup_Log::add( 'info', 'Another website of the server is working: the job waits for its turn', array(), $job['id'] );
		} elseif ( time() - max( $state[1], $state[3] ) >= self::TURN_MOST ) {
			APG_Backup_Log::add( 'warning', 'The turn of the server does not come: the job goes on without it', array(), $job['id'] );
			$state[3] = time();
			APG_Backup_State::set( self::OPTION_TURN, $state );
			return true;
		}
		$state[2] = time();
		APG_Backup_State::set( self::OPTION_TURN, $state );
		return false;
	}

	/**
	 * Whether a job is waiting for the turn of its server.
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	public static function waits_turn( array $job ) {
		$state = APG_Backup_State::get( self::OPTION_TURN );
		return is_array( $state ) && isset( $state[3] ) && $state[0] === $job['id'] && $state[2] > $state[3] && $state[2] > time() - self::WAIT_SHOWN;
	}

	/**
	 * Name of the turn: the same for every website of a server, and another on each server that
	 * shares a database server.
	 *
	 * @return string
	 */
	private static function turn_name() {
		return 'apg_backup_turno_' . md5( function_exists( 'php_uname' ) ? (string) php_uname( 'n' ) : '' );
	}

	/**
	 * Processors of the server (0 when they cannot be read: only Linux tells PHP).
	 *
	 * @return int
	 */
	private static function processors() {
		$n = get_site_transient( 'apg_backup_cpus' );
		if ( false === $n ) {
			$n = 0;
			if ( @is_readable( '/proc/cpuinfo' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Outside open_basedir it warns, besides saying no.
				$n = substr_count( (string) file_get_contents( '/proc/cpuinfo' ), "\nprocessor" ) + ( 0 === strpos( (string) file_get_contents( '/proc/cpuinfo' ), 'processor' ) ? 1 : 0 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- File of the system.
			}
			set_site_transient( 'apg_backup_cpus', (int) $n, DAY_IN_SECONDS );
		}
		return (int) $n;
	}

	/**
	 * Whether the step still has its lock. The database frees it when the connection is cut, and
	 * $wpdb connects again without a word: from then on another step could start beside this one.
	 * It is taken back when nobody worked meanwhile.
	 *
	 * @param array $job Job, as this step saved it last.
	 * @return bool
	 */
	private static function holds_lock( array $job ) {
		global $wpdb;
		$lock = self::lock_name();
		if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
			return true;
		}
		if ( ! (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock.
			return false;
		}
		$saved = self::current();
		return ! $saved || $saved['id'] !== $job['id'] || ( (int) $saved['steps'] <= (int) $job['steps'] && (int) $saved['updated'] === (int) $job['updated'] );
	}

	/**
	 * Runs the phases until the step is spent.
	 *
	 * @param array $job    Job.
	 * @param float $budget Most seconds of the step (0 = those of the settings).
	 * @return array The job, updated and saved.
	 */
	private static function run_step( array $job, $budget = 0.0 ) {
		// The step stops itself after step_seconds, but a call to a destination can hang on its
		// own (an FTP data connection that never opens, with TLS in active mode, waits forever).
		// With no limit that request would keep the lock of the jobs for good. With this one PHP
		// ends it, the lock is freed and the watchdog takes the job up again.
		// A function the host disabled does not exist since PHP 8: @ alone would not save the step.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( self::STEP_LIMIT + (int) APG_Backup_Settings::get( 'step_seconds' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- Some hosts forbid it.
		}

		$types    = self::types();
		$phases   = isset( $types[ $job['type'] ] ) ? $types[ $job['type'] ] : array();
		$seconds  = (int) APG_Backup_Settings::get( 'step_seconds' );
		$deadline = microtime( true ) + ( $budget > 0 ? min( $seconds, $budget ) : $seconds );

		++$job['steps'];

		try {
			if ( self::cancelled( $job ) ) {
				$job['status'] = 'cancelled';
			}
			while ( microtime( true ) < $deadline && 'running' === $job['status'] ) {
				$name = isset( $job['phases'][ $job['phase'] ] ) ? $job['phases'][ $job['phase'] ] : null;

				if ( null === $name ) {
					$job['status'] = 'done';
					break;
				}
				if ( ! isset( $phases[ $name ] ) ) {
					throw new APG_Backup_Error( 'unknown_phase', 'Unknown phase: ' . $name );
				}

				$phase = self::make_phase( $phases[ $name ] );
				$done  = $phase->run( $job['state'], $deadline );
				if ( ! self::holds_lock( $job ) ) {
					return $job; // Another step went on from what was saved: nothing is written over it.
				}

				$job['retries'] = 0;
				if ( $done ) {
					APG_Backup_Log::add( 'debug', 'Phase finished', array( 'phase' => $name ), $job['id'] );
					++$job['phase'];
					// A phase may send the job back to an earlier one: the next destination.
					if ( ! empty( $job['state']['goto'] ) ) {
						$to = array_search( $job['state']['goto'], $job['phases'], true );
						unset( $job['state']['goto'] );
						if ( false !== $to ) {
							$job['phase'] = (int) $to;
						}
					}
				}

				if ( self::cancelled( $job ) ) {
					$job['status'] = 'cancelled';
					break;
				}

				// Saved after every call: a request that dies now loses nothing that was done.
				$job['updated'] = time();
				self::save_if_running( $job );
			}
		} catch ( APG_Backup_Error $e ) {
			if ( $e->temporal() && $job['retries'] < self::MAX_RETRIES ) {
				++$job['retries'];
				APG_Backup_Log::add(
					'warning',
					$e->getMessage(),
					array(
						'code'  => $e->codigo(),
						'retry' => $job['retries'],
					),
					$job['id']
				);
			} else {
				$job['status'] = 'failed';
				$job['error']  = $e->codigo();
				APG_Backup_Log::add( 'error', $e->getMessage(), array( 'code' => $e->codigo() ), $job['id'] );
			}
		} catch ( Throwable $e ) {
			$job['status'] = 'failed';
			$job['error']  = 'php_error';
			APG_Backup_Log::add(
				'error',
				$e->getMessage(),
				array(
					'file' => $e->getFile(),
					'line' => $e->getLine(),
				),
				$job['id']
			);
		}

		if ( 'running' === $job['status'] ) {
			self::save_if_running( $job );
		} else {
			self::finish( $job );
		}

		return $job;
	}

	/**
	 * Builds a phase.
	 *
	 * @param string|callable $definition Class name or factory.
	 * @return APG_Backup_Fase
	 * @throws APG_Backup_Error When it is not a phase.
	 */
	private static function make_phase( $definition ) {
		$phase = is_string( $definition ) && class_exists( $definition ) ? new $definition() : ( is_callable( $definition ) ? call_user_func( $definition ) : null );
		if ( ! $phase instanceof APG_Backup_Fase ) {
			throw new APG_Backup_Error( 'unknown_phase', 'Not a phase.' );
		}
		return $phase;
	}

	/**
	 * Saves the job, unless somebody cancelled it in the meantime.
	 *
	 * @param array $job Job.
	 * @return void
	 */
	private static function save_if_running( array $job ) {
		$saved = self::current();
		// Only over itself, still running: a job that was closed meanwhile is never written back.
		if ( ! $saved || $saved['id'] !== $job['id'] || 'running' !== $saved['status'] || self::cancelled( $job ) ) {
			return;
		}
		APG_Backup_State::set( self::OPTION, $job );
	}

	/**
	 * Closes a job: keeps it as the last one and frees the slot.
	 *
	 * @param array $job Job.
	 * @return void
	 */
	private static function finish( array $job ) {
		self::fresh_cron();
		if ( self::cancelled( $job ) ) {
			APG_Backup_State::delete( self::OPTION_CANCEL );
		}
		$job['finished'] = time();
		// Looked at before this job is the last one: what shows that the one set aside had already
		// ended is that it still is.
		$parked = self::parked();
		// A job cancelled or failed never goes on from its working files: they go now, not a
		// day later (a done job tidies up its own).
		if ( 'done' !== $job['status'] ) {
			APG_Backup_Storage::drop_work( $job );
		}
		APG_Backup_State::set( self::OPTION_LAST, $job );
		APG_Backup_State::delete( self::OPTION );
		APG_Backup_State::delete( self::OPTION_STILL );
		wp_clear_scheduled_hook( self::CRON_HOOK );

		// A job set aside takes the slot back before anybody sees it free: what reacts to the end
		// of this one (the queue of conversions, the switch) waits for it, as for any other job.
		if ( $parked && $parked['id'] !== $job['id'] ) {
			$parked['updated'] = time();
			// The backup that ran meanwhile moved versions to the history: the map of where each one
			// is, kept by a test or an export that reads a backup, is old now. With it the test of
			// a real site looked for the blocks of two tables where they no longer were, and
			// took them for missing. Made again from the destination at the next step.
			foreach ( array( 'v', 'x' ) as $work ) {
				if ( isset( $parked['state'][ $work ] ) && is_array( $parked['state'][ $work ] ) ) {
					APG_Backup_Restaurador::forget_moves( $parked['state'][ $work ] );
				}
			}
			// Written in its place before it is taken from here: a request that dies in between
			// leaves it twice, which parked() sees, and not lost.
			APG_Backup_State::set( self::OPTION, $parked );
			APG_Backup_Log::add( 'info', 'The job set aside goes on', array(), $parked['id'] );
		} else {
			$parked = null;
		}
		APG_Backup_State::delete( self::OPTION_PARKED );

		if ( 'done' === $job['status'] ) {
			APG_Backup_Log::add(
				'info',
				'Job finished',
				array(
					'seconds' => $job['finished'] - $job['started'],
					'steps'   => $job['steps'],
				),
				$job['id']
			);
		}

		/**
		 * After a job ends, whatever the outcome (done, failed, cancelled).
		 *
		 * @param array $job The job.
		 */
		do_action( 'apg_backup_trabajo_terminado', $job );

		if ( $parked ) {
			self::kick( $parked );
		}
	}

	/**
	 * Name of the lock, unique per installation.
	 *
	 * @return string
	 */
	private static function lock_name() {
		global $wpdb;
		return substr( 'apg_backup_' . md5( DB_NAME . $wpdb->base_prefix ), 0, 64 );
	}
}
