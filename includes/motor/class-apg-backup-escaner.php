<?php
/**
 * Scanner of the files to back up.
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

/**
 * Walks the folders to back up and writes one line per file to a list:
 *
 *     path <TAB> size <TAB> mtime <TAB> permissions
 *
 * The path starts with the name of its root ("content/plugins/akismet/akismet.php",
 * "abspath/wp-config.php"), never with the absolute path of the server: a backup is restored on
 * another server, or the same one moved, and each root is put back where that server has it.
 *
 * The walk resumes across requests: the folders still to read are kept in the state, and each
 * folder is read in one go (a folder with a million files is the only thing that does not split).
 * Links are not followed, so a link to / or to another site never drags it in; the link itself is
 * listed, as a link.
 */
final class APG_Backup_Escaner {

	/**
	 * Pattern of the exclusions that stands for every file of REGENERABLES.
	 */
	const REGENERADOS = '@regenerated';

	/**
	 * Files made again by themselves when they are missing: the stylesheets and scripts of Avada,
	 * the ones WPOptimizing reduces (not its critical CSS, ccss-…, which is not written again
	 * until its caches are emptied), the data WPOptimizing downloads, and the error logs of PHP.
	 * Against the path from wp-content, or from the folder of WordPress.
	 */
	const REGENERABLES = array(
		'#^uploads/(?:sites/\d+/)?fusion-(?:scripts|styles)(?:/|$)#',
		'#^uploads/(?:sites/\d+/)?wpopt-assets/(?:site-\d+/)?(?!ccss-)[^/]+\.(?:css|js|json)$#',
		'#^wpoptimizing/(?:sites/\d+/)?(?:[^/]+-distrib\.csv|protected/(?:db|files)\.enc)$#',
		'#(?:^|/)error_log$#',
	);

	/**
	 * Roots: name => absolute folder, with a trailing slash.
	 *
	 * @var array
	 */
	private $roots;

	/**
	 * Paths that are never listed, whatever the exclusions keep with "!": the parts a
	 * destination does not receive.
	 *
	 * @var array
	 */
	private $never = array();

	/**
	 * Folders that exist and could not be read in this scan.
	 *
	 * @var array
	 */
	public $unreadable = array();

	/**
	 * Files bigger than this many bytes are left out of the walk (0: no limit). Not those asked
	 * for by name (a backup of some paths only).
	 *
	 * @var int
	 */
	public $max_size = 0;

	/**
	 * How many of the files left out by their size are noted in the state.
	 */
	const GRANDES = 100;

	/**
	 * Patterns excluded: paths relative to a root, or names (see excluded()).
	 *
	 * @var array
	 */
	private $exclude;

	/**
	 * Builds the scanner.
	 *
	 * @param array $roots   Name => absolute folder.
	 * @param array $exclude Patterns: "content/cache" (a path from a root), "cache" (any file or
	 *                       folder with that name), "*.log" (a wildcard on the name), or
	 *                       "content/uploads/*.zip" (a wildcard on the path). A pattern that
	 *                       starts with "!" keeps what it matches, whatever else excludes it.
	 */
	public function __construct( array $roots, array $exclude = array(), array $never = array() ) {
		$this->never = array_values( array_filter( array_map( 'trim', $never ), 'strlen' ) );
		$this->roots = array();
		foreach ( $roots as $name => $dir ) {
			$this->roots[ $name ] = rtrim( str_replace( '\\', '/', $dir ), '/' ) . '/';
		}
		$this->exclude = array_values( array_filter( array_map( 'trim', $exclude ), 'strlen' ) );
	}

