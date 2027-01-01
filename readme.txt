=== APG Backup Suite ===
Contributors: artprojectgroup
Donate link: https://artprojectgroup.com/shop/donation
Tags: backup, incremental backup, restore, google drive, dropbox
Requires at least: 6.6
Tested up to: 7.2
Stable tag: 0.3.2
Requires PHP: 7.4
License: GNU General Public License v3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Truly incremental backups of files and database to FTP, Amazon S3, Google Drive, Dropbox or a folder, with an emergency restorer.

== Description ==
**APG Backup Suite** backs up only what changed since the last backup, both files and database tables, so it works on hosts that forbid full backups and keeps every restore point at the cost of the changes alone. Each backup is still complete: any of them restores the whole website.

= Truly incremental =
* Files: only new or changed files are read and uploaded; the version they replace goes to the history. A plugin updated or installed again sends only the files that are different.
* Database: every table is split into blocks; only the blocks whose fingerprint changed are exported.
* Backups that open without the plugin: the last one is in `files/` file by file, each table in its folder of `database/` as compressed SQL, and the older versions in `history/` under the same path.
* Files that are made again by themselves (styles and scripts of Avada and WPOptimizing, error logs) left out of the backups, and a button to free what the older backups hold of them.
* The latest backups are kept, and what no kept backup needs any more is deleted from the history.
* Files bigger than the size you choose and the tables you exclude are left out.

= Light on the website =
* Short resumable steps that run with only APG Backup Suite loaded (the other plugins stay out, except WPOptimizing 0.4.0 or later, which works together with it).
* Automatic updates wait while a backup runs: a backup never mixes two versions of a plugin.

= Destinations =
* A folder of the server (useful with a mounted NAS).
* FTP and FTPS (explicit TLS), with resumable uploads and a fallback for servers that do not resume.
* Amazon S3, with multipart uploads.
* Google Drive and Dropbox, connected with one click: the plugin only sees its own folder.

= Restore =
* The whole website, its whole database or both, as it was at the moment of any backup.
* Only what differs is written, and a backup of the current state is made first, so any restore can be undone.
* Emergency restorer that works even when WordPress does not start, protected with its own key.
* Restorer for a new host: a ZIP that is uploaded to an empty host, brings WordPress, puts back the files and the database and writes wp-config.php, at the same address.
* Visitors see a maintenance page while a restore runs.
* Download any backup as a ZIP that opens without the plugin: the files in tar.gz and the database in SQL.

= Automatic =
* A daily or weekly backup at the time you choose.
* A backup of a plugin, a theme or WordPress right before updating it (screens, automatic updates, WP-CLI and MainWP).
* Coming from another backup plugin (UpdraftPlus, WPvivid, Duplicator, Duplicator Pro, BackWPup, All-in-One WP Migration, Backuply, Akeeba Backup, BackupBuddy, My WP Backup, Snapshot, Total Upkeep, Backup Migration, Backup Guard, JetBackup, XCloner, Everest Backup, WP STAGING, Prime Mover, WP Time Capsule, BackUpWordPress or WP Database Backup): on activation it brings its settings and destinations, makes and tests the first backup and only then deactivates it.
* Reports by e-mail after every backup, or only when something fails.
* First steps: four questions set up the backups and start the first one.
* Managed from MainWP with the free APG Backup Suite for MainWP extension.
* A home screen with the state of the backups at a glance, and the activity of every backup and restore with filters and search.
* Abilities for the WordPress Abilities API: AI agents and MCP clients can read the state and the list of backups.
* A suggested text for the privacy policy of the website.

