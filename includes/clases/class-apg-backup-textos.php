<?php
/**
 * Texts shared by the screens and the reports.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Messages and errors in the words of the user, available also outside the administration
 * (WP-Cron sends the reports).
 */
final class APG_Backup_Textos {

	/**
	 * Text of a message or an error code, for the screens and the reports.
	 *
	 * @param string $code     Code.
	 * @param string $fallback Text when the code is not known.
	 * @return string
	 */
	public static function error( $code, $fallback = '' ) {
		$texts = array(
			'saved'                       => __( 'Settings saved.', 'apg-backup-suite' ),
			'dest_saved'                  => __( 'Destination saved.', 'apg-backup-suite' ),
			'dest_deleted'                => __( 'Destination deleted. Its backups are still on it.', 'apg-backup-suite' ),
			'phrase'                      => __( 'Passphrase saved.', 'apg-backup-suite' ),
			'phrase_restored'             => __( 'Passphrase restored: it opens the backups of every destination, and the next backups use it again.', 'apg-backup-suite' ),
			'phrase_restore_bad'          => __( 'That passphrase does not open the backups of the destinations. Write the one you had before, exactly as it was.', 'apg-backup-suite' ),
			'phrase_restore_empty'        => __( 'Write the passphrase the backups have.', 'apg-backup-suite' ),
			'phrase_secrets_first'        => __( 'First enter again the password of each destination (Edit), and then the passphrase: without it the backups cannot be checked.', 'apg-backup-suite' ),
			'phrase_bad'                  => __( 'The current passphrase is not right.', 'apg-backup-suite' ),
			'phrase_destination'          => __( 'The passphrase was not saved: a destination does not answer, and its backups have to change with it. Check each one with "Test", fix it or delete it, and save the passphrase again.', 'apg-backup-suite' ),
			'site_too_soon'               => __( 'A backup was asked from this site less than an hour ago: try again later.', 'apg-backup-suite' ),
			'wizard_phrase'               => __( 'The passphrase needs at least 12 characters, and both must be the same.', 'apg-backup-suite' ),
			'wizard_folder'               => __( 'That folder cannot be used: give an absolute path where the server can write.', 'apg-backup-suite' ),
			'wizard_destination'          => __( 'Settings saved. Fill in the destination and save it; then make the first backup from Backups.', 'apg-backup-suite' ),
			'replace_preview_started'     => __( 'Preview started: the result appears below when it ends. Nothing is written.', 'apg-backup-suite' ),
			'replace_started'             => __( 'A backup of the database is being made; then the text is replaced.', 'apg-backup-suite' ),
			'external_db_saved'           => __( 'Database added: it goes in the next backups.', 'apg-backup-suite' ),
			'external_db_deleted'         => __( 'Database removed: the backups made keep it.', 'apg-backup-suite' ),
			'external_db_bad'             => __( 'Fill in the server, the database and the user (at most 10 databases).', 'apg-backup-suite' ),
			'external_db_unreachable'     => __( 'That database cannot be reached with those details.', 'apg-backup-suite' ),
			'external_db_is_wordpress'    => __( 'That is the database of WordPress, which is already backed up.', 'apg-backup-suite' ),
			'external_db'                 => __( 'An external database of the backup cannot be reached or is no longer in the settings: add it again in Settings, What to back up.', 'apg-backup-suite' ),
			'phrase_partial'              => __( 'Passphrase saved. From the next backup on, the database goes encrypted; the backups already made without it stay as they are until the retention deletes them. In each destination you choose whether it uses the passphrase.', 'apg-backup-suite' ),
			'phrase_short'                => __( 'The passphrase was not saved: it needs at least 12 characters.', 'apg-backup-suite' ),
			'phrase_removed'              => __( 'Passphrase removed. The new backups go without encryption.', 'apg-backup-suite' ),
			'phrase_retired'              => __( 'Passphrase removed: the new backups go without encryption. It stays here only to open the backups that need it, until the last one is deleted.', 'apg-backup-suite' ),
			'phrase_again'                => __( 'The passphrase is in use again, from the next backup on.', 'apg-backup-suite' ),
			'phrase_required'             => __( 'The passphrase was not removed: Privacy (GDPR) makes no backup without encryption. Untick it there first.', 'apg-backup-suite' ),
			'phrase_none'                 => __( 'There is no passphrase that can be removed.', 'apg-backup-suite' ),
			'settings_imported'           => __( 'Settings imported: the settings were replaced and the destinations of the file added.', 'apg-backup-suite' ),
			'settings_imported_off'       => __( 'Settings imported. Some destinations came without their passwords and stay switched off: write them in Destinations.', 'apg-backup-suite' ),
			'settings_file_bad'           => __( 'That file is not an export of the settings of APG Backup Suite.', 'apg-backup-suite' ),
			'settings_file_new'           => __( 'That file comes from a newer version of APG Backup Suite: update this one first.', 'apg-backup-suite' ),
			'settings_file_password'      => __( 'That password does not open the passwords of the file. Write the one used to export it, or leave it empty to import without them.', 'apg-backup-suite' ),
			'import_url_bad'              => __( 'That address cannot be used: it must be a link on the Internet (https://…) to the ZIP, never one of this server or of a private network.', 'apg-backup-suite' ),
			'import_url_down'             => __( 'The ZIP could not be brought from that address: check that the link works without signing in.', 'apg-backup-suite' ),
			'import_url_big'              => __( 'The file at that address is bigger than the room left on the disk of this server: free some room, or upload the ZIP by hand.', 'apg-backup-suite' ),
			'import_fetch_started'        => __( 'Bringing the ZIP: when it is here it appears in the list of ZIPs to restore.', 'apg-backup-suite' ),
			'note_saved'                  => __( 'Note saved.', 'apg-backup-suite' ),
			'staging_started'             => __( 'Started: the test environment goes on in the background.', 'apg-backup-suite' ),
			'staging_undone'              => __( 'The last push was undone: production is as it was before it.', 'apg-backup-suite' ),
			'staging_sync_on'             => __( 'The test environment will be refreshed from production on its own.', 'apg-backup-suite' ),
			'staging_sync_off'            => __( 'The test environment is no longer refreshed on its own.', 'apg-backup-suite' ),
			'no_encrypt'                  => __( 'This server cannot encrypt (PHP without OpenSSL or AES-256-GCM): passwords and keys are never kept in clear, so nothing was saved.', 'apg-backup-suite' ),
			'oauth_connected'             => __( 'Account connected. The backups can go there now.', 'apg-backup-suite' ),
			'oauth_denied'                => __( 'The connection was not authorised. Nothing was changed.', 'apg-backup-suite' ),
			'oauth_failed'                => __( 'The account could not be connected. Try again in a few minutes.', 'apg-backup-suite' ),
			'not_connected'               => __( 'The cloud account is not connected, or it refused the connection: open the destination and connect it again.', 'apg-backup-suite' ),
			'relay_unreachable'           => __( 'The connection service of APG Backup Suite does not answer. The backup tries again later.', 'apg-backup-suite' ),
			'destination_full'            => __( 'The destination is full.', 'apg-backup-suite' ),
			'key_changed'                 => __( 'Key changed: the old one no longer works.', 'apg-backup-suite' ),
			'emergency_sent'              => __( 'The address and the key of the emergency restore were sent by e-mail.', 'apg-backup-suite' ),
			'emergency_not_sent'          => __( 'The e-mail could not be sent: check that this server sends mail (an SMTP plugin, for instance).', 'apg-backup-suite' ),
			'standalone_failed'           => __( 'The restorer for a new hosting could not be built: see the log.', 'apg-backup-suite' ),
			'started'                     => __( 'Backup started. It runs in the background: you can leave this page.', 'apg-backup-suite' ),
			'restore_started'             => __( 'Restore started. First a backup of the current state is made, then the restore runs.', 'apg-backup-suite' ),
			'restore_started_now'         => __( 'Restore started, without a backup of the current state before it.', 'apg-backup-suite' ),
			'cancelled'                   => __( 'Cancelled.', 'apg-backup-suite' ),
			'log_cleared'                 => __( 'Activity deleted.', 'apg-backup-suite' ),
			'updraft_started'             => __( 'Restore of the backup of UpdraftPlus started: first a backup of the current state is made.', 'apg-backup-suite' ),
			'updraft_started_now'         => __( 'Restore of the backup of UpdraftPlus started, without a backup of the current state before it.', 'apg-backup-suite' ),
			'updraft_missing'             => __( 'That backup of UpdraftPlus is no longer in its folder.', 'apg-backup-suite' ),
			'updraft_network'             => __( 'A backup of UpdraftPlus of a network is restored only on a network, and that of a website that is not one, only on a website that is not one either.', 'apg-backup-suite' ),
			'updraft_phrase'              => __( 'The database of that backup is encrypted by UpdraftPlus: write its passphrase (the one set in UpdraftPlus when the backup was made) to restore it.', 'apg-backup-suite' ),
			'updraft_phrase_bad'          => __( 'That passphrase does not open the database of that backup of UpdraftPlus. Write the one set in UpdraftPlus when the backup was made.', 'apg-backup-suite' ),
			'updraft_crypt'               => __( 'The encrypted database of the backup of UpdraftPlus cannot be decrypted in the working folder: check the free space.', 'apg-backup-suite' ),
			'updraft_no_db'               => __( 'That backup of UpdraftPlus has no database.', 'apg-backup-suite' ),
			'updraft_zip'                 => __( 'A zip of the backup of UpdraftPlus cannot be read: it may be cut. Download it again into its folder.', 'apg-backup-suite' ),
			'updraft_db'                  => __( 'The database of the backup of UpdraftPlus cannot be read: it may be cut. Download it again into its folder.', 'apg-backup-suite' ),
			'import_started'              => __( 'Restore of the ZIP started: first a backup of the current state is made.', 'apg-backup-suite' ),
			'import_started_now'          => __( 'Restore of the ZIP started, without a backup of the current state before it.', 'apg-backup-suite' ),
			'import_deleted'              => __( 'ZIP deleted from the server.', 'apg-backup-suite' ),
			'import_missing'              => __( 'That ZIP is no longer in the folder of imports.', 'apg-backup-suite' ),
			'import_unknown'              => __( 'That file is not a download of APG Backup Suite: make it with "Download" in the list of backups.', 'apg-backup-suite' ),
			'import_password'             => __( 'The ZIP is encrypted and its password is not right.', 'apg-backup-suite' ),
			'import_zip'                  => __( 'The ZIP cannot be read: it may be cut. Upload it again.', 'apg-backup-suite' ),
			'import_db'                   => __( 'The database of the ZIP cannot be read: it may be cut. Upload it again.', 'apg-backup-suite' ),
			'import_kind'                 => __( 'A ZIP of a website is restored on a website, and one of a network on a network. On a network, a ZIP of a website can become one of its sites.', 'apg-backup-suite' ),
			'import_main_site'            => __( 'The main site is not replaced alone: restore the whole network, or choose another site.', 'apg-backup-suite' ),
			'import_site'                 => __( 'The new site cannot be created with that address.', 'apg-backup-suite' ),
			'site_missing'                => __( 'That site is not in the network any more.', 'apg-backup-suite' ),
			'test_failed'                 => __( 'The test of the restore found problems in the backup: see them on Home.', 'apg-backup-suite' ),
			'test_started'                => __( 'Testing the restore in the background: every piece of the backup is read and checked, and nothing of the website is touched.', 'apg-backup-suite' ),
			'export_started'              => __( 'Preparing the download in the background. When it is ready, it shows here to download.', 'apg-backup-suite' ),
			'export_deleted'              => __( 'Download deleted from the server.', 'apg-backup-suite' ),
			'content_nothing'             => __( 'Choose what to move.', 'apg-backup-suite' ),
			'content_too_big'             => __( 'The media of that content take more than 500 MB: choose fewer months or fewer types.', 'apg-backup-suite' ),
			'content_not_ours'            => __( 'That file is not content exported by APG Backup Suite.', 'apg-backup-suite' ),
			'content_importer'            => __( 'Install and activate the WordPress Importer (from WordPress.org) to bring content.', 'apg-backup-suite' ),
			'content_upload'              => __( 'The ZIP did not arrive: it may be bigger than this server takes in one upload.', 'apg-backup-suite' ),
			'export_needs_password'       => __( 'Encryption is required in Privacy: give the ZIP a password.', 'apg-backup-suite' ),
			'export_password_short'       => __( 'The password of the ZIP must have at least 8 characters. Nothing was done.', 'apg-backup-suite' ),
			'no_zip'                      => __( 'This server cannot make ZIP files (PHP without the zip extension).', 'apg-backup-suite' ),
			'no_zip_encryption'           => __( 'This server cannot encrypt ZIP files (PHP without libzip 1.2 or newer): export without a password, or keep the backups encrypted on the destinations.', 'apg-backup-suite' ),
			'apg_backup_needs_encryption' => __( 'Encryption is required in Privacy and there is no passphrase: set one in Destinations. No backup was made.', 'apg-backup-suite' ),
			'key_created'                 => __( 'Migration key created. Paste it on the website to bring here.', 'apg-backup-suite' ),
			'receiving_stopped'           => __( 'Receiving stopped: the key no longer works.', 'apg-backup-suite' ),
			'migration_started'           => __( 'Sending started. It runs in the background: when it finishes, restore it on the other website, in Migrate.', 'apg-backup-suite' ),
			'migration_key_bad'           => __( 'That is not a migration key of APG Backup Suite, or it points to this server or a private network. Copy it whole from the other website.', 'apg-backup-suite' ),
			'pull_key_created'            => __( 'Transfer key created: copy it and paste it on the other website.', 'apg-backup-suite' ),
			'pull_key_stopped'            => __( 'Transfer key stopped: it no longer works.', 'apg-backup-suite' ),
			'pull_started'                => __( 'The other website is sending a backup. When it has arrived it shows in "Receive a website here": reload this page in a while.', 'apg-backup-suite' ),
			'pull_key_bad'                => __( 'That is not a transfer key of APG Backup Suite, or it points to this server or a private network. Copy it whole from the other website.', 'apg-backup-suite' ),
			'pull_key_own'                => __( 'That is the transfer key of this website: paste it on the other one.', 'apg-backup-suite' ),
			'pull_key_refused'            => __( 'The other website refused the transfer key: it expired, or it was stopped or changed there.', 'apg-backup-suite' ),
			'pull_failed'                 => __( 'The other website could not start sending. Look at its activity.', 'apg-backup-suite' ),
			'migration_key_own'           => __( 'That is the key of this website: paste it on the other one.', 'apg-backup-suite' ),
			'migration_key'               => __( 'The other website refused the key: it stopped receiving or made a new key. Ask for the current one.', 'apg-backup-suite' ),
			'free_started'                => __( 'Freeing space in the background. No backup is deleted.', 'apg-backup-suite' ),
			'free_queued'                 => __( 'Noted: the space will be freed when the task running now ends.', 'apg-backup-suite' ),
			'resynced'                    => __( 'List read again from the destination.', 'apg-backup-suite' ),
			'apg_backup_busy'             => __( 'Another backup or restore is running. Wait for it to finish or cancel it.', 'apg-backup-suite' ),
			'apg_backup_no_destination'   => __( 'Add a destination for the backups first.', 'apg-backup-suite' ),
			'apg_backup_nothing'          => __( 'Choose what to restore.', 'apg-backup-suite' ),
			'no_destination'              => __( 'There is no destination for the backups.', 'apg-backup-suite' ),
			'host_key_unknown'            => __( 'The key of the SFTP server is not known yet: open the destination and save it again.', 'apg-backup-suite' ),
			'host_key_saved'              => __( 'Destination saved. Check that the key of the server shown below is the one of your server: from now on, a different key stops the backups.', 'apg-backup-suite' ),
			'no_parts'                    => __( 'Choose at least one thing for the destination to receive. Nothing was saved.', 'apg-backup-suite' ),
			'other_site'                  => __( 'This backup was made on another website (another address, folders or prefix of tables). Restoring it here is a migration, which this version does not do: restore it on the website where it was made.', 'apg-backup-suite' ),
			'destination_changed'         => __( 'A destination was changed or deleted while the job ran: it stopped so as not to mix two places. Start it again.', 'apg-backup-suite' ),
			'parts_missing'               => __( 'Some parts of that backup are on no destination now. Add the destination that has them again, or read the list again.', 'apg-backup-suite' ),
			'disk_full'                   => __( 'The disk of this server is full or over its quota, and a file did not fit. Free some space or ask your hosting for more, and try again. The files of the website were kept.', 'apg-backup-suite' ),
			'repository_downgraded'       => __( 'The backups of this destination were encrypted, and now the destination says they are not: somebody without the key changed it. Nothing was read from it.', 'apg-backup-suite' ),
			'no_repository'               => __( 'There are no backups of APG Backup Suite on the destination.', 'apg-backup-suite' ),
			'repository_newer'            => __( 'The backups were made by a newer version of APG Backup Suite: update the plugin.', 'apg-backup-suite' ),
			'needs_passphrase'            => __( 'The backups are encrypted and there is no passphrase: set it in Destinations.', 'apg-backup-suite' ),
			'wrong_passphrase'            => __( 'The passphrase is not the one of the backups on the destination.', 'apg-backup-suite' ),
			'destination_unreachable'     => __( 'The destination does not answer. Check the server, the port and that it is reachable from the internet.', 'apg-backup-suite' ),
			'destination_login'           => __( 'The destination refused the user, the password or the key.', 'apg-backup-suite' ),
			'destination_write'           => __( 'The destination cannot be written: check the folder and its permissions.', 'apg-backup-suite' ),
			'destination_read'            => __( 'A file of the destination cannot be read.', 'apg-backup-suite' ),
			'destination_config'          => __( 'The destination is not complete.', 'apg-backup-suite' ),
			'host_key_changed'            => __( 'The key of the SFTP server has changed. If you did not change it, somebody may be in the middle. If you did, forget the old key in the destination.', 'apg-backup-suite' ),
			'no_ftp'                      => __( 'This server has no FTP support in PHP. Use SFTP.', 'apg-backup-suite' ),
			'no_ftps'                     => __( 'This server cannot encrypt FTP connections. Use SFTP, or FTP without encryption.', 'apg-backup-suite' ),
			'ftps_missing'                => __( 'The FTP server does not offer encryption (FTPS). Use SFTP, or FTP without encryption.', 'apg-backup-suite' ),
			'ftps_certificate'            => __( 'The certificate of the FTP server cannot be checked: it may be a certificate of its own (self-signed), expired, or for another name, or someone may be between the two servers. If the server is yours, mark "Accept a certificate that cannot be checked", or use SFTP.', 'apg-backup-suite' ),
			'no_sftp'                     => __( 'The SFTP library of the plugin is missing: install the plugin again.', 'apg-backup-suite' ),
			'upload_incomplete'           => __( 'A file arrived incomplete to the destination every time it was sent. Check that there is free space there and make the backup again.', 'apg-backup-suite' ),
			'object_missing'              => __( 'Pieces of the backup are missing on the destination: it cannot be restored whole.', 'apg-backup-suite' ),
			'corrupt_blob'                => __( 'A piece of the backup is damaged: nothing was written with it.', 'apg-backup-suite' ),
			'corrupt_snapshot'            => __( 'The backup cannot be read.', 'apg-backup-suite' ),
			'no_snapshot'                 => __( 'That backup no longer exists on the destination.', 'apg-backup-suite' ),
			'other_prefix'                => __( 'The database of that backup uses another prefix of tables: it belongs to another website.', 'apg-backup-suite' ),
			'table_create'                => __( 'A table cannot be created: see the activity.', 'apg-backup-suite' ),
			'table_rows'                  => __( 'Rows of a table cannot be written: see the activity.', 'apg-backup-suite' ),
			'table_swap'                  => __( 'The restored tables cannot be put in place: the website was not changed.', 'apg-backup-suite' ),
			'disk_write'                  => __( 'This server cannot write its working files: check the free space.', 'apg-backup-suite' ),
			'work_lost'                   => __( 'The working files of the backup disappeared from the server. Start it again.', 'apg-backup-suite' ),
			'step_cut'                    => __( 'Stopped: the server ends each step before it is done, always at the same place. The activity says at which file or table. Lower the seconds per step in Settings, or ask your hosting to allow longer PHP requests.', 'apg-backup-suite' ),
			'no_memory'                   => __( 'Stopped: PHP ran out of memory at every step, always at the same place. Ask your hosting to raise memory_limit.', 'apg-backup-suite' ),
			'no_progress'                 => __( 'Stopped: it repeated the same step for more than an hour without moving on. The activity says at which file or table. Check the destination with "Test" and start it again.', 'apg-backup-suite' ),
			'php_error'                   => __( 'An unexpected error stopped it: see the activity.', 'apg-backup-suite' ),
			'anonymize_failed'            => __( 'Some tables could not be anonymized and keep their personal data. The activity says which ones.', 'apg-backup-suite' ),
			'bad_key'                     => __( 'The key of the backups on the destination is not valid.', 'apg-backup-suite' ),
			'bad_path'                    => __( 'A file has a path that cannot be used. The activity says which one.', 'apg-backup-suite' ),
			'catalog_write'               => __( 'The list of backups cannot be saved in the database of this website. The activity gives the reason.', 'apg-backup-suite' ),
			'corrupt_file'                => __( 'A file of the backup is damaged on the destination. The activity says which one. Make a new backup.', 'apg-backup-suite' ),
			'corrupt_table'               => __( 'A table of the backup is not as it should be and cannot be restored. The activity says which one.', 'apg-backup-suite' ),
			'table_damaged'               => __( 'A table of the database is damaged. The activity says which one.', 'apg-backup-suite' ),
			'table_fell'                  => __( 'A table of the database is damaged. The activity says which one.', 'apg-backup-suite' ),
			'table_not_now'               => __( 'It could not be done now: a backup or a restore is running, or the table is no longer as it was. Try again when it ends.', 'apg-backup-suite' ),
			'db_read'                     => __( 'A table of the database cannot be read. The activity says which one: repair it and try again.', 'apg-backup-suite' ),
			'db_write'                    => __( 'A table of the database cannot be changed. The activity says which one and why.', 'apg-backup-suite' ),
			'destination_busy'            => __( 'The destination is busy and does not accept more requests now. Try again later.', 'apg-backup-suite' ),
			'destination_type'            => __( 'The kind of that destination is not known to this version of the plugin.', 'apg-backup-suite' ),
			'disk_read'                   => __( 'A file of this server cannot be read. The activity says which one: check its permissions.', 'apg-backup-suite' ),
			'no_curl'                     => __( 'PHP on this server does not have the cURL extension, which this destination needs. Ask your hosting to enable it.', 'apg-backup-suite' ),
			'no_database'                 => __( 'The database of this website cannot be reached.', 'apg-backup-suite' ),
			'no_sodium'                   => __( 'PHP on this server does not have the sodium extension, and without it backups cannot be made. Ask your hosting to enable it.', 'apg-backup-suite' ),
			'not_encrypted'               => __( 'Those backups are not encrypted.', 'apg-backup-suite' ),
			'repository_exists'           => __( 'There are already backups on that destination.', 'apg-backup-suite' ),
			'repository_old'              => __( 'Those backups were made by a development version of APG Backup Suite, in a format it no longer reads. Empty the folder of the destination and make a new backup.', 'apg-backup-suite' ),
			'restart_file'                => __( 'The working file of a restored file was cut several times. Start the restore again.', 'apg-backup-suite' ),
			'path'                        => __( 'That folder cannot be used: write an absolute path.', 'apg-backup-suite' ),
			'refused'                     => __( 'A filter of this website refused a file, so it was not written.', 'apg-backup-suite' ),
			'state_write'                 => __( 'The progress of the job cannot be saved in the database of this website. The activity gives the reason.', 'apg-backup-suite' ),
			'unknown_phase'               => __( 'The job has a step that this version of the plugin does not know. Start it again.', 'apg-backup-suite' ),
		);
		return isset( $texts[ $code ] ) ? $texts[ $code ] : $fallback;
	}

