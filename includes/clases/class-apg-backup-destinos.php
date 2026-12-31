<?php
/**
 * Destinations configured, their secrets and the passphrase of the backups.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages for the log; the screens escape them when they show them.

/**
 * The destinations live in their own network option, apart from the settings: they hold
 * passwords and keys. Those secrets, and the passphrase of the backups, are kept encrypted with
 * the envelope of every plugin of APG (token-seguro.php: AES-256-GCM with a key derived from the
 * salts of wp-config.php), so a copy of the database alone does not give them away.
 *
 * If the salts change, the secrets cannot be read any more and the screens ask for them again;
 * the backups are not affected (they only need their passphrase, which the owner keeps).
 */
final class APG_Backup_Destinos {

	/**
	 * Option of the destinations.
	 */
	const OPTION = 'apg_backup_destinos';

	/**
	 * Option of the passphrase.
	 */
	const OPTION_FRASE = 'apg_backup_frase';

	/**
	 * Note of a passphrase taken away: it encrypts nothing new, and stays only to open the backups
	 * encrypted with it, until the last one is deleted.
	 */
	const RETIRADA = 'frase:retirada';

	/**
	 * Types of destination: type => array( class, label, secret fields ).
	 *
	 * @return array
	 */
	public static function types() {
		$types = array(
			'local' => array(
				'class'   => 'APG_Backup_Destino_Local',
				'label'   => __( 'Folder of this server', 'apg-backup-suite' ),
				'secrets' => array(),
			),
			'ftp'   => array(
				'class'   => 'APG_Backup_Destino_Ftp',
				'label'   => __( 'FTP / FTPS', 'apg-backup-suite' ),
				'secrets' => array( 'password' ),
			),
		);

		// Clouds connected through the relay of Art Project Group (OAuth).
		$types['gdrive']  = array(
			'class'   => 'APG_Backup_Destino_Gdrive',
			'label'   => __( 'Google Drive', 'apg-backup-suite' ),
			'secrets' => array( 'refresh_token' ),
			'oauth'   => 'google',
		);
		$types['dropbox'] = array(
			'class'   => 'APG_Backup_Destino_Dropbox',
			'label'   => __( 'Dropbox', 'apg-backup-suite' ),
			'secrets' => array( 'refresh_token' ),
			'oauth'   => 'dropbox',
		);

		// Object storage: one engine (S3 API) with the presets of each provider.
		foreach ( self::s3_providers() as $type => $provider ) {
			$types[ $type ] = array(
				'class'   => 'APG_Backup_Destino_S3',
				'label'   => $provider['label'],
				'secrets' => array( 'secret_key' ),
			);
		}

		return (array) apply_filters( 'apg_backup_tipos_destino', $types );
	}

	/**
	 * Providers of object storage with the API of S3, and their presets.
	 *
	 * @return array Type => array( label, endpoint, region, help ).
	 */
	public static function s3_providers() {
		return array(
			's3'           => array(
				'label'    => __( 'Amazon S3', 'apg-backup-suite' ),
				'endpoint' => 's3.{region}.amazonaws.com', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- The bucket of the user, where the backups go; nothing is loaded from it.
				'region'   => 'eu-west-1',
			),
		);
	}

	/**
	 * Every destination, secrets decrypted.
	 *
	 * @return array ID => array( id, type, label, enabled, config ).
	 */
	public static function all() {
		$saved = get_site_option( self::OPTION, array() );
		$out   = array();
		foreach ( is_array( $saved ) ? $saved : array() as $id => $dest ) {
			$types = self::types();
			if ( empty( $dest['type'] ) || ! isset( $types[ $dest['type'] ] ) ) {
				continue;
			}
			$dest['config'] = self::tidy_address( isset( $dest['config'] ) ? (array) $dest['config'] : array() );
			foreach ( $types[ $dest['type'] ]['secrets'] as $secret ) {
				if ( isset( $dest['config'][ $secret ] ) ) {
					$dest['config'][ $secret ] = self::decrypt( $dest['config'][ $secret ] );
				}
			}
			$out[ $id ] = $dest;
		}
		return $out;
	}

