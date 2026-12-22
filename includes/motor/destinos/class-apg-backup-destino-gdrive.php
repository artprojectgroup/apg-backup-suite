<?php
/**
 * Destination: Google Drive.
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * A folder of Google Drive. The app asks only for access to the files it creates (drive.file):
 * it never sees the rest of the Drive of the user.
 *
 * Google Drive works with IDs, not paths: every folder of a path is looked up (or created) by its
 * name inside its parent, and remembered for the request. Packs go up in a resumable upload
 * session, 8 MB per request, so an upload resumes at the next piece in the next step. Downloads
 * ask only for the bytes they need (Range).
 */
final class APG_Backup_Destino_Gdrive implements APG_Backup_Destino {

	/**
	 * Piece of an upload (a multiple of 256 KB, as Drive requires).
	 */
	const PIEZA = 8388608;

	/**
	 * Type of the folders of Drive.
	 */
	const CARPETA = 'application/vnd.google-apps.folder';

	/**
	 * Configuration.
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Base addresses of the API.
	 *
	 * @var array
	 */
	private $api;

	/**
	 * IDs of the folders already found: path => ID.
	 *
	 * @var array
	 */
	private $folders = array();

	/**
	 * Builds the destination.
	 *
	 * @param array $config {
	 *     @type string $refresh_token Refresh token of the account (from "Connect").
	 *     @type string $path          Folder of Drive for the backups (created when missing).
	 * }
	 */
	public function __construct( array $config ) {
		$this->config = array_merge(
			array(
				'refresh_token' => '',
				'path'          => 'APG Backup Suite',
			),
			$config
		);
		$base         = isset( $config['api_base'] ) ? rtrim( $config['api_base'], '/' ) : 'https://www.googleapis.com';
		$this->api    = array(
			'files'  => $base . '/drive/v3/files',
			'upload' => $base . '/upload/drive/v3/files',
		);
	}

	/**
	 * Sends a request with the token.
	 *
	 * @param string $method  Method.
	 * @param string $url     Address.
	 * @param array  $headers Headers.
	 * @param string $body    Body.
	 * @return array Response.
	 */
	private function call( $method, $url, array $headers = array(), $body = '' ) {
		return APG_Backup_OAuth::call( 'google', $this->config['refresh_token'], $method, $url, $headers, $body );
	}

	/**
	 * Splits a relative path into its folders and its name.
	 *
	 * @param string $remote Relative path.
	 * @return array array( folders, name ).
	 * @throws APG_Backup_Error When it tries to leave the folder.
	 */
	private function split( $remote ) {
		$remote = ltrim( str_replace( '\\', '/', (string) $remote ), '/' );
		if ( preg_match( '#(^|/)\.\.(/|$)#', $remote ) ) {
			throw new APG_Backup_Error( 'bad_path', 'Path outside the destination: ' . $remote );
		}
		$parts = array_values( array_filter( explode( '/', trim( (string) $this->config['path'], '/' ) . '/' . $remote ), 'strlen' ) );
		$name  = array_pop( $parts );
		return array( $parts, (string) $name );
	}

	/**
	 * Escapes a value for a query of Drive.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function q( $value ) {
		return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), (string) $value ) . "'";
	}

	/**
	 * Looks up a child by name.
	 *
	 * @param string $parent ID of the parent ('root' for the root of the Drive).
	 * @param string $name   Name.
	 * @param bool   $folder Whether it is a folder.
	 * @return array|null array( id, size ), or null.
	 */
	private function child( $parent, $name, $folder ) {
		$query = 'name = ' . self::q( $name ) . ' and ' . self::q( $parent ) . ' in parents and trashed = false and mimeType ' . ( $folder ? '=' : '!=' ) . ' ' . self::q( self::CARPETA );
		$r     = $this->call(
			'GET',
			$this->api['files'] . '?' . http_build_query(
				array(
					'q'        => $query,
					'fields'   => 'files(id,size)',
					'pageSize' => 10,
					'spaces'   => 'drive',
				)
			)
		);
		if ( 200 !== $r['status'] ) {
			throw new APG_Backup_Error( 'destination_read', 'Google Drive does not answer (' . $r['status'] . ').', true );
		}
		$data = json_decode( $r['body'], true );
		if ( empty( $data['files'] ) ) {
			return null;
		}
		return array( (string) $data['files'][0]['id'], isset( $data['files'][0]['size'] ) ? (int) $data['files'][0]['size'] : 0 );
	}

