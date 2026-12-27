<?php
/**
 * The SQL of the database in a backup.
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * How the tables are written on a destination (D-024), and read back: by the backup, the
 * restore, and the emergency restorer, which runs without WordPress.
 *
 * Every table is a folder of database/ with structure.sql.gz (DROP and CREATE TABLE) and one
 * file per block of rows, <k>.sql.gz, more (<k>_1.sql.gz…) when the block is big. A file of rows
 * is a comment, SET NAMES, and INSERT statements with one row per line:
 *
 *     INSERT INTO `wp_options` (`option_id`,`option_name`,…) VALUES
 *     ('1','siteurl',…),
 *     ('2','home',…);
 *
 * Every value is NULL, a string with the escapes of MySQL (\\ \' \0 \n \r \Z, so a row never
 * spans lines), or 0x… for binary data and text that is not UTF-8. That is all a restore has to
 * read back: it reads the rows, never runs the SQL, so a migration can change them on the way.
 */
final class APG_Backup_Volcado {

	/**
	 * Bytes of one INSERT statement, at most (well under the max_allowed_packet of any server).
	 */
	const SENTENCIA = 1048576;

	/**
	 * Name of a file of a block: the block, and the number of the file after the first.
	 *
	 * @param string $k Block.
	 * @param int    $p Number of the file, from 0.
	 * @return string
	 */
	public static function part_name( $k, $p ) {
		return $p ? $k . '_' . (int) $p : (string) $k;
	}

	/**
	 * First lines of every file of the database.
	 *
	 * @param string $table Table.
	 * @param string $piece structure, or the name of a file of a block.
	 * @return string
	 */
	public static function header( $table, $piece ) {
		return '-- APG Backup Suite: ' . str_replace( array( "\n", "\r" ), ' ', $table ) . ', ' . $piece . "\n/*!40101 SET NAMES utf8mb4 */;\n";
	}

	/**
	 * Content of the file of the structure of a table.
	 *
	 * @param string $table  Table.
	 * @param string $create Its CREATE TABLE.
	 * @return string
	 */
	public static function structure( $table, $create ) {
		return self::header( $table, 'structure' ) . 'DROP TABLE IF EXISTS ' . self::q( $table ) . ";\n" . rtrim( $create, "; \n" ) . ";\n";
	}

	/**
	 * The CREATE TABLE of the file of a structure.
	 *
	 * @param string $sql Content of the file.
	 * @return string
	 * @throws APG_Backup_Error When there is none.
	 */
	public static function create_of( $sql ) {
		$at = strpos( $sql, "\nCREATE TABLE " );
		if ( false === $at ) {
			throw new APG_Backup_Error( 'corrupt_table', 'The structure of a table of the backup has no CREATE TABLE.' );
		}
		return rtrim( substr( $sql, $at + 1 ), "; \n" );
	}

	/**
	 * INSERT statements of some rows, each under SENTENCIA bytes (one row may be more).
	 *
	 * @param string $table   Table.
	 * @param array  $columns Columns.
	 * @param array  $binary  Whether each column is binary.
	 * @param array  $rows    Rows, each the list of its values in the order of the columns.
	 * @return string
	 */
	public static function inserts( $table, array $columns, array $binary, array $rows ) {
		$head = 'INSERT INTO ' . self::q( $table ) . ' (' . implode( ',', array_map( array( __CLASS__, 'q' ), $columns ) ) . ") VALUES\n";
		$out  = '';
		$open = '';
		foreach ( $rows as $row ) {
			$values = array();
			foreach ( array_values( $row ) as $i => $value ) {
				$values[] = self::literal( $value, ! empty( $binary[ $i ] ) );
			}
			$tuple = '(' . implode( ',', $values ) . ')';
			if ( '' !== $open && strlen( $open ) + strlen( $tuple ) > self::SENTENCIA ) {
				$out .= $open . ";\n";
				$open = '';
			}
			$open .= ( '' === $open ? $head : ",\n" ) . $tuple;
		}
		return '' === $open ? $out : $out . $open . ";\n";
	}

	/**
	 * A value as SQL: NULL, a string, or hexadecimal for binary data (and text that is not
	 * UTF-8), which goes back byte by byte whatever the character set of the connection.
	 *
	 * @param mixed $value  Value.
	 * @param bool  $binary Whether the column is binary.
	 * @return string
	 */
	public static function literal( $value, $binary ) {
		if ( null === $value ) {
			return 'NULL';
		}
		$value = (string) $value;
		if ( '' === $value ) {
			return "''";
		}
		if ( $binary || ! preg_match( '//u', $value ) ) {
			return '0x' . bin2hex( $value );
		}
		return "'" . strtr(
			$value,
			array(
				'\\'   => '\\\\',
				"'"    => "\\'",
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"\x1a" => '\\Z',
			)
		) . "'";
	}

