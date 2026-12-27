# Changelog

All notable changes to **ND Downloader** will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.2.1] - 2026-12-27

### Fixed
- Imports into a shared folder where the user may create but not change files are refused before any data is written. Version 2.2.0 left the complete temporary file in that folder. Storage with Team folders permission rules or File access control is written through Nextcloud again.
- Direct imports are no longer refused as exceeding the quota when a user without a quota imports a file larger than the free disk space. Shared data blocks need no additional space.
- A read error while a source file is checksummed no longer makes every later retry fail.
- **Import to Files**, **Remove**, **Forget**, pause and resume leave a running import alone even if its Redis lock is hidden because an app was installed or updated. Another import into the same folder waits in that case, too.

### Upgrading
- When updating from 2.1.x, wait until running imports have finished. Those versions do not record that an import is running, so the new version would start it again.

## [2.2.0] - 2026-12-27

### Changed
- Finished downloads that share a filesystem with a local, unencrypted Nextcloud data directory are now copied inside the kernel instead of being streamed through PHP. On XFS (with reflink) and Btrfs both copies share their data blocks, so imports finish almost immediately and no longer use the space twice. Other storage, such as object storage, encrypted storage, or another filesystem, keeps the streamed copy with SHA-256 verification.
- **Antivirus:** while Nextcloud's Antivirus app is active, imports are still streamed and scanned as before. Administrators can allow direct imports with `occ config:app:set nddownloader_qbit direct_local_import --value yes`; the Antivirus app then checks imported files in its background scan instead of while they are written. The value `no` disables direct imports.
- Checksums are only calculated for streamed copies, right before each file is copied.

### Fixed
- An import whose target folder is used by another import now waits for it instead of being shown as failed and using up a retry.
- Background jobs no longer start a running import a second time. This happened when an app was installed or updated during the import, which hides existing Redis locks, or when the import outlived Nextcloud's lock lifetime of one hour.
- A temporary file left behind when the server was stopped at the wrong moment is reused by the next attempt instead of remaining in the target folder.

## [2.1.2] - 2026-10-29

### Fixed
- Accept qBittorrent torrent download URLs that redirect to another HTTP(S) endpoint, including signed links without a `.torrent` suffix. Limit redirects, recheck URL policies and Nextcloud host protection on every hop, and discard redirect response bodies before reading the torrent.
- Clarify remote torrent URL inputs in both download dialogs and report expired links with their HTTP status without exposing signed URLs.
- Reject JSON and HTML error responses from torrent download endpoints with a clear message instead of passing them to the torrent parser.

## [2.1.1] - 2026-10-12

### Fixed
- Store remote torrent responses, qBittorrent multipart uploads, downloader response bodies, and large aria2 torrent JSON requests in Nextcloud-managed temporary files and remove them after each request.
- Submit browser torrent data as a regular multipart form field to avoid large JSON request-body buffering by PHP.

## [2.1.0] - 2026-10-12

### Changed
- New app ID `nddownloader_qbit` (namespace `OCA\NdDownloaderQbit`, table `ndqbit_tasks`, staging subdirectory `nddownloader_qbit/`). Updates of the upstream `nddownloader` App Store app can no longer replace this fork. Settings and tasks of the old ID are not migrated; see the README.
- Downloader endpoints on loopback, LAN or container networks work without Nextcloud's global `allow_local_remote_servers`; local addresses are allowed only for requests to the configured endpoint.
- The Downloads page polls one endpoint every 5 seconds instead of two every 3 seconds, and pauses while the tab is hidden.

