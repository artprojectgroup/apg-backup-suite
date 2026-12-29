<?php
/**
 * Reports by e-mail.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * After every backup or restore, as the settings say (never, only when something fails, always),
 * an e-mail with what was done: content, how much was read and how much was new, the pieces of
 * the database that changed, the ID of the snapshot and the warnings and errors of the run.
 */
final class APG_Backup_Informes {

	/**
	 * Last failure told by e-mail: its reason and when.
	 */
	const OPTION_FAILURE = 'apg_backup_fallo_avisado';

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( 'apg_backup_trabajo_terminado', array( __CLASS__, 'send' ) );
	}

	/**
	 * A row of the activity in one line, in the language of the e-mail. What the destination or
	 * the server answered is kept as it came, after it.
	 *
	 * @param object $row Row.
	 * @return string
	 */
	private static function log_line( $row ) {
		$context = json_decode( (string) $row->context, true );
		$context = is_array( $context ) ? $context : array();
		$text    = APG_Backup_Textos::log_message( (string) $row->message, $context );
		if ( ! empty( $context['code'] ) && $text !== $row->message ) {
			$text .= ' [' . $row->message . ']';
		}
		unset( $context['code'] );
		$data = array();
		foreach ( APG_Backup_Textos::log_details( $context ) as $label => $value ) {
			$data[] = $label . ': ' . $value;
		}
		return $text . ( $data ? ' (' . implode( '; ', $data ) . ')' : '' );
	}

	/**
	 * Switches to the language of who receives the e-mails, when it is a user of the website who
	 * chose one: a website in another language wrote to its administrator in that one.
	 *
	 * @return bool Whether it switched: then restore_previous_locale() after it.
	 */
	private static function speak() {
		$to     = APG_Backup_Settings::get( 'report_email' );
		$to     = trim( current( explode( ',', $to ? $to : (string) get_site_option( 'admin_email' ) ) ) );
		$user   = is_email( $to ) ? get_user_by( 'email', $to ) : false;
		$locale = $user ? (string) $user->locale : '';
		return '' !== $locale && determine_locale() !== $locale && switch_to_locale( $locale );
	}

	/**
	 * Sends the report of a job, if it has to, in the language of who receives it.
	 *
	 * @param array $job Job.
	 * @return bool Whether an e-mail was sent.
	 */
	public static function send( array $job ) {
		$switched = self::speak();
		try {
			return self::report( $job );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Whether a job is one that starts again on its own after failing: every backup but those
	 * asked for by hand or made before an update, whose result somebody is waiting for.
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	private static function repeats( array $job ) {
		$reason = isset( $job['state']['reason'] ) ? $job['state']['reason'] : '';
		return 'backup' === $job['type'] && in_array( $reason, array( 'scheduled', 'changes' ), true );
	}

	/**
	 * Whether this same failure was already told in the last day, and notes it if not. A backup
	 * that is due starts again as soon as it fails: on a real site, the same e-mail came every
	 * two hours, day and night. Another reason is told at once, and so is the first failure after
	 * a backup that ends well.
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	private static function told( array $job ) {
		$key  = md5( (string) $job['error'] );
		$last = (array) get_site_option( self::OPTION_FAILURE, array() );
		if ( isset( $last[0], $last[1] ) && $key === $last[0] && time() - (int) $last[1] < DAY_IN_SECONDS ) {
			return true;
		}
		update_site_option( self::OPTION_FAILURE, array( $key, time() ) );
		return false;
	}

	/**
	 * Writes and sends the report of a job, if it has to.
	 *
	 * @param array $job Job.
	 * @return bool Whether an e-mail was sent.
	 */
	private static function report( array $job ) {
		if ( 'backup' === $job['type'] && 'done' === $job['status'] ) {
			update_site_option( 'apg_backup_ultima_ok', time() );
			if ( empty( $job['state']['stats']['damaged'] ) ) {
				delete_site_option( self::OPTION_FAILURE );
			}
		}
		if ( in_array( $job['type'], array( 'export', 'free' ), true ) ) {
			return false; // Asked for on the screen, and shown there.
		}
		$when = APG_Backup_Settings::get( 'report_on' );
		// A backup with a damaged table ends well, and is not one more: the website lost rows, or its
		// database stopped. Told as a failure is, and the same tables once a day at most.
		$stats  = isset( $job['state']['stats'] ) ? (array) $job['state']['stats'] : array();
		$tables = array();
		if ( 'done' === $job['status'] && 'backup' === $job['type'] ) {
			// The ones WPOptimizing found were already told by it; their repair was not.
			$others = (array) apply_filters( 'wpoptimizing_tablas_danadas', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of WPOptimizing.
			foreach ( empty( $stats['repaired'] ) ? array() : (array) $stats['repaired'] as $table ) {
				$tables[] = 'repaired ' . $table;
			}
			foreach ( empty( $stats['damaged'] ) ? array() : (array) $stats['damaged'] as $table ) {
				if ( ! isset( $others[ $table ] ) ) {
					$tables[] = 'damaged ' . $table;
				}
			}
		}
		if ( 'never' === $when || ( 'errors' === $when && 'failed' !== $job['status'] && ! $tables ) || 'cancelled' === $job['status'] ) {
			return false;
		}
		if ( 'errors' === $when && $tables && self::told( array( 'error' => implode( ',', $tables ) ) ) ) {
			return false;
		}

		$repeats = 'failed' === $job['status'] && self::repeats( $job );
		if ( $repeats && self::told( $job ) ) {
			return false;
		}

		$site    = wp_parse_url( network_home_url(), PHP_URL_HOST );
		$restore = in_array( $job['type'], array( 'restore', 'updraft', 'import' ), true );
		$test    = 'verify' === $job['type'];
		$failed  = 'failed' === $job['status'];
		if ( $test ) {
			$what = $failed ? __( 'Restore test failed: a backup cannot be restored whole', 'apg-backup-suite' ) : __( 'Restore test passed', 'apg-backup-suite' );
		} elseif ( $restore ) {
			$what = $failed ? __( 'Restore failed', 'apg-backup-suite' ) : __( 'Restore finished', 'apg-backup-suite' );
		} else {
			$what = $failed ? __( 'Backup failed', 'apg-backup-suite' ) : __( 'Backup finished', 'apg-backup-suite' );
			if ( ! empty( $stats['damaged'] ) ) {
				$what = __( 'Backup finished, but a table of the database is damaged', 'apg-backup-suite' );
			} elseif ( ! empty( $stats['repaired'] ) ) {
				$what = __( 'Backup finished, and a damaged table was repaired', 'apg-backup-suite' );
			}
		}
		$subject = sprintf(
			/* translators: 1: website, 2: what happened */
			__( '[%1$s] %2$s', 'apg-backup-suite' ),
			$site,
			$what
		);

		$s       = isset( $job['state']['stats'] ) ? $job['state']['stats'] : array();
		$lines   = array();
		$lines[] = sprintf( /* translators: %s: address */ __( 'Website: %s', 'apg-backup-suite' ), network_home_url() );
		$lines[] = sprintf( /* translators: %s: date */ __( 'Started: %s', 'apg-backup-suite' ), wp_date( 'Y-m-d H:i:s', (int) $job['started'] ) );
		$lines[] = sprintf( /* translators: %s: duration */ __( 'Duration: %s', 'apg-backup-suite' ), human_time_diff( (int) $job['started'], (int) ( isset( $job['finished'] ) ? $job['finished'] : time() ) ) );
		if ( ! empty( $job['state']['run'] ) ) {
			$lines[] = sprintf( /* translators: %s: ID */ __( 'Backup ID: %s', 'apg-backup-suite' ), $job['state']['run'] );
		}
		if ( $failed ) {
			$lines[] = '';
			$lines[] = __( 'Error:', 'apg-backup-suite' ) . ' ' . APG_Backup_Textos::failure( $job['error'] );
			$causes  = APG_Backup_Diagnostico::causes( array( isset( $job['state']['run'] ) ? $job['state']['run'] : '', $job['id'] ), (string) $job['error'] );
			if ( $causes ) {
				$lines[] = '';
				$lines[] = __( 'What it may be, and what to do:', 'apg-backup-suite' );
				foreach ( $causes as $cause ) {
					$lines[] = '- ' . $cause[0] . ' ' . $cause[1];
				}
			}
			if ( $repeats ) {
				$lines[] = '';
				$lines[] = __( 'The backup is tried again on its own. While it fails for this same reason, this notice comes once a day.', 'apg-backup-suite' );
			}
		}
		if ( ! empty( $s['repaired'] ) || ! empty( $s['damaged'] ) ) {
			$lines[] = '';
			foreach ( empty( $s['damaged'] ) ? array() : (array) $s['damaged'] as $table ) {
				$lines[] = '- ' . $table . ': ' . APG_Backup_Tablas::why_text( APG_Backup_Tablas::why_bad( $table ) );
			}
		}
		if ( ! $restore && ! $test && $s ) {
			$lines[] = '';
			if ( 'db' !== ( isset( $job['state']['what'] ) ? $job['state']['what'] : '' ) ) {
				$lines[] = sprintf( /* translators: 1: files, 2: size */ __( 'Files in the backup: %1$s (%2$s)', 'apg-backup-suite' ), number_format_i18n( (int) $s['files'] ), size_format( (int) $s['bytes'] ) );
				$lines[] = sprintf( /* translators: 1: files, 2: size */ __( 'Files read because they changed: %1$s (%2$s)', 'apg-backup-suite' ), number_format_i18n( (int) $s['files_read'] ), size_format( (int) $s['bytes_read'] ) );
			}
			if ( ! empty( $s['big'] ) ) {
				/* translators: 1: files, 2: size in MB */
				$lines[] = sprintf( __( 'Files left out because they are bigger than %2$d MB: %1$s (listed in the activity)', 'apg-backup-suite' ), number_format_i18n( (int) $s['big'] ), (int) APG_Backup_Settings::get( 'max_file_mb' ) );
			}
			$lines[] = sprintf( /* translators: %d: tables */ __( 'Tables: %d', 'apg-backup-suite' ), (int) $s['tables'] );
			$lines[] = sprintf( /* translators: %d: blocks */ __( 'Blocks of tables that changed: %d', 'apg-backup-suite' ), (int) $s['chunks_new'] );
			if ( ! empty( $s['moved'] ) ) {
				$lines[] = sprintf( /* translators: %s: number of files */ __( 'Older versions moved to the history: %s', 'apg-backup-suite' ), number_format_i18n( (int) $s['moved'] ) );
			}
			$lines[] = sprintf( /* translators: %s: size */ __( 'New data sent: %s', 'apg-backup-suite' ), size_format( (int) $s['bytes_new'] ) );
		}
		if ( 'restore' === $job['type'] && $s ) {
			$lines[] = '';
			$lines[] = sprintf( /* translators: 1: written, 2: equal, 3: deleted */ __( 'Files: %1$d written, %2$d already equal, %3$d deleted', 'apg-backup-suite' ), (int) $s['files_written'], (int) $s['files_same'], (int) $s['files_deleted'] );
			$lines[] = sprintf( /* translators: 1: written, 2: equal */ __( 'Tables: %1$d restored, %2$d already equal', 'apg-backup-suite' ), (int) $s['tables_written'], (int) $s['tables_same'] );
		}

		if ( in_array( $job['type'], array( 'restore', 'import', 'updraft' ), true ) && ! empty( $s['refused'] ) ) {
			/* translators: %s: number of files */
			$lines[] = sprintf( __( 'Files not written because a filter refused them: %s (listed in the activity)', 'apg-backup-suite' ), number_format_i18n( (int) $s['refused'] ) );
		}

		$rows = APG_Backup_Log::rows(
			array(
				'run'   => ! empty( $job['state']['run'] ) ? $job['state']['run'] : $job['id'],
				'level' => 'warning',
				'limit' => 20,
			)
		);
		$rows = array_merge(
			$rows,
			APG_Backup_Log::rows(
				array(
					'run'   => $job['id'],
					'level' => 'warning',
					'limit' => 20,
				)
			)
		);
		if ( $rows ) {
			$lines[] = '';
			$lines[] = __( 'Warnings and errors:', 'apg-backup-suite' );
			foreach ( $rows as $row ) {
				$lines[] = '- ' . self::redact( self::log_line( $row ) );
			}
		}

		$attach = array();

		$lines[] = '';
		$lines[] = APG_Backup_Textos::url_backups();

		$sent = self::mail( $subject, $lines, $attach );
		foreach ( $attach as $file ) {
			wp_delete_file( $file );
		}
		return $sent;
	}


	/**
	 * Takes out of a text what must never leave the website in a report: the query of any
	 * address (tokens, signatures, keys), the values of anything called key, token, password,
	 * secret or signature, and any long run of letters and digits that looks like a credential.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function redact( $text ) {
		// Addresses as JSON writes them (https:\/\/…) are read as addresses.
		$text = str_replace( '\\/', '/', (string) $text );
		$text = preg_replace( '#(https?://)[^/\s@"\']+@#i', '$1…@', (string) $text );
		$text = preg_replace( '#(https?://[^\s?"\']+)\?[^\s"\']*#i', '$1?…', $text );
		$text = preg_replace( '/\b(authorization)(["\']?\s*[:=]\s*)[^\r\n,}]+/i', '$1$2…', $text );
		$text = preg_replace( '/\b(bearer|basic)\s+[^\s"\',}]+/i', '$1 …', $text );
		$text = preg_replace( '/((?:key|token|password|passwd|pass|secret|signature|sig|credential)s?["\']?\s*[:=]\s*)"(?:[^"\\\\]|\\\\.)*"/i', '$1"…"', $text );
		$text = preg_replace( "/((?:key|token|password|passwd|pass|secret|signature|sig|credential)s?[\"']?\s*[:=]\s*)'(?:[^'\\\\]|\\\\.)*'/i", "\$1'…'", $text );
		$text = preg_replace( '/((?:key|token|password|passwd|pass|secret|signature|sig|credential)s?\s*[:=]\s*)[^\s"\',}&]+/i', '$1…', $text );
		$text = preg_replace( '/(?<![A-Za-z0-9])[A-Za-z0-9+\/_\-]{40,}={0,2}(?![A-Za-z0-9])/', '…', $text );
		return $text;
	}

	/**
	 * Sends an e-mail to the addresses of the reports (or the administrator).
	 *
	 * @param string $subject     Subject.
	 * @param array  $lines       Lines.
	 * @param array  $attachments Files to attach.
	 * @return bool
	 */
	public static function mail( $subject, array $lines, array $attachments = array() ) {
		$to = APG_Backup_Settings::get( 'report_email' );
		$to = $to ? explode( ',', $to ) : array( get_site_option( 'admin_email' ) );
		return wp_mail( $to, $subject, implode( "\n", $lines ), '', $attachments );
	}





}
