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
