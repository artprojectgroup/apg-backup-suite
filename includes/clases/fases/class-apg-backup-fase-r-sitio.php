<?php
/**
 * Phase of a restore: the place of a site in its network.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Restoring a site of a network is more than its tables: the network keeps the site itself (its
 * row of blogs and blogmeta) and its users (users and usermeta, shared by every site). This phase
 * takes from the backup only what belongs to the site, row by row, and leaves the rest of the
 * network as it is:
 *
 * - The row of the site in blogs and its rows of blogmeta, as in the backup (a site deleted since
 *   comes back to the network).
 * - Users with a role on the site in the backup and missing now are created with their data of
 *   then, unless their name or e-mail is taken now by another user (then they are skipped and
 *   the log says so).
 * - Users that exist get back their role and their settings on that site as in the backup.
 * - Users that have a role on the site now but did not in the backup lose it (not their account,
 *   which may be used by other sites).
 */
final class APG_Backup_Fase_R_Sitio implements APG_Backup_Fase {

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 */
	public function run( array &$state, $deadline ) {
		global $wpdb;

		$sites = self::sites( $state['args']['tables'] );
		if ( ! $sites || ! is_multisite() || empty( $state['network_tables'] ) ) {
			return true;
		}

		$repo  = APG_Backup_Destinos::of_job( $state );
		$moves = APG_Backup_Restaurador::moves( $repo, (string) $state['work']['moves'] );
		$rows  = array();
		foreach ( $state['network_tables'] as $name => $table ) {
			$rows[ $name ] = self::rows( $table, $repo, $moves );
		}
		$p = $wpdb->base_prefix;

		foreach ( $sites as $site ) {
			$prefix = $p . $site . '_';

			// The site and its metadata.
			// Where the site answers and how the network treats it are decisions of the network,
			// not of the site: a site that is still there keeps its address and its flags, so a
			// restore asked from the site itself cannot move it, nor undo a spam or archive mark.
			$current = $wpdb->get_row( $wpdb->prepare( "SELECT site_id, domain, path, public, archived, mature, spam, deleted FROM {$wpdb->blogs} WHERE blog_id = %d", $site ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core table.
			foreach ( $rows['blogs'] as $row ) {
				if ( (int) $row['blog_id'] === $site ) {
					if ( is_array( $current ) ) {
						$row = array_merge( $row, $current );
					}
					$wpdb->replace( $wpdb->blogs, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core table, row of the backup.
				}
			}
			if ( isset( $rows['blogmeta'] ) && ! empty( $wpdb->blogmeta ) ) {
				$wpdb->delete( $wpdb->blogmeta, array( 'blog_id' => $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core table.
				foreach ( $rows['blogmeta'] as $row ) {
					if ( (int) $row['blog_id'] === $site ) {
						$wpdb->insert( $wpdb->blogmeta, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core table, row of the backup.
					}
				}
			}

			// Users of the site in the backup, and their settings on it.
			$meta_then = array();
			foreach ( $rows['usermeta'] as $row ) {
				if ( 0 === strpos( $row['meta_key'], $prefix ) ) {
					$meta_then[ (int) $row['user_id'] ][] = $row;
				}
			}
			$users_then = array();
			foreach ( $rows['users'] as $row ) {
				$users_then[ (int) $row['ID'] ] = $row;
			}

			foreach ( $meta_then as $user_id => $metas ) {
				$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID = %d", $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core table.

				if ( ! $exists ) {
					if ( ! isset( $users_then[ $user_id ] ) ) {
						continue;
					}
					$u     = $users_then[ $user_id ];
					$taken = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_login = %s OR user_email = %s LIMIT 1", $u['user_login'], $u['user_email'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core table.
					if ( $taken ) {
						APG_Backup_Log::add(
							'warning',
							'User of the site not restored: its name or e-mail belongs now to another user',
							array(
								'user' => $u['user_login'],
								'site' => $site,
							),
							$state['run']
						);
						continue;
					}
					$wpdb->insert( $wpdb->users, $u ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core table, row of the backup.
					// A user created again gets its own data of then (name, preferences), never its
					// roles on other sites of the network, nor the sessions it had open: the restore
					// of one site gives nothing outside that site.
					foreach ( $rows['usermeta'] as $row ) {
						if ( (int) $row['user_id'] === $user_id && 0 !== strpos( $row['meta_key'], $prefix ) && ! self::other_site_key( $row['meta_key'], $p ) ) {
							unset( $row['umeta_id'] );
							$wpdb->insert( $wpdb->usermeta, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core table, row of the backup.
						}
					}
					++$state['stats']['users_created'];
				}

				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s", $user_id, $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core table.
				foreach ( $metas as $row ) {
					unset( $row['umeta_id'] );
					$wpdb->insert( $wpdb->usermeta, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core table, row of the backup.
				}
				clean_user_cache( $user_id );
			}

			// Roles on the site given after the backup.
			$now = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", $prefix . 'capabilities' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core table.
			foreach ( $now as $user_id ) {
				if ( ! isset( $meta_then[ (int) $user_id ] ) ) {
					$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s", $user_id, $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core table.
					clean_user_cache( (int) $user_id );
					++$state['stats']['roles_removed'];
				}
			}

			clean_blog_cache( $site );
		}

		wp_cache_flush();
		APG_Backup_Log::add(
			'info',
			'Sites put back in the network',
			array(
				'sites'         => $sites,
				'users_created' => $state['stats']['users_created'],
				'roles_removed' => $state['stats']['roles_removed'],
			),
			$state['run']
		);
		return true;
	}

	/**
	 * Sites whose restore was asked for.
	 *
	 * @param array $tables Selection of tables.
	 * @return array IDs.
	 */
	public static function sites( array $tables ) {
		$sites = array();
		foreach ( $tables as $item ) {
			if ( preg_match( '/^site:(\d+)$/', (string) $item, $m ) && (int) $m[1] > 0 ) {
				$sites[] = (int) $m[1];
			}
		}
		return array_values( array_unique( $sites ) );
	}

	/**
	 * Every row of a table of the backup, as column => value.
	 *
	 * @param array                  $table Line of the table in the manifest.
	 * @param APG_Backup_Repositorio $repo  Repository.
	 * @param array|APG_Backup_Mapa $moves Moves.
	 * @return array
	 */
	private static function rows( array $table, APG_Backup_Repositorio $repo, $moves ) {
		$out = array();
		foreach ( array_slice( APG_Backup_Volcado::files_of( $repo, $table ), 1 ) as $file ) {
			foreach ( APG_Backup_Volcado::rows( APG_Backup_Volcado::read( $repo, $table['table'], $file, $moves ), count( $table['columns'] ) ) as $row ) {
				$out[] = array_combine( $table['columns'], $row );
			}
		}
		return $out;
	}

	/**
	 * Whether a key of the user meta belongs to the network beyond the user: roles and levels on
	 * any site (the main one has no number in its prefix), and the sessions.
	 *
	 * @param string $key    Meta key.
	 * @param string $prefix Base prefix of the network.
	 * @return bool
	 */
	public static function other_site_key( $key, $prefix ) {
		$key = (string) $key;
		if ( 'session_tokens' === $key || in_array( $key, array( $prefix . 'capabilities', $prefix . 'user_level' ), true ) ) {
			return true;
		}
		return 0 === strpos( $key, $prefix ) && (bool) preg_match( '/^\d+_/', substr( $key, strlen( $prefix ) ) );
	}
}
