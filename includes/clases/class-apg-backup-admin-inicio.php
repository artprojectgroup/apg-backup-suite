<?php
/**
 * Home screen.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * The state of the backups at a glance: whether everything is right (the same checks as Site
 * Health), the last and the next backup, what is kept, every destination with the space it
 * holds and its last check, and the latest warnings. Only what is noted here is read: no
 * destination is asked, so the screen opens at once whatever the destinations.
 */
final class APG_Backup_Admin_Inicio {

	/**
	 * Registers the widget of the dashboard: on the dashboard of a single website, and on the
	 * one of the network (a backup holds every site, so no site dashboard shows it).
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( is_multisite() ? 'wp_network_dashboard_setup' : 'wp_dashboard_setup', array( __CLASS__, 'add_widget' ) );
	}

	/**
	 * Adds the widget for whoever may see the backups.
	 *
	 * @return void
	 */
	public static function add_widget() {
		if ( ! apg_backup_puede( 'view' ) ) {
			return;
		}
		wp_add_dashboard_widget( 'apg_backup_widget', __( 'APG Backup Suite', 'apg-backup-suite' ), array( __CLASS__, 'render_widget' ) );
		wp_add_inline_style( 'dashboard', '#apg_backup_widget .apg-backup-widget-status{display:flex;gap:8px;align-items:flex-start;margin-top:0}#apg_backup_widget .apg-backup-widget-status .dashicons{flex:none}#apg_backup_widget .is-good .dashicons{color:#00a32a}#apg_backup_widget .is-recommended .dashicons{color:#dba617}#apg_backup_widget .is-critical .dashicons{color:#d63638}#apg_backup_widget dl{display:grid;grid-template-columns:auto 1fr;gap:4px 12px;margin:12px 0}#apg_backup_widget dt{font-weight:600}#apg_backup_widget dd{margin:0}#apg_backup_widget .apg-backup-widget-issues{margin:0 0 0 30px;list-style:disc}#apg_backup_widget .apg-backup-widget-running .spinner{float:none;margin:0 4px 0 0}#apg_backup_widget .apg-backup-widget-links{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:0}' );
	}

	/**
	 * The widget: whether the backups are right, the last and the next backup, and the way to
	 * the screens. Only what is noted here is read, as on Home, so the dashboard opens at once.
	 *
	 * @return void
	 */
	public static function render_widget() {
		list( $worst, $issues ) = self::issues();
		echo '<div class="apg-backup-widget">';
		if ( ! $issues ) {
			echo '<p class="apg-backup-widget-status is-good"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><strong>' . esc_html__( 'Your backups are up to date.', 'apg-backup-suite' ) . '</strong></p>';
		} else {
			echo '<p class="apg-backup-widget-status is-' . esc_attr( $worst ) . '"><span class="dashicons dashicons-' . ( 'critical' === $worst ? 'dismiss' : 'warning' ) . '" aria-hidden="true"></span><strong>' . esc_html__( 'Your backups need your attention.', 'apg-backup-suite' ) . '</strong></p><ul class="apg-backup-widget-issues">';
			foreach ( $issues as $issue ) {
				echo '<li>';
				if ( '' !== $issue['tab'] ) {
					echo '<a href="' . esc_url( APG_Backup_Admin::url( $issue['tab'] ) ) . '">' . esc_html( $issue['label'] ) . '</a>';
				} else {
					echo esc_html( $issue['label'] );
				}
				echo '</li>';
			}
			echo '</ul>';
		}

		$job = APG_Backup_Runner::busy() ? APG_Backup_Runner::current() : null;
		if ( $job ) {
			$texts = array(
				'backup'  => __( 'A backup is running.', 'apg-backup-suite' ),
				'restore' => __( 'A restore is running.', 'apg-backup-suite' ),
			);
			$type  = isset( $job['type'] ) ? (string) $job['type'] : '';
			echo '<p class="apg-backup-widget-running"><span class="spinner is-active" aria-hidden="true"></span>' . esc_html( isset( $texts[ $type ] ) ? $texts[ $type ] : __( 'A task is running.', 'apg-backup-suite' ) ) . '</p>';
		}

		$points = APG_Backup_Copias::points();
		$last   = $points ? reset( $points ) : null;
		echo '<dl><dt>' . esc_html__( 'Last backup', 'apg-backup-suite' ) . '</dt><dd>';
		if ( $last ) {
			$time = strtotime( $last['created'] );
			/* translators: 1: time ago, 2: date and time */
			echo esc_html( sprintf( __( '%1$s ago (%2$s)', 'apg-backup-suite' ), human_time_diff( $time ), wp_date( APG_Backup_Textos::date_format(), $time ) ) );
		} else {
			echo esc_html__( 'None yet', 'apg-backup-suite' );
		}
		echo '</dd>';
		list( $next ) = self::next_backups();
		foreach ( $next as $label => $text ) {
			/* translators: %s: Files, Database, After changes or the name of a destination */
			echo '<dt>' . esc_html( sprintf( __( 'Next: %s', 'apg-backup-suite' ), $label ) ) . '</dt><dd>' . esc_html( $text ) . '</dd>';
		}
		echo '</dl><p class="apg-backup-widget-links"><a class="button button-primary" href="' . esc_url( APG_Backup_Admin::url( 'backups' ) ) . '">' . esc_html__( 'Backups', 'apg-backup-suite' ) . '</a><a href="' . esc_url( APG_Backup_Admin::url( 'home' ) ) . '">' . esc_html__( 'Home', 'apg-backup-suite' ) . '</a></p></div>';
	}