### Fixed
- Forget retains its task record when downloader removal is rejected, still pending, or cannot be confirmed after a removal attempt.
- Transport exceptions, including RuntimeException subclasses, no longer expose downloader endpoints in task errors.
- Source cleanup reports inaccessible paths as failures instead of treating them as missing files.
- Security: removed the ineffective `max-http-redirections` aria2 option (aria2 has no such option and silently ignored it) and stopped aria2 from following Metalink documents for direct URLs. The README no longer claims that aria2 redirects are disabled and documents the egress filtering that is required instead.
- qBittorrent magnets that are still fetching metadata no longer make every qBittorrent task appear offline, and can be removed.
- Tasks whose removal failed, or whose downloader is unavailable, disabled or reconfigured, can be dropped with **Forget**; a reachable downloader also stops and removes the task (disabled or reconfigured downloaders and tasks moved to another directory are left alone), and staged files are kept. Detached tasks no longer count towards the active-task limit.
- aria2 removals purge the download result immediately (and also remove a magnet's metadata step or a submission re-created after a restart), so `--force-save` can no longer restore removed downloads. Magnets that aria2 restarts after a restart are re-bound to their new task.
- Source-file cleanup treats files and task directories that were never written as already deleted instead of failing forever.
- Downloads rejected by the downloader (authentication failures, qBittorrent refusing a torrent) are reported immediately instead of being shown as accepted.
- Interrupted imports delete their partially written temporary file; removing or forgetting a task deletes unfinished temporary files.
- Automatic import retries pause after ten attempts until **Retry import** is used; an unreachable downloader no longer consumes retries or exposes connection details (including the internal endpoint) to users.
- Removing with **Also delete the source files** no longer reports success when the task directory is unreachable although the downloader reported completed data.
- Custom file names must be valid UTF-8.
- File identity checks ignore ctime, so permission fixes (chmod/chown) after planning no longer break an import.
- `.torrent` files with BEP 47 padding files (common for libtorrent-created and hybrid torrents), legacy-encoded names with a `name.utf-8` copy, or numeric v2 directory names are accepted; padding entries reported by aria2 are skipped during import. Torrents with unsorted dictionary keys are accepted for qBittorrent and refused for aria2, which would compute a different info hash.
- aria2 magnets can be added again after the previous task was removed.
- "Open in Files" links work for sub-directory installations and setups without pretty URLs.
- Adding a download waits up to 60 seconds, so slow remote torrent fetches are not reported as failures and retried twice.

### Deployment example
- Downloaders run on their own network, separate from the database; a `cron` container runs background imports; aria2 keeps completed results across restarts (`--force-save=true`).

## [2.0.1] - 2026-10-11

### Fixed
- Normalize IPv4-mapped IPv6 addresses in binary before applying URL restrictions, covering expanded, compressed, dotted and hexadecimal spellings.
- Treat `100.64.0.0/10` as private-network traffic and reject non-unicast addresses consistently.
- Add an explicit source-file cleanup choice to both task-removal interfaces, defaulting to retaining source data. Canceling performs no removal, and imported Nextcloud files are preserved.

### Tests
- Add offline URL-policy regressions, including range boundaries and rejection before any torrent metadata HTTP request.
- Verify both real Nextcloud removal interfaces for retained sources, explicit cleanup, cancellation, and legacy history.
- Add a standalone shared-dialog browser harness for default choices, cleanup confirmation, Escape cancellation, and small-screen checks.

## [2.0.0] - 2026-10-11

### Added
- Native aria2 JSON-RPC and qBittorrent 5.2+ WebAPI adapters, separately configured in administration settings.
- Downloader selection and torrent uploads in the Downloads page and Files dialog.
- Persistent local task IDs, per-user ownership and limits across backends, duplicate detection, and submission reconciliation.
- Background polling and import jobs, persistent import manifests, retry handling, and explicit source-file deletion.
- Regression tests and an isolated real Nextcloud/aria2/qBittorrent integration environment.

### Changed
- Completed downloads retain source data for seeding; imports create Nextcloud-managed copies.
- Removal waits for backend confirmation and never deletes the imported Nextcloud copy.
- Settings and URL policies are saved together; credentials use encrypted storage and are not returned to the browser.
- Supported PHP range is 8.3–8.5, with Nextcloud 33–35 declared in app metadata.

### Fixed
- Unsupported TemplateResponse asset methods and File::setContent calls, replaced with public Nextcloud APIs.
- Import recovery, destination collisions, stream ownership, staging-path validation, and backend task-directory checks.
- qBittorrent authentication variants, stopped/completed states, multi-file paths, and asynchronous task removal.
- aria2 metadata task chains, HTTP JSON-RPC error handling, and completed-task removal.
- Portable release packaging and documentation that distinguish this fork from upstream App Store publication.

### Migration
- This release replaces the ND/Motrix /mdxp protocol and requires new native-backend settings.
- Existing task rows remain as Legacy history; they are not automatically adopted by either new backend.
- A shared staging mount and working Nextcloud cron are required for automatic import.

## [1.0.0] - 2026-10-08

### Added
- Initial release for the official Nextcloud App Store.
- Support for HTTP, HTTPS, FTP, Magnet links, and BitTorrent downloads.
- Direct integration into Nextcloud Files app ("+ New" menu and drag-and-drop link support).
- Real-time download progress tracking, transfer speeds, and ETA indicators.
- Per-user task ownership isolation.
- Automatic storage sync importing finished downloads into Nextcloud storage.
- Encrypted storage for download server RPC Bearer tokens using `\OCP\Security\ICrypto`.
- Admin settings interface for configuring backend server connection parameters.
- Compatibility with currently supported Nextcloud versions 33, 34, and 35 on PHP 8.1 through 8.4.
