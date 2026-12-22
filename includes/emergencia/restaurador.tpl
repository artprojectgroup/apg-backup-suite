<?php
/**
 * Emergency restore of APG Backup Suite.
 *
 * The plugin copies this file (as index.php: here it has another extension, so nothing of it runs
 * inside the plugin), its engine and its libraries to a folder of its own inside
 * wp-content, so it works when WordPress does not start, and even when the plugin itself was
 * deleted or broken. It asks for the emergency key (shown in the settings of the plugin), which
 * decrypts the destination and the passphrase kept beside it, lists the backups and restores the
 * plugins, themes, uploads, wp-content or database chosen.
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
		'Emergency restore'                                                          => 'Restauración de emergencia',
		'Emergency key'                                                              => 'Clave de emergencia',
		'Open'                                                                       => 'Abrir',
		'The key is not right.'                                                      => 'La clave no es correcta.',
		'Too many attempts. Wait a few minutes.'                                     => 'Demasiados intentos. Espera unos minutos.',
		'Choose a backup'                                                            => 'Elige una copia',
		'Next'                                                                       => 'Siguiente',
		'Destination'                                                                => 'Destino',
		'Each destination holds the parts shown. Restore from one, then come back for the next.' => 'Cada destino guarda las partes que se indican. Restaura desde uno y vuelve después para el siguiente.',
		'Database'                                                                   => 'Base de datos',
		'Media'                                                                      => 'Medios',
		'Plugins'                                                                    => 'Plugins',
		'Themes'                                                                     => 'Temas',
		'The rest'                                                                   => 'El resto',
		'What to restore'                                                            => 'Qué restaurar',
		'Every plugin'                                                               => 'Todos los plugins',
		'Every theme'                                                                => 'Todos los temas',
		'Uploads'                                                                    => 'Archivos subidos',
		'All of wp-content'                                                          => 'Todo wp-content',
		'The whole database'                                                         => 'Toda la base de datos',
		'Or one plugin:'                                                             => 'O un plugin:',
		'Restore'                                                                    => 'Restaurar',
		'Restoring… Do not close this page: it goes on by itself.'                   => 'Restaurando… No cierres esta página: sigue sola.',
		'Continue'                                                                   => 'Continuar',
		'Restored.'                                                                  => 'Restaurado.',
		'These restrictions between tables could not be put back:'                  => 'No se han podido volver a poner estas restricciones entre tablas:',
		'Open the website'                                                           => 'Abrir la web',
		'The restore stopped:'                                                       => 'La restauración se ha detenido:',
		'Try again'                                                                  => 'Intentarlo de nuevo',
		'The emergency restorer is not set up yet: open the settings of the plugin.' => 'El restaurador de emergencia aún no está preparado: abre los ajustes del plugin.',
		'Files, then the database. Only what differs from the backup is written.'    => 'Primero los archivos y después la base de datos. Solo se escribe lo que difiere de la copia.',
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
	echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title>' . apg_e( apg_t( 'Emergency restore' ) ) . '</title>';
	echo '<style>body{background:#f0f0f1;color:#3c434a;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;font-size:14px;line-height:1.5;margin:0;padding:48px 16px}main{background:#fff;border:1px solid #c3c4c7;margin:0 auto;max-width:640px;padding:24px 32px}h1{font-size:20px;font-weight:400;margin:0 0 16px}label{display:block;margin:4px 0}button{background:#2271b1;border:1px solid #2271b1;border-radius:3px;color:#fff;cursor:pointer;font-size:13px;line-height:2.15;padding:0 10px}input[type=password],select{width:100%;padding:4px}.error{border-left:4px solid #d63638;padding:4px 12px}.ok{border-left:4px solid #00a32a;padding:4px 12px}progress{width:100%}</style>';
	echo '</head><body><main><h1>' . apg_e( apg_t( 'Emergency restore' ) ) . '</h1>' . $body . '</main></body></html>';
	exit;
}

/**
 * Hidden fields that carry the key and the choices to the next request.
 *
 * @param array $fields Fields.
 * @return string
 */
function apg_hidden( array $fields ) {
	// The destination chosen travels with every form.
	if ( isset( $GLOBALS['apg_dest_i'] ) && ! isset( $fields['dest'] ) ) {
		$fields['dest'] = (string) $GLOBALS['apg_dest_i'];
	}
	$html = '';
	foreach ( $fields as $name => $value ) {
		foreach ( (array) $value as $v ) {
			$html .= '<input type="hidden" name="' . apg_e( $name ) . ( is_array( $value ) ? '[]' : '' ) . '" value="' . apg_e( $v ) . '">';
		}
	}
	return $html;
}