= Help on every screen =
Each screen explains its sections and settings in the WordPress Help tab, with a link to the [full documentation](https://artprojectgroup.com/documentation/apg-backup-suite).

= Full version =
The [full version](https://artprojectgroup.com/shop/apg-backup-suite) adds more destinations (SFTP, OneDrive, Azure, WebDAV, Backblaze B2, Cloudflare R2, Wasabi and any S3-compatible storage), several destinations at once, encryption, restore of single plugins, files, tables or network sites, migration, test environments, networks, near real-time backups, WP-CLI and one year of support.

= Translations =
* Español ([**Art Project Group**](https://artprojectgroup.es/)).
* English ([**Art Project Group**](https://artprojectgroup.com/)).

= Technical support =
Technical support for the installation and configuration of **_APG Backup Suite_** is available from [**Art Project Group**](https://artprojectgroup.com/shop/technical-support).

= More information =
Find more about [**APG Backup Suite**](https://artprojectgroup.com/shop/apg-backup-suite) on our website, and read its [documentation in English](https://artprojectgroup.com/documentation/apg-backup-suite) or [en español](https://artprojectgroup.es/documentacion/apg-backup-suite).

= Comments =
Do not forget to leave your comment on:

* [APG Backup Suite](https://github.com/artprojectgroup/apg-backup-suite/issues) on GitHub.
* [Art Project Group](https://www.facebook.com/artprojectgroup) on Facebook.
* [@artprojectgroup](https://x.com/artprojectgroup) on X.

= More plugins =
Remember that you can find more [plugins for WordPress](https://artprojectgroup.com/wordpress-plugins) and more [plugins for WooCommerce](https://artprojectgroup.com/woocommerce-plugins) on [Art Project Group](https://artprojectgroup.com) and on our [WordPress](https://profiles.wordpress.org/artprojectgroup/) profile.

== External services ==
This plugin connects to these services, only for the destinations you add:

* **Your destination.** The backups go from your website to the FTP server, the Amazon S3 bucket ([terms](https://aws.amazon.com/service-terms/), [privacy](https://aws.amazon.com/privacy/)), the Google Drive account ([terms](https://policies.google.com/terms), [privacy](https://policies.google.com/privacy)) or the Dropbox account ([terms](https://www.dropbox.com/terms), [privacy](https://www.dropbox.com/privacy)) you choose, and are read from it to restore them. Nothing goes anywhere else.
* **Connection service of Art Project Group**, at `artprojectgroup.es`, only for Google Drive and Dropbox. The apps of Google and Dropbox belong to Art Project Group and their secrets never leave its server. When you connect an account, the service takes you to Google or Dropbox to allow access and hands your website its refresh token; later, when your website needs to reach the account, it sends that refresh token and the address of the website, and gets back an access token for an hour. The service never receives a file or a backup. [Terms](https://artprojectgroup.com/terms-and-conditions), [privacy](https://artprojectgroup.com/privacy-policy).
* **WordPress.org**, on the Plugins screen only, to show the rating of the plugin.

== Installation ==
1. Upload the `apg-backup-suite` folder to `/wp-content/plugins/`, or install it from *Plugins -> Add New*.
2. Activate it from *Plugins*.
3. Go to *Settings -> APG Backup Suite*, add a destination and make the first backup.

== Frequently asked questions ==
= Configuration is needed? =
The configuration is in *Settings -> APG Backup Suite*:

* *Backups*: *Back up now*, *Files only* and *Database only*, the backups made, *Restore…* and *Download…*.
* *Destinations*: the destination of the backups, and *Test* to check it. Google Drive and Dropbox are connected with *Save and connect*.
* *Activity*: what every backup and restore did, with filters and search.
* *Schedule*: daily, weekly or only by hand, the start time and the day of the week, and the backup before updates.
* *What to back up*: plugins, themes, uploads, other folders, configuration and core, exclusions, a size limit for files and tables left out.
* *Retention*: how many of the latest backups are kept.
* *Reports and alerts*: who receives the e-mails and when.
* *Server load*: seconds per step, low load, light steps and updates while a backup runs.
* *Security and emergency*: maintenance while a restore runs and the *Emergency restore* address and key.
* *Privacy (GDPR)*: the suggested text for the privacy policy.
* *Advanced*: *Remove all data* when the plugin is deleted.

Every screen explains its sections and settings in the *Help* tab at the top.

= Does it work on hosts that forbid backup plugins? =
They forbid full backups. **APG Backup Suite** only copies what changed, both files and tables, and works in short steps that load the server very little.

= What if WordPress does not start? =
Open the address of the emergency restorer (*Security and emergency -> Emergency restore*) and enter its key: it restores the website without WordPress.

= Does it work on a network (multisite)? =
This version is for single websites. The full version backs up and restores networks, also one site alone.

= Does Art Project Group see my backups? =
No. The backups go from your website to your destination directly. For Google Drive and Dropbox, the connection service of Art Project Group only gives your website its access tokens: it never sees a file.

== Screenshots ==
1. Backups: state, back up now and the backups made.
2. Restore: the whole website, its database or both.
3. Destinations: folder of the server, FTP, Amazon S3, Google Drive and Dropbox, with their test.
4. Settings: schedule, content, retention, load and reports.
5. Emergency restorer, without WordPress.

== Changelog ==
= 0.3.2 =
* New: an eye in the password fields shows what is written, as in the passphrase of the encryption.
* Fixed: on websites with a huge number of old versions of their files (above all with backups converted from another plugin), deleting old backups and the restore test ran out of memory.
* Fixed: that test could keep the other websites of the server waiting for almost an hour. It now works in short steps, like everything else, and restoring and exporting take less memory too.
* Fixed: after a crash of the server, a job that had already ended could delay the next backups.

= 0.3.1 =
* Fixed: the backup made before an update, or before a restore, could delete an older one that a test or that restore still needed, and it failed.

= 0.3.0 =
* The backups take less room on every destination: a file with a new date and the same content is no longer sent nor kept again, the lists of the backups go compressed, and a change in a table sends a smaller piece.
* What the older backups keep twice on the destinations is deleted little by little, after each backup, and their lists are compressed. A version before 0.3.0 cannot read these backups.
* Backups, tests and restores take much less memory on websites with many files, and a backup writes far less in the database.
* The test of a backup that takes days no longer holds back the next backups: it gives way to them and goes on afterwards.
* Site Health and the Home screen tell you when the disk of the server is almost full or the working files of the plugin take too much.
* Working folders of the plugin that are no longer in use are deleted on their own.

= 0.2.1 =
* No changes in this version of the plugin: only the number, to match the full version.

= 0.2.0 =
* A damaged table that stops the database when it is read no longer stops the backup nor brings the database down again and again: it is not read any more, its last good version goes in the backup, and you are told on the Home screen, in Site Health and by e-mail.
* Fixed: a table with a column named "k" went in the backup without part of its rows. The next backup sends it whole.
* The backup before an update takes much less memory on websites with many files, and a job that always runs out of memory at the same place stops in minutes, not after an hour.

= 0.1.24 =
* E-mails: a scheduled backup that keeps failing for the same reason sends its notice once a day, not after every attempt.

= 0.1.23 =
* A backup no longer asks the object cache (Redis) for anything halfway through a table: when that connection was lost, each step could be cut at the same place.
* When a step is cut, the activity says what really ended it (memory, the object cache, another plugin) and whether it was reading, packing or sending the table; the failure e-mail gives that cause.

= 0.1.22 =
* Coming from another backup plugin: the old plugin is really deactivated once the first backup passes its test. Up to now it could be noted as deactivated and go on making its own backups; those websites are put right on their own, once.
* Site Health and the home screen warn when another plugin also makes scheduled backups, and the last backup shown counts the one made before an update.
* The notice of a full disk no longer speaks of a restored file when what failed is a backup.

= 0.1.21 =
* Hours of the scheduled backups: one with only the old backups left to delete ends, instead of keeping its place until the next night, and the status and the dashboard say when a waiting backup goes on.

= 0.1.20 =
* Restore test: with many files missing on an FTP destination it took hours, with the backups waiting for it; it now notes each one at once, and the status counts them too.

= 0.1.19 =
* Server load: only one website of the same server works on its backups at a time; the others wait for their turn, and the status says so. Backups asked for by hand or before an update do not wait.

= 0.1.18 =
* Backups: the next step of a job is no longer lost when WordPress runs its scheduled tasks at the same time, and the notice «could_not_set» of `apg_backup_paso` no longer fills the error log.

= 0.1.17 =
* Destinations: changing the folder or the server of a destination while a backup runs now stops that backup, instead of leaving half of it in each folder and every later backup incomplete.
* Restore test: what it finds missing or damaged is sent again by the next backup, which comes out whole; the activity says what is wrong with each piece.
* Restore test: a file that is not on the destination is noted at once, without trying for hours, and tables with values of several megabytes are no longer taken for damaged.
* E-mails: warnings now come in the language of the e-mail, which is that of whoever receives it when that user has chosen one.
* Languages: websites in Catalan, Galician, Basque and the Spanish of other countries show the plugin in Spanish, no longer in English.

= 0.1.16 =
* Conversion of old backups: scheduled backups, those after changes and those asked for by hand no longer wait for it to end; it is set aside and goes on afterwards.

= 0.1.15 =
* Updates: several visits at the same moment, right after the plugin is updated, no longer end one of them in an error.

= 0.1.14 =
* Errors: every job that fails says why in plain words on every screen, in the e-mails and in MainWP, instead of an internal code or nothing; the activity adds the technical detail.

= 0.1.13 =
* Notice of the switch from another backup plugin: its links and buttons are laid out well on every screen, also on Updates.

= 0.1.12 =
* Updates with a backup before them: the website also stays open while the package is downloaded and unpacked, and closes only while its files are put in place.

= 0.1.11 =
* Updates with a backup before them: the website stays open while the backup is made, and no longer stays in maintenance for 10 minutes if the server cuts the request.

= 0.1.10 =
* The scheduled tasks of WordPress and of other plugins no longer go back to overdue while a job runs, nor does the notice that they do not run appear because of it.
* Test of a restore: a destination that stops answering for a while is waited for, instead of giving the backup as damaged.
* FTP: an upload that ends up bigger than its file starts again instead of failing every time, and a cut connection no longer makes a file look missing.
* The notice of the last backup counts from when it finished, not from when it started.

= 0.1.9 =
* Coming from another backup plugin: the destinations it had switched off come too, switched off, and the notice names them.
* Coming from JetBackup: a destination switched off no longer comes switched on.
* The results of buttons such as Test come in the language of the screen also when another plugin changes the language of the request.

= 0.1.8 =
* A backup that stands still stops with an error that says why, instead of repeating the same step for days.
* Backups cut on servers without a working cron go on with any visit, or when MainWP asks for their status.
* New notices: the scheduled tasks of WordPress do not run, or the job that is running does not move on.
* FTP: big files reach the servers that do not resume uploads.
* The results of the windows are shown in the language of the screen.

= 0.1.7 =
* Test of the destination: the result opens in a window, with what to try when it fails, and the table keeps its shape.
* FTP: a server pasted as an address, or with a colon left at its end, now connects.

= 0.1.6 =
* Destinations and list of backups: every button is in sight on small screens.
* Websites that cannot call themselves: backups no longer wait a minute between steps.
* Restore without the backup before it: the question and the notice now say so.

= 0.1.5 =
* Restore on a new hosting: the message of each step is no longer shown twice.

= 0.1.4 =
* Backups of the full version whose encryption was switched on or off are restored too.

= 0.1.3 =
* Dropbox: backups no longer stand still for more than a minute on some servers.
* A backup whose step is cut by the server goes on in seconds, and the activity says where it was cut.

= 0.1.2 =
* Free space: it can be asked for while a backup runs, and starts when it ends.
* The status of a backup says when it is waiting because the server is busy.

= 0.1.1 =
* Dropbox: small files are uploaded several at a time, so backups take much less.
* Dropbox: the progress of the backup is updated every few seconds.

= 0.1.0 =
* Initial release.

== Upgrade Notice ==
= 0.3.2 =
Deleting old backups and the restore test no longer run out of memory on websites with a huge number of old versions.

= 0.3.1 =
A test or a restore no longer fails because the backup made before it deleted one it needed.

= 0.3.0 =
The backups take less room on the destinations, and those of big websites need much less memory.

= 0.2.1 =
No changes: only the number, to match the full version.

= 0.2.0 =
A damaged table no longer stops the backups, and a table with a column named "k" is backed up whole.

= 0.1.24 =
A backup that keeps failing for the same reason sends its notice once a day.

= 0.1.23 =
A lost connection of the object cache (Redis) no longer cuts the backup of a table, and the activity says what ended a step.

= 0.1.22 =
The backup plugin you came from is really deactivated, also on websites where it had stayed on.

= 0.1.21 =
A scheduled backup caught by the end of its hours no longer keeps its place all day.

= 0.1.20 =
The restore test no longer takes hours when many files are missing on an FTP destination.

= 0.1.19 =
Only one website of the same server works on its backups at a time.

= 0.1.18 =
Backups no longer stop for a while when WordPress runs its scheduled tasks.

= 0.1.17 =
Backups with missing files repair themselves with the next backup.

= 0.1.16 =
Backups are made on time also while old backups are converted.

= 0.1.15 =
Safer update on websites with many visits.

= 0.1.14 =
Every job that fails says why in plain words, also in MainWP.

= 0.1.13 =
The notice of the switch from another backup plugin looks right on every screen.

= 0.1.12 =
Websites close only while the files of an update are put in place.

= 0.1.11 =
Websites stay open while the backup before an update is made.

= 0.1.10 =
Important: the scheduled tasks of other plugins no longer go back to overdue while a backup runs.

= 0.1.9 =
The destinations your old backup plugin had switched off come too.

= 0.1.8 =
Backups that stand still stop and say why, and go on without a working cron.

= 0.1.7 =
The test of the destination says what to try when it fails.

= 0.1.6 =
Every button in sight on small screens, and faster backups on websites that cannot call themselves.

= 0.1.5 =
Restore on a new hosting: clearer messages while it works.

= 0.1.4 =
Restores backups of the full version with their encryption switched on or off.

= 0.1.3 =
Backups to Dropbox no longer stand still on some servers.

= 0.1.2 =
Freeing space can be asked for while a backup runs.

= 0.1.1 =
Much faster backups to Dropbox.

= 0.1.0 =
First version.
