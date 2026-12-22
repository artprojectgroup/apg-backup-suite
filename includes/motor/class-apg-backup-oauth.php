<?php
/**
 * Access tokens of the clouds with OAuth (Google Drive, Dropbox, OneDrive, Box).
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

/**
 * The apps of Google, Dropbox, Microsoft and Box belong to Art Project Group, and their secrets never
 * leave its server: a website keeps only the refresh token of its own account, and asks the relay
 * of artprojectgroup.es for a fresh access token when it needs one (an hour of life). The relay
 * answers with the token and nothing else; the files go from the website to the cloud directly.
 *
 * The token is kept for the request (and for the lifetime it was given): one call to the relay
 * per step at most.
 *
 * Microsoft and Box rotate the refresh token on every refresh, and Box kills the old one at once:
 * two processes that refresh with the same token at the same time (a step of a backup and the
 * test of the destination, say) would leave the second one locked out. So, when the WordPress
 * side gives a store ($store), the access token is shared between processes for its lifetime,
 * and every rotation leaves a note "old refresh token → new one" for an hour. A process that
 * still holds the old token follows the note instead of refreshing, and one whose refresh is
 * refused waits a few seconds for the note of the process that won.
 */
final class APG_Backup_OAuth {

	/**
	 * Address of the relay.
	 */
	const RELE = 'https://artprojectgroup.es/wp-json/apg-backup-oauth/v1/';

	/**
	 * Providers that rotate the refresh token on every refresh.
	 */
	const ROTAN = array( 'onedrive', 'box' );

	/**
	 * Tokens of this request: provider|refresh => array( token, expires ).
	 *
	 * @var array
	 */
	private static $cache = array();

	/**
	 * Extra fields sent to the relay with each refresh (the address of the website, and more
	 * in the full version), set by the WordPress side.
	 *
	 * @var array
	 */
	public static $extra = array();

	/**
	 * Called with ( provider, old refresh token, new refresh token ) when the provider rotates the
	 * refresh token (Microsoft does it each time), so the WordPress side keeps the newest one.
	 *
	 * @var callable|null
	 */
	public static $on_rotate = null;

	/**
	 * Store shared between processes, set by the WordPress side: called with ( 'get', key ) it
	 * returns the value or null, and with ( 'set', key, value, seconds ) it keeps it.
	 *
	 * @var callable|null
	 */
	public static $store = null;

	/**
	 * Notes of rotation of this request: hash of the old refresh token => new one.
	 *
	 * @var array
	 */
	private static $rotated = array();

	/**
	 * Reads the shared store.
	 *
	 * @param string $key Key.
	 * @return mixed|null
	 */
	private static function stored( $key ) {
		return is_callable( self::$store ) ? call_user_func( self::$store, 'get', $key ) : null;
	}

	/**
	 * Writes in the shared store.
	 *
	 * @param string $key     Key.
	 * @param mixed  $value   Value.
	 * @param int    $seconds Lifetime.
	 * @return void
	 */
	private static function store( $key, $value, $seconds ) {
		if ( is_callable( self::$store ) ) {
			call_user_func( self::$store, 'set', $key, $value, (int) $seconds );
		}
	}

	/**
	 * The newest refresh token of an account, following the notes of rotation.
	 *
	 * @param string $provider Provider.
	 * @param string $refresh  Refresh token known by the caller.
	 * @return string
	 */
	private static function newest( $provider, $refresh ) {
		for ( $i = 0; $i < 10; $i++ ) {
			$hash = hash( 'sha256', $provider . '|' . $refresh );
			$next = isset( self::$rotated[ $hash ] ) ? self::$rotated[ $hash ] : self::stored( 'rot_' . $hash );
			if ( ! is_string( $next ) || '' === $next || $next === $refresh ) {
				break;
			}
			$refresh = $next;
		}
		return $refresh;
	}

	/**
	 * An access token already given, in this request or in another process, still valid.
	 *
	 * @param string $key Key of the account.
	 * @return string|null
	 */
	private static function cached( $key ) {
		if ( isset( self::$cache[ $key ] ) && self::$cache[ $key ][1] > time() + 60 ) {
			return self::$cache[ $key ][0];
		}
		$shared = self::stored( 'tok_' . hash( 'sha256', $key ) );
		if ( is_array( $shared ) && isset( $shared[0], $shared[1] ) && (int) $shared[1] > time() + 60 ) {
			self::$cache[ $key ] = array( (string) $shared[0], (int) $shared[1] );
			return self::$cache[ $key ][0];
		}
		return null;
	}

	/**
	 * Address of the relay (the constant APG_BACKUP_RELE overrides it, for tests).
	 *
	 * @return string
	 */
	public static function relay() {
		return defined( 'APG_BACKUP_RELE' ) ? (string) APG_BACKUP_RELE : self::RELE;
	}

