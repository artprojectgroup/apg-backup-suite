<?php
/**
 * Destination: FTP and FTPS (explicit TLS).
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * A folder of an FTP server: a NAS (QNAP, Synology), a hosting account, any FTP service.
 *
 * Uploads resume: a file goes up as "name.part" and is renamed when whole; if a request ends in
 * the middle, the next one asks the server how much of the .part it has and goes on from there
 * (REST + STOR), so a pack of tens of megabytes never needs one long request. Some servers refuse
 * to resume an upload (ProFTPD without AllowStoreRestart, the FTP of some NAS): then the file is
 * sent whole in one request, which for a pack is seconds on any normal line.
 *
 * Uses the FTP extension of PHP. FTPS is explicit TLS (AUTH TLS on port 21), the mode of QNAP,
 * Synology and most servers; implicit FTPS (port 990) is not available in PHP.
 */
final class APG_Backup_Destino_Ftp implements APG_Backup_Destino {

	/**
	 * Configuration.
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Connection, opened on first use.
	 *
	 * @var resource|\FTP\Connection|null
	 */
	private $conn = null;

	/**
	 * The error of a server that did not answer, thrown again without asking it.
	 *
	 * @var APG_Backup_Error|null
	 */
	private $refused = null;

	/**
	 * Folders known to exist on the server, as keys. A mirror sends thousands of small files into
	 * a few hundred folders, and over a slow line each question to the server costs more than the
	 * file itself: a folder is checked once per instance. Folders are never removed by this class,
	 * so what is here stays true across reconnections.
	 *
	 * @var array
	 */
	private $dirs = array();

	/**
	 * Whether the certificate of the server was checked (see check_certificate()).
	 *
	 * @var bool
	 */
	private $checked = false;

	/**
	 * Builds the destination.
	 *
	 * @param array $config {
	 *     @type string $host     Server.
	 *     @type int    $port     Port. Default 21.
	 *     @type string $user     User.
	 *     @type string $password Password.
	 *     @type string $path     Folder on the server.
	 *     @type bool   $tls      Explicit TLS (FTPS). Default true.
	 *     @type bool   $tls_unchecked Accept a certificate that cannot be checked (self-signed).
	 *                                 Default false.
	 *     @type bool   $passive  Passive mode. Default true.
	 * }
	 * @throws APG_Backup_Error When the FTP extension is missing or the server is not set.
	 */
	public function __construct( array $config ) {
		if ( ! function_exists( 'ftp_connect' ) ) {
			throw new APG_Backup_Error( 'no_ftp', 'The FTP extension of PHP is not available on this server.' );
		}
		if ( empty( $config['host'] ) ) {
			throw new APG_Backup_Error( 'destination_config', 'The FTP server is missing.' );
		}
		$this->config = array_merge(
			array(
				'port'          => 21,
				'user'          => 'anonymous',
				'password'      => '',
				'path'          => '',
				'tls'           => true,
				'tls_unchecked' => false,
				'passive'       => true,
			),
			$config
		);
	}

	/**
	 * Closes the connection.
	 */
	public function __destruct() {
		$this->disconnect();
	}

	/**
	 * Opens the connection.
	 *
	 * @return resource|\FTP\Connection
	 * @throws APG_Backup_Error When it cannot.
	 */
	private function conn() {
		if ( null !== $this->conn ) {
			return $this->conn;
		}
		// A server that did not answer is not asked again by this instance: a test, or a step
		// that cleans up after a failure, would wait the whole timeout once more for each
		// question, and the host cuts the request (Kinsta at 60 seconds, seen on a real site)
		// before the error is shown.
		if ( null !== $this->refused ) {
			throw $this->refused;
		}
		try {
			return $this->open();
		} catch ( APG_Backup_Error $e ) {
			if ( 'destination_unreachable' === $e->codigo() ) {
				$this->refused = $e;
			}
			throw $e;
		}
	}

