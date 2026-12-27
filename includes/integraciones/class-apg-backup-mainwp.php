<?php
/**
 * MainWP, child side: APG Backup Suite in the MainWP Dashboard.
 *
 * The Dashboard extension (a separate free plugin, `apg-backup-suite-mainwp`) talks to this site
 * through the MainWP Child's own channel; nothing here opens a route of its own. Two filters of
 * the Child:
 *
 *  - `mainwp_site_sync_others_data`: on every sync, when the Dashboard asks for
 *    `othersData['apg_backup']`, the site adds a summary of its backups.
 *  - `mainwp_child_extra_execution`: one action per request, named in
 *    `$_POST['apg_backup_action']`.
 *
 * What each version answers. Free: status, list, backup now and cancel. Full: also the restore
 * test of the newest backup; in the free build that branch is not there and the action answers
 * `pro_required`. Nothing restores from the Dashboard.
 *
 * SECURITY. There is no nonce and no capability check here, on purpose, and THIS CLASS IS THE
 * SECURITY BOUNDARY:
 *  - Authentication is the Child's: it verifies the Dashboard's OpenSSL signature and logs in as
 *    the connected administrator before it applies either filter. A forged or unsigned request
 *    never reaches them. A nonce protects a browser session; this request has neither, so it
 *    would protect nothing and the Dashboard could not get one.
 *  - The request runs as that administrator, so current_user_can() would always be true and
 *    check nothing. Nothing is decided by capability: every action is in a closed allow-list
 *    (handlers()), every parameter is checked against its own allow-list, nothing else of the
 *    request is read, and a request that is not ours is left for whoever it belongs to:
 *    `$information` passes through untouched.
 *  - No answer carries a secret: no passphrase, key, password, token, path of a destination or
 *    configuration of one. Destinations go out as name, type and whether they are switched on.
 *
 * Loaded on plugins_loaded, only while the MainWP Child is active.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// The two filters belong to the MainWP Child, not to this plugin.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

/**
 * Child side of the MainWP integration.
 */
final class APG_Backup_MainWP {

	/**
	 * Version of the shape this site answers with. The extension reads it before anything else;
	 * later versions only add keys.
	 */
	const SCHEMA = 1;

	/**
	 * Key of the sync request and of every answer.
	 */
	const KEY = 'apg_backup';

	/**
	 * Field of the request that names the action.
	 */
	const ACTION = 'apg_backup_action';

	/**
	 * Most backups the `list` action sends, newest first.
	 */
	const LIST_MAX = 100;

	/**
	 * Registers the two Child filters.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_filter( 'mainwp_site_sync_others_data', array( __CLASS__, 'sync' ), 10, 2 );
		add_filter( 'mainwp_child_extra_execution', array( __CLASS__, 'execute' ), 10, 2 );
	}

	/**
	 * Sync: adds the summary of the backups when the Dashboard asks for it.
	 *
	 * @param mixed $information What the Child sends back.
	 * @param mixed $others      What the Dashboard asked for (decoded othersData).
	 * @return mixed
	 */
	public static function sync( $information, $others = array() ) {
		if ( ! is_array( $others ) || ! array_key_exists( self::KEY, $others ) || ! is_array( $information ) ) {
			return $information;
		}
		$information[ self::KEY ] = self::status();
		return $information;
	}

	/**
	 * An action from the Dashboard. Not ours (no `apg_backup_action`): passed through untouched.
	 *
	 * @param mixed $information What the Child sends back.
	 * @param mixed $post        The request ($_POST, slashed by WordPress).
	 * @return mixed
	 */
	public static function execute( $information, $post = array() ) {
		if ( ! is_array( $post ) || ! isset( $post[ self::ACTION ] ) ) {
			return $information;
		}
		if ( ! is_array( $information ) ) {
			$information = array();
		}
		// Only a name that is already a clean key: «../status» is not «status» made clean, it is
		// an unknown action.
		$raw                      = is_string( $post[ self::ACTION ] ) ? wp_unslash( $post[ self::ACTION ] ) : '';
		$action                   = sanitize_key( $raw ) === $raw ? substr( $raw, 0, 32 ) : '';
		$information[ self::KEY ] = self::dispatch( $action, $post );
		return $information;
	}

