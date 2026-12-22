<?php
/**
 * Emergency restorer: setting it up and keeping it current.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a working copy of the restorer (includes/emergencia/restaurador.tpl, a PHP file kept with
 * another extension so nothing of it runs inside the plugin), the engine and the
 * libraries in the folder "emergency" of the working folder, so it runs without WordPress and
 * without the plugin. Beside it, config.php holds the destination, the passphrase and the paths
 * of this server, encrypted with the emergency key: without the key the file is useless.
 *
 * The key is random, shown on the settings screen to be saved outside the website (a password
 * manager), and kept in the database encrypted with the salts, to rewrite config.php when the
 * destination or the passphrase change.
 */
final class APG_Backup_Emergencia {

	/**
	 * Libraries the restorer needs (SFTP), as namespace => folder inside vendor/. Only these are
	 * copied: the folder of the restorer answers on the web, and the rest of vendor/ (the updater,
	 * the scripts of development some packages bring) has nothing to do there.
	 */
	const LIBRERIAS = array(
		'ParagonIE\\ConstantTime\\' => 'paragonie/constant_time_encoding/src',
	);

	/**
	 * Option with the key.
	 */
	const OPTION = 'apg_backup_emergencia';

	/**
	 * Option with the name of the entry file in wp-content.
	 */
	const ENTRADA = 'apg_backup_emergencia_entrada';

	/**
	 * Option with a fingerprint of the address and the key last sent by e-mail.
	 */
	const ENVIADA = 'apg_backup_emergencia_enviada';