	/**
	 * Server and port as they are meant, whatever was pasted in the field of the server:
	 * "ftp://nas.example.com:2121/web", or a name with a colon left at its end, which made every
	 * connection fail as if the server did not answer (seen on a real site). Also applied when
	 * reading, so what was already saved works without typing it again.
	 *
	 * @param array $config Configuration of a destination.
	 * @return array
	 */
	public static function tidy_address( array $config ) {
		if ( empty( $config['host'] ) || ! is_string( $config['host'] ) ) {
			return $config;
		}
		$host = (string) preg_replace( '#^[a-z][a-z0-9+.\-]*://#i', '', trim( $config['host'] ) );
		$host = trim( (string) strtok( $host, '/' ) );
		$at   = strrpos( $host, '@' );
		if ( false !== $at ) {
			$host = substr( $host, $at + 1 );
		}
		// Only a name or an IPv4 address (with a dot): the colons of an IPv6 address are its own.
		if ( preg_match( '/^([^:]*\.[^:]*):+(\d{0,5})$/', $host, $m ) ) {
			$host = $m[1];
			$port = (int) $m[2];
			// The port of the field wins, unless it is the one it has by default.
			if ( $port > 0 && $port < 65536 && ( empty( $config['port'] ) || in_array( (int) $config['port'], array( 21, 22 ), true ) ) ) {
				$config['port'] = $port;
			}
		}
		if ( '' !== $host ) {
			$config['host'] = $host;
		}
		return $config;
	}

	/**
	 * One destination.
	 *
	 * @param string $id ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Repository of the destination a job is working on, only while it is the same repository
	 * the job started with: a destination whose folder, bucket or server was changed (or that
	 * was deleted) meanwhile stops the job instead of mixing two repositories.
	 *
	 * @param array $state State of the job (dest, repo).
	 * @return APG_Backup_Repositorio
	 * @throws APG_Backup_Error When it is gone or is another repository now.
	 */
	public static function of_job( array $state ) {
		$dest = self::get( (string) $state['dest'] );
		if ( ! $dest ) {
			throw new APG_Backup_Error( 'no_destination', 'A destination of this job was deleted while it ran.' );
		}
		// Every step of a job is a new request, and opening the repository read its configuration
		// from the destination each time: on a slow FTP server that took the whole step and the
		// backup never moved on. Within a job it is read once and kept here.
		//
		// Only for the address it was read from: when the folder or the server of the destination
		// was changed while the first backup ran, the job went on in the new one, with the ID kept
		// here. What had gone up stayed in the old folder, and every backup after it took it for
		// sent (seen on several real sites: always the same files missing).
		$cache   = 'config:' . $dest['id'];
		$address = md5( (string) wp_json_encode( array( $dest['type'], $dest['config'] ) ) );
		$raw     = null;
		if ( ! empty( $state['repo'] ) && (string) APG_Backup_State::get( 'address:' . $dest['id'], '' ) === $address ) {
			$kept = (string) APG_Backup_State::get( $cache, '' );
			$conf = '' === $kept ? null : json_decode( $kept, true );
			if ( is_array( $conf ) && isset( $conf['id'] ) && $conf['id'] === $state['repo'] ) {
				$raw = $kept;
			}
		}
		try {
			$repo = self::repository( $dest, false, $raw );
		} catch ( APG_Backup_Error $e ) {
			if ( null === $raw ) {
				if ( 'no_repository' === $e->codigo() && ! empty( $state['repo'] ) ) {
					throw new APG_Backup_Error( 'destination_changed', 'A destination of this job was changed while it ran.' );
				}
				throw $e;
			}
			// What was kept no longer opens it (a new passphrase): read from the destination.
			$repo = self::repository( $dest, false );
		}
		// As the job began, whatever was changed in the destination meanwhile.
		if ( isset( $state['crypt'] ) ) {
			$repo->write_as( $state['crypt'] );
		}
		if ( ! empty( $state['repo'] ) && $repo->id() !== $state['repo'] ) {
			throw new APG_Backup_Error( 'destination_changed', 'A destination of this job was changed while it ran.' );
		}
		if ( null === $raw || $raw !== $repo->config_json() ) {
			APG_Backup_State::set( $cache, $repo->config_json() );
			APG_Backup_State::set( 'address:' . $dest['id'], $address );
		}
		return $repo;
	}

