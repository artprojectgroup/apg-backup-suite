<?php
/**
 * Phase of a backup: the files.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Goes through the list of files and keeps the mirror of the destination equal to the website
 * (D-024): every file is under files/ as it is, readable without the plugin.
 *
 * A file with the size and date the catalogue knows is not read. One with the same size and
 * another date is read here, and with the same content the version on the destination stays: a
 * plugin updated or installed again changes the date of all its files, and in a real website three
 * out of four versions of the histories were the same as the file they were replaced with. Any
 * other is uploaded whole, across requests when it is big, after the version it replaces is moved
 * to the history of this run (APG_Backup_Espejo). Every file becomes a line of the manifest of the run:
 *
 *     [ path, size, mtime, permissions, sha1, run that uploaded it ]
 *     [ path, 0, mtime, "d" ]                 a folder
 *     [ path, 0, mtime, "l", target ]         a link
 *
 * Once the whole list is gone through, what the mirror has and the website no longer has is
 * moved to the history too: only when this run walked every folder of the website.
 */
final class APG_Backup_Fase_Archivos implements APG_Backup_Fase {

	/**
	 * Lines of the list looked up in the catalogue at once.
	 */
	const LOTE = 200;

	/**
	 * Files up to this size get their SHA-1 in the manifest (to verify them); a bigger one would
	 * take more than a step to read twice.
	 */
	const HASH_HASTA = 268435456;

	/**
	 * What goes together to a destination that takes many files at once: files up to this size,
	 * and as many as this and these bytes in all.
	 */
	const JUNTOS_HASTA = 2097152;
	const JUNTOS       = 100;
	const JUNTOS_BYTES = 16777216;

	/**
	 * Seconds after which the batches go back to the runner, which saves what is done: the screen
	 * moves on, a cancellation is seen and a request that dies repeats less. Without it the screen
	 * showed the same number for the whole step, a minute, as if the backup had stopped.
	 */
	const RESPIRO = 5;

	/**
	 * Files uploaded one by one that are noted in the catalogue together, and seconds they wait at
	 * most: a write in the database for each one is most of the work of a first backup.
	 */
	const APUNTES      = 100;
	const APUNTES_CADA = 2;

	/**
	 * Scanner of the roots of this job, to find each file.
	 *
	 * @var APG_Backup_Escaner|null
	 */
	private $escaner = null;

	/**
	 * Roots of this job (those of a conversion), or null for those of the website.
	 *
	 * @var array|null
	 */
	private $state_roots = null;

	/**
	 * Files uploaded and not noted yet in the catalogue.
	 *
	 * @var array
	 */
	private $notes = array();

	/**
	 * When the last ones were noted.
	 *
	 * @var float
	 */
	private $noted = 0.0;

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 */
	public function run( array &$state, $deadline ) {
		if ( 'db' === $state['what'] ) {
			return true;
		}
		$this->state_roots = isset( $state['roots'] ) ? (array) $state['roots'] : null;

		$espejo = new APG_Backup_Espejo( APG_Backup_Destinos::of_job( $state ), $state );
		try {
			return $this->work( $espejo, $state, $deadline );
		} finally {
			$this->save_notes( $espejo );
		}
	}

	/**
	 * Notes in the catalogue the files uploaded one by one.
	 *
	 * @param APG_Backup_Espejo $espejo Mirror.
	 * @return void
	 * @throws APG_Backup_Error When it cannot be written.
	 */
	private function save_notes( APG_Backup_Espejo $espejo ) {
		$rows        = $this->notes;
		$this->notes = array();
		$this->noted = microtime( true );
		if ( $rows ) {
			$espejo->note( $rows );
		}
	}

