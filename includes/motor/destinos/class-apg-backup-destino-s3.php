<?php
/**
 * Destination: Amazon S3 and every service compatible with it.
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * A bucket of Amazon S3 or of any service that speaks its API: Wasabi, Backblaze B2, Cloudflare
 * R2, DigitalOcean Spaces, Google Cloud Storage (HMAC keys), IDrive e2, Scaleway, OVH, Hetzner,
 * Linode, MinIO, and the object storage of NAS such as QNAP QuObjects.
 *
 * Requests are signed with AWS Signature Version 4, without any SDK. Packs go up as multipart
 * uploads in parts of 8 MB: every part is a request of its own, so an upload resumes at the next
 * part in the next step. Downloads ask only for the bytes they need (Range).
 */
final class APG_Backup_Destino_S3 implements APG_Backup_Destino {

	/**
	 * Size of the parts of a multipart upload (the minimum of S3 is 5 MB).
	 */
	const PARTE = 8388608;

	/**
	 * Configuration.
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Builds the destination.
	 *
	 * @param array $config {
	 *     @type string $endpoint   Server, e.g. s3.amazonaws.com, s3.eu-central-1.wasabisys.com,
	 *                              <account>.r2.cloudflarestorage.com. Default s3.amazonaws.com.
	 *     @type string $region     Region (us-east-1, eu-west-1, auto…).
	 *     @type string $bucket     Bucket.
	 *     @type string $access_key Access key.
	 *     @type string $secret_key Secret key.
	 *     @type string $path       Folder inside the bucket.
	 *     @type bool   $path_style Address the bucket in the path (MinIO, NAS) instead of the host.
	 *     @type string $class      Storage class (STANDARD, STANDARD_IA…), optional.
	 *     @type bool   $insecure   Plain HTTP (a NAS in the same network). Default false.
	 * }
	 * @throws APG_Backup_Error When the bucket or the keys are missing.
	 */
	public function __construct( array $config ) {
		$this->config = array_merge(
			array(
				'endpoint'   => 's3.amazonaws.com', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- The bucket of the user, where the backups go; nothing is loaded from it.
				'region'     => 'us-east-1',
				'bucket'     => '',
				'access_key' => '',
				'secret_key' => '',
				'path'       => '',
				'path_style' => false,
				'class'      => '',
				'insecure'   => false,
			),
			$config
		);
		if ( '' === trim( (string) $this->config['bucket'] ) || '' === (string) $this->config['access_key'] || '' === (string) $this->config['secret_key'] ) {
			throw new APG_Backup_Error( 'destination_config', 'The bucket or the keys of the destination are missing.' );
		}
		if ( '' === trim( (string) $this->config['region'] ) ) {
			$this->config['region'] = 'us-east-1';
		}
		$endpoint = preg_replace( '#^https?://#', '', rtrim( trim( (string) $this->config['endpoint'] ), '/' ) );
		// Presets carry the region in the address: s3.{region}.wasabisys.com.
		$this->config['endpoint'] = str_replace( '{region}', (string) $this->config['region'], $endpoint );
		if ( '' === $this->config['endpoint'] ) {
			throw new APG_Backup_Error( 'destination_config', 'The address of the storage is missing.' );
		}
	}

	/**
	 * Key of an object for a relative path.
	 *
	 * @param string $remote Relative path.
	 * @return string
	 * @throws APG_Backup_Error When it tries to leave the folder.
	 */
	private function key( $remote ) {
		$remote = ltrim( str_replace( '\\', '/', (string) $remote ), '/' );
		if ( preg_match( '#(^|/)\.\.(/|$)#', $remote ) ) {
			throw new APG_Backup_Error( 'bad_path', 'Path outside the destination: ' . $remote );
		}
		$base = trim( str_replace( '\\', '/', (string) $this->config['path'] ), '/' );
		return ( '' === $base ? '' : $base . '/' ) . $remote;
	}

