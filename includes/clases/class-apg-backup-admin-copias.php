<?php
/**
 * Screens of the backups and the restore.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Main screen (state, back up now, list of backups, activity) and the restore screen.
 */
final class APG_Backup_Admin_Copias {

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( 'admin_post_apg_backup_now', array( __CLASS__, 'backup_now' ) );
		add_action( 'admin_post_apg_backup_cancel', array( __CLASS__, 'cancel' ) );
		add_action( 'admin_post_apg_backup_restore', array( __CLASS__, 'restore' ) );
		add_action( 'admin_post_apg_backup_resync', array( __CLASS__, 'resync' ) );
		add_action( 'wp_ajax_apg_backup_status', array( __CLASS__, 'ajax_status' ) );
	}

	/**
	 * State for the polling of the screen.
	 *
	 * @return void
	 */
	public static function ajax_status() {
		if ( ! apg_backup_puede( 'view' ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( 'apg_backup_admin', 'nonce' );
		// The screen itself moves the job on when nothing else does (no cron, no loopback).
		if ( APG_Backup_Runner::busy() ) {
			$job = APG_Backup_Runner::current();
			if ( $job && ( time() - (int) $job['updated'] > 60 || APG_Backup_Runner::forsaken() ) ) {
				APG_Backup_Runner::step();
			} else {
				APG_Backup_Runner::nudge();
			}
		}
		wp_send_json_success( APG_Backup_Copias::status() );
	}

	/**
	 * Main screen.
	 *
	 * @return void
	 */
	public static function render_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation of the screen.
		$restore = isset( $_GET['restore'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_GET['restore'] ) ) ) : '';
		if ( $restore && apg_backup_puede( 'restore' ) ) {
			self::render_restore( $restore );
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation of the screen.
		$export = isset( $_GET['export'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_GET['export'] ) ) ) : '';
		if ( $export && apg_backup_puede( 'download' ) ) {
			APG_Backup_Admin_Exportar::render_form( $export );
			return;
		}
		// Any destination switched on: what is backed up there is listed and restored, also when it
		// no longer receives new backups.
		$dest = APG_Backup_Destinos::enabled();

		echo '<h2>' . esc_html__( 'Backups', 'apg-backup-suite' ) . '</h2>';
		if ( ! $dest ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'There is no destination yet: add one to start backing up.', 'apg-backup-suite' ) . ' <a href="' . esc_url( APG_Backup_Admin::url( 'destinations' ) ) . '">' . esc_html__( 'Add a destination', 'apg-backup-suite' ) . '</a></p></div>';
		}
		self::render_status_box();
		APG_Backup_Admin_Exportar::render_ready();

		if ( $dest ) {
			self::render_list();
		}
	}

	/**
	 * Box with the job running, the last one, and the buttons to back up now. The screen polls
	 * it (admin.js) while a job runs; Home and Backups show the same box.
	 *
	 * @param bool $buttons Whether to show the buttons to back up now.
	 * @return void
	 */
	public static function render_status_box( $buttons = true ) {
		$dest   = APG_Backup_Destinos::primary();
		$status = APG_Backup_Copias::status();

		echo '<div class="apg-backup-status card"><p class="apg-backup-status-text" role="status"' . ( $status['running'] ? '' : ' hidden' ) . '><span class="spinner is-active"></span> <span class="apg-backup-running">' . esc_html( $status['text'] ) . '</span></p>';
		echo '<p class="apg-backup-last">' . esc_html( $status['last'] ) . '</p>';
		if ( $buttons && apg_backup_puede( 'run' ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="apg-backup-actions">';
			echo APG_Backup_Admin::nonce( 'apg_backup_now' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().
			echo '<input type="hidden" name="action" value="apg_backup_now">';
			foreach ( array(
				'full'  => __( 'Back up now', 'apg-backup-suite' ),
				'files' => __( 'Files only', 'apg-backup-suite' ),
				'db'    => __( 'Database only', 'apg-backup-suite' ),
			) as $what => $label ) {
				echo '<button type="submit" name="what" value="' . esc_attr( $what ) . '" class="button ' . ( 'full' === $what ? 'button-primary' : '' ) . '"' . disabled( ! $dest || $status['blocked'], true, false ) . '>' . esc_html( $label ) . '</button> ';
			}
			echo '</form>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="apg-backup-cancel"' . ( $status['running'] ? '' : ' hidden' ) . '>';
		echo APG_Backup_Admin::nonce( 'apg_backup_cancel' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().
		echo '<input type="hidden" name="action" value="apg_backup_cancel"><button type="submit" class="button-link button-link-delete">' . esc_html__( 'Cancel', 'apg-backup-suite' ) . '</button></form>';
		echo '</div>';
	}

	/**
	 * List of backups: those of every destination, one line per backup.
	 *
	 * @return void
	 */
	private static function render_list() {
		// The repositories of the destinations, opened once so their lists are known here.
		foreach ( APG_Backup_Destinos::enabled() as $target ) {
			if ( '' !== (string) APG_Backup_State::get( 'repo:' . $target['id'], '' ) ) {
				continue;
			}
			try {
				APG_Backup_Destinos::repository( $target, false );
			} catch ( APG_Backup_Error $e ) {
				if ( 'no_repository' !== $e->codigo() ) {
					/* translators: 1: destination, 2: error */
					echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( __( '%1$s: %2$s', 'apg-backup-suite' ), $target['label'], APG_Backup_Admin::error_text( $e->codigo(), $e->getMessage() ) ) ) . '</p></div>';
				}
			}
		}
		require_once APG_BACKUP_PATH . 'includes/clases/class-apg-backup-tabla-copias.php';
		$table = new APG_Backup_Tabla_Copias();
		$table->prepare_items();
		self::render_day();

		echo '<h3>' . esc_html__( 'Backups made', 'apg-backup-suite' ) . '</h3>';
		echo '<div class="apg-backup-activity apg-backup-points">';
		$table->display();
		echo '</div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="apg_backup_resync">';
		echo APG_Backup_Admin::nonce( 'apg_backup_resync' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().
		echo '<p><button type="submit" class="button-link">' . esc_html__( 'Read the list again from the destination', 'apg-backup-suite' ) . '</button></p></form>';
	}

	/**
	 * Backups of a day listed at once; the rest are a link away, in the table.
	 */
	const DEL_DIA = 10;

	/**
	 * Restore a day: a date, and under it the backups of that day or, when there is none (older
	 * ones are kept one a week or a month), the closest before and after.
	 *
	 * @return void
	 */
	private static function render_day() {
		$points = apg_backup_puede( 'restore' ) ? APG_Backup_Copias::points() : array();
		if ( ! $points ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search.
		$day = isset( $_GET['day'] ) && is_string( $_GET['day'] ) ? sanitize_text_field( wp_unslash( $_GET['day'] ) ) : '';
		$day = preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $day : '';

		$oldest = end( $points );
		$base   = is_multisite() ? network_admin_url( 'settings.php' ) : admin_url( 'options-general.php' );
		echo '<h3 id="apg-backup-day-title">' . esc_html__( 'Restore a day', 'apg-backup-suite' ) . '</h3>';
		echo '<form method="get" action="' . esc_url( $base ) . '#apg-backup-day-title" class="apg-backup-day">';
		echo '<input type="hidden" name="page" value="' . esc_attr( APG_Backup_Admin::PAGE ) . '"><input type="hidden" name="tab" value="backups">';
		echo '<label for="apg-backup-day">' . esc_html__( 'Day', 'apg-backup-suite' ) . '</label>';
		echo '<input type="date" id="apg-backup-day" name="day" required value="' . esc_attr( $day ) . '" min="' . esc_attr( wp_date( 'Y-m-d', strtotime( $oldest['created'] ) ) ) . '" max="' . esc_attr( wp_date( 'Y-m-d' ) ) . '" aria-describedby="apg-backup-day-help">';
		echo '<button type="submit" class="button">' . esc_html__( 'Find its backup', 'apg-backup-suite' ) . '</button></form>';
		echo '<p class="description" id="apg-backup-day-help">' . esc_html(
			sprintf(
				/* translators: %s: date of the oldest backup */
				__( 'The oldest backup is of %s. When a day has no backup of its own, you get the closest ones.', 'apg-backup-suite' ),
				wp_date( get_option( 'date_format' ), strtotime( $oldest['created'] ) )
			)
		) . '</p>';
		if ( '' === $day ) {
			return;
		}

		$found = APG_Backup_Copias::around( $points, $day );
		$name  = wp_date( get_option( 'date_format' ), ( new DateTimeImmutable( $day . ' 12:00:00', wp_timezone() ) )->getTimestamp() );
		$line  = function ( array $item, $label ) {
			echo '<li><span><strong>' . esc_html( $label ) . '</strong><br>' . esc_html( APG_Backup_Tabla_Copias::summary( $item ) ) . '</span>';
			echo '<a class="button button-small" href="' . esc_url( APG_Backup_Admin::url( 'backups', array( 'restore' => $item['id'] ) ) ) . '">' . esc_html__( 'Restore…', 'apg-backup-suite' ) . '<span class="screen-reader-text"> ' . esc_html( $label ) . '</span></a></li>';
		};
		echo '<div class="card apg-backup-day-found">';
		if ( $found['day'] ) {
			$total = count( $found['day'] );
			/* translators: %s: date */
			echo '<p>' . esc_html( sprintf( __( 'Backups of %s, the last one of the day first:', 'apg-backup-suite' ), $name ) ) . '</p><ul>';
			foreach ( array_slice( $found['day'], 0, self::DEL_DIA ) as $item ) {
				$line( $item, wp_date( get_option( 'time_format' ), strtotime( $item['created'] ) ) );
			}
			echo '</ul>';
			if ( $total > self::DEL_DIA ) {
				$all = APG_Backup_Admin::url(
					'backups',
					array(
						'from' => $day,
						's_to' => $day,
					)
				);
				/* translators: %d: number of backups */
				echo '<p><a href="' . esc_url( $all ) . '">' . esc_html( sprintf( __( 'See the %d backups of that day', 'apg-backup-suite' ), $total ) ) . '</a></p>';
			}
		} else {
			/* translators: %s: date */
			echo '<p>' . esc_html( sprintf( __( 'No backup of %s is kept. The closest ones:', 'apg-backup-suite' ), $name ) ) . '</p><ul>';
			foreach ( array( 'before', 'after' ) as $side ) {
				if ( $found[ $side ] ) {
					$date = wp_date( APG_Backup_Textos::date_format(), strtotime( $found[ $side ]['created'] ) );
					/* translators: %s: date and time of a backup */
					$line( $found[ $side ], sprintf( 'before' === $side ? __( 'Before: %s', 'apg-backup-suite' ) : __( 'After: %s', 'apg-backup-suite' ), $date ) );
				}
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * Restore screen.
	 *
	 * @param string $id ID of the snapshot.
	 * @return void
	 */
	private static function render_restore( $id ) {
		echo '<h2>' . esc_html__( 'Restore', 'apg-backup-suite' ) . '</h2>';
		echo '<p><a href="' . esc_url( APG_Backup_Admin::url( 'backups' ) ) . '">&larr; ' . esc_html__( 'Every backup', 'apg-backup-suite' ) . '</a></p>';
		try {
			$manifest = APG_Backup_Copias::head_at( $id );
		} catch ( APG_Backup_Error $e ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( APG_Backup_Admin::error_text( $e->codigo(), $e->getMessage() ) ) . '</p></div>';
			return;
		}

		$time = strtotime( $manifest['created'] );
		echo '<p>' . esc_html( sprintf( /* translators: %s: date of the backup */ __( 'Backup of %s. Choose what to put back as it was then; everything else stays as it is now.', 'apg-backup-suite' ), wp_date( APG_Backup_Textos::date_format(), $time ) ) ) . '</p>';
		self::render_sources( $id, $manifest );

		// A backup of another website: restoring its database is a migration.
		$other_site   = APG_Backup_Fuentes::is_other_site( (array) $manifest['source'] );
		$puede_migrar = false;
		if ( $other_site && ! $puede_migrar ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( APG_Backup_Admin::error_text( 'other_site', '' ) ) . '</p></div>';
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="apg-backup-confirm" data-confirm="' . esc_attr__( 'Restore what you selected? A backup of the current state is made first, so it can be undone.', 'apg-backup-suite' ) . '" data-confirm-now="' . esc_attr__( 'Restore what you selected? No backup of the current state is made first, so it cannot be undone.', 'apg-backup-suite' ) . '">';
		echo APG_Backup_Admin::nonce( 'apg_backup_restore' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_nonce_field().
		echo '<input type="hidden" name="action" value="apg_backup_restore"><input type="hidden" name="snapshot" value="' . esc_attr( $id ) . '">';

			self::render_choice_whole();

		echo '<p><label><input type="checkbox" name="safety" value="1" checked> ' . esc_html__( 'Back up the current state first (recommended)', 'apg-backup-suite' ) . '</label></p>';
		submit_button( __( 'Restore', 'apg-backup-suite' ) );
		echo '</form>';
	}

	/**
	 * What to restore, in the free version: the files of the whole website, the whole database
	 * or both.
	 *
	 * @return void
	 */
	private static function render_choice_whole() {
		echo '<h3>' . esc_html__( 'What to restore', 'apg-backup-suite' ) . '</h3><fieldset><legend class="screen-reader-text">' . esc_html__( 'What to restore', 'apg-backup-suite' ) . '</legend>';
		echo '<label><input type="checkbox" name="files[]" value="all" checked> <strong>' . esc_html__( 'All the files of the website', 'apg-backup-suite' ) . '</strong></label><br>';
		echo '<label><input type="checkbox" name="tables[]" value="all" checked> <strong>' . esc_html__( 'The whole database', 'apg-backup-suite' ) . '</strong></label>';
		echo '</fieldset>';
	}


	/**
	 * Where each part of the restore comes from, when the backup chosen does not hold all of
	 * them: the website is shown, and restored, as it was at that moment.
	 *
	 * @param string $id       ID of the backup chosen.
	 * @param array  $manifest What APG_Backup_Copias::head_at() returned.
	 * @return void
	 */
	private static function render_sources( $id, array $manifest ) {
		$labels  = APG_Backup_Destinos::part_labels();
		$sources = isset( $manifest['sources'] ) ? (array) $manifest['sources'] : array();
		$earlier = array();
		foreach ( $labels as $part => $label ) {
			if ( isset( $sources[ $part ] ) && $sources[ $part ] !== $id ) {
				$earlier[ $sources[ $part ] ][] = $label;
			}
		}
		$absent = array_diff_key( $labels, $sources );
		if ( ! $earlier && ! $absent ) {
			return;
		}
		$own = array_intersect_key( $labels, array_flip( array_keys( $sources, $id, true ) ) );
		echo '<div class="notice notice-info inline apg-backup-sources"><p>';
		echo esc_html(
			$own
				/* translators: %s: parts of a backup */
				? sprintf( __( 'This backup holds only: %s. Everything is shown as it was at that moment: the other parts come from the newest earlier backup that holds them.', 'apg-backup-suite' ), implode( ', ', $own ) )
				: __( 'Everything is shown as it was at that moment: each part comes from the newest backup that holds it.', 'apg-backup-suite' )
		);
		echo '</p><ul>';
		$points = APG_Backup_Copias::points();
		foreach ( $earlier as $src => $parts ) {
			$date = isset( $points[ $src ]['created'] ) ? strtotime( $points[ $src ]['created'] ) : false;
			/* translators: 1: parts of a backup, 2: date of the backup it comes from */
			echo '<li>' . esc_html( sprintf( __( '%1$s: from the backup of %2$s', 'apg-backup-suite' ), implode( ', ', $parts ), $date ? wp_date( APG_Backup_Textos::date_format(), $date ) : $src ) ) . '</li>';
		}
		echo '</ul>';
		if ( $absent ) {
			/* translators: %s: parts of a backup */
			echo '<p>' . esc_html( sprintf( __( 'No backup up to that moment holds: %s.', 'apg-backup-suite' ), implode( ', ', $absent ) ) ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Starts a backup now.
	 *
	 * @return void
	 */
	public static function backup_now() {
		self::guard( 'apg_backup_now', 'run' );
		$what = isset( $_POST['what'] ) ? sanitize_key( wp_unslash( $_POST['what'] ) ) : 'full'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$job  = APG_Backup_Copias::start( in_array( $what, array( 'full', 'files', 'db' ), true ) ? $what : 'full', 'manual' );
		self::back( is_wp_error( $job ) ? $job->get_error_code() : 'started' );
	}

	/**
	 * Cancels the job.
	 *
	 * @return void
	 */
	public static function cancel() {
		// The permission of the job running: a restore is cancelled by who may restore, and so on.
		$job = APG_Backup_Runner::current();
		self::guard( 'apg_backup_cancel', self::permission_of( $job ? (string) $job['type'] : 'backup' ) );
		if ( $job ) {
			APG_Backup_Runner::cancel( (string) $job['id'] ); // That job only, never one started meanwhile.
		}
		self::back( 'cancelled' );
	}

	/**
	 * Permission that starts (and so cancels) a type of job: make (backups and their tests),
	 * restore, download (exports); the rest (imports, conversions, stagings) is of the
	 * administrators.
	 *
	 * @param string $type Type of job.
	 * @return string view, run, restore, download or settings.
	 */
	public static function permission_of( $type ) {
		$map = array(
			'backup'  => 'run',
			'verify'  => 'run',
			'restore' => 'restore',
			'updraft' => 'restore',
			'export'  => 'download',
		);
		return isset( $map[ $type ] ) ? $map[ $type ] : 'settings';
	}

	/**
	 * Starts a restore.
	 *
	 * @return void
	 */
	public static function restore() {
		self::guard( 'apg_backup_restore', 'restore' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$snapshot = isset( $_POST['snapshot'] ) ? sanitize_text_field( wp_unslash( $_POST['snapshot'] ) ) : '';
		$files    = isset( $_POST['files'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['files'] ) ) : array();
		$tables   = isset( $_POST['tables'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['tables'] ) ) : array();
		$safety   = ! empty( $_POST['safety'] );
		// The free version restores the whole website, its whole database or both.
		$whole     = true;
		$anonymize = false;
		// phpcs:enable
		if ( $whole ) {
			$files  = array_values( array_intersect( $files, array( 'all' ) ) );
			$tables = array_values( array_intersect( $tables, array( 'all' ) ) );
		}
		$job = APG_Backup_Restauracion::start_at( $snapshot, array_unique( $files ), array_unique( $tables ), $safety, $anonymize );
		self::back( is_wp_error( $job ) ? $job->get_error_code() : ( $safety ? 'restore_started' : 'restore_started_now' ) );
	}

	/**
	 * Reads the list of backups again from the destination (after moving the website, or when
	 * the destination holds backups made from another installation of this website).
	 *
	 * @return void
	 */
	public static function resync() {
		self::guard( 'apg_backup_resync', 'view' );
		$error = '';
		foreach ( APG_Backup_Destinos::all() as $dest ) {
			try {
				$repo = APG_Backup_Destinos::repository( $dest, false );
				APG_Backup_State::set( 'snapshots:' . $repo->id(), array() );
				foreach ( $repo->snapshots() as $id ) {
					try {
						APG_Backup_Copias::remember( $repo->id(), APG_Backup_Copias::head( $repo, $id ) );
					} catch ( APG_Backup_Error $e ) {
						if ( 'corrupt_snapshot' !== $e->codigo() ) {
							throw $e;
						}
					}
				}
			} catch ( APG_Backup_Error $e ) {
				if ( 'no_repository' !== $e->codigo() ) {
					$error = $e->codigo();
				}
			}
		}
		self::back( '' === $error ? 'resynced' : $error );
	}

	/**
	 * Checks permission and nonce of an action.
	 *
	 * @param string $action Action.
	 * @return void
	 */
	private static function guard( $action, $what = 'settings' ) {
		if ( ! ( 'settings' === $what ? current_user_can( apg_backup_capacidad() ) : apg_backup_puede( $what ) ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'apg-backup-suite' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Back to the main screen.
	 *
	 * @param string $msg Code of the message.
	 * @return void
	 */
	private static function back( $msg ) {
		APG_Backup_Admin::redirect( 'backups', $msg );
	}
}
