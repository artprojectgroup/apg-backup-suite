<?php
/**
 * Destination: Dropbox.
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * The folder of the app in Dropbox (Apps/APG Backup Suite): the app only sees its own folder.
 *
 * Packs go up in an upload session, 8 MB per request, so an upload resumes at the next piece in
 * the next step. Downloads ask only for the bytes they need (Range).
 */
final class APG_Backup_Destino_Dropbox implements APG_Backup_Destino {

	/**
	 * Piece of an upload.
	 */
	const PIEZA = 8388608;

	/**
	 * Files sent at the same time by put_many().
	 */
	const A_LA_VEZ = 8;

	/**
	 * Configuration.
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Addresses of the API (overridable for tests).
	 *
	 * @var array
	 */
	private $api;

	/**
	 * Builds the destination.
	 *
	 * @param array $config {
	 *     @type string $refresh_token Refresh token of the account (from "Connect").
	 *     @type string $path          Folder inside the folder of the app.
	 * }
	 */
	public function __construct( array $config ) {
		$this->config = array_merge(
			array(
				'refresh_token' => '',
				'path'          => '',
			),
			$config
		);
		$this->api    = array(
			'api'     => isset( $config['api_base'] ) ? rtrim( $config['api_base'], '/' ) : 'https://api.dropboxapi.com',
			'content' => isset( $config['content_base'] ) ? rtrim( $config['content_base'], '/' ) : 'https://content.dropboxapi.com',
		);
	}

	/**
	 * Path in Dropbox of a relative path.
	 *
	 * @param string $remote Relative path.
	 * @return string
	 * @throws APG_Backup_Error When it tries to leave the folder.
	 */
	private function path( $remote ) {
		$remote = ltrim( str_replace( '\\', '/', (string) $remote ), '/' );
		if ( preg_match( '#(^|/)\.\.(/|$)#', $remote ) ) {
			throw new APG_Backup_Error( 'bad_path', 'Path outside the destination: ' . $remote );
		}
		$base = trim( str_replace( '\\', '/', (string) $this->config['path'] ), '/' );
		return '/' . ltrim( ( '' === $base ? '' : $base . '/' ) . $remote, '/' );
	}