	/**
	 * Sends a signed request.
	 *
	 * @param string $method  Method.
	 * @param string $key     Key of the object ('' for the bucket).
	 * @param array  $query   Query arguments.
	 * @param string $body    Body.
	 * @param array  $headers Extra headers.
	 * @return array Response of APG_Backup_Http::request().
	 */
	private function call( $method, $key, array $query = array(), $body = '', array $headers = array() ) {
		$c      = $this->config;
		$bucket = (string) $c['bucket'];
		if ( ! empty( $c['path_style'] ) ) {
			$host = $c['endpoint'];
			$path = '/' . rawurlencode( $bucket ) . ( '' === $key ? '/' : '/' . APG_Backup_Http::path( $key ) );
		} else {
			$host = $bucket . '.' . $c['endpoint'];
			$path = '/' . APG_Backup_Http::path( $key );
		}

		$signed = self::sign( $method, $host, $path, $query, $headers, $body, gmdate( 'Ymd\THis\Z' ), $c );
		$url    = ( empty( $c['insecure'] ) ? 'https://' : 'http://' ) . $host . $path . ( '' === $signed['query'] ? '' : '?' . $signed['query'] );

		return APG_Backup_Http::request( $method, $url, $signed['headers'], $body );
	}

	/**
	 * Signs a request with AWS Signature Version 4.
	 *
	 * @param string $method  Method.
	 * @param string $host    Host.
	 * @param string $path    Path, already encoded.
	 * @param array  $query   Query arguments.
	 * @param array  $headers Headers.
	 * @param string $body    Body.
	 * @param string $now     Date, as YmdTHisZ.
	 * @param array  $c       Configuration (region, keys).
	 * @return array array( 'headers' => headers to send, 'query' => canonical query ).
	 */
	public static function sign( $method, $host, $path, array $query, array $headers, $body, $now, array $c ) {
		ksort( $query );
		$pairs = array();
		foreach ( $query as $name => $value ) {
			$pairs[] = rawurlencode( $name ) . '=' . rawurlencode( (string) $value );
		}
		$canonical_query = implode( '&', $pairs );

		$day     = substr( $now, 0, 8 );
		$payload = hash( 'sha256', $body );

		$headers['host']                 = $host;
		$headers['x-amz-date']           = $now;
		$headers['x-amz-content-sha256'] = $payload;

		$signed = array();
		foreach ( $headers as $name => $value ) {
			$signed[ strtolower( $name ) ] = trim( (string) $value );
		}
		ksort( $signed );
		$canonical_headers = '';
		foreach ( $signed as $name => $value ) {
			$canonical_headers .= $name . ':' . $value . "\n";
		}
		$signed_names = implode( ';', array_keys( $signed ) );

		$request = $method . "\n" . $path . "\n" . $canonical_query . "\n" . $canonical_headers . "\n" . $signed_names . "\n" . $payload;
		$scope   = $day . '/' . $c['region'] . '/s3/aws4_request';
		$string  = "AWS4-HMAC-SHA256\n" . $now . "\n" . $scope . "\n" . hash( 'sha256', $request );

		$k = hash_hmac( 'sha256', $day, 'AWS4' . $c['secret_key'], true );
		$k = hash_hmac( 'sha256', $c['region'], $k, true );
		$k = hash_hmac( 'sha256', 's3', $k, true );
		$k = hash_hmac( 'sha256', 'aws4_request', $k, true );

		$headers['Authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $c['access_key'] . '/' . $scope . ', SignedHeaders=' . $signed_names . ', Signature=' . hash_hmac( 'sha256', $string, $k );
		unset( $headers['host'] );

		return array(
			'headers' => $headers,
			'query'   => $canonical_query,
		);
	}


	/**
	 * Throws the error of a response that is not a success.
	 *
	 * @param array  $response Response.
	 * @param string $what     What was being done.
	 * @return void
	 * @throws APG_Backup_Error When it failed.
	 */
	private static function check( array $response, $what ) {
		$code = $response['status'];
		if ( $code >= 200 && $code < 300 ) {
			return;
		}
		$message = preg_match( '#<Message>(.*?)</Message>#s', $response['body'], $m ) ? html_entity_decode( $m[1] ) : 'HTTP ' . $code;
		if ( 401 === $code || 403 === $code ) {
			throw new APG_Backup_Error( 'destination_login', 'The storage refused the keys: ' . $message );
		}
		throw new APG_Backup_Error( 'destination_write', $what . ': ' . $message, 404 !== $code );
	}

	/** {@inheritDoc} */
	public function test() {
		// Archive classes are read only after a restore request of hours: no restore could
		// ever start from them.
		if ( in_array( strtoupper( trim( (string) ( isset( $this->config['class'] ) ? $this->config['class'] : '' ) ) ), array( 'GLACIER', 'DEEP_ARCHIVE' ), true ) ) {
			throw new APG_Backup_Error( 'destination_write', 'GLACIER and DEEP_ARCHIVE cannot be read without waiting hours, so no restore could start from them: use GLACIER_IR.' );
		}
		$probe = '.apg-backup-test-' . bin2hex( random_bytes( 4 ) );
		$this->put_contents( 'ok', $probe );
		$read = $this->get_contents( $probe );
		$this->delete( $probe );
		if ( 'ok' !== $read ) {
			throw new APG_Backup_Error( 'destination_write', 'The bucket cannot be written and read back.' );
		}
	}

	/** {@inheritDoc} */
	public function put( $local, $remote, array &$state, $deadline ) {
		$key   = $this->key( $remote );
		$total = (int) filesize( $local );

		// Small files in one request.
		if ( $total <= self::PARTE ) {
			$this->put_contents( (string) file_get_contents( $local ), $remote ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
			return true;
		}

		if ( empty( $state['upload'] ) ) {
			$r = $this->call( 'POST', $key, array( 'uploads' => '' ), '', $this->object_headers() );
			self::check( $r, 'The upload cannot start' );
			if ( ! preg_match( '#<UploadId>(.*?)</UploadId>#', $r['body'], $m ) ) {
				throw new APG_Backup_Error( 'destination_write', 'The storage did not start the upload.', true );
			}
			$state = array(
				'upload' => $m[1],
				'parts'  => array(),
			);
		}

		while ( count( $state['parts'] ) * self::PARTE < $total && microtime( true ) < $deadline ) {
			$n    = count( $state['parts'] ) + 1;
			$data = APG_Backup_Http::piece( $local, ( $n - 1 ) * self::PARTE, self::PARTE );
			$r    = $this->call(
				'PUT',
				$key,
				array(
					'partNumber' => $n,
					'uploadId'   => $state['upload'],
				),
				$data
			);
			if ( 404 === $r['status'] ) {
				// The upload expired (a backup paused for days): start it again.
				$state = array();
				throw new APG_Backup_Error( 'upload_incomplete', 'The upload expired and starts again.', true );
			}
			self::check( $r, 'A part cannot be uploaded' );
			$state['parts'][] = trim( isset( $r['headers']['etag'] ) ? $r['headers']['etag'] : '', '"' );
		}

		if ( count( $state['parts'] ) * self::PARTE < $total ) {
			return false;
		}

		$xml = '<CompleteMultipartUpload>';
		foreach ( $state['parts'] as $i => $etag ) {
			$xml .= '<Part><PartNumber>' . ( $i + 1 ) . '</PartNumber><ETag>"' . $etag . '"</ETag></Part>';
		}
		$xml .= '</CompleteMultipartUpload>';
		$r    = $this->call( 'POST', $key, array( 'uploadId' => $state['upload'] ), $xml, array( 'Content-Type' => 'application/xml' ) );
		self::check( $r, 'The upload cannot be completed' );
		if ( false !== strpos( $r['body'], '<Error>' ) ) {
			throw new APG_Backup_Error( 'upload_incomplete', 'The storage refused to complete the upload.', true );
		}
		return true;
	}

	/** {@inheritDoc} */
	public function put_contents( $content, $remote ) {
		$headers = array( 'Content-Type' => 'application/octet-stream' ) + $this->object_headers();
		self::check( $this->call( 'PUT', $this->key( $remote ), array(), (string) $content, $headers ), 'The file cannot be written' );
	}

	/**
	 * Headers of every object written: its storage class (Glacier Instant Retrieval and the like)
	 * and the encryption at rest of the storage (SSE-S3), which a copy must ask for again.
	 *
	 * @return array
	 */
	private function object_headers() {
		$headers = array();
		if ( ! empty( $this->config['class'] ) ) {
			$headers['x-amz-storage-class'] = strtoupper( trim( (string) $this->config['class'] ) );
		}
		if ( ! empty( $this->config['sse'] ) ) {
			$headers['x-amz-server-side-encryption'] = 'AES256';
		}
		return $headers;
	}

	/** {@inheritDoc} */
	public function get_contents( $remote ) {
		$r = $this->call( 'GET', $this->key( $remote ) );
		if ( 404 === $r['status'] ) {
			return null;
		}
		self::check( $r, 'The file cannot be read' );
		return $r['body'];
	}

	/** {@inheritDoc} */
	public function get_range( $remote, $offset, $length ) {
		// A negative offset asks for the last bytes (a suffix range).
		$range = $offset < 0 ? 'bytes=-' . abs( (int) $offset ) : 'bytes=' . (int) $offset . '-' . ( (int) $offset + (int) $length - 1 );
		$r     = $this->call( 'GET', $this->key( $remote ), array(), '', array( 'Range' => $range ) );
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
		$r = $this->call( 'HEAD', $this->key( $remote ) );
		if ( 404 === $r['status'] ) {
			return null;
		}
		self::check( $r, 'The file cannot be read' );
		return isset( $r['headers']['content-length'] ) ? (int) $r['headers']['content-length'] : null;
	}

	/** {@inheritDoc} */
	public function listing( $dir ) {
		$prefix = $this->key( '' === $dir ? '' : rtrim( $dir, '/' ) . '/' );
		$base   = $this->key( '' );
		$files  = array();
		$token  = '';
		do {
			$query = array(
				'list-type' => 2,
				'prefix'    => $prefix,
			);
			if ( '' !== $token ) {
				$query['continuation-token'] = $token;
			}
			$r = $this->call( 'GET', '', $query );
			self::check( $r, 'The folder cannot be listed' );
			preg_match_all( '#<Key>(.*?)</Key>#s', $r['body'], $m );
			foreach ( $m[1] as $key ) {
				$key = html_entity_decode( $key, ENT_QUOTES | ENT_XML1 );
				if ( '.part' !== substr( $key, -5 ) ) {
					$files[] = ltrim( substr( $key, strlen( $base ) ), '/' );
				}
			}
			$token = preg_match( '#<NextContinuationToken>(.*?)</NextContinuationToken>#s', $r['body'], $t ) ? html_entity_decode( $t[1] ) : '';
		} while ( '' !== $token );
		sort( $files );
		return $files;
	}

	/** {@inheritDoc} */
	public function delete( $remote ) {
		$r = $this->call( 'DELETE', $this->key( $remote ) );
		if ( 404 !== $r['status'] ) {
			self::check( $r, 'The file cannot be deleted' );
		}
	}

	/**
	 * A bucket has no folders nor renames: the object is copied on the server (CopyObject, up to
	 * 5 GB) and the original deleted.
	 *
	 * {@inheritDoc}
	 */
	public function move( $from, $to ) {
		$source  = $this->key( $from );
		$headers = array( 'x-amz-copy-source' => '/' . rawurlencode( (string) $this->config['bucket'] ) . '/' . APG_Backup_Http::path( $source ) ) + $this->object_headers();
		$r       = $this->call( 'PUT', $this->key( $to ), array(), '', $headers );
		if ( 404 === $r['status'] ) {
			return false;
		}
		// A copy can fail after answering 200: the error then comes in the body.
		if ( 200 === $r['status'] && false !== strpos( (string) $r['body'], '<Error>' ) ) {
			$r['status'] = 500;
		}
		self::check( $r, 'The file cannot be moved' );
		$this->delete( $from );
		return true;
	}
}
