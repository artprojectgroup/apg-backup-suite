<?php
/**
 * Repository: the backups of one installation on one destination.
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * How the backups are laid out on a destination (format 2, D-024): readable without the plugin.
 *
 *     config.json                      format, ID of the repository, key data when it is encrypted
 *     README.txt                       how to take something out by hand
 *     files/…                          the website as it was in the last backup, file by file
 *     database/<table>/structure.sql.gz      and database/<table>/<block>.sql.gz: the database,
 *                                      as SQL; with a passphrase, .sql.gz.crypt
 *     history/<run>/files/…            what that backup replaced or deleted, under the same path
 *     history/<run>/database/…
 *     journal/<run>-<n>.json.gz        what each backup moved to its history, and since when it was there
 *     snapshots/<run>.json.gz          one per backup: every file and table, and which version
 *
 * A version is a path and the run that uploaded it ("since"). While it is the last one it is under
 * files/ or database/; when the run T replaces or deletes it, it goes to history/T/ and the journal
 * of T says so. A journal is written before its moves: a request that dies in between leaves a
 * journal pointing to a move that never happened, and the reader falls back to files/.
 *
 * An entry of a journal with a third column is a version that was the same as another of its path,
 * which it names: only that one is kept (compact_moves() in APG_Backup_Compacta).
 */
final class APG_Backup_Repositorio {

	/**
	 * Version of the layout: 4 since the lists are compressed and a version can name another one
	 * that is the same, so that a version of the plugin that does not know it says so.
	 */
	const VERSION = 4;

	/**
	 * Version from which the encryption may have been switched on or off with backups already made.
	 */
	const VERSION_MIXED = 3;

	/**
	 * Oldest version of the layout it reads.
	 */
	const VERSION_BASE = 2;

	/**
	 * File of the configuration.
	 */
	const CONFIG = 'config.json';

	/**
	 * Folder of the local copies of the snapshots ('' for that of the plugin).
	 *
	 * @var string
	 */
	private $keep = '';

	/**
	 * Destination.
	 *
	 * @var APG_Backup_Destino
	 */
	private $destino;

	/**
	 * Cipher.
	 *
	 * @var APG_Backup_Cripto
	 */
	private $cripto;

	/**
	 * Configuration.
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Whether the database of the new backups is encrypted (the ones made keep how they are).
	 *
	 * @var bool
	 */
	private $seals;

	/**
	 * Whether every piece of the database has to be encrypted, as this website knows: one in
	 * clear was put there by somebody else.
	 *
	 * @var bool
	 */
	private $strict = false;

	/**
	 * Builds the repository.
	 *
	 * @param APG_Backup_Destino $destino Destination.
	 * @param APG_Backup_Cripto  $cripto  Cipher.
	 * @param array              $config  Configuration.
	 */
	private function __construct( APG_Backup_Destino $destino, APG_Backup_Cripto $cripto, array $config ) {
		$this->destino = $destino;
		$this->cripto  = $cripto;
		$this->config  = $config;
		$this->seals   = $cripto->encrypted();
	}

	/**
	 * Whether there is a repository on the destination.
	 *
	 * @param APG_Backup_Destino $destino Destination.
	 * @return bool
	 */
	public static function exists( APG_Backup_Destino $destino ) {
		return null !== $destino->get_contents( self::CONFIG );
	}