	/**
	 * The closed list of actions, as action => method. '' marks an action of the full version
	 * that this build does not have: it answers `pro_required`.
	 *
	 * @return array<string,string>
	 */
	public static function handlers() {
		$handlers = array(
			'status'      => 'do_status',
			'backup_now'  => 'do_backup_now',
			'cancel'      => 'do_cancel',
			'list'        => 'do_list',
			'test_latest' => '',
		);
		return $handlers;
	}

	/**
	 * Runs one action and records in the log those that change something.
	 *
	 * @param string $action Action, already sanitised.
	 * @param array  $post   The request.
	 * @return array{ok:bool,code:string,data:mixed,message:string}
	 */
	public static function dispatch( $action, array $post ) {
		$handlers = self::handlers();
		if ( ! isset( $handlers[ $action ] ) ) {
			return self::reply( false, 'unknown_action', null, __( 'Unknown APG Backup Suite action.', 'apg-backup-suite' ) );
		}
		if ( '' === $handlers[ $action ] ) {
			$reply = self::pro_required();
		} else {
			$reply = call_user_func( array( __CLASS__, $handlers[ $action ] ), $post );
		}
		// Reading (status, list) is not recorded, or every refresh of the Dashboard would fill it.
		if ( ! in_array( $action, array( 'status', 'list' ), true ) && class_exists( 'APG_Backup_Log' ) ) {
			$context = array(
				'action' => $action,
				'result' => $reply['code'],
			);
			$what    = self::param( $post, 'what' );
			if ( '' !== $what ) {
				$context['what'] = $what;
			}
			APG_Backup_Log::add( 'info', 'Action from MainWP', $context );
		}
		return $reply;
	}

	/**
	 * One answer, always the same shape.
	 *
	 * @param bool   $ok      Whether it worked.
	 * @param string $code    ok, unknown_action, invalid_params, pro_required, already_running,
	 *                        nothing_running, no_destination, no_backups, not_allowed or failed.
	 * @param mixed  $data    Payload (null when there is none).
	 * @param string $message Human message, translated.
	 * @return array{ok:bool,code:string,data:mixed,message:string}
	 */
	public static function reply( $ok, $code, $data, $message ) {
		return array(
			'ok'      => (bool) $ok,
			'code'    => (string) $code,
			'data'    => $data,
			'message' => (string) $message,
		);
	}

	/**
	 * A request parameter as a key (a-z, 0-9, _ and -), '' when missing or not a string. Every
	 * value is then checked against its own allow-list by the handler that reads it.
	 *
	 * @param array  $post Request.
	 * @param string $name Parameter.
	 * @return string
	 */
	public static function param( array $post, $name ) {
		if ( ! isset( $post[ $name ] ) || ! is_string( $post[ $name ] ) ) {
			return '';
		}
		return substr( sanitize_key( wp_unslash( $post[ $name ] ) ), 0, 32 );
	}

	/**
	 * Whether this site has the full version with a working license.
	 *
	 * @return bool
	 */
	private static function complete() {
		$complete = false;
		return $complete;
	}

	/**
	 * The refusal of an action of the full version.
	 *
	 * @return array
	 */
	private static function pro_required() {
		return self::reply( false, 'pro_required', null, __( 'This needs the full version of APG Backup Suite with an active license.', 'apg-backup-suite' ) );
	}

	/**
	 * The actions this site accepts right now.
	 *
	 * @return string[]
	 */
	private static function actions() {
		$actions = array( 'status', 'backup_now', 'cancel', 'list' );
		if ( self::complete() ) {
			$actions[] = 'test_latest';
		}
		return $actions;
	}

	/**
	 * A timestamp from the date a backup was noted with; null when it cannot be read.
	 *
	 * @param mixed $created Date (ISO 8601) or timestamp.
	 * @return int|null
	 */
	private static function time_of( $created ) {
		if ( is_int( $created ) ) {
			return $created > 0 ? $created : null;
		}
		$time = is_string( $created ) ? strtotime( $created ) : false;
		return false === $time || $time <= 0 ? null : (int) $time;
	}

