<?php
/**
 * Encryption of what is stored in the database: the secrets of the destinations (and, in the
 * full version, the update token).
 *
 * The key is the one of the website that every plugin of APG shares, in
 * wp-content/apg-claves/claves.php (includes/admin/clave-compartida.php): it does not travel inside
 * an SQL dump, so a dump left in a public folder gives only a useless blob, and changing the salts
 * of wp-config.php no longer loses the secrets, as it did on 19/12/2026. What was encrypted before
 * with the key of the salts (envelope apgenc1) is still read, and written again with the shared
 * key (envelope apgenc2|<id>|) by apg_backup_claves_migra(). When the file cannot be written
 * (wp-content read only), the salts are used as before: never a key kept only in memory.
 * Against someone who already has the files it does nothing, and it does not pretend to.
 *
 * The names and the key say "token" because the update token was the first thing encrypted
 * with them; they cannot change without losing every secret already saved.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prefix of the envelope encrypted with the key of the salts: still read, written only when
 * there is no shared key.
 */
define( 'APG_BACKUP_TOKEN_SOBRE', 'apgenc1|' );

/**
 * Prefix of the envelope encrypted with the shared key: apgenc2|<id of the key>|<base64>.
 */
define( 'APG_BACKUP_TOKEN_SOBRE2', 'apgenc2|' );

/**
 * Encryption key derived from the salts of the website (envelope apgenc1).
 *
 * @return string 32 raw bytes, or '' when there are no salts.
 */
function apg_backup_token_clave() {
	if ( ! function_exists( 'wp_salt' ) ) {
		return '';
	}

	$sal = (string) wp_salt( 'auth' );

	return '' === $sal ? '' : hash( 'sha256', $sal . '|apg_backup-token', true );
}

/**
 * Whether this server has AES-256-GCM.
 *
 * @return bool
 */
function apg_backup_token_gcm() {
	return function_exists( 'openssl_encrypt' )
		&& in_array( 'aes-256-gcm', array_map( 'strtolower', (array) openssl_get_cipher_methods() ), true );
}

/**
 * Whether this server can encrypt: with the shared key, or else with the salts. It writes
 * nothing: the file of the keys is made by the first value encrypted.
 *
 * @return bool
 */
function apg_backup_token_puede_cifrar() {
	if ( ! apg_backup_token_gcm() ) {
		return false;
	}

	return '' !== apg_backup_token_clave() || ! empty( apg_backup_clave_local( false ) ) || function_exists( 'random_bytes' );
}

/**
 * AES-256-GCM of a value: iv, tag and text, in base64.
 *
 * @param string $claro Plain value.
 * @param string $clave Raw key.
 * @return string Base64, or '' on failure.
 */
