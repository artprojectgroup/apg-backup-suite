<?php
/**
 * Where every version of a destination is, looked up on disk.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Runs without WordPress too; what fails is reported as an exception.

/**
 * The same answers as APG_Backup_Repositorio::load_moves(), without holding them in memory.
 *
 * With the old backups of another plugin converted, a network of six websites had a million and
 * a half versions in more than three thousand journals: reading them in one go took an hour of
 * one step, with the other websites of the server waiting, and then did not fit in 512 MB.
 *
 * Here each step reads the journals it has time for. The file is a list of records of 16 bytes
 * (12 of the SHA-1 of "path|since" and 4 with the number of its answer), in segments sorted by
 * the hash; next to it, the .idx says where each segment starts, which answers there are and
 * which journals were read. A journal is written once and never changed, so the file is kept
 * from one job to the next and only the new ones are read.
 */
final class APG_Backup_Mapa implements ArrayAccess {

	const REGISTRO  = 16;
	const TANDA     = 50000; // Records held in memory before they are written.
	const SEGMENTOS = 8;     // More than these are merged into one.
	const FIRMA     = 8;     // Random bytes at the start: the .idx only goes with its own file.
	const EN_CACHE  = 64;    // Pieces of the file kept in memory.

	/**
	 * File.
	 *
	 * @var string
	 */
	private $file;

	/**
	 * What the .idx says.
	 *
	 * @var array
	 */
	private $idx = array();

	/**
	 * Number of each answer.
	 *
	 * @var array
	 */
	private $numbers = array();

	/**
	 * Pieces read: "segment-first byte" => bytes.
	 *
	 * @var array
	 */
	private $cache = array();

	/**
	 * Handle to read.
	 *
	 * @var resource|null
	 */
	private $handle = null;

	/**
	 * The last answer, array( key, answer ): isset() is always followed by the reading.
	 *
	 * @var array
	 */
	private $last = array( '', null );

	/**
	 * Opens the file, or starts it when there is none that can be used.
	 *
	 * @param string $file File.
	 * @param string $repo Repository.
	 */
	public function __construct( $file, $repo ) {
		$this->file = $file;
		$idx        = is_file( $file . '.idx' ) ? json_decode( (string) file_get_contents( $file . '.idx' ), true ) : null;
		clearstatcache( true, $file );
		if ( is_array( $idx ) && isset( $idx['repo'], $idx['firma'], $idx['size'] ) && $repo === $idx['repo'] && is_file( $file ) && filesize( $file ) >= $idx['size'] && bin2hex( (string) file_get_contents( $file, false, null, 0, self::FIRMA ) ) === $idx['firma'] ) {
			$this->idx = $idx;
			// In use: the cleaning of the working folder takes those of more than a day.
			@touch( $file );
			@touch( $file . '.idx' );
		} else {
			$this->reset( $repo );
		}
		$this->numbers = array_flip( $this->idx['answers'] );
	}

	/**
	 * Closes the file.
	 */
	public function __destruct() {
		$this->close();
	}

	/**
	 * Deletes the files of a map.
	 *
	 * @param string $file File.
	 * @return void
	 */
	public static function delete( $file ) {
		@unlink( $file );
		@unlink( $file . '.idx' );
	}

	/**
	 * Whether every journal the destination had the last time is in it.
	 *
	 * @return bool
	 */
	public function whole() {
		return ! empty( $this->idx['whole'] );
	}

	/**
	 * How many journals it has read.
	 *
	 * @return int
	 */
	public function count() {
		return count( $this->idx['read'] );
	}