	/**
	 * The values of a row written by inserts(), as they are in the file. By hand: a regular
	 * expression stops at the limits of PHP with a value of several megabytes (the answers some
	 * plugins keep in their logs), and a sound table came out damaged.
	 *
	 * @param string $line Row, from its parenthesis.
	 * @return array Values. Those read so far when the row is not well formed.
	 */
	private static function tokens( $line ) {
		$out = array();
		$at  = 1;
		$len = strlen( $line );
		while ( $at < $len ) {
			$end = $at;
			if ( "'" === $line[ $at ] ) {
				++$end;
				while ( true ) {
					$end += strcspn( $line, "'\\", $end );
					if ( $end >= $len ) {
						return array(); // The text never ends.
					}
					if ( "'" === $line[ $end ] ) {
						break;
					}
					$end += 2; // A backslash and what it escapes.
				}
				++$end;
			} elseif ( 'NULL' === substr( $line, $at, 4 ) ) {
				$end += 4;
			} elseif ( '0x' === substr( $line, $at, 2 ) ) {
				$end += 2 + strspn( $line, '0123456789abcdef', $at + 2 );
			} else {
				return array();
			}
			$out[] = substr( $line, $at, $end - $at );
			if ( ')' === substr( $line, $end, 1 ) ) {
				return $out;
			}
			if ( ',' !== substr( $line, $end, 1 ) ) {
				return array();
			}
			$at = $end + 1;
		}
		return array();
	}

	/**
	 * The rows of a file of rows written by inserts().
	 *
	 * @param string $sql     Content of the file.
	 * @param int    $columns Number of columns.
	 * @return array Rows, each the list of its values.
	 * @throws APG_Backup_Error When a row does not have its columns.
	 */
	public static function rows( $sql, $columns ) {
		$out      = array();
		$unescape = array(
			'\\\\' => '\\',
			"\\'"  => "'",
			'\\0'  => "\0",
			'\\n'  => "\n",
			'\\r'  => "\r",
			'\\Z'  => "\x1a",
		);
		$pos      = 0;
		$len      = strlen( $sql );
		while ( $pos < $len ) {
			$end  = strpos( $sql, "\n", $pos );
			$end  = false === $end ? $len : $end;
			$line = substr( $sql, $pos, $end - $pos );
			$pos  = $end + 1;
			if ( '' === $line || '(' !== $line[0] ) {
				continue;
			}
			$tokens = self::tokens( $line );
			if ( count( $tokens ) !== (int) $columns ) {
				throw new APG_Backup_Error( 'corrupt_table', 'A row of the backup does not have the columns of its table.' );
			}
			$row = array();
			foreach ( $tokens as $token ) {
				if ( 'NULL' === $token ) {
					$row[] = null;
				} elseif ( "'" === $token[0] ) {
					$row[] = strtr( substr( $token, 1, -1 ), $unescape );
				} else {
					$row[] = (string) hex2bin( substr( $token, 2 ) );
				}
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Files of a table of a manifest, as rows of the catalogue of the mirror: in the date column,
	 * the step of the table (structure) and the number of files of a block (its first file).
	 *
	 * @param APG_Backup_Repositorio $repo  Repository.
	 * @param array                  $table Table of the manifest.
	 * @return array List of array( path on the destination, size, step or files, hash, run that uploaded it ).
	 */
	public static function pieces( APG_Backup_Repositorio $repo, array $table ) {
		$out = array();
		if ( empty( $table['table'] ) || ! isset( $table['structure'][2] ) ) {
			return $out;
		}
		$name  = (string) $table['table'];
		$s     = $table['structure'];
		$crypt = $repo->table_sealed( $table );
		$out[] = array( $repo->db_path( $name, 'structure', $crypt ), (int) $s[2], (int) $table['step'], (string) $s[0], (string) $s[1] );
		foreach ( isset( $table['blocks'] ) ? (array) $table['blocks'] : array() as $block ) {
			$sizes = isset( $block[4] ) ? array_values( (array) $block[4] ) : array();
			foreach ( $sizes as $p => $size ) {
				$out[] = array( $repo->db_path( $name, self::part_name( (string) $block[0], $p ), $crypt ), (int) $size, 0 === $p ? count( $sizes ) : 0, (string) $block[1], (string) $block[3] );
			}
		}
		return $out;
	}

	/**
	 * Files of a table to read back, structure first.
	 *
	 * @param APG_Backup_Repositorio $repo  Repository.
	 * @param array                  $table Table of the manifest.
	 * @return array List of array( path where it was put, run that put it, name of the piece, size ).
	 */
	public static function files_of( APG_Backup_Repositorio $repo, array $table ) {
		$out = array();
		foreach ( self::pieces( $repo, $table ) as $piece ) {
			$out[] = array( $piece[0], $piece[4], (string) preg_replace( '/\.sql\.gz(\.crypt)?$/', '', basename( $piece[0] ) ), $piece[1] );
		}
		return $out;
	}

	/**
	 * Reads a file of a table: where the journals say, open, as SQL.
	 *
	 * @param APG_Backup_Repositorio $repo  Repository.
	 * @param string                 $table Table, as the manifest names it.
	 * @param array                  $file  What files_of() gave for it.
	 * @param array                  $moves Moves (APG_Backup_Repositorio::load_moves()).
	 * @return string
	 * @throws APG_Backup_Error When it is not on the destination, or damaged.
	 */
	public static function read( APG_Backup_Repositorio $repo, $table, array $file, array $moves ) {
		$raw = $repo->read_version( $file[0], $file[1], $moves );
		if ( null === $raw ) {
			throw new APG_Backup_Error( 'object_missing', 'A file of the backup is not on the destination: ' . $file[0] );
		}
		return $repo->open_db( $raw, $table, $file[2], '.crypt' === substr( $file[0], -6 ) );
	}

	/**
	 * A name between backquotes.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function q( $name ) {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}
}
