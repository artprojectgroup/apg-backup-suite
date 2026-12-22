<?php
/**
 * Addresses of the network: which ones are on the Internet.
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

/**
 * Tells an address on the Internet from one of this server, of a private network or reserved,
 * for the addresses a person pastes (a migration key, the link to a ZIP): a key made up so this
 * server calls one of its own services must never be followed.
 *
 * The ranges are written out here on purpose. What the range flags of filter_var() cover changes
 * between versions of PHP: on PHP 7.4 an IPv4 address written as IPv6 (::ffff:127.0.0.1) passes
 * as public. And an IPv4 address written as IPv6 is judged as the IPv4 address it is.
 */
final class APG_Backup_Red {

	/**
	 * Ranges that are not the Internet.
	 */
	const NO_PUBLICAS = array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.88.99.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
		'::/96',
		'::ffff:0:0/96',
		'64:ff9b::/96',
		'64:ff9b:1::/48',
		'100::/64',
		'2001::/23',
		'2001:db8::/32',
		'2002::/16',
		'fc00::/7',
		'fe80::/10',
		'fec0::/10',
		'ff00::/8',
	);

	/**
	 * Proxy headers that may carry the address of the visitor, as setting => key of $_SERVER.
	 */
	const CABECERAS = array(
		'x-forwarded-for'  => 'HTTP_X_FORWARDED_FOR',
		'x-real-ip'        => 'HTTP_X_REAL_IP',
		'cf-connecting-ip' => 'HTTP_CF_CONNECTING_IP',
	);

	/**
	 * Ranges Cloudflare publishes (cloudflare.com/ips): with its header and no list of proxies,
	 * these are the ones trusted. Only Cloudflare sends that header from them.
	 */
	const CLOUDFLARE = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	/**
	 * Own networks: a proxy here is one of the server (a load balancer, a reverse proxy).
	 */
	const PROPIAS = array( '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8', '169.254.0.0/16', '100.64.0.0/10', '::1/128', 'fc00::/7', 'fe80::/10' );

	/**
	 * The address of the visitor, the one place of the plugin that answers it (the limits of
	 * attempts act on it). A proxy header counts only when the connection comes from a proxy
	 * trusted: one of the list, or, with no list, one of the own network (or of Cloudflare, with
	 * its header). Anyone who reaches the website directly sends that header too.
	 *
	 * @param array    $server  $_SERVER, or the part of it with REMOTE_ADDR and the header.
	 * @param string   $header  Key of CABECERAS chosen in the settings, or '' for none.
	 * @param string[] $proxies Addresses or ranges of the proxies in front of the website.
	 * @return string
	 */
	public static function client_ip( array $server, $header = '', array $proxies = array() ) {
		$remote = self::unmap_ipv4( isset( $server['REMOTE_ADDR'] ) ? (string) $server['REMOTE_ADDR'] : '' );
		if ( ! filter_var( $remote, FILTER_VALIDATE_IP ) ) {
			return '0.0.0.0';
		}
		$key = isset( self::CABECERAS[ $header ] ) ? self::CABECERAS[ $header ] : '';
		if ( '' === $key || empty( $server[ $key ] ) || ! is_string( $server[ $key ] ) ) {
			return $remote;
		}
		$proxies = array_values( array_filter( array_map( 'trim', $proxies ), 'strlen' ) );
		if ( $proxies ) {
			$trusted = self::in_any( $remote, $proxies );
		} else {
			$trusted = self::in_any( $remote, self::PROPIAS ) || ( 'cf-connecting-ip' === $header && self::in_any( $remote, self::CLOUDFLARE ) );
		}
		if ( ! $trusted ) {
			return $remote;
		}
		$client = self::from_chain( $server[ $key ] );
		return '' !== $client ? $client : $remote;
	}

	/**
	 * The visitor of a chain "a, b, c": read from the right, because each proxy adds at the end
	 * the address it saw and keeps in front whatever the visitor sent.
	 *
	 * @param string $value Value of the header.
	 * @return string
	 */
	public static function from_chain( $value ) {
		$nearest = '';
		foreach ( array_reverse( explode( ',', (string) $value ) ) as $entry ) {
			$address = self::unmap_ipv4( trim( $entry ) );
			// Nothing to the left of what is not an address can be told from what the visitor wrote.
			if ( ! filter_var( $address, FILTER_VALIDATE_IP ) ) {
				break;
			}
			// An address of the own network is one more proxy: on to the next.
			if ( ! self::in_any( $address, self::PROPIAS ) ) {
				return $address;
			}
			if ( '' === $nearest ) {
				$nearest = $address;
			}
		}
		return $nearest;
	}

	/**
	 * A list of proxies as it is saved: exact addresses and ranges only, never a range so wide
	 * that it trusts the whole Internet.
	 *
	 * @param string $text One per line (or separated by commas or spaces).
	 * @return string[] What is valid.
	 */
	public static function proxy_list( $text ) {
		$out = array();
		foreach ( preg_split( '/[\s,]+/', (string) $text ) as $item ) {
			$parts = explode( '/', $item, 2 );
			$ip    = $parts[0];
			if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				continue;
			}
			$max = false !== strpos( $ip, ':' ) ? 128 : 32;
			if ( isset( $parts[1] ) && ( ! ctype_digit( $parts[1] ) || (int) $parts[1] > $max || (int) $parts[1] < ( 128 === $max ? 16 : 8 ) ) ) {
				continue;
			}
			$out[] = $item;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Whether an address is in one of some ranges.
	 *
	 * @param string   $address Address.
	 * @param string[] $ranges  Ranges.
	 * @return bool
	 */
	private static function in_any( $address, array $ranges ) {
		foreach ( $ranges as $range ) {
			if ( self::in_range( $address, (string) $range ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * An IPv4 address written as IPv6 (::ffff:203.0.113.7), as the IPv4 address it is.
	 *
	 * @param string $address Address.
	 * @return string
	 */
	public static function unmap_ipv4( $address ) {
		$address = trim( (string) $address, " \t[]" );
		if ( ! filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $address;
		}
		$packed = inet_pton( $address );
		if ( false !== $packed && 16 === strlen( $packed ) && str_repeat( "\0", 10 ) . "\xff\xff" === substr( $packed, 0, 12 ) ) {
			$ipv4 = inet_ntop( substr( $packed, 12 ) );
			return false === $ipv4 ? $address : $ipv4;
		}
		return $address;
	}

	/**
	 * Whether an address is on the Internet.
	 *
	 * @param string $address Address.
	 * @return bool
	 */
	public static function public_ip( $address ) {
		$address = self::unmap_ipv4( $address );
		if ( ! filter_var( $address, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		foreach ( self::NO_PUBLICAS as $range ) {
			if ( self::in_range( $address, $range ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The addresses of a name, IPv4 and IPv6 (the name itself when it is an address).
	 *
	 * @param string $host Name or address.
	 * @return string[]
	 */
	public static function resolve( $host ) {
		$host = trim( (string) $host, '[]' );
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return array( $host );
		}
		$ips = (array) gethostbynamel( $host );
		if ( function_exists( 'dns_get_record' ) ) {
			foreach ( (array) @dns_get_record( $host, DNS_AAAA ) as $record ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A name without IPv6 is not an error.
				if ( ! empty( $record['ipv6'] ) ) {
					$ips[] = (string) $record['ipv6'];
				}
			}
		}
		return array_values( array_unique( array_filter( $ips ) ) );
	}

	/**
	 * The addresses of a name when every one of them is on the Internet, or an empty list: a
	 * name with one address inside a private network is refused whole.
	 *
	 * @param string $host Name or address.
	 * @return string[]
	 */
	public static function public_ips( $host ) {
		$ips = self::resolve( $host );
		foreach ( $ips as $ip ) {
			if ( ! self::public_ip( $ip ) ) {
				return array();
			}
		}
		return $ips;
	}

	/**
	 * The line of CURLOPT_RESOLVE that ties a request to an address already checked, so the name
	 * is not asked again (and cannot answer something else) when the connection is made.
	 *
	 * @param string $url Address of the request.
	 * @return string|null "host:port:ip", or null when the host is an address already.
	 * @throws APG_Backup_Error When the name has an address that is not on the Internet, or none.
	 */
	public static function pin( $url ) {
		$parts = parse_url( (string) $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Runs without WordPress too.
		$host  = isset( $parts['host'] ) ? trim( (string) $parts['host'], '[]' ) : '';
		$port  = isset( $parts['port'] ) ? (int) $parts['port'] : ( isset( $parts['scheme'] ) && 'http' === strtolower( $parts['scheme'] ) ? 80 : 443 );
		$ips   = '' === $host ? array() : self::public_ips( $host );
		if ( ! $ips ) {
			throw new APG_Backup_Error( 'migration_address', 'The address of the other website does not point to the Internet.' );
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return null;
		}
		$ip = $ips[0];
		foreach ( $ips as $candidate ) {
			if ( filter_var( $candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				$ip = $candidate;
				break;
			}
		}
		return $host . ':' . $port . ':' . ( false !== strpos( $ip, ':' ) ? '[' . $ip . ']' : $ip );
	}

	/**
	 * Whether an address is inside a range (a range without a mask is one address).
	 *
	 * @param string $address Address.
	 * @param string $range   Range, as address/bits.
	 * @return bool
	 */
	private static function in_range( $address, $range ) {
		$parts  = explode( '/', $range, 2 );
		$a      = filter_var( $address, FILTER_VALIDATE_IP ) ? inet_pton( $address ) : false;
		$subnet = filter_var( $parts[0], FILTER_VALIDATE_IP ) ? inet_pton( $parts[0] ) : false;
		if ( false === $a || false === $subnet || strlen( $a ) !== strlen( $subnet ) ) {
			return false;
		}
		$bits = isset( $parts[1] ) ? (int) $parts[1] : 8 * strlen( $a );
		if ( $bits < 0 || $bits > 8 * strlen( $a ) ) {
			return false;
		}
		$bytes = intdiv( $bits, 8 );
		$rest  = $bits % 8;
		if ( substr( $a, 0, $bytes ) !== substr( $subnet, 0, $bytes ) ) {
			return false;
		}
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
		return ( ord( $a[ $bytes ] ) & $mask ) === ( ord( $subnet[ $bytes ] ) & $mask );
	}
}
