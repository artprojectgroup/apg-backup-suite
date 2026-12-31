<?php
/**
 * HTTP client of the engine.
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * The cloud destinations speak HTTP. The engine also runs without WordPress (the emergency
 * restorer), so it cannot use wp_remote_request(): this is a small client over cURL, with the
 * certificates of the system checked, a timeout on every request and the body sent from a string
 * or from a part of a file (uploads never load a whole pack in memory twice).
 *
 * Every failure of the network, a 429 and a 5xx are temporary errors: the runner retries them.
 */
final class APG_Backup_Http {

	/**
	 * User agent.
	 */
	const AGENTE = 'APG-Backup-Suite';

	/**
	 * Who wants to know what is being done, a callable( text, whether to note it now ), or null: a process that crashes
	 * leaves no error, and the last thing said here tells where it was.
	 *
	 * @var callable|null
	 */
	public static $rastro = null;

	/**
	 * Says what is about to be done.
	 *
	 * @param string $where What, in English.
	 * @param bool   $now   Whether it is something that may crash the process. False for the small
	 *                      things done by the thousand, which are noted once a second at most.
	 * @return void
	 */
	public static function trace( $where, $now = true ) {
		if ( self::$rastro ) {
			call_user_func( self::$rastro, $where, $now );
		}
	}

