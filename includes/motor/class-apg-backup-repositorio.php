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
 *     journal/<run>-<n>.json           what each backup moved to its history, and since when it was there
 *     snapshots/<run>.json             one per backup: every file and table, and which version
 *
 * A version is a path and the run that uploaded it ("since"). While it is the last one it is under
 * files/ or database/; when the run T replaces or deletes it, it goes to history/T/ and the journal
 * of T says so. A journal is written before its moves: a request that dies in between leaves a
 * journal pointing to a move that never happened, and the reader falls back to files/.
 */
final class APG_Backup_Repositorio {

	/**
	 * Version of the layout.
	 */
	const VERSION = 2;

	/**
	 * File of the configuration.
	 */
	const CONFIG = 'config.json';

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
		if ( (int) $config['version'] < self::VERSION ) {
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

		return new self( $destino, new APG_Backup_Cripto( $master ), $config );
	}

	/**
	 * Changes the passphrase. An unencrypted repository cannot be encrypted afterwards: its
	 * database is already written in clear.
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
	 * @param string $table Table.
	 * @param string $block Block ('structure', a number or 'all').
	 * @return string
	 */
	public function db_path( $table, $block ) {
		return self::db_name( $table, $block ) . '.sql.gz' . ( $this->cripto->encrypted() ? '.crypt' : '' );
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
		if ( $this->cripto->encrypted() ) {
			return $this->cripto->seal_file( $sql, self::db_name( $table, $block ) );
		}
		return (string) gzencode( $sql, 6 );
	}

	/**
	 * Opens a piece of the database sealed by seal_db().
	 *
	 * @param string $raw   Content of the file.
	 * @param string $table Table.
	 * @param string $block Block.
	 * @return string SQL.
	 * @throws APG_Backup_Error When it is damaged or not of this repository.
	 */
	public function open_db( $raw, $table, $block ) {
		if ( $this->cripto->encrypted() ) {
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
	 * @param array  $entries List of array( path on the destination, since ).
	 * @return void
	 */
	public function write_journal( $run, $n, array $entries ) {
		if ( ! $entries ) {
			return;
		}
		$this->destino->put_contents( json_encode( array_values( $entries ), JSON_UNESCAPED_SLASHES ), 'journal/' . self::safe( $run ) . '-' . (int) $n . '.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Runs without WordPress too.
	}

	/**
	 * The journals: run => names of its files.
	 *
	 * @return array
	 */
	public function journal_files() {
		$out = array();
		foreach ( $this->destino->listing( 'journal' ) as $file ) {
			if ( preg_match( '#^journal/([A-Za-z0-9_-]+)-(\d+)\.json$#', $file, $m ) ) {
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
	 * @return array List of array( path on the destination, since ).
	 */
	public function read_journal( $name ) {
		$data = json_decode( (string) $this->destino->get_contents( $name ), true );
		$out  = array();
		foreach ( is_array( $data ) ? $data : array() as $entry ) {
			if ( is_array( $entry ) && 2 === count( $entry ) ) {
				$out[] = array( (string) $entry[0], (string) $entry[1] );
			}
		}
		return $out;
	}

	/**
	 * Every move of the repository.
	 *
	 * @return array "path|since" => run that moved it.
	 */
	public function load_moves() {
		$moves = array();
		foreach ( $this->journal_files() as $run => $files ) {
			foreach ( $files as $file ) {
				foreach ( $this->read_journal( $file ) as $entry ) {
					$moves[ $entry[0] . '|' . $entry[1] ] = $run;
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
	 * @param array  $moves  What load_moves() returned (or the same from the catalogue).
	 * @return string
	 */
	public static function locate( $remote, $since, array $moves ) {
		$key = $remote . '|' . $since;
		return isset( $moves[ $key ] ) ? self::history_path( $remote, $moves[ $key ] ) : $remote;
	}

	/**
	 * Reads a whole version, trying where the journals say and then where it was put (a journal
	 * written before a move that never happened).
	 *
	 * @param string $remote Path on the destination where it was put.
	 * @param string $since  Run that put it.
	 * @param array  $moves  Moves.
	 * @return string|null Null when it is in neither place.
	 */
	public function read_version( $remote, $since, array $moves ) {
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
		$this->destino->put_contents( $manifest, 'snapshots/' . self::safe( $id ) . '.json' );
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
			if ( preg_match( '#^snapshots/([A-Za-z0-9_-]+)\.json$#', $file, $m ) ) {
				$ids[] = $m[1];
			}
		}
		sort( $ids );
		return $ids;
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
			$raw = (string) file_get_contents( $local ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Working file; runs without WordPress too.
			if ( is_array( json_decode( $raw, true ) ) ) {
				@touch( $local ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Only to keep it while it is used.
				return $raw;
			}
		}
		$raw = $this->destino->get_contents( 'snapshots/' . self::safe( $id ) . '.json' );
		if ( null === $raw ) {
			throw new APG_Backup_Error( 'no_snapshot', 'The backup does not exist: ' . $id );
		}
		// Only a whole one is kept, and it takes its place at once: a step that dies halfway
		// leaves nothing that a later one would take for good.
		if ( null !== $local && is_array( json_decode( $raw, true ) ) ) {
			// A name of its own for this request. Not getmypid(): hosts such as Kinsta disable it, and
			// since PHP 8 a disabled function does not exist (an Error, which @ does not silence).
			$part = $local . '.' . bin2hex( random_bytes( 4 ) ) . '.part';
			if ( false !== @file_put_contents( $part, $raw ) && ! @rename( $part, $local ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.rename_rename -- Only a copy: without it the backup is read from the destination.
				@unlink( $part ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- See above.
			}
		}
		return $raw;
	}

	/**
	 * Where the local copy of a snapshot goes, or null when there is no working folder (the
	 * emergency restorer, which reads it once).
	 *
	 * @param string $id ID of the snapshot.
	 * @return string|null
	 */
	private function local_snapshot( $id ) {
		if ( ! class_exists( 'APG_Backup_Storage', false ) || ! function_exists( 'wp_delete_file' ) ) {
			return null;
		}
		return APG_Backup_Storage::dir( 'temp' ) . 'snapshot-' . self::safe( $this->id() ) . '-' . self::safe( $id ) . '.json';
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
		$this->destino->delete( 'snapshots/' . self::safe( $id ) . '.json' );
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
	 * @return string
	 */
	public static function readme( $encrypted ) {
		$db_en = $encrypted
			? "The database is encrypted with the passphrase of the backups (.sql.gz.crypt): to read it,\nrestore it from APG Backup Suite, or decrypt a file with \"wp apg-backup decrypt <file>\"."
			: "The database is plain SQL compressed with gzip: \"zcat structure.sql.gz *.sql.gz | mysql …\"\nrebuilds a table (structure first).";
		$db_es = $encrypted
			? "La base de datos va cifrada con la frase de las copias (.sql.gz.crypt): para leerla,\nrestáurala desde APG Backup Suite o descifra un archivo con «wp apg-backup decrypt <archivo>»."
			: "La base de datos es SQL comprimido con gzip: «zcat structure.sql.gz *.sql.gz | mysql …»\nreconstruye una tabla (primero la estructura).";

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
			. 'snapshots/  One JSON per backup: every file and table it had.' . "\n"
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
			. 'snapshots/  Un JSON por copia: todos sus archivos y tablas.' . "\n"
			. '' . "\n"
			. $db_es . "\n"
			. '' . "\n"
			. 'No cambies ni muevas nada a mano: las próximas copias cuentan con ello.' . "\n"
			. '' . "\n";
	}
}
