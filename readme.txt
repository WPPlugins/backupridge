=== BackupRidge ===

Contributors: stavatech
Tags: backup, restore, migration, cloud backup, database backup
Requires at least: 6.7
Tested up to: 7.0
Stable tag: 1.34.3
Requires PHP: 8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Backups that finish — even on slow shared hosting. Resumable WordPress backup, restore, and migration to S3, R2, FTP, SFTP, and more.

== Description ==

**BackupRidge is the WordPress backup plugin engineered to finish — even on cheap shared hosting.** Most backup plugins assume a fast server, then quietly die when a 30-second PHP limit or a missed WP-Cron event cuts them off. BackupRidge saves a checkpoint at every step and resumes across requests, a watchdog revives stalled jobs, and pacing adapts to your host's measured speed — so a full-site backup completes on hosting where other plugins give up.

Back up your database and files on a schedule, send the archives off-site, restore the whole site or only the pieces you need, and migrate a site to a new domain or host — from a dashboard that reports what actually happened, per destination, with real logs.

= Back up to storage you control =

Every backup can upload to one or more destinations:

* **Amazon S3 backup** — including any S3-compatible service
* **Cloudflare R2 backup**
* **FTP backup** and **SFTP backup** to your own server
* **Local backup** on the web server, protected from direct web access
* **Google Drive backup**, **Dropbox backup**, **OneDrive backup**, and **Backblaze B2 backup** with [BackupRidge Pro](https://backupridge.com/pricing)

Your archives live in accounts *you* own. There is no vendor cloud in the middle, and nothing about restore depends on our servers.

= Built for hosts that kill long requests =

* **Resumable everything** — database export, file archiving, and uploads all checkpoint and continue across requests, so strict execution limits pause a backup instead of killing it.
* **Backup watchdog** — a cron-based watchdog detects stalled jobs (missed cron, loopback failures, hard process kills) and resumes them automatically.
* **Host-aware tuning** — the plugin measures your server's real disk and upload throughput and sizes its work slices, archive parts, and pacing to match.
* **Backup intensity control** — pace backup I/O so a running backup doesn't slow down your live visitors.
* **Split archives** — large sites are split into right-sized numbered parts that upload reliably and download individually.

= Honest by design =

* **Restore is not a paywall.** Restore, including component selection and migration receive, ships in this plugin at no cost — and archives are self-describing, so they restore on a brand-new install too.
* **Per-destination truth.** If a backup reaches two destinations and fails a third, the job says exactly that — no false green checkmarks.
* **Real logs.** Every job writes a readable log you can view and download, plus a one-click diagnostics bundle for support.

= Free Features =

* **Resumable backups** — Long-running backups save progress and resume from the last checkpoint so they finish on any host, including shared hosting with 30-second limits.
* **Database backup** — MySQL/MariaDB export via mysqldump (when available) or native PHP streaming with optional table filtering and row-level resumption.
* **File backup** — Back up wp-content (and optionally the full WordPress root) with exclusion patterns, compression, and optional archive splitting for large sites.
* **Local storage** — Store completed backups on the server filesystem. Optional subfolder under uploads (base: `wp-content/uploads/backupridge`).
* **Remote storage** — Add multiple destinations and upload completed backups to Amazon S3, Cloudflare R2, FTP, or SFTP.
* **Scheduled backups** — Run backups automatically on a daily, weekly, or custom schedule via WP-Cron, with a REST endpoint available for triggering from an external system cron.
* **Restore** — Restore from a local backup, remote storage, or an uploaded archive, with component-level selection (database, themes, plugins, uploads, core) so you only restore what you need.
* **Site migration (receive)** — Bring another WordPress site into this one: upload its backup archive via Import Backup on the Dashboard (split/multi-part archives supported) and restore it — old domain URLs are replaced with this site's URL automatically. The Migrate admin page handles live site-to-site transfer (receiving a push sent from BackupRidge Pro, plus history).
* **WP-CLI discover/import** — `wp backupridge discover` scans for archives already placed under `wp-content/uploads/backupridge/backups/` (e.g. copied over via `scp`) and registers them in Backup History; `wp backupridge import <path>` does the same for a single archive file anywhere on disk. Both are the scriptable equivalent of the Dashboard's "Discover local backups" / "Import Backup" buttons — useful for disaster-recovery runbooks that rebuild a site entirely from the command line.
* **Dashboard** — View backup status, history, progress, and logs. Start, stop, continue, or retry backups from the admin UI.
* **Backup watchdog** — A cron-based watchdog recovers backups that stall due to missed cron events or loopback failures.
* **Custom backup filenames** — Choose a filename prefix (BackupRidge, site URL, or site name) with automatic date/time stamping.
* **Multi-part downloads** — Download each archive part from the dashboard, or use Download All to queue sequential direct downloads (reliable on shared hosting).
* **Log viewer** — Browse and download per-job log files directly from the admin UI.
* **Webhook notifications** — Optional HTTP POST after a successful and/or failed backup (you choose): generic JSON, Slack incoming webhook, or Discord webhook format; URL, format, and which outcomes to notify are in Settings.
* **Update-screen warning** — See a notice on WordPress update screens when no backup has been created in the last 24 hours.

= Pro Features =

* **More cloud providers + OAuth** — Connect Google Drive, Dropbox, OneDrive, and Backblaze B2 with easy OAuth sign-in—no manual API keys required.
* **Incremental backups** — Only back up files that changed since the last run, reducing time and storage.
* **Archive encryption** — AES-256-GCM authenticated encryption for backup archives before upload (legacy AES-256-CBC archives are still decryptable for restore). The encryption key can be downloaded from Settings → Encryption and imported on another site — save a copy before you need it, since the key lives only on this site and encrypted backups cannot be recovered without it.
* **Advanced scheduling** — Multiple independent schedules with time-of-day, day-of-week, 5-field cron expression support, and per-schedule settings overrides.
* **Backup verification** — SHA-256 integrity checks on every archive part after backup completes.
* **System cron integration** — Managed system cron setup and WP-CLI commands for triggering and automating backups, instead of relying on WP-Cron.
* **Custom filename templates** — Build filenames from placeholders (`{type}`, `{seq}`, and more) instead of a fixed prefix.

= Requirements =

PHP 8.0 or higher, WordPress 6.7 or higher. The backup directory (default `wp-content/uploads/backupridge`) must be writable by the web server.

== Installation ==

1. Upload the plugin zip via Plugins → Add New → Upload, or install it from the WordPress plugin directory.
2. Activate the plugin through the Plugins screen.
3. Go to BackupRidge in the admin menu to configure settings, storage, and schedules.
4. Use the Dashboard to start a manual backup or view history and logs.

For first-time setup, ensure the backup directory (Settings → Backup directory) is writable. The plugin creates `wp-content/uploads/backupridge` by default for backups, logs, and temporary files.

== Frequently Asked Questions ==

= My host has a 30-second PHP limit. Will backups actually complete? =

Yes — this is the problem BackupRidge was built around. A backup runs as a series of short slices: each slice saves a checkpoint before the host's time limit hits, then a WP-Cron event (or a loopback self-call, or even the dashboard status poll) continues from that checkpoint. A watchdog catches jobs that stall because cron never fired. Large sites on slow shared hosting take longer, but they finish.

= Does restoring cost anything, or is it locked behind a license? =

Restore ships in this plugin at no cost, with no nags in the middle of it: full-site restore, component selection (database, themes, plugins, uploads, core), restore from remote storage, and restore of uploaded archives are all included. Each archive embeds a self-describing manifest, so it can be restored on a fresh WordPress install — you are never locked out of your own backups.

= Where are backups stored? =

By default, backups are stored in `wp-content/uploads/backupridge/backups`. In Settings, you can optionally set a subfolder under `wp-content/uploads/backupridge/` (for example `staging/site-a`), but absolute custom paths are not allowed. You can also configure remote storage — Amazon S3, Cloudflare R2, FTP, SFTP, and more with BackupRidge Pro — to upload completed backups off-site. Archives always land in storage accounts you own.

= Can I back up to Google Drive, Dropbox, or OneDrive? =

Yes, with [BackupRidge Pro](https://backupridge.com/pricing), which adds Google Drive backup, Dropbox backup, OneDrive backup, and Backblaze B2 backup with OAuth sign-in. The base plugin includes Amazon S3, Cloudflare R2 (and any S3-compatible service), FTP, SFTP, and local storage.

= Can I resume a backup if it stops? =

Yes. BackupRidge saves progress at regular checkpoints and can resume from the last one. If a backup stalls, click "Continue" on the Dashboard to pick up where it left off. A built-in watchdog also detects stalled backups and re-schedules them automatically.

= Will a backup slow down my site while it runs? =

You can decide. The backup intensity setting (Unrestricted / Light / Moderate / Aggressive) paces file and upload batches so a running backup yields disk and CPU to live visitors. Auto-detect measures your host's disk throughput and recommends a preset; slower hosts get gentler pacing automatically.

= What happens if WP-Cron is unreliable on my host? =

BackupRidge has several fallback mechanisms: a loopback self-call, a cron trigger REST endpoint for system cron, and the ability to run a backup segment during the dashboard status poll. Even on hosts where WP-Cron is disabled or unreliable, backups can make progress whenever someone visits the admin.

= How large a site can BackupRidge handle? =

There is no built-in size limit. Large sites are split into numbered archive parts sized to what your host and storage destination can reliably handle, and every phase — database export, archiving, upload — is resumable, so total runtime is not bounded by any single request. Multi-gigabyte sites complete on slow shared hosts; the work is spread across as many slices as the host needs.

= Can I restore specific parts of a backup? =

Yes. The restore dialog lets you choose which components to restore: database, themes, plugins, uploads, and/or core files. You can optionally save a safety copy of the current database on the server before starting (recommended for large sites only if you accept the extra time).

= Can I migrate a site to this one? =

Yes, at no cost. Upload the backup archive exported from the other site via Import Backup on the Dashboard, then restore it — split (multi-part) archives are supported, and old domain URLs are replaced with this site's URL automatically during restore. The Migrate admin page is for live site-to-site transfer: it can receive a push from another BackupRidge install, and BackupRidge Pro adds pushing a migration directly to another site (including staging clones).

= How do I restore to a new server after the old one is gone? =

Install WordPress and BackupRidge on the new host, then get the backup archive onto it: upload it via Import Backup on the Dashboard, drop the files into `wp-content/uploads/backupridge/backups/` over FTP/SFTP and use Discover local backups, or — if the old site uploaded to remote storage — configure that same destination under Storage and use Find backups in this storage to locate and download it. Restore it from Backup History like any other backup; domain URLs are replaced automatically if you're moving to a new domain. A full step-by-step walkthrough ships with the plugin in `docs/RESTORE_TO_NEW_SITE.md`.

= I'm switching from BackWPup — what do I need to know? =

Scheduled backups, restore, and uploading each backup to several destinations at once are all included in the free version. S3, R2, FTP, SFTP, and local storage need no upgrade; Google Drive, Dropbox, and OneDrive require Pro — the same split BackWPup applies in its paid plans. Keep the backup archives made by your old plugin until BackupRidge has completed a few scheduled runs and you have verified a restore. Releases are incremental and changelog-driven: every version ships with a full changelog entry (see below), and settings are migrated automatically on update.

= I'm switching from All-in-One WP Migration — is there a size limit? =

No. BackupRidge has no size caps on backups, imports, or restores in any version. Large sites are handled by splitting archives into numbered parts and resuming from checkpoints, not by limiting how much data you can move. Backups are standard ZIP archives that any unzip tool can open — there is no proprietary format. Existing `.wpress` archives can't be imported, though: start with a fresh BackupRidge backup of your site instead.

= How does archive splitting work? =

When a backup exceeds the configured maximum archive size, BackupRidge splits it into multiple numbered parts (e.g. `backup_001.zip`, `backup_002.zip`). All parts are uploaded to remote storage and can be downloaded individually or all at once via Download All (sequential direct downloads).

= Import Backup is slow or fails with larger upload chunks. What should I change? =

Import Backup uploads use chunked `admin-ajax` requests. Larger chunks reduce request overhead and are often faster, but each chunk must fit PHP limits.

BackupRidge automatically detects and applies a safe max chunk size from:

* `upload_max_filesize`
* `post_max_size` (minus multipart form overhead)

If uploads fail above a certain chunk size (for example above 8 MB), increase PHP limits so they are above your target:

* `upload_max_filesize = 16M`
* `post_max_size = 24M`

Then set **Settings → Upload → Upload chunk size** to a value below those limits (8 MB in this example). Keep `post_max_size` higher than `upload_max_filesize`.

= What is the difference between this plugin and BackupRidge Pro? =

This plugin is complete backup software, not a demo: resumable full-site backups, scheduling, S3/R2/FTP/SFTP/local storage, full restore, and migration receive are all included, with no artificial limits. [BackupRidge Pro](https://backupridge.com/pricing) adds the OAuth cloud providers (Google Drive, Dropbox, OneDrive, Backblaze B2), incremental backups, archive encryption, backup verification, advanced scheduling, system cron + WP-CLI integration, custom filename templates, and push migration/staging.

= What happens to my backups if BackupRidge disappears? =

You keep everything. Backup archives are standard ZIP files containing your files and a plain SQL export, stored in your own hosting account and your own storage accounts — there is no BackupRidge cloud. Restore runs entirely on your server and never calls our infrastructure. The plugin is GPL-licensed, so the software itself remains yours to run.

= What WordPress and PHP versions are supported? =

WordPress 6.7 or higher and PHP 8.0 or higher. The plugin is tested on WordPress 6.8, 6.9, and 7.0 with PHP 8.0 through 8.3.

= Is the backup directory protected from web access? =

Yes. BackupRidge creates an `.htaccess` file and an `index.php` file in the backup directory to prevent direct web access on Apache and most hosting environments. For Nginx, add a `location` block to deny access to the backup directory.

= What happens to my data if I uninstall the plugin? =

Deleting BackupRidge from Plugins → Installed Plugins removes its settings, scheduled cron events, and its backup storage directory (`wp-content/uploads/backupridge`), including any backup archives stored there. If you want to keep your backups, move or download them to another location, or switch to a remote storage destination, before deleting the plugin. Simply deactivating the plugin (without deleting it) leaves all settings and stored backups untouched.

== Support ==

**Without a license:** please open a thread in BackupRidge's support forum — the Support tab on this plugin's directory page. We read every thread.

**Pro license holders** get a priority support channel: use the **Support** link in the plugin footer (Dashboard, Settings, Log Viewer, etc.) or go directly to [backupridge.com/contact](https://backupridge.com/contact). When your license is active, the in-plugin link automatically carries your license key and plan so your ticket is prioritised at intake.

Whichever channel you use, attaching diagnostics up front avoids back-and-forth over "what PHP version / what host / is cron working?":

* **Log Viewer** (BackupRidge → Logs) — copy or download the log for a specific backup job as plain text.
* **Support Bundle** (also in the Log Viewer) — a one-click report combining your host environment, host capabilities, WP-Cron status, and a redacted summary of your settings. Copy it to your clipboard or download it as a `.txt` file and attach it to your ticket.

== Screenshots ==

1. Dashboard — backup status, history, and one-click start, stop, continue, and retry.
2. Backup in progress — live phase timeline, per-destination upload progress, and an honest ETA.
3. Settings — backup scope, schedules, and the performance and reliability tuning that adapts to your host.
4. Remote Storage — add S3, R2, FTP, SFTP and more destinations, each with a connection test.
5. Restore — choose exactly which components to restore before anything is touched.
6. Log Viewer — the full per-job log, readable and downloadable, plus the one-click Support Bundle.

== External services ==

BackupRidge can upload backup archives to third-party cloud storage services configured by the user. No data is sent to any external service unless the user explicitly configures a storage provider.
Links to backupridge.com and stavatech.no are informational website links and do not receive backup data from the plugin.

= Amazon S3 =

Used to store backup archives via the S3 API. Signed requests with user-provided credentials and backup files are transmitted when the user configures S3 storage.
* [AWS Customer Agreement](https://aws.amazon.com/agreement/)
* [AWS Privacy Notice](https://aws.amazon.com/privacy/)

= Cloudflare R2 =

Used to store backup archives via S3-compatible API calls. Signed requests with user-provided credentials and backup files are transmitted when the user configures R2 storage.
* [Cloudflare Terms](https://www.cloudflare.com/terms/)
* [Cloudflare Privacy Policy](https://www.cloudflare.com/privacypolicy/)

= FTP =

Used to upload backup archives to a host, port, and credentials supplied by the site administrator. Data is transmitted only when the user configures FTP storage.
This connection targets a user-selected server endpoint (self-hosted or third-party chosen by the site owner), so no single provider Terms or Privacy policy applies.

= SFTP =

Used to upload backup archives over SSH file transfer to a host, port, and credentials (or key) supplied by the site administrator. Data is transmitted only when the user configures SFTP storage.
This connection targets a user-selected server endpoint (self-hosted or third-party chosen by the site owner), so no single provider Terms or Privacy policy applies.

= Google Drive (BackupRidge Pro only) =

Not included in the WordPress.org download. When installed separately, BackupRidge Pro can upload backups via the Google Drive API using OAuth and user-granted access. Backup file data and metadata needed for the upload are sent to Google when the user configures this provider and runs a backup. Setup requires enabling the Google Drive API on your Google Cloud project (not only OAuth credentials). See https://backupridge.com/docs/cloud-storage#google-drive

* [Google Terms of Service](https://policies.google.com/terms)
* [Google Privacy Policy](https://policies.google.com/privacy)

= Dropbox (BackupRidge Pro only) =

Not included in the WordPress.org download. When installed separately, BackupRidge Pro can upload backups via the Dropbox API using OAuth. Backup file data is sent to Dropbox when the user configures this provider and runs a backup. Setup requires enabling file permissions on your Dropbox app and clicking Submit in the Permissions tab before OAuth. See https://backupridge.com/docs/cloud-storage#dropbox

* [Dropbox Terms](https://www.dropbox.com/terms)
* [Dropbox Privacy Policy](https://www.dropbox.com/privacy)

= Microsoft OneDrive (BackupRidge Pro only) =

Not included in the WordPress.org download. When installed separately, BackupRidge Pro can upload backups via Microsoft Graph / OneDrive using OAuth. Backup file data is sent to Microsoft when the user configures this provider and runs a backup. Setup requires an Azure app registration with a redirect URI of wp-admin/admin.php (no query string) and account types matching your Microsoft sign-in. See https://backupridge.com/docs/cloud-storage#onedrive

* [Microsoft Services Agreement](https://www.microsoft.com/servicesagreement)
* [Microsoft Privacy Statement](https://privacy.microsoft.com/privacystatement)

= Backblaze B2 (BackupRidge Pro only) =

Not included in the WordPress.org download. When installed separately, BackupRidge Pro can upload backups to Backblaze B2 via the Backblaze B2 Native API. It calls `https://api.backblazeb2.com` to authorize the session with the user-provided Key ID and Application Key, then uploads the backup archive parts. Backup file data is sent to Backblaze only when the user configures this provider and runs a backup.

* [Backblaze Terms of Service](https://www.backblaze.com/company/policy/terms-of-service)
* [Backblaze Privacy Policy](https://www.backblaze.com/company/policy/privacy)

= HTTP webhooks (backup status) =

When webhooks are enabled in Settings, the plugin can send an HTTP POST to the URL you provide after a backup succeeds and/or after it fails, depending on the checkboxes you set. Choices: generic JSON (job id, status, size, duration, timestamp), Slack incoming webhook (JSON with a text field), or Discord webhook (JSON with a content field). Data is sent only to your URL; the receiving service’s terms apply if you use Slack or Discord.

= REST / cron trigger (this plugin) =

Optional: a REST URL with a secret key can be called by system cron so the site can run backup segments without WP-Cron or loopback. Requests go only to the same WordPress site; no third party receives data unless the site owner configures something else.

Preferred authentication: send the key in the `X-BackupRidge-Cron-Key` request header. Legacy `?key=` query authentication remains supported for compatibility, but query strings can be logged by proxies and web servers.

== Source Code ==

This plugin ships its full, human-readable source. Every minified script in `assets/js/dist/` has its un-minified source in `assets/js/src/`, and the minified stylesheet `assets/css/admin.min.css` has its source in `assets/css/admin.css`, inside the same plugin package, so each compiled file can be reviewed and rebuilt. No source is removed during packaging.

Build tools and steps to regenerate the compiled assets:

* Requirements: Node.js 18+ and npm.
* Install dependencies: `npm install`
* Build JS and CSS (terser minifies each `assets/js/src/*.js` into `assets/js/dist/`, and PostCSS/cssnano minifies `assets/css/admin.css` into `assets/css/admin.min.css`): `npm run build`

PHP dependencies are managed with Composer (`composer install`). No third-party JavaScript libraries are bundled in a minified-only form; all shipped scripts are first-party and their sources are included as described above.

== Changelog ==

= 1.34.3 =
**Bugfix release.**

* Fix: WordPress admin pages load normally again in the free version. Versions 1.34.0 through 1.34.2 registered an admin hook for a feature that is not part of the free build, which prevented wp-admin from loading while the plugin was active. The website frontend and scheduled backups were not affected.

= 1.34.2 =
**Bugfix release.**

* Fix: Database restores on MariaDB hosts now commit the final imported table reliably; previously the last table in the dump could fail to persist even though the restore reported success.
* Fix: Backup time-remaining estimates no longer turn far too pessimistic while files are still being scanned, the "throughput is decaying" advisory is no longer raised when a phase is nearly finished, and its suggested remedy now says when the upload part size is already at your host's measured floor.

= 1.34.1 =
**Bugfix release.**

* Fix: The WordPress.org listing correctly shows "BackupRidge Pro" again (a packaging bug had rewritten it to "BackupRidge Advanced").
* Fix: Pinning or unpinning a completed backup no longer corrupts its displayed Duration.
* Fix: The "leftover job temp" advisory no longer counts a running job's own working files as debris from a failed job.
* Fix: The "throughput is decaying" health advisory no longer false-fires during the upload phase on a steady, bursty multipart transfer.

= 1.34.0 =
**Pre-update snapshots with one-click rollback, cross-site adopt/restore, encryption key export, and a ZIP-only archive format.**

* Feature: Pre-update snapshots -- before a plugin, theme, or core update runs (including unattended WP-Cron auto-updates), the plugin takes an automatic snapshot; a new Restore Points widget lets you roll back to it in one click.
* Feature: (Premium) Export and back up the archive-encryption key on its own, so encrypted archives stay restorable even after a fresh WordPress install.
* Feature: New `wp backupridge discover`/`import` WP-CLI commands register existing archive files already on disk as restorable jobs.
* Feature: The adopt flow now recognizes and can restore backups authored by another site or domain -- a rebuilt site, a host move, or a custom filename prefix.
* Feature: Onboarding wizard adds a dedicated "I'm restoring or moving an existing site" branch alongside the fresh-setup path.
* Changed: Backup archives are now ZIP-only; tar.gz support has been removed following its part-convergence and resumption issues.
* Changed: Restore and migration now correct the site URL immediately after the database import, before the full search-and-replace sweep runs.
* Changed: Imported and adopted jobs now persist their full backup manifest for accurate URL and table-prefix detection during restore.
* Fix: A backup that finished archiving could be incorrectly marked failed over entries that were re-archived but not actually a problem.
* Fix: Skipped-file counts are now reported correctly across a backup that resumes more than once.
* Fix: R2/S3 multipart upload completion failures now surface the storage provider's actual error in the job log instead of a generic message.
* Fix: The onboarding wizard now reliably resumes instead of restarting.

= 1.33.0 =
**Faster backups and restores from measured host performance, parallel destination uploads, and a broad set of reliability and accuracy fixes.**

* Feature: Parallel destination uploads -- backups with more than one storage destination can now upload to all of them at the same time instead of one after another. Off by default; Settings suggests enabling it when your setup is a good fit.
* Feature: A completed backup that failed to reach one destination can now be pushed to that destination again afterward, without re-running the whole backup.
* Feature: A "Local temporary files" panel on the Storage page lets you view and remove leftover backup working files immediately.
* Feature: A new notice lets you know when your saved settings no longer match what the plugin has measured about your server, with a one-click way to apply the recommended values.
* Feature: (Premium) Backup verification results are now viewable from the backup history via a "Verify" action.
* Changed: Archive part sizing, restore import pacing, and the measured I/O tier used for tuning are now derived from real backup performance rather than fixed defaults, improving speed most noticeably on fast hosts and remote/S3-type destinations.
* Changed: Database export now writes larger, more efficient statements, reducing export and restore time on large sites.
* Changed: Job log messages label file/entry counts more clearly and report upload progress per part and per destination.
* Fix: A destination that failed partway through an upload could retry indefinitely without succeeding.
* Fix: A backup that finished but failed to reach one of its destinations could be reported as fully successful instead of naming the affected destination.
* Fix: Backup checksum verification could stop partway through a large backup instead of covering every archive part.
* Fix: "Delete local backup after upload" did not delete the local copy.
* Fix: (Premium) Backup verification could report a backup as fully checked even when only part of it was actually checksummed.
* Fix: Clicking "Continue" on a manually stopped backup produced an error page; stopped backups now offer "Retry" instead.
* Fix: Archive part sizing could occasionally run past its time budget and be interrupted by the host mid-write.
* Fix: The backup-health advisor could raise a false slowdown warning during the upload phase.
* Fix: The mobile actions menu on the backup history list did not respond to taps for most actions.
* Fix: A small number of files could be archived twice after a backup resumed from an interruption; this is now flagged in the verification log instead of reading like a normal pass.
* Fix: Several smaller logging, display, and diagnostic accuracy improvements.

= 1.32.0 =
**A new backup intensity setting to pace backups on shared hosting, IO-aware auto-detect, and further reliability fixes for large backups on slow-IO hosts.**

* Added: A "backup intensity" setting (Unrestricted / Light / Moderate / Aggressive) paces file and upload batches, yielding IO/CPU to live site traffic during a backup.
* Added: Auto-detect now measures disk write/read throughput and uses it to recommend a more conservative preset on slow-IO hosts.
* Added: The measured disk I/O tier and throughput are now recorded in the backup manifest and support bundle.
* Fix: The database embed now rotates onto a new archive part first when the part left open by the files phase is already large, instead of embedding into it directly.
* Fix: The resumption attempt-streak ceiling now only counts slices with no forward progress, instead of every slice once the attempt cap is reached.
* Fix: The committed-throughput stall guard now also monitors the database-embed finalize step.
* Fix: Archive part rotation now also considers marginal throughput, not only part size.
* Fix: Several log and status accuracy improvements from a field review of a slow-host backup.

= 1.31.0 =
**Reliability fixes for large backups on slow or resource-constrained hosts, plus quieter progress estimates and rate-limited health-advisory emails.**

* Fix: Archive part rotation now recognizes a hand-off close as forward progress, preventing a full-part budget from repeatedly landing on the same size ceiling during long-running backups.
* Fix: Archive part-size budgeting is now based on usable slice time rather than the full slice, so a full-part rewrite reliably completes within one resumption slice.
* Fix: Added a throughput-based stall guard that detects near-zero committed progress and forces a restart, complementing the existing time-based stall detection.
* Fix: The backup-health advisor now keeps its running state when a phase re-enters, instead of resetting its projections.
* Fix: Estimated time to completion now requires a minimum sample size and is capped for display, preventing implausible multi-hundred-thousand-hour estimates from brief, noisy throughput samples.
* Fix: A user-requested stop mid-slice no longer logs a stray resumption warning after the stop has already been recorded.
* Fix: Job log messages now use plain ASCII dashes, avoiding mojibake in downloaded or emailed logs on some mail clients.
* Changed: Health-advisory emails are now rate-limited per job to avoid repeated notifications for the same ongoing issue.
* Security: Added automated dependency vulnerability scanning to CI.

= 1.30.1 =
**Backup logs are now quieter on long-running jobs.**

* Changed: Backup logs no longer repeat the same job header and per-resumption boilerplate lines on every WP-Cron/self-call segment; status poll lines now only appear with debug logging enabled, and a stalled segment logs an explicit no-progress warning with restart count and elapsed time.

= 1.30.0 =
**Auto-detect improvements: one-click recommended settings, a backup health advisor, and archive reliability fixes for large sites on slow hosts.**

* Feature: Auto-detect's recommended settings can now be applied with one click from a banner, instead of requiring a manual visit to settings.
* Feature: A backup health advisor projects estimated completion time and flags degrading throughput while a job is running, surfacing an early advisory instead of only a final result.
* Feature: The plugin now remembers measured host performance across jobs, so Auto-detect uses previously observed behavior rather than only a fresh probe each time.
* Fix: Archive part size is now bounded by measured close throughput, so a full-part rewrite always fits within a single resumption slice, closing a feedback loop that could shrink a host's flush buffer over the course of a large backup.
* Fix: Plugin auto-update is now deferred while a backup job is active, so an update landing mid-job can no longer change the code a later resumption checkpoint reads.
* Fix: The built-in-exclusion count in the backup log now renders as plain digits on all locales.
* Fix: Fixed a crash affecting `tar.gz` archives across multi-part flushes.
* Fix: Failed jobs now clean up their temporary directory at failure time; the log's built-in-exclusion count no longer includes debris left behind by the plugin's own storage exclusions.

= 1.29.3 =
**Reliability update: more reliable database backups for large sites, plus new remote-storage cleanup tools.**

* Fix: Database backups on hosts with tight per-request time limits could restart the same portion of work indefinitely without completing, when the database was large enough that adding it to the archive didn't fit within a single time slice. The database is now added to the archive in smaller, resumable pieces so backups complete reliably regardless of database size or host speed.
* Fix: If the database export file became unavailable partway through a backup (for example, a disk cleanup timing issue), the backup could complete without including a database export. This condition is now detected and retried automatically, and the backup fails with a clear message if the file never becomes available again.
* Compatibility: Restores now support backups whose database was split into multiple pieces (see above); backups made before this update continue to restore exactly as before.
* Feature: Added a "detected remote orphans" view to find and clean up files left behind in remote storage from interrupted or superseded backups, with per-group delete and dismiss options.
* Fix: The Pro license reactivation prompt now appears correctly when a Pro build has an inactive license.
* Fix: Remote storage retention cleanup now runs before local job-record cleanup, closing a race that could leave orphaned files in remote storage.

= 1.29.2 =
**Reliability update: fixes for slow/tightly-limited hosts, backup verification, and remote storage retention.**

* Fix: On hosts that hard-kill the backup process mid-run, file entries added just before the kill could be silently dropped from the archive while the backup still reported 100% complete. The checkpoint is now only advanced after the archive part has actually been closed, so a kill during close is retried instead of silently skipped.
* Fix: On hosts whose real process-kill limit is shorter than what PHP reports, the backup now detects a stall and shrinks its own timing budget accordingly, instead of repeatedly losing the same slice to the same kill window.
* Fix: Closing a large archive part or embedding a large database export could still be killed mid-operation on a tightly time-limited host; the plugin now learns this host's speed and defers these operations to the next resumption when there isn't enough time left to finish them safely.
* Fix: Files that vanished or became unreadable between the file scan and the archive step were counted as successfully backed up, which could make the archive-completeness check introduced in 1.29.1 fail a backup that was actually complete. These files are now tracked and logged separately instead.
* Fix: A backup that failed for a genuine reason could be automatically resumed and re-run, producing a second, unrelated error and abandoning the archive parts the failed run had already built. A hard failure now cancels any pending continuation and can no longer be resurrected.
* Fix: The backup log's per-component built-in exclusion counts could report far more excluded data than a component actually contained, when multiple components shared the same scan area.
* Fix: Testing an SFTP connection failed for a brand-new destination folder that didn't exist yet, even with fully correct credentials. It now succeeds as long as any parent directory exists, matching how the actual upload creates the folder.
* Fix: If deleting one part of a multi-part backup from remote storage failed, retention cleanup silently left the rest of that backup's parts in place with no indication anything went wrong. A failed deletion now stops only that backup's cleanup and reports the error, without blocking cleanup of other backups.

= 1.29.1 =
**Reliability update: safer backup completion checks, retention fixes, and a new pin-to-keep option.**

* New: Pin a backup to exclude it from automatic retention cleanup, so it stays in place even as older backups are cleaned up.
* New: One-click Support Bundle — export a diagnostics bundle (settings, logs, environment info) to share when contacting support.
* New: Support links now route Free users to the WP.org support forum and licensed users to direct support, based on your plan.
* Fix: Backups now verify the completed archive's file count before marking the job successful, so an incomplete archive is caught immediately.
* Fix: Hardened the backup watchdog against starting a duplicate continuation of a job that was still running, on hosts with slow or irregular cron timing.
* Fix: Backup lock handling now checks whether the process holding the lock is still alive, rather than elapsed time alone, on hosts under heavy load.
* Fix: Retention cleanup no longer removes the newest full-site backup when the most recent run was a database-only backup.
* Fix: Retention cleanup now correctly removes old backups from remote storage destinations in configurations where it previously left extra backups — and extra storage usage — behind.
* Fix: Local and remote copies of the same backup are now retained consistently.
* Fix: Backups added via import or re-attach are now retained in the correct order.
* Fix: Cloud storage file listings are now paginated and correctly distinguish an empty folder from a listing error.
* Fix: Interrupted multipart cloud uploads are now cleaned up automatically instead of leaving incomplete fragments in remote storage.
* Change: The backup log now records built-in exclusion counts and plugin/WordPress/PHP versions, to make diagnosing issues easier.

= 1.29.0 =
**Major update: redesigned incremental backups, Pro push migration & staging, safer restores, and license/security hardening.**

* New (Pro): Direct push migration & staging — push a full site to another WordPress install with pre-flight checks, chunked resumable transfer, automatic URL search-replace, and a post-migration health check. Staging mode clones to a staging target behind a typed production-push confirmation.
* New (Pro): Incremental backups now use a differential model (delta since the last full/baseline) instead of a forward chain. A restore needs only two archives — the baseline plus the chosen differential — removing the old dependency on an unbroken chain of every prior run.
* New: Each archive now embeds a self-describing file manifest (paths, hashes, baseline reference), so restores are deletion-correct and portable — an archive can be restored on a new site, or after a license lapse, without depending on stored site state. Restore remains a free feature.
* New: Backup history now labels each backup as Full or Differential so you can identify the baseline at a glance.
* Fix: Restoring a standalone differential without its baseline is now blocked with a clear explanation instead of silently producing an incomplete site.
* Fix: Retention never prunes a baseline that a later differential still depends on, and manually deleting a depended-on baseline now requires confirmation.
* Fix: Incremental change detection compares file size alongside modification time, so content changes that preserve the original mtime are no longer skipped. Incremental backups also re-baseline automatically on a configurable cadence.
* New: Site migration now performs serialization-safe search-replace across plugin tables (not only core WordPress tables) on the destination.
* Security: Hardened the migration chunk assembler against path traversal via unvalidated identifiers, confining all archive writes and deletes to the migration work area.
* Security (Pro): License plan tiers are now enforced, so a Personal license no longer unlocks Business-tier features. License validation adds a 14-day offline grace period so a license-server outage no longer disables Pro features for paying customers, sends a site-ownership proof on license detail and transfer calls, and includes the license key when connecting cloud storage via Quick Connect.
* Change: Clearer upgrade information — accurate plan names and pricing on the in-plugin upgrade screens, and the readme now documents site migration and the WP-Cron vs. system-cron scheduling split.
* Fix: On a slow or contended host, a batch of many small files during file backup could go long enough without a heartbeat that a background watchdog started a duplicate resumption while the original was still running, silently dropping archive entries while the backup still reported success. The heartbeat now refreshes throughout the batch, not only once it finishes.
* Fix: Uninstalling no longer leaves job-scheduled cron events behind.
* Fix: Removed the "use custom database tables" setting, which never had a backing implementation.

= 1.28.8 =
* Fix: On a Pro install, the "Go Pro" upgrade link in the page header kept showing even after successfully activating a license, and the header never showed a badge for the active plan. Pro now shows an "Activate License" prompt only while unlicensed, and the plan's badge once a license is active.

= 1.28.7 =
* Fix: During restore, a brief window existed where a concurrent status check could see the source backup's job as still "running" and start it again, overwriting the backup archive while it was being restored from. Restore now holds the source job's lock for its full duration so this can't happen.
* Fix: A backup restored from a mysqldump-based export could resurrect and re-run its own source backup job, overwriting the original archive, because the exported database dump included the plugin's own in-progress job data. Database exports now exclude this data, matching the existing PHP-export path.
* Fix: A backup could run twice in a row and duplicate its database dump in the archive when two internal triggers (e.g. a manual start and a scheduled resumption check) raced to start the same job within the same second. The second trigger now always sees the job's true up-to-date status instead of a stale cached copy.
* Fix: Large-file backups could produce an oversized archive part exceeding the configured maximum size; the flush threshold is now capped by the space actually remaining in the current part.
* Fix: Restores could appear frozen for 20+ seconds on modern hosts due to an overly conservative pause between each database table; the pause is now much shorter while remaining safe for older MySQL versions.
* Fix: Backup log filenames now consistently match their corresponding archive filenames.
* Change: Removed the plugin's custom dark-mode styling, which only recolored the plugin's own content area and looked inconsistent with the rest of the WordPress admin.

= 1.28.6 =
* Fix: On slow hosts, a large backup could log "completed successfully" while actually storing nothing — the finished archive was lost when a background watchdog restarted the job during the final archive step (embedding the database and closing the archive). That final step is now reliable: it keeps the job alive while it runs, resumes correctly if interrupted, and — as a safety net — the backup now fails with a clear error instead of reporting success when no archive was produced. If you run large backups on a slow host, please run a fresh backup and confirm it completes with archives present.
* Change: Per-component backup log lines now report each component's full file count instead of only the files added in the final resumption segment, so the log accurately reflects how much was archived.

= 1.28.5 =
* Fix: Backups containing a few very large files now split into properly-sized parts instead of one oversized part that could far exceed the configured maximum (and be rejected by storage providers with a per-file size limit). The time limit is also checked while those large files are added, so backups still pause and resume in time on slow hosts.
* Change: Clearer backup logs — a missing optional mu-plugins directory is now logged as informational rather than an error, and a remote upload that continues across requests logs "Resuming provider" instead of "Starting provider".

= 1.28.4 =
* Fix: When a backup moves many large archive parts into local storage on a slow host, it now pauses and resumes cleanly between parts instead of risking a timeout part-way through the transfer.
* Change: Clarified the "Resumption attempts" setting — it is now labelled a soft limit, with help text explaining that it never fails a backup on its own (a genuinely stuck backup is stopped automatically by stall detection).

= 1.28.3 =
* Fix: On hosts that allow longer PHP execution, backups now run in fewer, longer segments instead of restarting roughly every 90 seconds. This cuts resumption overhead and the number of background hand-offs on large sites; total backup time is unchanged on restrictive hosts.
* Fix: A backup that stops making progress is now detected and stopped with a clear error after several idle resumptions, instead of resuming indefinitely. This closes a gap where a stuck database-export or upload phase could loop forever.
* Fix: Split archive parts no longer exceed the configured maximum part size. Previously a single batch of files could push a part well over the limit, which could cause a remote destination with a hard per-part size limit to reject the upload.
* Change: The backup log is more diagnostic. It now warns (with the specific reason) when the slower pure-PHP archive method is used, and lists the largest subdirectories by file count in each component, making it easier to spot and exclude caches or other bloat that slow backups down.

= 1.28.2 =
* Change: Backup downloads now run through WordPress's standard request handling instead of a separate download script. This improves compatibility with hosts that block direct PHP execution under the uploads directory. Existing download links keep working; no action is required.
* Security: Removed all directly-accessible standalone PHP files from the plugin and stopped writing any PHP into the uploads directory.

= 1.28.1 =
* Fix: Dropbox uploads failed with a "not_found" error because the upload session id was parsed incorrectly, and files were written to a doubled "/backups/backups/" path. Both are resolved.
* Fix: OneDrive and Google Drive uploads now send the correct total file size in the Content-Range header, so OneDrive no longer rejects chunks and Google Drive reliably finalizes the uploaded file.
* Fix: Backblaze B2 uploads now stream large archives via the B2 large-file API instead of loading the whole file into memory, eliminating out-of-memory fatals on large backups.
* Fix: Each remote destination now keeps its own resumable-upload checkpoint, preventing one provider from reusing another provider's in-progress upload when the same archive is sent to multiple destinations.
* Fix: A backup destination that exhausts its retries is now recorded and skipped on later resumptions, so an unreachable destination can no longer loop a backup indefinitely; the backup completes with warnings instead.
* Fix: Resuming between destinations now advances the resumption counter correctly, preventing duplicate work and intermittent upload errors during multi-destination backups.

= 1.28.0 =
* New: S3 and Cloudflare R2 destinations now include a cleanup tool to list and abort orphaned incomplete multipart uploads left behind by interrupted backups. AWS and R2 charge for stored parts until they are explicitly aborted; the new admin endpoints expose this via the storage settings page.
* Fix: Google Drive, Dropbox, and OneDrive uploads now stream archive data in chunks instead of loading the entire file into memory, eliminating out-of-memory fatals when uploading large archives. Google Drive additionally recovers the server-side byte offset on WP-Cron resumption so interrupted uploads continue cleanly.
* Fix: Out-of-memory fatals during the upload phase now show a specific message advising users to reduce the maximum archive size (Settings → Archive) rather than the generic batch-size message, which does not apply to upload memory usage.
* Fix: Eleven upload pipeline stability fixes: multipart upload abort on failure, per-provider retry budget enforcement, resumption slice guard to prevent starvation, progress stall detection, and more.

= 1.27.1 =
* Fix: Resolved an infinite resumption loop during the upload phase when `resumption_slice_seconds` is configured and one or more remote providers fail before an S3/R2 destination. The per-provider retry delay could exhaust the execution slice budget, causing the S3 chunked upload to yield immediately on every segment without sending any data. The retry delay now yields the slice instead of blocking when the deadline is approaching. Additionally, already-completed provider uploads are now preserved across resumption segments so they are not re-run unnecessarily.

= 1.27.0 =
* New: Upload failures are now logged per provider and recorded in job history. Jobs that succeed to at least one destination (but fail others) complete with a "Complete with Warnings" status and a yellow badge, keeping them restorable while surfacing the partial failure.
* New: Storage providers that fail a connection test are marked "Unavailable" and disabled as backup destinations until re-tested — preventing silent backup omissions.
* New: If the site's encryption key has changed since credentials were last saved, affected providers are flagged with a "Key mismatch" badge and disabled until credentials are re-entered. An admin notice lists the affected providers and links to the storage settings page.
* New: OAuth providers (Google Drive, OneDrive, Dropbox) now run an automatic connection test immediately after authorization redirect, so any permission or scope issue surfaces instantly.
* New: Configurable per-provider upload retry: if an upload to a provider fails after all chunk-level retries are exhausted, BackupRidge retries the entire provider upload up to N times (default: 2) with a configurable delay (default: 30 s). If all retries fail, the provider is marked unavailable. Configure under Settings → Upload.
* Improved: AjaxHandler refactored into nine focused handler classes, reducing the largest file from ~5,200 to ~460 lines and making the codebase easier to audit.
* Improved: Reviewer-parity error count reduced from 230 to 45 (structural floor — remaining items are genuine WordPress coding standards edge cases with inline justifications).

= 1.26.2 =
* Fixed: Plugin Check gate now correctly handles the per-file output format introduced in Plugin Check 1.9.0, preventing findings from being silently missed.
* Fixed: Applied `esc_sql()` to the migration preflight test table name in HandshakeValidator to satisfy Plugin Check 1.9.0's new database parameter check.
* Improved: Replaced string interpolation with concatenation in SearchReplace queries to remain compatible with Plugin Check's annotation-stripping PHPCS mode.
* Improved: Suppression baseline lowered from 16 to 14 (two now-unnecessary suppressions removed).

= 1.26.1 =
* Fixed: Removed unnecessary `ini_set('memory_limit')` fallback — `wp_raise_memory_limit()` is always available on supported WordPress versions.
* Fixed: Replaced `strip_tags()` with `wp_strip_all_tags()` per WordPress coding standards.
* Improved: Added inline code comments explaining SQL identifier escaping, dynamic IN() list patterns, cron interval necessity, base64 encoding usage, and standalone download gateway patterns — making the codebase easier to audit and reducing false-positive flags during WordPress.org review.
* Improved: Log file download now applies `wp_strip_all_tags()` before output.
* Improved: Input sanitization applied at the point of read for array parameters in AJAX handlers.

= 1.26.0 =
**Security release — please review the cron note below if you use system cron.**

* Important: The system-cron trigger now authenticates with an HTTP header (`X-BackupRidge-Cron-Key`) instead of a key in the URL, so the secret no longer leaks into server access logs or Referer headers. **If you run BackupRidge from a system cron job, update it to the new command shown on the Settings page** — the old `?key=` URL will now return 403. To keep using the URL-key method, add `define( 'BACKUPRIDGE_ALLOW_CRON_QUERY_KEY', true );` to wp-config.php.
* Security: Backup archives and logs are now protected against direct web access with deny rules and an unguessable token in each filename.
* Security: Blocked PHP object injection during restore search-and-replace.
* Security: Test-only scaffolding AJAX handlers are no longer registered in production builds.
* Security: The standalone download endpoint is now confined to the backup directory (path-traversal hardening).
* Security: Backup downloads now send `Referrer-Policy` and `X-Robots-Tag: noindex` headers.
* Security: Database identifiers are escaped through a single helper and ID lists use prepared statements.
* Changed: On multisite, backup, restore, storage, and migration actions now require a network super-admin.
* Changed: Documentation clarifies that archive encryption uses AES-256-GCM authenticated encryption (legacy AES-256-CBC archives remain decryptable for restore).


For the complete version history, see the plugin's SVN changelog.
