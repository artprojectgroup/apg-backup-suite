<?php
/**
 * Damaged tables of the database.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- State of the server and definitions of tables, never cached.

/**
 * Tells a table that cannot be read from any other failure, and remembers it, so that no backup
 * reads it again until a person says so or the table is another one.
 *
 * An InnoDB table with a damaged page often gives no error: the database server ends when it
 * reads it, and starts again. From PHP it is a lost connection like any other. Seen on a real
 * site: every step of the backup brought the server down, for hours, and the activity only said
 * that the step had been cut. What gives it away is that the server started again, twice, with
 * the backup at the same place.
 */
final class APG_Backup_Tablas {

	/**
	 * Times the server goes down at the same place before the table is taken for damaged. Once
	 * may be the hosting restarting it.
	 */
	const CAIDAS = 2;

	/**
	 * Name of the list of damaged tables in APG_Backup_State.
	 */
	const OPTION = 'damaged_tables';

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( 'admin_post_apg_backup_table', array( __CLASS__, 'handle' ) );
		add_filter( 'apg_backup_tablas_danadas', array( __CLASS__, 'tell' ) );
	}

	/**
	 * Damaged tables, for other plugins (WPOptimizing among them): none should read them whole.
	 * One row of our own table is read, never the damaged ones.
	 *
	 * @param mixed $tables What other plugins added.
	 * @return array Table => array( motivo: caida|corrupta, estado: danada|reparando|fallida,
	 *               desde, copia: time of its last good backup or 0, reparable, url ).
	 */
	public static function tell( $tables ) {
		$out = (array) $tables;
		foreach ( self::bad_tables() as $table => $b ) {
			$out[ $table ] = array(
				'motivo'    => $b['kind'],
				'estado'    => 'new' === $b['why'] ? 'reparando' : ( 'off' === $b['why'] ? 'danada' : 'fallida' ),
				'desde'     => (int) $b['time'],
				'copia'     => (int) $b['copy'],
				'reparable' => ! in_array( $b['why'], array( 'off', 'engine', 'external', 'linked', 'key', 'stretches' ), true ),
				'url'       => ( is_multisite() ? network_admin_url( 'settings.php' ) : admin_url( 'options-general.php' ) ) . '?page=apg-backup-suite',
			);
		}
		return $out;
	}


	/**
	 * Whether WPOptimizing saw an InnoDB table fail as a damaged one, in a visit or a task. It
	 * goes straight to the repair: reading it whole to be sure is what brings the server down.
	 *
	 * @param string $table Table.
	 * @return bool
	 */
	public static function suspect( $table ) {
		global $wpdb;
		$others = (array) apply_filters( 'wpoptimizing_tablas_danadas', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of WPOptimizing.
		return isset( $others[ $table ] ) && 'innodb' === strtolower( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) ) );
	}

	/**
	 * Whether WPOptimizing is at work on the tables.
	 *
	 * @return bool
	 */
	public static function others_at_work() {
		return (bool) apply_filters( 'wpoptimizing_mantenimiento_en_curso', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of WPOptimizing.
	}

	/**
	 * When the database server started, and which one it is, in one number: the high part of
	 * UUID_SHORT() is made of both. It needs no permission, unlike the status of the server.
	 *
	 * @return int 0 when it does not say.
	 */
	public static function server_start() {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$start    = (int) $wpdb->get_var( 'SELECT UUID_SHORT() >> 24' );
		$wpdb->suppress_errors( $suppress );
		return $start;
	}

	/**
	 * Whether the server started again between two answers of server_start(). Another server (a
	 * cluster answers from any of its own) is not a restart.
	 *
	 * @param int $before Before.
	 * @param int $now    Now.
	 * @return bool
	 */
	public static function restarted( $before, $now ) {
		return $before > 0 && $now > $before && ( $before >> 32 ) === ( $now >> 32 );
	}

	/**
	 * Whether an error of the database says that a table is damaged.
	 *
	 * @param int    $code Number of the error.
	 * @param string $text Message.
	 * @return bool
	 */
	public static function is_damage( $code, $text ) {
		// 1034, 1035: key file; 1194, 1195: crashed; 1712: index; 1877: corrupted; 1932: not in the engine.
		if ( in_array( (int) $code, array( 1034, 1035, 1194, 1195, 1712, 1877, 1932 ), true ) ) {
			return true;
		}
		// 1030, "got error N from storage engine": the ones of a damaged table, not a full disk.
		return 1030 === (int) $code && (bool) preg_match( '/\b(12[67]|13[0246]|14[45]|180)\b/', (string) $text );
	}

	/**
	 * Whether the last query of a connection failed because its table is damaged.
	 *
	 * @param wpdb $db Connection.
	 * @return bool
	 */
	public static function last_is_damage( $db ) {
		return $db->dbh instanceof mysqli && self::is_damage( mysqli_errno( $db->dbh ), mysqli_error( $db->dbh ) ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- $wpdb does not keep the number.
	}

	/**
	 * Start of the server that falls() noted last in this request.
	 *
	 * @var int
	 */
	private static $start = 0;

	/**
	 * Whether the query that just failed brought the server down twice. $wpdb connects again and
	 * repeats by itself a query cut with "server has gone away" (2006): when it still fails with
	 * that, and the server did start again, there is no need to go for a third one to be sure.
	 *
	 * @param wpdb $db Connection, right after the query.
	 * @return bool
	 */
	public static function fell_twice( $db ) {
		global $wpdb;
		if ( $db !== $wpdb || ! self::$start || ! $db->dbh instanceof mysqli || 2006 !== mysqli_errno( $db->dbh ) ) { // phpcs:ignore WordPress.DB.RestrictedFunctions -- $wpdb does not keep the number.
			return false;
		}
		$until = time() + 60;
		while ( ! $db->check_connection( false ) ) {
			if ( time() > $until ) {
				return false;
			}
			sleep( 1 );
		}
		return self::restarted( self::$start, self::server_start() );
	}

	/**
	 * Notes in a file the table that is going to be read, and says whether the server went down
	 * CAIDAS times with the backup there. A file: the database is what goes down.
	 *
	 * @param string $file  File.
	 * @param string $table Table.
	 * @param mixed  $at    Work of the table as the step found it: with progress in between, two
	 *                      restarts are not the same one.
	 * @return bool
	 */
	public static function falls( $file, $table, $at ) {
		$now         = self::server_start();
		$at          = md5( (string) wp_json_encode( $at ) );
		self::$start = $now;

		$last = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Working file.
		if ( ! is_array( $last ) || ! isset( $last['n'] ) || $last['table'] !== $table ) {
			$last = array(
				'table' => $table,
				'at'    => '',
				'start' => $now,
				'n'     => 0,
			);
		} elseif ( self::restarted( (int) $last['start'], $now ) ) {
			$last['n']     = $last['at'] === $at ? $last['n'] + 1 : 1;
			$last['at']    = $at;
			$last['start'] = $now;
		} else {
			return false;
		}
		APG_Backup_Storage::write( $file, wp_json_encode( $last ) );
		return $last['n'] >= self::CAIDAS;
	}

	/**
	 * Damaged tables: table => array( why ("new": to be repaired), kind, time, copy, made ).
	 *
	 * @return array
	 */
	public static function bad_tables() {
		$out = array();
		foreach ( (array) APG_Backup_State::get( self::OPTION, array() ) as $table => $b ) {
			if ( is_array( $b ) ) {
				$out[ $table ] = $b + array(
					'why'  => '',
					'kind' => 'caida',
					'time' => 0,
					'copy' => 0,
					'made' => '',
				);
			}
		}
		return $out;
	}

	/**
	 * When a table was created, from its definition: another date is another table.
	 *
	 * @param string $table Table.
	 * @return string
	 */
	private static function made( $table ) {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT CREATE_TIME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
	}

	/**
	 * Whether a table is known to be damaged. One put back by a restore, by the hosting or by hand
	 * is no longer that one, and is read again.
	 *
	 * @param string $table Table.
	 * @return string Why it was not repaired, or ''.
	 */
	public static function why_bad( $table ) {
		$all = self::bad_tables();
		if ( ! isset( $all[ $table ] ) ) {
			return '';
		}
		if ( self::made( $table ) !== $all[ $table ]['made'] ) {
			self::forget_bad( $table );
			return '';
		}
		return (string) $all[ $table ]['why'];
	}

	/**
	 * Remembers a damaged table.
	 *
	 * @param string      $table Table.
	 * @param string      $why   Why it was not repaired, or "new" when it is going to be.
	 * @param string|null $kind  How it was found: caida (the server stopped) or corrupta (an error).
	 * @param int|null    $copy  Time of its last good backup.
	 * @return void
	 */
	public static function note_bad( $table, $why, $kind = null, $copy = null ) {
		$all           = self::bad_tables();
		$was           = isset( $all[ $table ] ) ? $all[ $table ] : array(
			'kind' => 'caida',
			'time' => time(),
			'copy' => 0,
		);
		$all[ $table ] = array(
			'why'  => (string) $why,
			'kind' => null === $kind ? $was['kind'] : (string) $kind,
			'time' => $was['time'],
			'copy' => null === $copy ? $was['copy'] : (int) $copy,
			'made' => self::made( $table ),
		);
		APG_Backup_State::set( self::OPTION, $all );
	}

	/**
	 * Forgets a damaged table: the next backup reads it again.
	 *
	 * @param string $table Table.
	 * @return bool
	 */
	public static function forget_bad( $table ) {
		$all = self::bad_tables();
		if ( ! isset( $all[ $table ] ) ) {
			return false;
		}
		unset( $all[ $table ] );
		APG_Backup_State::set( self::OPTION, $all );
		return true;
	}

	/**
	 * Why a damaged table was not repaired, for the screens.
	 *
	 * @param string $why Code.
	 * @return string
	 */
	public static function why_text( $why ) {
		if ( 'new' === $why ) {
			return __( 'Damaged: it is repaired in the next backup of the database, or in the one running now.', 'apg-backup-suite' );
		}
		$texts = array(
			'off'       => __( 'Damaged: reading it stops the database or fails. The repair of damaged tables is not on.', 'apg-backup-suite' ),
			'engine'    => __( 'Damaged, and the database could not repair it.', 'apg-backup-suite' ),
			'external'  => __( 'Damaged, and it is in a database outside WordPress.', 'apg-backup-suite' ),
			'linked'    => __( 'Damaged. It has foreign keys or triggers, and those tables are not repaired on their own.', 'apg-backup-suite' ),
			'key'       => __( 'Damaged. Without a numeric key that can be read it cannot be repaired by parts.', 'apg-backup-suite' ),
			'falls'     => __( 'Damaged. The repair stopped so as not to bring the database down more times.', 'apg-backup-suite' ),
			'stretches' => __( 'Damaged in too many places to repair it.', 'apg-backup-suite' ),
			'full'      => __( 'Damaged, and there is no free space to rebuild it beside.', 'apg-backup-suite' ),
			'undone'    => __( 'Damaged: its repair was undone.', 'apg-backup-suite' ),
		);
		return ( isset( $texts[ $why ] ) ? $texts[ $why ] : __( 'Damaged, and it could not be repaired.', 'apg-backup-suite' ) ) . ' ' . __( 'The backups do not read it: they keep its last good version, if there is one. Restore it from a backup, or ask your hosting.', 'apg-backup-suite' );
	}

	/**
	 * The buttons of the home screen.
	 *
	 * @return void
	 */
	public static function handle() {
		if ( ! current_user_can( apg_backup_capacidad() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'apg-backup-suite' ), 403 );
		}
		check_admin_referer( 'apg_backup_table' );
		$table = isset( $_POST['table'] ) ? sanitize_text_field( wp_unslash( $_POST['table'] ) ) : '';
		$what  = isset( $_POST['what'] ) ? sanitize_key( wp_unslash( $_POST['what'] ) ) : '';
		// With a backup reading the tables, none changes its name.
		$ok = ! APG_Backup_Runner::busy();
		if ( $ok && 'again' === $what ) {
			$ok = isset( self::bad_tables()[ $table ] );
			if ( $ok && APG_Backup_Settings::get( 'check_tables' ) ) {
				self::note_bad( $table, 'new' ); // By parts, which is also the safe way to read it.
			} elseif ( $ok ) {
				self::forget_bad( $table );
			}
		}
		APG_Backup_Admin::redirect( 'home', $ok ? 'saved' : 'table_not_now' );
	}

	/**
	 * The damaged tables on the home screen.
	 *
	 * @return void
	 */
	public static function render() {
		$rows = array();
		foreach ( self::bad_tables() as $table => $b ) {
			$rows[] = array( $table, self::why_text( $b['why'] ), array( array( 'again', __( 'Try again', 'apg-backup-suite' ), __( 'Try it again in the next backup? If the table is still damaged, the database may stop for some seconds.', 'apg-backup-suite' ) ) ) );
		}
		if ( ! $rows ) {
			return;
		}
		echo '<section aria-labelledby="apg-backup-damaged"><h3 id="apg-backup-damaged">' . esc_html__( 'Damaged tables', 'apg-backup-suite' ) . '</h3><table class="widefat striped apg-backup-damaged"><thead><tr><th scope="col">' . esc_html__( 'Table', 'apg-backup-suite' ) . '</th><th scope="col">' . esc_html__( 'What happened', 'apg-backup-suite' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'apg-backup-suite' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><th scope="row"><code>' . esc_html( $row[0] ) . '</code></th><td>' . esc_html( $row[1] ) . '</td><td>';
			foreach ( $row[2] as $button ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="apg-backup-confirm" data-confirm="' . esc_attr( $button[2] ) . '"><input type="hidden" name="action" value="apg_backup_table"><input type="hidden" name="what" value="' . esc_attr( $button[0] ) . '"><input type="hidden" name="table" value="' . esc_attr( $row[0] ) . '">';
				wp_nonce_field( 'apg_backup_table', '_wpnonce', true );
				echo '<p><button type="submit" class="button">' . esc_html( $button[1] ) . '<span class="screen-reader-text"> ' . esc_html( $row[0] ) . '</span></button></p></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></section>';
	}
}