	/**
	 * Reads the journals it does not have yet, at least one, until the deadline.
	 *
	 * @param APG_Backup_Repositorio $repo     Repository.
	 * @param float                  $deadline Deadline.
	 * @return bool Whether it is whole.
	 * @throws APG_Backup_Error When the destination does not answer or the disk is full.
	 */
	public function update( APG_Backup_Repositorio $repo, $deadline ) {
		$journals = $repo->journal_files();
		$there    = array();
		foreach ( $journals as $files ) {
			$there += array_flip( $files );
		}
		// The retention deletes the journals of a run all together, when no backup needs any of its
		// versions: that run no longer counts. Anything else that is missing, or one that comes
		// back, is a destination that is not the one read: from the start.
		$gone = array();
		foreach ( $this->idx['read'] as $name => $run ) {
			if ( ! isset( $there[ $name ] ) ) {
				$gone[ $run ] = true;
			}
		}
		if ( array_intersect_key( $gone, $journals ) || array_intersect_key( $this->idx['dead'], $journals ) ) {
			$this->reset( $repo->id() );
			$gone = array();
		}
		if ( $gone ) {
			$this->idx['dead'] += $gone;
			$this->idx['read']  = array_filter(
				$this->idx['read'],
				function ( $run ) use ( $gone ) {
					return ! isset( $gone[ $run ] );
				}
			);
		}

		$this->idx['whole'] = false;
		$this->last         = array( '', null );
		$rows               = array();
		$read               = array();
		$left               = false;
		foreach ( $journals as $run => $files ) {
			natsort( $files );
			foreach ( $files as $file ) {
				if ( isset( $this->idx['read'][ $file ] ) ) {
					continue;
				}
				if ( $read && microtime( true ) >= $deadline ) {
					$left = true;
					break 2;
				}
				foreach ( $repo->read_journal( $file ) as $entry ) {
					$this->put( $rows, substr( sha1( $entry[0] . '|' . $entry[1], true ), 0, 12 ), $this->number( $run . ( isset( $entry[2] ) ? '=' . $entry[2] : '' ) ) );
				}
				$read[ $file ] = (string) $run;
				if ( count( $rows ) >= self::TANDA ) {
					$this->append( $rows, $read );
					$rows = array();
				}
			}
		}
		$this->append( $rows, $read );
		if ( $left ) {
			$this->save();
			return false;
		}
		if ( count( $this->idx['segments'] ) > self::SEGMENTOS ) {
			$this->merge();
		}
		$this->idx['whole'] = true;
		$this->save();
		return true;
	}

	/**
	 * Whether a version was moved.
	 *
	 * @param string $key "path|since".
	 * @return bool
	 */
	#[\ReturnTypeWillChange]
	public function offsetExists( $key ) {
		return null !== $this->offsetGet( $key );
	}

	/**
	 * The run that moved a version, or "run=since" when another one is kept for it.
	 *
	 * @param string $key "path|since".
	 * @return string|null
	 */
	#[\ReturnTypeWillChange]
	public function offsetGet( $key ) {
		$key = (string) $key;
		if ( $key !== $this->last[0] ) {
			$hash  = substr( sha1( $key, true ), 0, 12 );
			$found = array();
			foreach ( array_keys( $this->idx['segments'] ) as $s ) {
				$piece = $this->piece( $s, ord( $hash[0] ) );
				$lo    = 0;
				$hi    = intdiv( strlen( $piece ), self::REGISTRO );
				while ( $lo < $hi ) {
					$mid = ( $lo + $hi ) >> 1;
					if ( strcmp( substr( $piece, $mid * self::REGISTRO, 12 ), $hash ) < 0 ) {
						$lo = $mid + 1;
					} else {
						$hi = $mid;
					}
				}
				if ( substr( $piece, $lo * self::REGISTRO, 12 ) === $hash ) {
					$n = unpack( 'N', $piece, $lo * self::REGISTRO + 12 );
					if ( ! isset( $this->idx['dead'][ strtok( $this->idx['answers'][ $n[1] ], '=' ) ] ) ) {
						$this->put( $found, $hash, $n[1] );
					}
				}
			}
			$this->last = array( $key, $found ? $this->idx['answers'][ reset( $found ) ] : null );
		}
		return $this->last[1];
	}

	/**
	 * Not written from outside.
	 *
	 * @param mixed $key   Key.
	 * @param mixed $value Value.
	 * @return void
	 * @throws LogicException Always.
	 */
	#[\ReturnTypeWillChange]
	public function offsetSet( $key, $value ) {
		throw new LogicException( 'The map is only read.' );
	}