	/**
	 * A valid access token.
	 *
	 * @param string $provider google, dropbox, onedrive or box.
	 * @param string $refresh  Refresh token of the account.
	 * @return string
	 * @throws APG_Backup_Error When the account is not connected or the relay refuses it.
	 */
	public static function token( $provider, $refresh ) {
		if ( '' === (string) $refresh ) {
			throw new APG_Backup_Error( 'not_connected', 'The account of the destination is not connected.' );
		}
		$key = $provider . '|' . hash( 'sha256', $refresh );
		$hit = self::cached( $key );
		if ( null !== $hit ) {
			return $hit;
		}
		// Rotated meanwhile by this or another process: the token of the newest one serves.
		$newest = self::newest( $provider, $refresh );
		if ( $newest !== $refresh ) {
			$hit = self::cached( $provider . '|' . hash( 'sha256', $newest ) );
			if ( null !== $hit ) {
				return $hit;
			}
		}

		$r    = self::ask( $provider, $newest );
		$data = json_decode( $r['body'], true );
		if ( ( 400 === $r['status'] || 401 === $r['status'] ) && in_array( $provider, self::ROTAN, true ) && is_callable( self::$store ) ) {
			// Refused: another process may have just rotated it. Its note arrives within seconds.
			for ( $wait = 0; $wait < 10; $wait++ ) {
				$later = self::newest( $provider, $newest );
				if ( $later !== $newest ) {
					$hit = self::cached( $provider . '|' . hash( 'sha256', $later ) );
					if ( null !== $hit ) {
						return $hit;
					}
					$newest = $later;
					$r      = self::ask( $provider, $newest );
					$data   = json_decode( $r['body'], true );
					break;
				}
				usleep( 500000 );
			}
		}
		if ( 200 !== $r['status'] || empty( $data['access_token'] ) ) {
			if ( 400 === $r['status'] || 401 === $r['status'] ) {
				throw new APG_Backup_Error( 'not_connected', 'The cloud account refused the connection: connect it again.' );
			}
			throw new APG_Backup_Error( 'relay_unreachable', 'The connection service of Art Project Group does not answer.', true );
		}

		$token   = array( (string) $data['access_token'], time() + ( isset( $data['expires_in'] ) ? (int) $data['expires_in'] : 3600 ) );
		$current = $newest;
		if ( ! empty( $data['refresh_token'] ) && $data['refresh_token'] !== $newest ) {
			$current = (string) $data['refresh_token'];
			$hash    = hash( 'sha256', $provider . '|' . $newest );
			// The note first, so a process refused with the old token finds it at once.
			self::$rotated[ $hash ] = $current;
			self::store( 'rot_' . $hash, $current, 3600 );
			self::save( $provider . '|' . hash( 'sha256', $current ), $token );
			if ( is_callable( self::$on_rotate ) ) {
				call_user_func( self::$on_rotate, $provider, $newest, $current );
			}
		}
		// Valid under every name the account had in this request.
		foreach ( array_unique( array( $refresh, $newest, $current ) ) as $name ) {
			self::save( $provider . '|' . hash( 'sha256', $name ), $token );
		}
		return $token[0];
	}

	/**
	 * Keeps an access token, here and in the shared store.
	 *
	 * @param string $key   Key of the account.
	 * @param array  $token array( token, expires ).
	 * @return void
	 */
	private static function save( $key, array $token ) {
		self::$cache[ $key ] = $token;
		self::store( 'tok_' . hash( 'sha256', $key ), $token, max( 60, $token[1] - time() ) );
	}

	/**
	 * Asks the relay for an access token.
	 *
	 * @param string $provider Provider.
	 * @param string $refresh  Refresh token.
	 * @return array Response.
	 */
	private static function ask( $provider, $refresh ) {
		return APG_Backup_Http::request(
			'POST',
			self::relay() . 'refresh',
			array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			http_build_query(
				array_merge(
					self::$extra,
					array(
						'provider'      => $provider,
						'refresh_token' => $refresh,
					)
				)
			),
			30
		);
	}

	/**
	 * Forgets the token of an account (it was refused: the next call asks for a new one).
	 *
	 * @param string $provider Provider.
	 * @param string $refresh  Refresh token.
	 * @return void
	 */
	public static function forget( $provider, $refresh ) {
		foreach ( array_unique( array( $refresh, self::newest( $provider, $refresh ) ) ) as $name ) {
			$key = $provider . '|' . hash( 'sha256', $name );
			unset( self::$cache[ $key ] );
			self::store( 'tok_' . hash( 'sha256', $key ), null, 1 );
		}
	}

	/**
	 * Sends a request with the token, asking for a new one once if it was refused.
	 *
	 * @param string $provider Provider.
	 * @param string $refresh  Refresh token.
	 * @param string $method   Method.
	 * @param string $url      Address.
	 * @param array  $headers  Headers.
	 * @param string $body     Body.
	 * @return array Response of APG_Backup_Http::request().
	 */
	public static function call( $provider, $refresh, $method, $url, array $headers = array(), $body = '' ) {
		for ( $try = 0; $try < 2; $try++ ) {
			$headers['Authorization'] = 'Bearer ' . self::token( $provider, $refresh );
			$r                        = APG_Backup_Http::request( $method, $url, $headers, $body );
			if ( 401 !== $r['status'] ) {
				return $r;
			}
			self::forget( $provider, $refresh );
		}
		throw new APG_Backup_Error( 'not_connected', 'The cloud account refused the connection: connect it again.' );
	}
}