	/**
	 * Works until the deadline.
	 *
	 * @param APG_Backup_Espejo $espejo   Mirror.
	 * @param array             $state    State.
	 * @param float             $deadline Deadline.
	 * @return bool
	 */
	private function work( APG_Backup_Espejo $espejo, array &$state, $deadline ) {

		if ( ! isset( $state['files'] ) ) {
			$state['files'] = array(
				'offset'  => 0,
				'queue'   => array(),
				'current' => null,
				'ended'   => false,
				'swept'   => ! self::whole( $state ),
				'found'   => 0,
			);
		}
		$f     = &$state['files'];
		$start = microtime( true );

		while ( microtime( true ) < $deadline ) {
			if ( $f['current'] ) {
				if ( ! $this->upload_current( $f['current'], $espejo, $state, $deadline ) ) {
					return false; // What the upload noted is saved before going on with it.
				}
				$f['current'] = null;
				continue;
			}
			if ( $f['queue'] ) {
				if ( empty( $f['alone'] ) && $espejo->batches() ) {
					if ( $this->upload_together( $espejo, $state, $deadline ) ) {
						if ( microtime( true ) - $start > self::RESPIRO ) {
							return false;
						}
						continue;
					}
					if ( microtime( true ) >= $deadline ) {
						return false; // No time left to send any: the next step does.
					}
					// None went up, or only big ones are left: the rest of the queue goes one by
					// one, instead of sending a whole batch again for each of them.
					$f['alone'] = count( $f['queue'] );
				}
				$f['alone'] = empty( $f['alone'] ) ? 0 : $f['alone'] - 1;
				$this->start_upload( array_shift( $f['queue'] ), $state );
				continue;
			}
			if ( ! $f['ended'] ) {
				$this->next_batch( $state, $espejo );
				continue;
			}
			$this->save_notes( $espejo );
			if ( ! $f['swept'] ) {
				if ( ! $this->marked( $state, $espejo ) ) {
					continue;
				}
				$f['swept'] = $espejo->sweep( 'files/', $deadline ) && $espejo->sweep( 'extra/', $deadline );
				continue;
			}
			$espejo->flush();
			APG_Backup_Log::add(
				'info',
				'Files stored',
				array(
					'read'     => $state['stats']['files_read'],
					'uploaded' => $state['stats']['objects_new'],
					'bytes'    => $state['stats']['bytes_new'],
					'moved'    => isset( $state['stats']['moved'] ) ? $state['stats']['moved'] : 0,
				),
				$state['run']
			);
			return true;
		}
		return false;
	}

	/**
	 * Whether this run goes through every folder of the website, so that what it does not find
	 * was deleted: not a backup of some paths (before an update), nor one without some parts.
	 *
	 * @param array $state State.
	 * @return bool
	 */
	private static function whole( array $state ) {
		if ( ! empty( $state['args']['only'] ) || ! empty( $state['args']['convert'] ) ) {
			return false;
		}
		$parts = isset( $state['parts'] ) ? (array) $state['parts'] : APG_Backup_Destinos::PARTES;
		return ! array_diff( array( 'uploads', 'plugins', 'themes', 'rest' ), $parts );
	}

	/**
	 * Marks in the catalogue the files this run found, so that those left are the deleted ones. Only
	 * when some was deleted: with as many files in the mirror as this run found, they are the same,
	 * and nothing is written. Marking them always wrote again one row per file in every backup,
	 * 300,000 in a big website, although nothing had changed.
	 *
	 * @param array             $state  State.
	 * @param APG_Backup_Espejo $espejo Mirror.
	 * @return bool Whether it is finished.
	 * @throws APG_Backup_Error When the list is gone.
	 */
	private function marked( array &$state, APG_Backup_Espejo $espejo ) {
		$f = &$state['files'];
		if ( ! isset( $f['mark'] ) ) {
			// Without the count (a backup that began with an older version), they are marked.
			$f['mark'] = isset( $f['found'] ) && APG_Backup_Catalogo::count_files( $state['repo'] ) === $f['found'] ? -1 : 0;
			if ( $f['mark'] < 0 ) {
				$f['swept'] = true;
				return false;
			}
		}
		if ( $f['mark'] < 0 ) {
			return true;
		}
		list( $lines, $bytes ) = self::lines( $state, $f['mark'] );
		if ( ! $lines ) {
			$f['mark'] = -1;
			return true;
		}
		$found = array();
		foreach ( $lines as $l ) {
			if ( $l && 'd' !== $l[3] && 'l' !== $l[3] ) {
				$found[ APG_Backup_Repositorio::file_path( $l[0] ) ] = '';
			}
		}
		$espejo->same( $found );
		$f['mark'] += $bytes;
		return false;
	}

