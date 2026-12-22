<?php
/**
 * First steps assistant.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * On a website that has no backup yet, Home offers four questions on one screen: where the
 * backups go, how often, what goes in them and, in the full version, the passphrase. Answered,
 * the settings are saved, the folder of this server is added as the destination if that was the
 * choice, and the first backup starts. Another kind of destination is added in its own screen,
 * which the assistant opens already chosen. The assistant is not shown again once it is answered
 * or put aside, and can be opened from Home at any time.
 */
final class APG_Backup_Admin_Asistente {

	/**
	 * Option (of the network): the assistant was answered or put aside.
	 */
	const OPTION = 'apg_backup_wizard';

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( 'admin_post_apg_backup_wizard', array( __CLASS__, 'handle' ) );
	}

	/**
	 * Whether Home offers the assistant: nobody answered it and there is no backup yet.
	 *
	 * @return bool
	 */
	public static function pending() {
		return ! get_site_option( self::OPTION ) && current_user_can( apg_backup_capacidad() ) && ! APG_Backup_Copias::points();
	}

	/**
	 * The box of Home that opens it.
	 *
	 * @return void
	 */
	public static function render_offer() {
		echo '<div class="notice notice-info inline apg-backup-wizard-offer"><p><strong>' . esc_html__( 'Set up the backups in one minute', 'apg-backup-suite' ) . '</strong></p>';
		echo '<p>' . esc_html__( 'Four questions: where the backups go, how often, what goes in them and how they are protected. Then the first backup starts.', 'apg-backup-suite' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="apg-backup-inline-form"><p><a class="button button-primary" href="' . esc_url( APG_Backup_Admin::url( 'wizard' ) ) . '">' . esc_html__( 'Start', 'apg-backup-suite' ) . '</a> ';
		echo '<input type="hidden" name="action" value="apg_backup_wizard"><input type="hidden" name="skip" value="1">';
		echo APG_Backup_Admin::nonce( 'apg_backup_wizard' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().
		submit_button( __( 'I will set it up myself', 'apg-backup-suite' ), 'secondary', 'skip_button', false );
		echo '</p></form></div>';
	}

	/**
	 * The screen.
	 *
	 * @return void
	 */
	public static function render_tab() {
		if ( ! current_user_can( apg_backup_capacidad() ) ) {
			return;
		}
		$s     = APG_Backup_Settings::all();
		$dests = APG_Backup_Destinos::all();

		echo '<h2>' . esc_html__( 'First steps', 'apg-backup-suite' ) . '</h2>';
		echo '<p>' . esc_html__( 'Everything here can be changed later in Settings.', 'apg-backup-suite' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="apg-backup-wizard">';
		echo '<input type="hidden" name="action" value="apg_backup_wizard">';
		echo APG_Backup_Admin::nonce( 'apg_backup_wizard' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().

		// 1. Where.
		echo '<fieldset class="apg-backup-wizard-step"><legend><h3>' . esc_html__( '1. Where the backups go', 'apg-backup-suite' ) . '</h3></legend>';
		if ( $dests ) {
			$names = array();
			foreach ( $dests as $dest ) {
				$names[] = '' !== $dest['label'] ? $dest['label'] : $dest['type'];
			}
			echo '<p>' . esc_html( sprintf( /* translators: %s: names of the destinations. */ __( 'Already set up: %s.', 'apg-backup-suite' ), implode( ', ', $names ) ) ) . '</p>';
			echo '<input type="hidden" name="where" value="keep">';
		} else {
			$folder = APG_Backup_Admin_Destinos::defaults( 'local' )['path'];
			echo '<p><label><input type="radio" name="where" value="local" checked> ' . esc_html__( 'A folder of this server', 'apg-backup-suite' ) . '</label></p>';
			echo '<p class="apg-backup-wizard-sub"><label for="apg-backup-wizard-path">' . esc_html__( 'Folder', 'apg-backup-suite' ) . '</label><br><input type="text" id="apg-backup-wizard-path" name="path" class="large-text code" value="' . esc_attr( $folder ) . '" aria-describedby="apg-backup-wizard-path-help"></p>';
			echo '<p class="description" id="apg-backup-wizard-path-help">' . esc_html__( 'Quick to start with, but if the server is lost, so are the backups: add a destination outside it as soon as you can.', 'apg-backup-suite' ) . '</p>';
			echo '<p><label><input type="radio" name="where" value="other"> ' . esc_html__( 'Another place: cloud, FTP, SFTP, S3…', 'apg-backup-suite' ) . '</label> ';
			echo '<label for="apg-backup-wizard-type" class="screen-reader-text">' . esc_html__( 'Type of destination', 'apg-backup-suite' ) . '</label><select id="apg-backup-wizard-type" name="type" class="apg-backup-select" data-width="320px">';
			foreach ( APG_Backup_Destinos::types() as $type => $info ) {
				if ( 'local' !== $type && empty( $info['internal'] ) ) {
					echo '<option value="' . esc_attr( $type ) . '">' . esc_html( $info['label'] ) . '</option>';
				}
			}
			echo '</select></p>';
		}
		echo '</fieldset>';

		// 2. How often.
		$every = array(
			24  => __( 'Daily', 'apg-backup-suite' ),
			168 => __( 'Weekly', 'apg-backup-suite' ),
			0   => __( 'Manual only', 'apg-backup-suite' ),
		);
		echo '<fieldset class="apg-backup-wizard-step"><legend><h3>' . esc_html__( '2. How often', 'apg-backup-suite' ) . '</h3></legend>';
		echo '<p><label for="apg-backup-wizard-every">' . esc_html__( 'A backup of files and database', 'apg-backup-suite' ) . '</label><br><select id="apg-backup-wizard-every" name="every" class="apg-backup-select" data-width="320px">';
		foreach ( $every as $hours => $label ) {
			echo '<option value="' . esc_attr( $hours ) . '"' . selected( (int) $s['files_every'], $hours, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		echo '<p><label for="apg-backup-wizard-time">' . esc_html__( 'At', 'apg-backup-suite' ) . '</label><br><input type="time" id="apg-backup-wizard-time" name="start_time" value="' . esc_attr( $s['start_time'] ) . '" aria-describedby="apg-backup-wizard-time-help"></p>';
		echo '<p class="description" id="apg-backup-wizard-time-help">' . esc_html__( 'Only the first backup copies everything; the next ones copy only what changed.', 'apg-backup-suite' ) . '</p>';
		echo '</fieldset>';

		// 3. What.
		$checks = array(
			'include_plugins' => __( 'Plugins', 'apg-backup-suite' ),
			'include_themes'  => __( 'Themes', 'apg-backup-suite' ),
			'include_uploads' => __( 'Uploads', 'apg-backup-suite' ),
			'include_others'  => __( 'Other folders of wp-content (mu-plugins, languages…)', 'apg-backup-suite' ),
			'include_config'  => __( 'wp-config.php and .htaccess', 'apg-backup-suite' ),
			'include_core'    => __( 'WordPress core files', 'apg-backup-suite' ),
		);
		echo '<fieldset class="apg-backup-wizard-step"><legend><h3>' . esc_html__( '3. What goes in them', 'apg-backup-suite' ) . '</h3></legend>';
		echo '<p>' . esc_html__( 'The database always goes. Files:', 'apg-backup-suite' ) . '</p><p>';
		foreach ( $checks as $key => $label ) {
			$id = 'apg-backup-wizard-' . str_replace( '_', '-', $key );
			echo '<label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="include[]" value="' . esc_attr( $key ) . '"' . checked( ! empty( $s[ $key ] ), true, false ) . '> ' . esc_html( $label ) . '</label><br>';
		}
		echo '</p></fieldset>';


		echo '<p class="submit">';
		submit_button( __( 'Save and make the first backup', 'apg-backup-suite' ), 'primary', 'go', false );
		echo ' <a href="' . esc_url( APG_Backup_Admin::url( 'home' ) ) . '">' . esc_html__( 'Cancel', 'apg-backup-suite' ) . '</a></p>';
		echo '</form>';
	}

	/**
	 * Saves the answers and starts the first backup.
	 *
	 * @return void
	 */
	public static function handle() {
		if ( ! current_user_can( apg_backup_capacidad() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'apg-backup-suite' ), 403 );
		}
		check_admin_referer( 'apg_backup_wizard' );
		update_site_option( self::OPTION, time() );
		if ( ! empty( $_POST['skip'] ) ) {
			APG_Backup_Admin::redirect( 'home' );
		}

		$every   = isset( $_POST['every'] ) ? absint( $_POST['every'] ) : 24;
		$include = isset( $_POST['include'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['include'] ) ) : array();
		$input   = array(
			'every'      => $every,
			'start_time' => isset( $_POST['start_time'] ) ? sanitize_text_field( wp_unslash( $_POST['start_time'] ) ) : '03:00',
		);
		foreach ( array( 'include_plugins', 'include_themes', 'include_uploads', 'include_others', 'include_config', 'include_core' ) as $key ) {
			$input[ $key ] = in_array( $key, $include, true ) ? 'yes' : 'no';
		}
		APG_Backup_Settings::save( $input );


		$where = isset( $_POST['where'] ) ? sanitize_key( wp_unslash( $_POST['where'] ) ) : 'keep';
		if ( 'other' === $where ) {
			$type  = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
			$types = APG_Backup_Destinos::types();
			APG_Backup_Admin::redirect( 'destinations', 'wizard_destination', isset( $types[ $type ] ) ? array( 'new' => $type ) : array() );
		}
		if ( 'local' === $where && ! APG_Backup_Destinos::all() ) {
			$path = isset( $_POST['path'] ) && is_string( $_POST['path'] ) ? untrailingslashit( wp_normalize_path( wp_strip_all_tags( wp_unslash( $_POST['path'] ), true ) ) ) : '';
			$dest = array(
				'type'    => 'local',
				'label'   => __( 'Folder of this server', 'apg-backup-suite' ),
				'enabled' => true,
				'config'  => array( 'path' => $path ),
			);
			try {
				if ( '' === $path || ! path_is_absolute( $path ) ) {
					throw new APG_Backup_Error( 'path', 'The folder must be an absolute path' );
				}
				APG_Backup_Destinos::make( $dest )->test();
			} catch ( Exception $e ) {
				delete_site_option( self::OPTION );
				APG_Backup_Admin::redirect( 'wizard', 'wizard_folder' );
			}
			APG_Backup_Destinos::save( $dest );
		}

		$started = APG_Backup_Copias::start( 'full', 'manual' );
		APG_Backup_Admin::redirect( 'backups', is_wp_error( $started ) ? $started->get_error_code() : 'started' );
	}
}
