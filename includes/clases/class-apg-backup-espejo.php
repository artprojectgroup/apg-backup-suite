<?php
/**
 * Writer of the mirror of a run.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * What the phases of a backup use to change the mirror of a destination (D-024): files/ and
 * database/ hold the last version of everything; before a version is replaced or deleted, it is
 * moved to history/<run>/ under the same path.
 *
 * The order is what makes it safe at any point where a request dies:
 *
 * 1. The journal (journal/<run>-<n>.json) says which versions this run is about to move, and the
 *    catalogue notes the same. A version the journal names and that is still in the mirror is
 *    found there anyway (APG_Backup_Repositorio::read_version()).
 * 2. The versions are moved, on the server of the destination itself.
 * 3. The catalogue forgets them in the mirror; the new versions are uploaded and noted.
 *
 * A version this run put itself is in no snapshot yet: it is replaced in place, never moved.
 *
 * A conversion of an old backup goes backwards ($state['back']): the mirror is never touched.
 * What the old backup has the same as the backup after it (the one it is compared with) is that
 * very version, which the retention then keeps for the old backup too; what it has different is
 * uploaded to a history of its own, history/<run>-old/, named in its journals like any move.
 */
final class APG_Backup_Espejo {

	/**
	 * Repository.
	 *
	 * @var APG_Backup_Repositorio
	 */
	private $repo;

	/**
	 * State of the run.
	 *
	 * @var array
	 */
	private $state;

	/**
	 * Builds the writer.
	 *
	 * @param APG_Backup_Repositorio $repo  Repository.
	 * @param array                  $state State of the run (by reference).
	 */
	public function __construct( APG_Backup_Repositorio $repo, array &$state ) {
		$this->repo  = $repo;
		$this->state = &$state;
	}

	/**
	 * Repository.
	 *
	 * @return APG_Backup_Repositorio
	 */
	public function repo() {
		return $this->repo;
	}

	/**
	 * Moves to the history of this run the versions that earlier runs put at some paths, before
	 * they are replaced or because they were deleted from the website.
	 *
	 * @param array $entries Path on the destination => run that put the version there.
	 * @return void
	 * @throws APG_Backup_Error When the destination fails.
	 */
	public function retire( array $entries ) {
		if ( ! $entries || $this->backward() ) {
			return;
		}
		$run   = (string) $this->state['run'];
		$known = APG_Backup_Catalogo::mirror( $this->state['repo'], array_map( 'strval', array_keys( $entries ) ) );
		$moves = array();
		foreach ( $entries as $remote => $since ) {
			if ( (string) $since !== $run ) {
				$row     = isset( $known[ $remote ] ) ? $known[ $remote ] : null;
				$moves[] = array( (string) $remote, (string) $since, $row ? $row[0] : 0, $row ? $row[2] : '', $row ? $row[5] : (string) $since );
			}
		}
		if ( $moves ) {
			$journal = array();
			foreach ( $moves as $move ) {
				$journal[] = array( $move[0], $move[1] );
			}
			// The number is the time, never a counter of the state: a request that dies after
			// writing a journal and before saving its state must not write over it later.
			$this->repo->write_journal( $run, (int) floor( microtime( true ) * 1000 ), $journal );
			APG_Backup_Catalogo::add_moves( $this->state['repo'], $run, $moves );
			$destino = $this->repo->destino();
			foreach ( $moves as $move ) {
				// False: already moved by a request that died before saving its state.
				$destino->move( $move[0], APG_Backup_Repositorio::history_path( $move[0], $run ) );
			}
			self::count( $this->state, 'moved', count( $moves ) );
		}
		APG_Backup_Catalogo::forget_mirror( $this->state['repo'], array_map( 'strval', array_keys( $entries ) ) );
	}

