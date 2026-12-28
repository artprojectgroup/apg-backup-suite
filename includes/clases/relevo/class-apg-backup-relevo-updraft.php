<?php
/**
 * Switch from UpdraftPlus (free and Premium): its settings, read without loading it.
 *
 * Where everything lives and why is in docs/importar/updraftplus.md (D-019).
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads the settings of UpdraftPlus and turns them into settings and destinations of this plugin.
 *
 * On a network with its Multisite add-on every setting is a key of the network option
 * `updraftplus_options`; otherwise each one is an option of the main site. The storages are
 * `updraft_<method>`, with several instances ('version' => 1, 'settings' => id => fields) or,
 * in older installations, the fields alone. Secrets are kept in plain text by UpdraftPlus, except
 * the Dropbox token, which is not used: a cloud with OAuth is connected again here, because its
 * permission belongs to the app of UpdraftPlus.
 */
final class APG_Backup_Relevo_Updraft {

	/**
	 * Slug of the source.
	 */
	const SLUG = 'updraftplus';

	/**
	 * Main file of the plugin.
	 */
	const FILE = 'updraftplus/updraftplus.php';

	/**
	 * Folder, inside the folder of UpdraftPlus on each destination, where this plugin keeps its
	 * repository: the old sets and the new backups never mix.
	 */
	const SUBCARPETA = 'apg-backup-suite';

	/**
	 * Cron hooks of UpdraftPlus, which has no deactivation hook and leaves them behind.
	 */
	const CRON = array(
		'updraft_backup',
		'updraft_backup_database',
		'updraft_backup_increments',
		'updraft_backup_resume',
		'updraft_backup_all',
		'updraft_backupnow_backup',
		'updraft_backupnow_backup_all',
		'updraft_backupnow_backup_database',
		'updraftplus_clean_temporary_files',
		'puc_cron_check_updates-updraftplus',
		'updraftplus_temporary_clone_refresh_connection',
		'ud_wp_maybe_auto_update',
		'updraftplus_migration_token_cleanup',
	);