	/**
	 * Creates a repository on an empty destination.
	 *
	 * @param APG_Backup_Destino $destino    Destination.
	 * @param string|null        $passphrase Passphrase, or null for no encryption.
	 * @param array              $meta       What to note about the source (site, address…).
	 * @return APG_Backup_Repositorio
	 * @throws APG_Backup_Error When there is already one, or it cannot be written.
	 */
	public static function create( APG_Backup_Destino $destino, $passphrase = null, array $meta = array() ) {
		if ( self::exists( $destino ) ) {
			throw new APG_Backup_Error( 'repository_exists', 'There are already backups on this destination.' );
		}

		$config = array(
			'format'     => 'apg-backup-suite',
			'version'    => self::VERSION,
			'id'         => bin2hex( random_bytes( 16 ) ),
			'created'    => gmdate( 'c' ),
			'source'     => $meta,
			'encryption' => null,
		);
		$master = null;
		if ( null !== $passphrase && '' !== $passphrase ) {
			$keys                 = APG_Backup_Cripto::new_keys( $passphrase );
			$master               = $keys['master'];
			$config['encryption'] = $keys['config'];
		}

		$destino->put_contents( self::readme( null !== $master ), 'README.txt' );
		$destino->put_contents( json_encode( $config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), self::CONFIG ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Runs without WordPress too.

		return new self( $destino, new APG_Backup_Cripto( $master ), $config );
	}

	/**
	 * Opens the repository of a destination.
	 *
	 * @param APG_Backup_Destino $destino    Destination.
	 * @param string|null        $passphrase Passphrase, when it is encrypted.
	 * @param bool               $encrypted  Whether this website knows the repository is encrypted:
	 *                                       then a configuration in clear on the destination is
	 *                                       refused (somebody without the key replaced it).
	 * @param string|null        $raw        Its configuration read before (a job keeps it between
	 *                                       steps), or null to read it from the destination.
	 * @return APG_Backup_Repositorio
	 * @throws APG_Backup_Error When there is none, it is of another version or the passphrase fails.
	 */
	public static function open( APG_Backup_Destino $destino, $passphrase = null, $encrypted = false, $raw = null ) {
		if ( null === $raw ) {
			$raw = $destino->get_contents( self::CONFIG );
		}
		$config = null === $raw ? null : json_decode( $raw, true );
		if ( ! is_array( $config ) || 'apg-backup-suite' !== ( isset( $config['format'] ) ? $config['format'] : '' ) ) {
			throw new APG_Backup_Error( 'no_repository', 'There are no backups of APG Backup Suite on this destination.' );
		}
		if ( (int) $config['version'] > self::VERSION ) {
			throw new APG_Backup_Error( 'repository_newer', 'These backups were made by a newer version of APG Backup Suite.' );
		}
		if ( (int) $config['version'] < self::VERSION_BASE ) {
			// The packs of the first format were never published: only the development sites have them.
			throw new APG_Backup_Error( 'repository_old', 'These backups were made by a development version of APG Backup Suite, in a format it no longer reads: empty the folder of the destination and make a new backup.' );
		}

		if ( $encrypted && empty( $config['encryption'] ) ) {
			throw new APG_Backup_Error( 'repository_downgraded', 'The backups of this destination were encrypted, and now its configuration says they are not: somebody changed it.' );
		}
		$master = null;
		if ( ! empty( $config['encryption'] ) ) {
			if ( null === $passphrase || '' === $passphrase ) {
				throw new APG_Backup_Error( 'needs_passphrase', 'The backups are encrypted.' );
			}
			$master = APG_Backup_Cripto::unlock( $passphrase, $config['encryption'] );
		}

		$repo         = new self( $destino, new APG_Backup_Cripto( $master ), $config );
		$repo->strict = (bool) $encrypted;
		return $repo;
	}

	/**
	 * Whether the database of the new backups is encrypted.
	 *
	 * @return bool
	 */
	public function seals() {
		return $this->seals;
	}

	/**
	 * Fixes how a job writes, whatever is changed in the settings meanwhile.
	 *
	 * @param bool $seals Whether it encrypts the database.
	 * @return void
	 * @throws APG_Backup_Error When it has to encrypt and there is no key.
	 */
	public function write_as( $seals ) {
		if ( $seals && ! $this->cripto->encrypted() ) {
			throw new APG_Backup_Error( 'needs_passphrase', 'The backups are encrypted.' );
		}
		$this->seals = (bool) $seals;
	}

	/**
	 * Whether it has, or may have, backups of both kinds: the encryption was switched on or off
	 * with backups already made. Those stay as they are until the retention deletes them.
	 *
	 * @return bool
	 */
	public function mixed() {
		return ! empty( $this->config['mixed'] );
	}

	/**
	 * Whether the pieces of a table of a manifest are encrypted. Each table says it; the ones of
	 * the backups made before that was noted are as the repository was then.
	 *
	 * @param array $table Table of the manifest.
	 * @return bool
	 */
	public function table_sealed( array $table ) {
		if ( isset( $table['crypt'] ) ) {
			return (bool) $table['crypt'];
		}
		return empty( $this->config['began_clear'] ) && ! empty( $this->config['encryption'] );
	}

	/**
	 * Switches the encryption of the new backups. Nothing already made is touched: the next backup
	 * sends the whole database the new way, and the versions it replaces go to the history.
	 *
	 * @param bool   $seals      Whether to encrypt.
	 * @param string $passphrase Passphrase, to encrypt a repository that had no key.
	 * @return bool Whether the configuration on the destination changed.
	 * @throws APG_Backup_Error When there is no passphrase to encrypt with.
	 */
	public function set_seals( $seals, $passphrase = '' ) {
		$seals = (bool) $seals;
		if ( $seals && ! $this->cripto->encrypted() ) {
			if ( '' === (string) $passphrase ) {
				throw new APG_Backup_Error( 'needs_passphrase', 'There is no passphrase to encrypt the backups with.' );
			}
			$keys                        = APG_Backup_Cripto::new_keys( $passphrase );
			$this->config['encryption']  = $keys['config'];
			$this->config['began_clear'] = true;
			$this->cripto                = new APG_Backup_Cripto( $keys['master'] );
		}
		$this->seals = $seals;
		// Pure as it is: everything already goes this way.
		if ( $this->mixed() || ( $seals === $this->cripto->encrypted() && empty( $this->config['began_clear'] ) ) ) {
			return false;
		}
		if ( $seals && (int) $this->config['version'] >= self::VERSION_MIXED && ! isset( $keys ) ) {
			return false; // Settled: only encrypted backups are left.
		}
		if ( ! $seals && ! $this->cripto->encrypted() ) {
			return false; // It never had a key, or it was settled without one.
		}
		$this->config['mixed']   = true;
		$this->config['version'] = max( self::VERSION_MIXED, (int) $this->config['version'] );
		$this->save_config();
		return true;
	}

	/**
	 * Notes on the destination that it is in the last layout, before anything of it is written.
	 *
	 * @return bool Whether it was in an older one.
	 */
	public function raise() {
		if ( (int) $this->config['version'] >= self::VERSION ) {
			return false;
		}
		$this->config['version'] = self::VERSION;
		$this->save_config();
		return true;
	}

	/**
	 * Once no backup of the other kind is left: a repository that writes in clear forgets its key
	 * (nothing needs the passphrase any more), and one that encrypts is all encrypted again.
	 *
	 * @return void
	 */
	public function settle() {
		unset( $this->config['mixed'] );
		if ( ! $this->seals ) {
			$this->config['encryption']  = null;
			$this->config['began_clear'] = true;
			$this->cripto                = new APG_Backup_Cripto();
		}
		$this->save_config();
	}

	/**
	 * Writes the configuration and the README of the destination.
	 *
	 * @return void
	 */
	private function save_config() {
		$this->destino->put_contents( json_encode( $this->config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), self::CONFIG ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Runs without WordPress too.
		$this->destino->put_contents( self::readme( $this->cripto->encrypted(), $this->mixed() ), 'README.txt' );
	}

	/**
	 * Changes the passphrase, also of the backups already made: only the key is written again.
	 *
	 * @param string $old Current passphrase.
	 * @param string $new New passphrase.
	 * @return void
	 * @throws APG_Backup_Error When the repository is not encrypted or the passphrase fails.
	 */
	public function change_passphrase( $old, $new ) {
		if ( empty( $this->config['encryption'] ) ) {
			throw new APG_Backup_Error( 'not_encrypted', 'These backups are not encrypted.' );
		}
		$master                     = APG_Backup_Cripto::unlock( $old, $this->config['encryption'] );
		$this->config['encryption'] = APG_Backup_Cripto::rewrap( $master, $new );
		$this->destino->put_contents( json_encode( $this->config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), self::CONFIG ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Runs without WordPress too.
	}

	/**
	 * ID of the repository.
	 *
	 * @return string
	 */
	public function id() {
		return (string) $this->config['id'];
	}

	/**
	 * Its configuration as stored on the destination, to open it again without reading it.
	 *
	 * @return string
	 */
	public function config_json() {
		return (string) json_encode( $this->config ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Runs without WordPress too.
	}

	/**
	 * Configuration (without secrets worth hiding: the master key in it is encrypted).
	 *
	 * @return array
	 */
	public function config() {
		return $this->config;
	}

	/**
	 * Cipher.
	 *
	 * @return APG_Backup_Cripto
	 */
	public function cripto() {
		return $this->cripto;
	}

	/**
	 * Destination.
	 *
	 * @return APG_Backup_Destino
	 */
	public function destino() {
		return $this->destino;
	}

	/* ------------------------------------------------------------------ Paths ---------------- */

	/**
	 * Path on the destination of a file of the website, from its path in the manifest. The roots
	 * of the website become the tree of a WordPress: abspath/ and config/ at the top, content/,
	 * plugins/ and uploads/ in wp-content/.
	 *
	 * @param string $path Path in the manifest (root/…).
	 * @return string
	 * @throws APG_Backup_Error When it is not the path of a file of a website.
	 */
	public static function file_path( $path ) {
		$path = (string) $path;
		if ( preg_match( '#(^|/)\.\.(/|$)#', $path ) || false !== strpos( $path, "\0" ) ) {
			throw new APG_Backup_Error( 'bad_path', 'Not the path of a file of the website: ' . substr( $path, 0, 120 ) );
		}
		// A folder outside WordPress goes beside the tree of the website, never inside it, so
		// that no folder of the website can be mistaken for it.
		if ( preg_match( '#^(extra-[0-9a-f]{8})/(.+)$#', $path, $m ) ) {
			return 'extra/' . $m[1] . '/' . $m[2];
		}
		if ( ! preg_match( '#^(abspath|config|content|plugins|uploads)/(.+)$#', $path, $m ) ) {
			throw new APG_Backup_Error( 'bad_path', 'Not the path of a file of the website: ' . substr( $path, 0, 120 ) );
		}
		switch ( $m[1] ) {
			case 'content':
				return 'files/wp-content/' . $m[2];
			case 'plugins':
				return 'files/wp-content/plugins/' . $m[2];
			case 'uploads':
				return 'files/wp-content/uploads/' . $m[2];
			default:
				// A wp-content of its own inside abspath, when the real one lives elsewhere, does
				// not mix with it.
				if ( 'abspath' === $m[1] && preg_match( '#^wp-content(/|$)#', $m[2] ) ) {
					return 'files/wp-content-abspath' . substr( $m[2], 10 );
				}
				return 'files/' . $m[2];
		}
	}

	/**
	 * Name of a table, safe as a folder.
	 *
	 * @param string $table Table.
	 * @return string
	 */
	public static function table_folder( $table ) {
		return preg_replace( '/[^A-Za-z0-9_$-]/', '_', (string) $table );
	}

	/**
	 * Logical name of a piece of the database: what its seal is bound to, wherever it is moved.
	 *
	 * @param string $table Table.
	 * @param string $block Block ('structure', a number or 'all').
	 * @return string
	 */
	public static function db_name( $table, $block ) {
		return 'database/' . self::table_folder( $table ) . '/' . preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $block );
	}

	/**
	 * Path on the destination of a piece of the database.
	 *
	 * @param string    $table Table.
	 * @param string    $block Block ('structure', a number or 'all').
	 * @param bool|null $crypt Whether it is encrypted, or null for a piece of a new backup.
	 * @return string
	 */
	public function db_path( $table, $block, $crypt = null ) {
		return self::db_name( $table, $block ) . '.sql.gz' . ( ( null === $crypt ? $this->seals : $crypt ) ? '.crypt' : '' );
	}

	/**
	 * Where a version goes once the run $run replaces or deletes it.
	 *
	 * @param string $remote Path on the destination (files/… or database/…).
	 * @param string $run    Run.
	 * @return string
	 */
	public static function history_path( $remote, $run ) {
		return 'history/' . self::safe( $run ) . '/' . $remote;
	}

	/* ------------------------------------------------------------------ Database ------------- */

	/**
	 * Seals a piece of the database: gzip that zcat opens, or, with a passphrase, encrypted.
	 *
	 * @param string $sql   SQL.
	 * @param string $table Table.
	 * @param string $block Block.
	 * @return string
	 */
	public function seal_db( $sql, $table, $block ) {
		if ( $this->seals ) {
			return $this->cripto->seal_file( $sql, self::db_name( $table, $block ) );
		}
		return (string) gzencode( $sql, 6 );
	}

	/**
	 * Opens a piece of the database sealed by seal_db().
	 *
	 * @param string    $raw   Content of the file.
	 * @param string    $table Table.
	 * @param string    $block Block.
	 * @param bool|null $crypt Whether it is encrypted (its name says it), or null for a piece of a
	 *                         new backup.
	 * @return string SQL.
	 * @throws APG_Backup_Error When it is damaged or not of this repository.
	 */
	public function open_db( $raw, $table, $block, $crypt = null ) {
		$crypt = null === $crypt ? $this->seals : (bool) $crypt;
		if ( ! $crypt && $this->strict ) {
			throw new APG_Backup_Error( 'repository_downgraded', 'A piece of the database is in clear, and the backups of this destination are encrypted: somebody changed it.' );
		}
		if ( $crypt ) {
			return $this->cripto->open_file( $raw, self::db_name( $table, $block ) );
		}
		$sql = '' === $raw ? false : @gzdecode( $raw ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
		if ( false === $sql ) {
			throw new APG_Backup_Error( 'corrupt_file', 'A file of the database is damaged: ' . self::db_name( $table, $block ) );
		}
		return $sql;
	}

	/* ------------------------------------------------------------------ Journals ------------- */

	/**
	 * Writes a journal: what a run is about to move to its history.
	 *
	 * @param string $run     Run.
	 * @param int    $n       Number of the journal inside the run.
	 * @param array  $entries List of array( path on the destination, since[, since of the version
	 *                        of that path that is the same] ).
	 * @return void
	 */
	public function write_journal( $run, $n, array $entries ) {
		if ( ! $entries ) {
			return;
		}
		$json = (string) json_encode( array_values( $entries ), JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Runs without WordPress too.
		$name = 'journal/' . self::safe( $run ) . '-' . (int) $n . '.json';
		// Compressed only where a version of the plugin that does not know it is told so.
		if ( (int) $this->config['version'] >= self::VERSION ) {
			$json  = (string) gzencode( $json, 6 );
			$name .= '.gz';
		}
		$this->destino->put_contents( $json, $name );
	}

	/**
	 * The journals: run => names of its files.
	 *
	 * @return array
	 */
	public function journal_files() {
		$out = array();
		foreach ( $this->destino->listing( 'journal' ) as $file ) {
			if ( preg_match( '#^journal/([A-Za-z0-9_-]+)-(\d+)\.json(?:\.gz)?$#', $file, $m ) ) {
				$out[ $m[1] ][] = $file;
			}
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Reads a journal.
	 *
	 * @param string $name Name of the file.
	 * @return array List of array( path on the destination, since[, since of the same version] ).
	 */
	public function read_journal( $name ) {
		$raw = (string) $this->destino->get_contents( $name );
		if ( '.gz' === substr( $name, -3 ) ) {
			$raw = (string) @gzdecode( $raw ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Damaged: no entries, as with one that is not JSON.
		}
		$data = json_decode( $raw, true );
		$out  = array();
		foreach ( is_array( $data ) ? $data : array() as $entry ) {
			if ( is_array( $entry ) && in_array( count( $entry ), array( 2, 3 ), true ) ) {
				$out[] = array_map( 'strval', array_values( $entry ) );
			}
		}
		return $out;
	}

	/**
	 * Every move of the repository.
	 *
	 * @return array "path|since" => run that moved it, or "run=since" when it is the same as another
	 *               version of that path, which is the one kept.
	 */
	public function load_moves() {
		$moves = array();
		foreach ( $this->journal_files() as $run => $files ) {
			foreach ( $files as $file ) {
				foreach ( $this->read_journal( $file ) as $entry ) {
					$key = $entry[0] . '|' . $entry[1];
					if ( isset( $entry[2] ) ) {
						$moves[ $key ] = $run . '=' . $entry[2];
					} elseif ( ! isset( $moves[ $key ] ) || false === strpos( $moves[ $key ], '=' ) ) {
						$moves[ $key ] = $run;
					}
				}
			}
		}
		return $moves;
	}

	/**
	 * Where a version is: in its history when a later run moved it, or else where it was put.
	 *
	 * @param string $remote Path on the destination where it was put.
	 * @param string $since  Run that put it.
	 * @param array|APG_Backup_Mapa $moves  What load_moves() returned (or the same from the catalogue).
	 * @return string
	 */
	public static function locate( $remote, $since, $moves ) {
		$key = $remote . '|' . self::kept_as( $remote, $since, $moves );
		return isset( $moves[ $key ] ) ? self::history_path( $remote, $moves[ $key ] ) : $remote;
	}

	/**
	 * The version kept in the place of another that was the same.
	 *
	 * @param string $remote Path on the destination.
	 * @param string $since  Run that put the version.
	 * @param array|APG_Backup_Mapa $moves  What load_moves() returned.
	 * @return string Run that put the one kept: the same run when it is that one.
	 */
	public static function kept_as( $remote, $since, $moves ) {
		// Each one names a later one; the count is only against a journal written by somebody else.
		for ( $i = 0; $i < 1000; $i++ ) {
			$run = isset( $moves[ $remote . '|' . $since ] ) ? (string) $moves[ $remote . '|' . $since ] : '';
			$at  = strpos( $run, '=' );
			if ( false === $at ) {
				break;
			}
			$since = substr( $run, $at + 1 );
		}
		return $since;
	}

	/**
	 * Reads a whole version, trying where the journals say and then where it was put (a journal
	 * written before a move that never happened).
	 *
	 * @param string $remote Path on the destination where it was put.
	 * @param string $since  Run that put it.
	 * @param array|APG_Backup_Mapa $moves  Moves.
	 * @return string|null Null when it is in neither place.
	 */
	public function read_version( $remote, $since, $moves ) {
		$where = self::locate( $remote, $since, $moves );
		$data  = $this->destino->get_contents( $where );
		if ( null === $data && $where !== $remote ) {
			$data = $this->destino->get_contents( $remote );
		}
		return $data;
	}

	/* ------------------------------------------------------------------ Snapshots ------------ */

	/**
	 * Writes a snapshot.
	 *
	 * @param string $id       ID of the snapshot.
	 * @param string $manifest Its content (JSON).
	 * @return void
	 */
	public function write_snapshot( $id, $manifest ) {
		$this->raise();
		$this->destino->put_contents( (string) gzencode( $manifest, 6 ), self::snapshot_path( $id ) );
		$this->forget_local_snapshot( $id );
	}

	/**
	 * IDs of the snapshots, oldest first.
	 *
	 * @return array
	 */
	public function snapshots() {
		$ids = array();
		foreach ( $this->destino->listing( 'snapshots' ) as $file ) {
			if ( preg_match( '#^snapshots/([A-Za-z0-9_-]+)\.json(?:\.gz)?$#', $file, $m ) ) {
				$ids[] = $m[1];
			}
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Path of a snapshot on the destination.
	 *
	 * @param string $id    ID of the snapshot.
	 * @param bool   $plain Without compressing, as they were before the layout 4.
	 * @return string
	 */
	public static function snapshot_path( $id, $plain = false ) {
		return 'snapshots/' . self::safe( $id ) . ( $plain ? '.json' : '.json.gz' );
	}

	/**
	 * Snapshots that are on the destination without compressing.
	 *
	 * @return array IDs, newest first.
	 */
	public function plain_snapshots() {
		$ids = array();
		foreach ( $this->destino->listing( 'snapshots' ) as $file ) {
			if ( preg_match( '#^snapshots/([A-Za-z0-9_-]+)\.json$#', $file, $m ) ) {
				$ids[] = $m[1];
			}
		}
		rsort( $ids );
		return $ids;
	}

	/**
	 * Compresses a snapshot on the destination. The plain one goes only once the other is there
	 * whole; with both, any of them is the same backup.
	 *
	 * @param string $id       ID of the snapshot.
	 * @param array  $up       State of the upload.
	 * @param float  $deadline Deadline.
	 * @return bool Whether it is finished (it stays as it was when it is not whole).
	 */
	public function compress_snapshot( $id, array &$up, $deadline ) {
		$local = $this->keep_snapshot( $id );
		if ( null === $local ) {
			return true;
		}
		$this->raise();
		$size = (int) filesize( $local );
		if ( ! $this->destino->put( $local, self::snapshot_path( $id ), $up, $deadline ) ) {
			return false;
		}
		if ( $size > 0 && (int) $this->destino->size( self::snapshot_path( $id ) ) === $size ) {
			$this->destino->delete( self::snapshot_path( $id, true ) );
		}
		$this->forget_local_snapshot( $id );
		return true;
	}

	/**
	 * Reads a snapshot.
	 *
	 * @param string $id    ID of the snapshot.
	 * @param bool   $fresh From the destination even when there is a local copy (the test of
	 *                      a restore, whose point is reading what the destination has).
	 * @return string Its content (JSON).
	 * @throws APG_Backup_Error When it does not exist.
	 */
	public function read_snapshot( $id, $fresh = false ) {
		// The jobs that go through a backup file by file (the test of a restore, an export, a
		// restore) read it again on every step. On a big website it is several MB, and from a
		// slow destination (a NAS at home, seen on a real site) that took almost the whole step:
		// four files tested every twenty seconds. A snapshot never changes once written, so the
		// first read keeps a copy in the working folder, and the next steps read that one. The
		// copy goes a day after its last use, with the rest of the working folder.
		$local = $this->local_snapshot( $id );
		if ( ! $fresh && null !== $local && is_file( $local ) ) {
			$raw = (string) @gzdecode( (string) file_get_contents( $local ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Working file; runs without WordPress too. Damaged: read from the destination.
			if ( self::whole( $raw ) ) {
				@touch( $local ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Only to keep it while it is used.
				return $raw;
			}
		}
		$raw = $this->destino->get_contents( self::snapshot_path( $id ) );
		if ( null !== $raw ) {
			$raw = (string) @gzdecode( $raw ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Damaged: who asked for it says so, as with one that is not JSON.
		} else {
			$raw = $this->destino->get_contents( self::snapshot_path( $id, true ) );
		}
		if ( null === $raw ) {
			throw new APG_Backup_Error( 'no_snapshot', 'The backup does not exist: ' . $id );
		}
		// Only a whole one is kept, and it takes its place at once: a step that dies halfway
		// leaves nothing that a later one would take for good.
		if ( null !== $local && self::whole( $raw ) ) {
			// A name of its own for this request. Not getmypid(): hosts such as Kinsta disable it, and
			// since PHP 8 a disabled function does not exist (an Error, which @ does not silence).
			$part = $local . '.' . bin2hex( random_bytes( 4 ) ) . '.part';
			// Compressed: that of a big website is 60 MB of text, and there are several.
			if ( false !== @file_put_contents( $part, gzencode( $raw, 1 ) ) && ! @rename( $part, $local ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.rename_rename -- Only a copy: without it the backup is read from the destination.
				@unlink( $part ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- See above.
			}
		}
		return $raw;
	}

	/**
	 * A snapshot without the list of its files, which snapshot_files() reads. The list of a big
	 * website is 60 MB of text and hundreds of MB decoded: a server of 5 GB with no swap stopped
	 * its database for lack of memory while several requests like that ran.
	 *
	 * @param string $id    ID of the snapshot.
	 * @param bool   $fresh From the destination even when there is a local copy.
	 * @return array Its content, with "files" empty and "count", how many it has.
	 * @throws APG_Backup_Error When it does not exist or is not whole.
	 */
	public function snapshot_head( $id, $fresh = false ) {
		$local = $this->keep_snapshot( $id, $fresh );
		if ( null === $local ) {
			$all = json_decode( $this->read_snapshot( $id, $fresh ), true );
			if ( ! is_array( $all ) ) {
				throw new APG_Backup_Error( 'corrupt_snapshot', 'The backup cannot be read: ' . $id );
			}
			$all['files'] = isset( $all['files'] ) ? (array) $all['files'] : array();
			$all['count'] = count( $all['files'] );
			$all['files'] = array();
			return $all;
		}
		$walk = $this->walk( $id, $local );
		$n    = 0;
		foreach ( $walk as $batch ) {
			$n += count( $batch );
		}
		return array( 'count' => $n ) + $walk->getReturn();
	}

	/**
	 * The files of a snapshot, one by one, without holding them all in memory.
	 *
	 * @param string $id   ID of the snapshot.
	 * @param int    $from How many to skip.
	 * @return Generator Lines of the manifest.
	 * @throws APG_Backup_Error When it does not exist or is not whole.
	 */
	public function snapshot_files( $id, $from = 0 ) {
		$local = $this->keep_snapshot( $id );
		if ( null === $local ) {
			$all = json_decode( $this->read_snapshot( $id ), true );
			if ( ! is_array( $all ) ) {
				throw new APG_Backup_Error( 'corrupt_snapshot', 'The backup cannot be read: ' . $id );
			}
			$batches = array( isset( $all['files'] ) ? (array) $all['files'] : array() );
			unset( $all );
		} else {
			$batches = $this->walk( $id, $local );
		}
		foreach ( $batches as $batch ) {
			$n = count( $batch );
			for ( $i = min( $n, $from ); $i < $n; $i++ ) {
				yield $batch[ $i ];
			}
			$from = max( 0, $from - $n );
		}
	}

	/**
	 * The text of the files of a snapshot, in pieces of whole entries: to look for one without
	 * decoding the others.
	 *
	 * @param string $id ID of the snapshot.
	 * @return Generator Pieces of JSON.
	 * @throws APG_Backup_Error When it does not exist or is not whole.
	 */
	public function snapshot_text( $id ) {
		$local = $this->keep_snapshot( $id );
		if ( null === $local ) {
			$raw = $this->read_snapshot( $id );
			$at  = strpos( $raw, '"files":[' );
			if ( false !== $at ) {
				yield substr( $raw, $at + 9 );
			}
			return;
		}
		foreach ( $this->walk( $id, $local, false ) as $text ) {
			yield $text;
		}
	}

	/**
	 * Keeps the local copies of the snapshots in a folder: for who runs without WordPress.
	 *
	 * @param string $dir Folder, with a trailing slash.
	 * @return void
	 */
	public function keep_in( $dir ) {
		$this->keep = $dir;
	}

	/**
	 * Writes a snapshot from a file, in as many calls as it needs.
	 *
	 * @param string $id       ID of the snapshot.
	 * @param string $file     File with its content (JSON).
	 * @param array  $up       State of the upload.
	 * @param float  $deadline Deadline.
	 * @return bool Whether it is written.
	 * @throws APG_Backup_Error When it cannot be compressed here first.
	 */
	public function write_snapshot_file( $id, $file, array &$up, $deadline ) {
		// The next backup and the test read this one: the copy kept here is the one sent.
		$local = $this->local_snapshot( $id );
		$gz    = null === $local ? $file . '.gz' : $local;
		if ( ( ! $up || ! is_file( $gz ) ) && ! self::compress( $file, $gz, 6 ) ) {
			throw new APG_Backup_Error( 'disk_full', 'The list of the backup cannot be written whole (disk full or over quota).' );
		}
		$this->raise();
		$done = $this->destino->put( $gz, self::snapshot_path( $id ), $up, $deadline );
		if ( $done && null === $local ) {
			@unlink( $gz ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Working file.
		}
		return $done;
	}

	/**
	 * The local copy of a snapshot, brought from the destination when it is not here, straight to
	 * the disk.
	 *
	 * @param string $id    ID of the snapshot.
	 * @param bool   $fresh From the destination even when there is one.
	 * @return string|null File, or null when no copy can be kept here (no working folder or no room)
	 *                     or it did not come whole: read_snapshot() says why.
	 * @throws APG_Backup_Error When the snapshot does not exist.
	 */
	private function keep_snapshot( $id, $fresh = false ) {
		$local = $this->local_snapshot( $id );
		if ( null === $local || ! function_exists( 'gzopen' ) ) {
			return null;
		}
		if ( ! $fresh && is_file( $local ) ) {
			@touch( $local ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Only to keep it while it is used.
			return $local;
		}
		$remote = self::snapshot_path( $id );
		$plain  = null === $this->destino->size( $remote );
		if ( $plain ) {
			$remote = self::snapshot_path( $id, true );
			if ( null === $this->destino->size( $remote ) ) {
				throw new APG_Backup_Error( 'no_snapshot', 'The backup does not exist: ' . $id );
			}
		}
		$raw = $local . '.' . bin2hex( random_bytes( 4 ) ) . '.raw';
		try {
			$this->destino->download( $remote, $raw );
			$ok = is_file( $raw ) && self::whole_file( $raw );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- Working file; without it, the backup is read from the destination.
			$ok = $ok && ( $plain ? self::compress( $raw, $local, 6 ) : @rename( $raw, $local ) );
		} finally {
			@unlink( $raw ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Working file, perhaps never written.
		}
		return $ok ? $local : null;
	}

	/**
	 * Whether a file holds a whole snapshot, compressed or not (zlib reads both).
	 *
	 * @param string $file File.
	 * @return bool
	 */
	private static function whole_file( $file ) {
		$gz   = @gzopen( $file, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not readable: not whole.
		$all  = '';
		$tail = '';
		$size = 0;
		while ( $gz && ! gzeof( $gz ) ) {
			$more = (string) @gzread( $gz, 1048576 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Damaged: it ends there.
			if ( '' === $more ) {
				break;
			}
			if ( 0 === $size && '{' !== $more[0] ) {
				break;
			}
			$size += strlen( $more );
			$tail  = substr( $tail . $more, -8 );
			$all   = $size <= 4194304 ? $all . $more : '';
		}
		if ( $gz ) {
			gzclose( $gz );
		}
		if ( $size <= 4194304 ) {
			return self::whole( $all ) && false !== strpos( $all, '"files":[' );
		}
		return (bool) preg_match( '/(\]|true)\}$/D', $tail );
	}

	/**
	 * Compresses a file into another, which takes its place at once.
	 *
	 * @param string $from  File.
	 * @param string $to    File compressed.
	 * @param int    $level Level of gzip.
	 * @return bool
	 */
	private static function compress( $from, $to, $level = 1 ) {
		$part = $to . '.' . bin2hex( random_bytes( 4 ) ) . '.part';
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions -- Working files, in pieces; without the copy it is read from the destination.
		$in  = @fopen( $from, 'rb' );
		$out = $in ? @gzopen( $part, 'wb' . (int) $level ) : false;
		$ok  = (bool) $out;
		while ( $ok && ! feof( $in ) ) {
			$data = (string) fread( $in, 1048576 );
			$ok   = '' === $data || strlen( $data ) === (int) @gzwrite( $out, $data );
		}
		$ok = $out && gzclose( $out ) && $ok;
		if ( $in ) {
			fclose( $in );
		}
		$ok = $ok && @rename( $part, $to );
		if ( ! $ok ) {
			@unlink( $part );
		}
		// phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions
		return $ok;
	}

	/**
	 * Goes through the local copy of a snapshot: gives its files in batches and returns the rest.
	 * "files" is a list of flat lists followed by "tables" (APG_Backup_Fase_Cerrar), and neither mark
	 * can be inside a text, where the quotes are escaped.
	 *
	 * @param string $id     ID of the snapshot.
	 * @param string $local  Local copy.
	 * @param bool   $decode Whether the batches are given decoded, or as text.
	 * @return Generator
	 * @throws APG_Backup_Error When it is not whole.
	 */
	private function walk( $id, $local, $decode = true ) {
		$open = '"files":[';
		$gz   = @gzopen( $local, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
		$text = '';
		$at   = false;
		while ( $gz && false === $at && ! gzeof( $gz ) ) {
			$more = (string) gzread( $gz, 1048576 );
			if ( '' === $more ) {
				break;
			}
			$text .= $more;
			$at    = strpos( $text, $open );
		}
		$ok   = false !== $at;
		$head = $ok ? substr( $text, 0, $at + strlen( $open ) ) : '';
		$text = $ok ? substr( $text, $at + strlen( $open ) ) : '';
		$end  = false;
		while ( $ok ) {
			$end = 0 === strpos( $text, '],' ) ? -1 : strpos( $text, ']],"tables":' );
			if ( false !== $end ) {
				break;
			}
			// Up to the last whole line. "],[" can be in a name, so what does not decode is cut before.
			$cut   = strrpos( $text, $decode ? '],[' : '],["' );
			$batch = $decode || false === $cut ? null : substr( $text, 0, $cut + 1 );
			while ( false !== $cut && null === $batch ) {
				$batch = json_decode( '[' . substr( $text, 0, $cut + 1 ) . ']', true );
				if ( null === $batch ) {
					$cut = $cut > 0 ? strrpos( substr( $text, 0, $cut ), '],[' ) : false;
				}
			}
			if ( null !== $batch ) {
				$text = substr( $text, $cut + 2 );
				yield $batch;
				$batch = null;
			}
			$more  = gzeof( $gz ) ? '' : (string) gzread( $gz, 1048576 );
			$ok    = '' !== $more;
			$text .= $more;
		}
		$rest = null;
		if ( $ok && false !== $end ) {
			if ( $end >= 0 ) {
				$batch = $decode ? json_decode( '[' . substr( $text, 0, $end + 1 ) . ']', true ) : substr( $text, 0, $end + 1 );
				$ok    = is_array( $batch ) || ! $decode;
				if ( $ok ) {
					yield $batch;
				}
				$batch = null;
			}
			$text = substr( $text, $end + 1 );
			while ( ! gzeof( $gz ) ) {
				$more = (string) gzread( $gz, 1048576 );
				if ( '' === $more ) {
					break;
				}
				$text .= $more;
			}
			$rest = $ok ? json_decode( $head . $text, true ) : null;
		}
		if ( $gz ) {
			gzclose( $gz );
		}
		if ( ! is_array( $rest ) ) {
			@unlink( $local ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Damaged: brought again on the next try.
			throw new APG_Backup_Error( 'corrupt_snapshot', 'The local copy of the backup cannot be read: ' . $id, true );
		}
		return $rest;
	}

	/**
	 * Whether a snapshot was read whole. Not decoding it: that of a big website takes hundreds of
	 * MB, only to throw them away, and who asked for it decodes it again (a backup of a real
	 * site ran out of 1 GB here, at every step).
	 *
	 * @param string $raw Snapshot.
	 * @return bool
	 */
	private static function whole( $raw ) {
		if ( function_exists( 'json_validate' ) ) {
			return '{' === substr( $raw, 0, 1 ) && json_validate( $raw ); // phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.json_validateFound -- Only where it exists.
		}
		if ( strlen( $raw ) < 4194304 ) {
			return is_array( json_decode( $raw, true ) );
		}
		// It ends with the list of tables, or with the mark of a converted one.
		return '{' === $raw[0] && (bool) preg_match( '/(\]|true)\}$/D', substr( $raw, -8 ) );
	}

	/**
	 * Where the local copy of a snapshot goes, or null when there is no working folder (the
	 * emergency restorer, which reads it once).
	 *
	 * @param string $id ID of the snapshot.
	 * @return string|null
	 */
	private function local_snapshot( $id ) {
		if ( '' !== $this->keep ) {
			return $this->keep . 'snapshot-' . self::safe( $id ) . '.json.gz';
		}
		if ( ! class_exists( 'APG_Backup_Storage', false ) || ! function_exists( 'wp_delete_file' ) ) {
			return null;
		}
		return APG_Backup_Storage::dir( 'temp' ) . 'snapshot-' . self::safe( $this->id() ) . '-' . self::safe( $id ) . '.json.gz';
	}

	/**
	 * Deletes the local copy of a snapshot.
	 *
	 * @param string $id ID of the snapshot.
	 * @return void
	 */
	private function forget_local_snapshot( $id ) {
		$local = $this->local_snapshot( $id );
		if ( null !== $local && is_file( $local ) ) {
			wp_delete_file( $local );
		}
	}

	/**
	 * Deletes a snapshot (the versions only it used are deleted by the retention).
	 *
	 * @param string $id ID of the snapshot.
	 * @return void
	 */
	public function delete_snapshot( $id ) {
		$this->destino->delete( self::snapshot_path( $id ) );
		$this->destino->delete( self::snapshot_path( $id, true ) );
		$this->forget_local_snapshot( $id );
	}

	/**
	 * A name safe for a path.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function safe( $name ) {
		return preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $name );
	}

	/**
	 * The README.txt of a repository: how to take something out by hand. In English and Spanish,
	 * whatever the language of the website: it is read by whoever opens the destination.
	 *
	 * @param bool $encrypted Whether the database is encrypted.
	 * @param bool $mixed     Whether some backups are encrypted and others are not.
	 * @return string
	 */
	public static function readme( $encrypted, $mixed = false ) {
		$db_en = $encrypted
			? "The database is encrypted with the passphrase of the backups (.sql.gz.crypt): to read it,\nrestore it from APG Backup Suite, or decrypt a file with \"wp apg-backup decrypt <file>\"."
			: "The database is plain SQL compressed with gzip: \"zcat structure.sql.gz *.sql.gz | mysql …\"\nrebuilds a table (structure first).";
		$db_es = $encrypted
			? "La base de datos va cifrada con la frase de las copias (.sql.gz.crypt): para leerla,\nrestáurala desde APG Backup Suite o descifra un archivo con «wp apg-backup decrypt <archivo>»."
			: "La base de datos es SQL comprimido con gzip: «zcat structure.sql.gz *.sql.gz | mysql …»\nreconstruye una tabla (primero la estructura).";
		if ( $mixed ) {
			$db_en = "The encryption of the database was switched on or off with backups already made: the files that\nend in .sql.gz.crypt need the passphrase (\"wp apg-backup decrypt <file>\"), and the ones that end\nin .sql.gz are plain SQL compressed with gzip.";
			$db_es = "El cifrado de la base de datos se activó o se quitó con copias ya hechas: los archivos que\nterminan en .sql.gz.crypt necesitan la frase («wp apg-backup decrypt <archivo>»), y los que\nterminan en .sql.gz son SQL comprimido con gzip.";
		}

		return 'APG Backup Suite' . "\n"
			. '================' . "\n"
			. '' . "\n"
			. 'files/      The website as it was in the last backup, file by file: copy what you need.' . "\n"
			. 'database/   One folder per table: structure.sql.gz and its blocks of rows.' . "\n"
			. 'extra/      The folders outside WordPress chosen in the settings, one per folder.' . "\n"
			. 'history/    What each backup replaced or deleted, under the same path: history/<backup>/files/…' . "\n"
			. '            To get a file as it was on a date, look for it in the first backup after that date,' . "\n"
			. '            or in files/ when no later backup changed it.' . "\n"
			. '            history/<backup>-old/ holds what an old backup converted from another plugin had' . "\n"
			. '            different from the backups after it.' . "\n"
			. 'journal/    What each backup moved to history/.' . "\n"
			. 'snapshots/  One JSON per backup, compressed with gzip: every file and table it had.' . "\n"
			. '' . "\n"
			. $db_en . "\n"
			. '' . "\n"
			. 'Do not change or move anything here by hand: the next backups rely on it.' . "\n"
			. '' . "\n"
			. '--------------------------------------------------------------------------------------------' . "\n"
			. '' . "\n"
			. 'files/      La web tal como estaba en la última copia, archivo a archivo: copia lo que necesites.' . "\n"
			. 'database/   Una carpeta por tabla: structure.sql.gz y sus bloques de filas.' . "\n"
			. 'extra/      Las carpetas fuera de WordPress elegidas en los ajustes, una por carpeta.' . "\n"
			. 'history/    Lo que cada copia sustituyó o borró, con la misma ruta: history/<copia>/files/…' . "\n"
			. '            Para un archivo tal como estaba en una fecha, búscalo en la primera copia posterior a' . "\n"
			. '            esa fecha, o en files/ si ninguna copia posterior lo cambió.' . "\n"
			. '            history/<copia>-old/ guarda lo que una copia antigua convertida desde otro plugin' . "\n"
			. '            tenía distinto de las copias posteriores.' . "\n"
			. 'journal/    Lo que cada copia movió a history/.' . "\n"
			. 'snapshots/  Un JSON por copia, comprimido con gzip: todos sus archivos y tablas.' . "\n"
			. '' . "\n"
			. $db_es . "\n"
			. '' . "\n"
			. 'No cambies ni muevas nada a mano: las próximas copias cuentan con ello.' . "\n"
			. '' . "\n";
	}
}