$apg_dir    = __DIR__ . '/';
$apg_config = is_file( $apg_dir . 'config.php' ) ? (string) file_get_contents( $apg_dir . 'config.php' ) : '';
if ( '' === $apg_config ) {
	apg_page( '<p class="error">' . apg_e( apg_t( 'The emergency restorer is not set up yet: open the settings of the plugin.' ) ) . '</p>', 503 );
}
$apg_config = json_decode( (string) substr( $apg_config, strpos( $apg_config, "\n" ) + 1 ), true );
$apg_es     = isset( $apg_config['locale'] ) && 0 === strpos( (string) $apg_config['locale'], 'es' );

// The real ABSPATH is only needed for sodium_compat; the engine works with this folder.
define( 'ABSPATH', $apg_dir );
if ( ! empty( $apg_config['wpinc'] ) && ! function_exists( 'sodium_crypto_secretbox_open' ) && is_file( $apg_config['wpinc'] . 'sodium_compat/autoload.php' ) ) {
	require_once $apg_config['wpinc'] . 'sodium_compat/autoload.php';
}
require $apg_dir . 'includes/motor/cargador.php';

// Attempts: five wrong keys in ten minutes from one visitor lock that visitor for ten minutes.
// The visitor is the address of the connection or, behind the proxy set in the Security tab of
// the plugin, the one that proxy reports (a header only counts when it comes from that proxy).
// Without that setting behind a CDN, every visitor shares the address of the CDN and so the lock.
// The key has 120 bits: guessing it from many addresses is not a way either.
$apg_ip            = APG_Backup_Red::client_ip(
	$_SERVER,
	isset( $apg_config['proxy'] ) ? (string) $apg_config['proxy'] : '',
	isset( $apg_config['trust'] ) ? preg_split( '/\R/', (string) $apg_config['trust'] ) : array()
);
$apg_ip            = substr( hash( 'sha256', $apg_ip . (string) $apg_config['salt'] ), 0, 16 );
$apg_attempts_file = $apg_dir . 'attempts.php';
$apg_attempts_lock = fopen( $apg_dir . 'attempts.lock', 'c' );
if ( $apg_attempts_lock ) {
	flock( $apg_attempts_lock, LOCK_EX );
}
$apg_all_attempts = is_file( $apg_attempts_file ) ? (array) json_decode( (string) substr( (string) file_get_contents( $apg_attempts_file ), 14 ), true ) : array();
foreach ( $apg_all_attempts as $apg_who => $apg_times ) {
	$apg_all_attempts[ $apg_who ] = array_values(
		array_filter(
			is_array( $apg_times ) ? $apg_times : array(),
			function ( $t ) {
				return $t > time() - 600;
			}
		)
	);
	if ( ! $apg_all_attempts[ $apg_who ] ) {
		unset( $apg_all_attempts[ $apg_who ] );
	}
}
$apg_attempts = isset( $apg_all_attempts[ $apg_ip ] ) ? $apg_all_attempts[ $apg_ip ] : array();
if ( $apg_attempts_lock ) {
	flock( $apg_attempts_lock, LOCK_UN );
}

$apg_key = isset( $_POST['key'] ) ? (string) $_POST['key'] : '';
if ( '' === $apg_key ) {
	apg_page( '<form method="post"><label>' . apg_e( apg_t( 'Emergency key' ) ) . '<input type="password" name="key" autocomplete="off" autofocus></label><p><button type="submit">' . apg_e( apg_t( 'Open' ) ) . '</button></p></form>' );
}
if ( count( $apg_attempts ) >= 5 ) {
	apg_page( '<p class="error">' . apg_e( apg_t( 'Too many attempts. Wait a few minutes.' ) ) . '</p>', 429 );
}