	/**
	 * Uploads a local file to the mirror, resuming where the last call stopped.
	 *
	 * @param string $local    Local file.
	 * @param string $remote   Path on the destination.
	 * @param array  $up       State of the upload, changed in place. Empty on the first call.
	 * @param float  $deadline Deadline.
	 * @return bool Whether it is up.
	 * @throws APG_Backup_Error When the destination fails.
	 */
	public function upload( $local, $remote, array &$up, $deadline ) {
		$done = $this->repo->destino()->put( $local, $this->where( $remote ), $up, $deadline );
		if ( $done ) {
			self::count( $this->state, 'objects_new', 1 );
			self::count( $this->state, 'bytes_new', (int) @filesize( $local ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A file gone counts nothing.
		}
		return $done;
	}

	/**
	 * Whether the destination can take many small files together. Never in a conversion, whose
	 * files are compared one by one with those of the later backup.
	 *
	 * @return bool
	 */
	public function batches() {
		return ! $this->backward() && method_exists( $this->repo->destino(), 'put_many' );
	}

	/**
	 * Uploads many small files to the mirror together.
	 *
	 * @param array $files    Path on the destination => local file.
	 * @param float $deadline Deadline.
	 * @return array Path on the destination => bytes uploaded. Those missing did not go up.
	 * @throws APG_Backup_Error When the destination fails.
	 */
	public function upload_many( array $files, $deadline ) {
		$done = $this->repo->destino()->put_many( $files, $deadline );
		self::count( $this->state, 'objects_new', count( $done ) );
		self::count( $this->state, 'bytes_new', array_sum( $done ) );
		return $done;
	}

	/**
	 * Writes a small piece in one go.
	 *
	 * @param string $content Content.
	 * @param string $remote  Path on the destination.
	 * @return void
	 * @throws APG_Backup_Error When the destination fails.
	 */
	public function upload_contents( $content, $remote ) {
		$this->repo->destino()->put_contents( $content, $this->where( $remote ) );
		self::count( $this->state, 'objects_new', 1 );
		self::count( $this->state, 'bytes_new', strlen( $content ) );
	}

	/**
	 * Moves to the history what a run did not find under a folder of the mirror: deleted from
	 * the website. Only after a run that went through the whole of that folder.
	 *
	 * @param string $prefix   Folder on the destination (files/, database/).
	 * @param float  $deadline Deadline.
	 * @return bool Whether nothing is left.
	 * @throws APG_Backup_Error When the destination fails.
	 */
	public function sweep( $prefix, $deadline ) {
		while ( microtime( true ) < $deadline ) {
			$gone = APG_Backup_Catalogo::unseen( $this->state['repo'], $prefix, $this->state['run'], 200 );
			if ( ! $gone ) {
				return true;
			}
			$this->retire( $gone );
			self::count( $this->state, 'deleted', count( $gone ) );
		}
		return false;
	}

	/**
	 * Whether this run is a conversion that goes backwards.
	 *
	 * @return bool
	 */
	public function backward() {
		return ! empty( $this->state['back'] );
	}

	/**
	 * Where a new version of a path goes: the mirror, or the history of a conversion.
	 *
	 * @param string $remote Path in the mirror.
	 * @return string
	 */
	public function where( $remote ) {
		return $this->backward() ? APG_Backup_Repositorio::history_path( $remote, $this->state['back']['history'] ) : $remote;
	}

	/**
	 * What is known of some paths: in the mirror, or, going backwards, in the backup the
	 * conversion is compared with.
	 *
	 * @param array $remotes Paths in the mirror.
	 * @return array Path => array( size, mtime, hash, since, seen, reach ).
	 */
	public function known( array $remotes ) {
		$from = $this->backward() && '' !== $this->state['back']['lookup'] ? $this->state['back']['lookup'] : $this->state['repo'];
		return APG_Backup_Catalogo::mirror( $from, $remotes );
	}

	/**
	 * Versions this run keeps as they are: found by the run in the mirror, or, going backwards,
	 * had by the old backup too.
	 *
	 * @param array $entries Path in the mirror => run that put the version there.
	 * @return void
	 */
	public function same( array $entries ) {
		if ( ! $entries ) {
			return;
		}
		if ( $this->backward() ) {
			APG_Backup_Catalogo::extend_reach( $this->state['repo'], $entries, $this->state['run'] );
			return;
		}
		APG_Backup_Catalogo::seen( $this->state['repo'], array_map( 'strval', array_keys( $entries ) ), $this->state['run'] );
	}

	/**
	 * Notes versions this run uploaded: in the catalogue of the mirror, or, going backwards, as
	 * moves to the history of the conversion, with their journal.
	 *
	 * @param array $rows List of array( remote, size, mtime, hash, since, seen ).
	 * @return void
	 * @throws APG_Backup_Error When it cannot be written.
	 */
	public function note( array $rows ) {
		if ( ! $this->backward() ) {
			APG_Backup_Catalogo::save_mirror( $this->state['repo'], $rows );
			return;
		}
		$moves = array();
		foreach ( $rows as $r ) {
			$moves[] = array( $r[0], $r[4], $r[1], $r[3], $r[4] );
			$this->state['back']['pending'][ $r[0] . '|' . $r[4] ] = array( $r[0], $r[4] );
		}
		APG_Backup_Catalogo::add_moves( $this->state['repo'], $this->state['back']['history'], $moves );
		if ( count( $this->state['back']['pending'] ) >= 500 ) {
			$this->flush();
		}
	}

	/**
	 * Writes the journal of what a conversion uploaded and has not written yet. Before the
	 * snapshot, which is the only thing that reads them.
	 *
	 * @return void
	 * @throws APG_Backup_Error When the destination fails.
	 */
	public function flush() {
		if ( ! $this->backward() || empty( $this->state['back']['pending'] ) ) {
			return;
		}
		$this->repo->write_journal( $this->state['back']['history'], (int) floor( microtime( true ) * 1000 ), array_values( $this->state['back']['pending'] ) );
		$this->state['back']['pending'] = array();
	}

	/**
	 * Adds to a counter of the run.
	 *
	 * @param array  $state State.
	 * @param string $key   Counter.
	 * @param int    $n     How much.
	 * @return void
	 */
	public static function count( array &$state, $key, $n ) {
		if ( ! isset( $state['stats'][ $key ] ) ) {
			$state['stats'][ $key ] = 0;
		}
		$state['stats'][ $key ] += (int) $n;
	}
}
