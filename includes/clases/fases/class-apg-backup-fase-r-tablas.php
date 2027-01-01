<?php
/**
 * Phase of a restore: the tables.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * Rebuilds every table of the list beside the live one, under a working name, and only when all
 * of them are whole swaps them in one RENAME TABLE, which the database does at once. Until that
 * moment the website keeps working with its tables, and a restore cut halfway changes nothing.
 *
 * The rows are written with the statements of the plugin, from the data of the backup; nothing
 * of the backup is run as SQL except the CREATE TABLE of each table, which the plugin itself
 * produced with SHOW CREATE TABLE.
 *
 * Foreign keys are taken out of the working tables (their names must be unique in the database)
 * and put back, with their own names, once the tables are in place.
 */
final class APG_Backup_Fase_R_Tablas implements APG_Backup_Fase {

	/**
	 * Bytes of a statement of rows, well below the usual max_allowed_packet.
	 */
	const SENTENCIA = 1048576;

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 */
	public function run( array &$state, $deadline ) {
		$tables = APG_Backup_Storage::read_json( $state['work']['tables'] );
		$tables = is_array( $tables ) ? $tables : array();
		if ( ! $tables ) {
			return true;
		}

		if ( ! isset( $state['tw'] ) ) {
			$state['tw'] = array(
				'i'       => 0,
				'block'   => 1,
				'created' => false,
				'fks'     => array(),
			);
		}
		$tw = &$state['tw'];

		$repo  = APG_Backup_Destinos::of_job( $state );
		$moves = APG_Backup_Restaurador::moves( $repo, (string) $state['work']['moves'] );

		$this->modes = array();

		// The swap was reached by a request that died before saving its state: nothing is built
		// again (the working tables may be in place already); the swap finds where it was.
		$marker = $state['work']['tables'] . '.swap';
		if ( is_file( $marker ) ) {
			$tw['i']       = count( $tables );
			$tw['created'] = false;
		}

		try {
			// A step that died after writing rows and before saving its state: the working table
			// has rows the state does not know. It is built again from the start, never twice.
			if ( $tw['created'] && $tw['i'] < count( $tables ) ) {
				$have = $this->conn( $tables[ $tw['i'] ]['table'] )->get_var( 'SELECT COUNT(*) FROM ' . APG_Backup_Volcado::q( self::work_name( $tables[ $tw['i'] ]['table'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted.
				if ( null === $have || (int) $have !== (int) ( isset( $tw['rows'] ) ? $tw['rows'] : -1 ) ) {
					$tw['created'] = false;
				}
			}

			while ( $tw['i'] < count( $tables ) && microtime( true ) < $deadline ) {
				$t   = $tables[ $tw['i'] ];
				$tmp = self::work_name( $t['table'] );
				$db  = $this->conn( $t['table'] );
				// Its files keep the name it had in the backup (another one in a migration).
				$from  = isset( $t['from'] ) ? (string) $t['from'] : (string) $t['table'];
				$files = APG_Backup_Volcado::files_of( $repo, array_merge( $t, array( 'table' => $from ) ) );
				if ( ! $files ) {
					throw new APG_Backup_Error( 'corrupt_snapshot', 'A table of the backup has no files: ' . $from );
				}

				if ( ! $tw['created'] ) {
					$sql               = APG_Backup_Volcado::create_of( APG_Backup_Volcado::read( $repo, $from, $files[0], $moves ) );
					list( $sql, $fks ) = self::split_foreign_keys( $sql );
					$sql               = APG_Backup_Restaurador::create_sql( $sql, $tmp );
					foreach ( $fks as $fk ) {
						if ( ! APG_Backup_Restaurador::foreign_key_ok( $fk ) ) {
							throw new APG_Backup_Error( 'corrupt_table', 'A foreign key of the backup is not plain: ' . $t['table'] );
						}
					}

					$db->query( 'DROP TABLE IF EXISTS ' . APG_Backup_Volcado::q( $tmp ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted.
					if ( false === $db->query( $sql ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- CREATE TABLE of the backup, see the class.
						throw new APG_Backup_Error( 'table_create', 'A table cannot be created: ' . $t['table'] . ' (' . $db->last_error . ')' );
					}
					if ( $fks && ! empty( $state['migrate'] ) && ! APG_Backup_Fuentes::external( $t['table'] ) && $state['migrate']['from_prefix'] !== $state['migrate']['to_prefix'] ) {
						$fks = str_replace( '`' . $state['migrate']['from_prefix'], '`' . $state['migrate']['to_prefix'], $fks );
					}
					if ( $fks ) {
						$tw['fks'][ $t['table'] ] = $fks;
					}
					$tw['created'] = true;
					$tw['block']   = 1;
					$tw['rows']    = 0;
				}

				// Rows, file by file (the first one is the structure).
				while ( $tw['block'] < count( $files ) && microtime( true ) < $deadline ) {
					$rows = APG_Backup_Volcado::rows( APG_Backup_Volcado::read( $repo, $from, $files[ $tw['block'] ], $moves ), count( $t['columns'] ) );
					$this->insert( $db, $tmp, $t['columns'], $rows );
					$tw['rows'] += count( $rows );
					++$tw['block'];
				}

				if ( $tw['block'] >= count( $files ) ) {
					++$tw['i'];
					$tw['created'] = false;
				}
			}

			if ( $tw['i'] < count( $tables ) ) {
				return false;
			}

			APG_Backup_Storage::write( $marker, '1' );
			$this->swap( $tables, $tw['fks'] );
		} finally {
			foreach ( $this->modes as $used ) {
				list( $db, $mode ) = $used;
				$db->query( 'SET SESSION FOREIGN_KEY_CHECKS = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Back to normal.
				$db->query( $db->prepare( 'SET SESSION sql_mode = %s', (string) $mode ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Back to normal.
			}
		}

		if ( ! empty( $state['own'] ) ) {
			APG_Backup_Restauracion::put_back( $state['own'] );
		}
		$state['stats']['tables_written'] = count( $tables );
		APG_Backup_Log::add( 'info', 'Tables restored', array( 'tables' => count( $tables ) ), $state['run'] );
		return true;
	}

	/**
	 * Each connection used, with the SQL mode to put back: '' for WordPress, the id of an
	 * external database for the others.
	 *
	 * @var array
	 */
	private $modes = array();

	/**
	 * Connection of a table, ready the first time: rows go back as they were (zero dates and IDs
	 * included) and in any order.
	 *
	 * @param string $table Table of the backup.
	 * @return wpdb
	 * @throws APG_Backup_Error When its database cannot be reached.
	 */
	private function conn( $table ) {
		$db  = APG_Backup_Fuentes::conn( $table );
		$key = APG_Backup_Fuentes::external( $table ) ? substr( (string) $table, 5, 8 ) : '';
		if ( ! isset( $this->modes[ $key ] ) ) {
			$this->modes[ $key ] = array( $db, (string) $db->get_var( 'SELECT @@SESSION.sql_mode' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Session setting.
			$db->query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
			$db->query( 'SET SESSION FOREIGN_KEY_CHECKS = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
		}
		return $db;
	}

	/**
	 * Working name of a table: short and unique.
	 *
	 * @param string $table Table.
	 * @return string
	 */
	public static function work_name( $table ) {
		global $wpdb;
		return $wpdb->base_prefix . 'apgbr_' . substr( md5( $table ), 0, 16 );
	}

	/**
	 * Name of the old table while it is swapped out.
	 *
	 * @param string $table Table.
	 * @return string
	 */
	private static function old_name( $table ) {
		global $wpdb;
		return $wpdb->base_prefix . 'apgbo_' . substr( md5( $table ), 0, 16 );
	}

	/**
	 * Inserts rows.
	 *
	 * @param wpdb   $db      Connection.
	 * @param string $table   Working table.
	 * @param array  $columns Columns, in the order of the values.
	 * @param array  $rows    Rows.
	 * @return void
	 * @throws APG_Backup_Error When the database refuses them.
	 */
	private function insert( $db, $table, array $columns, array $rows ) {
		$head   = 'INSERT INTO ' . APG_Backup_Volcado::q( $table ) . ' (' . implode( ',', array_map( array( 'APG_Backup_Volcado', 'q' ), $columns ) ) . ') VALUES ';
		$values = array();
		$bytes  = 0;

		foreach ( $rows as $row ) {
			$parts = array();
			foreach ( (array) $row as $value ) {
				$parts[] = null === $value ? 'NULL' : "'" . $this->escape( $db, (string) $value ) . "'";
			}
			$sql      = '(' . implode( ',', $parts ) . ')';
			$values[] = $sql;
			$bytes   += strlen( $sql );
			if ( $bytes >= self::SENTENCIA ) {
				$this->run_insert( $db, $head, $values, $table );
				$values = array();
				$bytes  = 0;
			}
		}
		if ( $values ) {
			$this->run_insert( $db, $head, $values, $table );
		}
	}

	/**
	 * Runs one INSERT.
	 *
	 * @param wpdb   $db     Connection.
	 * @param string $head   Start of the statement.
	 * @param array  $values Rows, as SQL.
	 * @param string $table  Table, for the error.
	 * @return void
	 * @throws APG_Backup_Error When the database refuses it.
	 */
	private function run_insert( $db, $head, array $values, $table ) {
		$error = APG_Backup_Restaurador::raw( $head . implode( ',', $values ), $db );
		if ( '' !== $error ) {
			throw new APG_Backup_Error( 'table_rows', 'Rows cannot be written in ' . $table . ': ' . $error );
		}
	}

	/**
	 * Escapes a value with the connection itself (binary safe, and without the placeholder
	 * escaping of $wpdb, which would change every "%" of the data).
	 *
	 * @param wpdb   $db    Connection.
	 * @param string $value Value.
	 * @return string
	 */
	private function escape( $db, $value ) {
		if ( $db->dbh instanceof mysqli ) {
			return mysqli_real_escape_string( $db->dbh, $value ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_real_escape_string -- Binary safe, without the placeholder escaping of $wpdb (see above).
		}
		return addslashes( $value );
	}

	/**
	 * Swaps the working tables in, in one statement, and drops the old ones.
	 *
	 * @param array $tables Tables restored.
	 * @param array $fks    Foreign keys taken out: table => list of definitions.
	 * @return void
	 * @throws APG_Backup_Error When the database refuses it.
	 */
	private function swap( array $tables, array $fks ) {
		// One RENAME per database: WordPress and each external one.
		$groups = array();
		foreach ( $tables as $t ) {
			$groups[ APG_Backup_Fuentes::external( $t['table'] ) ? substr( (string) $t['table'], 5, 8 ) : '' ][] = $t;
		}
		foreach ( $groups as $group ) {
			$this->swap_group( $this->conn( $group[0]['table'] ), $group, $fks );
		}
		wp_cache_flush();
	}

	/**
	 * Swaps the working tables of one database in, in one statement, and drops the old ones.
	 *
	 * @param wpdb  $wpdb   Connection of these tables.
	 * @param array $tables Tables restored in it.
	 * @param array $fks    Foreign keys taken out: table => list of definitions.
	 * @return void
	 * @throws APG_Backup_Error When the database refuses it.
	 */
	private function swap_group( $db, array $tables, array $fks ) {
		$real = function ( $table ) {
			return APG_Backup_Fuentes::real_table( $table );
		};

		// Every table of the database: a backup may hold tables without the prefix (F5).
		$live = array_flip( (array) $db->get_col( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Listing tables.
		// Swapped already by a request that died before saving its state: no working table is
		// left and every restored table is in place. The RENAME is never repeated half-way.
		$waiting = 0;
		foreach ( $tables as $t ) {
			$waiting += isset( $live[ self::work_name( $t['table'] ) ] ) ? 1 : 0;
		}
		if ( 0 === $waiting ) {
			foreach ( $tables as $t ) {
				if ( ! isset( $live[ $real( $t['table'] ) ] ) ) {
					throw new APG_Backup_Error( 'table_swap', 'A restored table is missing: ' . $t['table'] );
				}
			}
		} elseif ( $waiting !== count( $tables ) ) {
			throw new APG_Backup_Error( 'table_swap', 'Some rebuilt tables are missing: the restore of the database has to start again.' );
		} else {
			$pairs = array();
			foreach ( $tables as $t ) {
				$db->query( 'DROP TABLE IF EXISTS ' . APG_Backup_Volcado::q( self::old_name( $t['table'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Leftover of a restore cut before.
				if ( isset( $live[ $real( $t['table'] ) ] ) ) {
					$pairs[] = APG_Backup_Volcado::q( $real( $t['table'] ) ) . ' TO ' . APG_Backup_Volcado::q( self::old_name( $t['table'] ) );
				}
				$pairs[] = APG_Backup_Volcado::q( self::work_name( $t['table'] ) ) . ' TO ' . APG_Backup_Volcado::q( $real( $t['table'] ) );
			}
			if ( false === $db->query( 'RENAME TABLE ' . implode( ', ', $pairs ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Identifiers quoted.
				throw new APG_Backup_Error( 'table_swap', 'The restored tables cannot be put in place: ' . $db->last_error );
			}
		}

		// What follows the swap, also when a request died after it: every step can be repeated.
		foreach ( $tables as $t ) {
			$db->query( 'DROP TABLE IF EXISTS ' . APG_Backup_Volcado::q( self::old_name( $t['table'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted.
		}
		foreach ( $tables as $t ) {
			$table = $t['table'];
			foreach ( isset( $fks[ $table ] ) ? (array) $fks[ $table ] : array() as $fk ) {
				if ( preg_match( '/^CONSTRAINT `((?:[^`]|``)+)`/', $fk, $m ) && $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = %s AND CONSTRAINT_NAME = %s', $real( $table ), str_replace( '``', '`', $m[1] ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Schema.
					continue; // Put back by a request that died after it.
				}
				if ( false === $db->query( 'ALTER TABLE ' . APG_Backup_Volcado::q( $real( $table ) ) . ' ADD ' . $fk ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Checked with foreign_key_ok() when it was read.
					// The data is back; the restriction is not: said in the report, not hidden.
					APG_Backup_Log::add(
						'warning',
						'A foreign key could not be put back',
						array(
							'table' => $table,
							'key'   => substr( $fk, 0, 160 ),
							'error' => $db->last_error,
						)
					);
				}
			}
		}
	}

	/**
	 * Takes the foreign keys out of a CREATE TABLE.
	 *
	 * @param string $sql CREATE TABLE.
	 * @return array array( CREATE TABLE without them, list of "CONSTRAINT … FOREIGN KEY …" ).
	 */
	private static function split_foreign_keys( $sql ) {
		$fks   = array();
		$lines = explode( "\n", $sql );
		$keep  = array();
		foreach ( $lines as $line ) {
			if ( preg_match( '/^\s*CONSTRAINT\s+`(?:[^`]|``)+`\s+FOREIGN KEY/i', $line ) ) {
				$fks[] = rtrim( trim( $line ), ',' );
				continue;
			}
			$keep[] = $line;
		}
		if ( ! $fks ) {
			return array( $sql, array() );
		}
		// The line before ") ENGINE…" must not end with a comma any more.
		for ( $i = count( $keep ) - 1; $i > 0; $i-- ) {
			if ( preg_match( '/^\)/', ltrim( $keep[ $i ] ) ) ) {
				$keep[ $i - 1 ] = rtrim( $keep[ $i - 1 ], ',' );
				break;
			}
		}
		return array( implode( "\n", $keep ), $fks );
	}
}
