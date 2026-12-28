<?php
/**
 * What a failure means and what to do about it.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads the errors and warnings of a job (the code of its failure, and the messages of PHP,
 * of the database and of the destinations in its activity) and says, in plain words, what
 * the likely cause is and what to do, with the screen where it is fixed. Only known causes:
 * when nothing matches, nothing is said, and the activity of the job is still there.
 */
final class APG_Backup_Diagnostico {

	/**
	 * Causes: codes of APG_Backup_Error and pieces of text of the messages that point to each.
	 * The first ones are the most precise: a failure to write to a destination because it is
	 * full is "full", not "it failed to write".
	 *
	 * @return array Key => array( codes, patterns, tab, part of the tab ).
	 */
	private static function rules() {
		return array(
			'memory'      => array( array(), array( 'allowed memory size', 'out of memory' ), 'performance', '' ),
			'cache'       => array( array(), array( 'object cache error', 'error establishing a redis connection' ), '', '' ),
			'time'        => array( array( 'work_lost' ), array( 'maximum execution time' ), 'performance', '' ),
			'disk'        => array( array( 'disk_full', 'disk_write', 'state_write', 'catalog_write', 'convert_space' ), array( 'no space left', 'disk quota exceeded' ), '', '' ),
			'full'        => array( array( 'destination_full' ), array( 'insufficient storage', 'quota exceeded', 'storage quota', 'insufficient_space' ), 'retention', '' ),
			'certificate' => array( array( 'ftps_certificate', 'host_key_unknown', 'host_key_changed' ), array( 'certificate verify failed', 'ssl certificate', 'self signed certificate', 'self-signed certificate' ), 'destinations', '' ),
			'login'       => array( array( 'destination_login', 'not_connected', 'relay_forbidden' ), array( 'login incorrect', 'authentication failed', 'invalid_grant', 'access denied for user' ), 'destinations', '' ),
			'unreachable' => array( array( 'destination_unreachable', 'destination_busy', 'relay_unreachable' ), array( 'connection timed out', 'operation timed out', 'connection refused', 'could not resolve host', 'getaddrinfo', 'no route to host' ), 'destinations', '' ),
			'passphrase'  => array( array( 'wrong_passphrase', 'needs_passphrase', 'no_encrypt', 'apg_backup_needs_encryption', 'convert_phrase', 'convert_phrase_bad' ), array(), 'destinations', 'encryption' ),
			'table'       => array( array( 'db_read', 'table_rows', 'corrupt_table' ), array( 'is marked as crashed', 'incorrect key file', "can't open file" ), 'content', 'database' ),
			'database'    => array( array(), array( 'mysql server has gone away', 'max_allowed_packet', 'lost connection to mysql' ), 'performance', '' ),
			'damaged'     => array( array( 'corrupt_snapshot', 'corrupt_file', 'object_missing', 'parts_missing', 'no_snapshot' ), array(), 'backups', '' ),
			'permissions' => array( array( 'bad_path', 'disk_read' ), array( 'permission denied', 'open_basedir', 'failed to open stream' ), '', '' ),
			'extension'   => array( array( 'no_sodium', 'no_curl', 'no_ftp', 'no_sftp', 'no_ftps', 'ftps_missing' ), array( 'call to undefined function' ), '', '' ),
			'destination' => array( array( 'no_destination' ), array(), 'destinations', '' ),
			'transfer'    => array( array( 'destination_write', 'destination_read', 'upload_incomplete' ), array(), 'destinations', '' ),
		);
	}