// Decrypt what the plugin left: destination, passphrase, roots.
$apg_secret = null;
$apg_raw    = base64_decode( (string) $apg_config['box'], true );
if ( false !== $apg_raw && function_exists( 'sodium_crypto_secretbox_open' ) ) {
	$apg_box_key = hash_pbkdf2( 'sha256', $apg_key, (string) base64_decode( (string) $apg_config['salt'] ), (int) $apg_config['iter'], 32, true );
	$apg_plain   = sodium_crypto_secretbox_open( substr( $apg_raw, 24 ), substr( $apg_raw, 0, 24 ), $apg_box_key );
	$apg_secret  = false === $apg_plain ? null : json_decode( $apg_plain, true );
}
if ( ! is_array( $apg_secret ) ) {
	if ( $apg_attempts_lock ) {
		flock( $apg_attempts_lock, LOCK_EX );
	}
	$apg_all_attempts            = is_file( $apg_attempts_file ) ? (array) json_decode( (string) substr( (string) file_get_contents( $apg_attempts_file ), 14 ), true ) : array();
	$apg_all_attempts[ $apg_ip ] = array_merge( isset( $apg_all_attempts[ $apg_ip ] ) && is_array( $apg_all_attempts[ $apg_ip ] ) ? $apg_all_attempts[ $apg_ip ] : array(), array( time() ) );
	file_put_contents( $apg_attempts_file, '<?php exit; ?>' . json_encode( $apg_all_attempts ) );
	if ( $apg_attempts_lock ) {
		flock( $apg_attempts_lock, LOCK_UN );
	}
	apg_page( '<p class="error">' . apg_e( apg_t( 'The key is not right.' ) ) . '</p><p><a href="">' . apg_e( apg_t( 'Try again' ) ) . '</a></p>', 403 );
}

