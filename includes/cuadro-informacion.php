<?php
/**
 * Outputs the admin info box with support, social, and plugin links.
 *
 * @package APG_Backup_Suite
 */

// You should not access this file directly.
defined( 'ABSPATH' ) || exit;
?>
<div class="informacion">
	<div class="fila">
	<div class="columna">
		<p>Art Project Group:</p>
		<p><a href="<?php echo esc_url( apg_backup_enlace( 'web' ) ); ?>" title="Art Project Group" target="_blank"><strong class="artprojectgroup">APG</strong></a></p>
	</div>
	</div>
	<div class="columna">
		<p>
		<?php esc_html_e( 'Follow us:', 'apg-backup-suite' ); ?>
		</p>
		<p><a href="https://www.facebook.com/artprojectgroup" title="<?php esc_attr_e( 'Follow us on ', 'apg-backup-suite' ); ?>Facebook" target="_blank"><span class="genericon genericon-facebook-alt"></span></a> <a href="https://x.com/artprojectgroup" title="<?php esc_attr_e( 'Follow us on ', 'apg-backup-suite' ); ?>X" target="_blank"><span class="genericon genericon-x-alt"></span></a> <a href="https://es.linkedin.com/in/artprojectgroup" title="<?php esc_attr_e( 'Follow us on ', 'apg-backup-suite' ); ?>LinkedIn" target="_blank"><span class="genericon genericon-linkedin"></span></a></p>
	</div>
	<div class="fila final">
	<div class="columna">
		<p>
		<?php esc_html_e( 'More plugins:', 'apg-backup-suite' ); ?>
		</p>
		<p><a href="https://profiles.wordpress.org/artprojectgroup/" title="<?php esc_attr_e( 'More plugins on ', 'apg-backup-suite' ); ?>WordPress" target="_blank"><span class="genericon genericon-wordpress"></span></a></p>
	</div>
	</div>
	<div class="columna">
		<p>
		<?php esc_html_e( 'Contact us:', 'apg-backup-suite' ); ?>
		</p>
		<p><a href="mailto:info@artprojectgroup.es" title="<?php esc_attr_e( 'Contact us by ', 'apg-backup-suite' ); ?>e-mail"><span class="genericon genericon-mail"></span></a></p>
	</div>
</div>
