<?php
/**
 * Activity log of the backups.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * One network table, one row per event of a backup or a restore: what was done, how long it took,
 * what failed. The rows of a run share its ID, so the screen can show a run on its own and the
 * report sends what happened in it.
 *
 * The table is excluded from the backups: restoring an old backup must not erase the log that
 * says what happened since.
 */
final class APG_Backup_Log {

	/**
	 * Levels, in order.
	 */
	const NIVELES = array( 'debug', 'info', 'warning', 'error' );

	/**
	 * Daily clean-up event.
	 */
	const CRON_HOOK = 'apg_backup_limpia_registro';

	/**
	 * Name of the table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->base_prefix . 'apg_backup_log';
	}

	/**
	 * Creates or updates the table.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				run varchar(32) NOT NULL DEFAULT '',
				level varchar(10) NOT NULL DEFAULT 'info',
				message text NOT NULL,
				context longtext,
				PRIMARY KEY  (id),
				KEY run (run),
				KEY created (created)
			) {$charset};"
		);
	}

	/**
	 * Writes a row.
	 *
	 * @param string $level   One of NIVELES.
	 * @param string $message Message, in English (the screens translate the known ones).
	 * @param array  $context Data of the event.
	 * @param string $run     ID of the run, if any.
	 * @return void
	 */
	public static function add( $level, $message, array $context = array(), $run = '' ) {
		global $wpdb;

		if ( ! in_array( $level, self::NIVELES, true ) ) {
			$level = 'info';
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Own table.
			self::table(),
			array(
				'created' => current_time( 'mysql', true ),
				'run'     => substr( (string) $run, 0, 32 ),
				'level'   => $level,
				'message' => (string) $message,
				'context' => $context ? wp_json_encode( $context ) : null,
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Rows, newest first.
	 *
	 * @param array $args {
	 *     @type string $run   Only the rows of this run.
	 *     @type string $level Only this level and higher.
	 *     @type int    $limit Maximum rows. Default 200.
	 * }
	 * @return array
	 */
	public static function rows( array $args = array() ) {
		global $wpdb;

		$table = self::table();
		$where = array( '1=1' );
		$vars  = array();

		if ( ! empty( $args['run'] ) ) {
			$where[] = 'run = %s';
			$vars[]  = (string) $args['run'];
		}
		if ( ! empty( $args['level'] ) && in_array( $args['level'], self::NIVELES, true ) ) {
			$levels  = array_slice( self::NIVELES, array_search( $args['level'], self::NIVELES, true ) );
			$where[] = 'level IN (' . implode( ',', array_fill( 0, count( $levels ), '%s' ) ) . ')';
			$vars    = array_merge( $vars, $levels );
		}
		$vars[] = isset( $args['limit'] ) ? max( 1, (int) $args['limit'] ) : 200;

		$sql = "SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d';

		return $wpdb->get_results( $wpdb->prepare( $sql, $vars ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Own table; the placeholders are built above.
	}

	/**
	 * A page of rows for the Activity screen, with its filters, and how many rows match.
	 *
	 * The kind of a row is the kind of its run: the first row of every run ("Job started")
	 * says whether it is a backup or a restore, so the filter looks for the runs of that kind
	 * instead of keeping a column that old rows would not have.
	 *
	 * @param array $args {
	 *     @type string $level    Only this level ('' for all but debug, 'all' for every one).
	 *     @type string $kind     backup, restore or other ('' for all).
	 *     @type string $run      Only the rows of this run.
	 *     @type string $from     First day, Y-m-d, in the time zone of the website.
	 *     @type string $to       Last day, Y-m-d, in the time zone of the website.
	 *     @type string $search   Text in the message or its data.
	 *     @type int    $per_page Rows per page (0: all, for the export).
	 *     @type int    $page     Page, from 1.
	 * }
	 * @return array array( 'rows' => objects, 'total' => int ).
	 */
	public static function query( array $args = array() ) {
		global $wpdb;

		$table = self::table();
		$where = array( '1=1' );
		$vars  = array();

		$level = isset( $args['level'] ) ? (string) $args['level'] : '';
		if ( in_array( $level, self::NIVELES, true ) ) {
			$where[] = 'level = %s';
			$vars[]  = $level;
		} elseif ( 'all' !== $level ) {
			$where[] = "level <> 'debug'";
		}

		if ( ! empty( $args['run'] ) ) {
			$where[] = 'run = %s';
			$vars[]  = (string) $args['run'];
		}

		$kind = isset( $args['kind'] ) ? (string) $args['kind'] : '';
		if ( 'other' === $kind ) {
			$where[] = "run = ''";
		} elseif ( in_array( $kind, array( 'backup', 'restore' ), true ) ) {
			$where[] = "run IN ( SELECT r.run FROM {$table} r WHERE r.message = 'Job started' AND r.context LIKE %s )";
			$vars[]  = '%' . $wpdb->esc_like( '"type":"' . $kind . '"' ) . '%';
		}

		foreach ( array(
			'from' => '>=',
			'to'   => '<',
		) as $key => $op ) {
			if ( empty( $args[ $key ] ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $args[ $key ] ) ) {
				continue;
			}
			$day = date_create_immutable( $args[ $key ] . ' 00:00:00', wp_timezone() );
			if ( ! $day ) {
				continue;
			}
			if ( 'to' === $key ) {
				$day = $day->modify( '+1 day' );
			}
			$where[] = "created {$op} %s";
			$vars[]  = $day->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		}

		if ( isset( $args['search'] ) && '' !== trim( (string) $args['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( trim( (string) $args['search'] ) ) . '%';
			$where[] = '( message LIKE %s OR context LIKE %s OR run LIKE %s )';
			array_push( $vars, $like, $like, $like );
		}

		$sql_where = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}";
		$total     = (int) $wpdb->get_var( $vars ? $wpdb->prepare( $count_sql, $vars ) : $count_sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Own table; the placeholders are built above.

		$per_page = isset( $args['per_page'] ) ? max( 0, (int) $args['per_page'] ) : 50;
		$sql      = "SELECT * FROM {$table} WHERE {$sql_where} ORDER BY id DESC";
		if ( $per_page ) {
			$page   = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
			$sql   .= ' LIMIT %d OFFSET %d';
			$vars[] = $per_page;
			$vars[] = ( $page - 1 ) * $per_page;
		}
		$rows = $wpdb->get_results( $vars ? $wpdb->prepare( $sql, $vars ) : $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Own table; the placeholders are built above.

		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}

	/**
	 * Kind of each run of a list of rows (backup or restore), from its first row.
	 *
	 * @param array $rows Rows.
	 * @return array Run => kind.
	 */
	public static function kinds( array $rows ) {
		global $wpdb;

		$runs = array_values( array_unique( array_filter( wp_list_pluck( $rows, 'run' ) ) ) );
		if ( ! $runs ) {
			return array();
		}
		$table = self::table();
		$found = $wpdb->get_results( $wpdb->prepare( "SELECT run, context FROM {$table} WHERE message = 'Job started' AND run IN (" . implode( ',', array_fill( 0, count( $runs ), '%s' ) ) . ')', $runs ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Own table; one placeholder per run.
		$kinds = array();
		foreach ( (array) $found as $row ) {
			$context            = json_decode( (string) $row->context, true );
			$kinds[ $row->run ] = isset( $context['type'] ) ? (string) $context['type'] : '';
		}
		return $kinds;
	}

	/**
	 * Deletes every row (button of the Activity screen).
	 *
	 * @return void
	 */
	public static function clear() {
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . self::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Own table.
	}

	/**
	 * Deletes the rows older than the setting says.
	 *
	 * @return void
	 */
	public static function clean() {
		global $wpdb;

		$days  = (int) APG_Backup_Settings::get( 'log_days' );
		$table = self::table();

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created < %s", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
	}
}