	/**
	 * Parts a backup is made of; each destination receives the ones chosen for it.
	 */
	const PARTES = array( 'database', 'uploads', 'plugins', 'themes', 'rest' );

	/**
	 * Names of the parts, for the screens.
	 *
	 * @return array
	 */
	public static function part_labels() {
		return array(
			'database' => __( 'Database', 'apg-backup-suite' ),
			'uploads'  => __( 'Media (uploads)', 'apg-backup-suite' ),
			'plugins'  => __( 'Plugins', 'apg-backup-suite' ),
			'themes'   => __( 'Themes', 'apg-backup-suite' ),
			'rest'     => __( 'The rest (core, configuration, must-use plugins and other folders)', 'apg-backup-suite' ),
		);
	}

	/**
	 * Parts a destination receives (all, unless chosen).
	 *
	 * @param array $dest Destination.
	 * @return array
	 */
	public static function parts( array $dest ) {
		$parts = isset( $dest['parts'] ) && is_array( $dest['parts'] ) ? array_values( array_intersect( self::PARTES, $dest['parts'] ) ) : array();
		return $parts ? $parts : self::PARTES;
	}

	/**
	 * Hours between the backups of a destination with a schedule of its own (the database every
	 * hour to one, the whole website every week to another), or 0 when it receives the backups of
	 * the schedule of the plugin.
	 *
	 * @param array $dest Destination.
	 * @return int
	 */
	public static function every( array $dest ) {
		$hours = 0;
		return $hours;
	}

	/**
	 * Destinations switched on, in their order: what can be read (restores, the list of backups,
	 * the emergency restorer). New backups go to targets().
	 *
	 * @return array List of destinations.
	 */
	public static function enabled() {
		return array_values(
			array_filter(
				self::all(),
				function ( $dest ) {
					return ! empty( $dest['enabled'] );
				}
			)
		);
	}

	/**
	 * Types of destination of the free version.
	 */
	const TIPOS_GRATUITOS = array( 'local', 'ftp', 'gdrive', 'dropbox', 's3' );

	/**
	 * Destinations that receive the new backups, each with its parts.
	 *
	 * The free version backs up to one destination of its types, with every part: the first one
	 * switched on. The full version, to all of them; when it works as the free one, it does what the
	 * free one does, and the others are kept to restore from them (APG_Backup_Admin_Destinos says
	 * which one receives the backups).
	 *
	 * @return array List of destinations.
	 */
	public static function targets() {
		$on = self::enabled();
		foreach ( $on as $dest ) {
			if ( in_array( $dest['type'], self::TIPOS_GRATUITOS, true ) ) {
				unset( $dest['parts'] );
				return array( $dest );
			}
		}
		return array();
	}

	/**
	 * Parts that no destination receiving backups receives.
	 *
	 * @return array
	 */
	public static function parts_missing() {
		$got = array();
		foreach ( self::targets() as $dest ) {
			$got = array_merge( $got, self::parts( $dest ) );
		}
		return array_values( array_diff( self::PARTES, $got ) );
	}

	/**
	 * The first destination that receives backups (whether there is any).
	 *
	 * @return array|null
	 */
	public static function primary() {
		$targets = self::targets();
		return $targets ? $targets[0] : null;
	}

