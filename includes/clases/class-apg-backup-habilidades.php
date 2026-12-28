<?php
/**
 * Abilities of APG Backup Suite for the Abilities API of WordPress (REST, MCP and AI agents).
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Three abilities, only for the users who manage the backups:
 *
 * - apg-backup/status: what is running, the last backup and the last that finished well.
 * - apg-backup/list-backups: the backups on the destination.
 * - apg-backup/start-backup: starts a backup (full, files or database).
 *
 * Restoring is not offered on purpose: it replaces the website, and stays a decision of a person
 * on the screen of the plugin.
 */
final class APG_Backup_Habilidades {

	/**
	 * Registers the hooks (only where WordPress has the Abilities API).
	 *
	 * @return void
	 */
	public static function hooks() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Category of the abilities.
	 *
	 * @param WP_Ability_Categories_Registry $registry Registry of the categories.
	 * @return void
	 */
	public static function category( $registry ) {
		$registry->register(
			'apg-backup',
			array(
				'label'       => __( 'Backups', 'apg-backup-suite' ),
				'description' => __( 'Incremental backups of APG Backup Suite.', 'apg-backup-suite' ),
			)
		);
	}

	/**
	 * Whether the current user manages the backups.
	 *
	 * @return bool
	 */
	public static function allowed() {
		return current_user_can( apg_backup_capacidad() );
	}

	/**
	 * Registers the abilities.
	 *
	 * @return void
	 */
	public static function register() {
		$meta = function ( $readonly, $destructive, $idempotent ) {
			return array(
				'annotations'  => array(
					'readonly'    => $readonly,
					'destructive' => $destructive,
					'idempotent'  => $idempotent,
				),
				'public'       => true,
				'show_in_rest' => true,
			);
		};

		wp_register_ability(
			'apg-backup/status',
			array(
				'label'               => __( 'State of the backups', 'apg-backup-suite' ),
				'description'         => __( 'Says whether a backup or a restore is running, how the last one ended, and when the last backup that finished well was made.', 'apg-backup-suite' ),
				'category'            => 'apg-backup',
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'running'      => array( 'type' => 'boolean' ),
						'now'          => array( 'type' => 'string' ),
						'last'         => array( 'type' => 'string' ),
						'last_success' => array( 'type' => array( 'string', 'null' ) ),
						'destinations' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					),
				),
				'execute_callback'    => array( __CLASS__, 'status' ),
				'permission_callback' => array( __CLASS__, 'allowed' ),
				'meta'                => $meta( true, false, true ),
			)
		);

		wp_register_ability(
			'apg-backup/list-backups',
			array(
				'label'               => __( 'List the backups', 'apg-backup-suite' ),
				'description'         => __( 'Lists the backups on the destination, newest first: ID, date, what they hold and why they were made.', 'apg-backup-suite' ),
				'category'            => 'apg-backup',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'limit' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 200,
							'default' => 20,
						),
					),
					'additionalProperties' => false,
					'default'              => array(), // Before WordPress 7.3, a call without input fails without it.
				),
				'output_schema'       => array(
					'type'  => 'array',
					'items' => array( 'type' => 'object' ),
				),
				'execute_callback'    => array( __CLASS__, 'list_backups' ),
				'permission_callback' => array( __CLASS__, 'allowed' ),
				'meta'                => $meta( true, false, true ),
			)
		);

	}

	/**
	 * State.
	 *
	 * @return array
	 */
	public static function status() {
		$status = APG_Backup_Copias::status();
		$ok     = (int) get_site_option( 'apg_backup_ultima_ok', 0 );
		return array(
			'running'      => (bool) $status['running'],
			'now'          => (string) $status['text'],
			'last'         => (string) $status['last'],
			'last_success' => $ok ? gmdate( 'c', $ok ) : null,
			'destinations' => array_values( wp_list_pluck( APG_Backup_Destinos::targets(), 'label' ) ),
		);
	}

	/**
	 * Backups of the destination.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function list_backups( $input = array() ) {
		if ( ! APG_Backup_Destinos::primary() ) {
			return new WP_Error( 'apg_backup_no_destination', __( 'Add a destination for the backups first.', 'apg-backup-suite' ) );
		}
		$labels = wp_list_pluck( APG_Backup_Destinos::all(), 'label', 'id' );
		$limit  = isset( $input['limit'] ) ? min( 200, max( 1, (int) $input['limit'] ) ) : 20;
		$out    = array();
		foreach ( array_slice( APG_Backup_Copias::points(), 0, $limit ) as $snap ) {
			$where = array();
			foreach ( $snap['dests'] as $dest_id => $parts ) {
				$where[] = array(
					'destination' => isset( $labels[ $dest_id ] ) ? (string) $labels[ $dest_id ] : (string) $dest_id,
					'parts'       => array_values( $parts ),
				);
			}
			$out[] = array(
				'id'      => (string) $snap['id'],
				'created' => (string) $snap['created'],
				'reason'  => (string) $snap['reason'],
				'note'    => (string) $snap['note'],
				'files'   => (int) $snap['files'],
				'tables'  => (int) $snap['tables'],
				'where'   => $where,
				'kept'    => ! empty( $snap['kept'] ),
			);
		}
		return $out;
	}

}
