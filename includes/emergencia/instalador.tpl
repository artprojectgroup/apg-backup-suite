<?php
/**
 * Restorer of APG Backup Suite for an empty hosting.
 *
 * The plugin builds a ZIP with this file (as apg-restore/index.php), its engine, its libraries
 * and config.php, which holds the destinations and the passphrase encrypted with the emergency
 * key. Uploaded to the folder where the website has to be, it asks for that key, the backup and
 * the new database, brings WordPress itself when the backup does not hold it, puts back the
 * files and the tables, writes wp-config.php, changes the address and the folders in the
 * database, and deletes itself.
 *
 * phpcs:ignoreFile -- A standalone script: WordPress is not loaded here.
 *
 * @package APG_Backup_Suite
 */

header( 'Content-Type: text/html; charset=utf-8' );
header( 'X-Robots-Tag: noindex, nofollow' );
header( 'Cache-Control: no-store, no-cache, must-revalidate' );
header( 'Referrer-Policy: no-referrer' );
header( 'X-Frame-Options: DENY' );

$apg_es = false;

/**
 * Text in Spanish or English, as the website.
 *
 * @param string $text Text in English.
 * @return string
 */
function apg_t( $text ) {
	global $apg_es;
	static $es = array(
		'Restore on a new hosting'                                                                   => 'Restaurar en un hosting nuevo',
		'Emergency key'                                                                              => 'Clave de emergencia',
		'The emergency key of the website, as its settings show it (Security tab).'                  => 'La clave de emergencia de la web, tal y como la muestran sus ajustes (pestaña Seguridad).',
		'Open'                                                                                       => 'Abrir',
		'The key is not right.'                                                                      => 'La clave no es correcta.',
		'Too many attempts. Wait a few minutes.'                                                     => 'Demasiados intentos. Espera unos minutos.',
		'Try again'                                                                                  => 'Intentarlo de nuevo',
		'This restorer is not complete: download it again from the plugin.'                         => 'Este restaurador no está completo: vuelve a descargarlo desde el plugin.',
		'This restorer was used already. Delete its folder.'                                         => 'Este restaurador ya se ha usado. Borra su carpeta.',
		'Destination'                                                                                => 'Destino',
		'Next'                                                                                       => 'Siguiente',
		'Choose a backup'                                                                            => 'Elige una copia',
		'The backup has no database.'                                                                => 'La copia no tiene base de datos.',
		'Database of the new hosting'                                                                => 'Base de datos del hosting nuevo',
		'Create it empty in the panel of the hosting first.'                                         => 'Créala vacía antes desde el panel del hosting.',
		'Server'                                                                                     => 'Servidor',
		'Name'                                                                                       => 'Nombre',
		'User'                                                                                       => 'Usuario',
		'Password'                                                                                   => 'Contraseña',
		'Address of the website'                                                                     => 'Dirección de la web',
		'Folder'                                                                                     => 'Carpeta',
		'Restore'                                                                                    => 'Restaurar',
		'The database cannot be reached with these details:'                                         => 'No se puede conectar con la base de datos con estos datos:',
		'Not an address of a website.'                                                               => 'No es la dirección de una web.',
		'This version restores the website at its own address:'                                      => 'Esta versión restaura la web en su propia dirección:',
		'A network of sites is restored at its own address:'                                         => 'Una red de sitios se restaura en su propia dirección:',
		'There is a website in this folder or tables of one in this database already. Replace them?' => 'Ya hay una web en esta carpeta o tablas de una en esta base de datos. ¿Las sustituyo?',
		'Yes, replace what is there'                                                                 => 'Sí, sustituir lo que hay',
		'Restoring…'                                                                                 => 'Restaurando…',
		'Do not close this page: it goes on by itself.'                                              => 'No cierres esta página: sigue sola.',
		'Bringing WordPress…'                                                                        => 'Trayendo WordPress…',
		'Putting back the files and the database…'                                                   => 'Restaurando los archivos y la base de datos…',
		'Writing wp-config.php…'                                                                     => 'Escribiendo wp-config.php…',
		'Changing the address and the folders…'                                                      => 'Cambiando la dirección y las carpetas…',
		'Continue'                                                                                   => 'Continuar',
		'Restored. This restorer has deleted itself.'                                                => 'Restaurado. Este restaurador se ha borrado.',
		'Delete the folder apg-restore yourself: it could not be deleted.'                           => 'Borra tú la carpeta apg-restore: no se ha podido borrar.',
		'These restrictions between tables could not be put back:'                                   => 'No se han podido volver a poner estas restricciones entre tablas:',
		'Open the website'                                                                           => 'Abrir la web',
		'Log in'                                                                                     => 'Acceder',
		'The restore stopped:'                                                                       => 'La restauración se ha detenido:',
	);
	return $apg_es && isset( $es[ $text ] ) ? $es[ $text ] : $text;
}

/**
 * Escapes for HTML.
 *
 * @param string $text Text.
 * @return string
 */