	/**
	 * Saves a destination (new when the ID is empty).
	 *
	 * @param array $dest array( id, type, label, enabled, config ).
	 * @return string ID.
	 */
	public static function save( array $dest ) {
		$saved = get_site_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$types = self::types();
		$id    = ! empty( $dest['id'] ) ? sanitize_key( $dest['id'] ) : 'd' . strtolower( wp_generate_password( 8, false, false ) );

		$config = self::tidy_address( isset( $dest['config'] ) && is_array( $dest['config'] ) ? $dest['config'] : array() );
		// The saved address is tidied too: correcting only how it was written keeps its password.
		if ( isset( $saved[ $id ]['config'] ) ) {
			$saved[ $id ]['config'] = self::tidy_address( (array) $saved[ $id ]['config'] );
		}
		// A saved secret is kept only for the same server and account: when the address, the user,
		// the bucket or the account change, it is never sent to the new one and must be typed again.
		$same = isset( $saved[ $id ] ) && $saved[ $id ]['type'] === $dest['type'];
		foreach ( array( 'host', 'port', 'user', 'url', 'endpoint', 'bucket', 'region', 'account', 'container' ) as $where ) {
			$old  = isset( $saved[ $id ]['config'][ $where ] ) ? (string) $saved[ $id ]['config'][ $where ] : '';
			$same = $same && ( ! isset( $config[ $where ] ) || (string) $config[ $where ] === $old );
		}
		foreach ( $types[ $dest['type'] ]['secrets'] as $secret ) {
			if ( isset( $config[ $secret ] ) && '' !== $config[ $secret ] ) {
				$config[ $secret ] = self::encrypt( $config[ $secret ] );
			} elseif ( $same && isset( $saved[ $id ]['config'][ $secret ] ) ) {
				// An empty secret field keeps the secret that was saved.
				$config[ $secret ] = $saved[ $id ]['config'][ $secret ];
			}
		}

		$saved[ $id ] = array(
			'id'      => $id,
			'type'    => $dest['type'],
			'label'   => isset( $dest['label'] ) ? sanitize_text_field( $dest['label'] ) : '',
			'enabled' => ! empty( $dest['enabled'] ),
			'parts'   => isset( $dest['parts'] ) ? array_values( array_intersect( self::PARTES, (array) $dest['parts'] ) ) : ( isset( $saved[ $id ]['parts'] ) ? $saved[ $id ]['parts'] : self::PARTES ),
			// Hours between the backups of its own schedule (0: the schedule of the backups).
			'every'   => isset( $dest['every'] ) ? absint( $dest['every'] ) : ( isset( $saved[ $id ]['every'] ) ? absint( $saved[ $id ]['every'] ) : 0 ),
			// Without encryption although there is a passphrase: chosen for this destination.
			'clear'   => isset( $dest['clear'] ) ? (bool) $dest['clear'] : ! empty( $saved[ $id ]['clear'] ),
			'config'  => $config,
		);
		update_site_option( self::OPTION, $saved );
		/** After a destination or the passphrase change. */
		do_action( 'apg_backup_destinos_cambiados' );
		return $id;
	}

	/**
	 * Deletes a destination (not the backups on it), with the notes this website kept of it. The
	 * notes and the backups kept forever stay: they belong to the backups, which are still there
	 * if the destination is added again.
	 *
	 * @param string $id ID.
	 * @return void
	 */
	public static function delete( $id ) {
		$saved = get_site_option( self::OPTION, array() );
		unset( $saved[ $id ] );
		update_site_option( self::OPTION, $saved );
		$repo = (string) APG_Backup_State::get( 'repo:' . $id, '' );
		APG_Backup_State::delete( 'repo:' . $id );
		APG_Backup_State::delete( 'cifrado:' . $id );
		APG_Backup_State::delete( 'mixto:' . $id );
		APG_Backup_State::delete( 'claro:' . $id ); // Noted by the versions before 0.1.4.
		$shared = false;
		foreach ( array_keys( $saved ) as $other ) {
			$shared = $shared || ( '' !== $repo && (string) APG_Backup_State::get( 'repo:' . $other, '' ) === $repo );
		}
		if ( '' !== $repo && ! $shared ) {
			foreach ( array( 'sweep', 'split', 'verified', 'snapshots', 'regenerated' ) as $what ) {
				APG_Backup_State::delete( $what . ':' . $repo ); // Its lists and its checks: worked out again if it comes back.
			}
		}
		self::forget_retired();
		do_action( 'apg_backup_destinos_cambiados' );
	}