	/**
	 * What needs attention: the worst status and the checks that are not right.
	 *
	 * @return array [ good|recommended|critical, checks ].
	 */
	public static function issues() {
		$issues = array();
		$worst  = 'good';
		foreach ( APG_Backup_Health::checks() as $check ) {
			if ( 'good' === $check['status'] ) {
				continue;
			}
			$worst    = 'critical' === $check['status'] || 'critical' === $worst ? 'critical' : 'recommended';
			$issues[] = $check;
		}
		return array( $worst, $issues );
	}

	/**
	 * Outputs the screen.
	 *
	 * @return void
	 */
	public static function render_tab() {
		echo '<h2>' . esc_html__( 'Home', 'apg-backup-suite' ) . '</h2>';
		if ( APG_Backup_Admin_Asistente::pending() ) {
			APG_Backup_Admin_Asistente::render_offer();
		}
		self::render_health();
		APG_Backup_Tablas::render();
		APG_Backup_Admin_Copias::render_status_box();

		$points = APG_Backup_Copias::points();
		echo '<div class="apg-backup-cards">';
		self::card_last( $points );
		self::card_next();
		self::card_kept( $points );
		echo '</div>';
		self::render_destinations();
		self::render_recent();
	}

	/**
	 * What needs attention, or that everything is right.
	 *
	 * @return void
	 */
	private static function render_health() {
		list( $worst, $issues ) = self::issues();
		if ( ! $issues ) {
			echo '<div class="apg-backup-health is-good" role="status"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><p><strong>' . esc_html__( 'Your backups are up to date.', 'apg-backup-suite' ) . '</strong> ' . esc_html__( 'There is a destination and a recent backup.', 'apg-backup-suite' ) . '</p></div>';
			return;
		}
		echo '<div class="apg-backup-health is-' . esc_attr( $worst ) . '" role="alert"><span class="dashicons dashicons-' . ( 'critical' === $worst ? 'dismiss' : 'warning' ) . '" aria-hidden="true"></span><div><p><strong>' . esc_html__( 'Your backups need your attention.', 'apg-backup-suite' ) . '</strong></p><ul>';
		foreach ( $issues as $issue ) {
			echo '<li><strong>' . esc_html( $issue['label'] ) . ':</strong> ' . esc_html( $issue['description'] );
			if ( '' !== $issue['tab'] ) {
				echo ' <a href="' . esc_url( APG_Backup_Admin::url( $issue['tab'] ) ) . '">' . esc_html__( 'Open', 'apg-backup-suite' ) . '<span class="screen-reader-text"> ' . esc_html( $issue['label'] ) . '</span></a>';
			}
			echo '</li>';
		}
		echo '</ul></div></div>';
	}