function apg_e( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * Sends a page and stops.
 *
 * @param string $body   Content, escaped.
 * @param int    $status HTTP status.
 */
function apg_page( $body, $status = 200 ) {
	http_response_code( $status );
	echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title>' . apg_e( apg_t( 'Restore on a new hosting' ) ) . '</title>';
	echo '<style>body{background:#f0f0f1;color:#3c434a;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;font-size:14px;line-height:1.5;margin:0;padding:48px 16px}main{background:#fff;border:1px solid #c3c4c7;margin:0 auto;max-width:640px;padding:24px 32px}h1{font-size:20px;font-weight:400;margin:0 0 16px}h2{font-size:15px;margin:20px 0 8px}label{display:block;margin:8px 0}button{background:#2271b1;border:1px solid #2271b1;border-radius:3px;color:#fff;cursor:pointer;font-size:13px;line-height:2.15;padding:0 10px}input[type=password],input[type=text],input[type=url],select{box-sizing:border-box;width:100%;padding:4px}.description{color:#646970}.error{border-left:4px solid #d63638;padding:4px 12px}.ok{border-left:4px solid #00a32a;padding:4px 12px}progress{width:100%}</style>';
	echo '</head><body><main><h1>' . apg_e( apg_t( 'Restore on a new hosting' ) ) . '</h1>' . $body . '</main></body></html>';
	exit;
}

/**
 * Hidden fields that carry the key and the choices to the next request.
 *
 * @param array $fields Fields.
 * @return string
 */
function apg_hidden( array $fields ) {
	$html = '';
	foreach ( $fields as $name => $value ) {
		$html .= '<input type="hidden" name="' . apg_e( $name ) . '" value="' . apg_e( $value ) . '">';
	}
	return $html;
}

/**
 * A page that goes on by itself.
 *
 * @param string $key   Emergency key.
 * @param string $what  What it is doing.
 * @param int    $value Done.
 * @param int    $max   Total.
 */
function apg_next( $key, $what, $value = 0, $max = 0 ) {
	apg_page(
		'<p>' . apg_e( apg_t( $what ) ) . '</p>'
		. ( $max > 0 ? '<progress max="' . (int) $max . '" value="' . (int) $value . '"></progress>' : '' )
		. '<p class="description">' . apg_e( apg_t( 'Do not close this page: it goes on by itself.' ) ) . '</p>'
		. '<form method="post" id="apg-step">' . apg_hidden( array( 'key' => $key, 'run' => '1' ) ) . '<p><button type="submit">' . apg_e( apg_t( 'Continue' ) ) . '</button></p></form>'
		. '<script>setTimeout(function(){document.getElementById("apg-step").submit();},300);</script>'
	);
}

/**
 * Reads a file written with apg_write().
 *
 * @param string $file File.
 * @return mixed|null
 */
function apg_read( $file ) {
	return is_file( $file ) ? json_decode( (string) substr( (string) file_get_contents( $file ), 14 ), true ) : null;
}

/**
 * Writes data that the web never reads (the file starts by stopping PHP), aside and renamed: a
 * request that dies while writing never leaves half a file.
 *
 * @param string $file File.
 * @param mixed  $data Data.
 */
function apg_write( $file, $data ) {
	file_put_contents( $file . '.tmp', '<?php exit; ?>' . json_encode( $data ) );
	rename( $file . '.tmp', $file );
}

/**
 * Deletes a folder and what it holds.
 *
 * @param string $dir Folder.
 * @return bool Whether it is gone.
 */
function apg_delete_tree( $dir ) {
	if ( ! is_dir( $dir ) || is_link( $dir ) ) {
		return ! file_exists( $dir ) || @unlink( $dir );
	}
	foreach ( (array) scandir( $dir ) as $item ) {
		if ( '.' !== $item && '..' !== $item ) {
			apg_delete_tree( $dir . '/' . $item );
		}
	}
	return @rmdir( $dir );
}

/**
 * Connects to the new database.
 *
 * @param array $db Host, name, user, password.
 * @return mysqli|string The connection, or why it fails.
 */
function apg_connect( array $db ) {
	$host = (string) $db['host'];
	$port = null;
	$sock = null;
	if ( 1 === substr_count( $host, ':' ) ) {
		list( $host, $rest ) = explode( ':', $host );
		if ( ctype_digit( $rest ) ) {
			$port = (int) $rest;
		} else {
			$sock = $rest;
		}
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$link = mysqli_init();
	if ( ! @mysqli_real_connect( $link, $host, (string) $db['user'], (string) $db['pass'], (string) $db['name'], $port, $sock ) ) {
		return mysqli_connect_error() ? mysqli_connect_error() : 'unknown error';
	}
	mysqli_set_charset( $link, 'utf8mb4' );
	return $link;
}

/**
 * The address this folder is reached at, without apg-restore/.
 *
 * @return string
 */
function apg_here() {
	$https = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) ) || ( isset( $_SERVER['SERVER_PORT'] ) && 443 === (int) $_SERVER['SERVER_PORT'] );
	$host  = isset( $_SERVER['HTTP_HOST'] ) ? preg_replace( '/[^A-Za-z0-9.\-:\[\]]/', '', (string) $_SERVER['HTTP_HOST'] ) : 'localhost';
	$path  = isset( $_SERVER['SCRIPT_NAME'] ) ? dirname( dirname( (string) $_SERVER['SCRIPT_NAME'] ) ) : '';
	$path  = '/' === $path || '\\' === $path || '.' === $path ? '' : rtrim( str_replace( '\\', '/', $path ), '/' );
	return ( $https ? 'https://' : 'http://' ) . $host . $path;
}

