<?php
/**
 * Local catalogue of a repository: what is already on the destination.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Own tables, named by tables(); the lists of placeholders are built next to each query.

/**
 * Two tables that let a backup decide, without asking the destination, what it can skip:
 *
 * - mirror: what is now under files/ and database/ on the destination. For a file, its path
 *   there, the size, date and sha1 of the file it came from and the run that put it; for a block
 *   of a table, its fingerprint. A file with the same size and date, or a block with the same
 *   fingerprint, is not sent again. "seen" is the last run that found it on the website: what a
 *   run did not see was deleted, and goes to its history.
 * - moves: what each run moved to its history, as its journals say on the destination.
 *
 * It is only a cache of the repository: the repository is what counts. If the tables are lost (a
 * new server, the plugin deleted and installed again), the next backup rebuilds them from the
 * last snapshot and the journals of the destination.
 *
 * The tables are excluded from the backups.
 */
final class APG_Backup_Catalogo {

	/**
	 * Beginning of the hash of a move that names the version of its path that is the same, the one
	 * kept on the destination.
	 */
	const SAME = 'same:';

	/**
	 * Paths that look like files made again by themselves, for wpdb::prepare().
	 */
	const REGENERABLES = "( remote LIKE '%%/fusion-s%%' OR remote LIKE '%%/wpopt-assets/%%' OR remote LIKE 'files/wp-content/wpoptimizing/%%' OR remote LIKE '%%error_log' )";

	/**
	 * Names of the tables.
	 *
	 * @return array
	 */
	public static function tables() {
		global $wpdb;
		return array(
			'mirror' => $wpdb->base_prefix . 'apg_backup_mirror',
			'moves'  => $wpdb->base_prefix . 'apg_backup_moves',
		);
	}

	/**
	 * Names of the tables of the first format (packs of objects), deleted when the schema goes up.
	 *
	 * @return array
	 */
	public static function old_tables() {
		global $wpdb;
		return array( $wpdb->base_prefix . 'apg_backup_objects', $wpdb->base_prefix . 'apg_backup_files', $wpdb->base_prefix . 'apg_backup_chunks' );
	}

	/**
	 * Creates or updates the tables.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$t       = self::tables();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$t['mirror']} (
				repo char(32) NOT NULL,
				path_hash char(40) NOT NULL,
				remote text NOT NULL,
				size bigint(20) unsigned NOT NULL DEFAULT 0,
				mtime bigint(20) NOT NULL DEFAULT 0,
				hash varchar(64) NOT NULL DEFAULT '',
				since varchar(32) NOT NULL DEFAULT '',
				reach varchar(32) NOT NULL DEFAULT '',
				seen varchar(32) NOT NULL DEFAULT '',
				PRIMARY KEY  (repo,path_hash),
				KEY seen (repo,seen)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$t['moves']} (
				repo char(32) NOT NULL,
				path_hash char(40) NOT NULL,
				since varchar(32) NOT NULL DEFAULT '',
				run varchar(32) NOT NULL DEFAULT '',
				remote text NOT NULL,
				size bigint(20) unsigned NOT NULL DEFAULT 0,
				hash varchar(64) NOT NULL DEFAULT '',
				reach varchar(32) NOT NULL DEFAULT '',
				PRIMARY KEY  (repo,path_hash,since),
				KEY run (repo,run)
			) {$charset};"
		);
	}

	/**
	 * Deletes the tables of the first format.
	 *
	 * @return void
	 */
	public static function drop_old() {
		global $wpdb;
		foreach ( self::old_tables() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Own tables of an old format.
		}
	}