try {
	// The class of the destination, as the plugin saved it: any class of the engine that is a
	// destination (folder, FTP, SFTP, S3, WebDAV, the clouds…).
	// 0. With several destinations, which one to restore from (each holds some parts).
	$apg_dests = ! empty( $apg_secret['destinations'] ) ? (array) $apg_secret['destinations'] : array( $apg_secret['destination'] + array( 'label' => '', 'encrypted' => ! empty( $apg_secret['encrypted'] ) ) );
	if ( count( $apg_dests ) > 1 && ! isset( $_POST['dest'] ) ) {
		$apg_names = array( 'database' => apg_t( 'Database' ), 'uploads' => apg_t( 'Media' ), 'plugins' => apg_t( 'Plugins' ), 'themes' => apg_t( 'Themes' ), 'rest' => apg_t( 'The rest' ) );
		$apg_opts  = '';
		foreach ( $apg_dests as $apg_n => $apg_d ) {
			$apg_parts = array();
			foreach ( isset( $apg_d['parts'] ) ? (array) $apg_d['parts'] : array() as $apg_p ) {
				$apg_parts[] = isset( $apg_names[ $apg_p ] ) ? $apg_names[ $apg_p ] : $apg_p;
			}
			$apg_opts .= '<option value="' . (int) $apg_n . '">' . apg_e( $apg_d['label'] . ( $apg_parts ? ' — ' . implode( ', ', $apg_parts ) : '' ) ) . '</option>';
		}
		apg_page( '<form method="post">' . apg_hidden( array( 'key' => $apg_key ) ) . '<label>' . apg_e( apg_t( 'Destination' ) ) . '<select name="dest">' . $apg_opts . '</select></label><p>' . apg_e( apg_t( 'Each destination holds the parts shown. Restore from one, then come back for the next.' ) ) . '</p><p><button type="submit">' . apg_e( apg_t( 'Next' ) ) . '</button></p></form>' );
	}
	$apg_dest_i = isset( $_POST['dest'] ) ? (int) $_POST['dest'] : 0;
	if ( ! isset( $apg_dests[ $apg_dest_i ] ) ) {
		$apg_dest_i = 0;
	}
	$apg_secret['destination'] = $apg_dests[ $apg_dest_i ];
	$apg_secret['encrypted']   = ! empty( $apg_dests[ $apg_dest_i ]['encrypted'] );

	$apg_dest_class = isset( $apg_secret['destination']['class'] ) ? (string) $apg_secret['destination']['class'] : '';
	if ( ! preg_match( '/^APG_Backup_Destino_[A-Za-z0-9_]+$/', $apg_dest_class ) || ! class_exists( $apg_dest_class ) || ! in_array( 'APG_Backup_Destino', class_implements( $apg_dest_class ), true ) ) {
		throw new APG_Backup_Error( 'destination_type', 'This destination cannot be used from the emergency restorer.' );
	}
	$apg_destino = new $apg_dest_class( (array) $apg_secret['destination']['config'] );
	$apg_repo    = APG_Backup_Repositorio::open( $apg_destino, '' === $apg_secret['passphrase'] ? null : $apg_secret['passphrase'], ! empty( $apg_secret['encrypted'] ) );
	// The repository this website knows for that destination, and no other.
	if ( ! empty( $apg_dests[ $apg_dest_i ]['repo'] ) && $apg_repo->id() !== $apg_dests[ $apg_dest_i ]['repo'] ) {
		throw new APG_Backup_Error( 'destination_changed', 'The destination holds other backups than the ones of this website.' );
	}

	$apg_snapshot = isset( $_POST['snapshot'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $_POST['snapshot'] ) : '';
	$apg_what     = isset( $_POST['what'] ) ? array_map( 'strval', (array) $_POST['what'] ) : array();
	$apg_plugin   = isset( $_POST['plugin'] ) ? preg_replace( '/[^A-Za-z0-9._-]/', '', (string) $_POST['plugin'] ) : '';
	if ( '' !== $apg_plugin ) {
		$apg_what[] = 'plugin:' . $apg_plugin;
	}
	$apg_what = array_values( array_intersect( array_unique( $apg_what ), array_merge( array( 'plugins', 'themes', 'uploads', 'content', 'database' ), '' !== $apg_plugin ? array( 'plugin:' . $apg_plugin ) : array() ) ) );

	// 1. Choose a backup.
	if ( '' === $apg_snapshot ) {
		$apg_options = '';
		foreach ( array_reverse( $apg_repo->snapshots() ) as $apg_id ) {
			$apg_date     = DateTime::createFromFormat( 'Ymd-His', substr( $apg_id, 0, 15 ), new DateTimeZone( 'UTC' ) );
			$apg_options .= '<option value="' . apg_e( $apg_id ) . '">' . apg_e( $apg_date ? $apg_date->format( 'Y-m-d H:i' ) . ' UTC' : $apg_id ) . '</option>';
		}
		apg_page( '<form method="post">' . apg_hidden( array( 'key' => $apg_key ) ) . '<label>' . apg_e( apg_t( 'Choose a backup' ) ) . '<select name="snapshot">' . $apg_options . '</select></label><p><button type="submit">' . apg_e( apg_t( 'Next' ) ) . '</button></p></form>' );
	}

	// 2. Choose what to restore.
	if ( ! $apg_what ) {
		$apg_manifest = json_decode( $apg_repo->read_snapshot( $apg_snapshot ), true );
		$apg_plugins  = array();
		foreach ( (array) $apg_manifest['files'] as $apg_file ) {
			if ( preg_match( '#^content/plugins/([^/]+)/#', $apg_file[0], $apg_m ) ) {
				$apg_plugins[ $apg_m[1] ] = true;
			}
		}
		ksort( $apg_plugins );
		$apg_list = '<option value="">—</option>';
		foreach ( array_keys( $apg_plugins ) as $apg_p ) {
			$apg_list .= '<option value="' . apg_e( $apg_p ) . '">' . apg_e( $apg_p ) . '</option>';
		}
		$apg_boxes = '';
		foreach ( array(
			'plugins'  => 'Every plugin',
			'themes'   => 'Every theme',
			'uploads'  => 'Uploads',
			'content'  => 'All of wp-content',
			'database' => 'The whole database',
		) as $apg_v => $apg_l ) {
			$apg_boxes .= '<label><input type="checkbox" name="what[]" value="' . apg_e( $apg_v ) . '"> ' . apg_e( apg_t( $apg_l ) ) . '</label>';
		}
		apg_page( '<form method="post">' . apg_hidden( array( 'key' => $apg_key, 'snapshot' => $apg_snapshot ) ) . '<h2>' . apg_e( apg_t( 'What to restore' ) ) . '</h2>' . $apg_boxes . '<label>' . apg_e( apg_t( 'Or one plugin:' ) ) . '<select name="plugin">' . $apg_list . '</select></label><p>' . apg_e( apg_t( 'Files, then the database. Only what differs from the backup is written.' ) ) . '</p><p><button type="submit" name="go" value="1">' . apg_e( apg_t( 'Restore' ) ) . '</button></p></form>' );
	}

	// 3. Restore, step by step.
	$apg_db = null;
	if ( in_array( 'database', $apg_what, true ) ) {
		// wp-config.php read with this folder as ABSPATH: its last line loads the empty
		// wp-settings.php of this folder, not WordPress.
		if ( ! defined( 'DB_NAME' ) && is_file( (string) $apg_secret['wp_config'] ) ) {
			try {
				include $apg_secret['wp_config'];
			} catch ( Throwable $apg_e ) {
				unset( $apg_e );
			}
		}
		if ( defined( 'DB_NAME' ) ) {
			$apg_host = (string) DB_HOST;
			$apg_port = null;
			$apg_sock = null;
			if ( 1 === substr_count( $apg_host, ':' ) ) {
				list( $apg_host, $apg_rest ) = explode( ':', $apg_host );
				if ( ctype_digit( $apg_rest ) ) {
					$apg_port = (int) $apg_rest;
				} else {
					$apg_sock = $apg_rest;
				}
			}
			mysqli_report( MYSQLI_REPORT_OFF );
			$apg_db = mysqli_init();
			if ( ! @mysqli_real_connect( $apg_db, $apg_host, DB_USER, DB_PASSWORD, DB_NAME, $apg_port, $apg_sock ) ) {
				$apg_db = null;
			} else {
				mysqli_set_charset( $apg_db, 'utf8mb4' );
			}
		}
	}

	// One restore at a time: a second tab or a repeated request waits for the step that runs.
	$apg_run_lock = fopen( $apg_dir . 'restore.lock', 'c' );
	if ( ! $apg_run_lock || ! flock( $apg_run_lock, LOCK_EX | LOCK_NB ) ) {
		apg_page(
			'<p>' . apg_e( apg_t( 'Restoring… Do not close this page: it goes on by itself.' ) ) . '</p>'
			. '<form method="post" id="apg-step">' . apg_hidden( array( 'key' => $apg_key, 'snapshot' => $apg_snapshot, 'what' => $apg_what ) ) . '<p><button type="submit">' . apg_e( apg_t( 'Continue' ) ) . '</button></p></form>'
			. '<script>setTimeout(function(){document.getElementById("apg-step").submit();},3000);</script>'
		);
	}

	$apg_state_file = $apg_dir . 'state.php';
	$apg_state      = is_file( $apg_state_file ) ? json_decode( (string) substr( (string) file_get_contents( $apg_state_file ), 14 ), true ) : null;
	$apg_restorer   = new APG_Backup_Restaurador( $apg_repo, (array) $apg_secret['roots'], $apg_db, (string) $apg_secret['work'] );
	if ( ! empty( $_POST['go'] ) || ! is_array( $apg_state ) || $apg_state['snapshot'] !== $apg_snapshot || ! isset( $apg_state['dest_i'] ) || (int) $apg_state['dest_i'] !== $apg_dest_i ) {
		$apg_state           = $apg_restorer->start( $apg_snapshot, $apg_what );
		$apg_state['dest_i'] = $apg_dest_i;
	}
	if ( function_exists( 'set_time_limit' ) ) { // Disabled by some hosts: then it does not exist.
		@set_time_limit( 0 );
	}
	$apg_restorer->run( $apg_state, microtime( true ) + 15 );
	// Written aside and renamed: a request that dies while writing never leaves half a state.
	file_put_contents( $apg_state_file . '.tmp', '<?php exit; ?>' . json_encode( $apg_state ) );
	rename( $apg_state_file . '.tmp', $apg_state_file );

	if ( ! $apg_state['done'] ) {
		$apg_total = max( 1, $apg_state['files'] + $apg_state['tables'] );
		apg_page(
			'<p>' . apg_e( apg_t( 'Restoring… Do not close this page: it goes on by itself.' ) ) . '</p>'
			. '<progress max="' . (int) $apg_total . '" value="' . (int) ( $apg_state['i'] + $apg_state['j'] ) . '"></progress>'
			. '<form method="post" id="apg-step">' . apg_hidden( array( 'key' => $apg_key, 'snapshot' => $apg_snapshot, 'what' => $apg_what ) ) . '<p><button type="submit">' . apg_e( apg_t( 'Continue' ) ) . '</button></p></form>'
			. '<script>setTimeout(function(){document.getElementById("apg-step").submit();},300);</script>'
		);
	}
	@unlink( $apg_state_file );
	$apg_fk = empty( $apg_state['fk_failed'] ) ? '' : '<p class="error">' . apg_e( apg_t( 'These restrictions between tables could not be put back:' ) ) . '</p><ul><li>' . implode( '</li><li>', array_map( 'apg_e', (array) $apg_state['fk_failed'] ) ) . '</li></ul>';
	apg_page( '<p class="ok">' . apg_e( apg_t( 'Restored.' ) ) . '</p>' . $apg_fk . '<p><a href="' . apg_e( $apg_secret['home'] ) . '">' . apg_e( apg_t( 'Open the website' ) ) . '</a></p>' );

} catch ( APG_Backup_Error $apg_error ) {
	apg_page( '<p class="error">' . apg_e( apg_t( 'The restore stopped:' ) . ' ' . $apg_error->getMessage() ) . '</p><form method="post">' . apg_hidden( array( 'key' => $apg_key ) ) . '<p><button type="submit">' . apg_e( apg_t( 'Try again' ) ) . '</button></p></form>', 500 );
}