	/**
	 * Builds the object of a destination.
	 *
	 * @param array $dest Destination, as all() returns it.
	 * @return APG_Backup_Destino
	 * @throws APG_Backup_Error When its type does not exist.
	 */
	public static function make( array $dest ) {
		$types = self::types();
		if ( empty( $types[ $dest['type'] ]['class'] ) || ! class_exists( $types[ $dest['type'] ]['class'] ) ) {
			throw new APG_Backup_Error( 'destination_type', 'Unknown type of destination: ' . $dest['type'] );
		}
		$class  = $types[ $dest['type'] ]['class'];
		$config = (array) $dest['config'];
		if ( 'received' === $dest['type'] ) {
			$config['sealed'] = true; // What another website sent: see APG_Backup_Destino_Local::SELLO.
		}
		return new $class( $config );
	}

	/**
	 * The passphrase that opens the backups ('' when there is none), also one taken away that some
	 * backups still need. Whether the new ones are encrypted: active_passphrase() and encrypts().
	 *
	 * @return string
	 */
	public static function passphrase() {
		$saved = get_site_option( self::OPTION_FRASE, '' );
		return '' === $saved ? '' : (string) self::decrypt( $saved );
	}

	/**
	 * Whether a passphrase is saved but cannot be read (the salts of wp-config.php changed): the
	 * backups are still encrypted with it, so it has to be written again as it was, not a new one.
	 *
	 * @return bool
	 */
	public static function passphrase_lost() {
		$saved = get_site_option( self::OPTION_FRASE, '' );
		return '' !== $saved && null === self::decrypt( $saved );
	}

