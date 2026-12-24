<?php
/**
 * What every source of the switch shares (D-019).
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * A plugin of backups replaced by this one: found, read without loading it, deactivated. Each
 * source (relevo/class-apg-backup-relevo-*.php) says where its settings live and how they become
 * those of this plugin; this class has the rest: whether it is installed and active, how it is
 * deactivated with its scheduled tasks, and how a destination of it is written here.
 *
 * Every destination keeps the backups of this plugin in its own folder (apg-backup-suite) inside
 * the folder the old plugin used, so the old backups and the new ones never mix.
 */
abstract class APG_Backup_Relevo_Origen {

	/**
	 * Main file of the plugin (folder/file.php).
	 */
	const FILE = '';

	/**
	 * Other main files of the same plugin (its free or older edition).
	 */
	const OTROS = array();

	/**
	 * Its scheduled tasks, removed when it is deactivated.
	 */
	const CRON = array();

	/**
	 * Folder of this plugin inside the folder of the old one.
	 */
	const SUBCARPETA = 'apg-backup-suite';

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return '';
	}

	/**
	 * Whether it holds settings worth bringing (it was set up, not only installed).
	 *
	 * @return bool
	 */
	protected static function configured() {
		return false;
	}

	/**
	 * Main files of the plugin, those that exist.
	 *
	 * @return string[]
	 */
	protected static function files() {
		return array_values(
			array_filter(
				array_merge( array( static::FILE ), static::OTROS ),
				function ( $file ) {
					return '' !== $file && file_exists( WP_PLUGIN_DIR . '/' . $file );
				}
			)
		);
	}

	/**
	 * Whether it is installed and was set up on this website.
	 *
	 * @return bool
	 */
	public static function found() {
		return (bool) static::files() && static::configured();
	}

	/**
	 * Whether a file of the plugin is active, on the network or on the main site.
	 *
	 * @param string $file Main file.
	 * @return bool
	 */
	protected static function is_active( $file ) {
		if ( is_multisite() ) {
			if ( isset( ( (array) get_site_option( 'active_sitewide_plugins', array() ) )[ $file ] ) ) {
				return true;
			}
			return in_array( $file, (array) get_blog_option( get_main_site_id(), 'active_plugins', array() ), true );
		}
		return in_array( $file, (array) get_option( 'active_plugins', array() ), true );
	}

	/**
	 * Whether it is active.
	 *
	 * @return bool
	 */
	public static function active() {
		foreach ( static::files() as $file ) {
			if ( static::is_active( $file ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether it is in the middle of a backup: it is never deactivated then.
	 *
	 * @return bool
	 */
	public static function busy() {
		return false;
	}

	/**
	 * Deactivates it and removes its scheduled tasks. Its settings and its backups stay.
	 *
	 * @return bool Whether it was deactivated.
	 */
	public static function deactivate() {
		if ( static::busy() ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		foreach ( static::files() as $file ) {
			$network = is_multisite() && isset( ( (array) get_site_option( 'active_sitewide_plugins', array() ) )[ $file ] );
			$main    = is_multisite() && ! $network && get_current_blog_id() !== get_main_site_id();
			if ( $main ) {
				switch_to_blog( get_main_site_id() );
			}
			deactivate_plugins( $file, false, $network );
			if ( $main ) {
				restore_current_blog();
			}
		}
		foreach ( static::CRON as $hook ) {
			wp_unschedule_hook( $hook );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( static::CRON as $hook ) {
				as_unschedule_all_actions( $hook );
			}
		}
		return ! static::active();
	}

	/**
	 * Passphrase of its encrypted backups ('' when there is none).
	 *
	 * @return string
	 */
	public static function passphrase() {
		return '';
	}

	/**
	 * Settings of this plugin from its own. Only what it sets.
	 *
	 * @return array
	 */
	public static function settings() {
		return array();
	}

	/**
	 * Its destinations, as destinations of this plugin.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array List of array( dest, old, check, connect, off ).
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped = array();
		return array();
	}

	/**
	 * An option of the main site (also on a network).
	 *
	 * @param string $key     Option.
	 * @param mixed  $default Value when it is not there.
	 * @return mixed
	 */
	protected static function main_option( $key, $default = null ) {
		return is_multisite() ? get_blog_option( get_main_site_id(), $key, $default ) : get_option( $key, $default );
	}

	/**
	 * The frequency of this plugin for some hours between backups: the longest one that is not
	 * longer, so a website is never backed up less often than before (6 h → 4, 48 h → 24).
	 *
	 * @param float $hours Hours (0 = only by hand).
	 * @return int
	 */
	protected static function hours( $hours ) {
		if ( $hours <= 0 ) {
			return 0;
		}
		$best = 1;
		foreach ( APG_Backup_Settings::FRECUENCIAS as $every ) {
			if ( $every && $every <= $hours + 0.01 ) {
				$best = max( $best, $every );
			}
		}
		return $best;
	}

	/**
	 * Hours between backups and time of a cron expression of five fields ("m h dom mon dow").
	 *
	 * @param string $cron Expression.
	 * @return array array( hours (0 when it cannot be read), start time "HH:MM" or '' ).
	 */
	protected static function cron( $cron ) {
		$f = preg_split( '/\s+/', trim( (string) $cron ) );
		if ( 5 !== count( $f ) || ! preg_match( '/^\d+$/', $f[0] ) ) {
			return array( 0, '' );
		}
		list( $m, $h, $dom, $mon, $dow ) = $f;
		if ( '*' === $h && '*' === $dom && '*' === $dow ) {
			return array( 1, '' );
		}
		if ( preg_match( '#^\*/(\d+)$#', $h, $x ) && '*' === $dom && '*' === $dow ) {
			return array( self::hours( (int) $x[1] ), '' );
		}
		if ( ! preg_match( '/^\d+$/', $h ) ) {
			return array( 0, '' );
		}
		$time = sprintf( '%02d:%02d', min( 23, (int) $h ), min( 59, (int) $m ) );
		if ( '*' === $dom && '*' === $dow ) {
			return array( 24, $time );
		}
		if ( preg_match( '#^\*/(\d+)$#', $dom, $x ) && '*' === $dow ) {
			return array( self::hours( 24 * (int) $x[1] ), $time );
		}
		if ( '*' === $dom && '*' !== $dow ) {
			return array( preg_match( '/^\d$/', $dow ) ? 168 : 24, $time );
		}
		if ( preg_match( '/^\d+$/', $dom ) && '*' === $dow ) {
			return array( 720, $time );
		}
		return array( 0, '' );
	}

	/**
	 * Hours between backups of a schedule of WP-Cron, by its name.
	 *
	 * @param string $name Name of the schedule (daily, weekly, itbub-daily…).
	 * @return float 0 when it is not known.
	 */
	protected static function schedule_hours( $name ) {
		$name      = (string) $name;
		$schedules = function_exists( 'wp_get_schedules' ) ? wp_get_schedules() : array();
		if ( isset( $schedules[ $name ]['interval'] ) ) {
			return (int) $schedules[ $name ]['interval'] / HOUR_IN_SECONDS;
		}
		$known = array(
			'hourly'        => 1,
			'quarterdaily'  => 6,
			'twicedaily'    => 12,
			'daily'         => 24,
			'everyotherday' => 48,
			'twiceweekly'   => 84,
			'weekly'        => 168,
			'fortnightly'   => 336,
			'twicemonthly'  => 360,
			'monthly'       => 720,
			'quarterly'     => 2160,
			'twiceyearly'   => 4380,
			'yearly'        => 8760,
		);
		$name  = preg_replace( '/^itbub-/', '', $name );
		return isset( $known[ $name ] ) ? (float) $known[ $name ] : 0;
	}

	/**
	 * The exclusions of this plugin with some more patterns.
	 *
	 * @param string[] $patterns Patterns, relative to wp-content (uploads/… for the uploads).
	 * @return string
	 */
	protected static function exclude( array $patterns ) {
		$now = preg_split( '/\R/', (string) APG_Backup_Settings::get( 'exclude' ) );
		return implode( "\n", array_values( array_unique( array_filter( array_merge( $now, $patterns ), 'strlen' ) ) ) );
	}

	/**
	 * A path of the server as a pattern of the exclusions: relative to wp-content, or null when
	 * it is outside it.
	 *
	 * @param string $path Absolute path, or relative to the folder of WordPress.
	 * @return string|null
	 */
	protected static function content_pattern( $path ) {
		$path    = wp_normalize_path( trim( (string) $path ) );
		$content = rtrim( wp_normalize_path( WP_CONTENT_DIR ), '/' );
		$abspath = rtrim( wp_normalize_path( ABSPATH ), '/' );
		if ( '' === $path ) {
			return null;
		}
		if ( 0 !== strpos( $path, '/' ) && ! preg_match( '#^[A-Za-z]:/#', $path ) ) {
			$path = $abspath . '/' . ltrim( $path, '/' );
		}
		$path = rtrim( $path, '/' );
		if ( 0 !== strpos( $path . '/', $content . '/' ) || $path === $content ) {
			return null;
		}
		return substr( $path, strlen( $content ) + 1 );
	}

	/**
	 * Valid addresses out of a list or a text.
	 *
	 * @param mixed $list Addresses, separated by commas, semicolons or spaces.
	 * @return string Separated by commas ('' when none is valid).
	 */
	protected static function emails( $list ) {
		$list = is_array( $list ) ? $list : preg_split( '/[\s,;]+/', (string) $list );
		return implode( ',', array_values( array_unique( array_filter( array_map( 'trim', array_map( 'strval', $list ) ), 'is_email' ) ) ) );
	}

	/**
	 * Builds an imported destination.
	 *
	 * @param string $type    Type of destination of this plugin.
	 * @param string $where   Server, bucket or container, for its name.
	 * @param array  $config  Configuration, with the folder of this plugin.
	 * @param string $old     Folder of the old backups.
	 * @param array  $check   Checks before the first backup (tls, region, b2).
	 * @param bool   $connect Whether it needs «Connect» (OAuth).
	 * @param bool   $off     Whether it cannot work here (it stays switched off).
	 * @return array
	 */
	protected static function item( $type, $where, array $config, $old, array $check = array(), $connect = false, $off = false ) {
		$types = APG_Backup_Destinos::types();
		$label = $connect ? $where : ( isset( $types[ $type ] ) ? $types[ $type ]['label'] : strtoupper( $type ) ) . ' — ' . $where; // The free version has fewer types: it is left out by its name.
		return array(
			'dest'    => array(
				'type'    => $type,
				'label'   => $label,
				'enabled' => ! $connect && ! $off,
				'config'  => $config,
			),
			'old'     => array_merge( $config, array( 'path' => 'local' === $type ? untrailingslashit( (string) $old ) : trim( (string) $old, '/' ) ) ),
			'check'   => $check,
			'connect' => $connect,
			'off'     => $off,
		);
	}

	/**
	 * A destination the old plugin had switched off: brought with its data, switched off too, and
	 * said in the notice. Leaving it out looked like a destination lost (seen on a real site).
	 *
	 * @param array|null $item Imported destination.
	 * @return array|null
	 */
	public static function paused( $item ) {
		if ( is_array( $item ) ) {
			$item['dest']['enabled'] = false;
			$item['paused']          = true;
		}
		return $item;
	}

	/**
	 * Leaves out the folder of this server when there is another storage. One switched off does
	 * not count: with nothing else, the old plugin kept its backups on this server.
	 *
	 * @param array $out Imported destinations.
	 * @return array
	 */
	protected static function local_only_alone( array $out ) {
		$remote = array_filter(
			$out,
			function ( $item ) {
				return 'local' !== $item['dest']['type'];
			}
		);
		$on     = array_filter(
			$remote,
			function ( $item ) {
				return empty( $item['paused'] );
			}
		);
		return array_values( $on ? $remote : $out );
	}

	/**
	 * Folder of this plugin inside a folder of the old one.
	 *
	 * @param string $path Folder of the old plugin.
	 * @return string
	 */
	protected static function sub( $path ) {
		$path = trim( str_replace( '\\', '/', (string) $path ), '/' );
		return ( '' === $path ? '' : $path . '/' ) . static::SUBCARPETA;
	}

	/**
	 * An FTP server.
	 *
	 * @param string $address Host, with ":port" or a scheme if it has them.
	 * @param int    $port    Port when the address has none (0 for 21).
	 * @param string $user    User.
	 * @param string $pass    Password.
	 * @param string $path    Folder of the old backups.
	 * @param bool   $tls     Whether it used FTPS (explicit).
	 * @param bool   $passive Passive mode.
	 * @return array|null
	 */
	protected static function ftp( $address, $port, $user, $pass, $path, $tls, $passive = true ) {
		$host = preg_replace( '#^(ftps?|ftpes)://#i', '', trim( (string) $address ) );
		$host = rtrim( $host, '/' );
		if ( preg_match( '/^(.+):(\d+)$/', $host, $m ) ) {
			$host = $m[1];
			$port = (int) $m[2];
		}
		if ( '' === $host ) {
			return null;
		}
		$port   = $port ? (int) $port : 21;
		$config = array(
			'host'     => $host,
			'port'     => $port,
			'user'     => (string) $user,
			'password' => (string) $pass,
			'path'     => static::sub( $path ),
			'tls'      => (bool) $tls,
			'passive'  => (bool) $passive,
		);
		// FTPS tried first, and plain FTP if the server has no TLS (the first check); port 990
		// is implicit FTPS, which PHP cannot use: switched off.
		return static::item( 'ftp', $host, $config, $path, $tls ? array( 'tls' ) : array(), false, 990 === $port );
	}

	/**
	 * An SFTP server.
	 *
	 * @param string $address Host, with ":port" if it has one.
	 * @param int    $port    Port (0 for 22).
	 * @param string $user    User.
	 * @param string $pass    Password.
	 * @param string $key     Private key (PEM), '' for none.
	 * @param string $path    Folder of the old backups.
	 * @return array|null
	 */
	protected static function sftp( $address, $port, $user, $pass, $key, $path ) {
		$host = preg_replace( '#^s?ftps?://#i', '', trim( (string) $address ) );
		if ( preg_match( '/^(.+):(\d+)$/', $host, $m ) ) {
			$host = $m[1];
			$port = (int) $m[2];
		}
		if ( '' === $host ) {
			return null;
		}
		$config = array(
			'host'     => $host,
			'port'     => $port ? (int) $port : 22,
			'user'     => (string) $user,
			'password' => (string) $pass,
			'key'      => (string) $key,
			'path'     => static::sub( $path ),
		);
		return static::item( 'sftp', $host, $config, $path );
	}

	/**
	 * A bucket of Amazon S3 (its region found by the first check when it is not known) or of a
	 * service compatible with S3.
	 *
	 * @param string $access   Access key.
	 * @param string $secret   Secret key.
	 * @param string $bucket   Bucket.
	 * @param string $path     Folder of the old backups in the bucket.
	 * @param string $region   Region ('' when it is not known).
	 * @param string $endpoint Host of a compatible service ('' for Amazon).
	 * @param bool   $path_style Whether the compatible service wants the bucket in the path.
	 * @return array|null
	 */
	protected static function s3( $access, $secret, $bucket, $path, $region = '', $endpoint = '', $path_style = false ) {
		$bucket   = trim( (string) $bucket, '/ ' );
		$endpoint = preg_replace( '#^https?://#', '', rtrim( trim( (string) $endpoint ), '/' ) );
		if ( '' === $bucket || '' === (string) $access ) {
			return null;
		}
		$config = array(
			'access_key' => (string) $access,
			'secret_key' => (string) $secret,
			'bucket'     => $bucket,
			'path'       => static::sub( $path ),
		);
		if ( '' === $endpoint || preg_match( '/(^|\.)amazonaws\.com$/', $endpoint ) ) {
			$config['endpoint'] = 's3.{region}.amazonaws.com'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- The bucket of the user, where the backups go; nothing is loaded from it.
			$config['region']   = '' !== (string) $region ? (string) $region : 'us-east-1';
			return static::item( 's3', $bucket, $config, $path, '' === (string) $region ? array( 'region' ) : array() );
		}
		$config['endpoint']   = $endpoint;
		$config['region']     = '' !== (string) $region ? (string) $region : ( preg_match( '/^s3[.-]([a-z]{2}-[a-z]+-\d+)\./', $endpoint, $m ) ? $m[1] : 'us-east-1' );
		$config['path_style'] = (bool) $path_style;
		return static::item( 's3compatible', $bucket, $config, $path );
	}

	/**
	 * A cloud connected with OAuth through the app of the old plugin: created here, switched
	 * off, waiting for «Connect».
	 *
	 * @param string $type   gdrive, dropbox or onedrive.
	 * @param string $folder Folder of the old backups.
	 * @return array
	 */
	protected static function cloud( $type, $folder ) {
		$all = APG_Backup_Destinos::types();
		return static::item( $type, $all[ $type ]['label'], array( 'path' => static::sub( $folder ) ), $folder, array(), true );
	}

	/**
	 * A folder of this server.
	 *
	 * @param string $old Folder of the old backups.
	 * @param string $new Folder for the backups of this plugin ('' for one beside WordPress).
	 * @return array
	 */
	protected static function local( $old, $new = '' ) {
		return array(
			'dest'    => array(
				'type'    => 'local',
				'label'   => __( 'Folder of this server', 'apg-backup-suite' ),
				'enabled' => true,
				'config'  => array( 'path' => '' !== $new ? untrailingslashit( $new ) : trailingslashit( dirname( ABSPATH ) ) . 'apg-backups' ),
			),
			'old'     => array( 'path' => untrailingslashit( (string) $old ) ),
			'check'   => array(),
			'connect' => false,
			'off'     => false,
		);
	}
}