function apg_backup_token_envuelve( $claro, $clave ) {
	$iv      = random_bytes( 12 );
	$tag     = '';
	$cifrado = openssl_encrypt( (string) $claro, 'aes-256-gcm', $clave, OPENSSL_RAW_DATA, $iv, $tag );

	return false === $cifrado ? '' : base64_encode( $iv . $tag . $cifrado ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary envelope, not code obfuscation.
}

/**
 * Opens what apg_backup_token_envuelve() made.
 *
 * @param string $base64 Base64.
 * @param string $clave  Raw key.
 * @return string|null Plain value, or null when it does not open.
 */
function apg_backup_token_desenvuelve( $base64, $clave ) {
	if ( '' === (string) $clave ) {
		return null;
	}

	$crudo = base64_decode( (string) $base64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary envelope, not code obfuscation.

	if ( false === $crudo || strlen( $crudo ) <= 28 ) {
		return null;
	}

	$claro = openssl_decrypt( substr( $crudo, 28 ), 'aes-256-gcm', $clave, OPENSSL_RAW_DATA, substr( $crudo, 0, 12 ), substr( $crudo, 12, 16 ) );

	return is_string( $claro ) ? $claro : null;
}

/**
 * Encrypts a value to store it: with the shared key when it exists or can be saved now, and
 * only otherwise with the key of the salts.
 *
 * @param string $token Plain value.
 * @return string Encrypted envelope, or '' when the server cannot encrypt: nothing is ever
 *                stored in plain text.
 */
function apg_backup_token_cifra( $token ) {
	$token = (string) $token;

	if ( '' === $token || ! apg_backup_token_gcm() ) {
		return '';
	}

	$local = apg_backup_clave_local( true );
	if ( ! empty( $local ) ) {
		$base64 = apg_backup_token_envuelve( $token, $local['clave'] );

		return '' === $base64 ? '' : APG_BACKUP_TOKEN_SOBRE2 . $local['id'] . '|' . $base64;
	}

	$sal = apg_backup_token_clave();
	if ( '' === $sal ) {
		return '';
	}
	$base64 = apg_backup_token_envuelve( $token, $sal );

	return '' === $base64 ? '' : APG_BACKUP_TOKEN_SOBRE . $base64;
}

/**
 * Opens a stored value and says how: the three cases that used to be one '' are told apart.
 *
 * - vacio: nothing stored.
 * - claro: a value without envelope; it is not a value of this plugin, its value is ''.
 * - local: opened with the shared key.
 * - sales: opened with the key of the salts; it should be written again with the shared key.
 * - ilegible: there is an envelope and it does not open (the salts changed, or the file of the
 *   keys is missing). It is never overwritten: if the key comes back, the secret comes back.
 *
 * @param mixed $guardado Stored value.
 * @return array array( 'estado' => string, 'valor' => string ).
 */
function apg_backup_token_abre( $guardado ) {
	$guardado = is_string( $guardado ) ? $guardado : '';

	if ( '' === $guardado ) {
		return array(
			'estado' => 'vacio',
			'valor'  => '',
		);
	}

	$claro = null;
	if ( 0 === strpos( $guardado, APG_BACKUP_TOKEN_SOBRE2 ) ) {
		$resto = substr( $guardado, strlen( APG_BACKUP_TOKEN_SOBRE2 ) );
		$corte = strpos( $resto, '|' );
		if ( false !== $corte && apg_backup_token_gcm() ) {
			$claro = apg_backup_token_desenvuelve( substr( $resto, $corte + 1 ), apg_backup_clave_local_por_id( substr( $resto, 0, $corte ) ) );
		}
		$estado = 'local';
	} elseif ( 0 === strpos( $guardado, APG_BACKUP_TOKEN_SOBRE ) ) {
		if ( apg_backup_token_gcm() ) {
			$claro = apg_backup_token_desenvuelve( substr( $guardado, strlen( APG_BACKUP_TOKEN_SOBRE ) ), apg_backup_token_clave() );
		}
		$estado = 'sales';
	} else {
		return array(
			'estado' => 'claro',
			'valor'  => '',
		);
	}

	return null === $claro
		? array(
			'estado' => 'ilegible',
			'valor'  => '',
		)
		: array(
			'estado' => $estado,
			'valor'  => $claro,
		);
}

/**
 * Decrypts a stored value.
 *
 * On any problem it returns '' instead of guessing; apg_backup_token_abre() says which problem.
 *
 * @param mixed $guardado Stored value.
 * @return string Plain value, or ''.
 */
function apg_backup_token_descifra( $guardado ) {
	$abierto = apg_backup_token_abre( $guardado );

	return $abierto['valor'];
}

/**
 * Whether a stored value has an envelope that does not open.
 *
 * @param mixed $guardado Stored value.
 * @return bool
 */
function apg_backup_token_ilegible( $guardado ) {
	$abierto = apg_backup_token_abre( $guardado );

	return 'ilegible' === $abierto['estado'];
}

/**
 * Rewrites with the shared key what still opens only with the salts, in every option of the
 * plugin (destinations, passphrase, emergency key, sources of the conversions…), before the
 * next change of the salts leaves it unreadable. What does not open is left exactly as it is.
 *
 * It runs in the administration and once a day; it is done again only when the key changes.
 *
 * @return int How many values were written again.
 */
function apg_backup_claves_migra() {
	$local = apg_backup_clave_local( true );
	if ( empty( $local ) || ! apg_backup_token_gcm() ) {
		return 0;
	}
	if ( (string) get_site_option( 'apg_backup_claves_migradas', '' ) === $local['id'] ) {
		return 0;
	}

	global $wpdb;
	$like = $wpdb->esc_like( 'apg_backup_' ) . '%';
	if ( is_multisite() ) {
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key LIKE %s", get_current_network_id(), $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Only the names, once per key.
	} else {
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Only the names, once per key.
	}

	$total = 0;
	foreach ( (array) $names as $name ) {
		$valor = get_site_option( $name );
		$hecho = 0;
		$nuevo = apg_backup_claves_migra_valor( $valor, $hecho );
		if ( $hecho > 0 ) {
			update_site_option( $name, $nuevo );
			$total += $hecho;
		}
	}

	update_site_option( 'apg_backup_claves_migradas', $local['id'] );

	return $total;
}

/**
 * Rewrites one value, and the arrays inside it, when it opens only with the salts.
 *
 * @param mixed $valor Value.
 * @param int   $hecho How many were rewritten, added to.
 * @return mixed
 */
function apg_backup_claves_migra_valor( $valor, &$hecho ) {
	if ( is_array( $valor ) ) {
		foreach ( $valor as $k => $v ) {
			$valor[ $k ] = apg_backup_claves_migra_valor( $v, $hecho );
		}

		return $valor;
	}
	if ( ! is_string( $valor ) || 0 !== strpos( $valor, APG_BACKUP_TOKEN_SOBRE ) ) {
		return $valor;
	}
	$abierto = apg_backup_token_abre( $valor );
	if ( 'sales' !== $abierto['estado'] ) {
		return $valor;
	}
	$nuevo = apg_backup_token_cifra( $abierto['valor'] );
	// Written again only when it really went to the shared key and opens back.
	if ( 0 !== strpos( $nuevo, APG_BACKUP_TOKEN_SOBRE2 ) || apg_backup_token_descifra( $nuevo ) !== $abierto['valor'] ) {
		return $valor;
	}
	++$hecho;

	return $nuevo;
}
add_action( 'admin_init', 'apg_backup_claves_migra' );
add_action( 'apg_backup_limpia_registro', 'apg_backup_claves_migra' );
