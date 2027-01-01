<?php
/**
 * Phase of a backup: the database.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * Backs up only the parts of the tables that changed, as plain SQL (D-024).
 *
 * Every table with a numeric primary key is split into blocks by the value of its key: block k
 * holds the rows whose key is between k × step and (k + 1) × step − 1. The step is chosen the
 * first time (about BLOQUE rows per block, or BLOQUE_BYTES when they are big) and kept, so a block
 * is the same set of keys in every backup. For every block the database computes a fingerprint in one query (number of rows, and
 * the XOR and the sum of the CRC32 of every row), and only the blocks whose fingerprint changed
 * are read and stored. A new row, an edited post, a new order: one block of its table.
 *
 * A table without a numeric key is one block, fingerprinted the same way.
 *
 * On the destination every table is a folder of database/ (APG_Backup_Volcado): structure.sql.gz
 * and one file per block, <k>.sql.gz, with the INSERT statements of its rows. A block bigger
 * than PARTE goes in several files: <k>.sql.gz, <k>_1.sql.gz… With a passphrase they are
 * encrypted (.sql.gz.crypt). The version a changed block replaces goes to the history of the run
 * (APG_Backup_Espejo).
 *
 * In the catalogue of the mirror the size of a piece is its size on the destination, and the
 * date column, which a piece of the database has no use for, keeps the step of the table (in
 * the row of its structure) and the number of files of a block (in the row of its first file).
 *
 * Each table is consistent with itself block by block, as with any backup that runs in steps:
 * a row changed while the backup runs may be in the state before or after the change.
 */
final class APG_Backup_Fase_Bd implements APG_Backup_Fase {

	/**
	 * Rows per block, roughly.
	 */
	const BLOQUE = 2000;

	/**
	 * Bytes per block, roughly, when its rows are big: a row changed sends its whole block again.
	 */
	const BLOQUE_BYTES = 524288;

	/**
	 * Tables up to this size are split looking at where their keys are, and split again when their
	 * blocks are too big: 3,700 options with keys up to 21 million were two blocks, and the big one
	 * went up whole, 1.4 MB, in every backup.
	 */
	const REPARTIR_HASTA = 67108864;

	/**
	 * Blocks at most of a table split that way.
	 */
	const BLOQUES_MAX = 256;

	/**
	 * Blocks fingerprinted per query.
	 */
	const VENTANA = 500;

	/**
	 * Rows read per query while exporting.
	 */
	const PAGINA = 500;

	/**
	 * Bytes of SQL after which a block goes on in another file.
	 */
	const PARTE = 16777216;

	/**
	 * Sealed pieces up to this size go up in one request; bigger ones in steps.
	 */
	const DE_UNA_VEZ = 4194304;

	/**
	 * First line of the local SQL files: a request to them from the web runs it and gets nothing.
	 */
	const GUARDA = "<?php exit; ?>\n";

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 * @throws APG_Backup_Error When a table cannot be read or written.
	 */
	public function run( array &$state, $deadline ) {
		if ( 'files' === $state['what'] ) {
			return true;
		}

		$espejo = new APG_Backup_Espejo( APG_Backup_Destinos::of_job( $state ), $state );

		if ( ! isset( $state['db'] ) ) {
			$state['db']              = array(
				'tables'  => empty( $state['tables_map'] ) ? $this->tables() : array_keys( $state['tables_map'] ),
				'i'       => 0,
				'current' => null,
				// A conversion stores its tables beside the mirror, never deleting what it has.
				'swept'   => ! empty( $state['tables_map'] ),
			);
			$state['stats']['tables'] = count( $state['db']['tables'] );
			// Once a week it looks for tables whose blocks grew too big: it goes through their keys.
			if ( empty( $state['tables_map'] ) && time() - (int) APG_Backup_State::get( 'split:' . $state['repo'], 0 ) > WEEK_IN_SECONDS ) {
				APG_Backup_State::set( 'split:' . $state['repo'], time() );
				$state['db']['split'] = true;
			}
		}
		$db = &$state['db'];

		// The tables of a conversion are made by it, a moment before: a damaged one is a failure.
		$guard   = empty( $state['tables_map'] );
		$reading = APG_Backup_Storage::dir( 'temp' ) . $state['run'] . '-reading.json';
		if ( $guard && $db['i'] < count( $db['tables'] ) && ! isset( $db['bad'] ) && APG_Backup_Tablas::falls( $reading, $db['tables'][ $db['i'] ], $db['current'] ) ) {
			$this->found_bad( $db, $state, 'The database server stopped every time it was read', 'caida' );
		}

		while ( microtime( true ) < $deadline ) {
			if ( $db['i'] >= count( $db['tables'] ) ) {
				if ( ! $db['swept'] ) {
					$db['swept'] = $espejo->sweep( 'database/', $deadline );
					continue;
				}
				$espejo->flush();
				wp_delete_file( $reading );
				APG_Backup_Log::add(
					'info',
					'Database stored',
					array(
						'tables'         => count( $db['tables'] ),
						'changed_blocks' => $state['stats']['chunks_new'],
					),
					$state['run']
				);
				return true;
			}

			$table = $db['tables'][ $db['i'] ];
			if ( $guard && null === $db['current'] && ! isset( $db['bad'] ) ) {
				$why = APG_Backup_Tablas::why_bad( $table );
				if ( '' !== $why ) {
					$db['bad'] = $why;
				} elseif ( ! isset( $db['fixed'][ $table ] ) && APG_Backup_Tablas::suspect( $table ) ) {
					$this->found_bad( $db, $state, 'WPOptimizing found it damaged', 'corrupta' );
				} else {
					APG_Backup_Tablas::falls( $reading, $table, null );
				}
			}
			if ( isset( $db['bad'] ) ) {
				if ( ! $this->bad_table( $table, $state, $espejo, $deadline ) ) {
					return false; // The lock of the step went with the connection: the runner sees to it.
				}
				continue;
			}

			try {
				if ( null === $db['current'] ) {
					$db['current'] = $this->start_table( $table, $state, $espejo );
				}
				$ended = null !== $db['current'] && $this->work_table( $db['current'], $state, $espejo, $deadline );
			} catch ( APG_Backup_Error $e ) {
				if ( ! $guard || ! in_array( $e->codigo(), array( 'table_damaged', 'table_fell' ), true ) ) {
					throw $e;
				}
				$fell = 'table_fell' === $e->codigo();
				$this->found_bad( $db, $state, $e->getMessage(), $fell ? 'caida' : 'corrupta' );
				if ( $fell ) {
					return false; // The lock of the step went with the connection: the runner sees to it.
				}
				continue;
			}

			// A table deleted while the backup runs (a temporary table of another plugin) is skipped.
			$gone = null === $db['current'];
			if ( ! $gone && $ended ) {
				$gone = ! empty( $db['current']['gone'] );
				if ( ! $gone ) {
					$this->end_table( $db['current'], $state );
				}
				$db['current'] = null;
				++$db['i'];
			} elseif ( $gone ) {
				++$db['i'];
			}
			if ( $gone ) {
				APG_Backup_Log::add( 'debug', 'Table deleted during the backup', array( 'table' => $db['tables'][ $db['i'] - 1 ] ), $state['run'] );
				if ( ! empty( $state['tables_map'] ) ) {
					$state['args']['keep_old'] = 'unread'; // A conversion without one of its tables: the old backup is kept.
				}
			}
		}
		return false;
	}

