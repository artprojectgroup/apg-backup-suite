<?php
/**
 * Switch from Duplicator Pro and Duplicator (Lite).
 *
 * Where everything lives: docs/importar/mapa-relevo.md, §3, and docs/importar/duplicator-lite-daf.md.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Its own table, read once on the switch.

/**
 * Its settings are rows of its table duplicator_entities (of the network): storages, schedules,
 * templates (what a backup holds) and the dynamic settings (its e-mail). The configuration of a
 * storage and the dynamic settings are encrypted with Blowfish (its class CryptBlowfish), with a
 * salt of 32 characters on each side. Duplicator (Lite) 5 keeps the same table, without
 * schedules; its default storage is always wp-content/duplicator-backups, and the backups of its
 * versions before 5 are in wp-content/backups-dup-lite. The backups are a ZIP or a DAF (its own
 * archive), named the same.
 */
final class APG_Backup_Relevo_Duplicator extends APG_Backup_Relevo_Origen {

	/**
	 * Main file.
	 */
	const FILE = 'duplicator-pro/duplicator-pro.php';

	/**
	 * The free one (Duplicator Lite), the same file in its versions before and after 5.
	 */
	const OTROS = array( 'duplicator/duplicator.php' );

	/**
	 * Folder of the backups of Duplicator (Lite) before its version 5, in wp-content.
	 */
	const CARPETA_LITE_ANTIGUA = 'backups-dup-lite';

	/**
	 * Its scheduled tasks (its schedules themselves run on its own runner, which stops with it).
	 */
	const CRON = array(
		'duplicator_cleanup_hook',
		'duplicator_email_summary_cron',
		'duplicator_backup_storages_check',
		'duplicator_activity_log_cleanup',
		'duplicator_failed_backup_cleanup',
		'duplicator_kickoff_worker_fallback',
		'duplicator_server_detection',
		'duplicator_telemetry_snapshot_cron',
		'duplicator_telemetry_nudges_cron',
		'duplicator_usage_tracking_cron',
	);

	/**
	 * Name shown in the screens.
	 *
	 * @return string
	 */
	public static function name() {
		return self::lite() ? 'Duplicator' : 'Duplicator Pro';
	}

	/**
	 * Whether only the free one is there.
	 *
	 * @return bool
	 */
	private static function lite() {
		return ! file_exists( WP_PLUGIN_DIR . '/' . self::FILE ) && file_exists( WP_PLUGIN_DIR . '/' . self::OTROS[0] );
	}