	/**
	 * The summary, as the sync and the `status` action send it. Bounded: counts, dates, sizes and
	 * labels; no secret, no configuration of a destination, no path.
	 *
	 * @return array<string,mixed>
	 */
	public static function status() {
		// A job left without its next step goes on when the Dashboard looks at the site.
		APG_Backup_Runner::revive();
		APG_Backup_Runner::tend();
		$points = APG_Backup_Copias::points();
		$last   = $points ? reset( $points ) : null;
		$job    = APG_Backup_Runner::current();
		$busy   = APG_Backup_Runner::busy();
		$done   = APG_Backup_State::get( APG_Backup_Runner::OPTION_LAST );

		$running = null;
		if ( $busy && is_array( $job ) ) {
			$phase   = isset( $job['phases'][ $job['phase'] ] ) ? (string) $job['phases'][ $job['phase'] ] : '';
			$text    = APG_Backup_Copias::status();
			$running = array(
				'type'    => (string) $job['type'],
				'phase'   => $phase,
				'started' => (int) $job['started'],
				'text'    => isset( $text['text'] ) ? (string) $text['text'] : '',
			);
		}

		$last_job = null;
		if ( is_array( $done ) && ! empty( $done['id'] ) ) {
			$failed   = isset( $done['status'] ) && 'failed' === $done['status'];
			$last_job = array(
				'type'     => isset( $done['type'] ) ? (string) $done['type'] : '',
				'status'   => isset( $done['status'] ) ? (string) $done['status'] : '',
				'finished' => (int) ( isset( $done['finished'] ) ? $done['finished'] : ( isset( $done['updated'] ) ? $done['updated'] : 0 ) ),
				'error'    => $failed ? APG_Backup_Textos::failure( isset( $done['error'] ) ? (string) $done['error'] : '' ) : '',
			);
		}

		$last_backup = null;
		if ( is_array( $last ) ) {
			$last_backup = array(
				'id'        => (string) $last['id'],
				'time'      => self::time_of( $last['created'] ),
				'parts'     => array_values( array_map( 'strval', (array) $last['parts'] ) ),
				'bytes_new' => (int) ( isset( $last['stats']['bytes_new'] ) ? $last['stats']['bytes_new'] : 0 ),
				'note'      => isset( $last['note'] ) ? (string) $last['note'] : '',
			);
		}

		$next  = null;
		$every = array();
		foreach ( array( 'files', 'db' ) as $part ) {
			$hours          = (int) APG_Backup_Settings::get( 'files' === $part ? 'files_every' : 'db_every' );
			$every[ $part ] = max( 0, $hours );
			$when           = APG_Backup_Programador::next_of( $part );
			if ( null === $when ) {
				continue;
			}
			$when = max( time(), APG_Backup_Programador::in_hours( (int) $when ) );
			$next = null === $next ? $when : min( $next, $when );
		}

		$types        = APG_Backup_Destinos::types();
		$destinations = array();
		$space        = 0;
		foreach ( APG_Backup_Destinos::all() as $dest ) {
			$type           = isset( $dest['type'] ) ? (string) $dest['type'] : '';
			$destinations[] = array(
				'name'    => isset( $dest['label'] ) ? (string) $dest['label'] : '',
				'type'    => $type,
				'label'   => isset( $types[ $type ]['label'] ) ? (string) $types[ $type ]['label'] : $type,
				'enabled' => ! empty( $dest['enabled'] ),
			);
			$repo           = (string) APG_Backup_State::get( 'repo:' . $dest['id'], '' );
			if ( '' !== $repo ) {
				$space += array_sum( APG_Backup_Catalogo::space( $repo ) );
			}
		}

		$health = array();
		foreach ( APG_Backup_Health::checks() as $check ) {
			if ( 'good' === $check['status'] ) {
				continue;
			}
			$health[] = array(
				'label'       => (string) $check['label'],
				'status'      => (string) $check['status'],
				'description' => (string) $check['description'],
			);
		}

		$test = null;
		if ( self::complete() ) {
			$tested = APG_Backup_Prueba::last();
			if ( is_array( $tested ) && ! empty( $tested['finished'] ) ) {
				$test = array(
					'time' => (int) $tested['finished'],
					'ok'   => ! empty( $tested['ok'] ),
				);
			}
		}

		return array(
			'schema'       => self::SCHEMA,
			'version'      => defined( 'APG_BACKUP_VERSION' ) ? (string) APG_BACKUP_VERSION : '',
			'complete'     => self::complete(),
			'busy'         => (bool) $busy,
			'running'      => $running,
			'last_backup'  => $last_backup,
			'last_job'     => $last_job,
			'next'         => $next,
			'every'        => $every,
			'count'        => count( $points ),
			'kept'         => count( wp_list_filter( $points, array( 'kept' => true ) ) ),
			'destinations' => $destinations,
			'health'       => $health,
			'space'        => (int) $space,
			'last_test'    => $test,
			'actions'      => self::actions(),
		);
	}

