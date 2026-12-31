<?php
/**
 * What a backup is made of on this installation.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Roots, exclusions, components and the site of a Multisite network each path or table belongs to.
 *
 * Roots (the first segment of every path in a backup):
 *
 * - content: wp-content (WP_CONTENT_DIR), wherever it is.
 * - plugins / uploads: only when the plugins or the uploads live outside wp-content.
 * - abspath: the folder of WordPress, without wp-content: the core, wp-config.php and .htaccess.
 *   wp-config.php one level above ABSPATH (a layout WordPress supports) is the root "config".
 *
 * Components are what the screens offer to restore one by one: a plugin, a theme, the uploads of
 * a year, the uploads of a site of the network, the core…
 */
final class APG_Backup_Fuentes {

	/**
	 * Folders of other backup plugins and caches, never worth backing up.
	 */
	const EXCLUSIONES_FIJAS = array(
		'content/updraft',
		'content/ai1wm-backups',
		'content/backups-dup-lite',
		'content/backups-dup-pro',
		'content/wpvivid_backup',
		'content/backwpup-*',
		'content/uploads/backwpup-*',
		'content/backup-db',
		'content/cache',
		'content/et-cache',
		'content/upgrade',
		'content/upgrade-temp-backup',
		'content/debug.log',
		'.DS_Store',
		'*.part',
		// What Avada, WPOptimizing and PHP write again by themselves (APG_Backup_Regenerables).
		APG_Backup_Escaner::REGENERADOS,
	);

	/**
	 * Configuration files of the folder of WordPress.
	 */
	const CONFIG_FILES = array( 'wp-config.php', '.htaccess', '.user.ini', 'php.ini', 'robots.txt', 'web.config' );

	/**
	 * Roots: name => absolute folder.
	 *
	 * @return array
	 */
	public static function roots() {
		$content = self::norm( WP_CONTENT_DIR );
		$roots   = array( 'content' => $content );

		$plugins = self::norm( WP_PLUGIN_DIR );
		if ( 0 !== strpos( $plugins . '/', $content . '/' ) ) {
			$roots['plugins'] = $plugins;
		}

		$uploads = wp_upload_dir( null, false );
		$uploads = self::norm( is_multisite() ? self::network_uploads_base( $uploads['basedir'] ) : $uploads['basedir'] );
		if ( $uploads && 0 !== strpos( $uploads . '/', $content . '/' ) ) {
			$roots['uploads'] = $uploads;
		}

		$roots['abspath'] = self::norm( ABSPATH );

		$config = dirname( self::norm( ABSPATH ) );
		if ( ! file_exists( ABSPATH . 'wp-config.php' ) && file_exists( $config . '/wp-config.php' ) && ! file_exists( $config . '/wp-settings.php' ) ) {
			$roots['config'] = $config;
		}


		return $roots;
	}


	/**
	 * The roots of a job: those it brings (a conversion of an old backup, unpacked in a folder
	 * apart), or else those of this website.
	 *
	 * @param array|null $roots Roots of the job.
	 * @return array
	 */
	public static function roots_of( $roots ) {
		return is_array( $roots ) && $roots ? $roots : self::roots();
	}