	/**
	 * Hours between backups of each interval of UpdraftPlus (0 = only by hand).
	 */
	const INTERVALOS = array(
		'manual'      => 0,
		'everyhour'   => 1,
		'every2hours' => 2,
		'every4hours' => 4,
		'every8hours' => 8,
		'twicedaily'  => 12,
		'daily'       => 24,
		'weekly'      => 168,
		'fortnightly' => 336,
		'monthly'     => 720,
	);

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'UpdraftPlus';
	}

	/**
	 * Whether UpdraftPlus is installed and was set up on this website.
	 *
	 * @return bool
	 */
	public static function found() {
		if ( ! file_exists( WP_PLUGIN_DIR . '/' . self::FILE ) ) {
			return false;
		}
		return is_array( get_site_option( 'updraftplus_options' ) ) || null !== self::option( 'updraft_interval' ) || null !== self::option( 'updraft_service' );
	}

	/**
	 * Whether UpdraftPlus is active, on the network or on the main site.
	 *
	 * @return bool
	 */
	public static function active() {
		if ( is_multisite() ) {
			$network = (array) get_site_option( 'active_sitewide_plugins', array() );
			if ( isset( $network[ self::FILE ] ) ) {
				return true;
			}
			return in_array( self::FILE, (array) get_blog_option( get_main_site_id(), 'active_plugins', array() ), true );
		}
		return in_array( self::FILE, (array) get_option( 'active_plugins', array() ), true );
	}

	/**
	 * Whether UpdraftPlus is in the middle of a backup: it is never deactivated then. A task to
	 * go on with one that is more than a day late belongs to a backup that died: UpdraftPlus
	 * leaves it behind, and it kept the switch waiting forever.
	 *
	 * @return bool
	 */
	public static function busy() {
		foreach ( (array) _get_cron_array() as $time => $hooks ) {
			if ( isset( $hooks['updraft_backup_resume'] ) && (int) $time > time() - DAY_IN_SECONDS ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Deactivates UpdraftPlus and removes its scheduled tasks. Its settings and its backups stay
	 * where they are: the backups go away one by one as they are converted.
	 *
	 * @return bool Whether it was deactivated.
	 */
	public static function deactivate() {
		if ( self::busy() ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$network = is_multisite() && isset( ( (array) get_site_option( 'active_sitewide_plugins', array() ) )[ self::FILE ] );
		$main    = is_multisite() && ! $network && get_current_blog_id() !== get_main_site_id();
		if ( $main ) {
			switch_to_blog( get_main_site_id() );
		}
		deactivate_plugins( self::FILE, false, $network );
		foreach ( self::CRON as $hook ) {
			wp_unschedule_hook( $hook );
		}
		if ( $main ) {
			restore_current_blog();
		}
		return ! self::active();
	}

	/**
	 * One setting of UpdraftPlus, or null when it is not there.
	 *
	 * @param string $key Name of the setting.
	 * @return mixed
	 */
	public static function option( $key ) {
		$network = get_site_option( 'updraftplus_options' );
		if ( is_array( $network ) ) {
			return array_key_exists( $key, $network ) ? $network[ $key ] : null;
		}
		$value = is_multisite() ? get_blog_option( get_main_site_id(), $key, null ) : get_option( $key, null );
		return false === $value ? null : $value;
	}

	/**
	 * Passphrase of the encrypted databases ('' when there is none).
	 *
	 * @return string
	 */
	public static function passphrase() {
		return (string) self::option( 'updraft_encryptionphrase' );
	}




	/**
	 * Settings of this plugin from those of UpdraftPlus. Only what UpdraftPlus sets; the rest
	 * keeps its default.
	 *
	 * @return array Settings for APG_Backup_Settings::save().
	 */
	public static function settings() {
		$s     = array();
		$files = (string) self::option( 'updraft_interval' );
		$db    = (string) self::option( 'updraft_interval_database' );
		if ( '' !== $files ) {
			$s['files_every'] = isset( self::INTERVALOS[ $files ] ) ? self::INTERVALOS[ $files ] : 24;
		}
		if ( '' !== $db ) {
			$s['db_every'] = isset( self::INTERVALOS[ $db ] ) ? self::INTERVALOS[ $db ] : 24;
		}
		$start = (string) self::option( 'updraft_starttime_files' );
		if ( preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $start ) ) {
			$s['start_time'] = $start;
		}

		// Retention: UpdraftPlus keeps the last N sets (files and database each); with its extra
		// rules it also thins older ones, which is what the daily, weekly and monthly copies do.
		$retain = max( absint( self::option( 'updraft_retain' ) ), absint( self::option( 'updraft_retain_db' ) ) );
		if ( $retain ) {
			$s['keep_last'] = $retain;
			$extra          = self::option( 'updraft_retain_extrarules' );
			if ( empty( $extra['files'] ) && empty( $extra['db'] ) ) {
				$s['keep_daily']   = 0;
				$s['keep_weekly']  = 0;
				$s['keep_monthly'] = 0;
			}
		}

		// Parts and exclusions.
		foreach ( array( 'plugins', 'themes', 'uploads', 'others' ) as $part ) {
			$on = self::option( 'updraft_include_' . $part );
			if ( null !== $on ) {
				$s[ 'include_' . $part ] = (bool) absint( $on );
			}
		}
		$core = self::option( 'updraft_include_wpcore' );
		if ( null !== $core ) {
			$s['include_core'] = (bool) absint( $core );
		}
		$exclude = array();
		foreach ( self::patterns( 'updraft_include_others_exclude' ) as $pattern ) {
			$exclude[] = $pattern;
		}
		foreach ( self::patterns( 'updraft_include_uploads_exclude' ) as $pattern ) {
			$exclude[] = 'uploads/' . $pattern;
		}
		if ( $exclude ) {
			$s['exclude'] = implode( "\n", array_merge( preg_split( '/\R/', (string) APG_Backup_Settings::get( 'exclude' ) ), $exclude ) );
		}

		// Reports: UpdraftPlus mails every backup, or only warnings with its Reporting add-on.
		$email = self::option( 'updraft_email' );
		$to    = array_values( array_filter( array_map( 'trim', is_array( $email ) ? $email : explode( ',', (string) $email ) ), 'is_email' ) );
		if ( $to ) {
			$s['report_email'] = implode( ',', $to );
			$only_warnings     = self::option( 'updraft_report_warningsonly' );
			$s['report_on']    = is_array( $only_warnings ) && $only_warnings ? 'errors' : 'always';
		}

		return $s;
	}

	/**
	 * Patterns of an exclusion list of UpdraftPlus (comma separated).
	 *
	 * @param string $key Setting.
	 * @return array
	 */
	private static function patterns( $key ) {
		$list = array();
		foreach ( explode( ',', (string) self::option( $key ) ) as $pattern ) {
			$pattern = trim( str_replace( '\\', '/', $pattern ), "/ \t" );
			if ( '' !== $pattern ) {
				$list[] = $pattern;
			}
		}
		return $list;
	}

	/**
	 * Methods of storage chosen in UpdraftPlus.
	 *
	 * @return array
	 */
	public static function services() {
		$service = self::option( 'updraft_service' );
		$list    = is_array( $service ) ? $service : explode( ',', (string) $service );
		$list    = array_values(
			array_unique(
				array_filter(
					array_map( 'trim', array_map( 'strval', $list ) ),
					static function ( $s ) {
						return '' !== $s && 'none' !== $s;
					}
				)
			)
		);
		return $list;
	}

	/**
	 * Instances of a method of storage: those switched on, or those switched off.
	 *
	 * @param string $method Method.
	 * @param bool   $on     Which ones.
	 * @return array Instance ID => fields.
	 */
	public static function instances( $method, $on = true ) {
		$opt = self::option( 'updraft_' . $method );
		if ( ! is_array( $opt ) ) {
			return array();
		}
		$list = isset( $opt['version'], $opt['settings'] ) && is_array( $opt['settings'] ) ? $opt['settings'] : array( 'default' => $opt );
		$out  = array();
		foreach ( $list as $id => $fields ) {
			if ( is_array( $fields ) && ( ! isset( $fields['instance_enabled'] ) || ! empty( $fields['instance_enabled'] ) ) === $on ) {
				$out[ (string) $id ] = $fields;
			}
		}
		return $out;
	}

	/**
	 * Destinations of this plugin from the storages of UpdraftPlus.
	 *
	 * Each one is array( dest => what APG_Backup_Destinos::save() takes, old => where the sets of
	 * UpdraftPlus are on it (the same configuration with their folder), check => what to check
	 * before the first backup ('tls', 'region', 'b2'), connect => whether it needs «Connect»).
	 * Methods with no equivalent go to the list of skipped ones.
	 *
	 * @param array $skipped Methods not imported (out).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped  = array();
		$out      = array();
		$services = self::services();

		// Without a remote storage, UpdraftPlus kept its sets on this server.
		if ( ! $services ) {
			return array( self::this_server() );
		}

		foreach ( $services as $method ) {
			$instances = self::instances( $method );
			$paused    = self::instances( $method, false );
			if ( ! $instances && ! $paused && in_array( $method, array( 'googledrive', 'dropbox', 'onedrive' ), true ) ) {
				$instances = array( 'default' => array() );
			}
			if ( ! $instances && ! $paused ) {
				$skipped[] = self::method_name( $method );
				continue;
			}
			foreach ( array_merge( array_values( $instances ), array_values( $paused ) ) as $i => $fields ) {
				$off  = $i >= count( $instances );
				$item = self::destination( $method, $fields );
				if ( $off && ( null === $item || ( $item['connect'] && ! array_filter( array_intersect_key( $fields, array_flip( array( 'token', 'tk_access_token', 'refresh_token' ) ) ) ) ) ) ) {
					continue; // Switched off and never filled in, or a cloud never connected: nothing to bring.
				}
				if ( null === $item ) {
					$skipped[] = self::method_name( $method );
					continue;
				}
				$label                 = isset( $fields['instance_label'] ) && '' !== trim( (string) $fields['instance_label'] ) ? (string) $fields['instance_label'] : $item['dest']['label'];
				$item['dest']['label'] = sprintf( /* translators: %s: name of the destination. */ __( '%s (from UpdraftPlus)', 'apg-backup-suite' ), $label );
				$out[]                 = $off ? APG_Backup_Relevo_Origen::paused( $item ) : $item;
			}
		}
		$skipped = array_values( array_unique( $skipped ) );
		// All of them switched off: its sets stayed on this server.
		if ( ( $out || ! $skipped ) && count( $out ) === count( array_filter( array_column( $out, 'paused' ) ) ) ) {
			$out[] = self::this_server();
		}
		return $out;
	}

	/**
	 * The folder of this server, with where UpdraftPlus kept its sets on it.
	 *
	 * @return array
	 */
	private static function this_server() {
		$dir = (string) self::option( 'updraft_dir' );
		$dir = '' === $dir ? 'updraft' : $dir;
		$dir = 0 === strpos( $dir, '/' ) || preg_match( '#^[A-Za-z]:[\\\\/]#', $dir ) ? $dir : trailingslashit( WP_CONTENT_DIR ) . $dir;
		return array(
			'dest'    => array(
				'type'    => 'local',
				'label'   => __( 'Folder of this server', 'apg-backup-suite' ),
				'enabled' => true,
				'config'  => array( 'path' => trailingslashit( dirname( ABSPATH ) ) . 'apg-backups' ),
			),
			'old'     => array( 'path' => untrailingslashit( $dir ) ),
			'check'   => array(),
			'connect' => false,
		);
	}

	/**
	 * Name of a method of storage of UpdraftPlus, as UpdraftPlus shows it.
	 *
	 * @param string $method Method.
	 * @return string
	 */
	public static function method_name( $method ) {
		$names = array(
			'updraftvault' => 'UpdraftVault',
			'dropbox'      => 'Dropbox',
			's3'           => 'Amazon S3',
			'cloudfiles'   => 'Rackspace Cloud Files',
			'googledrive'  => 'Google Drive',
			'onedrive'     => 'Microsoft OneDrive',
			'ftp'          => 'FTP',
			'azure'        => 'Microsoft Azure',
			'sftp'         => 'SFTP / SCP',
			'googlecloud'  => 'Google Cloud',
			'backblaze'    => 'Backblaze',
			'webdav'       => 'WebDAV',
			's3generic'    => 'S3-Compatible (Generic)',
			'pcloud'       => 'pCloud',
			'openstack'    => 'OpenStack (Swift)',
			'dreamobjects' => 'DreamObjects',
			'email'        => __( 'Email', 'apg-backup-suite' ),
		);
		return isset( $names[ $method ] ) ? $names[ $method ] : $method;
	}

	/**
	 * One destination from one instance of UpdraftPlus, or null when there is no equivalent.
	 *
	 * @param string $method Method of UpdraftPlus.
	 * @param array  $f      Fields of the instance.
	 * @return array|null
	 */
	public static function destination( $method, array $f ) {
		$v = static function ( $key ) use ( $f ) {
			return isset( $f[ $key ] ) ? trim( (string) $f[ $key ] ) : '';
		};

		switch ( $method ) {
			case 'ftp':
				$host = preg_replace( '#^(ftps?|ftpes)://#i', '', $v( 'host' ) );
				$port = 21;
				if ( preg_match( '/^(.+):(\d+)$/', $host, $m ) ) {
					$host = $m[1];
					$port = (int) $m[2];
				}
				if ( '' === $host ) {
					return null;
				}
				$config = array(
					'host'     => $host,
					'port'     => $port,
					'user'     => $v( 'user' ),
					'password' => isset( $f['pass'] ) ? (string) $f['pass'] : '',
					'path'     => self::sub( $v( 'path' ) ),
					'tls'      => ! absint( self::option( 'updraft_ssl_nossl' ) ),
					'passive'  => ! isset( $f['passive'] ) || ! empty( $f['passive'] ),
				);
				// UpdraftPlus tries FTPS and falls back to plain FTP: the first check does the same.
				return self::item( 'ftp', $host, $config, $v( 'path' ), array( 'tls' ), false, 990 === $port );

			case 'sftp':
				if ( '' === $v( 'host' ) ) {
					return null;
				}
				$config = array(
					'host'     => $v( 'host' ),
					'port'     => $v( 'port' ) ? (int) $v( 'port' ) : 22,
					'user'     => $v( 'user' ),
					'password' => isset( $f['pass'] ) ? (string) $f['pass'] : '',
					'key'      => isset( $f['key'] ) ? (string) $f['key'] : '',
					'path'     => self::sub( $v( 'path' ) ),
				);
				return self::item( 'sftp', $v( 'host' ), $config, $v( 'path' ) );

			case 's3':
			case 's3generic':
			case 'dreamobjects':
				list( $bucket, $sub ) = self::bucket( $v( 'path' ) );
				if ( '' === $bucket || '' === $v( 'accesskey' ) ) {
					return null;
				}
				$config = array(
					'access_key' => $v( 'accesskey' ),
					'secret_key' => isset( $f['secretkey'] ) ? (string) $f['secretkey'] : '',
					'bucket'     => $bucket,
					'path'       => self::sub( $sub ),
				);
				if ( 's3' === $method ) {
					$config['endpoint'] = 's3.{region}.amazonaws.com'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- The bucket of the user, where the backups go; nothing is loaded from it.
					$config['region']   = 'us-east-1';
					return self::item( 's3', $bucket, $config, $sub, array( 'region' ) );
				}
				$endpoint = 'dreamobjects' === $method ? ( $v( 'endpoint' ) ? $v( 'endpoint' ) : 's3.us-east-005.dream.io' ) : $v( 'endpoint' );
				$endpoint = preg_replace( '#^https?://#', '', rtrim( $endpoint, '/' ) );
				if ( '' === $endpoint ) {
					return null;
				}
				$config['endpoint']   = $endpoint;
				$config['region']     = preg_match( '/^s3[.-]([a-z]{2}-[a-z]+-\d+)\./', $endpoint, $m ) ? $m[1] : 'us-east-1';
				$config['path_style'] = 'dreamobjects' !== $method && 'path_style' === $v( 'bucket_access_style' );
				return self::item( 's3compatible', $bucket, $config, $sub );

			case 'azure':
				if ( '' === $v( 'account_name' ) || '' === $v( 'container' ) ) {
					return null;
				}
				$config = array(
					'account'   => $v( 'account_name' ),
					'key'       => isset( $f['key'] ) ? (string) $f['key'] : '',
					'container' => $v( 'container' ),
					'path'      => self::sub( $v( 'directory' ) ),
					'endpoint'  => 'https://' . $v( 'account_name' ) . '.' . ( $v( 'endpoint' ) ? $v( 'endpoint' ) : 'blob.core.windows.net' ),
				);
				return self::item( 'azure', $v( 'container' ), $config, $v( 'directory' ) );

			case 'openstack':
			case 'cloudfiles':
				// path is the container, and a folder inside it after the first /.
				$path      = trim( str_replace( '\\', '/', $v( 'path' ) ), '/' );
				$container = (string) strtok( $path, '/' );
				$inside    = (string) substr( $path, strlen( $container ) + 1 );
				if ( '' === $container || '' === $v( 'user' ) ) {
					return null;
				}
				$config = array(
					// Rackspace logs in with the API key through version 1 of the login.
					'auth_url'  => 'cloudfiles' === $method ? 'https://identity.api.rackspacecloud.com/v1.0' : $v( 'authurl' ),
					'user'      => $v( 'user' ),
					'password'  => 'cloudfiles' === $method ? ( isset( $f['apikey'] ) ? (string) $f['apikey'] : '' ) : ( isset( $f['password'] ) ? (string) $f['password'] : '' ),
					'project'   => $v( 'tenant' ),
					'domain'    => 'Default',
					'region'    => $v( 'region' ),
					'container' => $container,
					'path'      => self::sub( $inside ),
				);
				return '' === $config['auth_url'] ? null : self::item( 'swift', $container, $config, $inside );

			case 'webdav':
				$parts = wp_parse_url( $v( 'url' ) );
				if ( empty( $parts['host'] ) ) {
					return null;
				}
				$scheme = isset( $parts['scheme'] ) && in_array( strtolower( $parts['scheme'] ), array( 'webdavs', 'https' ), true ) ? 'https' : 'http';
				$config = array(
					'url'      => $scheme . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . '/',
					'user'     => isset( $parts['user'] ) ? urldecode( $parts['user'] ) : '',
					'password' => isset( $parts['pass'] ) ? urldecode( $parts['pass'] ) : '',
					'path'     => self::sub( isset( $parts['path'] ) ? $parts['path'] : '' ),
				);
				return self::item( 'webdav', $parts['host'], $config, isset( $parts['path'] ) ? $parts['path'] : '' );

			case 'backblaze':
				if ( '' === $v( 'account_id' ) || '' === $v( 'bucket_name' ) ) {
					return null;
				}
				$config = array(
					'access_key' => $v( 'account_id' ),
					'secret_key' => isset( $f['key'] ) ? (string) $f['key'] : '',
					'bucket'     => $v( 'bucket_name' ),
					'endpoint'   => 's3.{region}.backblazeb2.com',
					'region'     => 'us-west-004',
					'path'       => self::sub( $v( 'backup_path' ) ),
				);
				return self::item( 'backblaze', $v( 'bucket_name' ), $config, $v( 'backup_path' ), array( 'b2' ) );

			case 'googledrive':
			case 'dropbox':
			case 'onedrive':
				$types  = array(
					'googledrive' => 'gdrive',
					'dropbox'     => 'dropbox',
					'onedrive'    => 'onedrive',
				);
				$folder = $v( 'folder' );
				$folder = '' === $folder && 'googledrive' === $method ? 'UpdraftPlus' : $folder;
				$all    = APG_Backup_Destinos::types();
				return self::item( $types[ $method ], $all[ $types[ $method ] ]['label'], array( 'path' => self::sub( $folder ) ), $folder, array(), true );
		}

		return null;
	}

	/**
	 * Builds an imported destination.
	 *
	 * @param string $type    Type of destination of this plugin.
	 * @param string $where   Server, bucket or container, for its name.
	 * @param array  $config  Configuration, with the folder of this plugin.
	 * @param string $old     Folder of the sets of UpdraftPlus.
	 * @param array  $check   Checks before the first backup.
	 * @param bool   $connect Whether it needs «Connect» (OAuth).
	 * @param bool   $off     Whether it cannot work here (it stays switched off).
	 * @return array|null Null when this version has no such type.
	 */
	private static function item( $type, $where, array $config, $old, array $check = array(), $connect = false, $off = false ) {
		$types = APG_Backup_Destinos::types();
		// A type of the full version, in the free one: no equivalent, left out.
		if ( ! isset( $types[ $type ] ) ) {
			return null;
		}
		$label = $connect ? $where : $types[ $type ]['label'] . ' — ' . $where;
		$old   = array_merge( $config, array( 'path' => trim( (string) $old, '/' ) ) );
		return array(
			'dest'    => array(
				'type'    => $type,
				'label'   => $label,
				'enabled' => ! $connect && ! $off,
				'config'  => $config,
			),
			'old'     => $old,
			'check'   => $check,
			'connect' => $connect,
			'off'     => $off,
		);
	}

	/**
	 * Folder of this plugin inside a folder of UpdraftPlus.
	 *
	 * @param string $path Folder of UpdraftPlus.
	 * @return string
	 */
	private static function sub( $path ) {
		$path = trim( str_replace( '\\', '/', (string) $path ), '/' );
		return ( '' === $path ? '' : $path . '/' ) . self::SUBCARPETA;
	}

	/**
	 * Bucket and folder of a path of S3 of UpdraftPlus ("bucket/folder").
	 *
	 * @param string $path Path.
	 * @return array array( bucket, folder ).
	 */
	private static function bucket( $path ) {
		$path = trim( (string) $path, '/' );
		$cut  = strpos( $path, '/' );
		return false === $cut ? array( $path, '' ) : array( substr( $path, 0, $cut ), substr( $path, $cut + 1 ) );
	}
}