	/**
	 * Tables to back up: every table of WordPress (every site of the network), without the
	 * tables of the plugin.
	 *
	 * @return array
	 */
	private function tables() {
		global $wpdb;

		$like   = $wpdb->esc_like( $wpdb->base_prefix ) . '%';
		$tables = $wpdb->get_col( $wpdb->prepare( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Listing tables.
		// A WordPress always has tables: none, or an error, is a failed read, never an empty backup.
		if ( '' !== (string) $wpdb->last_error || ! $tables ) {
			throw new APG_Backup_Error( 'db_read', 'The tables of the database cannot be listed: ' . $wpdb->last_error, true );
		}

		$own = $wpdb->base_prefix . 'apg_backup_';
		$out = array();
		foreach ( $tables as $table ) {
			if ( 0 !== strpos( $table, $own ) && ! self::matches( $table, 'tables_exclude' ) ) {
				$out[] = $table;
			}
		}
		// Tables of the same database outside WordPress, when the settings name them.
		if ( '' !== trim( (string) APG_Backup_Settings::get( 'tables_other' ) ) ) {
			$all = (array) $wpdb->get_col( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Listing tables.
			foreach ( $all as $table ) {
				if ( 0 !== strpos( $table, $wpdb->base_prefix ) && 0 !== strpos( $table, 'apgb' ) && self::matches( $table, 'tables_other' ) ) {
					$out[] = $table;
				}
			}
		}
		sort( $out );

		/**
		 * Tables of a backup of the database.
		 *
		 * @param array $out Tables.
		 */
		return array_values( (array) apply_filters( 'apg_backup_tablas', $out ) );
	}

	/**
	 * A table that cannot be read is skipped only when it really is not there any more (a
	 * temporary table of another plugin). If it is, the error is a read error: the step is
	 * repeated, and the backup fails rather than finishing without the table.
	 *
	 * @param string $table Table.
	 * @return void
	 * @throws APG_Backup_Error When the table exists.
	 */
	private static function must_be_gone( $table ) {
		$db     = APG_Backup_Fuentes::conn( $table );
		$last   = $db->last_error;
		$error  = self::unread( $db, 'The table ' . $table . ' cannot be read: ' . $last );
		$exists = $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', APG_Backup_Fuentes::real_table( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Checking a table.
		if ( null === $exists || (int) $exists > 0 ) {
			throw $error;
		}
	}

	/**
	 * The error of a table that cannot be read: damaged, or one that may go away by itself.
	 *
	 * @param wpdb   $db   Connection, right after the query that failed.
	 * @param string $text Message.
	 * @return APG_Backup_Error
	 */
	private static function unread( $db, $text ) {
		if ( APG_Backup_Tablas::last_is_damage( $db ) ) {
			return new APG_Backup_Error( 'table_damaged', $text );
		}
		return APG_Backup_Tablas::fell_twice( $db ) ? new APG_Backup_Error( 'table_fell', $text ) : new APG_Backup_Error( 'db_read', $text, true );
	}

	/**
	 * A table turned out to be damaged: it is not read any more.
	 *
	 * @param array  $db    Work of the phase, changed in place.
	 * @param array  $state State.
	 * @param string $error What happened.
	 * @param string $kind  How it was found, see APG_Backup_Tablas::note_bad().
	 * @return void
	 */
	private function found_bad( array &$db, array $state, $error, $kind ) {
		$table = $db['tables'][ $db['i'] ];
		// Repaired in this same backup and damaged again: once is enough.
		$db['bad']     = isset( $db['fixed'][ $table ] ) ? 'falls' : 'new';
		$db['current'] = null;
		APG_Backup_Tablas::note_bad( $table, $db['bad'], $kind );
		APG_Backup_Log::add(
			'warning',
			'Damaged table found',
			array(
				'table' => $table,
				'error' => $error,
			),
			$state['run']
		);
	}

	/**
	 * What is done with a damaged table: it is repaired and then backed up as any other, or, when
	 * it cannot be, the backup goes on with its last good version. A backup without one table is
	 * worth more than none, which is what a website had for three weeks because of one.
	 *
	 * @param string            $table    Table.
	 * @param array             $state    State, changed in place.
	 * @param APG_Backup_Espejo $espejo   Mirror.
	 * @param float             $deadline Deadline.
	 * @return bool Whether the step may go on: not after the database server went down.
	 */
	private function bad_table( $table, array &$state, APG_Backup_Espejo $espejo, $deadline ) {
		$db     = &$state['db'];
		$before = self::last_line( $table, $espejo->repo() );
		if ( 'new' === $db['bad'] ) {
			$why = 'off';
			$db['bad'] = $why;
		}

		$kept = $before ? $this->keep_last( $before, $state, $espejo ) : false;
		APG_Backup_Tablas::note_bad( $table, $db['bad'], null, $kept ? self::good_since( $before ) : 0 );
		APG_Backup_Log::add(
			'warning',
			$kept ? 'A damaged table goes in the backup as it was in the last one' : 'A damaged table is not in the backup',
			array(
				'table' => $table,
				'why'   => $db['bad'], // The code: each one reads it in their language.
			),
			$state['run']
		);
		$state['stats']['damaged'][] = $table;
		unset( $db['bad'] );
		$db['current'] = null;
		++$db['i'];
		return true;
	}

	/**
	 * When the version of a table that a backup keeps was good: the newest run of its pieces, whose
	 * name begins with its date.
	 *
	 * @param array $line Line of the table.
	 * @return int
	 */
	private static function good_since( array $line ) {
		$runs = array_merge( array( (string) $line['structure'][1] ), array_map( 'strval', array_column( $line['blocks'], 3 ) ) );
		return preg_match( '/(\d{8})-(\d{6})/', max( $runs ), $m ) ? (int) strtotime( $m[1] . 'T' . $m[2] . 'Z' ) : 0;
	}

	/**
	 * Line of a table in the last backup of the destination.
	 *
	 * @param string                 $table Table.
	 * @param APG_Backup_Repositorio $repo  Repository.
	 * @return array|null
	 */
	private static function last_line( $table, APG_Backup_Repositorio $repo ) {
		// The manifest of a big website takes a while to read, and this is asked for in every call.
		static $lines = array();

		$key = $repo->id() . '|' . $table;
		if ( ! array_key_exists( $key, $lines ) ) {
			$lines[ $key ] = null;
			$manifest      = APG_Backup_Fase_Cerrar::last_manifest( $repo );
			foreach ( $manifest && ! empty( $manifest['tables'] ) ? $manifest['tables'] : array() as $line ) {
				if ( $line['table'] === $table ) {
					$lines[ $key ] = $line;
				}
			}
		}
		return $lines[ $key ];
	}

	/**
	 * Puts a table in the backup as it was in the last one. Each piece is noted as found by this
	 * run, so that it stays in the mirror; one that this run already moved to the history,
	 * before the table turned out to be damaged, is brought back.
	 *
	 * @param array             $line   Line of the table in the last backup.
	 * @param array             $state  State, changed in place.
	 * @param APG_Backup_Espejo $espejo Mirror.
	 * @return bool Whether it could.
	 * @throws APG_Backup_Error When the disk is full.
	 */
	private function keep_last( array $line, array &$state, APG_Backup_Espejo $espejo ) {
		$repo   = $espejo->repo();
		$pieces = APG_Backup_Volcado::pieces( $repo, $line );
		if ( ! $pieces ) {
			return false;
		}
		$known = $espejo->known( wp_list_pluck( $pieces, 0 ) );
		$same  = array();
		$back  = array();
		foreach ( $pieces as $piece ) {
			list( $remote, $size, $number, $hash, $since ) = $piece;
			if ( isset( $known[ $remote ] ) && $known[ $remote ][3] === $since ) {
				$same[ $remote ] = $since;
				continue;
			}
			$raw = $repo->read_version( $remote, $since, APG_Backup_Catalogo::moves_at( $repo->id(), $remote ) );
			if ( null === $raw ) {
				return false;
			}
			if ( isset( $known[ $remote ] ) ) {
				$espejo->retire( array( $remote => $known[ $remote ][3] ) );
			}
			$espejo->upload_contents( $raw, $remote );
			$espejo->note( array( array( $remote, $size, $number, $hash, $state['run'], $state['run'] ) ) );
			$back[ $remote ] = true;
		}
		$espejo->same( $same );

		// A block has one run for all its files, so one brought back in part goes up whole.
		foreach ( $line['blocks'] as $i => $block ) {
			$files = array();
			foreach ( array_keys( array_values( (array) $block[4] ) ) as $p ) {
				$files[] = $repo->db_path( $line['table'], APG_Backup_Volcado::part_name( (string) $block[0], $p ), $repo->table_sealed( $line ) );
			}
			$moved = array_intersect( $files, array_keys( $back ) );
			if ( ! $moved ) {
				continue;
			}
			if ( count( $moved ) < count( $files ) ) {
				return false;
			}
			$line['blocks'][ $i ][3] = $state['run'];
		}
		if ( isset( $back[ $pieces[0][0] ] ) ) {
			$line['structure'][1] = $state['run'];
		}
		$text = wp_json_encode( $line ) . "\n";
		if ( strlen( $text ) !== (int) file_put_contents( $state['work']['tables'], $text, FILE_APPEND ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Working file.
			throw new APG_Backup_Error( 'disk_full', 'The list of the backup cannot be written whole (disk full or over quota).' );
		}
		return true;
	}

	/**
	 * Whether only the structure of a table is backed up (the setting "Tables without data"). The
	 * patterns compare with the name without the prefix of the network or of the site, so
	 * "actionscheduler_logs" covers every site.
	 *
	 * @param string $table Table.
	 * @return bool
	 */
	public static function structure_only( $table ) {
		return self::matches( $table, 'tables_no_data' );
	}

	/**
	 * Whether a table is named by a setting of lists of tables: by its name without the prefix
	 * (and without the number of its site), or by its whole name; patterns such as wsal_* too.
	 *
	 * @param string $table   Table.
	 * @param string $setting tables_no_data, tables_exclude or tables_other.
	 * @return bool
	 */
	public static function matches( $table, $setting ) {
		global $wpdb;
		$patterns = array_filter( array_map( 'trim', explode( "\n", (string) APG_Backup_Settings::get( $setting ) ) ), 'strlen' );
		if ( ! $patterns ) {
			return false;
		}
		$short = 0 === strpos( $table, $wpdb->base_prefix ) ? substr( $table, strlen( $wpdb->base_prefix ) ) : $table;
		$short = preg_replace( '/^\d+_/', '', $short );
		foreach ( $patterns as $pattern ) {
			$re = APG_Backup_Escaner::regex( $pattern );
			if ( null !== $re ? preg_match( $re, $short ) || preg_match( $re, $table ) : fnmatch( $pattern, $short ) || fnmatch( $pattern, $table ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Kinds of rows of a table of WordPress that the settings leave out of the backups: the
	 * revisions of the entries, the transients (a cache that WordPress and the plugins rebuild)
	 * and the comments in spam or in the bin. A restore puts the table back without them.
	 *
	 * @param string $table Table.
	 * @return array Kinds: revisions, transients, spam.
	 */
	public static function rows_left_out( $table ) {
		$base = self::base_of( $table );
		$out  = array();
		if ( 'posts' === $base && APG_Backup_Settings::get( 'skip_revisions' ) ) {
			$out[] = 'revisions';
		}
		if ( in_array( $base, array( 'options', 'sitemeta' ), true ) && APG_Backup_Settings::get( 'skip_transients' ) ) {
			$out[] = 'transients';
		}
		if ( 'comments' === $base && APG_Backup_Settings::get( 'skip_spam' ) ) {
			$out[] = 'spam';
		}
		return $out;
	}

	/**
	 * SQL condition of the rows kept. Built only from fixed text: the kinds come from the
	 * manifest of a backup, which lives on the destination, so nothing of it reaches the query.
	 *
	 * @param string $table Table.
	 * @param array  $out   Kinds of rows left out.
	 * @return string Condition, or '' for every row.
	 */
	public static function rows_where( $table, array $out ) {
		$base = self::base_of( $table );
		$sql  = array();
		if ( 'posts' === $base && in_array( 'revisions', $out, true ) ) {
			$sql[] = "`post_type` <> 'revision'";
		}
		if ( 'options' === $base && in_array( 'transients', $out, true ) ) {
			$sql[] = '`option_name` NOT LIKE \'\_transient\_%\' AND `option_name` NOT LIKE \'\_site\_transient\_%\'';
		}
		if ( 'sitemeta' === $base && in_array( 'transients', $out, true ) ) {
			$sql[] = '`meta_key` NOT LIKE \'\_site\_transient\_%\'';
		}
		if ( 'comments' === $base && in_array( 'spam', $out, true ) ) {
			$sql[] = "`comment_approved` NOT IN ('spam','trash')";
		}
		return implode( ' AND ', $sql );
	}

	/**
	 * Name of a table of WordPress without the prefix and the number of its site (posts for
	 * wp_3_posts); sitemeta only for the table of the network. '' for any other table.
	 *
	 * @param string $table Table.
	 * @return string
	 */
	private static function base_of( $table ) {
		global $wpdb;
		if ( 0 !== strpos( $table, $wpdb->base_prefix ) ) {
			return '';
		}
		$short = substr( $table, strlen( $wpdb->base_prefix ) );
		if ( 'sitemeta' === $short ) {
			return 'sitemeta';
		}
		return preg_match( '/^(?:\d+_)?(posts|options|comments)$/', $short, $m ) ? $m[1] : '';
	}

	/**
	 * Checks a MyISAM or Aria table before it is copied, and repairs it when it is damaged: a
	 * damaged one cannot be read whole. InnoDB tables are not checked: with a damaged page the
	 * check itself stops the server, on a table that was fine for everything else.
	 *
	 * @param string $table Table.
	 * @param string $run   Run.
	 * @return void
	 */
	private static function check_table( $table, $run ) {
		$db     = APG_Backup_Fuentes::conn( $table );
		$real   = APG_Backup_Fuentes::real_table( $table );
		$engine = (string) $db->get_var( $db->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $real ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Engine of a table.
		if ( ! in_array( strtolower( $engine ), array( 'myisam', 'aria' ), true ) ) {
			return;
		}
		// Checked or optimized by WPOptimizing in the last day: not twice.
		$checked = (array) apply_filters( 'wpoptimizing_tablas_revisadas', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of WPOptimizing.
		if ( isset( $checked[ $table ] ) && time() - (int) $checked[ $table ] < DAY_IN_SECONDS ) {
			return;
		}
		$suppress = $db->suppress_errors( true );
		$check    = (array) $db->get_results( 'CHECK TABLE ' . APG_Backup_Volcado::q( $real ) . ' QUICK', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted.
		$bad      = self::table_message( $check );
		if ( null !== $bad ) {
			$repair = (array) $db->get_results( 'REPAIR TABLE ' . APG_Backup_Volcado::q( $real ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted.
			$still  = self::table_message( $repair );
			APG_Backup_Log::add(
				null === $still ? 'warning' : 'error',
				null === $still ? 'Damaged table repaired' : 'A damaged table could not be repaired',
				array(
					'table' => $table,
					'error' => null === $still ? $bad : $still,
				),
				$run
			);
		}
		if ( null === $bad ) {
			self::optimize_table( $db, $table, $real, $run );
		}
		$db->suppress_errors( $suppress );
	}

	/**
	 * Gives back the space that the deleted rows of a MyISAM or Aria table still take, when it is
	 * worth it: 32 MB and a tenth of the table, once a week at most. Never an InnoDB one, whose
	 * optimization writes the whole table again: a backup is not the moment for that.
	 *
	 * @param wpdb   $db    Connection.
	 * @param string $table Table.
	 * @param string $real  Its name in its database.
	 * @param string $run   Run.
	 * @return void
	 */
	private static function optimize_table( $db, $table, $real, $run ) {
		$size = $db->get_row( $db->prepare( 'SELECT DATA_LENGTH + INDEX_LENGTH, DATA_FREE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $real ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Size of a table.
		if ( ! $size || $size[1] < 32 * MB_IN_BYTES || $size[1] * 10 < $size[0] || APG_Backup_Tablas::others_at_work() ) {
			return;
		}
		$done = (array) APG_Backup_State::get( 'optimized_tables', array() );
		if ( isset( $done[ $table ] ) && time() - (int) $done[ $table ] < WEEK_IN_SECONDS ) {
			return;
		}
		$done[ $table ] = time();
		APG_Backup_State::set( 'optimized_tables', $done ); // Before: one that never ends is not tried in every step.
		$db->get_results( 'OPTIMIZE TABLE ' . APG_Backup_Volcado::q( $real ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted.
		APG_Backup_Log::add(
			'info',
			'Table optimized before its backup',
			array(
				'table' => $table,
				'bytes' => (int) $size[1],
			),
			$run
		);
	}

	/**
	 * The problem reported by CHECK TABLE or REPAIR TABLE, or null when the table is fine.
	 *
	 * @param array $rows Rows of the answer (Table, Op, Msg_type, Msg_text).
	 * @return string|null
	 */
	private static function table_message( array $rows ) {
		if ( ! $rows ) {
			return 'no answer';
		}
		foreach ( $rows as $row ) {
			$type = strtolower( isset( $row['Msg_type'] ) ? (string) $row['Msg_type'] : '' );
			$text = isset( $row['Msg_text'] ) ? (string) $row['Msg_text'] : '';
			if ( 'error' === $type || ( 'status' === $type && ! in_array( $text, array( 'OK', 'Table is already up to date' ), true ) ) ) {
				return $text;
			}
		}
		return null;
	}

	/**
	 * Sets up the work on a table, and stores its structure when it changed.
	 *
	 * @param string            $table  Table.
	 * @param array             $state  State.
	 * @param APG_Backup_Espejo $espejo Mirror.
	 * @return array|null Work of the table, or null when it no longer exists.
	 * @throws APG_Backup_Error When it cannot be read.
	 */
	private function start_table( $table, array &$state, APG_Backup_Espejo $espejo ) {
		$db   = APG_Backup_Fuentes::conn( $table );
		$name = self::name_of( $state, $table );
		$real = APG_Backup_Fuentes::real_table( $table );
		$repo = $espejo->repo();

		if ( empty( $state['tables_map'] ) && APG_Backup_Settings::get( 'check_tables' ) ) {
			self::check_table( $table, $state['run'] );
		}

		$suppress = $db->suppress_errors( true );
		$create   = $db->get_row( 'SHOW CREATE TABLE ' . APG_Backup_Volcado::q( $real ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted.
		$db->suppress_errors( $suppress );
		if ( ! $create ) {
			self::must_be_gone( $table );
			return null;
		}
		$columns = array();
		$binary  = array();
		$types   = array();
		$cols    = $db->get_results( 'SHOW COLUMNS FROM ' . APG_Backup_Volcado::q( $real ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted.
		if ( '' !== (string) $db->last_error || ! $cols ) {
			self::must_be_gone( $table );
			return null;
		}
		foreach ( $cols as $col ) {
			$columns[]            = $col->Field; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Column of MySQL.
			$types[ $col->Field ] = strtolower( $col->Type ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Column of MySQL.
			$binary[]             = (bool) preg_match( '/blob|binary|^bit/', $types[ $col->Field ] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Column of MySQL.
		}
		$keys = (array) $db->get_results( 'SHOW KEYS FROM ' . APG_Backup_Volcado::q( $real ) . " WHERE Key_name = 'PRIMARY'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted.
		if ( '' !== (string) $db->last_error ) {
			throw self::unread( $db, 'The keys of ' . $table . ' cannot be read: ' . $db->last_error );
		}
		usort(
			$keys,
			function ( $a, $b ) {
				return (int) $a->Seq_in_index - (int) $b->Seq_in_index; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Column of MySQL.
			}
		);
		$pk = array();
		foreach ( $keys as $key ) {
			$pk[] = $key->Column_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Column of MySQL.
		}

		// Numeric first column of the key: blocks by its value.
		$block_col = ( $pk && preg_match( '/^(tiny|small|medium|big)?int/', $types[ $pk[0] ] ) ) ? $pk[0] : null;

		// The structure: its row in the catalogue keeps the step of the table.
		$sql    = self::create_of( (string) $create[1], $real, $name );
		$hash   = sha1( $sql );
		$remote = $repo->db_path( $name, 'structure' );
		$known  = $espejo->known( array( $remote ) );
		$before = isset( $known[ $remote ] ) ? $known[ $remote ] : null;
		$step   = 0;
		if ( $block_col ) {
			if ( $before && $before[1] > 0 ) {
				$step = empty( $state['db']['split'] ) ? $before[1] : self::smaller( $db, $real, $block_col, (int) $before[1] );
			} else {
				$range = $db->get_row( 'SELECT MIN(' . APG_Backup_Volcado::q( $block_col ) . ') lo, MAX(' . APG_Backup_Volcado::q( $block_col ) . ') hi, COUNT(*) n FROM ' . APG_Backup_Volcado::q( $real ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Identifiers quoted.
				if ( '' !== (string) $db->last_error || ! $range ) {
					throw self::unread( $db, 'The size of ' . $table . ' cannot be read: ' . $db->last_error );
				}
				$n    = (int) $range->n;
				$span = $n ? (float) $range->hi - (float) $range->lo + 1 : 0;
				$size = self::bytes_of( $db, $real );
				$rows = self::rows_per_block( $n, $size );
				$step = $n ? max( 1, (int) ceil( $span / max( 1, $n / $rows ) ) ) : self::BLOQUE;
				if ( $n && $size <= self::REPARTIR_HASTA ) {
					$step = min( $step, self::spread( $db, $real, $block_col, $rows, $step ) );
				}
			}
		}
		if ( $before && $before[2] === $hash && $before[1] === $step ) {
			$espejo->same( array( $remote => $before[3] ) );
			$structure = array( $hash, $before[3], $before[0] );
		} else {
			if ( $before ) {
				$espejo->retire( array( $remote => $before[3] ) );
			}
			$sealed = $repo->seal_db( APG_Backup_Volcado::structure( $name, $sql ), $name, 'structure' );
			$espejo->upload_contents( $sealed, $remote );
			$espejo->note( array( array( $remote, strlen( $sealed ), $step, $hash, $state['run'], $state['run'] ) ) );
			$structure = array( $hash, $state['run'], strlen( $sealed ) );
		}

		$t = array(
			'table'     => $table,
			'name'      => $name,
			'structure' => $structure,
			'columns'   => $columns,
			'binary'    => $binary,
			'pk'        => $pk,
			'col'       => $block_col,
			'step'      => $step,
			'stage'     => 'fingerprint',
			'cursor'    => null,
			'blocks'    => array(),
			'retire'    => array(),
			'todo'      => array(),
			'export'    => null,
			'rows'      => 0,
			// Rows the settings leave out (never in a conversion, which keeps every row).
			'out'       => empty( $state['tables_map'] ) ? self::rows_left_out( $table ) : array(),
		);
		// A table of logs, sessions or caches chosen in the settings: its structure only. Never in a
		// conversion (tables_map): the old backup is deleted after it, so it keeps every row.
		if ( empty( $state['tables_map'] ) && self::structure_only( $name ) ) {
			$t['col']   = null;
			$t['step']  = 0;
			$t['stage'] = 'empty';
		}
		return $t;
	}

	/**
	 * Bytes a table takes, as the database server counts them.
	 *
	 * @param wpdb   $db   Connection.
	 * @param string $real Table.
	 * @return int
	 */
	private static function bytes_of( $db, $real ) {
		return (int) $db->get_var( $db->prepare( 'SELECT DATA_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $real ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Size of a table.
	}

	/**
	 * Rows of a block of a table.
	 *
	 * @param int $n    Rows of the table.
	 * @param int $size Bytes of the table.
	 * @return int
	 */
	private static function rows_per_block( $n, $size ) {
		return $n && $size ? (int) max( 20, min( self::BLOQUE, ceil( self::BLOQUE_BYTES / ( $size / $n ) ) ) ) : self::BLOQUE;
	}

	/**
	 * Step for keys that are not evenly spread (the options, whose keys the transients use up): the
	 * smallest one that does not make too many blocks.
	 *
	 * @param wpdb   $db   Connection.
	 * @param string $real Table.
	 * @param string $col  Column of the blocks.
	 * @param int    $rows Rows of a block, the smallest step.
	 * @param int    $most The biggest one.
	 * @return int
	 */
	private static function spread( $db, $real, $col, $rows, $most ) {
		$q     = APG_Backup_Volcado::q( $col );
		$steps = array();
		$sql   = array();
		for ( $s = $rows; $s < $most && count( $steps ) < 24; $s *= 2 ) {
			$steps[] = $s;
			$sql[]   = "COUNT(DISTINCT FLOOR($q / $s))";
		}
		$found = $steps ? $db->get_row( 'SELECT ' . implode( ',', $sql ) . ' FROM ' . APG_Backup_Volcado::q( $real ), ARRAY_N ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Identifiers quoted, numbers.
		foreach ( (array) $found as $i => $blocks ) {
			if ( (int) $blocks <= self::BLOQUES_MAX ) {
				return $steps[ $i ];
			}
		}
		return $most;
	}

	/**
	 * The step of a table already split, or a smaller one when its blocks are far too big. Only
	 * when it is at least four times smaller, so a table is not split again in every backup.
	 *
	 * @param wpdb   $db   Connection.
	 * @param string $real Table.
	 * @param string $col  Column of the blocks.
	 * @param int    $step Step it has.
	 * @return int
	 */
	private static function smaller( $db, $real, $col, $step ) {
		$size = self::bytes_of( $db, $real );
		if ( $size <= 2 * self::BLOQUE_BYTES || $size > self::REPARTIR_HASTA ) {
			return $step;
		}
		$q   = APG_Backup_Volcado::q( $col );
		$now = $db->get_row( "SELECT COUNT(*), COUNT(DISTINCT FLOOR($q / $step)) FROM " . APG_Backup_Volcado::q( $real ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identifiers quoted, numbers.
		if ( ! $now || ! (int) $now[1] || $size / (int) $now[1] <= 2 * self::BLOQUE_BYTES ) {
			return $step;
		}
		$new = self::spread( $db, $real, $col, self::rows_per_block( (int) $now[0], $size ), $step );
		return $new <= $step / 4 ? $new : $step;
	}

	/**
	 * Works on a table until the deadline.
	 *
	 * @param array             $t        Work of the table, changed in place.
	 * @param array             $state    State.
	 * @param APG_Backup_Espejo $espejo   Mirror.
	 * @param float             $deadline Deadline.
	 * @return bool Whether the table is finished.
	 */
	private function work_table( array &$t, array &$state, APG_Backup_Espejo $espejo, $deadline ) {
		if ( 'empty' === $t['stage'] ) {
			return true;
		}

		while ( microtime( true ) < $deadline ) {
			if ( 'fingerprint' === $t['stage'] ) {
				if ( $this->fingerprint_window( $t ) ) {
					if ( ! empty( $t['gone'] ) ) {
						return true;
					}
					$this->compare( $t, $state, $espejo );
					$t['stage'] = 'retire';
				}
				continue;
			}

			// The versions of the changed blocks go to the history before anything replaces them,
			// a hundred at a time so that a table changed whole does not take a step.
			if ( 'retire' === $t['stage'] ) {
				if ( $t['retire'] ) {
					$part = array_splice( $t['retire'], 0, 100 );
					$map  = array();
					foreach ( $part as $entry ) {
						$map[ $entry[0] ] = $entry[1];
					}
					$espejo->retire( $map );
					continue;
				}
				$t['stage'] = 'export';
			}

			if ( null === $t['export'] ) {
				if ( ! $t['todo'] ) {
					return true;
				}
				$k           = (string) array_shift( $t['todo'] );
				$t['export'] = array(
					'k'      => $k,
					'offset' => 0,
					'part'   => 0,
					'base'   => APG_Backup_Storage::dir( 'temp' ) . $state['run'] . '-db-' . md5( $t['name'] . '|' . $k ),
					'bytes'  => 0,
					'sizes'  => array(),
					'sealed' => null,
					'last'   => false,
					'up'     => array(),
				);
			}
			$this->export_step( $t, $state, $espejo, $deadline );
		}
		return false;
	}

	/**
	 * Compares the fingerprints with the catalogue of the mirror: unchanged blocks keep their
	 * files (marked as found by this run), changed ones are exported, and the files they replace
	 * are noted for the history.
	 *
	 * @param array             $t      Work of the table, changed in place.
	 * @param array             $state  State.
	 * @param APG_Backup_Espejo $espejo Mirror.
	 * @return void
	 */
	private function compare( array &$t, array $state, APG_Backup_Espejo $espejo ) {
		$repo  = $espejo->repo();
		$first = array();
		foreach ( array_keys( $t['blocks'] ) as $k ) {
			$first[ (string) $k ] = $repo->db_path( $t['name'], (string) $k );
		}
		$known = $espejo->known( array_values( $first ) );

		// The other files of the blocks that have more than one.
		$more = array();
		foreach ( $first as $k => $remote ) {
			$parts = isset( $known[ $remote ] ) ? max( 1, $known[ $remote ][1] ) : 1;
			for ( $p = 1; $p < $parts; $p++ ) {
				$more[] = $repo->db_path( $t['name'], APG_Backup_Volcado::part_name( $k, $p ) );
			}
		}
		if ( $more ) {
			$known = array_merge( $known, $espejo->known( $more ) );
		}

		$seen = array();
		foreach ( $first as $k => $remote ) {
			$row   = isset( $known[ $remote ] ) ? $known[ $remote ] : null;
			$parts = $row ? max( 1, $row[1] ) : 1;
			$files = array();
			for ( $p = 0; $p < $parts; $p++ ) {
				$files[] = 0 === $p ? $remote : $repo->db_path( $t['name'], APG_Backup_Volcado::part_name( $k, $p ) );
			}
			$same = $row && $row[1] >= 1 && $row[2] === $t['blocks'][ $k ][0];
			foreach ( $files as $file ) {
				$same = $same && isset( $known[ $file ] ) && $known[ $file ][3] === $row[3];
			}
			if ( $same ) {
				$sizes = array();
				foreach ( $files as $file ) {
					$sizes[] = $known[ $file ][0];
				}
				$t['blocks'][ $k ][] = $row[3];
				$t['blocks'][ $k ][] = $sizes;
				foreach ( $files as $file ) {
					$seen[ $file ] = $row[3];
				}
				continue;
			}
			foreach ( $files as $file ) {
				if ( isset( $known[ $file ] ) ) {
					$t['retire'][] = array( $file, $known[ $file ][3] );
				}
			}
			$t['todo'][] = (string) $k;
		}
		$espejo->same( $seen );
	}

	/**
	 * Reads a page of the block being exported, and seals and uploads its files.
	 *
	 * @param array             $t        Work of the table, changed in place.
	 * @param array             $state    State.
	 * @param APG_Backup_Espejo $espejo   Mirror.
	 * @param float             $deadline Deadline.
	 * @return void
	 * @throws APG_Backup_Error When it cannot be read or written.
	 */
	private function export_step( array &$t, array &$state, APG_Backup_Espejo $espejo, $deadline ) {
		$e    = &$t['export'];
		$repo = $espejo->repo();

		// A file of the block sealed and waiting for its upload.
		if ( null !== $e['sealed'] ) {
			$name   = APG_Backup_Volcado::part_name( $e['k'], $e['part'] );
			$remote = $repo->db_path( $t['name'], $name );
			$size   = (int) @filesize( $e['sealed'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checked below.
			if ( ! is_file( $e['sealed'] ) ) {
				throw new APG_Backup_Error( 'work_lost', 'The working files of the backup are gone.' );
			}
			APG_Backup_Http::trace( 'table: ' . $t['table'] . ', block ' . $name . ': sending ' . size_format( $size ) );
			if ( $size <= self::DE_UNA_VEZ ) {
				$espejo->upload_contents( (string) file_get_contents( $e['sealed'] ), $remote ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Working file.
			} elseif ( ! $espejo->upload( $e['sealed'], $remote, $e['up'], $deadline ) ) {
				return;
			}
			wp_delete_file( $e['sealed'] );
			wp_delete_file( self::sql_file( $e ) );
			$e['sealed']  = null;
			$e['bytes']   = 0;
			$e['up']      = array();
			$e['sizes'][] = $size;
			$fp           = $t['blocks'][ $e['k'] ][0];
			// The first file says how many the block has, once it knows.
			$rows = array( array( $remote, $size, 0, $fp, $state['run'], $state['run'] ) );
			if ( $e['last'] ) {
				$rows[] = array( $repo->db_path( $t['name'], $e['k'] ), $e['sizes'][0], count( $e['sizes'] ), $fp, $state['run'], $state['run'] );
			}
			$espejo->note( $rows );
			++$e['part'];
			if ( $e['last'] ) {
				$t['blocks'][ $e['k'] ][] = $state['run'];
				$t['blocks'][ $e['k'] ][] = $e['sizes'];
				++$state['stats']['chunks_new'];
				$t['export'] = null;
			}
			return;
		}

		// The SQL file is cut back to what the state knows: a request that died after adding a page
		// and before saving its state would leave that page twice. The size is read fresh: PHP 7.4 kept
		// the size of an earlier step of the same request and took a grown file for a lost one.
		$file = self::sql_file( $e );
		clearstatcache( true, $file );
		$handle = fopen( $file, 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Working file.
		if ( ! $handle || ( $e['bytes'] > 0 && (int) filesize( $file ) < strlen( self::GUARDA ) + $e['bytes'] ) ) {
			throw new APG_Backup_Error( 'work_lost', 'The working files of the backup are gone.' );
		}
		ftruncate( $handle, 0 === $e['bytes'] ? 0 : strlen( self::GUARDA ) + $e['bytes'] );
		if ( 0 === $e['bytes'] ) {
			fwrite( $handle, self::GUARDA ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Working file.
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Working file.

		APG_Backup_Http::trace( 'table: ' . $t['table'] . ', block ' . APG_Backup_Volcado::part_name( $e['k'], $e['part'] ) . ': reading' );
		$rows = $this->read_rows( $t, $e );
		if ( $rows ) {
			$sql = APG_Backup_Volcado::inserts( $t['name'], $t['columns'], $t['binary'], $rows );
			if ( strlen( $sql ) !== (int) file_put_contents( $file, $sql, FILE_APPEND ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Working file.
				throw new APG_Backup_Error( 'disk_full', 'The working files of the backup cannot be written whole (disk full or over quota).' );
			}
			$e['bytes'] += strlen( $sql );
		}
		$e['last'] = count( $rows ) < self::PAGINA;
		if ( ! $e['last'] && $e['bytes'] < self::PARTE ) {
			return;
		}

		// A file of the block is complete: sealed, and uploaded in the next steps.
		$name = APG_Backup_Volcado::part_name( $e['k'], $e['part'] );
		APG_Backup_Http::trace( 'table: ' . $t['table'] . ', block ' . $name . ': packing ' . size_format( $e['bytes'] ) );
		$sql = file_get_contents( $file, false, null, strlen( self::GUARDA ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Working file.
		if ( false === $sql ) {
			throw new APG_Backup_Error( 'work_lost', 'The working files of the backup are gone.' );
		}
		$sealed = $repo->seal_db( APG_Backup_Volcado::header( $t['name'], $name ) . $sql, $t['name'], $name );
		unset( $sql );
		$e['sealed'] = $e['base'] . '-' . $e['part'] . '.sealed';
		if ( strlen( $sealed ) !== (int) file_put_contents( $e['sealed'], $sealed ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Working file.
			throw new APG_Backup_Error( 'disk_full', 'The working files of the backup cannot be written whole (disk full or over quota).' );
		}
	}

	/**
	 * Local SQL file of the file of the block being written.
	 *
	 * @param array $e Export.
	 * @return string
	 */
	private static function sql_file( array $e ) {
		return $e['base'] . '-' . (int) $e['part'] . '.sql.php';
	}

	/**
	 * Fingerprints the next window of blocks.
	 *
	 * @param array $t Work of the table.
	 * @return bool Whether every block is fingerprinted.
	 */
	private function fingerprint_window( array &$t ) {
		$db = APG_Backup_Fuentes::conn( $t['table'] );

		$table = APG_Backup_Volcado::q( APG_Backup_Fuentes::real_table( $t['table'] ) );
		$hash  = self::row_hash( $t['columns'] );
		$out   = self::rows_where( $t['table'], isset( $t['out'] ) ? $t['out'] : array() );

		if ( ! $t['col'] ) {
			$where    = '' === $out ? '' : " WHERE $out";
			$suppress = $db->suppress_errors( true );
			$row      = $db->get_row( "SELECT COUNT(*) n, BIT_XOR($hash) x, SUM($hash) s, CONNECTION_ID() fresh FROM $table$where", ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identifiers quoted.
			$db->suppress_errors( $suppress );
			if ( null === $row ) {
				self::must_be_gone( $t['table'] );
				$t['gone'] = true;
				return true;
			}
			// The fingerprint is count, XOR and sum: never CONNECTION_ID(), which is only there so
			// the read is not memoised, and changes with every connection.
			$t['blocks']['all'] = array( self::print_of( $row[0], $row[1], $row[2] ), (int) $row[0] );
			$t['rows']          = (int) $row[0];
			return true;
		}

		$col  = APG_Backup_Volcado::q( $t['col'] );
		$step = (int) $t['step'];
		$from = null === $t['cursor'] ? null : (int) $t['cursor'];

		$where = null === $from ? '' : $db->prepare( " WHERE $col >= %d", $from * $step ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identifier quoted.
		// The condition of the rows left out goes after prepare(): its LIKE patterns carry %.
		if ( '' !== $out ) {
			$where .= ( '' === $where ? ' WHERE ' : ' AND ' ) . $out;
		}
		// By position: GROUP BY k is the column k of a table that has one, not the block, and then
		// most of its rows were left out of the backup.
		$suppress = $db->suppress_errors( true );
		$rows     = $db->get_results( "SELECT FLOOR($col / $step) k, COUNT(*) n, BIT_XOR($hash) x, SUM($hash) s, CONNECTION_ID() fresh FROM $table$where GROUP BY 1 ORDER BY 1 LIMIT " . self::VENTANA, ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Identifiers quoted, numbers.
		$db->suppress_errors( $suppress );
		if ( null === $rows || $db->last_error ) {
			self::must_be_gone( $t['table'] );
			$t['gone'] = true;
			return true;
		}

		foreach ( $rows as $row ) {
			$k                 = (string) $row[0];
			$t['blocks'][ $k ] = array( self::print_of( $row[1], $row[2], $row[3] ), (int) $row[1] );
			$t['rows']        += (int) $row[1];
			$t['cursor']       = (int) $row[0] + 1;
		}
		return count( $rows ) < self::VENTANA;
	}

	/**
	 * Reads the next page of rows of the block being exported.
	 *
	 * @param array $t Work of the table.
	 * @param array $e Export, changed in place.
	 * @return array Rows, as lists of values.
	 */
	private function read_rows( array $t, array &$e ) {
		$db = APG_Backup_Fuentes::conn( $t['table'] );

		$table = APG_Backup_Volcado::q( APG_Backup_Fuentes::real_table( $t['table'] ) );
		$order = $t['pk'] ? ' ORDER BY ' . implode( ',', array_map( array( 'APG_Backup_Volcado', 'q' ), $t['pk'] ) ) : '';

		if ( $t['col'] ) {
			$col   = APG_Backup_Volcado::q( $t['col'] );
			$lo    = (int) $e['k'] * (int) $t['step'];
			$hi    = $lo + (int) $t['step'];
			$where = $db->prepare( " WHERE $col >= %d AND $col < %d", $lo, $hi ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identifier quoted.
		} else {
			$where = '';
		}
		$out = self::rows_where( $t['table'], isset( $t['out'] ) ? $t['out'] : array() );
		if ( '' !== $out ) {
			$where .= ( '' === $where ? ' WHERE ' : ' AND ' ) . $out;
		}

		// CONNECTION_ID() keeps database drop-ins that memoise reads (WPOptimizing among them)
		// from keeping every page of every table in memory: these reads are never repeated.
		$rows = $db->get_results( "SELECT *, CONNECTION_ID() AS apg_fresh FROM $table$where$order LIMIT " . (int) $e['offset'] . ',' . self::PAGINA, ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Identifiers quoted, numbers.
		// A failed query is not "no more rows": the block would be saved short.
		if ( null === $rows || '' !== (string) $db->last_error ) {
			throw self::unread( $db, 'Rows of ' . $t['table'] . ' cannot be read: ' . $db->last_error );
		}
		foreach ( $rows as $i => $row ) {
			array_pop( $rows[ $i ] ); // The column of CONNECTION_ID().
		}
		$e['offset'] += count( $rows );
		return $rows;
	}

	/**
	 * Adds the table to the manifest of the run:
	 *
	 *     { table, scope, columns, pk, col, step, rows,
	 *       structure: [ sha1 of the CREATE TABLE, run that uploaded it, size ],
	 *       blocks: [ [ k, fingerprint, rows, run that uploaded it, [ size of each file ] ] ] }
	 *
	 * @param array $t     Work of the table.
	 * @param array $state State.
	 * @return void
	 * @throws APG_Backup_Error When the disk is full.
	 */
	private function end_table( array $t, array &$state ) {
		$blocks = array();
		foreach ( $t['blocks'] as $k => $block ) {
			$blocks[] = array( (string) $k, $block[0], $block[1], $block[2], $block[3] );
		}
		$line = array(
			'table'     => $t['name'],
			'scope'     => APG_Backup_Fuentes::scope( 'table:' . $t['name'] ),
			'columns'   => $t['columns'],
			'pk'        => $t['pk'],
			'col'       => $t['col'],
			'step'      => $t['step'],
			'rows'      => $t['rows'],
			'structure' => $t['structure'],
			'blocks'    => $blocks,
			// Each table says whether it is encrypted: the ones carried from an older backup may not
			// be as the new ones are.
			'crypt'     => ! empty( $state['crypt'] ),
		);
		if ( ! empty( $t['out'] ) ) {
			$line['out'] = $t['out'];
		}
		$text = wp_json_encode( $line ) . "\n";
		if ( strlen( $text ) !== (int) file_put_contents( $state['work']['tables'], $text, FILE_APPEND ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Working file.
			throw new APG_Backup_Error( 'disk_full', 'The list of the backup cannot be written whole (disk full or over quota).' );
		}
	}

	/**
	 * Name a table is kept under: its own, or for a conversion the one it had in the old backup.
	 *
	 * @param array  $state State.
	 * @param string $table Table read.
	 * @return string
	 */
	private static function name_of( array $state, $table ) {
		return isset( $state['tables_map'][ $table ] ) ? (string) $state['tables_map'][ $table ] : $table;
	}

	/**
	 * The CREATE TABLE of a table read under another name, with the name it is kept under.
	 *
	 * @param string $create CREATE TABLE.
	 * @param string $table  Name read.
	 * @param string $name   Name kept.
	 * @return string
	 */
	public static function create_of( $create, $table, $name ) {
		if ( $table === $name ) {
			return $create;
		}
		$from = '`' . str_replace( '`', '``', $table ) . '`';
		$pos  = strpos( $create, $from );
		return false === $pos ? $create : substr_replace( $create, '`' . str_replace( '`', '``', $name ) . '`', $pos, strlen( $from ) );
	}

	/**
	 * SQL of the CRC32 of a row: every column, with NULL told apart from an empty value.
	 *
	 * @param array $columns Columns.
	 * @return string
	 */
	public static function row_hash( array $columns ) {
		$parts = array();
		foreach ( $columns as $col ) {
			$q       = APG_Backup_Volcado::q( $col );
			$parts[] = "IFNULL($q,'\\0N')";
		}
		return "CRC32(CONCAT_WS('\\0|', " . implode( ',', $parts ) . '))';
	}

	/**
	 * Fingerprints of every block of a table as it is now, in one query (to compare a table with
	 * a backup before restoring it).
	 *
	 * @param string      $table   Table.
	 * @param array       $columns Columns, in the order of the backup.
	 * @param string|null $col     Column of the blocks, or null for one block.
	 * @param int         $step    Step of the blocks.
	 * @param array       $out     Kinds of rows the backup left out.
	 * @return array|null Block => fingerprint, or null when the table does not exist.
	 */
	public static function fingerprints( $table, array $columns, $col, $step, array $out = array() ) {
		$db = APG_Backup_Fuentes::conn( $table );

		$q        = APG_Backup_Volcado::q( APG_Backup_Fuentes::real_table( $table ) );
		$hash     = self::row_hash( $columns );
		$where    = self::rows_where( $table, $out );
		$where    = '' === $where ? '' : " WHERE $where";
		$suppress = $db->suppress_errors( true );
		if ( $col ) {
			$c    = APG_Backup_Volcado::q( $col );
			$step = max( 1, (int) $step );
			$rows = $db->get_results( "SELECT FLOOR($c / $step) k, COUNT(*) n, BIT_XOR($hash) x, SUM($hash) s, CONNECTION_ID() fresh FROM $q$where GROUP BY 1", ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identifiers quoted, numbers, fixed conditions.
		} else {
			$rows = $db->get_results( "SELECT 'all' k, COUNT(*) n, BIT_XOR($hash) x, SUM($hash) s, CONNECTION_ID() fresh FROM $q$where", ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identifiers quoted, fixed conditions.
		}
		$error = $db->last_error;
		$db->suppress_errors( $suppress );
		if ( $error ) {
			return null;
		}
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row[0] ] = self::print_of( $row[1], $row[2], $row[3] );
		}
		return $out;
	}

	/**
	 * Fingerprint of a block, the same in the backup and in the comparison of a restore.
	 *
	 * @param mixed $count Rows.
	 * @param mixed $xor   BIT_XOR of the hashes.
	 * @param mixed $sum   SUM of the hashes (NULL for no rows).
	 * @return string
	 */
	public static function print_of( $count, $xor, $sum ) {
		return (int) $count . ':' . (string) $xor . ':' . (string) $sum;
	}
}