	/**
	 * Why a job failed, always in the words of the user: a code with no text of its own sends to
	 * the activity instead of showing the code (or nothing, in MainWP).
	 *
	 * @param string $code Code of the error of the job.
	 * @return string '' when there was none.
	 */
	public static function failure( $code ) {
		return '' === (string) $code ? '' : self::error( (string) $code, self::error( 'php_error' ) );
	}

	/**
	 * Address of the screen of the backups.
	 *
	 * @return string
	 */
	public static function url_backups() {
		return is_multisite() ? network_admin_url( 'settings.php?page=apg-backup-suite' ) : admin_url( 'options-general.php?page=apg-backup-suite' );
	}

	/**
	 * Format of a date with its time, as the website shows them.
	 *
	 * @return string
	 */
	public static function date_format() {
		return get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
	}

	/**
	 * Message of a row of the activity, in the words of the user. The log keeps it in English
	 * (so the export and the support read the same), and an error keeps its code.
	 *
	 * @param string $message Message as logged.
	 * @param array  $context Data of the row.
	 * @return string
	 */
	public static function log_message( $message, array $context = array() ) {
		$texts = array(
			'Job started'                                  => __( 'Job started', 'apg-backup-suite' ),
			'Job finished'                                 => __( 'Job finished', 'apg-backup-suite' ),
			'Job cancelled'                                => __( 'Job cancelled', 'apg-backup-suite' ),
			'The passphrase was not saved: a destination does not answer' => __( 'The passphrase was not saved: a destination does not answer', 'apg-backup-suite' ),
			'The job was stopped: it did not move on' => __( 'The job was stopped: it did not move on', 'apg-backup-suite' ),
			'The last step was cut halfway: the job goes on' => __( 'The last step was cut halfway: the job goes on', 'apg-backup-suite' ),
			'The server is busy: the backup waits'         => __( 'The server is busy: the backup waits', 'apg-backup-suite' ),
			'Another website of the server is working: the job waits for its turn' => __( 'Another website of the server is working: the job waits for its turn', 'apg-backup-suite' ),
			'The turn of the server does not come: the job goes on without it' => __( 'The turn of the server does not come: the job goes on without it', 'apg-backup-suite' ),
			'Phase finished'                               => __( 'Phase finished', 'apg-backup-suite' ),
			'Backup prepared'                              => __( 'Backup prepared', 'apg-backup-suite' ),
			'Files listed'                                 => __( 'Files listed', 'apg-backup-suite' ),
			'Files stored'                                 => __( 'Files stored', 'apg-backup-suite' ),
			'Database stored'                              => __( 'Database stored', 'apg-backup-suite' ),
			'Backup finished'                              => __( 'Backup finished', 'apg-backup-suite' ),
			'Old backups deleted'                          => __( 'Old backups deleted', 'apg-backup-suite' ),
			'Repeated files deleted from the destination'  => __( 'Repeated files deleted from the destination', 'apg-backup-suite' ),
			'Room on the destination not saved now'        => __( 'Room on the destination not saved now', 'apg-backup-suite' ),
			'Backup asked by the administrator of a site'  => __( 'Backup asked by the administrator of a site', 'apg-backup-suite' ),
			'Restore of a site asked by its administrator' => __( 'Restore of a site asked by its administrator', 'apg-backup-suite' ),
			'Permissions of the administrators of the sites saved' => __( 'Permissions of the administrators of the sites saved', 'apg-backup-suite' ),
			'Permissions of the roles saved'               => __( 'Permissions of the roles saved', 'apg-backup-suite' ),
			'The backups take more than the space limit and no more can be deleted' => __( 'The backups take more than the space limit and no more can be deleted', 'apg-backup-suite' ),
			'Backups on the destination checked'           => __( 'Backups on the destination checked', 'apg-backup-suite' ),
			'The backups on the destination are damaged'   => __( 'The backups on the destination are damaged', 'apg-backup-suite' ),
			'Some pieces of the backups kept are in no index: nothing more is deleted' => __( 'Some pieces of the backups kept are in no index: nothing more is deleted', 'apg-backup-suite' ),
			'A folder cannot be read and is not in the backup' => __( 'A folder cannot be read and is not in the backup', 'apg-backup-suite' ),
			'File gone before being read'                  => __( 'File gone before being read', 'apg-backup-suite' ),
			'Table deleted during the backup'              => __( 'Table deleted during the backup', 'apg-backup-suite' ),
			'The copy by e-mail needs a passphrase: the database never travels in clear' => __( 'The copy by e-mail needs a passphrase: the database never travels in clear', 'apg-backup-suite' ),
			'The copy by e-mail could not start'           => __( 'The copy by e-mail could not start', 'apg-backup-suite' ),
			'The copy by e-mail could not be made'         => __( 'The copy by e-mail could not be made', 'apg-backup-suite' ),
			'The copy by e-mail is bigger than the size allowed: not sent' => __( 'The copy by e-mail is bigger than the size allowed: not sent', 'apg-backup-suite' ),
			'Copy of the database sent by e-mail'          => __( 'Copy of the database sent by e-mail', 'apg-backup-suite' ),
			'The copy by e-mail could not be sent'         => __( 'The copy by e-mail could not be sent', 'apg-backup-suite' ),
			'Content exported'                             => __( 'Content exported', 'apg-backup-suite' ),
			'Content imported'                             => __( 'Content imported', 'apg-backup-suite' ),
			'Damaged table repaired'                       => __( 'Damaged table repaired', 'apg-backup-suite' ),
			'A damaged table could not be repaired'        => __( 'A damaged table could not be repaired', 'apg-backup-suite' ),
			'Damaged table found'                          => __( 'Damaged table found', 'apg-backup-suite' ),
			'A damaged table goes in the backup as it was in the last one' => __( 'A damaged table goes in the backup as it was in the last one', 'apg-backup-suite' ),
			'A damaged table is not in the backup'         => __( 'A damaged table is not in the backup', 'apg-backup-suite' ),
			'Table optimized before its backup'            => __( 'Table optimized before its backup', 'apg-backup-suite' ),
			'Restore prepared'                             => __( 'Restore prepared', 'apg-backup-suite' ),
			'Restore compared'                             => __( 'Restore compared', 'apg-backup-suite' ),
			'Tables restored'                              => __( 'Tables restored', 'apg-backup-suite' ),
			'Restore finished'                             => __( 'Restore finished', 'apg-backup-suite' ),
			'Sites put back in the network'                => __( 'Sites put back in the network', 'apg-backup-suite' ),
			'A foreign key could not be put back'          => __( 'A foreign key could not be put back', 'apg-backup-suite' ),
			'User of the site not restored: its name or e-mail belongs now to another user' => __( 'User of the site not restored: its name or e-mail belongs now to another user', 'apg-backup-suite' ),
			'Backup of another website: addresses, folders and prefix are changed' => __( 'Backup of another website: addresses, folders and prefix are changed', 'apg-backup-suite' ),
			'Restore not started: the backup before it failed' => __( 'Restore not started: the backup before it failed', 'apg-backup-suite' ),
			'Restore stopped: a part before it did not finish' => __( 'Restore stopped: a part before it did not finish', 'apg-backup-suite' ),
			'Personal data anonymized'                     => __( 'Personal data anonymized', 'apg-backup-suite' ),
			'Backup exported'                              => __( 'Backup exported', 'apg-backup-suite' ),
			'Space freed on the destinations'              => __( 'Space freed on the destinations', 'apg-backup-suite' ),
			'Generated styles and scripts deleted, to be made again' => __( 'Generated styles and scripts deleted, to be made again', 'apg-backup-suite' ),
			'Restore test passed'                          => __( 'Restore test passed', 'apg-backup-suite' ),
			'Restore of a downloaded backup started'       => __( 'Restore of a downloaded backup started', 'apg-backup-suite' ),
			'Restore of a downloaded backup finished'      => __( 'Restore of a downloaded backup finished', 'apg-backup-suite' ),
			'Backup uploaded to import'                    => __( 'Backup uploaded to import', 'apg-backup-suite' ),
			'Site created to receive a backup'             => __( 'Site created to receive a backup', 'apg-backup-suite' ),
			'UpdraftPlus restore started'                  => __( 'Restore of a backup of UpdraftPlus started', 'apg-backup-suite' ),
			'UpdraftPlus restore finished'                 => __( 'Restore of a backup of UpdraftPlus finished', 'apg-backup-suite' ),
			'Restore test found problems'                  => __( 'Restore test found problems', 'apg-backup-suite' ),
			'A piece of the backup is not right on the destination' => __( 'A piece of the backup is not right on the destination', 'apg-backup-suite' ),
			'The first backup after the switch did not pass its test: the old plugin stays on' => __( 'The first backup after the switch did not pass its test: the old plugin stays on', 'apg-backup-suite' ),
			'The test reads again what it found wrong'     => __( 'The test reads again what it found wrong', 'apg-backup-suite' ),
			'No backup before the update: another job is running' => __( 'No backup before the update: another job is running', 'apg-backup-suite' ),
			'The job gives way to a more urgent one and goes on after it' => __( 'The job gives way to a more urgent one and goes on after it', 'apg-backup-suite' ),
			'The job set aside goes on'                    => __( 'The job set aside goes on', 'apg-backup-suite' ),
			'Old backups are not deleted while a conversion waits for this backup: the next one does it' => __( 'Old backups are not deleted while a conversion waits for this backup: the next one does it', 'apg-backup-suite' ),
			'The backup before the update did not finish in time; the update goes on' => __( 'The backup before the update did not finish in time; the update goes on', 'apg-backup-suite' ),
			'File not written: a filter refused it'        => __( 'File not written: a filter refused it', 'apg-backup-suite' ),
			'More files refused by a filter are not listed' => __( 'More files refused by a filter are not listed', 'apg-backup-suite' ),
		);
		if ( isset( $texts[ $message ] ) ) {
			return $texts[ $message ];
		}
		if ( ! empty( $context['code'] ) ) {
			return self::error( (string) $context['code'], (string) $message );
		}
		return (string) $message;
	}