	/**
	 * Whether the catalogue knows nothing of a repository.
	 *
	 * @param string $repo Repository.
	 * @return bool
	 */
	public static function empty_for( $repo ) {
		global $wpdb;
		$t = self::tables();
		return ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$t['mirror']} WHERE repo = %s LIMIT 1", $repo ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
	}

	/**
	 * Key of a path in the tables.
	 *
	 * @param string $remote Path on the destination.
	 * @return string
	 */
	private static function key( $remote ) {
		return sha1( (string) $remote );
	}

	/**
	 * What the catalogue knows of some paths of the mirror.
	 *
	 * @param string $repo    Repository.
	 * @param array  $remotes Paths on the destination.
	 * @return array Path => array( size, mtime, hash, since, seen, reach ).
	 */
	public static function mirror( $repo, array $remotes ) {
		global $wpdb;
		$t   = self::tables();
		$out = array();
		foreach ( array_chunk( array_values( array_unique( array_map( array( __CLASS__, 'key' ), $remotes ) ) ), 500 ) as $part ) {
			$in   = implode( ',', array_fill( 0, count( $part ), '%s' ) );
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT remote, size, mtime, hash, since, seen, reach FROM {$t['mirror']} WHERE repo = %s AND path_hash IN ($in)", array_merge( array( $repo ), $part ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Own table; placeholders built above.
			foreach ( $rows as $r ) {
				$out[ $r->remote ] = array( (int) $r->size, (int) $r->mtime, (string) $r->hash, (string) $r->since, (string) $r->seen, '' === (string) $r->reach ? (string) $r->since : (string) $r->reach );
			}
		}
		return $out;
	}

	/**
	 * Saves what is now in the mirror.
	 *
	 * @param string $repo Repository.
	 * @param array  $rows List of array( remote, size, mtime, hash, since, seen, reach ); the
	 *                     reach (the oldest backup that has the version) is the since when missing.
	 * @return void
	 * @throws APG_Backup_Error When it cannot be written.
	 */
	public static function save_mirror( $repo, array $rows ) {
		global $wpdb;
		$t = self::tables();
		foreach ( array_chunk( $rows, 300 ) as $part ) {
			$values = array();
			foreach ( $part as $r ) {
				$values[] = $wpdb->prepare( '(%s,%s,%s,%d,%d,%s,%s,%s,%s)', $repo, self::key( $r[0] ), $r[0], $r[1], $r[2], $r[3], $r[4], $r[5], isset( $r[6] ) ? $r[6] : $r[4] );
			}
			$ok = $wpdb->query( "INSERT INTO {$t['mirror']} (repo,path_hash,remote,size,mtime,hash,since,seen,reach) VALUES " . implode( ',', $values ) . ' ON DUPLICATE KEY UPDATE size = VALUES(size), mtime = VALUES(mtime), hash = VALUES(hash), since = VALUES(since), seen = VALUES(seen), reach = VALUES(reach)' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Values prepared above.
			if ( false === $ok ) {
				throw new APG_Backup_Error( 'catalog_write', 'The catalogue cannot be written: ' . $wpdb->last_error, true );
			}
		}
	}

	/**
	 * Marks some paths of the mirror as found by a run (unchanged).
	 *
	 * @param string $repo    Repository.
	 * @param array  $remotes Paths.
	 * @param string $run     Run.
	 * @return void
	 */
	public static function seen( $repo, array $remotes, $run ) {
		global $wpdb;
		$t = self::tables();
		foreach ( array_chunk( array_values( array_unique( array_map( array( __CLASS__, 'key' ), $remotes ) ) ), 500 ) as $part ) {
			$in = implode( ',', array_fill( 0, count( $part ), '%s' ) );
			$wpdb->query( $wpdb->prepare( "UPDATE {$t['mirror']} SET seen = %s WHERE repo = %s AND path_hash IN ($in)", array_merge( array( $run, $repo ), $part ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Own table; placeholders built above.
		}
	}

	/**
	 * How many files of the website are in the mirror.
	 *
	 * @param string $repo Repository.
	 * @return int
	 */
	public static function count_files( $repo ) {
		global $wpdb;
		$t = self::tables();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['mirror']} WHERE repo = %s AND ( remote LIKE %s OR remote LIKE %s )", $repo, 'files/%', 'extra/%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
	}

	/**
	 * Paths of the mirror under a folder that a run did not find: deleted from the website.
	 *
	 * @param string $repo   Repository.
	 * @param string $prefix Folder on the destination (files/…, database/…).
	 * @param string $run    Run.
	 * @param int    $limit  How many at most.
	 * @return array Path => since.
	 */
	public static function unseen( $repo, $prefix, $run, $limit = 500 ) {
		global $wpdb;
		$t    = self::tables();
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT remote, since FROM {$t['mirror']} WHERE repo = %s AND seen <> %s AND remote LIKE %s LIMIT %d", $repo, $run, $wpdb->esc_like( $prefix ) . '%', $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ $r->remote ] = (string) $r->since;
		}
		return $out;
	}

	/**
	 * Forgets paths of the mirror (moved to the history, or never there).
	 *
	 * @param string $repo    Repository.
	 * @param array  $remotes Paths.
	 * @return void
	 */
	public static function forget_mirror( $repo, array $remotes ) {
		global $wpdb;
		$t = self::tables();
		foreach ( array_chunk( array_values( array_unique( array_map( array( __CLASS__, 'key' ), $remotes ) ) ), 500 ) as $part ) {
			$in = implode( ',', array_fill( 0, count( $part ), '%s' ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['mirror']} WHERE repo = %s AND path_hash IN ($in)", array_merge( array( $repo ), $part ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Own table; placeholders built above.
		}
	}

	/**
	 * Forgets a version of the mirror that is not on the destination, or not as it was sent: the
	 * next backup sends it again. Without this the catalogue went on taking it for sent, and every
	 * later backup came out broken too. Only while the mirror still has that very version.
	 *
	 * @param string $repo   Repository.
	 * @param string $remote Path on the destination.
	 * @param string $since  Run that uploaded it.
	 * @return bool Whether it was there.
	 */
	public static function lost( $repo, $remote, $since ) {
		global $wpdb;
		$t = self::tables();
		return (bool) $wpdb->query( $wpdb->prepare( "DELETE FROM {$t['mirror']} WHERE repo = %s AND path_hash = %s AND since = %s", $repo, self::key( $remote ), $since ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
	}

	/**
	 * Notes moves of a run.
	 *
	 * @param string $repo    Repository.
	 * @param string $run     Run.
	 * @param array  $entries List of array( remote, since, size, hash, reach ); all but the first two
	 *                        may be missing (the reach is then the since).
	 * @return void
	 * @throws APG_Backup_Error When it cannot be written.
	 */
	public static function add_moves( $repo, $run, array $entries ) {
		global $wpdb;
		$t = self::tables();
		foreach ( array_chunk( $entries, 300 ) as $part ) {
			$values = array();
			foreach ( $part as $e ) {
				$values[] = $wpdb->prepare( '(%s,%s,%s,%s,%s,%d,%s,%s)', $repo, self::key( $e[0] ), $e[1], $run, $e[0], isset( $e[2] ) ? (int) $e[2] : 0, isset( $e[3] ) ? (string) $e[3] : '', empty( $e[4] ) ? $e[1] : (string) $e[4] );
			}
			$ok = $wpdb->query( "INSERT INTO {$t['moves']} (repo,path_hash,since,run,remote,size,hash,reach) VALUES " . implode( ',', $values ) . " ON DUPLICATE KEY UPDATE run = VALUES(run), size = GREATEST(size, VALUES(size)), hash = IF(VALUES(hash) = '', hash, VALUES(hash)), reach = IF(reach = '' OR VALUES(reach) < reach, VALUES(reach), reach)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Values prepared above.
			if ( false === $ok ) {
				throw new APG_Backup_Error( 'catalog_write', 'The catalogue cannot be written: ' . $wpdb->last_error, true );
			}
		}
	}

	/**
	 * Where the versions of one path are, as APG_Backup_Repositorio::load_moves() gives it.
	 *
	 * @param string $repo   Repository.
	 * @param string $remote Path on the destination.
	 * @return array "path|since" => run.
	 */
	public static function moves_at( $repo, $remote ) {
		global $wpdb;
		$t   = self::tables();
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT since, run, hash FROM {$t['moves']} WHERE repo = %s AND path_hash = %s", $repo, self::key( $remote ) ) ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
			$out[ $remote . '|' . $r->since ] = $r->run . ( 0 === strpos( $r->hash, self::SAME ) ? '=' . substr( $r->hash, strlen( self::SAME ) ) : '' );
		}
		return $out;
	}

	/**
	 * Since which backups are the versions a run moved: a few hundred at most, however many
	 * versions there are. With them the retention asks only for what it is going to delete.
	 *
	 * @param string $repo Repository.
	 * @param string $run  Run.
	 * @return array Reaches.
	 */
	public static function reaches( $repo, $run ) {
		global $wpdb;
		$t = self::tables();
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT IF(reach = '', since, reach) FROM {$t['moves']} WHERE repo = %s AND run = %s", $repo, $run ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
	}

	/**
	 * Whether a run still has versions in its history.
	 *
	 * @param string $repo Repository.
	 * @param string $run  Run.
	 * @return bool
	 */
	public static function has_moves( $repo, $run ) {
		global $wpdb;
		$t = self::tables();
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$t['moves']} WHERE repo = %s AND run = %s LIMIT 1", $repo, $run ) ) || '' !== (string) $wpdb->last_error; // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table. An error counts as some: its journals stay.
	}

	/**
	 * The versions a run moved, a page at a time: a run that converted a big backup has close to a
	 * million, which did not fit in 512 MB together. The few of a common one come in one query; the
	 * others, by slices of the primary key, which is the only way that neither sorts nor goes
	 * through the whole run for each page (1 ms against 600 with 200,000 versions). The caller may
	 * delete those of a page before it asks for the next one.
	 *
	 * @param string     $repo    Repository.
	 * @param string     $run     Run.
	 * @param array|null $reaches Only those that backups have since one of these; null, any.
	 * @param bool       $made    Only those that look made again by themselves (regenerables()).
	 * @return Generator Lists of array( remote, since, reach, size, whether another one is kept for it ).
	 */
	public static function moves_of( $repo, $run, $reaches = null, $made = false ) {
		global $wpdb;
		$t     = self::tables();
		$where = $made ? ' AND ' . self::REGENERABLES : '';
		$args  = array( $repo, $run );
		if ( null !== $reaches ) {
			if ( ! $reaches ) {
				return;
			}
			$where .= " AND IF(reach = '', since, reach) IN (" . implode( ',', array_fill( 0, count( $reaches ), '%s' ) ) . ')';
			$args   = array_merge( $args, array_values( $reaches ) );
		}
		$page = self::moves_page( $wpdb->prepare( "SELECT remote, since, reach, size, hash FROM {$t['moves']} WHERE repo = %s AND run = %s{$where} LIMIT 1001", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders -- Own table; placeholders built above.
		if ( count( $page ) <= 1000 ) {
			if ( $page ) {
				yield $page;
			}
			return;
		}
		for ( $i = 0; $i < 256; $i++ ) {
			// The hash is in hexadecimal: "g" is after all of them.
			$slice = array( sprintf( '%02x', $i ), 255 === $i ? 'g' : sprintf( '%02x', $i + 1 ) );
			$page  = self::moves_page( $wpdb->prepare( "SELECT remote, since, reach, size, hash FROM {$t['moves']} FORCE INDEX (PRIMARY) WHERE repo = %s AND run = %s{$where} AND path_hash >= %s AND path_hash < %s", array_merge( $args, $slice ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders -- Own table; placeholders built above.
			if ( $page ) {
				yield $page;
			}
		}
	}

	/**
	 * One page of moves_of().
	 *
	 * @param string $sql Query, prepared.
	 * @return array
	 */
	private static function moves_page( $sql ) {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $sql ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Prepared by moves_of().
			$out[] = array( (string) $r->remote, (string) $r->since, '' === (string) $r->reach ? (string) $r->since : (string) $r->reach, (int) $r->size, 0 === strpos( (string) $r->hash, self::SAME ) );
		}
		$wpdb->flush(); // It keeps the last result until the next query.
		return $out;
	}

	/**
	 * Files of the histories that are the same as the one now in the mirror, the biggest first: a
	 * plugin updated or installed again changes the date of all its files, and before 0.3.0 each
	 * one was kept twice.
	 *
	 * @param string $repo  Repository.
	 * @param int    $limit How many at most.
	 * @return array List of array( remote, since, run, reach, since of the one in the mirror, size ).
	 */
	public static function repeated( $repo, $limit ) {
		global $wpdb;
		$t   = self::tables();
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT m.remote, m.since, m.run, IF(m.reach = '', m.since, m.reach) AS oldest, x.since AS kept, m.size FROM {$t['moves']} m INNER JOIN {$t['mirror']} x ON x.repo = m.repo AND x.path_hash = m.path_hash AND x.hash = m.hash AND x.size = m.size WHERE m.repo = %s AND m.hash <> '' AND m.size > 0 AND x.since > m.since AND m.remote NOT LIKE %s ORDER BY m.size DESC LIMIT %d", $repo, $wpdb->esc_like( 'database/' ) . '%', $limit ), ARRAY_N ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own tables.
			$out[] = array( (string) $r[0], (string) $r[1], (string) $r[2], (string) $r[3], (string) $r[4], (int) $r[5] );
		}
		return $out;
	}

	/**
	 * Notes that a version is no longer in its history: another one, the same, is kept for it.
	 *
	 * @param string $repo   Repository.
	 * @param string $remote Path on the destination.
	 * @param string $since  Run that uploaded it.
	 * @param string $kept   Run that uploaded the one kept.
	 * @return void
	 */
	public static function set_same( $repo, $remote, $since, $kept ) {
		global $wpdb;
		$t = self::tables();
		$wpdb->query( $wpdb->prepare( "UPDATE {$t['moves']} SET size = 0, hash = %s WHERE repo = %s AND path_hash = %s AND since = %s", self::SAME . $kept, $repo, self::key( $remote ), $since ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
	}

	/**
	 * Versions whose path looks like one of the files made again by themselves: the caller asks
	 * APG_Backup_Regenerables::rules() for each one. The query only narrows them down.
	 *
	 * @param string $repo        Repository.
	 * @param bool   $only_mirror Only those of the last backup, not those of the histories.
	 * @return array List of array( remote, size ).
	 */
	public static function regenerables( $repo, $only_mirror = false ) {
		global $wpdb;
		$t    = self::tables();
		$out  = array();
		foreach ( $only_mirror ? array( $t['mirror'] ) : array( $t['mirror'], $t['moves'] ) as $table ) {
			$out = array_merge( $out, (array) $wpdb->get_results( $wpdb->prepare( "SELECT remote, size FROM {$table} WHERE repo = %s AND " . self::REGENERABLES, $repo ), ARRAY_N ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Own table; fixed patterns.
		}
		return $out;
	}

	/**
	 * Notes that an older backup has some versions too (a conversion inserted before the
	 * backups that had them): the retention keeps them while that backup is kept.
	 *
	 * @param string $repo    Repository.
	 * @param array  $entries Path on the destination => run that put the version there.
	 * @param string $reach   The older backup.
	 * @return void
	 */
	public static function extend_reach( $repo, array $entries, $reach ) {
		global $wpdb;
		$t = self::tables();
		foreach ( $entries as $remote => $since ) {
			$since = (string) $since;
			for ( $i = 0; $i < 1000 && '' !== $since; $i++ ) {
				foreach ( array( $t['mirror'], $t['moves'] ) as $table ) {
					$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET reach = %s WHERE repo = %s AND path_hash = %s AND since = %s AND ( reach = '' OR reach > %s )", $reach, $repo, self::key( (string) $remote ), $since, $reach ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
				}
				// One that another is kept for: that other one is the one needed.
				$hash  = (string) $wpdb->get_var( $wpdb->prepare( "SELECT hash FROM {$t['moves']} WHERE repo = %s AND path_hash = %s AND since = %s", $repo, self::key( (string) $remote ), $since ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
				$since = 0 === strpos( $hash, self::SAME ) ? substr( $hash, strlen( self::SAME ) ) : '';
			}
		}
	}

	/**
	 * Name in the tables of the copy of a backup that a conversion compares with: the catalogue
	 * of the mirror holds it apart, under this name, while the conversion runs.
	 *
	 * @param string $repo Repository.
	 * @param string $run  Run of the conversion.
	 * @return string
	 */
	public static function lookup_of( $repo, $run ) {
		return 'x' . substr( md5( $repo . '|' . $run ), 1 );
	}

	/**
	 * Whether some version of the database, in the mirror or in a history, is of one kind.
	 *
	 * @param string $repo  Repository.
	 * @param bool   $crypt Encrypted, or in clear.
	 * @return bool
	 */
	public static function has_db( $repo, $crypt ) {
		global $wpdb;
		$like = $wpdb->esc_like( 'database/' ) . '%' . $wpdb->esc_like( $crypt ? '.sql.gz.crypt' : '.sql.gz' );
		foreach ( self::tables() as $table ) {
			if ( null !== $wpdb->get_var( $wpdb->prepare( "SELECT path_hash FROM {$table} WHERE repo = %s AND remote LIKE %s LIMIT 1", $repo, $like ) ) || '' !== (string) $wpdb->last_error ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table. An error counts as some: a key is only dropped when it is sure.
				return true;
			}
		}
		return false;
	}

	/**
	 * Every version a manifest has, as rows of the catalogue of the mirror.
	 *
	 * @param APG_Backup_Repositorio $repo     Repository.
	 * @param array                  $manifest Manifest.
	 * @return array List of array( remote, size, mtime, hash, since ).
	 */
	public static function versions_of( APG_Backup_Repositorio $repo, array $manifest ) {
		$rows = array();
		foreach ( isset( $manifest['files'] ) ? (array) $manifest['files'] : array() as $f ) {
			if ( ! is_array( $f ) || ! isset( $f[5] ) || 'd' === $f[3] || 'l' === $f[3] ) {
				continue;
			}
			try {
				$rows[] = array( APG_Backup_Repositorio::file_path( (string) $f[0] ), (int) $f[1], (int) $f[2], (string) $f[4], (string) $f[5] );
			} catch ( APG_Backup_Error $e ) {
				continue;
			}
		}
		foreach ( isset( $manifest['tables'] ) ? (array) $manifest['tables'] : array() as $table ) {
			foreach ( APG_Backup_Volcado::pieces( $repo, (array) $table ) as $piece ) {
				$rows[] = $piece;
			}
		}
		return $rows;
	}

	/**
	 * Bytes of the histories by the run that uploaded them and the one that moved them.
	 *
	 * @param string $repo Repository.
	 * @return array List of array( since, run, bytes ).
	 */
	public static function move_groups( $repo ) {
		global $wpdb;
		$t = self::tables();
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT since, run, SUM(size) FROM {$t['moves']} WHERE repo = %s GROUP BY since, run", $repo ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
	}

	/**
	 * Runs that moved something.
	 *
	 * @param string $repo Repository.
	 * @return array
	 */
	public static function move_runs( $repo ) {
		global $wpdb;
		$t = self::tables();
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT run FROM {$t['moves']} WHERE repo = %s ORDER BY run", $repo ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
	}

	/**
	 * Forgets moves (their versions were deleted by the retention).
	 *
	 * @param string $repo    Repository.
	 * @param array  $entries List of array( remote, since ).
	 * @return void
	 */
	public static function forget_moves( $repo, array $entries ) {
		global $wpdb;
		$t = self::tables();
		foreach ( array_chunk( $entries, 500 ) as $part ) {
			$hashes = array();
			$pairs  = array();
			foreach ( $part as $e ) {
				$hashes[] = self::key( $e[0] );
				$pairs[]  = self::key( $e[0] ) . $e[1];
			}
			$in = implode( ',', array_fill( 0, count( $part ), '%s' ) );
			// By the path first, which is what the key of the table finds.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['moves']} WHERE repo = %s AND path_hash IN ($in) AND CONCAT(path_hash, since) IN ($in)", array_merge( array( $repo ), $hashes, $pairs ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders -- Own table; placeholders built above.
		}
	}

	/**
	 * A few files of the mirror chosen at random, to check them.
	 *
	 * @param string $repo Repository.
	 * @param int    $n    How many.
	 * @param int    $max  Biggest size.
	 * @return array List of array( remote, size, hash, since ).
	 */
	public static function sample( $repo, $n, $max ) {
		global $wpdb;
		$t    = self::tables();
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT remote, size, hash, since FROM {$t['mirror']} WHERE repo = %s AND size <= %d ORDER BY RAND() LIMIT %d", $repo, $max, $n ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		$out  = array();
		foreach ( $rows as $r ) {
			$out[] = array( (string) $r[0], (int) $r[1], (string) $r[2], (string) $r[3] );
		}
		return $out;
	}

	/**
	 * Space a repository takes on its destination, as far as the catalogue knows.
	 *
	 * @param string $repo Repository.
	 * @return array array( bytes of the mirror, bytes of the histories ).
	 */
	public static function space( $repo ) {
		global $wpdb;
		$t = self::tables();
		return array(
			(int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(size) FROM {$t['mirror']} WHERE repo = %s", $repo ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
			(int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(size) FROM {$t['moves']} WHERE repo = %s", $repo ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		);
	}

	/**
	 * Forgets a whole repository (the destination was emptied, or it is no longer used).
	 *
	 * @param string $repo Repository.
	 * @return void
	 */
	public static function forget( $repo ) {
		global $wpdb;
		foreach ( self::tables() as $table ) {
			$wpdb->delete( $table, array( 'repo' => $repo ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		}
	}

	/**
	 * Rebuilds the catalogue of a repository from the destination: the last snapshot says what is
	 * in the mirror, the journals what is in the histories. Files the last snapshot does not have
	 * stay unknown: the next backup sends them again over whatever is there.
	 *
	 * @param APG_Backup_Repositorio $repo Repository.
	 * @return void
	 * @throws APG_Backup_Error When the destination cannot be read.
	 */
	public static function rebuild( APG_Backup_Repositorio $repo ) {
		$id = $repo->id();
		self::forget( $id );
		$ids = $repo->snapshots();

		// Of the versions that were moved, their size, their hash and the oldest backup that has them;
		// of the others, only that backup when it is before the one that uploaded them (a
		// conversion). All of every backup of a big website did not fit in memory.
		$moves = $repo->load_moves();
		$known = array();
		$reach = array();
		$last  = null;
		foreach ( $ids as $snap ) {
			try {
				$manifest = $repo->snapshot_head( $snap );
				foreach ( self::batches( $repo, $manifest ) as $rows ) {
					foreach ( $rows as $v ) {
						$key  = $v[0] . '|' . $v[4];
						$kept = APG_Backup_Repositorio::kept_as( $v[0], $v[4], $moves );
						if ( $kept !== $v[4] ) {
							// Another one is kept for it, which this backup needs then.
							if ( ! isset( $known[ $key ] ) ) {
								$known[ $key ] = array( 0, 0, self::SAME . $kept, $snap );
							}
							$v[4] = $kept;
							$key  = $v[0] . '|' . $kept;
						}
						if ( isset( $moves[ $key ] ) ) {
							if ( ! isset( $known[ $key ] ) ) {
								$known[ $key ] = array( $v[1], $v[2], $v[3], $snap );
							}
						} elseif ( strcmp( $snap, $v[4] ) < 0 && ! isset( $reach[ md5( $key, true ) ] ) ) {
							$reach[ md5( $key, true ) ] = $snap;
						}
					}
				}
			} catch ( APG_Backup_Error $e ) {
				if ( 'corrupt_snapshot' !== $e->codigo() ) {
					throw $e;
				}
				continue;
			}
			// The mirror is what the last backup made here left: never a converted one.
			if ( empty( $manifest['converted'] ) ) {
				$last = $manifest;
			}
		}

		$by    = array();
		foreach ( $moves as $key => $run ) {
			$at           = strrpos( $key, '|' );
			$since        = substr( $key, $at + 1 );
			$same         = strpos( $run, '=' );
			$k            = isset( $known[ $key ] ) ? $known[ $key ] : array( 0, 0, false === $same ? '' : self::SAME . substr( $run, $same + 1 ), '' );
			$run          = false === $same ? $run : substr( $run, 0, $same );
			$by[ $run ][] = array( substr( $key, 0, $at ), $since, $k[0], $k[2], '' !== $k[3] && strcmp( $k[3], $since ) < 0 ? $k[3] : $since );
		}
		foreach ( $by as $run => $entries ) {
			self::add_moves( $id, $run, $entries );
		}

		if ( ! $last ) {
			return;
		}
		foreach ( self::batches( $repo, $last ) as $batch ) {
			$rows = array();
			foreach ( $batch as $v ) {
				$key = $v[0] . '|' . $v[4];
				// Only what is still in the mirror: a version moved since then is in a history.
				if ( ! isset( $moves[ $key ] ) ) {
					$old    = md5( $key, true );
					$rows[] = array( $v[0], $v[1], $v[2], $v[3], $v[4], '', isset( $reach[ $old ] ) ? $reach[ $old ] : $v[4] );
				}
			}
			self::save_mirror( $id, $rows );
		}
	}

	/**
	 * The versions of a backup (versions_of()), a few thousand at a time: those of a big website
	 * take hundreds of MB together.
	 *
	 * @param APG_Backup_Repositorio $repo Repository.
	 * @param array                  $head What snapshot_head() returned.
	 * @return Generator
	 */
	public static function batches( APG_Backup_Repositorio $repo, array $head ) {
		yield self::versions_of( $repo, array( 'tables' => isset( $head['tables'] ) ? $head['tables'] : array() ) );
		$files = array();
		foreach ( $repo->snapshot_files( $head['id'] ) as $file ) {
			$files[] = $file;
			if ( count( $files ) >= 3000 ) {
				yield self::versions_of( $repo, array( 'files' => $files ) );
				$files = array();
			}
		}
		yield self::versions_of( $repo, array( 'files' => $files ) );
	}
}