	/**
	 * `status`: the same array the sync sends.
	 *
	 * @return array
	 */
	public static function do_status() {
		return self::reply( true, 'ok', self::status(), '' );
	}

	/**
	 * `backup_now`: a backup of everything (full), the files or the database, as the button of
	 * the Backups screen makes it.
	 *
	 * @param array $post Request.
	 * @return array
	 */
	public static function do_backup_now( array $post ) {
		$what = self::param( $post, 'what' );
		$what = '' === $what ? 'full' : $what;
		if ( ! in_array( $what, array( 'full', 'files', 'db' ), true ) ) {
			return self::reply( false, 'invalid_params', null, __( 'The backup must be full, files or db.', 'apg-backup-suite' ) );
		}
		$job = APG_Backup_Copias::start( $what, 'manual', 'MainWP' );
		if ( is_wp_error( $job ) ) {
			return self::from_error( $job );
		}
		return self::reply(
			true,
			'ok',
			array(
				'job'  => (string) $job['id'],
				'what' => $what,
			),
			__( 'Backup started. It goes on in the background on the site.', 'apg-backup-suite' )
		);
	}

	/**
	 * `cancel`: stops the job that is running, whatever it is.
	 *
	 * @return array
	 */
	public static function do_cancel() {
		if ( ! APG_Backup_Runner::cancel() ) {
			return self::reply( false, 'nothing_running', null, __( 'Nothing is running on the site.', 'apg-backup-suite' ) );
		}
		return self::reply( true, 'ok', null, __( 'Cancelled. The step that is running finishes and stops.', 'apg-backup-suite' ) );
	}

	/**
	 * `list`: the backups, newest first, never their content.
	 *
	 * @return array
	 */
	public static function do_list() {
		$points  = APG_Backup_Copias::points();
		$backups = array();
		foreach ( array_slice( $points, 0, self::LIST_MAX, true ) as $id => $point ) {
			$backups[] = array(
				'id'        => (string) $id,
				'time'      => self::time_of( isset( $point['created'] ) ? $point['created'] : '' ),
				'note'      => isset( $point['note'] ) ? (string) $point['note'] : '',
				'bytes_new' => (int) ( isset( $point['stats']['bytes_new'] ) ? $point['stats']['bytes_new'] : 0 ),
				'kept'      => ! empty( $point['kept'] ),
				'parts'     => array_values( array_map( 'strval', (array) $point['parts'] ) ),
			);
		}
		return self::reply(
			true,
			'ok',
			array(
				'total'   => count( $points ),
				'backups' => $backups,
			),
			''
		);
	}

	/**
	 * The answer for a job that did not start.
	 *
	 * @param WP_Error $error Why.
	 * @return array
	 */
	private static function from_error( WP_Error $error ) {
		$codes = array(
			'apg_backup_busy'             => 'already_running',
			'apg_backup_no_destination'   => 'no_destination',
			'apg_backup_nothing'          => 'no_backups',
			'apg_backup_no_license'       => 'not_allowed',
			'apg_backup_needs_encryption' => 'not_allowed',
		);
		$code  = (string) $error->get_error_code();
		return self::reply( false, isset( $codes[ $code ] ) ? $codes[ $code ] : 'failed', null, (string) $error->get_error_message() );
	}
}