	/**
	 * Whether a password or key of this destination cannot be read (the salts changed).
	 *
	 * @param array $dest Destination as saved.
	 * @return bool
	 */
	public static function dest_secrets_lost( array $dest ) {
		$types   = self::types();
		$secrets = isset( $dest['type'], $types[ $dest['type'] ] ) ? $types[ $dest['type'] ]['secrets'] : array();
		foreach ( $secrets as $secret ) {
			if ( ! empty( $dest['config'][ $secret ] ) && null === self::decrypt( $dest['config'][ $secret ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Saves the passphrase.
	 *
	 * @param string $passphrase Passphrase ('' for none).
	 * @return void
	 */
	public static function set_passphrase( $passphrase ) {
		update_site_option( self::OPTION_FRASE, '' === $passphrase ? '' : self::encrypt( $passphrase ) );
		APG_Backup_State::delete( self::RETIRADA );
		do_action( 'apg_backup_destinos_cambiados' );
	}

	/**
	 * The passphrase that encrypts the new backups ('' when there is none, or it was taken away).
	 *
	 * @return string
	 */
	public static function active_passphrase() {
		return self::retired() ? '' : self::passphrase();
	}

	/**
	 * Whether the passphrase was taken away, and is kept only for the backups that need it.
	 *
	 * @return bool
	 */
	public static function retired() {
		return '1' === (string) APG_Backup_State::get( self::RETIRADA, '' ) && '' !== get_site_option( self::OPTION_FRASE, '' );
	}

	/**
	 * Whether the new backups of a destination are encrypted. When Privacy requires it, no
	 * destination goes without it.
	 *
	 * @param array $dest Destination.
	 * @return bool
	 */
	public static function encrypts( array $dest ) {
		if ( isset( $dest['config']['passphrase'] ) && '' !== (string) $dest['config']['passphrase'] ) {
			return true; // A migration: its own passphrase, always.
		}
		if ( self::retired() || '' === get_site_option( self::OPTION_FRASE, '' ) ) {
			return false;
		}
		return empty( $dest['clear'] ) || APG_Backup_Settings::get( 'require_encryption' );
	}

	/**
	 * Makes a repository write as its destination says, before a backup.
	 *
	 * @param array                  $dest Destination.
	 * @param APG_Backup_Repositorio $repo Its repository.
	 * @return void
	 * @throws APG_Backup_Error When it cannot.
	 */
	public static function apply_mode( array $dest, APG_Backup_Repositorio $repo ) {
		$seals = self::encrypts( $dest );
		if ( $seals === $repo->seals() && ! $repo->mixed() ) {
			return;
		}
		// The note that everything there is encrypted goes first: if the request died after
		// changing the destination, this website would refuse its own backups. Of every destination
		// on that folder.
		foreach ( array_keys( self::all() ) as $id ) {
			if ( $id === $dest['id'] || (string) APG_Backup_State::get( 'repo:' . $id, '' ) === $repo->id() ) {
				APG_Backup_State::delete( 'cifrado:' . $id );
				APG_Backup_State::delete( 'config:' . $id ); // The jobs read its configuration again.
			}
		}
		$own = isset( $dest['config']['passphrase'] ) ? (string) $dest['config']['passphrase'] : '';
		if ( $repo->set_seals( $seals, '' !== $own ? $own : self::active_passphrase() ) ) {
			APG_Backup_State::set( 'mixto:' . $dest['id'], self::before( $repo ) );
			APG_Backup_Log::add( 'info', $seals ? 'From this backup on, the database goes encrypted to this destination' : 'From this backup on, the database goes without encryption to this destination', array( 'destination' => $dest['label'] ) );
			do_action( 'apg_backup_destinos_cambiados' );
		}
	}

	/**
	 * After the retention: once no backup of the other kind is left on a destination, it is of one
	 * kind again. Dropping a key cannot be undone, so every backup the destination has must be
	 * known here, with every table of the kind it writes now, and no other version left.
	 *
	 * @param array|null             $dest Destination.
	 * @param APG_Backup_Repositorio $repo Its repository.
	 * @param array                  $kept IDs of the backups on the destination.
	 * @return void
	 */
	public static function settle( $dest, APG_Backup_Repositorio $repo, array $kept ) {
		if ( ! $dest || ! $kept || ! $repo->mixed() || self::encrypts( $dest ) !== $repo->seals() ) {
			return;
		}
		$known = array();
		foreach ( APG_Backup_Copias::all( $repo->id() ) as $item ) {
			$known[ $item['id'] ] = isset( $item['db'] ) ? (array) $item['db'] : array( 'unknown' );
		}
		$want = $repo->seals() ? 'crypt' : 'clear';
		foreach ( $kept as $id ) {
			foreach ( isset( $known[ $id ] ) ? $known[ $id ] : array( 'unknown' ) as $mode ) {
				if ( 'unknown' === $mode ) {
					$mode = $repo->table_sealed( array() ) ? 'crypt' : 'clear';
					// Not on the list of this website: nothing is known of it.
					$mode = isset( $known[ $id ] ) ? $mode : '';
				}
				if ( $mode !== $want ) {
					return;
				}
			}
		}
		if ( APG_Backup_Catalogo::has_db( $repo->id(), ! $repo->seals() ) ) {
			return;
		}
		$repo->settle();
		foreach ( array_keys( self::all() ) as $id ) {
			if ( $id === $dest['id'] || (string) APG_Backup_State::get( 'repo:' . $id, '' ) === $repo->id() ) {
				APG_Backup_State::delete( 'mixto:' . $id );
				APG_Backup_State::delete( 'config:' . $id );
				$repo->seals() ? APG_Backup_State::set( 'cifrado:' . $id, '1' ) : APG_Backup_State::delete( 'cifrado:' . $id );
			}
		}
		self::forget_retired();
		do_action( 'apg_backup_destinos_cambiados' );
	}

	/**
	 * Puts the repository of a job in the last layout, and notes it for its next steps.
	 *
	 * @param array                  $state State of the job.
	 * @param APG_Backup_Repositorio $repo  Repository.
	 * @return void
	 */
	public static function raise( array $state, APG_Backup_Repositorio $repo ) {
		if ( $repo->raise() ) {
			APG_Backup_State::set( 'config:' . $state['dest'], $repo->config_json() );
		}
	}

	/**
	 * Whether a destination has, as far as this website knows, backups that need the passphrase.
	 *
	 * @param string $id ID of the destination.
	 * @return bool
	 */
	private static function has_key( $id ) {
		return '1' === (string) APG_Backup_State::get( 'cifrado:' . $id, '' ) || '' !== (string) APG_Backup_State::get( 'mixto:' . $id, '' );
	}

	/**
	 * How the backups of a repository made before each one noted it are: crypt or clear.
	 *
	 * @param APG_Backup_Repositorio $repo Repository.
	 * @return string
	 */
	private static function before( APG_Backup_Repositorio $repo ) {
		return $repo->table_sealed( array() ) ? 'crypt' : 'clear';
	}

	/**
	 * Deletes a passphrase taken away once no backup needs it.
	 *
	 * @return void
	 */
	private static function forget_retired() {
		if ( ! self::retired() ) {
			return;
		}
		foreach ( array_keys( self::all() ) as $id ) {
			if ( self::has_key( $id ) ) {
				return;
			}
		}
		self::set_passphrase( '' );
		APG_Backup_Log::add( 'info', 'No encrypted backup is left: the passphrase taken away was deleted' );
	}

	/**
	 * Schema 8: whether a destination is encrypted is chosen in it. The ones that went on in clear
	 * although there was a passphrase stay so, now as their choice.
	 *
	 * @return void
	 */
	public static function choose_clear() {
		$saved = (array) get_site_option( self::OPTION, array() );
		$has   = '' !== get_site_option( self::OPTION_FRASE, '' );
		foreach ( $saved as $id => $dest ) {
			if ( $has && is_array( $dest ) && ! isset( $dest['clear'] ) && '1' === (string) APG_Backup_State::get( 'claro:' . $id, '' ) ) {
				$saved[ $id ]['clear'] = true;
			}
			APG_Backup_State::delete( 'claro:' . $id );
		}
		update_site_option( self::OPTION, $saved );
	}


	/**
	 * Opens the repository of a destination, creating it on the first backup.
	 *
	 * @param array       $dest   Destination.
	 * @param bool        $create Whether to create it when it does not exist.
	 * @param string|null $raw    Its configuration kept by a job, or null to read it.
	 * @return APG_Backup_Repositorio
	 * @throws APG_Backup_Error When it cannot.
	 */
	public static function repository( array $dest, $create = true, $raw = null ) {
		$destino = self::make( $dest );
		// A destination of a migration has its own passphrase; the others, the one of the website.
		$passphrase = isset( $dest['config']['passphrase'] ) && '' !== (string) $dest['config']['passphrase'] ? (string) $dest['config']['passphrase'] : self::passphrase();

		// A new repository starts as the destination says: no key at all when it goes in clear.
		$first = self::encrypts( $dest ) ? $passphrase : '';

		// Whether the repository is encrypted is remembered here, outside the destination: a
		// configuration in clear put there later by somebody without the key is refused.
		$pin = 'cifrado:' . $dest['id'];
		if ( $create && ! APG_Backup_Repositorio::exists( $destino ) ) {
			if ( '' === $first && self::encrypts( $dest ) ) {
				// The passphrase saved cannot be read: never in clear because of that.
				throw new APG_Backup_Error( 'needs_passphrase', 'The passphrase saved cannot be read.' );
			}
			$repo = APG_Backup_Repositorio::create( $destino, '' === $first ? null : $first, array( 'url' => network_home_url() ) );
			APG_Backup_State::delete( $pin ); // What was known was of another folder.
		} else {
			$repo = APG_Backup_Repositorio::open( $destino, '' === $passphrase ? null : $passphrase, '1' === (string) APG_Backup_State::get( $pin, '' ), $raw );
		}
		$changed = false;
		if ( $repo->cripto()->encrypted() && ! $repo->mixed() && '1' !== (string) APG_Backup_State::get( $pin, '' ) ) {
			APG_Backup_State::set( $pin, '1' );
			$changed = true;
		}
		$mixed = $repo->mixed() ? self::before( $repo ) : '';
		$noted = (string) APG_Backup_State::get( 'mixto:' . $dest['id'], '' );
		if ( $noted !== $mixed ) {
			'' !== $mixed ? APG_Backup_State::set( 'mixto:' . $dest['id'], $mixed ) : APG_Backup_State::delete( 'mixto:' . $dest['id'] );
		}
		// The repository of each destination, known without asking the destination: the list of
		// backups puts together those of every destination from what is noted here.
		if ( (string) APG_Backup_State::get( 'repo:' . $dest['id'], '' ) !== $repo->id() ) {
			APG_Backup_State::set( 'repo:' . $dest['id'], $repo->id() );
			$changed = true;
		}
		// The emergency restorer keeps both too: its configuration is written again at once.
		if ( $changed ) {
			do_action( 'apg_backup_destinos_cambiados' );
		}
		return $repo;
	}

	/**
	 * Encrypts a secret for the database, with the envelope of every plugin of APG
	 * (includes/admin/token-seguro.php: AES-256-GCM, key derived from the salts).
	 *
	 * @param string $plain Secret.
	 * @return string The envelope, or '' when this server cannot encrypt: a secret is never kept
	 *                in clear.
	 */
	public static function encrypt( $plain ) {
		return apg_backup_token_cifra( (string) $plain );
	}

	/**
	 * Decrypts a secret of the database.
	 *
	 * @param string $stored Stored value.
	 * @return string|null The secret, or null when it cannot be read (the salts changed).
	 */
	public static function decrypt( $stored ) {
		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}
		$plain = apg_backup_token_descifra( $stored );
		return '' === $plain ? null : $plain;
	}

	/**
	 * Whether a secret saved cannot be read any more (the salts of wp-config.php changed): the
	 * screens then ask for the passwords, keys and passphrase again.
	 *
	 * @return bool
	 */
	public static function secrets_lost() {
		if ( self::passphrase_lost() ) {
			return true;
		}
		foreach ( (array) get_site_option( self::OPTION, array() ) as $dest ) {
			if ( is_array( $dest ) && self::dest_secrets_lost( $dest ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Ties the OAuth client of the engine to WordPress: sends the address of the website to the
	 * connection service, and keeps the refresh token the provider rotates.
	 *
	 * @return void
	 */
	public static function oauth_boot() {
		APG_Backup_OAuth::$extra = array( 'site' => network_home_url() );
		APG_Backup_OAuth::$on_rotate = array( __CLASS__, 'oauth_rotate' );
		APG_Backup_OAuth::$store     = array( __CLASS__, 'oauth_store' );
	}

	/**
	 * Store of the OAuth client shared between processes: access tokens and notes of rotation,
	 * in site transients and encrypted like the secrets of the destinations.
	 *
	 * @param string $action  get or set.
	 * @param string $key     Key (a hash).
	 * @param mixed  $value   Value, for set (null deletes it).
	 * @param int    $seconds Lifetime, for set.
	 * @return mixed|null
	 */
	public static function oauth_store( $action, $key, $value = null, $seconds = 0 ) {
		$name = 'apg_backup_oa_' . substr( sanitize_key( $key ), 0, 60 );
		if ( 'set' === $action ) {
			if ( null === $value ) {
				delete_site_transient( $name );
			} else {
				set_site_transient( $name, self::encrypt( wp_json_encode( $value ) ), max( 1, (int) $seconds ) );
			}
			return null;
		}
		$stored = get_site_transient( $name );
		$plain  = false === $stored ? null : self::decrypt( $stored );
		return null === $plain ? null : json_decode( $plain, true );
	}

	/**
	 * Keeps the new refresh token of an account in the destinations that use the old one.
	 *
	 * @param string $provider Provider.
	 * @param string $old      Old refresh token.
	 * @param string $new      New refresh token.
	 * @return void
	 */
	public static function oauth_rotate( $provider, $old, $new ) {
		$types = self::types();
		foreach ( self::all() as $dest ) {
			if ( isset( $types[ $dest['type'] ]['oauth'] ) && $provider === $types[ $dest['type'] ]['oauth'] && isset( $dest['config']['refresh_token'] ) && hash_equals( (string) $dest['config']['refresh_token'], (string) $old ) ) {
				$dest['config']['refresh_token'] = $new;
				self::save( $dest );
			}
		}
	}
}
