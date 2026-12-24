<?php
/**
 * Screen of the destinations and the passphrase.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lists the destinations, edits one, tests it, and sets the passphrase of the backups.
 */
final class APG_Backup_Admin_Destinos {

	/**
	 * Fields of each type: key => array( label, kind, help ).
	 *
	 * @return array
	 */
	public static function fields() {
		$s3     = array(
			'endpoint'   => array( __( 'Address', 'apg-backup-suite' ), 'text', __( 'Endpoint of the service. {region} is replaced by the region.', 'apg-backup-suite' ) ),
			'region'     => array( __( 'Region', 'apg-backup-suite' ), 'text', '' ),
			'bucket'     => array( __( 'Bucket', 'apg-backup-suite' ), 'text', __( 'It must exist. Use a bucket, or a folder, of its own for each website.', 'apg-backup-suite' ) ),
			'access_key' => array( __( 'Access key', 'apg-backup-suite' ), 'text', '' ),
			'secret_key' => array( __( 'Secret key', 'apg-backup-suite' ), 'password', __( 'Keys limited to this bucket are enough: list, read, write and delete objects.', 'apg-backup-suite' ) ),
			'path'       => array( __( 'Folder', 'apg-backup-suite' ), 'text', __( 'Folder inside the bucket.', 'apg-backup-suite' ) ),
			'class'      => array( __( 'Storage class', 'apg-backup-suite' ), 'text', __( 'Optional, Amazon S3 only: STANDARD_IA, INTELLIGENT_TIERING or GLACIER_IR (Glacier Instant Retrieval) cost less for backups. GLACIER and DEEP_ARCHIVE cannot be read without waiting hours, so they do not work for restores.', 'apg-backup-suite' ) ),
			'path_style' => array( __( 'Bucket in the path', 'apg-backup-suite' ), 'checkbox', __( 'For MinIO and most NAS.', 'apg-backup-suite' ) ),
			'insecure'   => array( __( 'Without HTTPS', 'apg-backup-suite' ), 'checkbox', __( 'Only for a NAS in the same network as the server.', 'apg-backup-suite' ) ),
		);
		$folder = __( 'Folder on the server where the backups go. One folder per website: two websites never share one.', 'apg-backup-suite' );
		$fields = array(
			'local' => array(
				'path' => array( __( 'Folder', 'apg-backup-suite' ), 'text', __( 'Absolute path on this server. Only useful as a second copy or with a mounted NAS: if the server is lost, so is this copy.', 'apg-backup-suite' ) ),
			),
			'ftp'   => array(
				'host'          => array( __( 'Server', 'apg-backup-suite' ), 'text', __( 'Name or IP address. For a NAS at home: its public address or its DDNS name (myQNAPcloud, Synology DDNS).', 'apg-backup-suite' ) ),
				'port'          => array( __( 'Port', 'apg-backup-suite' ), 'number', '' ),
				'user'          => array( __( 'User', 'apg-backup-suite' ), 'text', '' ),
				'password'      => array( __( 'Password', 'apg-backup-suite' ), 'password', '' ),
				'path'          => array( __( 'Folder', 'apg-backup-suite' ), 'text', $folder ),
				'tls'           => array( __( 'Encrypt the connection (FTPS, explicit TLS)', 'apg-backup-suite' ), 'checkbox', __( 'Recommended. The certificate of the server is checked before anything is sent.', 'apg-backup-suite' ) ),
				'tls_unchecked' => array( __( 'Accept a certificate that cannot be checked', 'apg-backup-suite' ), 'checkbox', __( 'Only for a server of yours with a certificate of its own (self-signed), such as many NAS: the connection is encrypted, but nothing proves that it reaches your server. SFTP is safer.', 'apg-backup-suite' ) ),
				'passive'       => array( __( 'Passive mode', 'apg-backup-suite' ), 'checkbox', '' ),
			),
		);
		foreach ( array_keys( APG_Backup_Destinos::s3_providers() ) as $type ) {
			$fields[ $type ] = $s3;
		}
		$cloud             = array(
			'path' => array( __( 'Folder', 'apg-backup-suite' ), 'text', __( 'Folder for the backups of this website. The app only sees its own folder, never the rest of your files.', 'apg-backup-suite' ) ),
		);
		$fields['gdrive']  = $cloud;
		$fields['dropbox'] = $cloud;
		return $fields;
	}