	/**
	 * Card of the last backup.
	 *
	 * @param array $points Backups.
	 * @return void
	 */
	private static function card_last( array $points ) {
		echo '<section class="apg-backup-card" aria-labelledby="apg-backup-card-last"><h3 id="apg-backup-card-last">' . esc_html__( 'Last backup', 'apg-backup-suite' ) . '</h3>';
		$last = $points ? reset( $points ) : null;
		if ( ! $last ) {
			echo '<p class="apg-backup-big">' . esc_html__( 'None yet', 'apg-backup-suite' ) . '</p><p>' . esc_html__( 'Make the first one with the button above: the next ones only copy what changed.', 'apg-backup-suite' ) . '</p></section>';
			return;
		}
		$time = strtotime( $last['created'] );
		/* translators: %s: time ago */
		echo '<p class="apg-backup-big">' . esc_html( sprintf( __( '%s ago', 'apg-backup-suite' ), human_time_diff( $time ) ) ) . '</p>';
		echo '<p>' . esc_html( wp_date( APG_Backup_Textos::date_format(), $time ) ) . '</p>';
		$labels = APG_Backup_Destinos::part_labels();
		$parts  = array_intersect_key( $labels, array_flip( (array) $last['parts'] ) );
		echo '<p>' . esc_html( count( $parts ) === count( $labels ) ? __( 'The whole website', 'apg-backup-suite' ) : implode( ', ', $parts ) ) . '</p>';
		/* translators: %s: size */
		echo '<p class="description">' . esc_html( sprintf( __( '%s of new data', 'apg-backup-suite' ), size_format( (int) $last['stats']['bytes_new'], 1 ) ) ) . '</p>';
		echo '</section>';
	}