/**
 * The value of a constant in PHP, in single quotes.
 *
 * @param string $value Value.
 * @return string
 */
function apg_php_string( $value ) {
	return "'" . addcslashes( (string) $value, "\\'" ) . "'";
}

/**
 * wp-config.php for the new hosting: the one of the backup with the new database (and, when the
 * address changes, the new address in WP_HOME and WP_SITEURL), or one made from
 * wp-config-sample.php with new salts.
 *
 * @param string $target  Folder of the website.
 * @param array  $db      New database.
 * @param string $prefix  Prefix of the tables.
 * @param array  $folders Old folder => new folder.
 * @param string $url     New address.
 * @return void
 * @throws APG_Backup_Error When it cannot be written.
 */
function apg_write_config( $target, array $db, $prefix, array $folders, $url ) {
	$file = $target . 'wp-config.php';
	$php  = is_file( $file ) ? (string) file_get_contents( $file ) : '';
	if ( '' === $php ) {
		$php = is_file( $target . 'wp-config-sample.php' ) ? (string) file_get_contents( $target . 'wp-config-sample.php' ) : '';
		if ( '' === $php ) {
			$php = "<?php\ndefine( 'DB_NAME', 'database_name_here' );\ndefine( 'DB_USER', 'username_here' );\ndefine( 'DB_PASSWORD', 'password_here' );\ndefine( 'DB_HOST', 'localhost' );\ndefine( 'DB_CHARSET', 'utf8mb4' );\ndefine( 'DB_COLLATE', '' );\n\$table_prefix = 'wp_';\ndefine( 'WP_DEBUG', false );\nif ( ! defined( 'ABSPATH' ) ) {\n\tdefine( 'ABSPATH', __DIR__ . '/' );\n}\nrequire_once ABSPATH . 'wp-settings.php';\n";
		}
		$php = preg_replace_callback(
			"/'put your unique phrase here'/",
			function () {
				return apg_php_string( substr( strtr( base64_encode( random_bytes( 48 ) ), '+/=', '-_.' ), 0, 64 ) );
			},
			$php
		);
		$php = preg_replace( '/\$table_prefix\s*=\s*([\'"]).*?\1\s*;/', '$table_prefix = ' . str_replace( '$', '\\$', apg_php_string( $prefix ) ) . ';', $php, 1 );
	}
	$values = array(
		'DB_NAME'     => $db['name'],
		'DB_USER'     => $db['user'],
		'DB_PASSWORD' => $db['pass'],
		'DB_HOST'     => $db['host'],
	);
	if ( '' !== $url ) {
		$values['WP_HOME']    = $url;
		$values['WP_SITEURL'] = $url;
	}
	foreach ( $values as $name => $value ) {
		$php = preg_replace_callback(
			'/define\(\s*([\'"])' . $name . '\1\s*,\s*(?:\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")\s*\)/',
			function () use ( $name, $value ) {
				return 'define( ' . apg_php_string( $name ) . ', ' . apg_php_string( $value ) . ' )';
			},
			$php
		);
	}
	// Folders of the old server written in it (WP_CONTENT_DIR, a cache, a log).
	foreach ( $folders as $old => $new ) {
		$php = str_replace( rtrim( $old, '/' ) . '/', rtrim( $new, '/' ) . '/', $php );
	}
	if ( false === file_put_contents( $file, $php ) ) {
		throw new APG_Backup_Error( 'disk_write', 'wp-config.php cannot be written.' );
	}
}

/**
 * Brings WordPress from wordpress.org, checked against its SHA-1, and puts it in the folder of
 * the website without its wp-content (which comes from the backup).
 *
 * @param string $version Version.
 * @param string $target  Folder of the website.
 * @param string $work    Working folder.
 * @return void
 * @throws APG_Backup_Error When it cannot.
 */