	/**
	 * State of a new walk.
	 *
	 * @param string $list File where the list is written.
	 * @param array  $only Only these paths (folders or files), instead of every root.
	 * @return array
	 */
	public function start( $list, array $only = array() ) {
		file_put_contents( $list, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Working file; runs without WordPress too.
		$state = array(
			'list'  => $list,
			'stack' => $only ? array() : array_keys( $this->roots ),
			'files' => 0,
			'bytes' => 0,
			'skip'  => 0,
		);
		foreach ( $only as $path ) {
			$abs = $this->absolute( $path );
			if ( null === $abs ) {
				continue;
			}
			if ( is_dir( $abs ) ) {
				$state['stack'][] = $path;
			} elseif ( is_file( $abs ) ) {
				$stat = stat( $abs );
				file_put_contents( $list, $this->line( $path, (int) $stat['size'], (int) $stat['mtime'], decoct( $stat['mode'] & 0777 ) ), FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Working file.
				++$state['files'];
				$state['bytes'] += (int) $stat['size'];
			}
		}
		return $state;
	}

	/**
	 * Walks until the deadline or the end.
	 *
	 * @param array $state    State, changed in place.
	 * @param float $deadline microtime( true ) at which to return.
	 * @return bool Whether the walk is finished.
	 * @throws APG_Backup_Error When the list cannot be written.
	 */
	public function run( array &$state, $deadline ) {
		while ( $state['stack'] && microtime( true ) < $deadline ) {
			$rel   = array_pop( $state['stack'] );
			$lines = '';
			$dirs  = array();

			foreach ( $this->read_dir( $rel ) as $item ) {
				list( $path, $abs ) = $item;
				if ( $this->excluded( $path ) ) {
					++$state['skip'];
					continue;
				}
				if ( is_link( $abs ) ) {
					$lines .= $this->line( $path, 0, (int) @lstat( $abs )['mtime'], 'l' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A link that vanished is skipped.
					continue;
				}
				if ( is_dir( $abs ) ) {
					$dirs[] = $path;
					continue;
				}
				if ( ! is_file( $abs ) || ! is_readable( $abs ) ) {
					++$state['skip'];
					continue;
				}
				$stat = @stat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A file that vanished is skipped.
				if ( ! $stat ) {
					continue;
				}
				if ( $this->max_size > 0 && (int) $stat['size'] > $this->max_size ) {
					// Left out by its size, never in silence: the backup lists them.
					$state['big_count'] = ( isset( $state['big_count'] ) ? (int) $state['big_count'] : 0 ) + 1;
					if ( ! isset( $state['big'] ) || count( $state['big'] ) < self::GRANDES ) {
						$state['big'][] = array( $path, (int) $stat['size'] );
					}
					continue;
				}
				$lines .= $this->line( $path, (int) $stat['size'], (int) $stat['mtime'], decoct( $stat['mode'] & 0777 ) );
				++$state['files'];
				$state['bytes'] += (int) $stat['size'];
			}

			// Folders are listed too, so empty ones and their permissions come back.
			$lines .= $this->line( $rel, 0, 0, 'd' );

			if ( '' !== $lines && false === file_put_contents( $state['list'], $lines, FILE_APPEND ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Working file.
				throw new APG_Backup_Error( 'disk_write', 'The list of files cannot be written.', true );
			}

			// Reverse order on the stack: folders come out in alphabetical order.
			rsort( $dirs );
			foreach ( $dirs as $dir ) {
				$state['stack'][] = $dir;
			}
		}

		return ! $state['stack'];
	}

	/**
	 * Items of a folder, sorted.
	 *
	 * @param string $rel Path from a root ("content/plugins").
	 * @return array List of array( path from the root, absolute path ).
	 */
	private function read_dir( $rel ) {
		$abs = $this->absolute( $rel );
		if ( null === $abs ) {
			return array();
		}
		$names = @scandir( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Noted below.
		if ( false === $names ) {
			// Skipped, but never in silence: the backup reports it as a warning.
			if ( is_dir( $abs ) ) {
				$this->unreadable[] = $rel;
			}
			return array();
		}
		$items = array();
		foreach ( $names as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$items[] = array( $rel . '/' . $name, rtrim( $abs, '/' ) . '/' . $name );
		}
		return $items;
	}

	/**
	 * Absolute path of a path from a root.
	 *
	 * @param string $rel Path from a root.
	 * @return string|null
	 */
	public function absolute( $rel ) {
		$parts = explode( '/', $rel, 2 );
		if ( ! isset( $this->roots[ $parts[0] ] ) ) {
			return null;
		}
		return $this->roots[ $parts[0] ] . ( isset( $parts[1] ) ? $parts[1] : '' );
	}

	/**
	 * Absolute path of a path of a backup, for a restore: see resolve().
	 *
	 * @param string $rel Path from a root.
	 * @return string|null
	 */
	public function safe( $rel ) {
		return self::resolve( $this->roots, $rel );
	}

	/**
	 * Absolute path of a path from a root, only when it stays inside the roots. The paths come
	 * from a manifest on the destination, which is not trusted for this: "..", absolute paths,
	 * backslashes and null bytes are refused, and the deepest folder that exists must really be
	 * inside a root (a link to the outside does not count).
	 *
	 * @param array  $roots Name => absolute folder.
	 * @param string $rel   Path from a root.
	 * @return string|null
	 */
	public static function resolve( array $roots, $rel ) {
		$rel = (string) $rel;
		if ( '' === $rel || false !== strpbrk( $rel, "\\\0" ) || preg_match( '#(^|/)\.{1,2}(/|$)|//#', $rel ) ) {
			return null;
		}
		$parts = explode( '/', $rel, 2 );
		if ( ! isset( $roots[ $parts[0] ] ) ) {
			return null;
		}
		$root = rtrim( $roots[ $parts[0] ], '/' ) . '/';
		$abs  = isset( $parts[1] ) && '' !== $parts[1] ? $root . rtrim( $parts[1], '/' ) : rtrim( $root, '/' );

		// The path itself is never a link: writing, reading or emptying it would act on whatever
		// it points to.
		if ( is_link( $abs ) ) {
			return null;
		}
		// The deepest folder above it that exists, resolved, must be inside one of the roots.
		$dir = dirname( $abs );
		while ( ! is_dir( $dir ) && strlen( $dir ) > strlen( $root ) ) {
			$dir = dirname( $dir );
		}
		$real = realpath( $dir );
		if ( false === $real ) {
			return $abs; // Nothing exists yet: nothing can lead outside.
		}
		foreach ( $roots as $base ) {
			$base_real = realpath( $base );
			if ( false !== $base_real && ( $real === $base_real || 0 === strpos( $real . '/', rtrim( $base_real, '/' ) . '/' ) ) ) {
				return $abs;
			}
		}
		return null;
	}

	/**
	 * The regular expression of a line written between ~ (~\.zip$~, ~^cache-~i), or null when the
	 * line is not one or the expression is not valid. A wrong one is left out, never an error.
	 *
	 * @param string $line Line of a list.
	 * @return string|null
	 */
	public static function regex( $line ) {
		static $seen = array();
		$line        = (string) $line;
		if ( ! array_key_exists( $line, $seen ) ) {
			$seen[ $line ] = null;
			if ( preg_match( '/^~(.+)~(i?)$/s', $line, $m ) ) {
				$re            = '~' . $m[1] . '~' . $m[2];
				$seen[ $line ] = false === @preg_match( $re, '' ) ? null : $re; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checking an expression written by the user.
			}
		}
		return $seen[ $line ];
	}

	/**
	 * Whether a path is excluded.
	 *
	 * @param string $path Path from a root.
	 * @return bool
	 */
	public function excluded( $path ) {
		if ( $this->never && self::matches( $path, $this->never ) ) {
			return true;
		}
		$keep = array();
		$drop = array();
		foreach ( $this->exclude as $pattern ) {
			if ( '!' === $pattern[0] ) {
				$keep[] = substr( $pattern, 1 );
			} else {
				$drop[] = $pattern;
			}
		}
		return ! self::matches( $path, $keep ) && self::matches( $path, $drop );
	}

	/**
	 * Whether a file is one of those made again by themselves (REGENERABLES).
	 *
	 * @param string $path Path from a root (content/…, uploads/…) or on the destination (files/…).
	 * @return bool
	 */
	public static function regenerates( $path ) {
		$path = preg_replace( '#^(?:files/wp-content/|files/|content/|abspath/)#', '', (string) $path );
		foreach ( self::REGENERABLES as $re ) {
			if ( preg_match( $re, $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a path matches one of some patterns.
	 *
	 * @param string $path     Path from a root.
	 * @param array  $patterns Patterns.
	 * @return bool
	 */
	private static function matches( $path, array $patterns ) {
		$name = basename( $path );
		foreach ( $patterns as $pattern ) {
			if ( self::REGENERADOS === $pattern ) {
				if ( self::regenerates( $path ) ) {
					return true;
				}
				continue;
			}
			// A regular expression between ~: against the path without its root (uploads/2024/a.zip,
			// plugins/akismet/readme.txt) and against the name.
			if ( '~' === $pattern[0] ) {
				$re = self::regex( $pattern );
				if ( null !== $re && ( preg_match( $re, (string) substr( $path, (int) strpos( $path, '/' ) + 1 ) ) || preg_match( $re, $name ) ) ) {
					return true;
				}
				continue;
			}
			if ( false === strpos( $pattern, '/' ) ) {
				if ( $pattern === $name || fnmatch( $pattern, $name ) ) {
					return true;
				}
			} elseif ( $pattern === $path || 0 === strpos( $path, rtrim( $pattern, '/' ) . '/' ) || fnmatch( $pattern, $path, FNM_PATHNAME ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A line of the list.
	 *
	 * @param string $path  Path.
	 * @param int    $size  Bytes.
	 * @param int    $mtime Last change.
	 * @param string $perms Permissions in octal, "d" for a folder, "l" for a link.
	 * @return string
	 */
	private function line( $path, $size, $mtime, $perms ) {
		// A name with a tab or a line break would break the list: it is skipped.
		if ( false !== strpbrk( $path, "\t\n\r" ) ) {
			return '';
		}
		return $path . "\t" . $size . "\t" . $mtime . "\t" . $perms . "\n";
	}
}
