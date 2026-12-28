<?php
/**
 * Switch from another backup plugin (D-019).
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whoever comes from another backup plugin has nothing to set up. On activation, the settings of
 * that plugin become those of this one: destinations, schedule, retention, parts, exclusions,
 * reports and the passphrase. A few minutes later every destination is checked (FTPS or plain
 * FTP, the region of a bucket) and the first full backup starts. When it is done, it is tested
 * as a restore (APG_Backup_Prueba); only then is the old plugin deactivated, so the website is
 * never without backups. A notice of the network admin (or of the admin) tells what was brought,
 * what is missing (clouds to connect) and, at the end, that the old plugin is off; it can be
 * closed once that is done.
 *
 * Steps (state `phase`): check → backup → verify → deactivate → done.
 */
final class APG_Backup_Relevo {

	/**
	 * Option with the state of the switch (network option).
	 */
	const OPTION = 'apg_backup_relevo';

	/**
	 * One-off task that checks the destinations and starts the first backup.
	 */
	const CRON_HOOK = 'apg_backup_relevo_comprobar';

	/**
	 * Sources, the most used first: the settings come from the first one found.
	 *
	 * @return array Class names.
	 */
	public static function sources() {
		/**
		 * Backup plugins this one takes over from.
		 *
		 * @param array $sources Class names (found(), active(), busy(), deactivate(), name(),
		 *                       settings(), destinations(), passphrase()).
		 */
		return (array) apply_filters( 'apg_backup_relevo_origenes', array( 'APG_Backup_Relevo_Updraft', 'APG_Backup_Relevo_Wpvivid', 'APG_Backup_Relevo_Duplicator', 'APG_Backup_Relevo_Backuply', 'APG_Backup_Relevo_Akeeba', 'APG_Backup_Relevo_Backupbuddy', 'APG_Backup_Relevo_Mywpbackup', 'APG_Backup_Relevo_Snapshot', 'APG_Backup_Relevo_Backwpup', 'APG_Backup_Relevo_Ai1wm', 'APG_Backup_Relevo_Totalupkeep', 'APG_Backup_Relevo_Backupmigration', 'APG_Backup_Relevo_Backupguard', 'APG_Backup_Relevo_Jetbackup', 'APG_Backup_Relevo_Xcloner', 'APG_Backup_Relevo_Everest', 'APG_Backup_Relevo_Wpstaging', 'APG_Backup_Relevo_Primemover', 'APG_Backup_Relevo_Wptc', 'APG_Backup_Relevo_Backupwordpress', 'APG_Backup_Relevo_Wpdbbackup' ) );
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'check' ) );
		add_action( 'apg_backup_trabajo_terminado', array( __CLASS__, 'after_job' ) );
		add_action( 'admin_init', array( __CLASS__, 'retry_deactivate' ) );
		// After the check of the schedule: a website nobody visits also lets the old plugin go.
		add_action( APG_Backup_Programador::CRON_HOOK, array( __CLASS__, 'settle' ), 20 );
		add_action( 'apg_backup_disparo', array( __CLASS__, 'settle' ), 20 );
		add_action( 'apg_backup_destinos_cambiados', array( __CLASS__, 'switched_on' ) );
		add_action( is_multisite() ? 'network_admin_notices' : 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'style' ) );
		add_action( 'admin_post_apg_backup_relevo_cerrar', array( __CLASS__, 'close' ) );
	}

	/**
	 * State of the switch, or null when there was none.
	 *
	 * @return array|null
	 */
	public static function state() {
		$state = get_site_option( self::OPTION );
		return is_array( $state ) ? $state : null;
	}

	/**
	 * Saves the state.
	 *
	 * @param array $state State.
	 * @return void
	 */
	private static function save( array $state ) {
		update_site_option( self::OPTION, $state );
	}

	/**
	 * On activation: brings the settings of the other backup plugins, once, and only to a
	 * website where this plugin has no destination yet.
	 *
	 * @return array|null The state, or null when nothing was imported.
	 */
	public static function on_activation() {
		if ( null !== self::state() ) {
			return null;
		}
		foreach ( APG_Backup_Destinos::all() as $dest ) {
			$types = APG_Backup_Destinos::types();
			if ( empty( $types[ $dest['type'] ]['internal'] ) ) {
				return null;
			}
		}
		return self::import();
	}

	/**
	 * The retention brought from another plugin never goes below the default one. A backup of
	 * APG Backup Suite keeps only what changed, so one a day, a week and a month cost little space;
	 * UpdraftPlus, with its 7 sets and no extra rules, left a real shop at 7, 0, 0, 0.
	 *
	 * @param array $settings Settings brought from the other plugin.
	 * @return array
	 */
	public static function retention_floor( array $settings ) {
		$defaults = APG_Backup_Settings::defaults();
		foreach ( array( 'keep_last', 'keep_daily', 'keep_weekly', 'keep_monthly' ) as $key ) {
			if ( isset( $settings[ $key ], $defaults[ $key ] ) ) {
				$settings[ $key ] = max( (int) $settings[ $key ], (int) $defaults[ $key ] );
			}
		}
		return $settings;
	}

	/**
	 * Imports the settings and the destinations of every backup plugin found.
	 *
	 * @return array|null The state, or null when no plugin was found.
	 */
	public static function import() {
		$state = array(
			'at'      => time(),
			'phase'   => 'check',
			'sources' => array(),
			'closed'  => false,
		);

		foreach ( self::sources() as $class ) {
			if ( ! class_exists( $class ) || ! $class::found() ) {
				continue;
			}
			$skipped = array();
			$source  = array(
				'name'         => $class::name(),
				'class'        => $class,
				'active'       => $class::active(),
				'destinations' => array(),
				'skipped'      => array(),
				'phrase'       => '',
				'deactivated'  => false,
			);

			// The settings come from the first plugin found, the most used one.
			if ( ! $state['sources'] ) {
				APG_Backup_Settings::save( self::retention_floor( $class::settings() ) );
			}


			$types = APG_Backup_Destinos::types();
			foreach ( $class::destinations( $skipped ) as $item ) {
				// A kind of storage this version does not have (the free version has fewer).
				if ( ! isset( $types[ $item['dest']['type'] ] ) ) {
					$skipped[] = isset( $item['dest']['label'] ) ? (string) $item['dest']['label'] : (string) $item['dest']['type'];
					continue;
				}
				$id  = APG_Backup_Destinos::save( $item['dest'] );
				$old = $item['old'];
				foreach ( $types[ $item['dest']['type'] ]['secrets'] as $secret ) {
					if ( isset( $old[ $secret ] ) && '' !== $old[ $secret ] ) {
						$old[ $secret ] = APG_Backup_Destinos::encrypt( $old[ $secret ] );
					}
				}
				$source['destinations'][ $id ] = array(
					'old'     => $old,
					'check'   => $item['check'],
					'connect' => ! empty( $item['connect'] ),
					'off'     => ! empty( $item['off'] ),
					'paused'  => ! empty( $item['paused'] ),
				);
			}
			$source['skipped']                  = $skipped;
			$state['sources'][ $class::name() ] = $source;
			APG_Backup_Log::add(
				'info',
				'Settings imported',
				array(
					'from'         => $class::name(),
					'destinations' => count( $source['destinations'] ),
					'skipped'      => $skipped,
				)
			);
		}

		if ( ! $state['sources'] ) {
			return null;
		}
		self::save( $state );
		APG_Backup_Runner::fresh_cron(); // Reading the old destinations takes a while.
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_schedule_single_event( time() + 2 * MINUTE_IN_SECONDS, self::CRON_HOOK );
		return $state;
	}

	/**
	 * Checks the imported destinations and starts the first backup.
	 *
	 * @return void
	 */
	public static function check() {
		$state = self::state();
		if ( ! $state || 'check' !== $state['phase'] ) {
			return;
		}
		foreach ( $state['sources'] as $source ) {
			foreach ( $source['destinations'] as $id => $info ) {
				$dest = APG_Backup_Destinos::get( $id );
				if ( ! $dest || empty( $dest['enabled'] ) ) {
					continue;
				}
				$config = self::checked( $dest, (array) $info['check'] );
				if ( $config !== $dest['config'] ) {
					$dest['config'] = $config;
					APG_Backup_Destinos::save( $dest );
				}
			}
		}
		$state['phase'] = 'backup';
		self::save( $state );
		self::first_backup();
	}

	/**
	 * Checks a destination that came switched off when it is switched on: until then nothing was
	 * sent to it, so it is not known whether its server has FTPS, nor the region of its bucket.
	 *
	 * @return void
	 */
	public static function switched_on() {
		$state = self::state();
		if ( ! $state || empty( $state['sources'] ) ) {
			return;
		}
		foreach ( $state['sources'] as $name => $source ) {
			foreach ( (array) $source['destinations'] as $id => $info ) {
				$dest = empty( $info['paused'] ) ? null : APG_Backup_Destinos::get( $id );
				if ( ! $dest || empty( $dest['enabled'] ) ) {
					continue;
				}
				// Noted first: saving the destination comes back here.
				$state['sources'][ $name ]['destinations'][ $id ]['paused'] = false;
				self::save( $state );
				$config = self::checked( $dest, (array) $info['check'] );
				if ( $config !== $dest['config'] ) {
					$dest['config'] = $config;
					APG_Backup_Destinos::save( $dest );
				}
			}
		}
	}

	/**
	 * Starts the first full backup, when there is a destination and nothing else runs. When it
	 * cannot start (another job, no destination yet), the next scheduled one does the same work.
	 *
	 * @return void
	 */
	public static function first_backup() {
		$state = self::state();
		if ( ! $state || ! APG_Backup_Destinos::primary() ) {
			return;
		}
		// Another job runs (a scheduled one): this one waits for it to end (after_job()).
		$state['first'] = 'waiting';
		if ( ! APG_Backup_Runner::busy() ) {
			$job = APG_Backup_Copias::start( 'full', 'switch' );
			if ( is_wp_error( $job ) ) {
				// No destination working, or backups not allowed yet: the next full backup does the same.
				$state['first'] = 'not-started';
				APG_Backup_Log::add( 'warning', 'First backup after the switch not started', array( 'reason' => $job->get_error_code() ) );
			} else {
				$state['first'] = 'started';
			}
		}
		self::save( $state );
	}

	/**
	 * Configuration of a destination after its checks: FTPS or plain FTP, like UpdraftPlus;
	 * the region of an Amazon S3 bucket; the region of a Backblaze B2 account.
	 *
	 * @param array $dest   Destination (secrets decrypted).
	 * @param array $checks Checks.
	 * @return array Configuration.
	 */
	public static function checked( array $dest, array $checks ) {
		$config = $dest['config'];

		if ( in_array( 'region', $checks, true ) && ! empty( $config['bucket'] ) ) {
			$r      = wp_remote_head( 'https://s3.amazonaws.com/' . rawurlencode( $config['bucket'] ) . '/', array( 'timeout' => 10 ) ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- The bucket of the user: only its region is asked.
			$region = is_wp_error( $r ) ? '' : (string) wp_remote_retrieve_header( $r, 'x-amz-bucket-region' );
			if ( preg_match( '/^[a-z0-9-]+$/', $region ) ) {
				$config['region'] = $region;
			}
		}

		if ( in_array( 'b2', $checks, true ) && ! empty( $config['access_key'] ) ) {
			$r    = wp_remote_get(
				'https://api.backblazeb2.com/b2api/v2/b2_authorize_account',
				array(
					'timeout' => 10,
					'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $config['access_key'] . ':' . $config['secret_key'] ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication.
				)
			);
			$data = is_wp_error( $r ) ? null : json_decode( wp_remote_retrieve_body( $r ), true );
			if ( is_array( $data ) && ! empty( $data['s3ApiUrl'] ) && preg_match( '#^https://s3\.([a-z0-9-]+)\.backblazeb2\.com#', $data['s3ApiUrl'], $m ) ) {
				$config['region'] = $m[1];
			}
		}

		if ( in_array( 'tls', $checks, true ) && ! empty( $config['tls'] ) ) {
			$fallo = null;
			try {
				APG_Backup_Destinos::make( $dest )->test();
			} catch ( Exception $e ) {
				$fallo = $e;
			}
			// The old plugin never checked the certificate either: a server whose certificate is
			// its own stays encrypted, as before, and the log says it.
			if ( $fallo instanceof APG_Backup_Error && 'ftps_certificate' === $fallo->codigo() ) {
				$own                            = $dest;
				$own['config']['tls_unchecked'] = true;
				try {
					APG_Backup_Destinos::make( $own )->test();
					$config['tls_unchecked'] = true;
					$fallo                   = null;
					APG_Backup_Log::add( 'warning', 'The certificate of the FTP server cannot be checked: kept encrypted without checking it, as before', array( 'destination' => $dest['label'] ) );
				} catch ( Exception $e ) {
					$fallo = $e;
				}
			}
			if ( $fallo ) {
				try {
					$plain                  = $dest;
					$plain['config']['tls'] = false;
					APG_Backup_Destinos::make( $plain )->test();
					$config['tls'] = false;
					APG_Backup_Log::add( 'warning', 'The FTP server has no FTPS: plain FTP, as before', array( 'destination' => $dest['label'] ) );
				} catch ( Exception $e2 ) {
					APG_Backup_Log::add(
						'error',
						'Imported destination does not answer',
						array(
							'destination' => $dest['label'],
							'error'       => $fallo->getMessage(),
						)
					);
				}
			}
		}

		return $config;
	}

	/**
	 * Follows the switch after each job: the first full backup is tested, and the test that
	 * passes lets the old plugin go.
	 *
	 * @param array $job Job that ended.
	 * @return void
	 */
	public static function after_job( array $job ) {
		$state = self::state();
		if ( ! $state || ! in_array( $state['phase'], array( 'backup', 'verify' ), true ) ) {
			return;
		}
		// A job of another type (an export, a restore) frees the slot for the first backup too.
		if ( 'backup' === $state['phase'] && 'backup' !== $job['type'] && isset( $state['first'] ) && 'waiting' === $state['first'] ) {
			self::first_backup();
			return;
		}

		if ( 'backup' === $state['phase'] && 'backup' === $job['type'] ) {
			if ( 'done' === $job['status'] && isset( $job['state']['what'] ) && 'full' === $job['state']['what'] && empty( $job['state']['args']['dest'] ) ) {
				$test = APG_Backup_Prueba::start( (string) $job['state']['run'] );
				if ( ! is_wp_error( $test ) ) {
					$state['phase']  = 'verify';
					$state['backup'] = (string) $job['state']['run'];
					self::save( $state );
				}
				return;
			}
			// Another backup (only the database, or a failed one): the first full one, if it was
			// waiting for the slot, starts now.
			if ( isset( $state['first'] ) && 'waiting' === $state['first'] ) {
				self::first_backup();
			}
			return;
		}

		if ( 'verify' === $state['phase'] && 'verify' === $job['type'] ) {
			$last = APG_Backup_Prueba::last();
			if ( 'done' === $job['status'] && $last && ! empty( $last['ok'] ) ) {
				$state['phase'] = 'deactivate';
				self::save( $state );
				self::deactivate();
			} else {
				// The next full backup tries again.
				$state['phase'] = 'backup';
				self::save( $state );
				APG_Backup_Log::add( 'warning', 'The first backup after the switch did not pass its test: the old plugin stays on', array(), $job['id'] );
			}
		}
	}

	/**
	 * Deactivates the old plugins, unless one is in the middle of a backup (then settle() tries
	 * again).
	 *
	 * Never inside a step: the light steps load only this plugin, and there the list of active
	 * plugins has nothing else. Up to 0.1.21 the old plugin looked already off in them: it was
	 * noted as deactivated and stayed on, making its backups beside the ones of this plugin.
	 *
	 * @return void
	 */
	public static function deactivate() {
		$state = self::state();
		if ( ! $state || 'deactivate' !== $state['phase'] || wp_doing_ajax() ) {
			return;
		}
		$pending = false;
		foreach ( $state['sources'] as $name => $source ) {
			$class = $source['class'];
			if ( ! empty( $source['deactivated'] ) || ! class_exists( $class ) ) {
				continue;
			}
			$off = ! $class::active();
			if ( ! $off && ! $class::busy() && time() - ( isset( $source['tried'] ) ? (int) $source['tried'] : 0 ) >= DAY_IN_SECONDS ) {
				// Noted first: its own code runs here, and if it breaks the request the next try
				// waits a day instead of breaking every scheduled task.
				$state['sources'][ $name ]['tried'] = time();
				self::save( $state );
				try {
					$off = $class::deactivate();
				} catch ( Throwable $e ) {
					APG_Backup_Log::add(
						'warning',
						'The old backup plugin could not be deactivated',
						array(
							'plugin' => $name,
							'error'  => $e->getMessage(),
						)
					);
				}
			}
			if ( $off ) {
				$state['sources'][ $name ]['deactivated'] = true;
				APG_Backup_Log::add( 'info', 'Old backup plugin deactivated', array( 'plugin' => $name ) );
			} else {
				$pending = true;
			}
		}
		if ( ! $pending ) {
			$state['phase']   = 'done';
			$state['done']    = time();
			$state['settled'] = true;
		}
		self::save( $state );
	}

	/**
	 * Tries again on a visit to the admin, where the scheduled tasks do not run.
	 *
	 * @return void
	 */
	public static function retry_deactivate() {
		if ( current_user_can( apg_backup_capacidad() ) ) {
			self::settle();
		}
	}

	/**
	 * Deactivates the old plugin once the switch lets it go. A switch that an older version noted
	 * as done without deactivating it (see deactivate()) is done now, once: whoever turns the old
	 * plugin on again after this keeps it on.
	 *
	 * @return void
	 */
	public static function settle() {
		$state = self::state();
		if ( ! $state || wp_doing_ajax() || ( 'done' === $state['phase'] && ! empty( $state['settled'] ) ) ) {
			return;
		}
		if ( 'done' === $state['phase'] ) {
			$on = array();
			foreach ( $state['sources'] as $name => $source ) {
				if ( class_exists( $source['class'] ) && $source['class']::active() ) {
					$on[] = $name;
				}
			}
			if ( ! $on ) {
				$state['settled'] = true;
				self::save( $state );
				return;
			}
			// The test passed days ago: the old plugin goes only if backups are still being made.
			if ( time() - APG_Backup_Health::last_backup() > WEEK_IN_SECONDS ) {
				return;
			}
			foreach ( $on as $name ) {
				$state['sources'][ $name ]['deactivated'] = false;
			}
			$state['phase'] = 'deactivate';
			// The sets it made meanwhile are still to be converted.
			$state['again'] = true;
			self::save( $state );
		}
		self::deactivate();
	}

	/**
	 * Names of the backup plugins that go on making scheduled backups beside this one, when no
	 * switch is under way: during a switch the old one stays on for a reason.
	 *
	 * @return string[]
	 */
	public static function doubled() {
		$state = self::state();
		if ( $state && ( 'done' !== $state['phase'] || empty( $state['settled'] ) ) ) {
			return array();
		}
		$names = array();
		foreach ( self::sources() as $class ) {
			if ( ! class_exists( $class ) || ! $class::active() ) {
				continue;
			}
			// One used only by hand, to move a website for example, bothers nobody.
			$settings = $class::settings();
			if ( ! empty( $settings['files_every'] ) || ! empty( $settings['db_every'] ) ) {
				$names[] = $class::name();
			}
		}
		return $names;
	}


	/**
	 * Whether there is a notice of the switch to show to this user.
	 *
	 * @return bool
	 */
	private static function has_notice() {
		$state = self::state();
		return $state && empty( $state['closed'] ) && current_user_can( apg_backup_capacidad() );
	}

	/**
	 * Styles of the notice, on every screen where it comes out: those of the plugin are only on
	 * its own screens, and on Updates its field and its button came out one under the other.
	 *
	 * @return void
	 */
	public static function style() {
		if ( ( ! is_multisite() || is_network_admin() ) && self::has_notice() ) {
			wp_enqueue_style( 'apg-backup-aviso', APG_BACKUP_URL . 'assets/css/aviso.css', array(), apg_backup_version_de( 'assets/css/aviso.css' ) );
		}
	}

	/**
	 * Notice of the switch.
	 *
	 * @return void
	 */
	public static function notice() {
		if ( ! self::has_notice() ) {
			return;
		}
		$state = self::state();

		$names   = implode( ', ', array_keys( $state['sources'] ) );
		$lines   = array();
		$connect = array();
		$off     = array();
		$paused  = array();
		$skipped = array();
		$count   = 0;
		foreach ( $state['sources'] as $source ) {
			foreach ( $source['destinations'] as $id => $info ) {
				$dest = APG_Backup_Destinos::get( $id );
				if ( ! $dest ) {
					continue;
				}
				++$count;
				if ( ! empty( $info['paused'] ) && empty( $info['off'] ) && empty( $dest['enabled'] ) ) {
					$paused[] = $dest['label'];
				} elseif ( ! empty( $info['connect'] ) && empty( $dest['config']['refresh_token'] ) ) {
					$connect[] = $dest['label'];
				} elseif ( ! empty( $info['off'] ) && empty( $dest['enabled'] ) ) {
					$off[] = $dest['label'];
				}
			}
			$skipped = array_merge( $skipped, (array) $source['skipped'] );
		}

		/* translators: 1: names of plugins, 2: number of destinations. */
		$lines[] = sprintf( _n( 'APG Backup Suite brought the settings of %1$s: schedule, retention, what is backed up, reports and %2$d destination.', 'APG Backup Suite brought the settings of %1$s: schedule, retention, what is backed up, reports and %2$d destinations.', $count, 'apg-backup-suite' ), $names, $count );
		if ( $connect ) {
			/* translators: %s: names of destinations. */
			$lines[] = sprintf( __( 'Connect these clouds again with «Save and connect» in Destinations: their permission belonged to the other plugin. %s', 'apg-backup-suite' ), implode( ', ', $connect ) );
		}
		if ( $paused ) {
			/* translators: 1: names of plugins, 2: names of destinations. */
			$lines[] = sprintf( __( 'These destinations were switched off in %1$s and came switched off too: nothing is sent to them until you switch them on in Destinations. %2$s', 'apg-backup-suite' ), $names, implode( ', ', $paused ) );
		}
		if ( $off ) {
			/* translators: %s: names of destinations. */
			$lines[] = sprintf( __( 'These destinations use implicit FTPS (port 990), which PHP cannot use: they stay switched off. %s', 'apg-backup-suite' ), implode( ', ', $off ) );
		}
		if ( $skipped ) {
			/* translators: %s: names of storages of the other plugin. */
			$lines[] = sprintf( __( 'Storages with no equivalent here were not brought: %s.', 'apg-backup-suite' ), implode( ', ', array_unique( $skipped ) ) );
		}

		if ( ! APG_Backup_Destinos::primary() ) {
			$lines[] = __( 'There was no destination to bring: add one in Destinations and the first backup will be made there.', 'apg-backup-suite' );
		}

		$done = 'done' === $state['phase'];
		if ( $done ) {
			/* translators: %s: names of plugins. */
			$lines[] = sprintf( __( 'The first backup was made and passed its test, so %s has been deactivated.', 'apg-backup-suite' ), $names );
		} else {
			/* translators: %s: names of plugins. */
			$lines[] = sprintf( __( '%s stays on until the first backup of APG Backup Suite is made and passes its test; then it is deactivated on its own.', 'apg-backup-suite' ), $names );
		}


		echo '<div class="notice ' . esc_attr( $done ? 'notice-success' : 'notice-info' ) . '">';
		foreach ( $lines as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}
		$links = '<a href="' . esc_url( APG_Backup_Admin::url( 'destinations' ) ) . '">' . esc_html__( 'Destinations', 'apg-backup-suite' ) . '</a>';
		if ( $done ) {
			$links .= ' <a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=apg_backup_relevo_cerrar' ), 'apg_backup_relevo_cerrar' ) ) . '">' . esc_html__( 'Close', 'apg-backup-suite' ) . '</a>';
		}
		echo '<p class="apg-backup-notice-links">' . $links . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built above from escaped parts.
	}

	/**
	 * Closes the notice, once the switch is done.
	 *
	 * @return void
	 */
	public static function close() {
		if ( ! current_user_can( apg_backup_capacidad() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'apg-backup-suite' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'apg_backup_relevo_cerrar' );
		$state    = self::state();
		$finished = true;
		if ( $state && 'done' === $state['phase'] && $finished ) {
			$state['closed'] = true;
			self::save( $state );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : ( is_multisite() ? network_admin_url() : admin_url() ) );
		exit;
	}
}