	/**
	 * Card of the next scheduled backups.
	 *
	 * @return void
	 */
	private static function card_next() {
		echo '<section class="apg-backup-card" aria-labelledby="apg-backup-card-next"><h3 id="apg-backup-card-next">' . esc_html__( 'Next backup', 'apg-backup-suite' ) . '</h3>';
		list( $next, $all_manual ) = self::next_backups();
		echo '<p class="apg-backup-big">' . esc_html( $all_manual ? __( 'Not scheduled', 'apg-backup-suite' ) : __( 'Scheduled', 'apg-backup-suite' ) ) . '</p><dl class="apg-backup-details">';
		foreach ( $next as $label => $text ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $text ) . '</dd>';
		}
		echo '</dl><p><a href="' . esc_url( APG_Backup_Admin::url( 'schedule' ) ) . '">' . esc_html__( 'Change the schedule', 'apg-backup-suite' ) . '</a></p></section>';
	}

	/**
	 * When the next backups are: of the files, of the database and after changes.
	 *
	 * @return array [ label => text, whether nothing is scheduled ].
	 */
	public static function next_backups() {
		$next = array();
		foreach ( array(
			'files' => __( 'Files', 'apg-backup-suite' ),
			'db'    => __( 'Database', 'apg-backup-suite' ),
		) as $part => $label ) {
			$when = APG_Backup_Programador::next_of( $part );
			if ( null === $when ) {
				$next[ $label ] = __( 'only by hand', 'apg-backup-suite' );
				continue;
			}
			$when           = APG_Backup_Programador::in_hours( $when );
			$next[ $label ] = $when <= time()
				? __( 'as soon as possible', 'apg-backup-suite' )
				/* translators: 1: date and time, 2: time from now */
				: sprintf( __( '%1$s (in %2$s)', 'apg-backup-suite' ), wp_date( APG_Backup_Textos::date_format(), $when ), human_time_diff( $when ) );
		}
		$all_manual = 2 === count( array_keys( $next, __( 'only by hand', 'apg-backup-suite' ), true ) );
		return array( $next, $all_manual );
	}

	/**
	 * Card of the backups kept.
	 *
	 * @param array $points Backups.
	 * @return void
	 */
	private static function card_kept( array $points ) {
		echo '<section class="apg-backup-card" aria-labelledby="apg-backup-card-kept"><h3 id="apg-backup-card-kept">' . esc_html__( 'Backups kept', 'apg-backup-suite' ) . '</h3>';
		echo '<p class="apg-backup-big">' . esc_html( number_format_i18n( count( $points ) ) ) . '</p>';
		if ( $points ) {
			$oldest = end( $points );
			$kept   = count( wp_list_filter( $points, array( 'kept' => true ) ) );
			/* translators: %s: date */
			echo '<p>' . esc_html( sprintf( __( 'The oldest one is from %s.', 'apg-backup-suite' ), wp_date( get_option( 'date_format' ), strtotime( $oldest['created'] ) ) ) ) . '</p>';
			if ( $kept ) {
				/* translators: %s: number of backups */
				echo '<p>' . esc_html( sprintf( _n( '%s kept forever.', '%s kept forever.', $kept, 'apg-backup-suite' ), number_format_i18n( $kept ) ) ) . '</p>';
			}
		}
		echo '<p><a href="' . esc_url( APG_Backup_Admin::url( 'backups' ) ) . '">' . esc_html__( 'See and restore the backups', 'apg-backup-suite' ) . '</a></p></section>';
	}


	/**
	 * Destinations, with the space their backups take and their last check.
	 *
	 * @return void
	 */
	private static function render_destinations() {
		echo '<h3>' . esc_html__( 'Destinations', 'apg-backup-suite' ) . '</h3>';
		$all = APG_Backup_Destinos::all();
		if ( ! $all ) {
			echo '<p class="description">' . esc_html__( 'There is no destination yet.', 'apg-backup-suite' ) . ' <a href="' . esc_url( APG_Backup_Admin::url( 'destinations' ) ) . '">' . esc_html__( 'Add a destination', 'apg-backup-suite' ) . '</a></p>';
			return;
		}
		$types  = APG_Backup_Destinos::types();
		$labels = APG_Backup_Destinos::part_labels();
		echo '<table class="widefat striped apg-backup-responsive"><caption class="screen-reader-text">' . esc_html__( 'Destinations', 'apg-backup-suite' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Name', 'apg-backup-suite' ) . '</th><th scope="col">' . esc_html__( 'Receives', 'apg-backup-suite' ) . '</th><th scope="col">' . esc_html__( 'Space used', 'apg-backup-suite' ) . '</th><th scope="col">' . esc_html__( 'Last check', 'apg-backup-suite' ) . '</th></tr></thead><tbody>';
		$free = 0;
		foreach ( $all as $dest ) {
			$repo = (string) APG_Backup_State::get( 'repo:' . $dest['id'], '' );
			// The last backup (the mirror) and the older versions kept in history/.
			$space = '' === $repo ? array( 0, 0 ) : APG_Backup_Catalogo::space( $repo );
			$free += $space[0] + $space[1] ? APG_Backup_Regenerables::space( $repo ) : 0;
			$parts = APG_Backup_Destinos::parts( $dest );
			$check = '' === $repo ? null : APG_Backup_State::get( 'verified:' . $repo );
			$type  = isset( $types[ $dest['type'] ] ) ? $types[ $dest['type'] ]['label'] : $dest['type'];
			echo '<tr><td><strong>' . esc_html( $dest['label'] ) . '</strong><br><span class="description">' . esc_html( $type ) . ( empty( $dest['enabled'] ) ? ' — ' . esc_html__( 'switched off', 'apg-backup-suite' ) : '' ) . '</span></td>';
			echo '<td data-label="' . esc_attr__( 'Receives', 'apg-backup-suite' ) . '">' . esc_html( count( $parts ) === count( $labels ) ? __( 'Everything', 'apg-backup-suite' ) : implode( ', ', array_intersect_key( $labels, array_flip( $parts ) ) ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Space used', 'apg-backup-suite' ) . '">' . esc_html( $space[0] + $space[1] ? size_format( $space[0] + $space[1], 1 ) : '—' );
			if ( $space[1] ) {
				/* translators: 1: size of the last backup, 2: size of the older versions */
				echo '<br><span class="description">' . esc_html( sprintf( __( '%1$s last backup, %2$s history', 'apg-backup-suite' ), size_format( $space[0], 1 ), size_format( $space[1], 1 ) ) ) . '</span>';
			}
			echo '</td><td data-label="' . esc_attr__( 'Last check', 'apg-backup-suite' ) . '">';
			if ( is_array( $check ) && isset( $check[0] ) ) {
				$bad = ! empty( $check[1] ) || ! empty( $check[2] );
				echo '<span class="apg-backup-badge apg-backup-badge-' . ( $bad ? 'error' : 'info' ) . '">' . esc_html( $bad ? __( 'Damaged', 'apg-backup-suite' ) : __( 'Whole', 'apg-backup-suite' ) ) . '</span> ';
				/* translators: %s: time ago */
				echo esc_html( sprintf( __( '%s ago', 'apg-backup-suite' ), human_time_diff( (int) $check[0] ) ) );
			} else {
				echo '<span class="description">' . esc_html__( 'Not checked yet', 'apg-backup-suite' ) . '</span>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $free >= MB_IN_BYTES && current_user_can( apg_backup_capacidad() ) ) {
			self::render_free( $free );
		}
	}

	/**
	 * The button that frees what the files made again by themselves take on the destinations.
	 *
	 * @param int $bytes What they take.
	 * @return void
	 */
	private static function render_free( $bytes ) {
		$size = size_format( $bytes, 1 );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="apg-backup-confirm apg-backup-action-row apg-backup-free" data-confirm="' . esc_attr__( 'Free this space? Those files are deleted from the destinations and cannot be recovered. No backup is deleted, and all of them can still be restored.', 'apg-backup-suite' ) . '">';
		echo '<input type="hidden" name="action" value="apg_backup_free">';
		wp_nonce_field( 'apg_backup_free' );
		/* translators: %s: size */
		echo '<p class="description">' . esc_html( sprintf( __( '%s are files that are made again by themselves (styles, scripts, downloaded data and error logs). New backups leave them out; those already stored go as their backups expire, or now.', 'apg-backup-suite' ), $size ) ) . '</p>';
		/* translators: %s: size */
		$label = sprintf( __( 'Free %s', 'apg-backup-suite' ), $size );
		$job   = APG_Backup_Runner::busy() ? APG_Backup_Runner::current() : null;
		$note  = '';
		if ( $job && 'free' === $job['type'] ) {
			$note = __( 'The space is being freed now: its progress is at the top of this screen.', 'apg-backup-suite' );
		} elseif ( APG_Backup_Regenerables::queued() ) {
			$note = __( 'It will start by itself when the task running now ends.', 'apg-backup-suite' );
		} elseif ( $job ) {
			$note = __( 'Another task is running: this one will start when it ends.', 'apg-backup-suite' );
		}
		$off = ( $job && 'free' === $job['type'] ) || APG_Backup_Regenerables::queued();
		echo '<p class="submit"><button type="submit" class="button"' . disabled( $off, true, false ) . ( $note ? ' aria-describedby="apg-backup-free-note"' : '' ) . '>' . esc_html( $label ) . '</button>';
		if ( $note ) {
			echo ' <span class="description" id="apg-backup-free-note">' . esc_html( $note ) . '</span>';
		}
		echo '</p></form>';
	}

	/**
	 * The latest warnings and errors.
	 *
	 * @return void
	 */
	private static function render_recent() {
		$rows = APG_Backup_Log::query(
			array(
				'level'    => 'warning',
				'per_page' => 3,
			)
		)['rows'];
		$rows = array_merge(
			$rows,
			APG_Backup_Log::query(
				array(
					'level'    => 'error',
					'per_page' => 3,
				)
			)['rows']
		);
		usort(
			$rows,
			function ( $a, $b ) {
				return (int) $b->id - (int) $a->id;
			}
		);
		$rows = array_slice( $rows, 0, 5 );
		echo '<h3>' . esc_html__( 'Latest warnings', 'apg-backup-suite' ) . '</h3>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No warnings or errors.', 'apg-backup-suite' ) . '</p>';
			return;
		}
		echo '<ul class="apg-backup-recent">';
		foreach ( $rows as $row ) {
			$context = json_decode( (string) $row->context, true );
			echo '<li><span class="apg-backup-badge apg-backup-badge-' . esc_attr( $row->level ) . '">' . esc_html( 'error' === $row->level ? __( 'Error', 'apg-backup-suite' ) : __( 'Warning', 'apg-backup-suite' ) ) . '</span> ';
			/* translators: %s: time ago */
			echo '<span class="description">' . esc_html( sprintf( __( '%s ago', 'apg-backup-suite' ), human_time_diff( strtotime( $row->created . ' UTC' ) ) ) ) . '</span> ';
			echo esc_html( APG_Backup_Textos::log_message( (string) $row->message, is_array( $context ) ? $context : array() ) ) . '</li>';
		}
		echo '</ul><p><a href="' . esc_url( APG_Backup_Admin::url( 'activity', array( 'level' => 'warning' ) ) ) . '">' . esc_html__( 'See all the activity', 'apg-backup-suite' ) . '</a></p>';
	}
}