	/**
	 * Iterations of PBKDF2 for config.php.
	 */
	const ITERACIONES = 200000;

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( 'apg_backup_settings_saved', array( __CLASS__, 'refresh' ) );
		add_action( 'apg_backup_destinos_cambiados', array( __CLASS__, 'refresh' ) );
		add_action( 'apg_backup_limpia_registro', array( __CLASS__, 'install' ) );
		// The code changes between releases without a new version: in the administration the
		// copy is checked against the files it is made of (a few stat() calls).
		add_action( 'admin_init', array( __CLASS__, 'install' ) );
		add_action( 'admin_init', array( __CLASS__, 'mail_due' ), 20 );
		add_action( 'admin_post_apg_backup_send_emergency', array( __CLASS__, 'handle_send' ) );
		add_action( 'admin_post_apg_backup_standalone', array( __CLASS__, 'handle_standalone' ) );
	}

	/**
	 * The key, created the first time.
	 *
	 * @return string
	 */
	public static function key() {
		$saved = get_site_option( self::OPTION, '' );
		$key   = '' === $saved ? null : APG_Backup_Destinos::decrypt( $saved );
		if ( ! $key ) {
			$key = self::regenerate( false );
		}
		return $key;
	}

	/**
	 * Replaces the key.
	 *
	 * @param bool $write Whether to rewrite config.php now.
	 * @return string The new key.
	 */
	public static function regenerate( $write = true ) {
		$key = implode( '-', str_split( strtoupper( wp_generate_password( 24, false, false ) ), 6 ) );
		update_site_option( self::OPTION, APG_Backup_Destinos::encrypt( $key ) );
		if ( $write ) {
			self::refresh();
		}
		return $key;
	}

	/**
	 * Sends the address and the key by e-mail when they are new: the first time the restorer
	 * works (the first destination) and after every change of the key or of the address (once an hour at most).
	 *
	 * A key shown only in a screen of the settings is a key nobody writes down, and the day it
	 * is needed that screen does not open. The mail of the administrator already resets the
	 * password of the website, so whoever reads it can already take the website: sending the key
	 * there gives nobody a power they did not have.
	 *
	 * Only in the administration of a person, never from WP-CLI or the tests; the fingerprint is
	 * kept even when the mail fails, so a server without mail is not asked on every screen (the
	 * button in Security and emergency sends it again).
	 *
	 * @param bool|null $cli Whether this runs from WP-CLI (null: as it is; the tests say false).
	 * @return void
	 */
	public static function mail_due( $cli = null ) {
		$cli = null === $cli ? ( defined( 'WP_CLI' ) && WP_CLI ) : (bool) $cli;
		// Not in the requests of the screens themselves (heartbeat, AJAX), which come several at
		// once: only a page of the administration that a person opens.
		if ( $cli || wp_doing_cron() || wp_doing_ajax() || self::off() || self::disabled() || ! APG_Backup_Destinos::primary() ) {
			return;
		}
		$mark = self::fingerprint();
		if ( hash_equals( (string) get_site_option( self::ENVIADA, '' ), $mark ) ) {
			return;
		}
		// And never two in a row by itself: two pages opened at the same moment would both see
		// the fingerprint as new. A new key within that time goes out with the button.
		if ( get_site_transient( self::ENVIADA ) ) {
			return;
		}
		set_site_transient( self::ENVIADA, 1, HOUR_IN_SECONDS );
		update_site_option( self::ENVIADA, $mark );
		self::send_mail();
	}

	/**
	 * Fingerprint of the address and the key, to know whether they were already sent. Of the
	 * name of the entry file, not of the whole address: in a network with a domain per site the
	 * address changed with the site visited, and every visit to another domain sent it again.
	 *
	 * @return string
	 */
	private static function fingerprint() {
		return hash_hmac( 'sha256', basename( self::entry() ) . '|' . self::key(), wp_salt( 'auth' ) );
	}

	/**
	 * Sends the address and the key to the addresses of the reports (or the administrator).
	 *
	 * @return bool Whether the mail went out.
	 */
	public static function send_mail() {
		$name = is_multisite() ? get_network()->site_name : get_bloginfo( 'name' );
		$name = wp_specialchars_decode( (string) $name, ENT_QUOTES );
		$ok   = APG_Backup_Informes::mail(
			/* translators: %s: name of the website */
			sprintf( __( '[%s] Emergency restore: keep this e-mail', 'apg-backup-suite' ), $name ),
			array(
				__( 'If the website ever breaks so badly that its administration does not open (a plugin that breaks everything, an update gone wrong), this page restores plugins, themes, files or the database without WordPress:', 'apg-backup-suite' ),
				'',
				/* translators: %s: address */
				sprintf( __( 'Address: %s', 'apg-backup-suite' ), self::url() ),
				/* translators: %s: key */
				sprintf( __( 'Key: %s', 'apg-backup-suite' ), self::key() ),
				'',
				__( 'If the hosting is lost, download the restorer in Security and emergency while the website works: it opens with this same key on a new hosting.', 'apg-backup-suite' ),
				__( 'Keep this e-mail. A new one arrives whenever the key changes; if someone else may have read it, change the key there.', 'apg-backup-suite' ),
				'',
				APG_Backup_Admin::url( 'security' ),
			)
		);
		if ( ! $ok ) {
			APG_Backup_Log::add( 'warning', __( 'The address and the key of the emergency restore could not be sent by e-mail.', 'apg-backup-suite' ) );
		}
		return $ok;
	}

	/**
	 * Sends the address and the key now, for a button a person pressed, and marks them as sent.
	 *
	 * @return bool Whether the mail went out.
	 */
	public static function mail_now() {
		if ( self::off() || self::disabled() || ! APG_Backup_Destinos::primary() || ! self::send_mail() ) {
			return false;
		}
		update_site_option( self::ENVIADA, self::fingerprint() );
		set_site_transient( self::ENVIADA, 1, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * The button that sends the address and the key again.
	 *
	 * @return void
	 */
	public static function handle_send() {
		if ( ! current_user_can( apg_backup_capacidad() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'apg-backup-suite' ), 403 );
		}
		check_admin_referer( 'apg_backup_send_emergency' );
		$ok = self::mail_now();
		APG_Backup_Admin::redirect( 'security', $ok ? 'emergency_sent' : 'emergency_not_sent' );
	}

	/**
	 * Whether there is no restorer here: in the staging of a single website, which has no
	 * destinations of its own and shares wp-content with production.
	 *
	 * @return bool
	 */
	public static function off() {
		return defined( 'APG_BACKUP_STAGING' ) && ! is_multisite();
	}

	/**
	 * Whether the restorer is turned off on this website by a filter: it runs without WordPress,
	 * so it would skip apg_backup_restaurar_fichero; a host that does not trust its
	 * administrators (a public demo) turns it off, and then config.php is deleted, which leaves
	 * the restorer answering that it is not set up.
	 *
	 * @return bool
	 */
	public static function disabled() {
		/**
		 * Filters whether the emergency restorer works on this website.
		 *
		 * @since 0.1.0
		 *
		 * @param bool $active True (default) to keep it.
		 */
		return ! apply_filters( 'apg_backup_emergencia_activa', true );
	}

	/**
	 * Folder of the restorer.
	 *
	 * @return string
	 */
	public static function dir() {
		return APG_Backup_Storage::dir( 'emergency' );
	}

	/**
	 * Address of the restorer.
	 *
	 * @return string
	 */
	public static function url() {
		$url = content_url( basename( self::entry() ) );
		if ( ! is_multisite() ) {
			return $url;
		}
		// In a network each site may have its own domain (artprojectgroup.es, .com…), and
		// content_url() takes that of the site being visited. The restorer is one for the whole
		// network: always the address of the main site, the same on every screen and in every mail.
		$main = wp_parse_url( get_site_url( get_main_site_id() ) );
		if ( empty( $main['host'] ) ) {
			return $url;
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return ( isset( $main['scheme'] ) ? $main['scheme'] : 'https' ) . '://' . $main['host'] . ( isset( $main['port'] ) ? ':' . $main['port'] : '' ) . $path;
	}

	/**
	 * The file of wp-content that answers for the restorer: a random name of its own, so the
	 * address shown in the settings never tells the name of the working folder.
	 *
	 * @return string
	 */
	public static function entry() {
		$name = get_site_option( self::ENTRADA );
		if ( ! is_string( $name ) || ! preg_match( '/^apg-backup-emergencia-[a-z0-9]{16}\.php$/', $name ) ) {
			$name = 'apg-backup-emergencia-' . strtolower( wp_generate_password( 16, false, false ) ) . '.php';
			update_site_option( self::ENTRADA, $name );
		}
		return trailingslashit( WP_CONTENT_DIR ) . $name;
	}

	/**
	 * Writes the entry file, and deletes any other one an earlier name left.
	 *
	 * @param string $dir Folder of the restorer.
	 * @return void
	 */
	private static function write_entry( $dir ) {
		$entry = self::entry();
		$code  = "<?php\n// APG Backup Suite: emergency restorer. Made by the plugin and deleted with it.\nrequire " . var_export( wp_normalize_path( $dir ) . 'index.php', true ) . ";\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- A path written as PHP code.
		if ( ! is_file( $entry ) || (string) file_get_contents( $entry ) !== $code ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
			file_put_contents( $entry, $code ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Own file in wp-content.
		}
		foreach ( APG_Backup_Storage::entries() as $old ) {
			if ( $old !== $entry ) {
				wp_delete_file( $old );
			}
		}
	}

	/**
	 * Fingerprint of the files the restorer is made of: their names, sizes and dates. The version
	 * of the plugin does not change between releases, the code does, so the copy follows this.
	 *
	 * @return string
	 */
	private static function build() {
		$parts = array( APG_BACKUP_VERSION );
		$files = array( APG_BACKUP_PATH . 'includes/emergencia/restaurador.tpl', APG_BACKUP_PATH . 'vendor/composer/installed.json', __FILE__ );
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( APG_BACKUP_PATH . 'includes/motor', FilesystemIterator::SKIP_DOTS ) ) as $item ) {
			$files[] = $item->getPathname();
		}
		sort( $files );
		foreach ( $files as $file ) {
			if ( is_file( $file ) ) {
				$parts[] = $file . ':' . filesize( $file ) . ':' . filemtime( $file );
			}
		}
		return md5( implode( '|', $parts ) );
	}

	/**
	 * Copies the restorer, the engine and the libraries, when this build is not there yet.
	 *
	 * @param bool $force Copy even if the version is there.
	 * @return void
	 */
	public static function install( $force = false ) {
		if ( self::off() ) {
			return;
		}
		if ( self::disabled() ) {
			self::refresh();
			return;
		}
		$dir   = self::dir();
		$stamp = $dir . 'version.txt';
		$build = self::build();
		if ( ! $force && is_file( $stamp ) && trim( (string) file_get_contents( $stamp ) ) === $build ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
			if ( ! is_file( self::entry() ) ) {
				self::write_entry( $dir );
			}
			return;
		}

		copy( APG_BACKUP_PATH . 'includes/emergencia/restaurador.tpl', $dir . 'index.php' );
		file_put_contents( $dir . 'wp-settings.php', "<?php\n// Empty on purpose: wp-config.php ends by loading it, and here WordPress must not load.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Folder of the plugin.
		// The folder is closed like the rest of the working folder: the restorer answers through
		// its entry file in wp-content (entry()). A .htaccess of an earlier build opened index.php.
		file_put_contents( $dir . '.htaccess', "# APG Backup Suite\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Folder of the plugin.
		// The engine and the libraries are emptied first: what an earlier build copied and this one
		// does not need (the whole vendor/, before) must not stay in a folder that answers on the web.
		APG_Backup_Storage::delete_inside( $dir . 'includes/motor' );
		APG_Backup_Storage::delete_inside( $dir . 'vendor' );
		self::copy_tree( APG_BACKUP_PATH . 'includes/motor', $dir . 'includes/motor' );
		self::copy_libraries( $dir . 'vendor' );
		file_put_contents( $stamp, $build ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Folder of the plugin.
		self::write_entry( $dir );
		self::refresh();
	}

	/**
	 * Rewrites config.php with the current destination and passphrase.
	 *
	 * @return void
	 */
	public static function refresh() {
		if ( self::off() ) {
			return;
		}
		$dir  = self::dir();
		$read = APG_Backup_Destinos::enabled();
		$dest = self::disabled() || ! $read ? null : $read[0];
		if ( ! $dest ) {
			wp_delete_file( $dir . 'config.php' );
			return;
		}

		$config = ABSPATH . 'wp-config.php';
		if ( ! file_exists( $config ) ) {
			$config = dirname( ABSPATH ) . '/wp-config.php';
		}
		$secret = array(
			'destinations' => self::destinations( $read ),
			'destination'  => array(
				'type'   => $dest['type'],
				'class'  => APG_Backup_Destinos::types()[ $dest['type'] ]['class'],
				'config' => $dest['config'],
			),
			'passphrase'   => APG_Backup_Destinos::passphrase(),
			'encrypted'    => '1' === (string) APG_Backup_State::get( 'cifrado:' . $dest['id'], '' ),
			'roots'        => APG_Backup_Fuentes::roots(),
			'work'         => APG_Backup_Storage::dir( 'restore' ) . 'emergency/',
			'home'         => network_home_url(),
			'wp_config'    => $config,
		);
		$data   = self::box( $secret ) + array( 'wpinc' => ABSPATH . WPINC . '/' );
		file_put_contents( $dir . 'config.php', "<?php exit; ?>\n" . wp_json_encode( $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Folder of the plugin.
	}

	/**
	 * Every destination switched on, as the restorers open them: in an emergency the parts may be
	 * in different ones, and what is backed up is restored from any of them.
	 *
	 * @param array $read Destinations switched on.
	 * @return array
	 */
	private static function destinations( array $read ) {
		$list = array();
		foreach ( $read as $target ) {
			$list[] = array(
				'label'     => $target['label'],
				'type'      => $target['type'],
				'class'     => APG_Backup_Destinos::types()[ $target['type'] ]['class'],
				'config'    => $target['config'],
				'parts'     => APG_Backup_Destinos::parts( $target ),
				'encrypted' => '1' === (string) APG_Backup_State::get( 'cifrado:' . $target['id'], '' ),
				'repo'      => (string) APG_Backup_State::get( 'repo:' . $target['id'], '' ),
			);
		}
		return $list;
	}

	/**
	 * What a restorer reads before the key: the secret encrypted with the emergency key, and
	 * what it needs to count attempts and to speak the language of the website.
	 *
	 * @param array $secret Secret.
	 * @return array
	 */
	private static function box( array $secret ) {
		APG_Backup_Cripto::load_sodium();
		$salt  = random_bytes( 16 );
		$key   = hash_pbkdf2( 'sha256', self::key(), $salt, self::ITERACIONES, 32, true );
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = $nonce . sodium_crypto_secretbox( wp_json_encode( $secret ), $nonce, $key );
		return array(
			'locale' => get_locale(),
			'salt'   => base64_encode( $salt ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary data in JSON.
			'iter'   => self::ITERACIONES,
			'box'    => base64_encode( $box ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary data in JSON.
			// The proxy of the Security tab, so the restorer counts attempts per visitor as the plugin does.
			'proxy'  => (string) APG_Backup_Settings::get( 'proxy_header' ),
			'trust'  => (string) APG_Backup_Settings::get( 'trusted_proxies' ),
		);
	}

	/**
	 * Builds the restorer for an empty hosting: a ZIP with the folder apg-restore (the installer,
	 * the engine, its libraries, sodium_compat of WordPress and config.php), to upload to the
	 * folder where the website has to be. It opens with the emergency key of today: after a new
	 * key, a new ZIP. The address of the website changes there only in the full version; the
	 * free one puts the website back at its own address (its folders may change).
	 *
	 * @param string $zip File to write.
	 * @return void
	 * @throws APG_Backup_Error When it cannot be built.
	 */
	public static function standalone( $zip ) {
		$read = APG_Backup_Destinos::enabled();
		if ( ! $read ) {
			throw new APG_Backup_Error( 'no_destination', 'There is no destination yet.' );
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new APG_Backup_Error( 'no_zip', 'The ZipArchive extension of PHP is not available on this server.' );
		}
		$migrate = false;
		$secret = array(
			'destinations' => self::destinations( $read ),
			'passphrase'   => APG_Backup_Destinos::passphrase(),
			'migrate'      => $migrate,
			'home'         => network_home_url(),
		);

		$dir = APG_Backup_Storage::dir( 'temp' ) . 'standalone-' . wp_generate_password( 12, false, false ) . '/';
		wp_mkdir_p( $dir );
		try {
			copy( APG_BACKUP_PATH . 'includes/emergencia/instalador.tpl', $dir . 'index.php' );
			// Only the installer answers, also as the folder itself (/apg-restore/, an empty name).
			file_put_contents( $dir . '.htaccess', "# APG Backup Suite: only the restorer answers.\nDirectoryIndex index.php\n<IfModule mod_authz_core.c>\n\tRequire all denied\n\t<FilesMatch \"^(index\\.php)?$\">\n\t\tRequire all granted\n\t</FilesMatch>\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary folder of the plugin.
			self::copy_tree( APG_BACKUP_PATH . 'includes/motor', $dir . 'includes/motor' );
			self::copy_libraries( $dir . 'vendor' );
			if ( is_dir( ABSPATH . WPINC . '/sodium_compat' ) ) {
				self::copy_tree( ABSPATH . WPINC . '/sodium_compat', $dir . 'sodium_compat' );
			}
			file_put_contents( $dir . 'config.php', "<?php exit; ?>\n" . wp_json_encode( self::box( $secret ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary folder of the plugin.

			$archive = new ZipArchive();
			if ( true !== $archive->open( $zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				throw new APG_Backup_Error( 'no_zip', 'The ZIP cannot be written.' );
			}
			$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $items as $item ) {
				$archive->addFile( $item->getPathname(), 'apg-restore/' . str_replace( '\\', '/', substr( $item->getPathname(), strlen( $dir ) ) ) );
			}
			$archive->close();
		} finally {
			APG_Backup_Storage::delete_inside( $dir );
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Temporary folder, already empty.
		}
	}

	/**
	 * Downloads the restorer for an empty hosting (admin_post_apg_backup_standalone).
	 *
	 * @return void
	 */
	public static function handle_standalone() {
		if ( ! current_user_can( apg_backup_capacidad() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'apg-backup-suite' ), 403 );
		}
		check_admin_referer( 'apg_backup_standalone' );
		if ( self::off() || self::disabled() ) {
			APG_Backup_Admin::redirect( 'security', 'standalone_failed' );
		}
		$zip = APG_Backup_Storage::dir( 'temp' ) . 'apg-restore-' . wp_generate_password( 12, false, false ) . '.zip';
		try {
			self::standalone( $zip );
		} catch ( APG_Backup_Error $e ) {
			wp_delete_file( $zip );
			APG_Backup_Log::add( 'error', 'The restorer for an empty hosting could not be built', array( 'error' => $e->getMessage() ) );
			APG_Backup_Admin::redirect( 'security', 'standalone_failed' );
		}
		APG_Backup_Log::add( 'info', 'The restorer for an empty hosting was downloaded', array( 'user' => get_current_user_id() ) );
		$name = 'apg-restore-' . sanitize_file_name( (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) ) . '-' . gmdate( 'Ymd' ) . '.zip';
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . filesize( $zip ) );
		readfile( $zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams the ZIP just built.
		wp_delete_file( $zip );
		exit;
	}

	/**
	 * Copies the libraries the restorer uses, and writes their loader.
	 *
	 * @param string $to Folder vendor of the restorer.
	 * @return void
	 */
	private static function copy_libraries( $to ) {
		$copied = array();
		foreach ( self::LIBRERIAS as $prefix => $path ) {
			if ( is_dir( APG_BACKUP_PATH . 'vendor/' . $path ) ) {
				self::copy_tree( APG_BACKUP_PATH . 'vendor/' . $path, $to . '/' . $path );
				$copied[ $prefix ] = $path;
			}
		}
		if ( ! $copied ) {
			return;
		}
		// Its own loader: the one of Composer also loads the updater, which is not copied.
		$php = "<?php\n// Loader of the libraries of the emergency restorer (APG Backup Suite).\ndefined( 'ABSPATH' ) || exit;\n";
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes the list of folders as PHP code of the loader, not debug output.
		$php .= 'spl_autoload_register( function ( $class ) {' . "\n\tforeach ( " . var_export( $copied, true ) . " as \$prefix => \$path ) {\n\t\tif ( 0 === strpos( \$class, \$prefix ) ) {\n\t\t\t\$file = __DIR__ . '/' . \$path . '/' . str_replace( '\\\\', '/', substr( \$class, strlen( \$prefix ) ) ) . '.php';\n\t\t\tif ( is_file( \$file ) ) {\n\t\t\t\trequire \$file;\n\t\t\t}\n\t\t\treturn;\n\t\t}\n\t}\n} );\n";
		file_put_contents( $to . '/autoload.php', $php ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Folder of the plugin.
	}

	/**
	 * Copies a folder and its contents.
	 *
	 * @param string $from Source.
	 * @param string $to   Target.
	 * @return void
	 */
	private static function copy_tree( $from, $to ) {
		wp_mkdir_p( $to );
		$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $from, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $items as $item ) {
			$target = $to . substr( $item->getPathname(), strlen( $from ) );
			if ( $item->isDir() ) {
				wp_mkdir_p( $target );
			} else {
				copy( $item->getPathname(), $target );
			}
		}
	}
}
