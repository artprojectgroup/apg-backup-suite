<?php
/**
 * Phase of a backup: list the files.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Walks the folders to back up (APG_Backup_Escaner) and writes their list.
 */
final class APG_Backup_Fase_Escanear implements APG_Backup_Fase {

	/**
	 * Runs the phase.
	 *
	 * @param array $state    State.
	 * @param float $deadline Deadline.
	 * @return bool
	 */
	public function run( array &$state, $deadline ) {
		if ( 'db' === $state['what'] ) {
			return true;
		}

		$only    = isset( $state['args']['only'] ) ? (array) $state['args']['only'] : array();
		$convert = false;
		$exclude = $convert ? array() : APG_Backup_Fuentes::exclusions();
		if ( in_array( 'abspath', $only, true ) ) {
			// Before updating WordPress the core is backed up, even if the settings leave it out.
			$exclude = array_values( array_diff( $exclude, array( 'abspath/*' ) ) );
		}
		// Only the parts of this destination.
		$parts = isset( $state['parts'] ) ? (array) $state['parts'] : APG_Backup_Destinos::PARTES;
		// The key shared by the plugins of APG is never copied, not even by a conversion.
		$never = array( 'content/apg-claves' );
		if ( ! in_array( 'plugins', $parts, true ) ) {
			$never[] = 'content/plugins';
			$never[] = 'plugins';
		}
		if ( ! in_array( 'themes', $parts, true ) ) {
			$never[] = 'content/themes';
		}
		if ( ! in_array( 'uploads', $parts, true ) ) {
			$never[] = 'content/uploads';
			$never[] = 'uploads';
		}
		if ( ! in_array( 'rest', $parts, true ) && ! $only ) {
			// Without "the rest", only the folders of the parts are walked.
			$roots = APG_Backup_Fuentes::roots_of( isset( $state['roots'] ) ? $state['roots'] : null );
			$map   = array(
				'plugins' => isset( $roots['plugins'] ) ? 'plugins' : 'content/plugins',
				'themes'  => 'content/themes',
				'uploads' => isset( $roots['uploads'] ) ? 'uploads' : 'content/uploads',
			);
			foreach ( $parts as $part ) {
				if ( isset( $map[ $part ] ) ) {
					$only[] = $map[ $part ];
				}
			}
		}
		$escaner           = new APG_Backup_Escaner( APG_Backup_Fuentes::roots_of( isset( $state['roots'] ) ? $state['roots'] : null ), $exclude, $never );
		$escaner->max_size = $convert ? 0 : (int) APG_Backup_Settings::get( 'max_file_mb' ) * MB_IN_BYTES;
		if ( empty( $state['scan'] ) ) {
			$state['scan'] = $escaner->start( $state['work']['list'], $only );
		}
		$done = $escaner->run( $state['scan'], $deadline );
		foreach ( $escaner->unreadable as $folder ) {
			APG_Backup_Log::add( 'warning', 'A folder cannot be read and is not in the backup', array( 'folder' => $folder ), $state['run'] );
			if ( $convert ) {
				$state['args']['keep_old'] = 'unread'; // Not all of it converted: the old backup is kept.
			}
		}

		if ( $done ) {
			$state['stats']['files'] = $state['scan']['files'];
			$state['stats']['bytes'] = $state['scan']['bytes'];
			if ( ! empty( $state['scan']['big_count'] ) ) {
				$state['stats']['big'] = (int) $state['scan']['big_count'];
				$list                  = array();
				foreach ( (array) $state['scan']['big'] as $big ) {
					$list[] = $big[0] . ' (' . size_format( (int) $big[1], 1 ) . ')';
				}
				APG_Backup_Log::add(
					'warning',
					'Files left out because of their size',
					array(
						'files'    => $state['scan']['big_count'],
						'limit_mb' => (int) APG_Backup_Settings::get( 'max_file_mb' ),
						'list'     => $list,
					),
					$state['run']
				);
			}
			APG_Backup_Log::add(
				'info',
				'Files listed',
				array(
					'files'    => $state['scan']['files'],
					'bytes'    => $state['scan']['bytes'],
					'excluded' => $state['scan']['skip'],
				),
				$state['run']
			);
			unset( $state['scan']['stack'] );
		}
		return $done;
	}
}
