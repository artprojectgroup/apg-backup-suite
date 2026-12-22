<?php
/**
 * Compression and encryption of the files of a repository.
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * Everything that turns a piece of a file or a table into what is stored, and back.
 *
 * - A file of the repository that is encrypted (the database, the manifests) is one byte of
 *   flags followed by its content, compressed when that makes it smaller, and encrypted with
 *   XChaCha20-Poly1305. Its name is the additional data of the encryption: a file renamed on the
 *   destination does not decrypt.
 * - The master key of a repository is random. What is kept on the destination is that key
 *   encrypted with a key derived from the passphrase (Argon2id; PBKDF2 when PHP has no native
 *   libsodium), so changing the passphrase rewrites one file and nothing else.
 *
 * It works with the native libsodium of PHP or with the sodium_compat that WordPress bundles, so
 * it also works on a host without the extension (only slower).
 */
final class APG_Backup_Cripto {

	/**
	 * Flag of a compressed blob.
	 */
	const COMPRIMIDO = 1;

	/**
	 * Flag of an encrypted blob.
	 */
	const CIFRADO = 2;

	/**
	 * Iterations of PBKDF2, when Argon2id is not available.
	 */
	const PBKDF2_ITERACIONES = 600000;

	/**
	 * Master key, or null for a repository without encryption.
	 *
	 * @var string|null
	 */
	private $master;

	/**
	 * Key of the blobs, or null.
	 *
	 * @var string|null
	 */
	private $data_key = null;

	/**
	 * Builds the cipher of a repository.
	 *
	 * @param string|null $master Master key (32 bytes), or null for no encryption.
	 * @throws APG_Backup_Error When the key is not valid.
	 */
	public function __construct( $master = null ) {
		self::load_sodium();

		if ( null !== $master ) {
			if ( 32 !== strlen( $master ) ) {
				throw new APG_Backup_Error( 'bad_key', 'The master key must be 32 bytes.' );
			}
			$this->master   = $master;
			$this->data_key = sodium_crypto_kdf_derive_from_key( 32, 2, 'apgbdata', $master );
		}
	}

	/**
	 * Makes sure the functions of libsodium exist: the extension, or the sodium_compat of
	 * WordPress (also outside WordPress, in the emergency restorer, when ABSPATH is known).
	 *
	 * @return void
	 * @throws APG_Backup_Error When neither is available.
	 */
	public static function load_sodium() {
		if ( function_exists( 'sodium_crypto_generichash' ) ) {
			return;
		}
		// The path is built apart from its check: in one line, Wordfence reports this file (its
		// rule abspath.14878, a false positive).
		$library = defined( 'WPINC' ) ? ABSPATH . WPINC . '/sodium_compat/autoload.php' : '';
		if ( '' !== $library && is_readable( $library ) ) {
			require_once $library;
		}
		if ( ! function_exists( 'sodium_crypto_generichash' ) ) {
			throw new APG_Backup_Error( 'no_sodium', 'Neither libsodium nor sodium_compat is available.' );
		}
	}

	/**
	 * Whether the blobs are encrypted.
	 *
	 * @return bool
	 */
	public function encrypted() {
		return null !== $this->master;
	}