	/**
	 * Defaults of each type.
	 *
	 * @param string $type Type.
	 * @return array
	 */
	public static function defaults( $type ) {
		$d = array(
			'local' => array( 'path' => trailingslashit( dirname( ABSPATH ) ) . 'apg-backups' ),
			'ftp'   => array(
				'port'    => 21,
				'tls'     => true,
				'passive' => true,
				'path'    => 'apg-backups/' . wp_parse_url( network_home_url(), PHP_URL_HOST ),
			),
		);
		if ( in_array( $type, array( 'gdrive', 'dropbox', 'onedrive', 'box', 'azure', 'swift' ), true ) ) {
			return array( 'path' => ( in_array( $type, array( 'gdrive', 'box' ), true ) ? 'APG Backup Suite/' : '' ) . wp_parse_url( network_home_url(), PHP_URL_HOST ) ) + ( 'swift' === $type ? array( 'domain' => 'Default' ) : array() );
		}
		$providers = APG_Backup_Destinos::s3_providers();
		if ( isset( $providers[ $type ] ) ) {
			return array(
				'endpoint' => $providers[ $type ]['endpoint'],
				'region'   => $providers[ $type ]['region'],
				'path'     => 'apg-backups/' . wp_parse_url( network_home_url(), PHP_URL_HOST ),
			);
		}
		return isset( $d[ $type ] ) ? $d[ $type ] : array();
	}

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( 'admin_post_apg_backup_save_destination', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_apg_backup_delete_destination', array( __CLASS__, 'delete' ) );
		add_action( 'wp_ajax_apg_backup_test_destination', array( __CLASS__, 'ajax_test' ) );
		add_action( 'admin_post_apg_backup_oauth_return', array( __CLASS__, 'oauth_return' ) );
	}

	/**
	 * Renders the screen.
	 *
	 * @return void
	 */
	public static function render_tab() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Navigation of the screen.
		$edit = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : '';
		$new  = isset( $_GET['new'] ) ? sanitize_key( wp_unslash( $_GET['new'] ) ) : '';
		// phpcs:enable
		$types = APG_Backup_Destinos::types();

		if ( $edit || ( $new && isset( $types[ $new ] ) ) ) {
			self::form(
				$edit ? APG_Backup_Destinos::get( $edit ) : array(
					'id'      => '',
					'type'    => $new,
					'label'   => $types[ $new ]['label'],
					'enabled' => true,
					'config'  => self::defaults( $new ),
				)
			);
			return;
		}