	/**
	 * Not written from outside.
	 *
	 * @param mixed $key Key.
	 * @return void
	 * @throws LogicException Always.
	 */
	#[\ReturnTypeWillChange]
	public function offsetUnset( $key ) {
		throw new LogicException( 'The map is only read.' );
	}

	/**
	 * Starts from nothing.
	 *
	 * @param string $repo Repository.
	 * @return void
	 * @throws APG_Backup_Error When the disk refuses it.
	 */
	private function reset( $repo ) {
		$this->close();
		$firma = random_bytes( self::FIRMA );
		if ( self::FIRMA !== @file_put_contents( $this->file, $firma ) ) {
			throw new APG_Backup_Error( 'disk_write', 'A working file cannot be written: ' . basename( $this->file ), true );
		}
		$this->idx     = array(
			'repo'     => $repo,
			'firma'    => bin2hex( $firma ),
			'size'     => self::FIRMA,
			'segments' => array(), // Of each one: where it starts, and how many records until each first byte.
			'answers'  => array(),
			'read'     => array(), // Journal => run.
			'dead'     => array(), // Runs whose journals are gone.
			'whole'    => false,
		);
		$this->numbers = array();
	}

	/**
	 * The number of an answer.
	 *
	 * @param string $answer Answer.
	 * @return int
	 */
	private function number( $answer ) {
		if ( ! isset( $this->numbers[ $answer ] ) ) {
			$this->numbers[ $answer ] = count( $this->idx['answers'] );
			$this->idx['answers'][]   = $answer;
		}
		return $this->numbers[ $answer ];
	}

	/**
	 * Notes a record. Of two with the same key the one that says that another version is kept
	 * wins, and then that of the later run, as in APG_Backup_Repositorio::load_moves().
	 *
	 * @param array  $rows Records, changed in place: hash => number.
	 * @param string $hash Hash.
	 * @param int    $n    Number of the answer.
	 * @return void
	 */
	private function put( array &$rows, $hash, $n ) {
		if ( isset( $rows[ $hash ] ) && $rows[ $hash ] !== $n ) {
			$old = explode( '=', $this->idx['answers'][ $rows[ $hash ] ] );
			$new = explode( '=', $this->idx['answers'][ $n ] );
			if ( count( $old ) > count( $new ) || ( count( $old ) === count( $new ) && strcmp( $old[0], $new[0] ) > 0 ) ) {
				return;
			}
		}
		$rows[ $hash ] = $n;
	}

	/**
	 * Records as they are written, sorted, with how many there are until each first byte.
	 *
	 * @param array $rows  Records.
	 * @param array $until Counts, one more in place for each first byte.
	 * @return string
	 */
	private static function pack( array $rows, array &$until ) {
		ksort( $rows, SORT_STRING );
		$out   = '';
		$count = array_fill( 0, 256, 0 );
		foreach ( $rows as $hash => $n ) {
			$hash = (string) $hash;
			$out .= $hash . pack( 'N', $n );
			++$count[ ord( $hash[0] ) ];
		}
		$sum = 0;
		foreach ( $count as $c ) {
			$sum    += $c;
			$until[] = $sum;
		}
		return $out;
	}

	/**
	 * Writes a segment after what the .idx knows, whatever a step that died left there.
	 *
	 * @param array $rows Records.
	 * @param array $read Journals they come from.
	 * @return void
	 * @throws APG_Backup_Error When the disk is full.
	 */
	private function append( array $rows, array $read ) {
		if ( $rows ) {
			$this->close();
			$until = array();
			$data  = self::pack( $rows, $until );
			$size  = (int) $this->idx['size'];
			$h     = @fopen( $this->file, 'c+b' );
			$ok    = $h && ftruncate( $h, $size ) && 0 === fseek( $h, $size ) && strlen( $data ) === (int) fwrite( $h, $data ) && fflush( $h );
			if ( $h ) {
				fclose( $h );
			}
			if ( ! $ok ) {
				throw new APG_Backup_Error( 'disk_full', 'The list of where each version is cannot be written: the disk is full or over quota.' );
			}
			$this->idx['segments'][] = array( $size, $until );
			$this->idx['size']       = $size + strlen( $data );
		}
		$this->idx['read'] += $read;
	}