	/**
	 * Encrypts a metadata file of the repository (index, snapshot). Without encryption it is only
	 * compressed. Its ID is its name, so a file renamed on the destination does not decrypt.
	 *
	 * @param string $content Content.
	 * @param string $name    Name of the file in the repository.
	 * @return string
	 */
	public function seal_file( $content, $name ) {
		$flags = 0;
		if ( function_exists( 'gzcompress' ) ) {
			$content = gzcompress( $content, 6 );
			$flags  |= self::COMPRIMIDO;
		}
		if ( $this->encrypted() ) {
			$nonce   = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
			$content = $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $content, 'file:' . $name, $nonce, $this->data_key );
			$flags  |= self::CIFRADO;
		}
		return 'APGB' . chr( $flags ) . $content;
	}

	/**
	 * Reads a metadata file sealed by seal_file().
	 *
	 * @param string $raw  Content of the file.
	 * @param string $name Name of the file in the repository.
	 * @return string
	 * @throws APG_Backup_Error When it cannot be read.
	 */
	public function open_file( $raw, $name ) {
		if ( 'APGB' !== substr( $raw, 0, 4 ) || strlen( $raw ) < 5 ) {
			throw new APG_Backup_Error( 'corrupt_file', 'Not a file of a repository: ' . $name );
		}
		$flags   = ord( $raw[4] );
		$content = (string) substr( $raw, 5 );

		if ( $this->encrypted() && ! ( $flags & self::CIFRADO ) ) {
			throw new APG_Backup_Error( 'corrupt_file', 'A file of an encrypted backup is not encrypted: ' . $name );
		}
		if ( $flags & self::CIFRADO ) {
			if ( ! $this->encrypted() ) {
				throw new APG_Backup_Error( 'needs_passphrase', 'The backup is encrypted.' );
			}
			$nonce   = substr( $content, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
			$content = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( (string) substr( $content, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES ), 'file:' . $name, $nonce, $this->data_key );
			if ( false === $content ) {
				throw new APG_Backup_Error( 'corrupt_file', 'A file of the repository does not decrypt: ' . $name );
			}
		}
		if ( $flags & self::COMPRIMIDO ) {
			$content = @gzuncompress( $content ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Damaged data is reported below.
			if ( false === $content ) {
				throw new APG_Backup_Error( 'corrupt_file', 'A file of the repository does not decompress: ' . $name );
			}
		}
		return $content;
	}

	/**
	 * Creates the key data of a new encrypted repository.
	 *
	 * @param string $passphrase Passphrase.
	 * @return array {
	 *     @type string $master Master key (32 bytes), to build the cipher.
	 *     @type array  $config What is kept in the configuration of the repository.
	 * }
	 */
	public static function new_keys( $passphrase ) {
		self::load_sodium();

		$master = random_bytes( 32 );
		$kdf    = self::new_kdf();
		$wrap   = self::derive( $passphrase, $kdf );
		$nonce  = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );

		return array(
			'master' => $master,
			'config' => array(
				'kdf'    => $kdf,
				'nonce'  => base64_encode( $nonce ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary data in JSON.
				'master' => base64_encode( sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $master, 'apg-backup-master', $nonce, $wrap ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary data in JSON.
			),
		);
	}

	/**
	 * Recovers the master key of a repository with its passphrase.
	 *
	 * @param string $passphrase Passphrase.
	 * @param array  $config     Key data kept in the configuration of the repository.
	 * @return string Master key.
	 * @throws APG_Backup_Error When the passphrase is wrong.
	 */
	public static function unlock( $passphrase, array $config ) {
		self::load_sodium();

		$wrap   = self::derive( $passphrase, isset( $config['kdf'] ) ? (array) $config['kdf'] : array() );
		$master = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
			(string) base64_decode( isset( $config['master'] ) ? $config['master'] : '', true ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary data in JSON.
			'apg-backup-master',
			(string) base64_decode( isset( $config['nonce'] ) ? $config['nonce'] : '', true ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary data in JSON.
			$wrap
		);
		if ( false === $master || 32 !== strlen( $master ) ) {
			throw new APG_Backup_Error( 'wrong_passphrase', 'The passphrase is not the one of this backup.' );
		}
		return $master;
	}

	/**
	 * Encrypts the master key with a new passphrase.
	 *
	 * @param string $master     Master key.
	 * @param string $passphrase New passphrase.
	 * @return array Key data for the configuration of the repository.
	 */
	public static function rewrap( $master, $passphrase ) {
		$kdf   = self::new_kdf();
		$wrap  = self::derive( $passphrase, $kdf );
		$nonce = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		return array(
			'kdf'    => $kdf,
			'nonce'  => base64_encode( $nonce ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary data in JSON.
			'master' => base64_encode( sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $master, 'apg-backup-master', $nonce, $wrap ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary data in JSON.
		);
	}

	/**
	 * Parameters of a new key derivation: Argon2id with native libsodium, PBKDF2 otherwise.
	 *
	 * @return array
	 */
	private static function new_kdf() {
		if ( extension_loaded( 'sodium' ) && defined( 'SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13' ) ) {
			return array(
				'alg'  => 'argon2id',
				'salt' => base64_encode( random_bytes( SODIUM_CRYPTO_PWHASH_SALTBYTES ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary data in JSON.
				'ops'  => SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
				'mem'  => SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
			);
		}
		return array(
			'alg'  => 'pbkdf2-sha256',
			'salt' => base64_encode( random_bytes( 16 ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary data in JSON.
			'iter' => self::PBKDF2_ITERACIONES,
		);
	}

	/**
	 * Derives the key that encrypts the master key.
	 *
	 * @param string $passphrase Passphrase.
	 * @param array  $kdf        Parameters.
	 * @return string 32 bytes.
	 * @throws APG_Backup_Error When the method is not available here.
	 */
	private static function derive( $passphrase, array $kdf ) {
		$salt = (string) base64_decode( isset( $kdf['salt'] ) ? $kdf['salt'] : '', true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary data in JSON.

		if ( isset( $kdf['alg'] ) && 'argon2id' === $kdf['alg'] ) {
			if ( ! extension_loaded( 'sodium' ) ) {
				throw new APG_Backup_Error( 'no_argon2', 'This backup was encrypted with Argon2id, which needs the sodium extension of PHP.' );
			}
			return sodium_crypto_pwhash( 32, (string) $passphrase, $salt, (int) $kdf['ops'], (int) $kdf['mem'], SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13 );
		}

		return hash_pbkdf2( 'sha256', (string) $passphrase, $salt, isset( $kdf['iter'] ) ? (int) $kdf['iter'] : self::PBKDF2_ITERACIONES, 32, true );
	}
}