	/**
	 * Whether a backup was made on another website: another address, other folders or another
	 * prefix of tables. Restoring its database there is a migration (only in the full version),
	 * which changes all of them on the way.
	 *
	 * @param array $source Source of the manifest (url, site_url, base_prefix, roots).
	 * @return bool
	 */
	public static function is_other_site( array $source ) {
		global $wpdb;

		$same = static function ( $old, $new ) {
			return '' === (string) $old || untrailingslashit( (string) $old ) === untrailingslashit( (string) $new );
		};
		if ( ! $same( isset( $source['url'] ) ? $source['url'] : '', network_home_url() ) || ! $same( isset( $source['site_url'] ) ? $source['site_url'] : '', network_site_url() ) ) {
			return true;
		}
		if ( isset( $source['base_prefix'] ) && (string) $source['base_prefix'] !== $wpdb->base_prefix ) {
			return true;
		}
		$roots = self::roots();
		foreach ( (array) ( isset( $source['roots'] ) ? $source['roots'] : array() ) as $key => $old ) {
			if ( isset( $roots[ $key ] ) && ! $same( $old, $roots[ $key ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The uploads folder of the whole network (the main site may use wp-content/uploads and the
	 * others wp-content/uploads/sites/N: the root is the common part).
	 *
	 * @param string $basedir Uploads folder of the main site.
	 * @return string
	 */
	private static function network_uploads_base( $basedir ) {
		$basedir = self::norm( $basedir );
		return preg_replace( '#/sites/\d+$#', '', $basedir );
	}

	/**
	 * Patterns to exclude, after the settings.
	 *
	 * @return array
	 */
	public static function exclusions() {
		$s       = APG_Backup_Settings::all();
		$exclude = self::EXCLUSIONES_FIJAS;

		// The working folder of the plugin.
		$exclude[] = 'content/' . basename( rtrim( APG_Backup_Storage::base(), '/' ) );
		foreach ( APG_Backup_Storage::others() as $dir ) {
			$exclude[] = 'content/' . basename( $dir );
		}
		$exclude[] = 'content/apg-backup-emergencia-*.php';
		// The key shared by the plugins of APG never goes with the backups: on the destination it
		// would sit next to the database it opens (includes/admin/clave-compartida.php).
		$exclude[] = 'content/apg-claves';

		// Paths of the settings are relative to wp-content unless they start with a root of this
		// website: plugins/akismet is wp-content/plugins/akismet when plugins lives in wp-content
		// (it is a root of its own only when it lives elsewhere), and so is uploads/2020.
		$roots = self::roots();
		foreach ( preg_split( '/\R/', (string) $s['exclude'] ) as $line ) {
			// A regular expression between ~ goes as it is: its \ and / are part of it.
			if ( null !== APG_Backup_Escaner::regex( ltrim( trim( $line ), '!' ) ) ) {
				$exclude[] = trim( $line );
				continue;
			}
			$line = trim( str_replace( '\\', '/', $line ), "/ \t" );
			// "!" keeps what comes after it, a path as well as a name.
			$keep = '';
			if ( '' !== $line && '!' === $line[0] ) {
				$keep = '!';
				$line = ltrim( $line, "!/ \t" );
			}
			if ( '' === $line ) {
				continue;
			}
			$exclude[] = $keep . ( ( false === strpos( $line, '/' ) || isset( $roots[ strtok( $line, '/' ) ] ) ) ? $line : 'content/' . $line );
		}

		$content_name = basename( self::norm( WP_CONTENT_DIR ) );
		$in_abspath   = 0 === strpos( self::norm( WP_CONTENT_DIR ) . '/', self::norm( ABSPATH ) . '/' );

		// wp-content is its own root: never twice from abspath.
		if ( $in_abspath ) {
			$exclude[] = 'abspath/' . $content_name;
		}

		if ( empty( $s['include_plugins'] ) ) {
			$exclude[] = 'content/plugins';
			$exclude[] = 'plugins';
		}
		if ( empty( $s['include_themes'] ) ) {
			$exclude[] = 'content/themes';
		}
		if ( empty( $s['include_uploads'] ) ) {
			$exclude[] = 'content/uploads';
			$exclude[] = 'uploads';
		}
		if ( empty( $s['include_others'] ) ) {
			// The rest of wp-content (mu-plugins, languages, drop-ins…): every name at its top but
			// the folders of the plugins, the themes and the uploads, read now, so a folder made
			// later is left out too. Not with "!" patterns: they would keep, inside plugins, what
			// another pattern leaves out.
			$content = self::norm( WP_CONTENT_DIR ) . '/';
			$uploads = wp_upload_dir( null, false );
			$own     = array();
			foreach ( array( WP_PLUGIN_DIR, get_theme_root(), is_multisite() ? self::network_uploads_base( $uploads['basedir'] ) : $uploads['basedir'] ) as $folder ) {
				$folder = self::norm( (string) $folder ) . '/';
				if ( 0 === strpos( $folder, $content ) && strlen( $folder ) > strlen( $content ) ) {
					$own[ strtok( substr( $folder, strlen( $content ) ), '/' ) ] = true;
				}
			}
			foreach ( (array) scandir( $content ) as $name ) {
				if ( '.' !== $name && '..' !== $name && '' !== (string) $name && ! isset( $own[ $name ] ) ) {
					$exclude[] = 'content/' . $name;
				}
			}
		}
		if ( empty( $s['include_core'] ) ) {
			// Without the core, abspath keeps only its configuration files (below).
			$exclude[] = 'abspath/*';
		}
		if ( empty( $s['include_config'] ) ) {
			$exclude[] = 'abspath/wp-config.php';
			$exclude[] = 'abspath/.htaccess';
			$exclude[] = 'config';
		} else {
			foreach ( self::CONFIG_FILES as $file ) {
				$exclude[] = '!abspath/' . $file;
			}
		}

		/**
		 * Patterns excluded from the backups of files.
		 *
		 * @param array $exclude Patterns (see APG_Backup_Escaner).
		 */
		return array_values( array_unique( (array) apply_filters( 'apg_backup_exclusiones', $exclude ) ) );
	}

	/**
	 * Site of the network a path or a table belongs to.
	 *
	 * @param string $path Path of a file, or "table:" + name of a table.
	 * @return int ID of the site, or 0 for the network (shared by every site).
	 */
	public static function scope( $path ) {
		global $wpdb;

		if ( ! is_multisite() ) {
			return 0;
		}
		if ( 0 === strpos( $path, 'table:' ) ) {
			$table = substr( $path, 6 );
			if ( preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(\d+)_/', $table, $m ) ) {
				return (int) $m[1];
			}
			if ( 0 === strpos( $table, $wpdb->base_prefix ) && ! in_array( substr( $table, strlen( $wpdb->base_prefix ) ), self::network_tables(), true ) ) {
				return (int) get_main_site_id();
			}
			return 0;
		}
		if ( preg_match( '#^(content/uploads|uploads)/sites/(\d+)(/|$)#', $path, $m ) ) {
			return (int) $m[2];
		}
		return 0;
	}

	/**
	 * Whether a table of a backup is of a database outside WordPress (apgx-<id>.<table>).
	 *
	 * @param string $table Table of the backup.
	 * @return bool
	 */
	public static function external( $table ) {
		return (bool) preg_match( '/^apgx-[a-z0-9]{8}\./', (string) $table );
	}

	/**
	 * Connection a table of a backup is read or written with.
	 *
	 * @param string $table Table of the backup.
	 * @return wpdb
	 * @throws APG_Backup_Error When its database cannot be reached.
	 */
	public static function conn( $table ) {
		global $wpdb;
		return $wpdb;
	}

	/**
	 * Name of a table of a backup in its own database.
	 *
	 * @param string $table Table of the backup.
	 * @return string
	 */
	public static function real_table( $table ) {
		return self::external( $table ) ? substr( (string) $table, 14 ) : (string) $table;
	}

	/**
	 * Tables of the network, without prefix.
	 *
	 * @return array
	 */
	public static function network_tables() {
		return array( 'users', 'usermeta', 'blogs', 'blogmeta', 'site', 'sitemeta', 'signups', 'registration_log', 'blog_versions' );
	}

	/**
	 * Component of a path, for the restore screen.
	 *
	 * @param string $path Path of a file.
	 * @return string Like "plugin:akismet", "theme:twentytwentysix", "uploads:2026", "site:3",
	 *                "mu-plugins", "core", "config", "content".
	 */
	public static function component( $path ) {
		if ( preg_match( '#^(?:content/plugins|plugins)/([^/]+)#', $path, $m ) ) {
			return 'plugin:' . preg_replace( '/\.php$/', '', $m[1] );
		}
		if ( preg_match( '#^content/themes/([^/]+)#', $path, $m ) ) {
			return 'theme:' . $m[1];
		}
		if ( preg_match( '#^(?:content/uploads|uploads)/sites/(\d+)#', $path, $m ) ) {
			return 'site:' . $m[1];
		}
		if ( preg_match( '#^(?:content/uploads|uploads)/(\d{4})/#', $path, $m ) ) {
			return 'uploads:' . $m[1];
		}
		if ( preg_match( '#^(?:content/uploads|uploads)(/|$)#', $path ) ) {
			return 'uploads';
		}
		if ( preg_match( '#^content/mu-plugins(/|$)#', $path ) ) {
			return 'mu-plugins';
		}
		if ( 0 === strpos( $path, 'config/' ) || ( 0 === strpos( $path, 'abspath/' ) && in_array( substr( $path, 8 ), self::CONFIG_FILES, true ) ) ) {
			return 'config';
		}
		if ( 0 === strpos( $path, 'abspath/' ) ) {
			return 'core';
		}
		if ( 0 === strpos( $path, 'extra-' ) ) {
			return 'folder:' . strtok( $path, '/' );
		}
		return 'content';
	}

	/**
	 * Part of a backup a path belongs to, as the destinations divide them.
	 *
	 * @param string $path Path from a root.
	 * @return string plugins, themes, uploads or rest.
	 */
	public static function part( $path ) {
		if ( preg_match( '#^(?:content/plugins|plugins)(/|$)#', $path ) ) {
			return 'plugins';
		}
		if ( preg_match( '#^content/themes(/|$)#', $path ) ) {
			return 'themes';
		}
		if ( preg_match( '#^(?:content/uploads|uploads)(/|$)#', $path ) ) {
			return 'uploads';
		}
		return 'rest';
	}

	/**
	 * What the manifest says about the source.
	 *
	 * @return array
	 */
	public static function source() {
		global $wpdb, $wp_version;

		$source = array(
			'url'         => network_home_url(),
			'site_url'    => network_site_url(),
			'wp'          => $wp_version,
			'php'         => PHP_VERSION,
			'multisite'   => is_multisite(),
			'subdomain'   => is_multisite() && is_subdomain_install(),
			'base_prefix' => $wpdb->base_prefix,
			'roots'       => self::roots(),
			'charset'     => $wpdb->charset,
			'sites'       => array(),
		);

		if ( is_multisite() ) {
			foreach ( get_sites( array( 'number' => 0 ) ) as $site ) {
				$source['sites'][] = array(
					'id'     => (int) $site->blog_id,
					'domain' => $site->domain,
					'path'   => $site->path,
					'prefix' => $wpdb->get_blog_prefix( $site->blog_id ),
				);
			}
		}

		return $source;
	}

	/**
	 * A path with forward slashes and no trailing one.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function norm( $path ) {
		return rtrim( str_replace( '\\', '/', (string) $path ), '/' );
	}
}