	/**
	 * ID of a folder, created when missing.
	 *
	 * @param array $parts  Folders from the root.
	 * @param bool  $create Whether to create the missing ones.
	 * @return string|null
	 */
	private function folder( array $parts, $create ) {
		$id   = 'root';
		$path = '';
		foreach ( $parts as $part ) {
			$path .= '/' . $part;
			if ( isset( $this->folders[ $path ] ) ) {
				$id = $this->folders[ $path ];
				continue;
			}
			$found = $this->child( $id, $part, true );
			if ( ! $found ) {
				if ( ! $create ) {
					return null;
				}
				$r    = $this->call(
					'POST',
					$this->api['files'] . '?fields=id',
					array( 'Content-Type' => 'application/json' ),
					json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress here.
						array(
							'name'     => $part,
							'mimeType' => self::CARPETA,
							'parents'  => array( $id ),
						)
					)
				);
				$data = json_decode( $r['body'], true );
				if ( 200 !== $r['status'] || empty( $data['id'] ) ) {
					throw new APG_Backup_Error( 'destination_write', 'A folder cannot be created in Google Drive.', true );
				}
				$found = array( (string) $data['id'], 0 );
			}
			$id                     = $found[0];
			$this->folders[ $path ] = $id;
		}
		return $id;
	}

	/**
	 * ID and size of a file.
	 *
	 * @param string $remote Relative path.
	 * @return array|null array( id, size ), or null.
	 */
	private function file( $remote ) {
		list( $parts, $name ) = $this->split( $remote );
		$parent               = $this->folder( $parts, false );
		return null === $parent ? null : $this->child( $parent, $name, false );
	}

	/** {@inheritDoc} */
	public function test() {
		$probe = '.apg-backup-test-' . bin2hex( random_bytes( 4 ) );
		$this->put_contents( 'ok', $probe );
		$read = $this->get_contents( $probe );
		$this->delete( $probe );
		if ( 'ok' !== $read ) {
			throw new APG_Backup_Error( 'destination_write', 'The Google Drive folder cannot be written and read back.' );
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
			list( $parts, $name ) = $this->split( $remote );
			$parent               = $this->folder( $parts, true );
			$old                  = $this->child( $parent, $name, false );
			if ( $old ) {
				$this->call( 'DELETE', $this->api['files'] . '/' . rawurlencode( $old[0] ) );
			}
			$r = $this->call(
				'POST',
				$this->api['upload'] . '?uploadType=resumable',
				array(
					'Content-Type'            => 'application/json; charset=UTF-8',
					'X-Upload-Content-Type'   => 'application/octet-stream',
					'X-Upload-Content-Length' => (string) $total,
				),
				json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress here.
					array(
						'name'    => $name,
						'parents' => array( $parent ),
					)
				)
			);
			if ( 200 !== $r['status'] || empty( $r['headers']['location'] ) ) {
				throw new APG_Backup_Error( 'destination_write', 'The upload to Google Drive cannot start (' . $r['status'] . ').', true );
			}
			$state = array(
				'session' => $r['headers']['location'],
				'offset'  => 0,
			);
		}

		while ( $state['offset'] < $total && microtime( true ) < $deadline ) {
			$data = APG_Backup_Http::piece( $local, $state['offset'], self::PIEZA );
			$last = $state['offset'] + strlen( $data ) - 1;
			$r    = $this->call(
				'PUT',
				$state['session'],
				array( 'Content-Range' => 'bytes ' . $state['offset'] . '-' . $last . '/' . $total ),
				$data
			);
			if ( 308 === $r['status'] ) {
				// "Resume incomplete": Drive says up to which byte it has.
				$state['offset'] = isset( $r['headers']['range'] ) && preg_match( '/bytes=0-(\d+)/', $r['headers']['range'], $m ) ? (int) $m[1] + 1 : $last + 1;
				continue;
			}
			if ( 200 === $r['status'] || 201 === $r['status'] ) {
				$state['offset'] = $total;
				break;
			}
			if ( 404 === $r['status'] || 410 === $r['status'] ) {
				$state = array();
				throw new APG_Backup_Error( 'upload_incomplete', 'The upload expired and starts again.', true );
			}
			throw new APG_Backup_Error( 'destination_write', 'A piece cannot be uploaded to Google Drive (' . $r['status'] . ').', true );
		}
		return $state['offset'] >= $total;
	}

	/** {@inheritDoc} */
	public function put_contents( $content, $remote ) {
		list( $parts, $name ) = $this->split( $remote );
		$parent               = $this->folder( $parts, true );
		$old                  = $this->child( $parent, $name, false );

		if ( $old ) {
			$r = $this->call( 'PATCH', $this->api['upload'] . '/' . rawurlencode( $old[0] ) . '?uploadType=media', array( 'Content-Type' => 'application/octet-stream' ), (string) $content );
		} else {
			$boundary = 'apgb' . bin2hex( random_bytes( 8 ) );
			$body     = '--' . $boundary . "\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n"
				. json_encode(
					array(
						'name'    => $name,
						'parents' => array( $parent ),
					)
				) // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress here.
				. "\r\n--" . $boundary . "\r\nContent-Type: application/octet-stream\r\n\r\n" . (string) $content . "\r\n--" . $boundary . '--';
			$r        = $this->call( 'POST', $this->api['upload'] . '?uploadType=multipart', array( 'Content-Type' => 'multipart/related; boundary=' . $boundary ), $body );
		}
		if ( 200 !== $r['status'] ) {
			if ( false !== strpos( $r['body'], 'storageQuotaExceeded' ) ) {
				throw new APG_Backup_Error( 'destination_full', 'The Google Drive account is full.' );
			}
			throw new APG_Backup_Error( 'destination_write', 'The file cannot be written in Google Drive (' . $r['status'] . ').', true );
		}
	}

	/** {@inheritDoc} */
	public function get_contents( $remote ) {
		$file = $this->file( $remote );
		if ( ! $file ) {
			return null;
		}
		$r = $this->call( 'GET', $this->api['files'] . '/' . rawurlencode( $file[0] ) . '?alt=media' );
		if ( 200 !== $r['status'] ) {
			throw new APG_Backup_Error( 'destination_read', 'The file cannot be read from Google Drive: ' . $remote, true );
		}
		return $r['body'];
	}

	/** {@inheritDoc} */
	public function get_range( $remote, $offset, $length ) {
		$file = $this->file( $remote );
		if ( ! $file ) {
			throw new APG_Backup_Error( 'destination_read', 'The file is not in Google Drive: ' . $remote );
		}
		$range = $offset < 0 ? 'bytes=-' . abs( (int) $offset ) : 'bytes=' . (int) $offset . '-' . ( (int) $offset + (int) $length - 1 );
		$r     = $this->call( 'GET', $this->api['files'] . '/' . rawurlencode( $file[0] ) . '?alt=media', array( 'Range' => $range ) );
		if ( 206 !== $r['status'] && 200 !== $r['status'] ) {
			throw new APG_Backup_Error( 'destination_read', 'The file cannot be read from Google Drive: ' . $remote, true );
		}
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
		$file = $this->file( $remote );
		return $file ? $file[1] : null;
	}

	/** {@inheritDoc} */
	public function listing( $dir ) {
		list( $parts ) = $this->split( rtrim( (string) $dir, '/' ) . '/x' );
		$start         = $this->folder( $parts, false );
		if ( null === $start ) {
			return array();
		}
		$prefix = '' === trim( (string) $dir, '/' ) ? '' : trim( (string) $dir, '/' ) . '/';
		$files  = array();
		$stack  = array( array( $start, $prefix ) );
		while ( $stack ) {
			list( $id, $path ) = array_pop( $stack );
			$token             = '';
			do {
				$args = array(
					'q'        => self::q( $id ) . ' in parents and trashed = false',
					'fields'   => 'nextPageToken,files(id,name,mimeType)',
					'pageSize' => 1000,
					'spaces'   => 'drive',
				);
				if ( '' !== $token ) {
					$args['pageToken'] = $token;
				}
				$r = $this->call( 'GET', $this->api['files'] . '?' . http_build_query( $args ) );
				if ( 200 !== $r['status'] ) {
					throw new APG_Backup_Error( 'destination_read', 'The Google Drive folder cannot be listed.', true );
				}
				$data = json_decode( $r['body'], true );
				foreach ( (array) $data['files'] as $f ) {
					if ( self::CARPETA === $f['mimeType'] ) {
						$stack[] = array( $f['id'], $path . $f['name'] . '/' );
					} elseif ( '.part' !== substr( $f['name'], -5 ) ) {
						$files[] = $path . $f['name'];
					}
				}
				$token = isset( $data['nextPageToken'] ) ? (string) $data['nextPageToken'] : '';
			} while ( '' !== $token );
		}
		sort( $files );
		return $files;
	}

	/** {@inheritDoc} */
	public function delete( $remote ) {
		$file = $this->file( $remote );
		if ( ! $file ) {
			return;
		}
		$r = $this->call( 'DELETE', $this->api['files'] . '/' . rawurlencode( $file[0] ) );
		if ( 204 !== $r['status'] && 200 !== $r['status'] && 404 !== $r['status'] ) {
			throw new APG_Backup_Error( 'destination_write', 'The file cannot be deleted from Google Drive: ' . $remote, true );
		}
	}

	/**
	 * In Drive a file is moved by changing its parent and its name (files.update).
	 *
	 * {@inheritDoc}
	 */
	public function move( $from, $to ) {
		list( $parts, $name ) = $this->split( $from );
		$parent               = $this->folder( $parts, false );
		$file                 = null === $parent ? null : $this->child( $parent, $name, false );
		if ( ! $file ) {
			return false;
		}
		$this->delete( $to );
		list( $to_parts, $to_name ) = $this->split( $to );
		$to_parent                  = $this->folder( $to_parts, true );
		$query                      = array( 'fields' => 'id' );
		if ( $to_parent !== $parent ) {
			$query['addParents']    = $to_parent;
			$query['removeParents'] = $parent;
		}
		$r = $this->call(
			'PATCH',
			$this->api['files'] . '/' . rawurlencode( $file[0] ) . '?' . http_build_query( $query ),
			array( 'Content-Type' => 'application/json' ),
			json_encode( array( 'name' => $to_name ) ) // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress here.
		);
		if ( 200 !== $r['status'] ) {
			throw new APG_Backup_Error( 'destination_write', 'The file cannot be moved in Google Drive (' . $r['status'] . '): ' . $from, true );
		}
		return true;
	}
}