	/**
	 * Title and advice of each cause.
	 *
	 * @param string $key Cause.
	 * @return array array( title, advice ).
	 */
	private static function text( $key ) {
		switch ( $key ) {
			case 'memory':
				return array( __( 'PHP ran out of memory.', 'apg-backup-suite' ), __( 'Ask your hosting to raise memory_limit (256 MB is enough for most websites), or make the steps shorter in Server load.', 'apg-backup-suite' ) );
			case 'cache':
				return array( __( 'The object cache of the website (Redis) failed and ended the step.', 'apg-backup-suite' ), __( 'Its connection was lost in the middle of the backup. Ask your hosting to check the Redis server and its time limits; the activity says the exact error.', 'apg-backup-suite' ) );
			case 'time':
				return array( __( 'The server cut a step before it finished.', 'apg-backup-suite' ), __( 'Make the steps shorter in Server load (30 seconds) and keep the light steps on. The next backup goes on where this one stopped.', 'apg-backup-suite' ) );
			case 'disk':
				return array( __( 'The disk of the server is full.', 'apg-backup-suite' ), __( 'Free space on the hosting (old backups of other plugins, logs, caches) or ask for more: the plugin needs room for a few blocks of work at a time.', 'apg-backup-suite' ) );
			case 'full':
				return array( __( 'The destination is full.', 'apg-backup-suite' ), __( 'Free space on it, keep fewer backups in Retention, or give the destination a space limit.', 'apg-backup-suite' ) );
			case 'certificate':
				return array( __( 'The certificate or the key of the destination cannot be checked.', 'apg-backup-suite' ), __( 'If the destination has a certificate of its own (a NAS), tick "Accept a certificate that cannot be checked" in it. If its key changed and nobody changed it, check that server before going on.', 'apg-backup-suite' ) );
			case 'login':
				return array( __( 'The destination refused the user or the key.', 'apg-backup-suite' ), __( 'Enter the user and the password again, or connect the account again, in Destinations, and press Test.', 'apg-backup-suite' ) );
			case 'unreachable':
				return array( __( 'The destination does not answer.', 'apg-backup-suite' ), __( 'Check its address and port in Destinations and press Test. A NAS or a server of your own must let this server through its firewall, and some hostings block outgoing FTP.', 'apg-backup-suite' ) );
			case 'passphrase':
				return array( __( 'The passphrase is missing or is not right.', 'apg-backup-suite' ), __( 'Enter it in Destinations › Encryption: without the right one, the encrypted backups cannot be read.', 'apg-backup-suite' ) );
			case 'table':
				return array( __( 'A table of the database cannot be read.', 'apg-backup-suite' ), __( 'Turn on "Damaged tables" in What to back up › Database, so that it is repaired before the backup, or repair it in the phpMyAdmin of your hosting.', 'apg-backup-suite' ) );
			case 'database':
				return array( __( 'The database closed the connection.', 'apg-backup-suite' ), __( 'Its server cut a long query. Ask your hosting to raise max_allowed_packet and wait_timeout, or make the steps shorter in Server load.', 'apg-backup-suite' ) );
			case 'damaged':
				return array( __( 'A piece of a backup is missing or damaged on the destination.', 'apg-backup-suite' ), __( 'Something deleted or changed files on the destination. Make a new backup, which copies again what is missing; the restore test says whether the older ones can still be restored.', 'apg-backup-suite' ) );
			case 'permissions':
				return array( __( 'The server does not let PHP read or write a file.', 'apg-backup-suite' ), __( 'The folder named in the activity must be writable by the web server; check its permissions and the open_basedir limit of the hosting.', 'apg-backup-suite' ) );
			case 'extension':
				return array( __( 'The hosting lacks a function or an extension of PHP.', 'apg-backup-suite' ), __( 'Ask your hosting to turn it on (the activity says which one), or use another kind of destination.', 'apg-backup-suite' ) );
			case 'destination':
				return array( __( 'There is no destination turned on.', 'apg-backup-suite' ), __( 'Add one in Destinations, or turn on the one you have.', 'apg-backup-suite' ) );
			default:
				return array( __( 'Writing to or reading from the destination failed.', 'apg-backup-suite' ), __( 'It usually passes on its own, and the next backup tries again. If it keeps failing, press Test in Destinations; the activity says which file.', 'apg-backup-suite' ) );
		}
	}

	/**
	 * Likely causes of what went wrong in some runs.
	 *
	 * @param array  $runs IDs of the job and of its backup.
	 * @param string $code Code of the failure, if there is one.
	 * @return array List of array( title, advice, tab, part of the tab ), most precise first.
	 */
	public static function causes( array $runs, $code = '' ) {
		$codes = '' === (string) $code ? array() : array( (string) $code );
		$text  = '';
		foreach ( array_unique( array_filter( array_map( 'strval', $runs ) ) ) as $run ) {
			foreach ( APG_Backup_Log::rows(
				array(
					'run'   => $run,
					'level' => 'warning',
					'limit' => 200,
				)
			) as $row ) {
				$context = json_decode( (string) $row->context, true );
				if ( is_array( $context ) && ! empty( $context['code'] ) && is_string( $context['code'] ) ) {
					$codes[] = $context['code'];
				}
				$text .= ' ' . $row->message . ' ' . $row->context;
			}
		}
		return self::match( $codes, $text );
	}

	/**
	 * The causes that some codes and some text point to.
	 *
	 * @param array  $codes Codes of errors.
	 * @param string $text  Messages.
	 * @return array List of array( title, advice, tab, part of the tab ).
	 */
	public static function match( array $codes, $text ) {
		$text  = strtolower( (string) $text );
		$found = array();
		foreach ( self::rules() as $key => $rule ) {
			$hit = (bool) array_intersect( $rule[0], $codes );
			foreach ( $rule[1] as $pattern ) {
				$hit = $hit || false !== strpos( $text, $pattern );
			}
			// "It failed to write" says nothing new when a more precise cause of the destination is known.
			if ( $hit && 'transfer' === $key && array_intersect( array( 'full', 'certificate', 'login', 'unreachable' ), array_keys( $found ) ) ) {
				continue;
			}
			if ( $hit ) {
				list( $title, $advice ) = self::text( $key );
				$found[ $key ]          = array( $title, $advice, $rule[2], $rule[3] );
			}
		}
		return array_values( array_slice( $found, 0, 3 ) );
	}