function apg_bring_wordpress( $version, $target, $work ) {
	if ( ! preg_match( '/^\d+\.\d+(\.\d+)?$/', (string) $version ) ) {
		throw new APG_Backup_Error( 'core_version', 'The backup does not say which version of WordPress it comes from.' );
	}
	if ( ! class_exists( 'ZipArchive' ) ) {
		throw new APG_Backup_Error( 'no_zip', 'The ZipArchive extension of PHP is not available: upload WordPress ' . $version . ' to this folder yourself (without its wp-content) and continue.' );
	}
	$url  = 'https://downloads.wordpress.org/release/wordpress-' . $version . '.zip';
	$sum  = APG_Backup_Http::request( 'GET', $url . '.sha1', array(), '', 60 );
	$sha1 = strtolower( substr( trim( $sum['body'] ), 0, 40 ) );
	if ( 200 !== $sum['status'] || ! preg_match( '/^[0-9a-f]{40}$/', $sha1 ) ) {
		throw new APG_Backup_Error( 'core_download', 'WordPress ' . $version . ' cannot be brought from wordpress.org (' . $sum['status'] . ').' );
	}
	$zip = $work . 'wordpress.zip';
	if ( ! is_file( $zip ) || sha1_file( $zip ) !== $sha1 ) {
		$out    = fopen( $zip, 'wb' );
		$handle = curl_init( $url );
		curl_setopt_array(
			$handle,
			array(
				CURLOPT_FILE           => $out,
				CURLOPT_TIMEOUT        => 600,
				CURLOPT_CONNECTTIMEOUT => 20,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_USERAGENT      => APG_Backup_Http::AGENTE,
			)
		);
		$done = curl_exec( $handle );
		$code = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );
		fclose( $out );
		if ( false === $done || 200 !== $code || sha1_file( $zip ) !== $sha1 ) {
			@unlink( $zip );
			throw new APG_Backup_Error( 'core_download', 'WordPress ' . $version . ' arrived incomplete from wordpress.org (' . $code . ').', true );
		}
	}
	$archive = new ZipArchive();
	if ( true !== $archive->open( $zip ) ) {
		throw new APG_Backup_Error( 'core_download', 'The ZIP of WordPress cannot be opened.' );
	}
	for ( $i = 0; $i < $archive->numFiles; $i++ ) {
		$name = (string) $archive->getNameIndex( $i );
		if ( 0 !== strpos( $name, 'wordpress/' ) || 0 === strpos( $name, 'wordpress/wp-content/' ) || preg_match( '#(^|/)\.\.(/|$)#', $name ) || '/' === substr( $name, -1 ) ) {
			continue;
		}
		$to = $target . substr( $name, 10 );
		if ( ! is_dir( dirname( $to ) ) ) {
			mkdir( dirname( $to ), 0755, true );
		}
		if ( false === file_put_contents( $to, $archive->getFromIndex( $i ) ) ) {
			$archive->close();
			throw new APG_Backup_Error( 'disk_write', 'A file of WordPress cannot be written: ' . substr( $name, 10 ) );
		}
	}
	$archive->close();
	@unlink( $zip );
}

$apg_dir    = __DIR__ . '/';
$apg_target = dirname( __DIR__ ) . '/';
$apg_config = is_file( $apg_dir . 'config.php' ) ? (string) file_get_contents( $apg_dir . 'config.php' ) : '';
$apg_config = json_decode( (string) substr( $apg_config, (int) strpos( $apg_config, "\n" ) + 1 ), true );
if ( ! is_array( $apg_config ) || empty( $apg_config['box'] ) || ! is_file( $apg_dir . 'includes/motor/cargador.php' ) ) {
	apg_page( '<p class="error">' . apg_e( apg_t( 'This restorer is not complete: download it again from the plugin.' ) ) . '</p>', 503 );
}
$apg_es = isset( $apg_config['locale'] ) && 0 === strpos( (string) $apg_config['locale'], 'es' );
if ( is_file( $apg_dir . 'used.php' ) ) {
	apg_page( '<p class="error">' . apg_e( apg_t( 'This restorer was used already. Delete its folder.' ) ) . '</p>', 410 );
}

define( 'ABSPATH', $apg_dir );
if ( ! function_exists( 'sodium_crypto_secretbox_open' ) && is_file( $apg_dir . 'sodium_compat/autoload.php' ) ) {
	require_once $apg_dir . 'sodium_compat/autoload.php';
}
require $apg_dir . 'includes/motor/cargador.php';

// Attempts: five wrong keys in ten minutes from one visitor lock that visitor for ten minutes, as
// in the emergency restorer (behind the proxy set in the Security tab of the plugin, the visitor
// is the one that proxy reports).
$apg_ip            = APG_Backup_Red::client_ip(
	$_SERVER,
	isset( $apg_config['proxy'] ) ? (string) $apg_config['proxy'] : '',
	isset( $apg_config['trust'] ) ? preg_split( '/\R/', (string) $apg_config['trust'] ) : array()
);
$apg_ip            = substr( hash( 'sha256', $apg_ip . (string) $apg_config['salt'] ), 0, 16 );
$apg_attempts_file = $apg_dir . 'attempts.php';
$apg_all_attempts  = (array) apg_read( $apg_attempts_file );
$apg_attempts      = array();
foreach ( isset( $apg_all_attempts[ $apg_ip ] ) ? (array) $apg_all_attempts[ $apg_ip ] : array() as $apg_t ) {
	if ( $apg_t > time() - 600 ) {
		$apg_attempts[] = $apg_t;
	}
}

$apg_key = isset( $_POST['key'] ) ? (string) $_POST['key'] : '';
if ( '' === $apg_key ) {
	apg_page( '<form method="post"><label>' . apg_e( apg_t( 'Emergency key' ) ) . '<input type="password" name="key" autocomplete="off" autofocus></label><p class="description">' . apg_e( apg_t( 'The emergency key of the website, as its settings show it (Security tab).' ) ) . '</p><p><button type="submit">' . apg_e( apg_t( 'Open' ) ) . '</button></p></form>' );
}
if ( count( $apg_attempts ) >= 5 ) {
	apg_page( '<p class="error">' . apg_e( apg_t( 'Too many attempts. Wait a few minutes.' ) ) . '</p>', 429 );
}