	/**
	 * Some lines of the list of the website.
	 *
	 * @param array $state  State.
	 * @param int   $offset Where they begin.
	 * @return array array( lines, null those damaged; bytes they take ).
	 * @throws APG_Backup_Error When the list is gone.
	 */
	private static function lines( array $state, $offset ) {
		$handle = is_file( $state['work']['list'] ) ? fopen( $state['work']['list'], 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Working file.
		if ( ! $handle ) {
			throw new APG_Backup_Error( 'work_lost', 'The working files of the backup are gone.' );
		}
		fseek( $handle, $offset );
		$lines = array();
		$bytes = 0;
		while ( count( $lines ) < self::LOTE ) {
			$line = fgets( $handle );
			if ( false === $line ) {
				break;
			}
			$bytes  += strlen( $line );
			$parts   = explode( "\t", rtrim( $line, "\n" ) );
			$lines[] = 4 === count( $parts ) ? $parts : null;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Working file.
		return array( $lines, $bytes );
	}

	/**
	 * Takes the next lines of the list: unchanged files go straight to the manifest, the others
	 * wait in the queue, once the versions they replace are moved to the history.
	 *
	 * @param array             $state  State.
	 * @param APG_Backup_Espejo $espejo Mirror.
	 * @return void
	 * @throws APG_Backup_Error When the list is gone.
	 */
	private function next_batch( array &$state, APG_Backup_Espejo $espejo ) {
		$f = &$state['files'];
		$this->save_notes( $espejo );
		list( $lines, $bytes ) = self::lines( $state, $f['offset'] );
		if ( ! $lines ) {
			$f['ended'] = true;
			return;
		}

		$remotes = array();
		foreach ( $lines as $l ) {
			if ( $l && 'd' !== $l[3] && 'l' !== $l[3] ) {
				$remotes[ $l[0] ] = APG_Backup_Repositorio::file_path( $l[0] );
			}
		}
		$known   = $espejo->known( array_values( $remotes ) );
		$retire  = array();
		$queue   = array();
		$lines_m = array();
		$touched = array();
		foreach ( $lines as $l ) {
			if ( ! $l ) {
				continue;
			}
			list( $path, $size, $mtime, $perms ) = $l;
			$size                                = (int) $size;
			$mtime                               = (int) $mtime;
			if ( 'd' === $perms ) {
				$lines_m[] = array( $path, 0, $mtime, 'd' );
				continue;
			}
			if ( 'l' === $perms ) {
				$lines_m[] = array( $path, 0, $mtime, 'l', ( function_exists( 'readlink' ) ? (string) @readlink( $this->absolute( $path ) ) : '' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A link that vanished keeps no target.
				continue;
			}
			$remote = $remotes[ $path ];
			$before = isset( $known[ $remote ] ) ? $known[ $remote ] : null;
			// Going backwards (a conversion) the dates of the old files say nothing: each one is
			// compared by its SHA-1 when it is read.
			if ( $before && ! $espejo->backward() && $before[0] === $size && $before[1] === $mtime ) {
				$lines_m[] = array( $path, $size, $mtime, $perms, $before[2], $before[3] );
				continue;
			}
			if ( $before && ! $espejo->backward() && $size > 0 && $before[0] === $size && '' !== $before[2] ) {
				if ( $size > self::JUNTOS_HASTA ) {
					// It takes a while to read: in its turn, and only then the one it replaces moves.
					$queue[] = array( $path, $size, $mtime, $perms, $before[3] );
					continue;
				}
				if ( $this->same_content( $path, $size, $mtime, $before[2] ) ) {
					$lines_m[] = array( $path, $size, $mtime, $perms, $before[2], $before[3] );
					$touched[] = array( $remote, $size, $mtime, $before[2], $before[3], $state['run'], $before[5] );
					continue;
				}
			}
			if ( $before ) {
				$retire[ $remote ] = $before[3];
			}
			$queue[] = array( $path, $size, $mtime, $perms );
		}

		// Everything this batch decided is done before the list moves on: a request that dies
		// in the middle repeats the batch, and each of these steps can be repeated.
		$espejo->retire( $retire );
		if ( $touched ) {
			$espejo->note( $touched );
		}
		foreach ( $lines_m as $line ) {
			$this->manifest( $state, $line );
		}
		$f['queue']   = $queue;
		$f['offset'] += $bytes;
	}

	/**
	 * Whether a file with another date has the content the catalogue knows.
	 *
	 * @param string $path  Path of the backup.
	 * @param int    $size  Size listed.
	 * @param int    $mtime Date listed.
	 * @param string $hash  SHA-1 known.
	 * @return bool
	 */
	private function same_content( $path, $size, $mtime, $hash ) {
		$abs = $this->absolute( $path );
		return $abs && is_file( $abs ) && is_readable( $abs ) && sha1_file( $abs ) === $hash && $this->unchanged( $abs, $size, $mtime );
	}

	/**
	 * Uploads together the small files of the queue. They leave the queue once they are up and in
	 * the manifest, never before: what fails stays in it.
	 *
	 * @param APG_Backup_Espejo $espejo   Mirror.
	 * @param array             $state    State.
	 * @param float             $deadline Deadline.
	 * @return bool Whether any of them left the queue. If not, the next one goes on its own, which
	 *              either goes up or says why it cannot.
	 * @throws APG_Backup_Error When the destination fails.
	 */
	private function upload_together( APG_Backup_Espejo $espejo, array &$state, $deadline ) {
		$files = array();
		$lines = array();
		$bytes = 0;
		foreach ( $state['files']['queue'] as $i => $line ) {
			$size = (int) $line[1];
			// A name that is not UTF-8 cannot be written in the list of the batch, and would spoil it.
			if ( $size < 1 || $size > self::JUNTOS_HASTA || ! preg_match( '//u', $line[0] ) ) {
				continue;
			}
			if ( count( $files ) >= self::JUNTOS || $bytes + $size > self::JUNTOS_BYTES ) {
				break;
			}
			$abs = $this->absolute( $line[0] );
			clearstatcache( true, (string) $abs );
			// Gone or changed since it was listed: on its own, which knows what to do.
			if ( ! $abs || ! is_file( $abs ) || ! is_readable( $abs ) || (int) filesize( $abs ) !== $size ) {
				continue;
			}
			$remote           = APG_Backup_Repositorio::file_path( $line[0] );
			$files[ $remote ] = $abs;
			$lines[ $remote ] = array( $i, $line, (string) sha1_file( $abs ) );
			$bytes           += $size;
		}
		if ( count( $files ) < 2 ) {
			return false;
		}

		$done = $espejo->upload_many( $files, $deadline );
		$rows = array();
		foreach ( $done as $remote => $sent ) {
			list( $i, $line, $hash )             = $lines[ $remote ];
			list( $path, $size, $mtime, $perms ) = $line;
			$same                                = $this->unchanged( $files[ $remote ], (int) $size, (int) $mtime ) && $sent === (int) $size;
			// What is on the destination is what the restore reads: its size, not the listed one.
			$rows[] = array( $remote, $sent, $same ? (int) $mtime : 0, $same ? $hash : '', $state['run'], $state['run'] );
			$this->manifest( $state, array( $path, $sent, (int) $mtime, $perms, $same ? $hash : '', $state['run'] ) );
			++$state['stats']['files_read'];
			$state['stats']['bytes_read'] += $sent;
			unset( $state['files']['queue'][ $i ] );
		}
		$state['files']['queue'] = array_values( $state['files']['queue'] );
		if ( $rows ) {
			$espejo->note( $rows );
		}
		return (bool) $done;
	}

	/**
	 * Whether a file is still as it was listed.
	 *
	 * @param string $abs   File.
	 * @param int    $size  Size listed.
	 * @param int    $mtime Date listed.
	 * @return bool
	 */
	private function unchanged( $abs, $size, $mtime ) {
		clearstatcache( true, $abs );
		return (int) @filemtime( $abs ) === $mtime && (int) @filesize( $abs ) === $size; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Gone: taken as changed.
	}

	/**
	 * Makes a file of the queue the one being uploaded.
	 *
	 * @param array $line  array( path, size, mtime, permissions ).
	 * @param array $state State.
	 * @return void
	 */
	private function start_upload( array $line, array &$state ) {
		++$state['stats']['files_read'];
		$state['files']['current'] = array(
			'path'   => $line[0],
			'size'   => (int) $line[1],
			'mtime'  => (int) $line[2],
			'perms'  => $line[3],
			'remote' => APG_Backup_Repositorio::file_path( $line[0] ),
			'hash'   => null,
			'before' => isset( $line[4] ) ? (string) $line[4] : '',
			'up'     => array(),
		);
	}

	/**
	 * Uploads the current file until the deadline.
	 *
	 * @param array             $c        Current file, changed in place.
	 * @param APG_Backup_Espejo $espejo   Mirror.
	 * @param array             $state    State.
	 * @param float             $deadline Deadline.
	 * @return bool Whether it is finished (up, or gone from the website).
	 */
	private function upload_current( array &$c, APG_Backup_Espejo $espejo, array &$state, $deadline ) {
		$abs = $this->absolute( $c['path'] );
		if ( ! $abs || ! is_file( $abs ) || ! is_readable( $abs ) ) {
			// Deleted since it was listed: it is not in this backup.
			APG_Backup_Log::add( 'debug', 'File gone before being read', array( 'path' => $c['path'] ), $state['run'] );
			return true;
		}
		APG_Backup_Http::trace( 'file: ' . $c['path'], $c['size'] > MB_IN_BYTES );
		if ( null === $c['hash'] ) {
			$c['hash'] = $c['size'] <= self::HASH_HASTA ? (string) sha1_file( $abs ) : '';
			// The same as the version the later backup has: an old backup keeps that one.
			if ( $espejo->backward() && '' !== $c['hash'] ) {
				$known  = $espejo->known( array( $c['remote'] ) );
				$before = isset( $known[ $c['remote'] ] ) ? $known[ $c['remote'] ] : null;
				if ( $before && $before[0] === $c['size'] && $before[2] === $c['hash'] ) {
					$espejo->same( array( $c['remote'] => $before[3] ) );
					$this->manifest( $state, array( $c['path'], $c['size'], $c['mtime'], $c['perms'], $c['hash'], $before[3] ) );
					return true;
				}
			}
			// With another date and the same size: the same content stays as it is, and with another
			// one the version it replaces moves now.
			if ( ! empty( $c['before'] ) ) {
				$known  = $espejo->known( array( $c['remote'] ) );
				$before = isset( $known[ $c['remote'] ] ) ? $known[ $c['remote'] ] : null;
				if ( $before && $before[3] === $c['before'] && '' !== $c['hash'] && $before[2] === $c['hash'] && $this->unchanged( $abs, $c['size'], $c['mtime'] ) ) {
					$espejo->note( array( array( $c['remote'], $c['size'], $c['mtime'], $c['hash'], $before[3], $state['run'], $before[5] ) ) );
					$this->manifest( $state, array( $c['path'], $c['size'], $c['mtime'], $c['perms'], $c['hash'], $before[3] ) );
					return true;
				}
				$espejo->retire( array( $c['remote'] => $c['before'] ) );
			}
		}
		if ( ! $espejo->upload( $abs, $c['remote'], $c['up'], $deadline ) ) {
			return false;
		}
		$state['stats']['bytes_read'] += $c['size'];

		// Changed while it was uploaded: what went up is not what the size and date say, so the
		// next backup sends it again (the catalogue keeps no date it could match).
		clearstatcache( true, $abs );
		$mtime = (int) @filemtime( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Gone: taken as changed.
		$size  = (int) @filesize( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Gone: taken as changed.
		$same  = $mtime === $c['mtime'] && $size === $c['size'];
		if ( ! $same ) {
			// What is on the destination is what the restore reads: its size, not the listed one.
			$up        = $espejo->repo()->destino()->size( $espejo->where( $c['remote'] ) );
			$c['size'] = null === $up ? $size : (int) $up;
		}
		$this->notes[] = array( $c['remote'], $c['size'], $same ? $c['mtime'] : 0, $same ? $c['hash'] : '', $state['run'], $state['run'] );
		// Going backwards, each one is written in the state of the conversion.
		if ( $espejo->backward() || count( $this->notes ) >= self::APUNTES || microtime( true ) - $this->noted > self::APUNTES_CADA ) {
			$this->save_notes( $espejo );
		}
		$this->manifest( $state, array( $c['path'], $c['size'], $c['mtime'], $c['perms'], $same ? $c['hash'] : '', $state['run'] ) );
		return true;
	}

	/**
	 * Adds a line to the manifest of the run.
	 *
	 * @param array $state State.
	 * @param array $line  Line.
	 * @return void
	 * @throws APG_Backup_Error When the disk is full.
	 */
	private function manifest( array &$state, array $line ) {
		if ( isset( $state['files']['found'] ) && 'd' !== $line[3] && 'l' !== $line[3] ) {
			++$state['files']['found'];
		}
		$text = wp_json_encode( $line ) . "\n";
		if ( strlen( $text ) !== (int) file_put_contents( $state['work']['files'], $text, FILE_APPEND ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Working file.
			throw new APG_Backup_Error( 'disk_full', 'The list of the backup cannot be written whole (disk full or over quota).' );
		}
	}

	/**
	 * Absolute path of a path of the backup.
	 *
	 * @param string $path Path.
	 * @return string|null
	 */
	private function absolute( $path ) {
		if ( null === $this->escaner ) {
			$this->escaner = new APG_Backup_Escaner( APG_Backup_Fuentes::roots_of( $this->state_roots ) );
		}
		return $this->escaner->absolute( $path );
	}
}
