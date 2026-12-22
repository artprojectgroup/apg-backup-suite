<?php
/**
 * Replacing addresses and folders in the database, serialized data included.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * Plain PHP, as the rest of the engine: the migrations of the plugin use it inside WordPress
 * (the migration of the full version), and the restorer for an empty hosting uses it where WordPress is not
 * running yet.
 */
final class APG_Backup_Sustitucion {

	/**
	 * Rows read per query when a whole table is changed.
	 */
	const PAGINA = 200;

	/**
	 * What to replace, from old to new: each address with and without its scheme (an old https
	 * address and its http twin both go), each folder with its slash ("/home/a/web" must not
	 * touch "/home/a/web2"), each domain of a site of a network, and all of it also in its JSON
	 * form (https:\/\/…). Longest first: a folder never goes before the folder that holds it.
	 *
	 * @param array  $urls    Old address => new address.
	 * @param array  $folders Old folder => new folder.
	 * @param array  $hosts   Old domain => new domain (sites of a network on subdomains).
	 * @param string $scheme  Scheme of the new domains.
	 * @return array From => to.
	 */
	public static function pairs( array $urls, array $folders = array(), array $hosts = array(), $scheme = 'https://' ) {
		$pairs = array();
		foreach ( $urls as $old => $new ) {
			$old = rtrim( (string) $old, '/\\' );
			$new = rtrim( (string) $new, '/\\' );
			if ( '' === $old || $old === $new ) {
				continue;
			}
			$bare_old                      = preg_replace( '#^https?:#', '', $old );
			$bare_new                      = preg_replace( '#^https?:#', '', $new );
			$pairs[ 'https:' . $bare_old ] = $new;
			$pairs[ 'http:' . $bare_old ]  = $new;
			if ( $bare_old !== $bare_new ) {
				$pairs[ $bare_old ] = $bare_new;
			}
		}
		foreach ( $hosts as $domain => $to ) {
			$pairs[ 'https://' . $domain ] = $scheme . $to;
			$pairs[ 'http://' . $domain ]  = $scheme . $to;
			$pairs[ '//' . $domain ]       = '//' . $to;
		}
		foreach ( $folders as $old => $new ) {
			$old = rtrim( (string) $old, '/\\' );
			$new = rtrim( (string) $new, '/\\' );
			if ( '' !== $old && $old !== $new ) {
				$pairs[ $old . '/' ] = $new . '/';
			}
		}
		foreach ( $pairs as $from => $to ) {
			$json_from = str_replace( '/', '\\/', $from );
			if ( $json_from !== $from ) {
				$pairs[ $json_from ] = str_replace( '/', '\\/', $to );
			}
		}
		uksort(
			$pairs,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		return $pairs;
	}

	/**
	 * Replaces in a value, serialized or not.
	 *
	 * @param string $value Value.
	 * @param array  $pairs From => to.
	 * @return string
	 */
	public static function replace( $value, array $pairs ) {
		$value = (string) $value;
		$hit   = false;
		foreach ( $pairs as $from => $to ) {
			if ( false !== strpos( $value, (string) $from ) ) {
				$hit = true;
				break;
			}
		}
		if ( ! $hit ) {
			return $value;
		}
		// An object with its own serialization (C:…): its inside cannot be rewritten safely, and
		// is_serialized() of WordPress does not see it. It stays as it was.
		if ( preg_match( '/^C:\d+:"/', $value ) ) {
			return $value;
		}
		if ( self::is_serialized( $value ) ) {
			$new = self::serialized( $value, $pairs );
			// Never leave serialized data broken: the original wins.
			if ( null !== $new && false !== @unserialize( $new, array( 'allowed_classes' => false ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Only checks that it is valid; no class is created.
				return $new;
			}
			return $value;
		}
		return self::plain( $value, $pairs );
	}

	/**
	 * Whether a value is serialized data, as is_serialized() of WordPress (strict) decides it.
	 *
	 * @param string $data Value.
	 * @return bool
	 */
	public static function is_serialized( $data ) {
		$data = trim( (string) $data );
		if ( 'N;' === $data ) {
			return true;
		}
		if ( strlen( $data ) < 4 || ':' !== $data[1] ) {
			return false;
		}
		$last = substr( $data, -1 );
		if ( ';' !== $last && '}' !== $last ) {
			return false;
		}
		switch ( $data[0] ) {
			case 's':
				return '"' === substr( $data, -2, 1 );
			case 'a':
			case 'O':
			case 'E':
				return (bool) preg_match( "/^{$data[0]}:[0-9]+:/s", $data );
			case 'b':
			case 'i':
			case 'd':
				return (bool) preg_match( "/^{$data[0]}:[0-9.E+-]+;$/", $data );
		}
		return false;
	}

	/**
	 * Replaces in a plain string, in one pass (a replaced part is never replaced again), and
	 * only whole addresses: "https://old.test" does not touch "https://old.test.evil.test" nor
	 * "https://old.testing", and "https://old.test/wp" does not touch "https://old.test/wp2".
	 * Folders end with a slash, which is their limit already.
	 *
	 * @param string $value Value.
	 * @param array  $pairs From => to, longest first.
	 * @return string
	 */
	private static function plain( $value, array $pairs ) {
		static $cache = array();
		$key          = md5( serialize( $pairs ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Key of a cache.
		if ( ! isset( $cache[ $key ] ) ) {
			$alts = array();
			foreach ( array_keys( $pairs ) as $from ) {
				$from   = (string) $from;
				$alts[] = preg_quote( $from, '#' ) . ( '/' === substr( $from, -1 ) ? '' : '(?![A-Za-z0-9._\-])' );
			}
			$cache[ $key ] = '#' . implode( '|', $alts ) . '#';
		}
		$out = preg_replace_callback(
			$cache[ $key ],
			function ( $m ) use ( $pairs ) {
				return isset( $pairs[ $m[0] ] ) ? $pairs[ $m[0] ] : $m[0];
			},
			$value
		);
		return null === $out ? $value : $out;
	}

	/**
	 * Rewrites the strings of serialized data with their new lengths. It walks the data token by
	 * token, reading every string by its length, so a quote or a semicolon inside a string never
	 * confuses it. Strings that are serialized data themselves are rewritten the same way.
	 *
	 * @param string $data  Serialized data.
	 * @param array  $pairs From => to.
	 * @return string|null Null when the data cannot be read.
	 */
	private static function serialized( $data, array $pairs ) {
		$out = '';
		$len = strlen( $data );
		$pos = 0;
		while ( $pos < $len ) {
			if ( 's' === $data[ $pos ] && ':' === substr( $data, $pos + 1, 1 ) && preg_match( '/\Gs:(\d+):"/', $data, $m, 0, $pos ) ) {
				$n     = (int) $m[1];
				$start = $pos + strlen( $m[0] );
				if ( $start + $n + 2 > $len || '";' !== substr( $data, $start + $n, 2 ) ) {
					return null;
				}
				$string = self::replace( substr( $data, $start, $n ), $pairs );
				$out   .= 's:' . strlen( $string ) . ':"' . $string . '";';
				$pos    = $start + $n + 2;
				continue;
			}
			$out .= $data[ $pos ];
			++$pos;
		}
		return $out;
	}

	/**
	 * Changes the rows of a table until the deadline, by its primary key (a table without one is
	 * left as it is). Only text columns, and only the rows that hold one of the old values.
	 *
	 * @param mysqli $db       Connection.
	 * @param string $table    Table.
	 * @param array  $pairs    From => to.
	 * @param array  $cursor   Where it goes on (the key of the last row read), changed in place;
	 *                         'done' when the table is finished.
	 * @param float  $deadline Deadline.
	 * @return int Rows changed.
	 * @throws APG_Backup_Error When the database refuses a query.
	 */
	public static function table( $db, $table, array $pairs, array &$cursor, $deadline ) {
		$q       = APG_Backup_Volcado::q( $table );
		$keys    = array();
		$columns = array();
		$res     = $db->query( 'SHOW COLUMNS FROM ' . $q );
		if ( ! $res ) {
			throw new APG_Backup_Error( 'db_read', 'A table cannot be read: ' . $table . ' (' . $db->error . ')' );
		}
		while ( $c = $res->fetch_assoc() ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Reading rows.
			if ( 'PRI' === $c['Key'] ) {
				$keys[] = $c['Field'];
			}
			if ( preg_match( '/char|text|blob|json|enum|set/i', (string) $c['Type'] ) ) {
				$columns[] = $c['Field'];
			}
		}
		$columns = array_values( array_diff( $columns, $keys ) );
		if ( ! $keys || ! $columns || ! $pairs ) {
			$cursor['done'] = true;
			return 0;
		}

		$like = array();
		foreach ( $columns as $col ) {
			foreach ( array_keys( $pairs ) as $from ) {
				$like[] = APG_Backup_Volcado::q( $col ) . " LIKE '%" . $db->real_escape_string( addcslashes( (string) $from, '%_\\' ) ) . "%'";
			}
		}
		$key_list = implode( ', ', array_map( array( 'APG_Backup_Volcado', 'q' ), $keys ) );
		$changed  = 0;
		while ( microtime( true ) < $deadline ) {
			$after = '';
			if ( isset( $cursor['last'] ) ) {
				$values = array();
				foreach ( (array) $cursor['last'] as $v ) {
					$values[] = "'" . $db->real_escape_string( (string) $v ) . "'";
				}
				$after = '(' . $key_list . ') > (' . implode( ', ', $values ) . ') AND ';
			}
			$sql  = 'SELECT ' . $key_list . ', ' . implode( ', ', array_map( array( 'APG_Backup_Volcado', 'q' ), $columns ) ) . ' FROM ' . $q
				. ' WHERE ' . $after . '(' . implode( ' OR ', $like ) . ') ORDER BY ' . $key_list . ' LIMIT ' . self::PAGINA;
			$rows = $db->query( $sql );
			if ( ! $rows ) {
				throw new APG_Backup_Error( 'db_read', 'A table cannot be read: ' . $table . ' (' . $db->error . ')' );
			}
			$n = 0;
			while ( $row = $rows->fetch_assoc() ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Reading rows.
				++$n;
				$set = array();
				foreach ( $columns as $col ) {
					if ( null === $row[ $col ] ) {
						continue;
					}
					$new = self::replace( $row[ $col ], $pairs );
					if ( $new !== $row[ $col ] ) {
						$set[] = APG_Backup_Volcado::q( $col ) . " = '" . $db->real_escape_string( $new ) . "'";
					}
				}
				$last  = array();
				$where = array();
				foreach ( $keys as $k ) {
					$last[]  = $row[ $k ];
					$where[] = APG_Backup_Volcado::q( $k ) . " = '" . $db->real_escape_string( (string) $row[ $k ] ) . "'";
				}
				$cursor['last'] = $last;
				if ( $set ) {
					if ( ! $db->query( 'UPDATE ' . $q . ' SET ' . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $where ) . ' LIMIT 1' ) ) {
						throw new APG_Backup_Error( 'db_write', 'A row cannot be changed: ' . $table . ' (' . $db->error . ')' );
					}
					++$changed;
				}
			}
			if ( $n < self::PAGINA ) {
				$cursor['done'] = true;
				break;
			}
		}
		return $changed;
	}
}