$apg_secret  = null;
$apg_box_key = '';
$apg_raw     = base64_decode( (string) $apg_config['box'], true );
if ( false !== $apg_raw && function_exists( 'sodium_crypto_secretbox_open' ) ) {
	$apg_box_key = hash_pbkdf2( 'sha256', $apg_key, (string) base64_decode( (string) $apg_config['salt'] ), (int) $apg_config['iter'], 32, true );
	$apg_plain   = sodium_crypto_secretbox_open( substr( $apg_raw, 24 ), substr( $apg_raw, 0, 24 ), $apg_box_key );
	$apg_secret  = false === $apg_plain ? null : json_decode( $apg_plain, true );
}
if ( ! is_array( $apg_secret ) || empty( $apg_secret['destinations'] ) ) {
	$apg_attempts[]               = time();
	$apg_all_attempts[ $apg_ip ] = $apg_attempts;
	apg_write( $apg_attempts_file, $apg_all_attempts );
	apg_page( '<p class="error">' . apg_e( apg_t( 'The key is not right.' ) ) . '</p><p><a href="">' . apg_e( apg_t( 'Try again' ) ) . '</a></p>', 403 );
}

// The working folder: a random name, kept in a file the web never reads.
$apg_work_name = apg_read( $apg_dir . 'work.php' );
if ( ! is_string( $apg_work_name ) || ! preg_match( '/^work-[0-9a-f]{32}$/', $apg_work_name ) ) {
	$apg_work_name = 'work-' . bin2hex( random_bytes( 16 ) );
	apg_write( $apg_dir . 'work.php', $apg_work_name );
}
$apg_work = $apg_dir . $apg_work_name . '/';
if ( ! is_dir( $apg_work ) ) {
	mkdir( $apg_work, 0755, true );
	file_put_contents( $apg_work . '.htaccess', "Require all denied\n" );
	file_put_contents( $apg_work . 'index.php', "<?php\n// Silence is golden.\n" );
}

/**
 * The details of the new database, encrypted with the key in the working folder: they never
 * travel back to the browser.
 *
 * @param string     $file Working file.
 * @param string     $key  Key of the box.
 * @param array|null $db   Details to save, or null to read them.
 * @return array|null
 */
function apg_db_details( $file, $key, $db = null ) {
	if ( null !== $db ) {
		$nonce = random_bytes( 24 );
		apg_write( $file, base64_encode( $nonce . sodium_crypto_secretbox( json_encode( $db ), $nonce, $key ) ) );
		return $db;
	}
	$raw   = base64_decode( (string) apg_read( $file ), true );
	$plain = false === $raw || strlen( $raw ) < 25 ? false : sodium_crypto_secretbox_open( substr( $raw, 24 ), substr( $raw, 0, 24 ), $key );
	return false === $plain ? null : json_decode( $plain, true );
}