	/**
	 * Data of a row of the activity as "name: value" pairs, sizes and times readable.
	 *
	 * @param array $context Data of the row.
	 * @return array Label => value, both plain text.
	 */
	public static function log_details( array $context ) {
		$labels = array(
			'type'              => __( 'Kind', 'apg-backup-suite' ),
			'what'              => __( 'What', 'apg-backup-suite' ),
			'destination'       => __( 'Destination', 'apg-backup-suite' ),
			'parts'             => __( 'Parts', 'apg-backup-suite' ),
			'phase'             => __( 'Phase', 'apg-backup-suite' ),
			'seconds'           => __( 'Time', 'apg-backup-suite' ),
			'steps'             => __( 'Steps', 'apg-backup-suite' ),
			'files'             => __( 'Files', 'apg-backup-suite' ),
			'bytes'             => __( 'Size', 'apg-backup-suite' ),
			'read'              => __( 'Files read', 'apg-backup-suite' ),
			'files_read'        => __( 'Files read', 'apg-backup-suite' ),
			'objects_new'       => __( 'Files uploaded', 'apg-backup-suite' ),
			'bytes_new'         => __( 'New data', 'apg-backup-suite' ),
			'tables'            => __( 'Tables', 'apg-backup-suite' ),
			'changed_blocks'    => __( 'Changed blocks', 'apg-backup-suite' ),
			'snapshot'          => __( 'Backup', 'apg-backup-suite' ),
			'snapshots'         => __( 'Backups', 'apg-backup-suite' ),
			'used'              => __( 'Space used', 'apg-backup-suite' ),
			'limit'             => __( 'Limit', 'apg-backup-suite' ),
			'moved'             => __( 'Versions moved to the history', 'apg-backup-suite' ),
			'uploaded'          => __( 'Files uploaded', 'apg-backup-suite' ),
			'versions'          => __( 'Versions', 'apg-backup-suite' ),
			'deleted'           => __( 'Files deleted from the website', 'apg-backup-suite' ),
			'deleted_snapshots' => __( 'Backups deleted', 'apg-backup-suite' ),
			'deleted_versions'  => __( 'Old versions deleted', 'apg-backup-suite' ),
			'files_same'        => __( 'Files already equal', 'apg-backup-suite' ),
			'tables_same'       => __( 'Tables already equal', 'apg-backup-suite' ),
			'folder'            => __( 'Folder', 'apg-backup-suite' ),
			'path'              => __( 'File', 'apg-backup-suite' ),
			'table'             => __( 'Table', 'apg-backup-suite' ),
			'from'              => __( 'From', 'apg-backup-suite' ),
			'to'                => __( 'To', 'apg-backup-suite' ),
			'update'            => __( 'Update', 'apg-backup-suite' ),
			'sites'             => __( 'Sites', 'apg-backup-suite' ),
			'site'              => __( 'Site', 'apg-backup-suite' ),
			'user'              => __( 'User', 'apg-backup-suite' ),
			'permissions'       => __( 'Permissions', 'apg-backup-suite' ),
			'roles'             => __( 'Roles', 'apg-backup-suite' ),
			'users_created'     => __( 'Users created', 'apg-backup-suite' ),
			'code'              => __( 'Code', 'apg-backup-suite' ),
			'retry'             => __( 'Attempt', 'apg-backup-suite' ),
			'missing_files'     => __( 'Missing files', 'apg-backup-suite' ),
			'damaged_files'     => __( 'Damaged files', 'apg-backup-suite' ),
			'anonymized'        => __( 'Rows anonymized', 'apg-backup-suite' ),
			'rows'              => __( 'Rows', 'apg-backup-suite' ),
			'problems'          => __( 'Problems', 'apg-backup-suite' ),
			'objects'           => __( 'Pieces', 'apg-backup-suite' ),
			'zips'              => __( 'Zip files', 'apg-backup-suite' ),
			'database'          => __( 'Database', 'apg-backup-suite' ),
			'refused'           => __( 'Files refused by a filter', 'apg-backup-suite' ),
			'resend'            => __( 'Sent again by the next backup', 'apg-backup-suite' ),
			'error'             => __( 'Error', 'apg-backup-suite' ),
			'origin'            => __( 'Origin', 'apg-backup-suite' ),
			'why'               => __( 'Why', 'apg-backup-suite' ),
			'from_copy'         => __( 'Rows from the last backup', 'apg-backup-suite' ),
			'unread'            => __( 'Not read', 'apg-backup-suite' ),
			'repaired'          => __( 'Tables repaired', 'apg-backup-suite' ),
			'damaged'           => __( 'Damaged tables', 'apg-backup-suite' ),
		);
		$out    = array();
		foreach ( $context as $key => $value ) {
			if ( 'why' === $key ) {
				$value = APG_Backup_Tablas::why_text( (string) $value );
			}
			$label = isset( $labels[ $key ] ) ? $labels[ $key ] : ucfirst( str_replace( '_', ' ', (string) $key ) );
			if ( is_array( $value ) ) {
				$value = implode( ', ', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
			} elseif ( is_bool( $value ) ) {
				$value = $value ? __( 'yes', 'apg-backup-suite' ) : __( 'no', 'apg-backup-suite' );
			} elseif ( is_numeric( $value ) && ( false !== strpos( (string) $key, 'bytes' ) ) ) {
				$value = size_format( (float) $value, 1 );
			} elseif ( 'seconds' === $key && is_numeric( $value ) ) {
				$value = (int) $value >= 60 ? sprintf( /* translators: 1: minutes, 2: seconds */ __( '%1$d min %2$d s', 'apg-backup-suite' ), floor( $value / 60 ), $value % 60 ) : sprintf( /* translators: %d: seconds */ __( '%d s', 'apg-backup-suite' ), $value );
			} elseif ( is_numeric( $value ) ) {
				$value = number_format_i18n( (float) $value );
			}
			$out[ $label ] = (string) $value;
		}
		return $out;
	}

	/**
	 * What a problem found by the test of a restore means.
	 *
	 * @param string $kind missing, damaged or size.
	 * @return string
	 */
	public static function problem( $kind ) {
		$texts = array(
			'missing' => __( 'a piece is on no destination', 'apg-backup-suite' ),
			'damaged' => __( 'a piece is damaged or cannot be decrypted', 'apg-backup-suite' ),
			'size'    => __( 'the file does not add up to its size', 'apg-backup-suite' ),
		);
		return isset( $texts[ $kind ] ) ? $texts[ $kind ] : $kind;
	}

	/**
	 * Suggested text for the privacy policy of the website (Settings › Privacy › Policy guide).
	 *
	 * @return void
	 */
	public static function privacy_policy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text  = '<p class="privacy-policy-tutorial">' . esc_html__( 'APG Backup Suite makes backups of the website, its database included. Adapt this text to your destinations, their country and how long you keep the backups.', 'apg-backup-suite' ) . '</p>';
		$text .= '<strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'apg-backup-suite' ) . ' </strong>';
		$text .= '<p>' . esc_html__( 'To protect your data against loss, we keep backups of this website, which include the personal data you give us. The backups are kept for a limited time; after that they are deleted. They are only used to restore the website after a failure, and are never shared with anyone else.', 'apg-backup-suite' ) . '</p>';
		$text .= '<p class="privacy-policy-tutorial">' . esc_html__( 'If the backups go to Google Drive, Dropbox, OneDrive or Box: the access to the account is granted and renewed through the server of APG Backup Suite (artprojectgroup.es), which sees that permission but never the backups. Name the provider and its country in your text.', 'apg-backup-suite' ) . '</p>';
		wp_add_privacy_policy_content( 'APG Backup Suite', wp_kses_post( $text ) );
	}
}