		$all = APG_Backup_Destinos::all();
		echo '<h2>' . esc_html__( 'Destinations', 'apg-backup-suite' ) . '</h2>';
		// The destinations, and the encryption apart (the sub-menu, as in the other tabs).
		$parts = array( 'list' => __( 'Destinations', 'apg-backup-suite' ) );
		$part = APG_Backup_Admin_Ajustes::subnav( 'destinations', $parts );
		$intro = __( 'The backups go to the destination switched on: a folder of this server, FTP, Google Drive, Dropbox or Amazon S3. It receives the whole website: files and database.', 'apg-backup-suite' );
		echo '<p>' . esc_html( $intro ) . '</p>';
		$missing = APG_Backup_Destinos::targets() ? APG_Backup_Destinos::parts_missing() : array();
		if ( $missing ) {
			$names = array_intersect_key( APG_Backup_Destinos::part_labels(), array_flip( $missing ) );
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( /* translators: %s: parts of a backup */ __( 'No destination switched on receives: %s. Those parts are not backed up.', 'apg-backup-suite' ), implode( ', ', $names ) ) ) . '</p></div>';
		}
		// A folder of this server inside the website answers to the web: its backups could be
		// downloaded by anyone who guesses the address.
		// With WordPress in a subfolder, the default folder (next to WordPress) is still under the
		// document root of the server: that counts too.
		$webs = array( trailingslashit( wp_normalize_path( ABSPATH ) ) );
		$doc  = isset( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ? realpath( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : false; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A path of the server, only compared.
		if ( $doc ) {
			$webs[] = trailingslashit( wp_normalize_path( $doc ) );
		}
		foreach ( $all as $dest ) {
			$path = 'local' === $dest['type'] && isset( $dest['config']['path'] ) ? trailingslashit( wp_normalize_path( (string) $dest['config']['path'] ) ) : '';
			$real = '' !== $path ? realpath( $path ) : false;
			if ( $real ) {
				$path = trailingslashit( wp_normalize_path( $real ) );
			}
			$inside = false;
			foreach ( $webs as $web ) {
				$inside = $inside || ( '' !== $path && 0 === strpos( $path, $web ) );
			}
			if ( $inside ) {
				/* translators: %s: name of the destination */
				echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'The folder of "%s" is inside the website, where the web server may hand its backups to anyone who guesses the address. Move it out of the folder of WordPress.', 'apg-backup-suite' ), $dest['label'] ) ) . '</p></div>';
			}
		}
		$full = false;
		// The cells wrap when there is no room; the table only scrolls sideways on narrow screens.
		echo '<div class="apg-backup-table-scroll apg-backup-destinations-box"><table class="widefat striped apg-backup-destinations"><caption class="screen-reader-text">' . esc_html__( 'Destinations', 'apg-backup-suite' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Name', 'apg-backup-suite' ) . '</th><th scope="col">' . esc_html__( 'Type', 'apg-backup-suite' ) . '</th><th scope="col">' . esc_html__( 'Where', 'apg-backup-suite' ) . '</th><th scope="col">' . esc_html__( 'Receives', 'apg-backup-suite' ) . '</th>' . ( $full ? '<th scope="col">' . esc_html__( 'Encryption', 'apg-backup-suite' ) . '</th>' : '' ) . '<th scope="col">' . esc_html__( 'Status', 'apg-backup-suite' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'apg-backup-suite' ) . '</span></th></tr></thead><tbody>';
		if ( ! $all ) {
			echo '<tr><td colspan="' . esc_attr( $full ? '7' : '6' ) . '">' . esc_html__( 'No destination yet.', 'apg-backup-suite' ) . '</td></tr>';
		}
		$short = array(
			'database' => __( 'Database', 'apg-backup-suite' ),
			'uploads'  => __( 'Media', 'apg-backup-suite' ),
			'plugins'  => __( 'Plugins', 'apg-backup-suite' ),
			'themes'   => __( 'Themes', 'apg-backup-suite' ),
			'rest'     => __( 'The rest', 'apg-backup-suite' ),
		);
		foreach ( $all as $dest ) {
			$where = isset( $dest['config']['host'] ) ? $dest['config']['host'] . ':' . $dest['config']['port'] . '/' . ltrim( (string) $dest['config']['path'], '/' ) : ( isset( $dest['config']['path'] ) ? $dest['config']['path'] : '' );
			echo '<tr><td><strong>' . esc_html( $dest['label'] ) . '</strong></td><td data-label="' . esc_attr__( 'Type', 'apg-backup-suite' ) . '">' . esc_html( isset( $types[ $dest['type'] ] ) ? $types[ $dest['type'] ]['label'] : $dest['type'] ) . '</td><td data-label="' . esc_attr__( 'Where', 'apg-backup-suite' ) . '" class="apg-backup-where"><code class="apg-backup-path">' . esc_html( $where ) . '</code></td><td data-label="' . esc_attr__( 'Receives', 'apg-backup-suite' ) . '">' . esc_html( count( APG_Backup_Destinos::parts( $dest ) ) === count( APG_Backup_Destinos::PARTES ) ? __( 'Everything', 'apg-backup-suite' ) : implode( ', ', array_intersect_key( $short, array_flip( APG_Backup_Destinos::parts( $dest ) ) ) ) ) . ( APG_Backup_Destinos::every( $dest ) ? '<br><span class="description">' . esc_html( APG_Backup_Programador::frequencies()[ APG_Backup_Destinos::every( $dest ) ] ) . '</span>' : '' ) . '</td>';
			echo '<td class="apg-backup-status" data-label="' . esc_attr__( 'Status', 'apg-backup-suite' ) . '">' . ( $dest['enabled'] ? esc_html__( 'On', 'apg-backup-suite' ) : esc_html__( 'Off', 'apg-backup-suite' ) ) . '</td><td class="apg-backup-row-actions-cell"><div class="apg-backup-row-actions">';
				echo '<a class="button button-small" href="' . esc_url( APG_Backup_Admin::url( 'destinations', array( 'edit' => $dest['id'] ) ) ) . '">' . esc_html__( 'Edit', 'apg-backup-suite' ) . '</a> ';
			echo '<button type="button" class="button button-small apg-backup-test" data-id="' . esc_attr( $dest['id'] ) . '" data-name="' . esc_attr( $dest['label'] ) . '" aria-haspopup="dialog"' . ( empty( $types[ $dest['type'] ]['internal'] ) ? ' data-edit="' . esc_url( APG_Backup_Admin::url( 'destinations', array( 'edit' => $dest['id'] ) ) ) . '"' : '' ) . '>' . esc_html__( 'Test', 'apg-backup-suite' ) . '</button> ';
			if ( empty( $types[ $dest['type'] ]['internal'] ) ) {
				self::delete_form( $dest, true );
			}
			echo '</div></td></tr>';
		}
		echo '</tbody></table></div>';
		if ( $all ) {
			self::test_dialog();
		}

		// The free version has one destination: another one is added once that one is deleted.
		$add = ! $all;
		if ( $add ) {
			self::add_form( $types );
		}
	}


	/**
	 * Form to add a destination.
	 *
	 * @param array $types Types of destination.
	 * @return void
	 */
	private static function add_form( array $types ) {
		// A GET form: the page and the tab go as fields, the address of the form loses its query.
		$url = APG_Backup_Admin::url( 'destinations' );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		echo '<form method="get" action="' . esc_url( strtok( $url, '?' ) ) . '" class="apg-backup-add"><p>';
		foreach ( $query as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<label for="apg-backup-new-type" class="screen-reader-text">' . esc_html__( 'Type of destination', 'apg-backup-suite' ) . '</label>';
		echo '<select id="apg-backup-new-type" name="new" class="apg-backup-select" data-width="320px">';
		foreach ( $types as $type => $info ) {
			if ( empty( $info['internal'] ) ) {
				echo '<option value="' . esc_attr( $type ) . '">' . esc_html( $info['label'] ) . '</option>';
			}
		}
		echo '</select> ';
		submit_button( __( 'Add a destination', 'apg-backup-suite' ), 'secondary', '', false );
		echo '</p></form>';
	}

	/**
	 * Form of a destination.
	 *
	 * @param array|null $dest Destination.
	 * @return void
	 */
	private static function form( $dest ) {
		$types = APG_Backup_Destinos::types();
		if ( $dest && isset( $types[ $dest['type'] ] ) ) {
			/* translators: 1: name of the destination, 2: type of destination */
			echo '<h2>' . esc_html( $dest['id'] ? sprintf( __( 'Edit the destination "%1$s"', 'apg-backup-suite' ), $dest['label'] ) : sprintf( __( 'Add a destination: %2$s', 'apg-backup-suite' ), $dest['label'], $types[ $dest['type'] ]['label'] ) ) . '</h2>';
		} else {
			echo '<h2>' . esc_html__( 'Destinations', 'apg-backup-suite' ) . '</h2>';
		}
		echo '<p><a href="' . esc_url( APG_Backup_Admin::url( 'destinations' ) ) . '">&larr; ' . esc_html__( 'Every destination', 'apg-backup-suite' ) . '</a></p>';
		if ( ! $dest || ! isset( $types[ $dest['type'] ] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'That destination does not exist.', 'apg-backup-suite' ) . '</p></div>';
			return;
		}
		$fields  = self::fields();
		$secrets = APG_Backup_Destinos::types()[ $dest['type'] ]['secrets'];
		echo '<form method="post" id="apg-backup-destination-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="apg_backup_save_destination">';
		echo APG_Backup_Admin::nonce( 'apg_backup_save_destination' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().
		echo '<input type="hidden" name="id" value="' . esc_attr( $dest['id'] ) . '"><input type="hidden" name="type" value="' . esc_attr( $dest['type'] ) . '">';
		echo '<table class="form-table apg-backup-table" role="presentation">';
		echo '<tr><th scope="row"><label for="apg-backup-label">' . esc_html__( 'Name', 'apg-backup-suite' ) . '</label></th><td><input type="text" class="regular-text" id="apg-backup-label" name="label" value="' . esc_attr( $dest['label'] ) . '"></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Status', 'apg-backup-suite' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Status', 'apg-backup-suite' ) . '</legend><label for="apg-backup-enabled"><input type="checkbox" id="apg-backup-enabled" name="enabled" value="1" ' . checked( ! empty( $dest['enabled'] ), true, false ) . '> ' . esc_html__( 'Send the backups here', 'apg-backup-suite' ) . '</label></fieldset></td></tr>';

		foreach ( isset( $fields[ $dest['type'] ] ) ? $fields[ $dest['type'] ] : array() as $key => $f ) {
			list( $label, $kind, $help ) = $f;
			$value                       = isset( $dest['config'][ $key ] ) ? $dest['config'][ $key ] : '';
			$secret                      = in_array( $key, $secrets, true );
			$id                          = 'apg-backup-f-' . $key;
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
			if ( 'checkbox' === $kind ) {
				echo '<input type="hidden" name="config[' . esc_attr( $key ) . ']" value="0"><input type="checkbox" id="' . esc_attr( $id ) . '" name="config[' . esc_attr( $key ) . ']" value="1"' . ( $help ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : '' ) . ' ' . checked( ! empty( $value ), true, false ) . '>';
			} elseif ( 'textarea' === $kind ) {
				echo '<textarea id="' . esc_attr( $id ) . '"' . ( $help ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : '' ) . ' name="config[' . esc_attr( $key ) . ']" rows="5" class="large-text code" placeholder="' . esc_attr( $secret && '' !== (string) $value ? __( 'Saved. Leave empty to keep it.', 'apg-backup-suite' ) : '' ) . '"></textarea>';
			} elseif ( $secret ) {
				echo '<input type="password" autocomplete="new-password" id="' . esc_attr( $id ) . '"' . ( $help ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : '' ) . ' name="config[' . esc_attr( $key ) . ']" value="" class="regular-text" placeholder="' . esc_attr( '' !== (string) $value ? __( 'Saved. Leave empty to keep it.', 'apg-backup-suite' ) : '' ) . '">';
			} else {
				echo '<input type="' . esc_attr( 'number' === $kind ? 'number' : 'text' ) . '" id="' . esc_attr( $id ) . '" name="config[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '"' . ( $help ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : '' ) . ' class="' . esc_attr( 'number' === $kind ? 'small-text' : 'regular-text' ) . '">';
			}
			if ( $help ) {
				echo '<p class="description" id="' . esc_attr( $id ) . '-help">' . esc_html( $help ) . '</p>';
			}
			echo '</td></tr>';
		}
		$oauth = isset( APG_Backup_Destinos::types()[ $dest['type'] ]['oauth'] );
		if ( $oauth ) {
			echo '<tr><th scope="row">' . esc_html__( 'Account', 'apg-backup-suite' ) . '</th><td>';
			if ( ! empty( $dest['config']['refresh_token'] ) ) {
				echo '<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> ' . esc_html__( 'Connected.', 'apg-backup-suite' ) . ' <label><input type="checkbox" name="reconnect" value="1"> ' . esc_html__( 'Connect another account (or the same one again) on save', 'apg-backup-suite' ) . '</label>';
			} else {
				echo esc_html__( 'Not connected yet: on save you go to the provider to allow access, and you come back here.', 'apg-backup-suite' );
			}
			echo '<p class="description">' . esc_html__( 'APG Backup Suite only sees its own folder in the account, never the rest of your files. The backups go from this website to the cloud directly. Connecting and renewing the access go through the server of APG Backup Suite (artprojectgroup.es), which holds the key of the app with the provider: it sees the permission, never the backups.', 'apg-backup-suite' ) . '</p>';
			// Whoever could use that permission would only find encrypted backups.
			if ( '' === APG_Backup_Destinos::active_passphrase() ) {
				echo '<p class="description"><strong>' . esc_html__( 'Set a passphrase for the backups: then nobody with access to this folder of the account can read them.', 'apg-backup-suite' ) . '</strong></p>';
			}
			echo '</td></tr>';
		}
		if ( ! empty( $dest['config']['fingerprint'] ) ) {
			echo '<tr><th scope="row">' . esc_html__( 'Key of the server', 'apg-backup-suite' ) . '</th><td><code>' . esc_html( $dest['config']['fingerprint'] ) . '</code> <label><input type="checkbox" name="forget_fingerprint" value="1"> ' . esc_html__( 'Forget it (the server changed its key on purpose)', 'apg-backup-suite' ) . '</label></td></tr>';
		}
		echo '</table>';
		echo '</form>';

		// Save, Test and Delete in one row, under the fields. The buttons belong to the form by
		// its id: Delete has a form of its own, in its dialog, that cannot go inside this one.
		echo '<div class="submit apg-backup-form-actions">';
		echo '<button type="submit" form="apg-backup-destination-form" class="button button-primary">' . esc_html( $oauth && empty( $dest['config']['refresh_token'] ) ? __( 'Save and connect', 'apg-backup-suite' ) : __( 'Save destination', 'apg-backup-suite' ) ) . '</button>';
		// Test: with nothing changed it tests what is saved, at once; with changes (or a new
		// destination) it saves them first and the page tests them when it comes back, so that
		// what is tested is always what is on screen.
		$test_id = $dest['id'] ? $dest['id'] : 'new';
		echo '<button type="submit" form="apg-backup-destination-form" name="apg_then_test" value="1" class="button apg-backup-test" data-id="' . esc_attr( $test_id ) . '" data-name="' . esc_attr( $dest['label'] ) . '" data-form="apg-backup-destination-form"' . ( $dest['id'] && isset( $_GET['test'] ) ? ' data-autotest="1"' : '' ) . '>' . esc_html__( 'Test', 'apg-backup-suite' ) . '</button>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only clicks the button again.
		if ( $dest['id'] ) {
			self::delete_form( $dest, false );
		}
		echo '</div>';
		if ( $dest['id'] ) {
			self::test_dialog();
		}
	}

	/**
	 * Window of the test of a destination, one for the whole screen: what it says does not move
	 * the table (written in its cell, it made the column wider and squeezed the others).
	 *
	 * @return void
	 */
	private static function test_dialog() {
		echo '<dialog id="apg-backup-test-dialog" class="apg-backup-dialog apg-backup-test-dialog" aria-labelledby="apg-backup-test-title">';
		echo '<h2 id="apg-backup-test-title"></h2>';
		echo '<div role="status"><p class="apg-backup-test-result"><span class="spinner" aria-hidden="true"></span><span class="dashicons" aria-hidden="true"></span><span class="apg-backup-test-text"></span></p>';
		echo '<div class="apg-backup-test-tips" hidden><h3>' . esc_html__( 'What you can try', 'apg-backup-suite' ) . '</h3><ul></ul></div></div>';
		echo '<div class="apg-backup-dialog-actions"><button type="button" class="button apg-backup-close-dialog">' . esc_html__( 'Close', 'apg-backup-suite' ) . '</button>';
		echo '<button type="button" class="button apg-backup-test-again" hidden>' . esc_html__( 'Test again', 'apg-backup-suite' ) . '</button>';
		echo '<a class="button button-primary apg-backup-test-edit" href="#" hidden>' . esc_html__( 'Edit destination', 'apg-backup-suite' ) . '</a></div></dialog>';
	}

	/**
	 * Button to delete a destination and its window: the confirmation (and the password, when the
	 * settings ask for it) in a modal dialog, never with one click. The backups on it are never
	 * touched.
	 *
	 * @param array $dest  Destination.
	 * @param bool  $small Small button, for a row of the list.
	 * @return void
	 */
	private static function delete_form( array $dest, $small ) {
		$id = 'apg-backup-delete-' . sanitize_html_class( $dest['id'] );
		echo '<button type="button" class="' . ( $small ? 'button-link button-link-delete' : 'button button-link-delete' ) . ' apg-backup-open-dialog" data-dialog="' . esc_attr( $id ) . '" aria-haspopup="dialog">' . esc_html__( 'Delete', 'apg-backup-suite' ) . '<span class="screen-reader-text"> ' . esc_html( $dest['label'] ) . '</span></button>';
		echo '<dialog id="' . esc_attr( $id ) . '" class="apg-backup-dialog" aria-labelledby="' . esc_attr( $id ) . '-title" aria-describedby="' . esc_attr( $id ) . '-help">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="apg_backup_delete_destination"><input type="hidden" name="id" value="' . esc_attr( $dest['id'] ) . '">';
		echo APG_Backup_Admin::nonce( 'apg_backup_delete_destination' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().
		/* translators: %s: name of the destination */
		echo '<h2 id="' . esc_attr( $id ) . '-title">' . esc_html( sprintf( __( 'Delete the destination "%s"?', 'apg-backup-suite' ), $dest['label'] ) ) . '</h2>';
		echo '<p id="' . esc_attr( $id ) . '-help">' . esc_html__( 'It stops receiving backups and leaves the list. The backups already on it stay there: add it again to restore them.', 'apg-backup-suite' ) . '</p>';
		echo '<div class="apg-backup-dialog-actions"><button type="button" class="button apg-backup-close-dialog">' . esc_html__( 'Cancel', 'apg-backup-suite' ) . '</button>';
		echo '<button type="submit" class="button button-primary apg-backup-button-delete">' . esc_html__( 'Delete destination', 'apg-backup-suite' ) . '</button></div>';
		echo '</form></dialog>';
	}



	/**
	 * Saves a destination.
	 *
	 * @return void
	 */
	public static function save() {
		if ( ! current_user_can( apg_backup_capacidad() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'apg-backup-suite' ), 403 );
		}
		check_admin_referer( 'apg_backup_save_destination' );
		if ( ! apg_backup_token_puede_cifrar() ) {
			APG_Backup_Admin::redirect( 'destinations', 'no_encrypt' );
		}

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized field by field below.
		$type  = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		$id    = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$raw   = isset( $_POST['config'] ) && is_array( $_POST['config'] ) ? wp_unslash( $_POST['config'] ) : array();
		$label = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		// phpcs:enable
		$fields = self::fields();
		if ( ! isset( $fields[ $type ] ) ) {
			wp_die( esc_html__( 'Unknown type of destination.', 'apg-backup-suite' ) );
		}

		// The free version sends everything to its destination, with the schedule of the backups.
		$parts = APG_Backup_Destinos::PARTES;
		$every = 0;
		$clear = null; // Not on the form: it stays as it was.
		$old    = $id ? APG_Backup_Destinos::get( $id ) : null;
		$config = array();
		foreach ( $fields[ $type ] as $key => $f ) {
			$value = isset( $raw[ $key ] ) ? $raw[ $key ] : '';
			switch ( $f[1] ) {
				case 'checkbox':
					$config[ $key ] = ! empty( $value );
					break;
				case 'number':
					$config[ $key ] = min( 65535, max( 1, absint( $value ) ) );
					break;
				case 'password':
				case 'textarea':
					$config[ $key ] = (string) $value; // A secret: kept as typed, encrypted on save.
					break;
				default:
					$config[ $key ] = sanitize_text_field( $value );
			}
		}
		$config['fingerprint'] = $old && isset( $old['config']['fingerprint'] ) && empty( $_POST['forget_fingerprint'] ) ? $old['config']['fingerprint'] : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.

		$id = APG_Backup_Destinos::save(
			array(
				'id'      => $id,
				'type'    => $type,
				'label'   => $label,
				'enabled' => ! empty( $_POST['enabled'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.
				'parts'   => $parts,
				'every'   => $every,
				'clear'   => $clear,
				'config'  => $config,
			)
		);


		// A cloud with OAuth: without an account yet (or asked for another one), go to connect it.
		if ( isset( APG_Backup_Destinos::types()[ $type ]['oauth'] ) && ( empty( $saved['config']['refresh_token'] ) || ! empty( $_POST['reconnect'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.
			self::oauth_go( $id );
		}
		// Saved with Test: back to the destination, which tests what was just saved.
		if ( ! empty( $_POST['apg_then_test'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.
			APG_Backup_Admin::redirect(
				'destinations',
				'dest_saved',
				array(
					'edit' => $id,
					'test' => 1,
				)
			);
		}
		APG_Backup_Admin::redirect( 'destinations', 'dest_saved' );
	}

	/**
	 * Sends the administrator to the connection service, which sends them to the provider.
	 *
	 * The state is random, tied to this user and this destination, and lives 15 minutes: the
	 * answer is only accepted by the same user, once.
	 *
	 * @param string $id Destination.
	 * @return void
	 */
	private static function oauth_go( $id ) {
		$dest  = APG_Backup_Destinos::get( $id );
		$types = APG_Backup_Destinos::types();
		if ( ! $dest || empty( $types[ $dest['type'] ]['oauth'] ) ) {
			APG_Backup_Admin::redirect( 'destinations', 'oauth_failed' );
		}
		$state = wp_generate_password( 32, false, false );
		set_site_transient(
			'apg_backup_oauth_' . $state,
			array(
				'id'   => $id,
				'user' => get_current_user_id(),
			),
			15 * MINUTE_IN_SECONDS
		);
		$args = array(
			'provider' => $types[ $dest['type'] ]['oauth'],
			'state'    => $state,
			// Encoded, never as an address: the firewalls (Wordfence, ModSecurity and the like)
			// stop a request whose query carries a full URL as remote file inclusion.
			'vuelta'   => rtrim( strtr( base64_encode( admin_url( 'admin-post.php?action=apg_backup_oauth_return' ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- An address, not code.
		);
		$url = add_query_arg( $args, APG_Backup_OAuth::relay() . 'start' );
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The connection service of Art Project Group.
		exit;
	}

	/**
	 * Comes back from the provider: claims the refresh token and keeps it, encrypted.
	 *
	 * @return void
	 */
	public static function oauth_return() {
		if ( ! current_user_can( apg_backup_capacidad() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'apg-backup-suite' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The state below plays the part of the nonce: random, of this user, single use.
		$state = isset( $_GET['state'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['state'] ) ) ) : '';
		$code  = isset( $_GET['code'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['code'] ) ) ) : '';
		$deny  = ! empty( $_GET['denied'] );
		// phpcs:enable
		$data = '' === $state ? false : get_site_transient( 'apg_backup_oauth_' . $state );
		// Only its own user spends it, and only once: of two answers at the same time, only the
		// one that really deletes it goes on.
		if ( ! is_array( $data ) || (int) $data['user'] !== get_current_user_id() || ! delete_site_transient( 'apg_backup_oauth_' . $state ) ) {
			APG_Backup_Admin::redirect( 'destinations', 'oauth_failed' );
		}
		$args = array( 'edit' => $data['id'] );
		if ( $deny || '' === $code ) {
			APG_Backup_Admin::redirect( 'destinations', 'oauth_denied', $args );
		}

		$r     = wp_remote_post(
			APG_Backup_OAuth::relay() . 'claim',
			array(
				'timeout' => 20,
				'body'    => array(
					'code'  => $code,
					'state' => $state,
				),
			)
		);
		$token = is_wp_error( $r ) ? null : json_decode( wp_remote_retrieve_body( $r ), true );
		$dest  = APG_Backup_Destinos::get( $data['id'] );
		$types = APG_Backup_Destinos::types();
		if ( ! $dest || ! is_array( $token ) || empty( $token['refresh_token'] ) || ! isset( $types[ $dest['type'] ]['oauth'] ) || $types[ $dest['type'] ]['oauth'] !== ( isset( $token['provider'] ) ? $token['provider'] : '' ) ) {
			APG_Backup_Admin::redirect( 'destinations', 'oauth_failed', $args );
		}

		$dest['config']['refresh_token'] = (string) $token['refresh_token'];
		APG_Backup_Destinos::save( $dest );
		APG_Backup_Admin::redirect( 'destinations', 'oauth_connected', $args );
	}

	/**
	 * Deletes a destination.
	 *
	 * @return void
	 */
	public static function delete() {
		if ( ! current_user_can( apg_backup_capacidad() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'apg-backup-suite' ), 403 );
		}
		check_admin_referer( 'apg_backup_delete_destination' );
		if ( isset( $_POST['id'] ) ) {
			APG_Backup_Destinos::delete( sanitize_key( wp_unslash( $_POST['id'] ) ) );
		}
		APG_Backup_Admin::redirect( 'destinations', 'dest_deleted' );
	}


	/**
	 * Tests a destination (AJAX), and remembers the key of an SFTP server the first time.
	 *
	 * @return void
	 */
	public static function ajax_test() {
		if ( ! current_user_can( apg_backup_capacidad() ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'apg-backup-suite' ) ), 403 );
		}
		check_ajax_referer( 'apg_backup_admin', 'nonce' );
		$id   = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$dest = APG_Backup_Destinos::get( $id );
		if ( ! $dest ) {
			wp_send_json_error( array( 'message' => __( 'That destination does not exist.', 'apg-backup-suite' ) ) );
		}
		try {
			$text = '';
			$destino = APG_Backup_Destinos::make( $dest );
			$destino->test();
			$text = __( 'It works.', 'apg-backup-suite' ) . $text;
			if ( APG_Backup_Repositorio::exists( $destino ) ) {
				$config = json_decode( (string) $destino->get_contents( APG_Backup_Repositorio::CONFIG ), true );
				$url    = isset( $config['source']['url'] ) ? $config['source']['url'] : '';
				if ( $url && untrailingslashit( $url ) !== untrailingslashit( network_home_url() ) ) {
					/* translators: %s: address of the other website */
					$text .= ' ' . sprintf( __( 'Careful: this folder already has backups of %s. Use another folder for this website.', 'apg-backup-suite' ), $url );
				}
			}
			wp_send_json_success( array( 'message' => $text ) );
		} catch ( APG_Backup_Error $e ) {
			wp_send_json_error(
				array(
					'message' => APG_Backup_Admin::error_text( $e->codigo(), $e->getMessage() ),
					'tips'    => APG_Backup_Diagnostico::tips( $e->codigo(), $dest ),
				)
			);
		}
	}
}