	/**
	 * Calls an RPC endpoint (JSON in, JSON out).
	 *
	 * @param string $endpoint Endpoint, e.g. files/delete_v2.
	 * @param array  $args     Arguments.
	 * @return array array( status, data ).
	 */
	private function rpc( $endpoint, array $args ) {
		$r = APG_Backup_OAuth::call( 'dropbox', $this->config['refresh_token'], 'POST', $this->api['api'] . '/2/' . $endpoint, array( 'Content-Type' => 'application/json' ), json_encode( $args ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress here.
		return array( $r['status'], json_decode( $r['body'], true ) );
	}

	/**
	 * Calls a content endpoint (arguments in a header, data in the body).
	 *
	 * @param string $endpoint Endpoint.
	 * @param array  $args     Arguments.
	 * @param string $body     Data.
	 * @param array  $headers  Extra headers.
	 * @return array Response.
	 */
	private function content( $endpoint, array $args, $body = '', array $headers = array() ) {
		$headers['Dropbox-API-Arg'] = json_encode( $args, JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress here.
		if ( '' !== $body || 'files/download' !== $endpoint ) {
			$headers['Content-Type'] = 'application/octet-stream';
		}
		return APG_Backup_OAuth::call( 'dropbox', $this->config['refresh_token'], 'POST', $this->api['content'] . '/2/' . $endpoint, $headers, $body );
	}

	/**
	 * Throws the error of a failed answer.
	 *
	 * @param array  $r    Response.
	 * @param string $what What was being done.
	 * @return void
	 * @throws APG_Backup_Error When it failed.
	 */
	private static function check( array $r, $what ) {
		if ( 200 === $r['status'] || 206 === $r['status'] ) {
			return;
		}
		if ( false !== strpos( $r['body'], 'insufficient_space' ) ) {
			throw new APG_Backup_Error( 'destination_full', 'The Dropbox account is full.' );
		}
		throw new APG_Backup_Error( 'destination_write', $what . ' (' . $r['status'] . '): ' . substr( $r['body'], 0, 200 ), true );
	}

	/** {@inheritDoc} */
	public function test() {
		$probe = '.apg-backup-test-' . bin2hex( random_bytes( 4 ) );
		$this->put_contents( 'ok', $probe );
		$read = $this->get_contents( $probe );
		$this->delete( $probe );
		if ( 'ok' !== $read ) {
			throw new APG_Backup_Error( 'destination_write', 'The Dropbox folder cannot be written and read back.' );
		}
	}

	/** {@inheritDoc} */
	public function put( $local, $remote, array &$state, $deadline ) {
		$total = (int) filesize( $local );
		if ( $total <= self::PIEZA ) {
			$this->put_contents( (string) file_get_contents( $local ), $remote ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
			return true;
		}

		if ( empty( $state['session'] ) ) {
			$r = $this->content( 'files/upload_session/start', array( 'close' => false ), APG_Backup_Http::piece( $local, 0, self::PIEZA ) );
			self::check( $r, 'The upload cannot start' );
			$data  = json_decode( $r['body'], true );
			$state = array(
				'session' => (string) $data['session_id'],
				'offset'  => self::PIEZA,
			);
		}

		while ( $state['offset'] + self::PIEZA < $total && microtime( true ) < $deadline ) {
			$r = $this->content(
				'files/upload_session/append_v2',
				array(
					'cursor' => array(
						'session_id' => $state['session'],
						'offset'     => $state['offset'],
					),
					'close'  => false,
				),
				APG_Backup_Http::piece( $local, $state['offset'], self::PIEZA )
			);
			if ( 409 === $r['status'] && false !== strpos( $r['body'], 'incorrect_offset' ) ) {
				// The last piece arrived but its answer did not: go on from where Dropbox is.
				$data            = json_decode( $r['body'], true );
				$state['offset'] = (int) $data['error']['correct_offset'];
				continue;
			}
			if ( 404 === $r['status'] || ( 409 === $r['status'] && false !== strpos( $r['body'], 'not_found' ) ) ) {
				$state = array();
				throw new APG_Backup_Error( 'upload_incomplete', 'The upload expired and starts again.', true );
			}
			self::check( $r, 'A piece cannot be uploaded' );
			$state['offset'] += self::PIEZA;
		}
		if ( $state['offset'] + self::PIEZA < $total ) {
			return false;
		}

		$r = $this->content(
			'files/upload_session/finish',
			array(
				'cursor' => array(
					'session_id' => $state['session'],
					'offset'     => $state['offset'],
				),
				'commit' => array(
					'path'       => $this->path( $remote ),
					'mode'       => 'overwrite',
					'autorename' => false,
					'mute'       => true,
				),
			),
			APG_Backup_Http::piece( $local, $state['offset'], $total - $state['offset'] )
		);
		self::check( $r, 'The upload cannot be completed' );
		return true;
	}

	/**
	 * Uploads many small files together. One by one, each costs a new connection and a write that
	 * locks the account: about a file per second, more than an hour for a new WordPress.
	 *
	 * Their contents go up at the same time, each to an upload session, which does not lock
	 * anything, and a single call then puts them all in their place. It is how Dropbox asks for it:
	 * plain uploads at the same time block one another ("too_many_write_operations").
	 *
	 * What does not go up is not an error here: it is left out of the answer, and the caller sends
	 * it with put(), which says why it fails and knows how to retry.
	 *
	 * @param array $files    Path on the destination => local file. Never empty files.
	 * @param float $deadline microtime( true ) after which no more files start.
	 * @return array Path on the destination => bytes uploaded.
	 * @throws APG_Backup_Error When the account is not connected or Dropbox does not answer.
	 */
	public function put_many( array $files, $deadline ) {
		$token = APG_Backup_OAuth::token( 'dropbox', $this->config['refresh_token'] );
		$sizes = array();
		$url   = $this->api['content'] . '/2/files/upload_session/start';
		APG_Backup_Http::trace( 'dropbox: sending ' . count( $files ) );
		$sent = APG_Backup_Http::many(
			array_map( 'strval', array_keys( $files ) ),
			function ( $remote ) use ( $files, $token, $url, &$sizes ) {
				$body = @file_get_contents( $files[ $remote ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- Local file; gone, it is skipped.
				if ( false === $body || '' === $body ) {
					return null;
				}
				$sizes[ $remote ] = strlen( $body );
				return array(
					'POST',
					$url,
					array(
						'Authorization'   => 'Bearer ' . $token,
						'Dropbox-API-Arg' => '{"close":true}',
						'Content-Type'    => 'application/octet-stream',
					),
					$body,
				);
			},
			self::A_LA_VEZ,
			$deadline
		);

		$entries = array();
		foreach ( $sent as $remote => $r ) {
			$data = 200 === $r['status'] ? json_decode( $r['body'], true ) : null;
			if ( ! empty( $data['session_id'] ) ) {
				$entries[ $remote ] = array(
					'cursor' => array(
						'session_id' => (string) $data['session_id'],
						'offset'     => $sizes[ $remote ],
					),
					'commit' => array(
						'path'       => $this->path( $remote ),
						'mode'       => 'overwrite',
						'autorename' => false,
						'mute'       => true,
					),
				);
			} elseif ( 401 === $r['status'] ) {
				// Expired before its time: the next call asks for another.
				APG_Backup_OAuth::forget( 'dropbox', $this->config['refresh_token'] );
			}
		}

		APG_Backup_Http::trace( 'dropbox: closing ' . count( $entries ) . ' of ' . count( $sent ) );
		$done = array();
		for ( $try = 0; $entries && $try < 3; $try++ ) {
			if ( $try ) {
				sleep( $try );
			}
			list( $status, $data ) = $this->rpc( 'files/upload_session/finish_batch_v2', array( 'entries' => array_values( $entries ) ) );
			if ( 200 !== $status || ! isset( $data['entries'] ) || count( $data['entries'] ) !== count( $entries ) ) {
				break;
			}
			// The answers come in the order of the entries.
			$again = array();
			foreach ( array_keys( $entries ) as $i => $remote ) {
				$answer = $data['entries'][ $i ];
				if ( isset( $answer['.tag'] ) && 'success' === $answer['.tag'] ) {
					$done[ $remote ] = $sizes[ $remote ];
				} elseif ( false !== strpos( (string) json_encode( $answer ), 'too_many_write_operations' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress here.
					$again[ $remote ] = $entries[ $remote ];
				}
			}
			$entries = $again;
		}
		APG_Backup_Http::trace( 'dropbox: closed ' . count( $done ) );
		return $done;
	}

	/** {@inheritDoc} */
	public function put_contents( $content, $remote ) {
		$r = $this->content(
			'files/upload',
			array(
				'path'       => $this->path( $remote ),
				'mode'       => 'overwrite',
				'autorename' => false,
				'mute'       => true,
			),
			(string) $content
		);
		self::check( $r, 'The file cannot be written' );
	}

	/** {@inheritDoc} */
	public function get_contents( $remote ) {
		$r = $this->content( 'files/download', array( 'path' => $this->path( $remote ) ) );
		if ( 409 === $r['status'] && false !== strpos( $r['body'], 'not_found' ) ) {
			return null;
		}
		self::check( $r, 'The file cannot be read' );
		return $r['body'];
	}

	/** {@inheritDoc} */
	public function get_range( $remote, $offset, $length ) {
		$range = $offset < 0 ? 'bytes=-' . abs( (int) $offset ) : 'bytes=' . (int) $offset . '-' . ( (int) $offset + (int) $length - 1 );
		$r     = $this->content( 'files/download', array( 'path' => $this->path( $remote ) ), '', array( 'Range' => $range ) );
		self::check( $r, 'The file cannot be read' );
		return substr( $r['body'], 0, (int) $length );
	}

	/** {@inheritDoc} */
	public function download( $remote, $local ) {
		$data = $this->get_contents( $remote );
		if ( null === $data || false === file_put_contents( $local, $data ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local file.
			throw new APG_Backup_Error( 'destination_read', 'The file cannot be read: ' . $remote, true );
		}
	}

	/** {@inheritDoc} */
	public function size( $remote ) {
		list( $status, $data ) = $this->rpc( 'files/get_metadata', array( 'path' => $this->path( $remote ) ) );
		if ( 200 !== $status || ! isset( $data['size'] ) ) {
			return null;
		}
		return (int) $data['size'];
	}

	/** {@inheritDoc} */
	public function listing( $dir ) {
		$root                  = rtrim( $this->path( '' ), '/' );
		$path                  = rtrim( $this->path( $dir ), '/' );
		list( $status, $data ) = $this->rpc(
			'files/list_folder',
			array(
				'path'      => '/' === $path ? '' : $path,
				'recursive' => true,
			)
		);
		if ( 409 === $status ) {
			return array();
		}
		$files = array();
		while ( true ) {
			if ( 200 !== $status ) {
				throw new APG_Backup_Error( 'destination_read', 'The Dropbox folder cannot be listed.', true );
			}
			foreach ( (array) $data['entries'] as $entry ) {
				if ( 'file' === $entry['.tag'] ) {
					$relative = ltrim( substr( $entry['path_display'], strlen( $root ) ), '/' );
					if ( '.part' !== substr( $relative, -5 ) ) {
						$files[] = $relative;
					}
				}
			}
			if ( empty( $data['has_more'] ) ) {
				break;
			}
			list( $status, $data ) = $this->rpc( 'files/list_folder/continue', array( 'cursor' => $data['cursor'] ) );
		}
		sort( $files );
		return $files;
	}

	/** {@inheritDoc} */
	public function delete( $remote ) {
		list( $status ) = $this->rpc( 'files/delete_v2', array( 'path' => $this->path( $remote ) ) );
		if ( 200 !== $status && 409 !== $status ) {
			throw new APG_Backup_Error( 'destination_write', 'The file cannot be deleted from Dropbox: ' . $remote, true );
		}
	}

	/** {@inheritDoc} */
	public function move( $from, $to ) {
		$this->delete( $to );
		list( $status, $data ) = $this->rpc(
			'files/move_v2',
			array(
				'from_path'  => $this->path( $from ),
				'to_path'    => $this->path( $to ),
				'autorename' => false,
			)
		);
		$error                 = isset( $data['error_summary'] ) ? (string) $data['error_summary'] : '';
		if ( 409 === $status && 0 === strpos( $error, 'from_lookup' ) ) {
			return false;
		}
		if ( 200 !== $status ) {
			throw new APG_Backup_Error( 'destination_write', 'The file cannot be moved in Dropbox (' . $status . '): ' . $from, true );
		}
		return true;
	}
}