try {
	$apg_dests = (array) $apg_secret['destinations'];
	$apg_state = apg_read( $apg_work . 'state.php' );

	// One request at a time: a second tab waits.
	$apg_lock = fopen( $apg_work . 'run.lock', 'c' );
	if ( ! $apg_lock || ! flock( $apg_lock, LOCK_EX | LOCK_NB ) ) {
		apg_next( $apg_key, 'Restoring…' );
	}

	if ( ! is_array( $apg_state ) || empty( $_POST['run'] ) ) {
		// 0. Which destination (each holds some parts).
		if ( count( $apg_dests ) > 1 && ! isset( $_POST['dest'] ) ) {
			$apg_opts = '';
			foreach ( $apg_dests as $apg_n => $apg_d ) {
				$apg_opts .= '<option value="' . (int) $apg_n . '">' . apg_e( $apg_d['label'] . ( ! empty( $apg_d['parts'] ) ? ' — ' . implode( ', ', (array) $apg_d['parts'] ) : '' ) ) . '</option>';
			}
			apg_page( '<form method="post">' . apg_hidden( array( 'key' => $apg_key ) ) . '<label>' . apg_e( apg_t( 'Destination' ) ) . '<select name="dest">' . $apg_opts . '</select></label><p><button type="submit">' . apg_e( apg_t( 'Next' ) ) . '</button></p></form>' );
		}
		$apg_dest_i = isset( $_POST['dest'] ) && isset( $apg_dests[ (int) $_POST['dest'] ] ) ? (int) $_POST['dest'] : 0;
	} else {
		$apg_dest_i = (int) $apg_state['dest_i'];
	}
	$apg_dest       = $apg_dests[ $apg_dest_i ];
	$apg_dest_class = isset( $apg_dest['class'] ) ? (string) $apg_dest['class'] : '';
	if ( ! preg_match( '/^APG_Backup_Destino_[A-Za-z0-9_]+$/', $apg_dest_class ) || ! class_exists( $apg_dest_class ) || ! in_array( 'APG_Backup_Destino', class_implements( $apg_dest_class ), true ) ) {
		throw new APG_Backup_Error( 'destination_type', 'This destination cannot be used from the restorer.' );
	}
	$apg_repo = APG_Backup_Repositorio::open( new $apg_dest_class( (array) $apg_dest['config'] ), '' === (string) $apg_secret['passphrase'] ? null : $apg_secret['passphrase'], ! empty( $apg_dest['encrypted'] ) );
	if ( ! empty( $apg_dest['repo'] ) && $apg_repo->id() !== $apg_dest['repo'] ) {
		throw new APG_Backup_Error( 'destination_changed', 'The destination holds other backups than the ones of this website.' );
	}

	if ( ! is_array( $apg_state ) || empty( $_POST['run'] ) ) {
		// 1. Which backup.
		$apg_snapshot = isset( $_POST['snapshot'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $_POST['snapshot'] ) : '';
		if ( '' === $apg_snapshot || ! in_array( $apg_snapshot, $apg_repo->snapshots(), true ) ) {
			$apg_options = '';
			foreach ( array_reverse( $apg_repo->snapshots() ) as $apg_id ) {
				$apg_date     = DateTime::createFromFormat( 'Ymd-His', substr( $apg_id, 0, 15 ), new DateTimeZone( 'UTC' ) );
				$apg_options .= '<option value="' . apg_e( $apg_id ) . '">' . apg_e( $apg_date ? $apg_date->format( 'Y-m-d H:i' ) . ' UTC' : $apg_id ) . '</option>';
			}
			apg_page( '<form method="post">' . apg_hidden( array( 'key' => $apg_key, 'dest' => (string) $apg_dest_i ) ) . '<label>' . apg_e( apg_t( 'Choose a backup' ) ) . '<select name="snapshot">' . $apg_options . '</select></label><p><button type="submit">' . apg_e( apg_t( 'Next' ) ) . '</button></p></form>' );
		}
		$apg_manifest = json_decode( $apg_repo->read_snapshot( $apg_snapshot ), true );
		if ( ! is_array( $apg_manifest ) ) {
			throw new APG_Backup_Error( 'corrupt_snapshot', 'The backup cannot be read.' );
		}
		if ( empty( $apg_manifest['tables'] ) ) {
			throw new APG_Backup_Error( 'no_database', apg_t( 'The backup has no database.' ) );
		}
		$apg_source = isset( $apg_manifest['source'] ) ? (array) $apg_manifest['source'] : array();
		$apg_old    = rtrim( isset( $apg_source['url'] ) ? (string) $apg_source['url'] : (string) $apg_secret['home'], '/' );

		// 2. The new database and the address.
		$apg_db    = array(
			'host' => isset( $_POST['db_host'] ) ? trim( (string) $_POST['db_host'] ) : 'localhost',
			'name' => isset( $_POST['db_name'] ) ? trim( (string) $_POST['db_name'] ) : '',
			'user' => isset( $_POST['db_user'] ) ? trim( (string) $_POST['db_user'] ) : '',
			'pass' => isset( $_POST['db_pass'] ) ? (string) $_POST['db_pass'] : '',
		);
		$apg_url   = isset( $_POST['url'] ) ? rtrim( trim( (string) $_POST['url'] ), '/' ) : ( ! empty( $apg_secret['migrate'] ) ? apg_here() : $apg_old );
		$apg_error = '';
		$apg_ask   = false;
		if ( ! empty( $_POST['go'] ) ) {
			$apg_link = apg_connect( $apg_db );
			$apg_host = parse_url( $apg_url, PHP_URL_HOST );
			if ( ! $apg_link instanceof mysqli ) {
				$apg_error = apg_t( 'The database cannot be reached with these details:' ) . ' ' . $apg_link;
			} elseif ( ! preg_match( '#^https?://#i', $apg_url ) || ! $apg_host || false !== strpbrk( $apg_url, " \"'<>\\" ) ) {
				$apg_error = apg_t( 'Not an address of a website.' );
			} elseif ( $apg_url !== $apg_old && empty( $apg_secret['migrate'] ) ) {
				$apg_error = apg_t( 'This version restores the website at its own address:' ) . ' ' . $apg_old;
			} elseif ( $apg_url !== $apg_old && ! empty( $apg_source['multisite'] ) ) {
				$apg_error = apg_t( 'A network of sites is restored at its own address:' ) . ' ' . $apg_old;
			} else {
				$apg_prefix = isset( $apg_source['base_prefix'] ) ? (string) $apg_source['base_prefix'] : 'wp_';
				$apg_found  = $apg_link->query( "SHOW TABLES LIKE '" . $apg_link->real_escape_string( addcslashes( $apg_prefix, '%_\\' ) ) . "%'" );
				$apg_there  = ( $apg_found && $apg_found->num_rows > 0 ) || is_file( $apg_target . 'wp-config.php' ) || is_dir( $apg_target . 'wp-content' ) || is_file( $apg_target . 'wp-includes/version.php' );
				if ( $apg_there && empty( $_POST['replace'] ) ) {
					$apg_ask = true;
				} else {
					apg_db_details( $apg_work . 'db.php', $apg_box_key, $apg_db );
					$apg_has_core = false;
					foreach ( (array) $apg_manifest['files'] as $apg_file ) {
						if ( 'abspath/wp-includes/version.php' === $apg_file[0] ) {
							$apg_has_core = true;
							break;
						}
					}
					$apg_state = array(
						'stage'    => $apg_has_core ? 'restore' : 'core',
						'dest_i'   => $apg_dest_i,
						'snapshot' => $apg_snapshot,
						'url'      => $apg_url,
						'source'   => $apg_source,
						'tables'   => array_values(
							array_filter(
								array_map(
									function ( $t ) {
										return (string) $t['table'];
									},
									(array) $apg_manifest['tables']
								),
								function ( $t ) {
									return ! preg_match( '/^apgx-/', $t );
								}
							)
						),
						'restore'  => null,
						'table'    => 0,
						'cursor'   => array(),
					);
					apg_write( $apg_work . 'state.php', $apg_state );
					apg_next( $apg_key, 'Restoring…' );
				}
			}
		}
		$apg_field = function ( $name, $label, $value, $type = 'text' ) {
			return '<label>' . apg_e( apg_t( $label ) ) . '<input type="' . $type . '" name="' . $name . '" value="' . ( 'password' === $type ? '' : apg_e( $value ) ) . '" autocomplete="off"></label>';
		};
		apg_page(
			( '' !== $apg_error ? '<p class="error">' . apg_e( $apg_error ) . '</p>' : '' )
			. '<form method="post">' . apg_hidden( array( 'key' => $apg_key, 'dest' => (string) $apg_dest_i, 'snapshot' => $apg_snapshot ) )
			. '<h2>' . apg_e( apg_t( 'Database of the new hosting' ) ) . '</h2><p class="description">' . apg_e( apg_t( 'Create it empty in the panel of the hosting first.' ) ) . '</p>'
			. $apg_field( 'db_host', 'Server', $apg_db['host'] ) . $apg_field( 'db_name', 'Name', $apg_db['name'] ) . $apg_field( 'db_user', 'User', $apg_db['user'] ) . $apg_field( 'db_pass', 'Password', '', 'password' )
			. '<h2>' . apg_e( apg_t( 'Address of the website' ) ) . '</h2>'
			. ( ! empty( $apg_secret['migrate'] ) ? $apg_field( 'url', 'Address of the website', $apg_url, 'url' ) : '<p><code>' . apg_e( $apg_old ) . '</code></p>' . apg_hidden( array( 'url' => $apg_old ) ) )
			. '<p class="description">' . apg_e( apg_t( 'Folder' ) ) . ': <code>' . apg_e( $apg_target ) . '</code></p>'
			. ( $apg_ask ? '<p class="error">' . apg_e( apg_t( 'There is a website in this folder or tables of one in this database already. Replace them?' ) ) . '</p><label><input type="checkbox" name="replace" value="1"> ' . apg_e( apg_t( 'Yes, replace what is there' ) ) . '</label>' : '' )
			. '<p><button type="submit" name="go" value="1">' . apg_e( apg_t( 'Restore' ) ) . '</button></p></form>'
		);
	}

	// 3. The restore, step by step.
	if ( function_exists( 'set_time_limit' ) ) { // Disabled by some hosts: then it does not exist.
		@set_time_limit( 0 );
	}
	$apg_deadline = microtime( true ) + 15;
	$apg_db       = apg_db_details( $apg_work . 'db.php', $apg_box_key );
	$apg_link     = is_array( $apg_db ) ? apg_connect( $apg_db ) : 'no details';
	if ( ! $apg_link instanceof mysqli ) {
		throw new APG_Backup_Error( 'no_database', 'The database cannot be reached: ' . $apg_link );
	}
	$apg_source = (array) $apg_state['source'];
	$apg_roots  = array(
		'abspath' => rtrim( $apg_target, '/' ),
		'content' => $apg_target . 'wp-content',
	);
	$apg_old_roots = isset( $apg_source['roots'] ) ? (array) $apg_source['roots'] : array();
	if ( isset( $apg_old_roots['config'] ) ) {
		$apg_roots['config'] = rtrim( $apg_target, '/' );
	}
	if ( isset( $apg_old_roots['plugins'] ) ) {
		$apg_roots['plugins'] = $apg_target . 'wp-content/plugins';
	}
	if ( isset( $apg_old_roots['uploads'] ) ) {
		$apg_roots['uploads'] = $apg_target . 'wp-content/uploads';
	}

	if ( 'core' === $apg_state['stage'] ) {
		if ( ! is_file( $apg_target . 'wp-includes/version.php' ) ) {
			apg_bring_wordpress( isset( $apg_source['wp'] ) ? (string) $apg_source['wp'] : '', $apg_target, $apg_work );
		}
		$apg_state['stage'] = 'restore';
		apg_write( $apg_work . 'state.php', $apg_state );
		apg_next( $apg_key, 'Putting back the files and the database…' );
	}

	if ( 'restore' === $apg_state['stage'] ) {
		$apg_restorer = new APG_Backup_Restaurador( $apg_repo, $apg_roots, $apg_link, $apg_work . 'restore/' );
		if ( ! is_array( $apg_state['restore'] ) ) {
			$apg_state['restore'] = $apg_restorer->start( $apg_state['snapshot'], array( 'path:abspath', 'path:config', 'content', 'path:plugins', 'path:uploads', 'database' ), true );
		}
		$apg_restore = $apg_state['restore'];
		$apg_restorer->run( $apg_restore, $apg_deadline );
		$apg_state['restore'] = $apg_restore;
		if ( $apg_restore['done'] ) {
			$apg_state['stage'] = 'config';
		}
		apg_write( $apg_work . 'state.php', $apg_state );
		apg_next( $apg_key, $apg_restore['done'] ? 'Writing wp-config.php…' : 'Putting back the files and the database…', $apg_restore['i'] + $apg_restore['j'], max( 1, $apg_restore['files'] + $apg_restore['tables'] ) );
	}

	// The old folders, as the backup knew them, and where they are now.
	$apg_folders = array();
	foreach ( $apg_old_roots as $apg_name => $apg_old_root ) {
		if ( isset( $apg_roots[ $apg_name ] ) ) {
			$apg_folders[ (string) $apg_old_root ] = $apg_roots[ $apg_name ];
		}
	}
	$apg_old_url = rtrim( isset( $apg_source['url'] ) ? (string) $apg_source['url'] : '', '/' );

	if ( 'config' === $apg_state['stage'] ) {
		apg_write_config( $apg_target, $apg_db, isset( $apg_source['base_prefix'] ) ? (string) $apg_source['base_prefix'] : 'wp_', $apg_folders, $apg_state['url'] !== $apg_old_url ? $apg_state['url'] : '' );
		$apg_state['stage'] = 'urls';
		apg_write( $apg_work . 'state.php', $apg_state );
		apg_next( $apg_key, 'Changing the address and the folders…' );
	}

	if ( 'urls' === $apg_state['stage'] ) {
		$apg_urls = array();
		if ( $apg_state['url'] !== $apg_old_url ) {
			$apg_urls[ $apg_old_url ] = $apg_state['url'];
			if ( ! empty( $apg_source['site_url'] ) ) {
				$apg_site_path                                       = substr( rtrim( (string) $apg_source['site_url'], '/' ), strlen( $apg_old_url ) );
				$apg_urls[ rtrim( (string) $apg_source['site_url'], '/' ) ] = $apg_state['url'] . $apg_site_path;
			}
		}
		$apg_pairs  = APG_Backup_Sustitucion::pairs( $apg_urls, $apg_folders );
		$apg_tables = (array) $apg_state['tables'];
		while ( $apg_pairs && $apg_state['table'] < count( $apg_tables ) && microtime( true ) < $apg_deadline ) {
			$apg_cursor = (array) $apg_state['cursor'];
			APG_Backup_Sustitucion::table( $apg_link, $apg_tables[ $apg_state['table'] ], $apg_pairs, $apg_cursor, $apg_deadline );
			$apg_state['cursor'] = $apg_cursor;
			if ( ! empty( $apg_cursor['done'] ) ) {
				++$apg_state['table'];
				$apg_state['cursor'] = array();
			}
		}
		if ( $apg_pairs && $apg_state['table'] < count( $apg_tables ) ) {
			apg_write( $apg_work . 'state.php', $apg_state );
			apg_next( $apg_key, 'Changing the address and the folders…', $apg_state['table'], count( $apg_tables ) );
		}

		// The rules of the permalinks, when the backup had none (on Apache, nothing else reads it).
		if ( ! is_file( $apg_target . '.htaccess' ) ) {
			$apg_base = (string) parse_url( $apg_state['url'], PHP_URL_PATH );
			$apg_base = rtrim( $apg_base, '/' ) . '/';
			file_put_contents( $apg_target . '.htaccess', "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\nRewriteBase " . $apg_base . "\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . " . $apg_base . "index.php [L]\n</IfModule>\n# END WordPress\n" );
		}

		// Done: the restorer deletes itself, and if it cannot, it never runs again.
		$apg_fk   = empty( $apg_state['restore']['fk_failed'] ) ? '' : '<p class="error">' . apg_e( apg_t( 'These restrictions between tables could not be put back:' ) ) . '</p><ul><li>' . implode( '</li><li>', array_map( 'apg_e', (array) $apg_state['restore']['fk_failed'] ) ) . '</li></ul>';
		$apg_home = $apg_state['url'];
		apg_write( $apg_dir . 'used.php', time() );
		flock( $apg_lock, LOCK_UN );
		fclose( $apg_lock );
		$apg_gone = apg_delete_tree( rtrim( $apg_dir, '/' ) );
		apg_page(
			'<p class="ok">' . apg_e( apg_t( 'Restored. This restorer has deleted itself.' ) ) . '</p>'
			. ( $apg_gone ? '' : '<p class="error">' . apg_e( apg_t( 'Delete the folder apg-restore yourself: it could not be deleted.' ) ) . '</p>' )
			. $apg_fk
			. '<p><a href="' . apg_e( $apg_home . '/' ) . '">' . apg_e( apg_t( 'Open the website' ) ) . '</a> · <a href="' . apg_e( $apg_home . '/wp-login.php' ) . '">' . apg_e( apg_t( 'Log in' ) ) . '</a></p>'
		);
	}
	throw new APG_Backup_Error( 'bad_state', 'The restore does not know where it was: start again.' );
} catch ( APG_Backup_Error $apg_error ) {
	apg_page( '<p class="error">' . apg_e( apg_t( 'The restore stopped:' ) . ' ' . $apg_error->getMessage() ) . '</p><form method="post">' . apg_hidden( array( 'key' => $apg_key, 'run' => is_array( $apg_state ) ? '1' : '' ) ) . '<p><button type="submit">' . apg_e( apg_t( 'Try again' ) ) . '</button></p></form>', 500 );
}
