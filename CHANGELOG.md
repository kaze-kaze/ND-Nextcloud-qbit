# Changelog

All notable changes to **ND Downloader** will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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