	/**
	 * What to try when the test of a destination fails, from its error and its own settings.
	 *
	 * @param string $code Code of the error.
	 * @param array  $dest Destination, as APG_Backup_Destinos::get() returns it.
	 * @return string[]
	 */
	public static function tips( $code, array $dest ) {
		$type   = isset( $dest['type'] ) ? (string) $dest['type'] : '';
		$config = isset( $dest['config'] ) ? (array) $dest['config'] : array();
		$ftp    = 'ftp' === $type;
		$own    = in_array( $type, array( 'ftp', 'sftp' ), true );
		$tips   = array();
		switch ( $code ) {
			case 'destination_unreachable':
			case 'destination_busy':
				if ( $own ) {
					/* translators: 1: name or address of a server, 2: port */
					$tips[] = sprintf( __( 'Check the server (%1$s) and the port (%2$s).', 'apg-backup-suite' ), isset( $config['host'] ) ? $config['host'] : '', isset( $config['port'] ) ? $config['port'] : '' );
					$tips[] = __( 'On a NAS or a server of yours, open that port in the router and allow the IP address of this website in its firewall. Your hosting can tell you which address it goes out with.', 'apg-backup-suite' );
					$tips[] = __( 'If everything is right there, ask the hosting of this website whether it blocks outgoing connections to that port.', 'apg-backup-suite' );
				} else {
					$tips[] = __( 'Check the address of the service, and try again in a few minutes: it may be down for a moment.', 'apg-backup-suite' );
				}
				break;
			case 'destination_login':
				$types   = APG_Backup_Destinos::types();
				$secrets = isset( $types[ $type ]['secrets'] ) ? $types[ $type ]['secrets'] : array();
				if ( $secrets && ! array_filter( array_intersect_key( $config, array_flip( $secrets ) ), 'strlen' ) ) {
					// Kept only for the same server and user (APG_Backup_Destinos::save()).
					$tips[] = __( 'There is no password or key saved in this destination: it is forgotten when the server, the port or the user change. Edit it, type it and save.', 'apg-backup-suite' );
				} else {
					$tips[] = __( 'Edit the destination, type the user and the password or key again, and save.', 'apg-backup-suite' );
				}
				$tips[] = $own ? __( 'Check on the server that this user can connect this way (FTP or SFTP), can write in the folder and is not blocked after several failed attempts.', 'apg-backup-suite' ) : __( 'Check in the service that the key is still active and can read, write and delete there.', 'apg-backup-suite' );
				break;
			case 'ftps_missing':
				$tips[] = __( 'Turn on FTPS (explicit TLS) on the server. If it does not have it, untick "Encrypt the connection" in the destination: the password then travels in clear.', 'apg-backup-suite' );
				break;
			case 'ftps_certificate':
				$tips[] = __( 'Write the server with the name its certificate was issued for, not with its IP address.', 'apg-backup-suite' );
				$tips[] = __( 'If it is a NAS or a server of yours with a certificate of its own, tick "Accept a certificate that cannot be checked".', 'apg-backup-suite' );
				break;
			case 'host_key_changed':
			case 'host_key_unknown':
				$tips[] = __( 'If you changed or reinstalled the server, edit the destination, tick "Forget it" in the key of the server and save. If nobody did, check the server first.', 'apg-backup-suite' );
				break;
			case 'destination_write':
			case 'destination_read':
			case 'upload_incomplete':
				$tips[] = __( 'Check that the folder is right, that the user can read, write and delete in it, and that there is free space.', 'apg-backup-suite' );
				if ( $ftp ) {
					$tips[] = __( 'On a NAS or a server of yours, also open the ports of the passive mode of FTP in the router and the firewall, not only the main one.', 'apg-backup-suite' );
				}
				break;
			case 'not_connected':
				$tips[] = __( 'Edit the destination and connect the account again.', 'apg-backup-suite' );
				break;
			case 'destination_config':
				$tips[] = __( 'Edit the destination and fill in what is missing.', 'apg-backup-suite' );
				break;
			default:
				foreach ( self::match( array( (string) $code ), '' ) as $cause ) {
					$tips[] = $cause[1];
				}
		}
		return $tips;
	}
}