	/**
	 * Folder of the backups of Duplicator (Lite) before its version 5, when it is still there.
	 *
	 * @return string
	 */
	private static function old_lite_folder() {
		$dir = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) . '/' . self::CARPETA_LITE_ANTIGUA;
		return is_dir( $dir ) ? $dir : '';
	}

	/**
	 * Its entities of a kind.
	 *
	 * @param string $kind Storage_Entity, Schedule_Entity, Package_Template_Entity, Dynamic_Entity.
	 * @return array ID => data.
	 */
	private static function entities( $kind ) {
		global $wpdb;
		$table = $wpdb->base_prefix . 'duplicator_entities';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, data FROM ' . esc_sql( $table ) . ' WHERE type = %s OR type = %s ORDER BY id', $kind, 'DUP_PRO_' . $kind ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Its table, by its fixed name.
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$data = json_decode( (string) $row->data, true );
			if ( is_array( $data ) ) {
				$out[ (int) $row->id ] = $data;
			}
		}
		return $out;
	}

	/**
	 * Whether it was set up.
	 *
	 * @return bool
	 */
	protected static function configured() {
		return (bool) self::entities( 'Storage_Entity' ) || (bool) self::entities( 'Schedule_Entity' ) || '' !== self::old_lite_folder();
	}

	/**
	 * Whether it is making a backup now.
	 *
	 * @return bool
	 */
	public static function busy() {
		global $wpdb;
		$table = $wpdb->base_prefix . 'duplicator_backups';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return false;
		}
		return (bool) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . esc_sql( $table ) . ' WHERE status >= 0 AND status < 100' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Its table, by its fixed name.
	}

	/**
	 * Its key (CryptBlowfish::getDefaultKey()).
	 *
	 * @return string
	 */
	private static function key() {
		if ( defined( 'DUPLICATOR_AUTH_KEY' ) ) {
			return (string) constant( 'DUPLICATOR_AUTH_KEY' );
		}
		if ( defined( 'DUP_SECURE_KEY' ) ) {
			return (string) constant( 'DUP_SECURE_KEY' );
		}
		return md5( ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . DB_HOST . DB_NAME . DB_USER );
	}

	/**
	 * Decrypts a value of its CryptBlowfish: "CBC:" + base64 (8 bytes of IV and Blowfish-CBC) or
	 * base64 of Blowfish-ECB, without padding; NUL taken out; a key longer than 56 bytes tried
	 * whole and then cut at 56 (old values of hosts with mcrypt); 32 characters of salt off each side.
	 *
	 * @param string $value Encrypted value.
	 * @return string|null Plain value, or null when it cannot be opened (always in the free
	 *                     version, which has no Blowfish: those values are not brought).
	 */
	public static function decrypt( $value ) {
		return null;
	}

	/**
	 * A property of an entity, decrypted when it is encrypted.
	 *
	 * @param array  $data Data of the entity.
	 * @param string $prop Property.
	 * @return array
	 */
	private static function prop( array $data, $prop ) {
		$value = isset( $data[ $prop ] ) ? $data[ $prop ] : array();
		if ( is_string( $value ) ) {
			$plain = self::decrypt( $value );
			$value = null === $plain ? array() : json_decode( $plain, true );
		}
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Its schedules switched on, the most frequent first, with their hours and template.
	 *
	 * @return array
	 */
	private static function schedules() {
		$out = array();
		foreach ( self::entities( 'Schedule_Entity' ) as $s ) {
			if ( empty( $s['active'] ) ) {
				continue;
			}
			$every = max( 1, isset( $s['run_every'] ) ? (int) $s['run_every'] : 1 );
			$days  = isset( $s['weekly_days'] ) ? (int) $s['weekly_days'] : 0;
			switch ( isset( $s['repeat_type'] ) ? (int) $s['repeat_type'] : 0 ) {
				case 3:
					$hours = $every;
					break;
				case 1:
					$hours = 1 === substr_count( decbin( $days ), '1' ) ? 168 : 24;
					break;
				case 2:
					$hours = 720;
					break;
				default:
					$hours = 24 * $every;
			}
			$out[] = array(
				'hours'    => $hours,
				'time'     => isset( $s['start_ticks'] ) ? gmdate( 'H:i', (int) $s['start_ticks'] ) : '',
				'template' => isset( $s['template_id'] ) ? (int) $s['template_id'] : 0,
				'storages' => array_map( 'intval', isset( $s['storage_ids'] ) ? (array) $s['storage_ids'] : array() ),
			);
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $a['hours'] <=> $b['hours'];
			}
		);
		return $out;
	}

	/**
	 * Settings of this plugin from its own.
	 *
	 * @return array
	 */
	public static function settings() {
		$templates = self::entities( 'Package_Template_Entity' );
		$schedules = self::schedules();
		$s         = array();
		$main      = $schedules ? $schedules[0] : null;
		$template  = array();
		if ( $main && isset( $templates[ $main['template'] ] ) ) {
			$template = $templates[ $main['template'] ];
		} else {
			foreach ( $templates as $t ) {
				if ( ! empty( $t['is_default'] ) ) {
					$template = $t;
					break;
				}
			}
		}
		if ( $main ) {
			$only_db          = ! empty( $template['archive_export_onlydb'] );
			$s['files_every'] = $only_db ? 0 : self::hours( $main['hours'] );
			$s['db_every']    = self::hours( $main['hours'] );
			if ( preg_match( '/^\d\d:\d\d$/', $main['time'] ) ) {
				$s['start_time'] = $main['time'];
			}
		} else {
			$s['files_every'] = 0;
			$s['db_every']    = 0;
		}
		$components = isset( $template['components'] ) ? (array) $template['components'] : array();
		if ( $components ) {
			$s['include_core']    = in_array( 'package_component_core', $components, true );
			$s['include_plugins'] = in_array( 'package_component_plugins', $components, true ) || in_array( 'package_component_plugins_active', $components, true );
			$s['include_themes']  = in_array( 'package_component_themes', $components, true ) || in_array( 'package_component_themes_active', $components, true );
			$s['include_uploads'] = in_array( 'package_component_uploads', $components, true );
			$s['include_others']  = in_array( 'package_component_other', $components, true );
			if ( ! in_array( 'package_component_db', $components, true ) ) {
				$s['db_every'] = 0;
			}
		}
		if ( ! empty( $template['archive_filter_on'] ) ) {
			$exclude = array();
			foreach ( array( 'archive_filter_dirs', 'archive_filter_files' ) as $key ) {
				foreach ( explode( ';', isset( $template[ $key ] ) ? (string) $template[ $key ] : '' ) as $path ) {
					$pattern = self::content_pattern( $path );
					if ( null !== $pattern ) {
						$exclude[] = $pattern;
					}
				}
			}
			foreach ( explode( ';', isset( $template['archive_filter_exts'] ) ? (string) $template['archive_filter_exts'] : '' ) as $ext ) {
				$ext = trim( $ext, ". \t" );
				if ( preg_match( '/^[A-Za-z0-9]+$/', $ext ) ) {
					$exclude[] = '*.' . $ext;
				}
			}
			if ( $exclude ) {
				$s['exclude'] = self::exclude( $exclude );
			}
		}
		// Retention: that of the first storage of the schedule, or of the default local one.
		$storages = self::entities( 'Storage_Entity' );
		$ids      = $main ? $main['storages'] : array();
		foreach ( array_merge( $ids, array_keys( $storages ) ) as $id ) {
			if ( isset( $storages[ $id ] ) ) {
				$config = self::prop( $storages[ $id ], 'config' );
				if ( ! empty( $config['max_packages'] ) ) {
					$s['keep_last'] = absint( $config['max_packages'] );
					break;
				}
			}
		}
		// E-mail: the dynamic settings, encrypted (0 never, 1 failures, 2 always).
		foreach ( self::entities( 'Dynamic_Entity' ) as $dynamic ) {
			$data = self::prop( $dynamic, 'data' );
			if ( isset( $data['send_email_on_build_mode'] ) ) {
				$mode              = (int) $data['send_email_on_build_mode'];
				$to                = self::emails( ! empty( $data['notification_email_address'] ) ? $data['notification_email_address'] : get_site_option( 'admin_email' ) );
				$s['report_on']    = 2 === $mode ? 'always' : ( 1 === $mode ? 'errors' : 'never' );
				$s['report_email'] = $to;
				break;
			}
		}
		return $s;
	}

	/**
	 * Its storages: those of its schedules switched on, or all of them.
	 *
	 * @param array $skipped Names of its storages with no equivalent here (filled).
	 * @return array
	 */
	public static function destinations( &$skipped = array() ) {
		$skipped  = array();
		$storages = self::entities( 'Storage_Entity' );
		$ids      = array();
		foreach ( self::schedules() as $schedule ) {
			$ids = array_merge( $ids, $schedule['storages'] );
		}
		$ids = $ids ? array_values( array_unique( $ids ) ) : array_keys( $storages );
		$out = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $storages[ $id ] ) ) {
				continue;
			}
			$item = self::destination( $storages[ $id ] );
			if ( null === $item ) {
				$skipped[] = ! empty( $storages[ $id ]['name'] ) ? (string) $storages[ $id ]['name'] : 'Duplicator';
				continue;
			}
			if ( ! empty( $storages[ $id ]['name'] ) && empty( $item['connect'] ) ) {
				$item['dest']['label'] = (string) $storages[ $id ]['name'];
			}
			$out[] = $item;
		}
		if ( '' !== self::old_lite_folder() ) {
			$out[] = self::local( self::old_lite_folder() );
		}
		// The default local storage only when there is nothing else.
		$remote = array_filter(
			$out,
			function ( $item ) {
				return 'local' !== $item['dest']['type'];
			}
		);
		if ( $remote ) {
			$out = array_values( $remote );
		}
		return $out;
	}

	/**
	 * One storage.
	 *
	 * @param array $entity Storage_Entity.
	 * @return array|null
	 */
	private static function destination( array $entity ) {
		$c    = self::prop( $entity, 'config' );
		$v    = function ( $key ) use ( $c ) {
			return isset( $c[ $key ] ) && ! is_array( $c[ $key ] ) ? trim( (string) $c[ $key ] ) : '';
		};
		$type = isset( $entity['storage_type'] ) ? (int) $entity['storage_type'] : -100;
		$old  = $v( 'storage_folder' );
		if ( -2 === $type && self::lite() ) {
			// Its default storage: its folder is always this one, whatever the row says.
			$old = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) . '/' . ( defined( 'DUPLICATOR_SSDIR_NAME' ) ? (string) constant( 'DUPLICATOR_SSDIR_NAME' ) : 'duplicator-backups' );
		}
		switch ( $type ) {
			case 2:
				return self::ftp( $v( 'server' ), (int) $v( 'port' ), $v( 'username' ), isset( $c['password'] ) ? (string) $c['password'] : '', $old, ! empty( $c['ssl'] ), ! isset( $c['passive_mode'] ) || ! empty( $c['passive_mode'] ) );
			case 5:
				return self::sftp( $v( 'server' ), (int) $v( 'port' ), $v( 'username' ), isset( $c['password'] ) ? (string) $c['password'] : '', isset( $c['private_key'] ) ? (string) $c['private_key'] : '', $old );
			case 4:
				return self::s3( $v( 'access_key' ), isset( $c['secret_key'] ) ? (string) $c['secret_key'] : '', $v( 'bucket' ), $old, $v( 'region' ) );
			case 8:
			case 9:
			case 10:
			case 11:
			case 12:
			case 13:
			case 14:
			case 16:
				// Compatible with S3, Backblaze included: by their endpoint, never in the path.
				if ( '' === $v( 'endpoint' ) ) {
					return null;
				}
				return self::s3( $v( 'access_key' ), isset( $c['secret_key'] ) ? (string) $c['secret_key'] : '', $v( 'bucket' ), $old, $v( 'region' ), $v( 'endpoint' ) );
			case 0:
			case -2:
				return '' === $old ? null : self::local( $old, trailingslashit( $old ) . self::SUBCARPETA );
			case 1:
				return self::cloud( 'dropbox', $old );
			case 3:
				return self::cloud( 'gdrive', $old );
			case 7:
				return self::cloud( 'onedrive', $old );
		}
		return null;
	}


}