	/**
	 * Opens the connection (conn() keeps it, and keeps a refusal).
	 *
	 * @return mixed
	 * @throws APG_Backup_Error When it cannot.
	 */
	private function open() {
		$c       = $this->config;
		$connect = ! empty( $c['tls'] ) ? 'ftp_ssl_connect' : 'ftp_connect';
		if ( ! function_exists( $connect ) ) {
			throw new APG_Backup_Error( 'no_ftps', 'This server cannot open FTPS connections (PHP without OpenSSL in its FTP extension).' );
		}
		if ( ! empty( $c['tls'] ) && empty( $c['tls_unchecked'] ) ) {
			$this->check_certificate();
		}
		$conn = @$connect( $c['host'], (int) $c['port'], 30 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
		if ( ! $conn ) {
			throw new APG_Backup_Error( 'destination_unreachable', 'The FTP server does not answer: ' . $c['host'] . ':' . $c['port'], true );
		}
		if ( ! @ftp_login( $conn, (string) $c['user'], (string) $c['password'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
			@ftp_close( $conn ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Closing.
			throw new APG_Backup_Error( 'destination_login', 'The FTP server refused the user or the password.' );
		}
		// The same 30 seconds for every command and transfer, not only for connecting.
		@ftp_set_option( $conn, FTP_TIMEOUT_SEC, 30 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not available everywhere.
		ftp_pasv( $conn, ! empty( $c['passive'] ) );
		// Behind NAT the server may announce its private address for passive mode: use the one
		// we connected to.
		if ( defined( 'FTP_USEPASVADDRESS' ) ) {
			@ftp_set_option( $conn, FTP_USEPASVADDRESS, false ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not available everywhere.
		}
		// Some servers (a QNAP behind NAT, seen on a real site) let the first data connection of
		// every session time out and take the next ones. Every step of a job is a new session, and
		// 30 seconds lost on each one left no time for the work. A short listing goes first, with a
		// short wait, so that whatever happens to it costs a few seconds at most.
		@ftp_set_option( $conn, FTP_TIMEOUT_SEC, self::WARMUP_SECONDS ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not available everywhere.
		@ftp_nlist( $conn, '/' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Only to open the way: its result does not matter.
		@ftp_set_option( $conn, FTP_TIMEOUT_SEC, 30 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not available everywhere.
		error_clear_last();
		$this->conn = $conn;
		return $conn;
	}

	/**
	 * Checks the certificate of the server once per instance. The FTP extension of PHP encrypts
	 * with whatever certificate it is shown: before it connects, the same server is asked for
	 * TLS on a connection of our own (AUTH TLS, as the extension does) that checks the
	 * certificate and its name against the certificates of the system, and nothing is sent to a
	 * server that fails. A NAS with a certificate of its own is accepted only with
	 * tls_unchecked.
	 *
	 * @return void
	 * @throws APG_Backup_Error When the server does not answer, has no FTPS or its certificate
	 *                          cannot be checked.
	 */
	private function check_certificate() {
		if ( $this->checked ) {
			return;
		}
		$c       = $this->config;
		$context = stream_context_create(
			array(
				'ssl' => array(
					'verify_peer'       => true,
					'verify_peer_name'  => true,
					'peer_name'         => (string) $c['host'],
					'allow_self_signed' => false,
					'SNI_enabled'       => true,
				),
			)
		);
		$socket  = @stream_socket_client( 'tcp://' . $c['host'] . ':' . (int) $c['port'], $errno, $errstr, 30, STREAM_CLIENT_CONNECT, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
		if ( ! $socket ) {
			throw new APG_Backup_Error( 'destination_unreachable', 'The FTP server does not answer: ' . $c['host'] . ':' . $c['port'], true );
		}
		stream_set_timeout( $socket, 30 );
		// The code of a reply, after its lines when it has several ("220-…" up to "220 …").
		$reply = static function () use ( $socket ) {
			$first = fgets( $socket, 2048 );
			if ( false === $first ) {
				return '';
			}
			if ( isset( $first[3] ) && '-' === $first[3] ) {
				$end = substr( $first, 0, 3 ) . ' ';
				do {
					$line = fgets( $socket, 2048 );
				} while ( false !== $line && 0 !== strpos( $line, $end ) );
			}
			return substr( $first, 0, 3 );
		};
		try {
			if ( '220' !== $reply() ) {
				throw new APG_Backup_Error( 'destination_unreachable', 'The FTP server does not answer: ' . $c['host'] . ':' . $c['port'], true );
			}
			fwrite( $socket, "AUTH TLS\r\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- A socket.
			if ( '234' !== $reply() ) {
				throw new APG_Backup_Error( 'ftps_missing', 'The FTP server does not offer FTPS (AUTH TLS).' );
			}
			if ( true !== @stream_socket_enable_crypto( $socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
				throw new APG_Backup_Error( 'ftps_certificate', 'The certificate of the FTP server cannot be checked: ' . $c['host'] );
			}
			fwrite( $socket, "QUIT\r\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- A socket.
		} finally {
			fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A socket.
		}
		$this->checked = true;
	}

	/**
	 * Closes the connection (also to stop a transfer midway).
	 *
	 * @return void
	 */
	private function disconnect() {
		if ( null !== $this->conn ) {
			@ftp_close( $this->conn ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Closing.
			$this->conn = null;
		}
	}

	/**
	 * Attempts of an operation that opens a data connection. Behind a router, in active mode,
	 * the server has to open that connection back to the website, and on some networks it fails
	 * now and then ("No route to host"): each failure is tried again on a fresh connection.
	 */
	const DATA_ATTEMPTS = 3;

	/**
	 * Seconds the first data connection of a session may take (see conn()).
	 */
	const WARMUP_SECONDS = 6;

	/**
	 * Bytes read past the end of a range to let its transfer finish instead of cutting it.
	 */
	const SLACK = 1048576;

	/**
	 * Whether this server answered NLST but not MLSD.
	 *
	 * @var bool
	 */
	private $no_mlsd = false;

	/**
	 * Runs an operation that opens a data connection, again on a fresh connection when it fails.
	 *
	 * @param callable $op Gets the connection; returns false when it failed.
	 * @return mixed What the operation returned, or false when every attempt failed.
	 */
	private function with_data( callable $op ) {
		for ( $i = 1; ; $i++ ) {
			error_clear_last();
			$ret = $op( $this->conn() );
			if ( false !== $ret || $i >= self::DATA_ATTEMPTS ) {
				return $ret;
			}
			// Some servers (a QNAP behind NAT, seen on a real site) fail the first data connection
			// of every session and take the next ones: the second try stays on the same connection.
			// Only the last one starts a new session, in case this one is stuck.
			if ( $i >= self::DATA_ATTEMPTS - 1 ) {
				$this->disconnect();
			}
			usleep( 300000 );
		}
	}

	/**
	 * What the server or PHP said about the last failure, for the error message.
	 *
	 * @return string " (reason)" or "".
	 */
	private static function reason() {
		$e = error_get_last();
		return $e ? ' (' . preg_replace( '/^ftp_\w+\(\): /', '', (string) $e['message'] ) . ')' : '';
	}

	/**
	 * Size of a file on the server. PHP answers -1 for a file that is not there and also when the
	 * connection was cut: taken for the same, a cut made a file of a backup «missing». The server
	 * is asked whether it is still there, and the question goes again on a new connection.
	 *
	 * @param string $path Path on the server.
	 * @return int -1 when it does not exist.
	 * @throws APG_Backup_Error When the server does not answer.
	 */
	private function size_of( $path ) {
		for ( $i = 1; $i <= 2; $i++ ) {
			$conn = $this->conn();
			$size = (int) @ftp_size( $conn, $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- -1 when it does not exist.
			if ( $size >= 0 || ! function_exists( 'ftp_raw' ) ) {
				return $size;
			}
			$reply = (array) @ftp_raw( $conn, 'NOOP' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Nothing comes back from a closed connection.
			$last  = (string) end( $reply );
			if ( preg_match( '/^[1-5]\d\d/', $last ) && 0 !== strpos( $last, '421' ) ) {
				return -1;
			}
			$this->disconnect();
		}
		throw new APG_Backup_Error( 'destination_unreachable', 'The FTP server closes the connection: ' . $this->config['host'] . ':' . $this->config['port'], true );
	}

	/**
	 * Path on the server of a relative path.
	 *
	 * @param string $remote Relative path.
	 * @return string
	 * @throws APG_Backup_Error When it tries to leave the folder.
	 */
	private function abs( $remote ) {
		$remote = ltrim( str_replace( '\\', '/', (string) $remote ), '/' );
		if ( preg_match( '#(^|/)\.\.(/|$)#', $remote ) ) {
			throw new APG_Backup_Error( 'bad_path', 'Path outside the destination: ' . $remote );
		}
		$base = trim( str_replace( '\\', '/', (string) $this->config['path'] ), '/' );
		return '/' . ( '' === $base ? '' : $base . '/' ) . $remote;
	}

	/**
	 * Creates the folders of a path.
	 *
	 * @param string $dir Folder on the server.
	 * @return void
	 */
	private function mkdirs( $dir ) {
		$dir = '/' . trim( $dir, '/' );
		if ( '/' === $dir || isset( $this->dirs[ $dir ] ) ) {
			return;
		}
		$conn = $this->conn();
		// Every path used here is absolute, so the working folder left behind does not matter.
		// The usual cases cost one question: the folder is there, or only its last level is not.
		if ( ! @ftp_chdir( $conn, $dir ) && ! @ftp_mkdir( $conn, $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing levels: created next.
			$path = '';
			foreach ( array_filter( explode( '/', trim( $dir, '/' ) ), 'strlen' ) as $part ) {
				$path .= '/' . $part;
				if ( ! isset( $this->dirs[ $path ] ) && ! @ftp_chdir( $conn, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing folder: created next.
					@ftp_mkdir( $conn, $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checked by the next transfer.
				}
				$this->dirs[ $path ] = true;
			}
		}
		for ( $path = $dir; '/' !== $path && '.' !== $path && '' !== $path; $path = dirname( $path ) ) {
			$this->dirs[ $path ] = true;
		}
	}

	/** {@inheritDoc} */
	public function test() {
		$probe = '.apg-backup-test-' . bin2hex( random_bytes( 4 ) );
		try {
			$this->put_contents( 'ok', $probe );
			$read = $this->get_contents( $probe );
		} finally {
			// Also when the test fails midway: neither the probe nor its .part stay on the server.
			foreach ( array( $probe, $probe . '.part' ) as $leftover ) {
				try {
					$this->delete( $leftover );
				} catch ( APG_Backup_Error $e ) {
					unset( $e ); // The test reports its own failure.
				}
			}
		}
		if ( 'ok' !== $read ) {
			throw new APG_Backup_Error( 'destination_write', 'The FTP folder cannot be written and read back.' );
		}
	}

	/** {@inheritDoc} */
	public function put( $local, $remote, array &$state, $deadline ) {
		$conn   = $this->conn();
		$target = $this->abs( $remote );
		$part   = $target . '.part';
		clearstatcache( true, $local ); // Its size now: it may have changed since this request looked at it.
		$total  = filesize( $local );

		if ( empty( $state['started'] ) ) {
			// A leftover .part of another run is not deleted first: an upload from the start
			// overwrites it. Only if the server refuses that is it deleted (see the upload below).
			$this->mkdirs( dirname( $target ) );
			$state['started'] = true;
			$state['at']      = 0;
			$offset           = 0;
		} else {
			$offset = max( 0, $this->size_of( $part ) );
			$conn   = $this->conn();
			// Some servers delete what a cut upload left, or do not say its size: a big file then
			// began again at every step and never got there. Twice without gaining a byte, and it
			// goes whole. Where it is also tells the runner that a long upload does move on.
			$state['lost'] = $offset > ( isset( $state['at'] ) ? (int) $state['at'] : -1 ) ? 0 : ( isset( $state['lost'] ) ? (int) $state['lost'] : 0 ) + 1;
			$state['at']   = $offset;
			if ( $state['lost'] >= 2 && $offset < $total ) {
				$state['no_resume'] = true;
			}
		}

		if ( ! empty( $state['no_resume'] ) && $offset > 0 ) {
			@ftp_delete( $conn, $part ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Starts again whole.
			$offset = 0;
		}

		// An empty file is sent too: with nothing to transfer the .part would never exist and the
		// size check below would fail forever.
		if ( $offset < $total || 0 === $total ) {
			$handle = fopen( $local, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local file.
			fseek( $handle, $offset );
			$ret = $this->with_data(
				function ( $c ) use ( $part, $handle, $offset, &$conn ) {
					$conn = $c;
					fseek( $handle, $offset );
					$r = @ftp_nb_fput( $c, $part, $handle, FTP_BINARY, $offset ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checked below.
					if ( FTP_FAILED === $r && 0 === $offset ) {
						@ftp_delete( $c, $part ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A leftover the server would not overwrite, if any.
						return false;
					}
					return $r;
				}
			);
			$ret = false === $ret ? FTP_FAILED : $ret;
			if ( FTP_FAILED === $ret && $offset > 0 ) {
				// The server does not resume uploads: from now on, whole files. Not at once: the
				// caller saves that first, or a request cut during the whole upload forgets it and
				// the next one asks to resume again, for ever.
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local file.
				$this->disconnect();
				$state['no_resume'] = true;
				return false;
			}
			// Without resume, the transfer cannot stop at the deadline.
			$limit = empty( $state['no_resume'] ) ? $deadline : microtime( true ) + 600;
			while ( FTP_MOREDATA === $ret && microtime( true ) < $limit ) {
				$ret = @ftp_nb_continue( $conn ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A connection cut is FTP_FAILED, handled below.
			}
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local file.

			if ( FTP_MOREDATA === $ret ) {
				// Out of time: drop the connection; the next call resumes from what arrived.
				$this->disconnect();
				return false;
			}
			if ( FTP_FINISHED !== $ret ) {
				$this->disconnect();
				throw new APG_Backup_Error( 'destination_write', 'The upload to the FTP server failed: ' . $remote . self::reason(), true );
			}
		}

		$size = $this->size_of( $part );
		if ( $size !== $total ) {
			if ( $size > $total ) {
				// More than the file has (it got smaller while it was being sent, or the server
				// adds a resumed upload to what it had): no try could ever fix that. From the
				// start, and the second time whole, without resuming.
				@ftp_delete( $this->conn(), $part ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An upload from the start overwrites it anyway.
				$state = empty( $state['over'] ) ? array( 'over' => true ) : array(
					'over'      => true,
					'no_resume' => true,
				);
			}
			throw new APG_Backup_Error( 'upload_incomplete', 'The file arrived incomplete to the FTP server: ' . $remote, true );
		}
		if ( ! $this->replace( $part, $target ) ) {
			throw new APG_Backup_Error( 'destination_write', 'The file cannot be renamed on the FTP server: ' . $remote, true );
		}
		return true;
	}

	/**
	 * Renames a file over another. Most servers replace the target on their own, so the rename is
	 * tried first; the target is deleted only when the server refuses, and then tried again.
	 *
	 * @param string $from Path on the server.
	 * @param string $to   Path on the server.
	 * @return bool
	 */
	private function replace( $from, $to ) {
		$conn = $this->conn();
		if ( @ftp_rename( $conn, $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Tried again below.
			return true;
		}
		@ftp_delete( $conn, $to ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checked by the rename.
		return @ftp_rename( $conn, $from, $to ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported by the caller.
	}

	/** {@inheritDoc} */
	public function put_contents( $content, $remote ) {
		// tempnam() may be disabled by the host (then it does not exist, PHP 8): a name of our own.
		$tmp = function_exists( 'tempnam' ) ? tempnam( sys_get_temp_dir(), 'apgb' ) : rtrim( sys_get_temp_dir(), '/\\' ) . '/apgb' . bin2hex( random_bytes( 6 ) );
		file_put_contents( $tmp, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary file.
		$state = array();
		try {
			while ( ! $this->put( $tmp, $remote, $state, microtime( true ) + 120 ) ) {
				continue;
			}
		} finally {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Temporary file.
		}
	}

	/** {@inheritDoc} */
	public function get_contents( $remote ) {
		$path = $this->abs( $remote );
		if ( $this->size_of( $path ) < 0 ) {
			return null;
		}
		$mem = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A stream in memory.
		$got = $this->with_data(
			function ( $c ) use ( $mem, $path ) {
				ftruncate( $mem, 0 );
				rewind( $mem );
				return @ftp_fget( $c, $mem, $path, FTP_BINARY ) ? true : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
			}
		);
		if ( ! $got ) {
			fclose( $mem ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Memory.
			throw new APG_Backup_Error( 'destination_read', 'The file cannot be read from the FTP server: ' . $remote . self::reason(), true );
		}
		rewind( $mem );
		$data = (string) stream_get_contents( $mem );
		fclose( $mem ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Memory.
		return $data;
	}

	/** {@inheritDoc} */
	public function get_range( $remote, $offset, $length ) {
		$conn = $this->conn();
		$path = $this->abs( $remote );
		if ( $offset < 0 ) {
			$size   = (int) @ftp_size( $conn, $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checked below.
			$offset = max( 0, $size + $offset );
		}

		// Where a resumed download lands in the local stream depends on PHP: from 8.3 at $offset (the
		// gap is kept on disk by php://temp, not in memory), up to 8.2 at its start. Measured with
		// 7.4, 8.2, 8.3, 8.4 and 8.5 against the same server.
		$why = '';
		$mem = fopen( 'php://temp/maxmemory:1048576', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A stream in memory.
		$ret = $this->with_data(
			function ( $c ) use ( $mem, $path, $offset, &$conn, &$why ) {
				$conn = $c;
				ftruncate( $mem, 0 );
				rewind( $mem );
				$r = @ftp_nb_fget( $c, $mem, $path, FTP_BINARY, (int) $offset ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
				if ( FTP_FAILED !== $r ) {
					return $r;
				}
				$why = self::reason();
				try {
					return $this->size_of( $path ) < 0 ? 'gone' : false;
				} catch ( APG_Backup_Error $e ) {
					return false; // The connection was cut: tried again on a new one.
				}
			}
		);
		// Not there, said by the server itself: neither tried again nor a new session for the next
		// file. A test with thousands of files missing took hours that way (seen on real sites),
		// at several seconds each, and the backups waited for it.
		if ( 'gone' === $ret ) {
			fclose( $mem ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Memory.
			throw new APG_Backup_Error( 'destination_read', 'The file cannot be read from the FTP server: ' . $remote . $why, true );
		}
		$ret = false === $ret ? FTP_FAILED : $ret;
		// With what was asked for already here, the transfer is still let finish if little is left
		// (a whole file read to its end, which is how a restore and its test read): cutting it
		// means a new session for the next read, and some servers (a QNAP behind NAT, seen on a
		// real site) let the first data connection of every session time out. That cost six
		// seconds on every file of the test of a restore.
		while ( FTP_MOREDATA === $ret && ftell( $mem ) - ( PHP_VERSION_ID >= 80300 ? $offset : 0 ) < $length + self::SLACK ) {
			$ret = @ftp_nb_continue( $conn ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A connection cut is FTP_FAILED, handled below.
		}
		$start = PHP_VERSION_ID >= 80300 && ftell( $mem ) >= $offset ? (int) $offset : 0;
		$got   = ftell( $mem ) - $start >= $length;
		if ( FTP_FAILED === $ret && ! $got ) {
			fclose( $mem ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Memory.
			$this->disconnect();
			throw new APG_Backup_Error( 'destination_read', 'The file cannot be read from the FTP server: ' . $remote . self::reason(), true );
		}
		if ( FTP_FINISHED !== $ret ) {
			// Got what was asked for: the rest of the transfer (or a server that fails it after
			// sending it all) is cut by closing the connection.
			$this->disconnect();
		}
		fseek( $mem, $start );
		$data = (string) fread( $mem, $length ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Memory.
		fclose( $mem ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Memory.
		return $data;
	}

	/** {@inheritDoc} */
	public function download( $remote, $local ) {
		$path = $this->abs( $remote );
		$got  = $this->with_data(
			function ( $c ) use ( $local, $path ) {
				return @ftp_get( $c, $local, $path, FTP_BINARY ) ? true : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
			}
		);
		if ( ! $got ) {
			throw new APG_Backup_Error( 'destination_read', 'The file cannot be read from the FTP server: ' . $remote . self::reason(), true );
		}
	}

	/** {@inheritDoc} */
	public function size( $remote ) {
		$size = $this->size_of( $this->abs( $remote ) );
		return $size < 0 ? null : $size;
	}

	/** {@inheritDoc} */
	public function listing( $dir ) {
		$base  = rtrim( $this->abs( $dir ), '/' );
		$root  = rtrim( $this->abs( '' ), '/' );
		$files = array();
		$stack = array( $base );

		while ( $stack ) {
			$current = array_pop( $stack );
			$items   = function_exists( 'ftp_mlsd' ) && ! $this->no_mlsd ? $this->with_data(
				function ( $c ) use ( $current ) {
					return @ftp_mlsd( $c, $current ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not every server has MLSD.
				}
			) : false;
			$conn    = $this->conn();

			if ( is_array( $items ) ) {
				foreach ( $items as $item ) {
					if ( in_array( $item['name'], array( '.', '..' ), true ) || in_array( $item['type'], array( 'cdir', 'pdir' ), true ) ) {
						continue;
					}
					$path = $current . '/' . $item['name'];
					if ( 'dir' === $item['type'] ) {
						$stack[] = $path;
					} elseif ( '.part' !== substr( $item['name'], -5 ) ) {
						$files[] = ltrim( substr( $path, strlen( $root ) ), '/' );
					}
				}
				continue;
			}

			// Without MLSD: a name whose size is -1 is a folder.
			$names = $this->with_data(
				function ( $c ) use ( $current ) {
					return @ftp_nlist( $c, $current ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checked below.
				}
			);
			$conn  = $this->conn();
			if ( false === $names ) {
				// A folder that is not there is empty. One that is there but cannot be listed is an
				// error, never an empty folder: the list of the backups depends on it.
				if ( ! @ftp_chdir( $conn, $current ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing folder.
					continue;
				}
				@ftp_chdir( $conn, '/' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Back to the root.
				throw new APG_Backup_Error( 'destination_read', 'The folder cannot be listed on the FTP server: ' . ltrim( substr( $current, strlen( $root ) ), '/' ) . self::reason(), true );
			}
			// MLSD failed and NLST did not: this server has no MLSD, do not try it again.
			$this->no_mlsd = true;
			foreach ( $names as $name ) {
				$name = basename( $name );
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				$path = $current . '/' . $name;
				if ( @ftp_size( $conn, $path ) < 0 ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- See above.
					$stack[] = $path;
				} elseif ( '.part' !== substr( $name, -5 ) ) {
					$files[] = ltrim( substr( $path, strlen( $root ) ), '/' );
				}
			}
		}
		sort( $files );
		return $files;
	}

	/** {@inheritDoc} */
	public function delete( $remote ) {
		$path = $this->abs( $remote );
		if ( $this->size_of( $path ) >= 0 && ! @ftp_delete( $this->conn(), $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
			throw new APG_Backup_Error( 'destination_write', 'The file cannot be deleted from the FTP server: ' . $remote, true );
		}
	}

	/** {@inheritDoc} */
	public function move( $from, $to ) {
		$source = $this->abs( $from );
		$target = $this->abs( $to );
		if ( $this->size_of( $source ) < 0 ) {
			return false;
		}
		$this->mkdirs( dirname( $target ) );
		if ( ! $this->replace( $source, $target ) ) {
			throw new APG_Backup_Error( 'destination_write', 'The file cannot be moved on the FTP server: ' . $from . self::reason(), true );
		}
		return true;
	}
}