	/**
	 * Puts all the segments in one, a first byte at a time.
	 *
	 * @return void
	 * @throws APG_Backup_Error When the disk is full.
	 */
	private function merge() {
		$new   = $this->file . '.new';
		$firma = random_bytes( self::FIRMA );
		$h     = @fopen( $new, 'wb' );
		$ok    = $h && self::FIRMA === fwrite( $h, $firma );
		$until = array();
		$sum   = 0;
		for ( $b = 0; $ok && $b < 256; $b++ ) {
			$rows = array();
			foreach ( array_keys( $this->idx['segments'] ) as $s ) {
				$piece = $this->piece( $s, $b, false );
				$len   = strlen( $piece );
				for ( $at = 0; $at < $len; $at += self::REGISTRO ) {
					$n = unpack( 'N', $piece, $at + 12 );
					$this->put( $rows, substr( $piece, $at, 12 ), $n[1] );
				}
			}
			$none    = array();
			$data    = self::pack( $rows, $none );
			$ok      = '' === $data || strlen( $data ) === (int) fwrite( $h, $data );
			$sum    += count( $rows );
			$until[] = $sum;
		}
		if ( $h ) {
			$ok = fflush( $h ) && $ok;
			fclose( $h );
		}
		$this->close();
		if ( ! $ok || ! @rename( $new, $this->file ) ) {
			@unlink( $new );
			throw new APG_Backup_Error( 'disk_full', 'The list of where each version is cannot be written: the disk is full or over quota.' );
		}
		$this->idx['firma']    = bin2hex( $firma );
		$this->idx['segments'] = array( array( self::FIRMA, $until ) );
		$this->idx['size']     = self::FIRMA + $sum * self::REGISTRO;
	}

	/**
	 * Saves the .idx.
	 *
	 * @return void
	 * @throws APG_Backup_Error When the disk is full.
	 */
	private function save() {
		$json = (string) json_encode( $this->idx, JSON_UNESCAPED_SLASHES );
		if ( '' === $json || strlen( $json ) !== @file_put_contents( $this->file . '.idx.new', $json ) || ! @rename( $this->file . '.idx.new', $this->file . '.idx' ) ) {
			@unlink( $this->file . '.idx.new' );
			throw new APG_Backup_Error( 'disk_full', 'The list of where each version is cannot be written: the disk is full or over quota.' );
		}
	}

	/**
	 * The records of a segment whose hash starts with a byte.
	 *
	 * @param int  $s    Segment.
	 * @param int  $b    Byte.
	 * @param bool $keep Whether it stays in memory for the next ones.
	 * @return string
	 * @throws APG_Backup_Error When the file is not whole.
	 */
	private function piece( $s, $b, $keep = true ) {
		$id = $s . '-' . $b;
		if ( isset( $this->cache[ $id ] ) ) {
			return $this->cache[ $id ];
		}
		list( $start, $until ) = $this->idx['segments'][ $s ];
		$from                  = $b ? $until[ $b - 1 ] : 0;
		$len                   = ( $until[ $b ] - $from ) * self::REGISTRO;
		$data                  = '';
		if ( $len ) {
			if ( ! $this->handle ) {
				$this->handle = @fopen( $this->file, 'rb' );
			}
			if ( $this->handle && 0 === fseek( $this->handle, $start + $from * self::REGISTRO ) ) {
				$data = (string) stream_get_contents( $this->handle, $len );
			}
			if ( strlen( $data ) !== $len ) {
				// Never "not moved": a version would be looked for where it no longer is.
				self::delete( $this->file );
				throw new APG_Backup_Error( 'work_lost', 'The list of where each version is was not whole: it is made again.', true );
			}
		}
		if ( $keep ) {
			if ( count( $this->cache ) >= self::EN_CACHE ) {
				$this->cache = array();
			}
			$this->cache[ $id ] = $data;
		}
		return $data;
	}

	/**
	 * Closes the handle and forgets what was read.
	 *
	 * @return void
	 */
	private function close() {
		if ( $this->handle ) {
			fclose( $this->handle );
		}
		$this->handle = null;
		$this->cache  = array();
		$this->last   = array( '', null );
	}
}
