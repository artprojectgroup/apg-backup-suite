<?php
/**
 * Loads the engine of the backups.
 *
 * The engine is plain PHP: it never calls a function of WordPress, so the emergency restorer can
 * load these same files when the website does not even open. Everything that needs WordPress
 * (settings, scheduling, the screens) lives in includes/clases and hands the engine what it needs.
 *
 * @package APG_Backup_Suite
 */

// Inside WordPress, or inside the emergency restorer, which defines ABSPATH before loading it.
defined( 'ABSPATH' ) || exit;

if ( ! defined( 'APG_BACKUP_MOTOR' ) ) {
	define( 'APG_BACKUP_MOTOR', __DIR__ . '/' );
}


foreach ( array(
	'class-apg-backup-error.php',
	'class-apg-backup-http.php',
	'class-apg-backup-red.php',
	'class-apg-backup-oauth.php',
	'interface-apg-backup-fase.php',
	'class-apg-backup-cripto.php',
	'class-apg-backup-repositorio.php',
	'class-apg-backup-mapa.php',
	'class-apg-backup-volcado.php',
	'class-apg-backup-escaner.php',
	'class-apg-backup-restaurador.php',
	'class-apg-backup-sustitucion.php',
	'destinos/interface-apg-backup-destino.php',
	'destinos/class-apg-backup-destino-local.php',
	'destinos/class-apg-backup-destino-ftp.php',
	'destinos/class-apg-backup-destino-s3.php',
	'destinos/class-apg-backup-destino-dropbox.php',
	'destinos/class-apg-backup-destino-gdrive.php',
) as $apg_backup_fichero ) {
	require_once APG_BACKUP_MOTOR . $apg_backup_fichero;
}
unset( $apg_backup_fichero );
