<?php
/**
 * Exports on the Backups screen.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * The form to export a backup, the exports ready to download, and their download: streamed by
 * WordPress to whoever can manage the backups, never from an address of the folder.
 */
final class APG_Backup_Admin_Exportar {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( 'admin_post_apg_backup_export', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_apg_backup_export_download', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_apg_backup_export_delete', array( __CLASS__, 'delete' ) );
	}

	/**
	 * Form to export a backup.
	 *
	 * @param string $id ID of the backup.
	 * @return void
	 */
	public static function render_form( $id ) {
		$points = APG_Backup_Copias::points();
		echo '<h2>' . esc_html__( 'Download a backup', 'apg-backup-suite' ) . '</h2>';
		echo '<p><a href="' . esc_url( APG_Backup_Admin::url( 'backups' ) ) . '">&larr; ' . esc_html__( 'Every backup', 'apg-backup-suite' ) . '</a></p>';
		if ( ! isset( $points[ $id ] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'That backup is not in the list.', 'apg-backup-suite' ) . '</p></div>';
			return;
		}
		/* translators: %s: date of the backup */
		echo '<p>' . esc_html( sprintf( __( 'Backup of %s, as the website was at that moment, in one ZIP file that opens without the plugin: the files in files.tar.gz and the database in database.sql.gz (for MySQL or MariaDB). To keep it offline, hand it over, or look inside it.', 'apg-backup-suite' ), wp_date( APG_Backup_Textos::date_format(), strtotime( $points[ $id ]['created'] ) ) ) ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo APG_Backup_Admin::nonce( 'apg_backup_export' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().
		echo '<input type="hidden" name="action" value="apg_backup_export"><input type="hidden" name="snapshot" value="' . esc_attr( $id ) . '">';
		submit_button( __( 'Prepare the download', 'apg-backup-suite' ) );
		echo '</form>';
	}


	/**
	 * Exports ready to download.
	 *
	 * @return void
	 */
	public static function render_ready() {
		$ready = APG_Backup_Exportacion::ready();
		if ( ! $ready ) {
			return;
		}
		echo '<h3>' . esc_html__( 'Downloads ready', 'apg-backup-suite' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'They are deleted from the server after a day.', 'apg-backup-suite' ) . '</p>';
		echo '<table class="widefat striped apg-backup-responsive"><caption class="screen-reader-text">' . esc_html__( 'Downloads ready', 'apg-backup-suite' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Backup', 'apg-backup-suite' ) . '</th><th scope="col">' . esc_html__( 'What', 'apg-backup-suite' ) . '</th><th scope="col">' . esc_html__( 'Size', 'apg-backup-suite' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'apg-backup-suite' ) . '</span></th></tr></thead><tbody>';
		$whats  = array(
			'full'  => __( 'The whole website', 'apg-backup-suite' ),
			'db'    => __( 'Only the database', 'apg-backup-suite' ),
			'files' => __( 'Only the files', 'apg-backup-suite' ),
		);
		$points = APG_Backup_Copias::points();
		foreach ( $ready as $id => $item ) {
			$date = isset( $points[ $item['snapshot'] ] ) ? wp_date( APG_Backup_Textos::date_format(), strtotime( $points[ $item['snapshot'] ]['created'] ) ) : $item['snapshot'];
			$url  = wp_nonce_url(
				add_query_arg(
					array(
						'action' => 'apg_backup_export_download',
						'id'     => $id,
					),
					admin_url( 'admin-post.php' )
				),
				'apg_backup_export_download'
			);
			$site = ! empty( $item['site'] ) ? get_site( (int) $item['site'] ) : null;
			if ( $site ) {
				$date .= ' — ' . $site->domain . $site->path;
			}
			echo '<tr><td data-label="' . esc_attr__( 'Backup', 'apg-backup-suite' ) . '">' . esc_html( $date ) . '</td><td data-label="' . esc_attr__( 'What', 'apg-backup-suite' ) . '">' . esc_html( isset( $whats[ $item['what'] ] ) ? $whats[ $item['what'] ] : $item['what'] ) . ( $item['encrypted'] ? ' <span class="dashicons dashicons-lock" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( '(encrypted)', 'apg-backup-suite' ) . '</span>' : '' ) . '</td><td data-label="' . esc_attr__( 'Size', 'apg-backup-suite' ) . '">' . esc_html( size_format( (int) $item['size'], 1 ) ) . '</td><td>';
			echo '<a class="button button-small" href="' . esc_url( $url ) . '">' . esc_html__( 'Download', 'apg-backup-suite' ) . '</a> ';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="apg-backup-inline">';
			echo APG_Backup_Admin::nonce( 'apg_backup_export_delete' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().
			echo '<input type="hidden" name="action" value="apg_backup_export_delete"><input type="hidden" name="id" value="' . esc_attr( $id ) . '"><button type="submit" class="button-link button-link-delete">' . esc_html__( 'Delete', 'apg-backup-suite' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Checks the user and the nonce.
	 *
	 * @param string $action Action.
	 * @return void
	 */
	private static function guard( $action ) {
		if ( ! apg_backup_puede( 'download' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'apg-backup-suite' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Starts an export.
	 *
	 * @return void
	 */
	public static function start() {
		self::guard( 'apg_backup_export' );
		// A whole copy of the personal data leaves the server: the password of the user first.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$snapshot = isset( $_POST['snapshot'] ) ? sanitize_text_field( wp_unslash( $_POST['snapshot'] ) ) : '';
		$what     = isset( $_POST['what'] ) ? sanitize_key( wp_unslash( $_POST['what'] ) ) : 'full';
		$site     = isset( $_POST['site'] ) ? absint( wp_unslash( $_POST['site'] ) ) : 0;
		$password = isset( $_POST['zip_password'] ) ? (string) wp_unslash( $_POST['zip_password'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A password, used as it is and never shown.
		// phpcs:enable
		if ( '' !== $password && strlen( $password ) < 8 ) {
			APG_Backup_Admin::redirect( 'backups', 'export_password_short' );
		}
		$job = APG_Backup_Exportacion::start( $snapshot, $what, $password, $site );
		APG_Backup_Admin::redirect( 'backups', is_wp_error( $job ) ? $job->get_error_code() : 'export_started' );
	}

	/**
	 * Sends an export.
	 *
	 * @return void
	 */
	public static function download() {
		self::guard( 'apg_backup_export_download' );
		$id    = isset( $_GET['id'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_GET['id'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked in guard().
		$ready = APG_Backup_Exportacion::ready();
		if ( ! isset( $ready[ $id ] ) ) {
			wp_die( esc_html__( 'That download is no longer on the server: prepare it again.', 'apg-backup-suite' ), 404 );
		}
		$path = $ready[ $id ]['path'];
		$name = 'backup-' . sanitize_file_name( (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) ) . '-' . $ready[ $id ]['snapshot'] . '.zip';
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- The download itself.
		exit;
	}

	/**
	 * Deletes an export.
	 *
	 * @return void
	 */
	public static function delete() {
		self::guard( 'apg_backup_export_delete' );
		$id = isset( $_POST['id'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_POST['id'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		APG_Backup_Exportacion::forget( $id );
		APG_Backup_Admin::redirect( 'backups', 'export_deleted' );
	}
}