	/**
	 * Sends a request.
	 *
	 * @param string $method  Method.
	 * @param string $url     Address.
	 * @param array  $headers Header => value.
	 * @param string $body    Body, or array( 'file' => local path ) to send a file from the disk
	 *                        without loading it in memory.
	 * @param int    $timeout Seconds.
	 * @param array  $options {
	 *     @type string $resolve A line of CURLOPT_RESOLVE ("host:port:ip"): the connection goes to
	 *                           that address, already checked, without asking the name again.
	 * }
	 * @return array {
	 *     @type int    $status  HTTP status.
	 *     @type array  $headers Header (lower case) => value.
	 *     @type string $body    Body.
	 * }
	 * @throws APG_Backup_Error When the request cannot be made.
	 */
	public static function request( $method, $url, array $headers = array(), $body = '', $timeout = 120, array $options = array() ) {
		if ( ! function_exists( 'curl_init' ) ) {
			throw new APG_Backup_Error( 'no_curl', 'The cURL extension of PHP is not available on this server.' );
		}

		$file = is_array( $body ) && isset( $body['file'] ) ? (string) $body['file'] : null;
		if ( null !== $file ) {
			$body = '';
		}
		$out    = array();
		$handle = curl_init( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- Runs without WordPress too.
		foreach ( $headers as $name => $value ) {
			$out[] = $name . ': ' . $value;
		}
		if ( '' !== $body && ! isset( $headers['Content-Length'] ) ) {
			$out[] = 'Content-Length: ' . strlen( $body );
		}
		// cURL labels any body as a form (application/x-www-form-urlencoded) unless told otherwise,
		// and some servers then parse it as a form and lose it: binary data says what it is.
		if ( '' !== $body && ! isset( $headers['Content-Type'] ) ) {
			$out[] = 'Content-Type: application/octet-stream';
		}
		// Without "Expect: 100-continue": some servers (and proxies of NAS) drop the body after it.
		$out[] = 'Expect:';

		$received = array();
		curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- See above.
			$handle,
			array(
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_HTTPHEADER     => $out,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => (int) $timeout,
				CURLOPT_CONNECTTIMEOUT => 20,
				CURLOPT_USERAGENT      => self::AGENTE,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_NOBODY         => 'HEAD' === $method,
				CURLOPT_HEADERFUNCTION => function ( $curl, $line ) use ( &$received ) {
					$parts = explode( ':', $line, 2 );
					if ( 2 === count( $parts ) ) {
						$received[ strtolower( trim( $parts[0] ) ) ] = trim( $parts[1] );
					}
					return strlen( $line );
				},
			)
		);
		if ( '' !== $body ) {
			curl_setopt( $handle, CURLOPT_POSTFIELDS, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- See above.
		}
		if ( ! empty( $options['resolve'] ) ) {
			curl_setopt( $handle, CURLOPT_RESOLVE, array( (string) $options['resolve'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- See above.
		}
		$in = null;
		if ( null !== $file ) {
			$in = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local file, read as it is sent.
			if ( ! $in ) {
				throw new APG_Backup_Error( 'work_lost', 'The file to send cannot be read: ' . basename( $file ) );
			}
			curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- See above.
				$handle,
				array(
					CURLOPT_UPLOAD     => true,
					CURLOPT_INFILE     => $in,
					CURLOPT_INFILESIZE => (int) filesize( $file ),
				)
			);
		}

		$data  = curl_exec( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- See above.
		$error = curl_error( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- See above.
		if ( $in ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
		}
		$code = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- See above.
		if ( PHP_VERSION_ID < 80000 ) {
			curl_close( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- See above.
		}

		if ( false === $data ) {
			throw new APG_Backup_Error( 'destination_unreachable', 'The destination does not answer: ' . $error, true );
		}
		if ( 429 === $code || $code >= 500 ) {
			throw new APG_Backup_Error( 'destination_busy', 'The destination is busy (' . $code . ').', true );
		}

		return array(
			'status'  => $code,
			'headers' => $received,
			'body'    => (string) $data,
		);
	}

	/**
	 * Makes several requests at once, reusing the connections from one call to the next.
	 *
	 * Nothing is thrown for a request that fails: it comes back with its status (0 when there was
	 * no answer), and whoever asked decides. Each request is built when its turn comes, so only
	 * the bodies being sent are in memory.
	 *
	 * @param array    $keys     Keys of the requests.
	 * @param callable $build    Gives the request of a key: array( method, url, headers, body ), or
	 *                           null to skip it.
	 * @param int      $at_once  Most requests at the same time.
	 * @param float    $deadline microtime( true ) after which no more requests start.
	 * @param int      $timeout  Seconds of each request.
	 * @return array Key => array( status, body ). Without those skipped or not started.
	 */
	public static function many( array $keys, $build, $at_once, $deadline, $timeout = 120 ) {
		if ( ! function_exists( 'curl_multi_init' ) || ! function_exists( 'curl_multi_exec' ) ) {
			return array();
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Runs without WordPress too.
		static $multi = null;
		if ( null === $multi ) {
			$multi = curl_multi_init();
		}
		$out     = array();
		$running = array();
		$stop    = false;
		while ( $running || ( $keys && ! $stop ) ) {
			while ( $keys && ! $stop && count( $running ) < $at_once ) {
				if ( microtime( true ) >= $deadline ) {
					$stop = true;
					break;
				}
				$key     = array_shift( $keys );
				$request = call_user_func( $build, $key );
				if ( ! $request ) {
					continue;
				}
				list( $method, $url, $headers, $body ) = $request;
				// As in request(): the length and the type said, and no "100-continue".
				$lines = array( 'Content-Length: ' . strlen( $body ), 'Expect:' );
				foreach ( $headers as $name => $value ) {
					$lines[] = $name . ': ' . $value;
				}
				$handle = curl_init( $url );
				curl_setopt_array(
					$handle,
					array(
						CURLOPT_CUSTOMREQUEST  => $method,
						CURLOPT_HTTPHEADER     => $lines,
						CURLOPT_POSTFIELDS     => $body,
						CURLOPT_RETURNTRANSFER => true,
						CURLOPT_TIMEOUT        => (int) $timeout,
						// A connection for each, not all of them mixed in one of HTTP/2: PHP died
						// without an error in the first batch to Dropbox on a LiteSpeed server
						// (23/12/2026), and this is the part that no other request here uses.
						CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
						CURLOPT_CONNECTTIMEOUT => 20,
						CURLOPT_USERAGENT      => self::AGENTE,
						CURLOPT_SSL_VERIFYPEER => true,
						CURLOPT_SSL_VERIFYHOST => 2,
						CURLOPT_FOLLOWLOCATION => false,
					)
				);
				curl_multi_add_handle( $multi, $handle );
				$running[] = array( $handle, $key );
			}
			if ( ! $running ) {
				break;
			}

			do {
				$state = curl_multi_exec( $multi, $active );
			} while ( CURLM_CALL_MULTI_PERFORM === $state );
			$ended = false;
			while ( $info = curl_multi_info_read( $multi ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition,WordPress.CodeAnalysis.AssignmentInCondition -- Queue of messages.
				foreach ( $running as $i => $r ) {
					if ( $r[0] !== $info['handle'] ) {
						continue;
					}
					$status = CURLE_OK === $info['result'] ? (int) curl_getinfo( $r[0], CURLINFO_RESPONSE_CODE ) : 0;
					// Told to slow down, or no answer: no more requests in this call.
					if ( 0 === $status || 429 === $status || $status >= 500 ) {
						$stop = true;
					}
					$out[ $r[1] ] = array(
						'status' => $status,
						'body'   => (string) curl_multi_getcontent( $r[0] ),
					);
					curl_multi_remove_handle( $multi, $r[0] );
					if ( PHP_VERSION_ID < 80000 ) {
						curl_close( $r[0] );
					}
					unset( $running[ $i ] );
					$ended = true;
				}
			}
			if ( CURLM_OK !== $state ) {
				// The engine of cURL itself failed: what was on its way counts as not done.
				foreach ( $running as $r ) {
					curl_multi_remove_handle( $multi, $r[0] );
				}
				$multi = null;
				break;
			}
			if ( ! $ended && $running && -1 === curl_multi_select( $multi, 1.0 ) ) {
				usleep( 20000 );
			}
		}
		// phpcs:enable
		return $out;
	}

	/**
	 * A part of a local file.
	 *
	 * @param string $file   File.
	 * @param int    $offset First byte.
	 * @param int    $length Bytes.
	 * @return string
	 * @throws APG_Backup_Error When it cannot be read.
	 */
	public static function piece( $file, $offset, $length ) {
		$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local file.
		if ( ! $handle ) {
			throw new APG_Backup_Error( 'disk_read', 'The file cannot be read: ' . $file, true );
		}
		fseek( $handle, $offset );
		$data = (string) fread( $handle, $length ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Local file.
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local file.
		return $data;
	}

	/**
	 * Encodes a path for a URL, segment by segment.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function path( $path ) {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}
}
