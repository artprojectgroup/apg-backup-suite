<?php
/**
 * Activity screen.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * What the backups and restores did: the table with its filters, the export of what is on
 * screen to CSV, how long the activity is kept, and the button that empties it.
 */
final class APG_Backup_Admin_Actividad {

	/**
	 * Most rows an export writes.
	 */
	const EXPORTAR_MAX = 100000;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( 'admin_post_apg_backup_export_log', array( __CLASS__, 'export' ) );
		add_action( 'admin_post_apg_backup_clear_log', array( __CLASS__, 'clear' ) );
	}

	/**
	 * Outputs the tab.
	 *
	 * @return void
	 */
	public static function render_tab() {
		require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-tabla-actividad.php';

		$table = new APG_Backup_Tabla_Actividad();
		$table->prepare_items();
		$f = APG_Backup_Tabla_Actividad::filters();

		echo '<h2>' . esc_html__( 'Activity', 'apg-backup-suite' ) . '</h2>';
		// The activity, and how long it is kept apart (the sub-menu, as in the other tabs).
		$part = APG_Backup_Admin_Ajustes::subnav(
			'activity',
			array(
				'log'  => __( 'Activity', 'apg-backup-suite' ),
				'keep' => __( 'Keeping the activity', 'apg-backup-suite' ),
			)
		);
		if ( 'keep' === $part ) {
			self::render_keep();
			return;
		}
		echo '<p class="description">' . esc_html__( 'What every backup and restore did, newest first. Open a job to see all its steps, or filter by level, kind or dates.', 'apg-backup-suite' ) . '</p>';
		if ( '' !== $f['run'] ) {
			/* translators: %s: ID of the job */
			echo '<div class="notice notice-info inline"><p>' . esc_html( sprintf( __( 'Showing only the job %s.', 'apg-backup-suite' ), $f['run'] ) ) . ' <a href="' . esc_url( APG_Backup_Admin::url( 'activity' ) ) . '">' . esc_html__( 'See all the activity', 'apg-backup-suite' ) . '</a></p></div>';
		}
		self::render_diagnosis( $f['run'] );

		// The filters go by GET: the page and the tab travel with them.
		$base = is_multisite() ? network_admin_url( 'settings.php' ) : admin_url( 'options-general.php' );
		echo '<form method="get" action="' . esc_url( $base ) . '" class="apg-backup-activity" role="search">';
		echo '<input type="hidden" name="page" value="' . esc_attr( APG_Backup_Admin::PAGE ) . '"><input type="hidden" name="tab" value="activity">';
		$table->search_box( __( 'Search the activity', 'apg-backup-suite' ), 'apg-backup-log' );
		$table->display();
		echo '</form>';

		// Export what is on screen, with the same filters.
		$export = wp_nonce_url(
			add_query_arg(
				array_filter(
					array(
						'action' => 'apg_backup_export_log',
						'level'  => $f['level'],
						'kind'   => $f['kind'],
						'run'    => $f['run'],
						'from'   => $f['from'],
						's_to'   => $f['to'],
						's'      => $f['search'],
					)
				),
				admin_url( 'admin-post.php' )
			),
			'apg_backup_export_log'
		);
		echo '<p><a class="button" href="' . esc_url( $export ) . '">' . esc_html__( 'Export to CSV what is shown', 'apg-backup-suite' ) . '</a></p>';
	}

	/**
	 * What a failure may be and what to do: for the job on screen, or with no job chosen, for
	 * the last job when it failed.
	 *
	 * @param string $run Job chosen in the filters, or ''.
	 * @return void
	 */
	private static function render_diagnosis( $run ) {
		$code = '';
		$runs = array( $run );
		$last = APG_Backup_State::get( APG_Backup_Runner::OPTION_LAST );
		if ( is_array( $last ) && 'failed' === $last['status'] ) {
			$mine = array( (string) $last['id'], isset( $last['state']['run'] ) ? (string) $last['state']['run'] : '' );
			if ( '' === $run || in_array( $run, $mine, true ) ) {
				$runs = $mine;
				$code = (string) $last['error'];
			}
		}
		if ( '' === implode( '', $runs ) ) {
			return;
		}
		$causes = APG_Backup_Diagnostico::causes( $runs, $code );
		if ( ! $causes ) {
			return;
		}
		echo '<div class="notice notice-warning inline apg-backup-diagnosis"><p><strong>' . esc_html( '' === $run ? __( 'The last job failed. What it may be, and what to do:', 'apg-backup-suite' ) : __( 'What it may be, and what to do:', 'apg-backup-suite' ) ) . '</strong></p><ul>';
		foreach ( $causes as $cause ) {
			echo '<li><strong>' . esc_html( $cause[0] ) . '</strong> ' . esc_html( $cause[1] );
			if ( '' !== $cause[2] ) {
				echo ' <a href="' . esc_url( APG_Backup_Admin::url( $cause[2], '' === $cause[3] ? array() : array( 'sec' => $cause[3] ) ) ) . '">' . esc_html__( 'Open', 'apg-backup-suite' ) . '<span class="screen-reader-text"> ' . esc_html( $cause[0] ) . '</span></a>';
			}
			echo '</li>';
		}
		echo '</ul>';
		if ( '' === $run ) {
			echo '<p><a href="' . esc_url(
				APG_Backup_Admin::url(
					'activity',
					array(
						'run'   => array_filter( $runs )[0] ?? '',
						'level' => 'all',
					)
				)
			) . '">' . esc_html__( 'Show only that job', 'apg-backup-suite' ) . '</a></p>';
		}
		echo '</div>';
	}

	/**
	 * How long the activity is kept, and emptying it.
	 *
	 * @return void
	 */
	private static function render_keep() {
		echo '<h3>' . esc_html__( 'Keeping the activity', 'apg-backup-suite' ) . '</h3>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="apg-backup-inline-form">';
		echo APG_Backup_Admin::nonce( 'apg_backup_save_settings' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().
		echo '<input type="hidden" name="action" value="apg_backup_save_settings"><input type="hidden" name="apg_backup_tab" value="activity">';
		echo '<p><label for="apg-backup-log-days">' . esc_html__( 'Delete the activity older than', 'apg-backup-suite' ) . '</label> ';
		echo '<input type="number" min="1" max="3650" step="1" class="small-text" id="apg-backup-log-days" name="apg_backup[log_days]" value="' . esc_attr( (string) APG_Backup_Settings::get( 'log_days' ) ) . '" aria-describedby="apg-backup-log-days-help"> ' . esc_html__( 'days', 'apg-backup-suite' ) . ' ';
		submit_button( __( 'Save changes', 'apg-backup-suite' ), 'primary', 'apg_save_log_days', false );
		echo '</p><p class="description" id="apg-backup-log-days-help">' . esc_html__( 'Once a day. The activity is never in the backups, so restoring one does not erase what happened since.', 'apg-backup-suite' ) . '</p></form>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="apg-backup-confirm" data-confirm="' . esc_attr__( 'Delete all the activity? This cannot be undone.', 'apg-backup-suite' ) . '">';
		echo APG_Backup_Admin::nonce( 'apg_backup_clear_log' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().
		echo '<input type="hidden" name="action" value="apg_backup_clear_log">';
		echo '<p><button type="submit" name="apg_clear_log" class="button button-link-delete">' . esc_html__( 'Delete all the activity', 'apg-backup-suite' ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * Sends the filtered activity as CSV.
	 *
	 * @return void
	 */
	public static function export() {
		if ( ! apg_backup_puede( 'view' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'apg-backup-suite' ), 403 );
		}
		check_admin_referer( 'apg_backup_export_log' );
		require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-tabla-actividad.php';

		$args             = APG_Backup_Tabla_Actividad::filters();
		$args['per_page'] = self::EXPORTAR_MAX;
		$result           = APG_Backup_Log::query( $args );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="apg-backup-activity-' . gmdate( 'Ymd-His' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streamed download.
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- BOM, so spreadsheets read UTF-8.
		fputcsv( $out, array( 'date_utc', 'level', 'job', 'message', 'text', 'details' ), ',', '"', '\\' );
		foreach ( $result['rows'] as $row ) {
			$context = json_decode( (string) $row->context, true );
			$context = is_array( $context ) ? $context : array();
			fputcsv(
				$out,
				array_map(
					array( __CLASS__, 'cell' ),
					array( $row->created, $row->level, $row->run, $row->message, APG_Backup_Textos::log_message( $row->message, $context ), (string) $row->context )
				),
				',',
				'"',
				'\\'
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streamed download.
		exit;
	}

	/**
	 * A cell of the CSV that a spreadsheet will never take for a formula.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function cell( $value ) {
		$value = (string) $value;
		// Also after spaces or a new line, which some spreadsheets skip before reading a formula.
		$first = ltrim( $value, " \n" );
		return ( '' !== $value && ( false !== strpos( "=+-@\t\r\n", $value[0] ) || ( '' !== $first && false !== strpos( '=+-@', $first[0] ) ) ) ) ? "'" . $value : $value;
	}

	/**
	 * Empties the activity.
	 *
	 * @return void
	 */
	public static function clear() {
		if ( ! current_user_can( apg_backup_capacidad() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'apg-backup-suite' ), 403 );
		}
		check_admin_referer( 'apg_backup_clear_log' );
		APG_Backup_Log::clear();
		APG_Backup_Admin::redirect( 'activity', 'log_cleared' );
	}
}
