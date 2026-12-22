<?php
/**
 * Switch from Akeeba Backup for WordPress.
 *
 * Where everything lives: docs/importar/mapa-relevo.md, §4.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Its own tables, read once on the switch.

/**
 * Its settings are profiles in its table ak_profiles: the configuration (JSON by sections,
 * encrypted with AES-128 when it starts with ###AES128###, with the key of
 * wp-content/akeebabackup_secretkey.php) and the filters (JSON, in plain text). Its schedules
 * (Pro) are cron expressions in ak_schedules. Each profile sends its backups to one destination.
 */
final class APG_Backup_Relevo_Akeeba extends APG_Backup_Relevo_Origen {

	/**
	 * Main file.
	 */
	const FILE = 'akeebabackupwp/akeebabackupwp.php';

	/**
	 * Its scheduled task.
	 */
	const CRON = array( 'abwp_cron_scheduling' );

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return 'Akeeba Backup';
	}

	/**
	 * A table of it, when it exists.
	 *
	 * @param string $name ak_profiles, ak_schedules, ak_stats.
	 * @return string '' when it is not there.
	 */
	private static function table( $name ) {
		global $wpdb;
		$table = $wpdb->base_prefix . $name;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ? $table : '';
	}

	/**
	 * Whether it was set up.
	 *
	 * @return bool
	 */
	protected static function configured() {
		return '' !== self::table( 'ak_profiles' );
	}

	/**
	 * Whether it is making a backup now.
	 *
	 * @return bool
	 */
	public static function busy() {
		global $wpdb;
		$schedules = self::table( 'ak_schedules' );
		if ( '' !== $schedules && $wpdb->get_var( 'SELECT COUNT(*) FROM ' . esc_sql( $schedules ) . ' WHERE last_exit IN (10, 20)' ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Its table.
			return true;
		}
		$stats = self::table( 'ak_stats' );
		// A run started in the last three hours that has not ended (an older one was left stuck).
		return '' !== $stats && (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . esc_sql( $stats ) . " WHERE status = 'run' AND backupstart > %s", gmdate( 'Y-m-d H:i:s', time() - 3 * HOUR_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Its table.
	}

	/**
	 * Its server key (AKEEBA_SERVERKEY of akeebabackup_secretkey.php), read without running it.
	 *
	 * @return string Raw key ('' when there is none).
	 */
	private static function server_key() {
		if ( defined( 'AKEEBA_SERVERKEY' ) ) {
			return (string) base64_decode( (string) constant( 'AKEEBA_SERVERKEY' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Its format.
		}
		$file = WP_CONTENT_DIR . '/akeebabackup_secretkey.php';
		$code = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Its local file.
		return preg_match( '/AKEEBA_SERVERKEY[\'"]\s*,\s*[\'"]([A-Za-z0-9+\/=]+)[\'"]/', $code, $m ) ? (string) base64_decode( $m[1] ) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Its format.
	}

	/**
	 * Decrypts a value "###AES128###" + base64: AES-128-CBC; at the end, 4 bytes with the length,
	 * before them "JPIV" + 16 bytes of IV and "JPST" + 64 bytes of salt (key by PBKDF2-SHA1, 1000
	 * rounds, 16 bytes).
	 *
	 * @param string $value Value.
	 * @return string|null Plain value, or null when it cannot be opened.
	 */
	public static function decrypt( $value ) {
		$value = (string) $value;
		if ( 0 !== strpos( $value, '###AES128###' ) ) {
			return 0 === strpos( $value, '###' ) ? null : $value;
		}
		$server = self::server_key();
		$blob   = base64_decode( substr( $value, 12 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Its format.
		if ( '' === $server || false === $blob || strlen( $blob ) < 4 + 20 + 68 + 16 || ! function_exists( 'openssl_decrypt' ) ) {
			return null;
		}
		$length = unpack( 'V', substr( $blob, -4 ) )[1];
		if ( 'JPIV' !== substr( $blob, -24, 4 ) || 'JPST' !== substr( $blob, -92, 4 ) ) {
			return null; // An older scheme of keys: not taken.
		}
		$iv    = substr( $blob, -20, 16 );
		$salt  = substr( $blob, -88, 64 );
		$key   = hash_pbkdf2( 'sha1', $server, $salt, 1000, 16, true );
		$plain = openssl_decrypt( substr( $blob, 0, -92 ), 'aes-128-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv );
		return false === $plain ? null : rtrim( substr( $plain, 0, $length ), "\0" );
	}

	/**
	 * A profile, with its configuration flattened ("akeeba.basic.backup_type" => …).
	 *
	 * @param int $id Profile.
	 * @return array array( config, filters ), empty when it cannot be read.
	 */
	private static function profile( $id ) {
		global $wpdb;
		$table = self::table( 'ak_profiles' );
		$row   = '' === $table ? null : $wpdb->get_row( $wpdb->prepare( 'SELECT configuration, filters FROM ' . esc_sql( $table ) . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Its table.
		if ( ! $row ) {
			return array( array(), array() );
		}
		$json   = json_decode( (string) self::decrypt( (string) $row->configuration ), true );
		$config = array();
		$walk   = function ( $node, $path ) use ( &$walk, &$config ) {
			foreach ( (array) $node as $k => $v ) {
				if ( is_array( $v ) ) {
					$walk( $v, $path . $k . '.' );
				} else {
					$config[ $path . $k ] = $v;
				}
			}
		};
		$walk( is_array( $json ) ? $json : array(), '' );
		$filters = json_decode( (string) $row->filters, true );
		return array( $config, is_array( $filters ) ? $filters : array() );
	}

	/**
	 * Its schedule that sets the settings: the most frequent one.
	 *
	 * @return array array( hours, time, profile ).
	 */
	private static function schedule() {
		global $wpdb;
		$table = self::table( 'ak_schedules' );
		$best  = array( 0, '', 1 );
		foreach ( '' === $table ? array() : (array) $wpdb->get_results( 'SELECT profile_id, cron_expression FROM ' . esc_sql( $table ) . ' ORDER BY id' ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Its table.
			list( $hours, $time ) = self::cron( (string) $row->cron_expression );
			if ( $hours && ( ! $best[0] || $hours < $best[0] ) ) {
				$best = array( $hours, $time, max( 1, (int) $row->profile_id ) );
			}
		}
		// Its times are in its own zone (UTC unless set): into the zone of the website.
		if ( '' !== $best[1] ) {
			$app  = json_decode( (string) self::main_option( 'akeebabackupwp_config', '' ), true );
			$zone = is_array( $app ) && ! empty( $app['options']['forced_backup_timezone'] ) && 'AKEEBA/DEFAULT' !== $app['options']['forced_backup_timezone'] ? (string) $app['options']['forced_backup_timezone'] : ( is_array( $app ) && isset( $app['options']['forced_backup_timezone'] ) ? wp_timezone_string() : 'UTC' );
			try {
				$at      = new DateTimeImmutable( 'today ' . $best[1], new DateTimeZone( $zone ) );
				$best[1] = $at->setTimezone( wp_timezone() )->format( 'H:i' );
			} catch ( Exception $e ) {
				$best[1] = '';
			}
		}
		return $best;
	}

	/**
	 * Settings of this plugin from its own.
	 *
	 * @return array
	 */
	public static function settings() {
		list( $hours, $time, $id ) = self::schedule();
		list( $c, $filters )       = self::profile( $id );
		$s                         = array(
			'files_every' => self::hours( $hours ),
			'db_every'    => self::hours( $hours ),
		);
		if ( isset( $c['akeeba.basic.backup_type'] ) && 'dbonly' === $c['akeeba.basic.backup_type'] ) {
			$s['files_every'] = 0;
		}
		if ( '' !== $time ) {
			$s['start_time'] = $time;
		}
		$exclude = array();
		foreach ( array( 'directories', 'skipdirs', 'files' ) as $kind ) {
			foreach ( (array) ( isset( $filters[ $kind ]['[SITEROOT]'] ) ? $filters[ $kind ]['[SITEROOT]'] : array() ) as $path ) {
				$path = trim( (string) $path, '/' );
				if ( in_array( $path, array( 'wp-content/plugins', 'wp-content/themes', 'wp-content/uploads' ), true ) ) {
					$s[ 'include_' . substr( $path, 11 ) ] = false;
					continue;
				}
				$pattern = self::content_pattern( $path );
				if ( null !== $pattern ) {
					$exclude[] = $pattern;
				}
			}
		}
		if ( $exclude ) {
			$s['exclude'] = self::exclude( $exclude );
		}
		if ( ! empty( $c['akeeba.quota.enable_count_quota'] ) && ! empty( $c['akeeba.quota.count_quota'] ) ) {
			$s['keep_last'] = absint( $c['akeeba.quota.count_quota'] );
		}
		$app = json_decode( (string) self::main_option( 'akeebabackupwp_config', '' ), true );
		$to  = self::emails( is_array( $app ) && isset( $app['options']['failure_email_address'] ) ? $app['options']['failure_email_address'] : '' );
		if ( '' !== $to ) {
			$s['report_email'] = $to;
			$s['report_on']    = 'errors';
		}
		return $s;
	}

	/**
	 * The destination of its main profile.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped        = array();
		list( , , $id ) = self::schedule();
		list( $c )      = self::profile( $id );
		$engine         = isset( $c['akeeba.advanced.postproc_engine'] ) ? (string) $c['akeeba.advanced.postproc_engine'] : 'none';
		$v              = function ( $key ) use ( $c, $engine ) {
			$k = 'engine.postproc.' . preg_replace( '/curl$/', '', $engine ) . '.' . $key;
			return isset( $c[ $k ] ) ? trim( (string) $c[ $k ] ) : '';
		};
		$item           = null;
		switch ( $engine ) {
			case 'ftp':
			case 'ftpcurl':
				$item = self::ftp( $v( 'host' ), (int) $v( 'port' ), $v( 'user' ), $v( 'pass' ), self::folder( trim( $v( 'initial_directory' ), '/' ) . '/' . trim( $v( 'subdirectory' ), '/' ) ), '1' === $v( 'ftps' ), '0' !== $v( 'passive_mode' ) );
				break;
			case 'sftp':
			case 'sftpcurl':
				$file = $v( 'privkey' );
				$key  = '' !== $file && is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Its key, a local file.
				$item = self::sftp( $v( 'host' ), (int) $v( 'port' ), $v( 'user' ), $v( 'pass' ), $key, self::folder( $v( 'initial_directory' ) ) );
				break;
			case 'amazons3':
				$region = '' !== $v( 'region' ) ? $v( 'region' ) : $v( 'custom_region' );
				$item   = '' !== $v( 'customendpoint' )
					? self::s3( $v( 'accesskey' ), $v( 'secretkey' ), $v( 'bucket' ), self::folder( $v( 'directory' ) ), $region, $v( 'customendpoint' ), '1' === $v( 'pathaccess' ) )
					: self::s3( $v( 'accesskey' ), $v( 'secretkey' ), $v( 'bucket' ), self::folder( $v( 'directory' ) ), $region );
				break;
			case 'azure':
				if ( '' !== $v( 'account' ) && '' !== $v( 'container' ) ) {
					$folder = self::folder( $v( 'directory' ) );
					$item   = self::item(
						'azure',
						$v( 'container' ),
						array(
							'account'   => $v( 'account' ),
							'key'       => $v( 'key' ),
							'container' => $v( 'container' ),
							'path'      => self::sub( $folder ),
							'endpoint'  => '', // The destination puts its default address.
						),
						$folder
					);
				}
				break;
			case 'webdav':
				if ( '' !== $v( 'url' ) ) {
					$folder = self::folder( $v( 'directory' ) );
					$item   = self::item(
						'webdav',
						(string) wp_parse_url( $v( 'url' ), PHP_URL_HOST ),
						array(
							'url'      => trailingslashit( $v( 'url' ) ),
							'user'     => $v( 'username' ),
							'password' => $v( 'password' ),
							'path'     => self::sub( $folder ),
						),
						$folder
					);
				}
				break;
			case 'googledrive':
				$item = self::cloud( 'gdrive', self::folder( $v( 'directory' ) ) );
				break;
			case 'dropbox':
			case 'dropbox2':
				$item = self::cloud( 'dropbox', self::folder( $v( 'directory' ) ) );
				break;
			case 'onedrive':
			case 'onedrivebusiness':
			case 'onedriveapp':
				$item = self::cloud( 'onedrive', self::folder( $v( 'directory' ) ) );
				break;
			case 'box':
				$item = self::cloud( 'box', self::folder( $v( 'directory' ) ) );
				break;
		}
		if ( $item ) {
			return array( $item );
		}
		if ( 'none' !== $engine && '' !== $engine ) {
			$skipped[] = ucfirst( $engine ); // Backblaze (its own API, no endpoint), Glacier…
		}
		// The folder of its backups on this server.
		$dir = isset( $c['akeeba.basic.output_directory'] ) ? (string) $c['akeeba.basic.output_directory'] : '';
		$dir = '' === $dir || false !== strpos( $dir, '[DEFAULT_OUTPUT]' ) ? WP_CONTENT_DIR . '/plugins/akeebabackupwp/app/backups' : str_replace( '[SITEROOT]', untrailingslashit( ABSPATH ), $dir );
		return array( self::local( $dir ) );
	}

	/**
	 * A folder of a destination without its placeholders ([HOST], [DATE]…), which change every day.
	 *
	 * @param string $folder Folder.
	 * @return string
	 */
	private static function folder( $folder ) {
		$folder = str_replace( '[HOST]', (string) wp_parse_url( home_url(), PHP_URL_HOST ), (string) $folder );
		$folder = preg_replace( '#/?[^/]*\[[A-Z_]+\][^/]*#', '', $folder );
		return trim( (string) $folder, '/' );
	}


}
