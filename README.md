# ND Downloader for Nextcloud

A fork of ND Downloader with **native aria2 and qBittorrent backends**. Configure both downloaders, choose one when adding a task, and use a shared task list and background import workflow.

This fork uses its own app ID, `nddownloader_qbit` (namespace `OCA\NdDownloaderQbit`, table `ndqbit_tasks`), so it is never replaced by updates of the upstream `nddownloader` App Store app. Do not enable both apps at the same time: their Files integrations use the same browser-side names. See the migration notes if you used the upstream app.

## Features

- Separate administrator settings and saved-connection tests for aria2 and qBittorrent.
- Per-download selection in the Downloads page and the Nextcloud Files **Download with ND** dialog, including `.torrent` upload.
- Unified progress, pause/resume, removal, import retry, and per-user task limits across both backends.
- Server-side task ownership and statistics: users see and control only their own app-created tasks.
- Background import through the Nextcloud filesystem API, with persistent manifests, collision handling, and retries after interruption.
- Source files retained after import, allowing torrents to continue seeding. Removing a task never deletes the imported Nextcloud copy.
- Encrypted downloader credentials, domain policies, and bounded torrent metadata retrieval.

## Requirements

| Component | Supported by this app |
| --- | --- |
| Nextcloud | 33–35 |
| PHP | 8.3–8.5 with cURL and JSON support |
| aria2 | Native JSON-RPC endpoint with `rpc-secret`; tested with 1.37.0 |
| qBittorrent | 5.2 or later; tested with 5.2.4 |
| File access | Download staging directories mounted into the Nextcloud PHP/cron container |
| Background processing | Nextcloud system cron configured and running |

The integration suite exercises Nextcloud 34 and local Nextcloud storage. Object storage and external-storage deployments use the same filesystem API but have not been end-to-end validated by this suite. Check quota, permissions, and rename behavior on the storage you deploy.

## Supported download inputs

| Input | aria2 | qBittorrent |
| --- | --- | --- |
| HTTP/HTTPS/FTP direct file | Yes | No |
| Magnet URI | Yes, BitTorrent v1 or hybrid | Yes |
| Uploaded `.torrent` | Yes, BitTorrent v1 or hybrid | Yes, including v2 |
| HTTP/HTTPS URL returning a `.torrent` | Yes | Yes, fetched and validated by Nextcloud |

Torrent metadata uploads and remote torrent responses are limited to 5 MiB. For qBittorrent, choose **URL** and paste the torrent download link, including any signed query parameters; no `.torrent` suffix is required. The app follows up to five HTTP(S) redirects, validates every destination, and submits the downloaded torrent to qBittorrent. HTTPS links cannot redirect to HTTP. qBittorrent is not a general-purpose direct-file downloader. Unsupported inputs produce an error; the app never silently resubmits a task to the other downloader. The dialog preselects an available downloader for the input type until you make an explicit selection.

Nextcloud stores the app's temporary download, upload, and large-request files under its configured tempdirectory. For Nextcloud AIO, configure this to /mnt/ncdata/nddownloader-tmp and ensure the PHP and cron processes can write there. The built-in browser interfaces send torrent base64 as a regular multipart field. External clients sending large torrent JSON bodies may still cause PHP's request-body parser to use its SAPI temporary storage before the app receives the request; use multipart form data for large torrent submissions or configure PHP's temporary storage accordingly.

## Install and configure

1. Build an archive with `bash scripts/build-release.sh`, or obtain a release archive from this fork.
2. Install the `nddownloader_qbit` directory under your Nextcloud custom app directory (for example `custom_apps/nddownloader_qbit`) and enable it with `occ app:enable nddownloader_qbit`. Back up the application database and configuration before upgrading an existing installation.
3. Open **Administration settings → Additional settings → ND Downloader**.
4. Enable and configure either or both downloaders, save all settings, then use each **Test saved connection** button.
5. Configure system cron and verify a small download is imported with the browser closed.
6. Consider limiting the app to trusted users under **Apps → ND Downloader → Limit to groups**: every user who can submit downloads can make the downloaders contact arbitrary hosts (see *URL policies and network boundaries*).

### Downloader settings

| Setting | aria2 example | qBittorrent example |
| --- | --- | --- |
| Endpoint | `http://aria2:6800/jsonrpc` | `http://qbittorrent:8080` |
| Authentication | RPC secret | API key, or WebUI username/password |
| Downloader directory | `/downloads` | `/downloads` |
| Nextcloud local directory | `/downloads/aria2` | `/downloads/qbittorrent` |

The endpoint is reached by the Nextcloud server, not the browser. aria2 uses its native JSON-RPC methods; no ND/Motrix proxy is required. qBittorrent API keys take precedence when supplied. Username/password authentication is an alternative, not an automatic fallback after an invalid API key.

Credentials are encrypted using Nextcloud `ICrypto` and are never returned to the settings page. Leave a secret/password field blank to retain its saved value; use the explicit clear checkbox to remove it. If encryption fails, saving fails instead of storing plaintext. Ordinary users receive downloader names and capabilities, not connection details or credentials.

Endpoints on loopback, a LAN or a container network work without changing `config.php`: the app allows local addresses only for its own requests to the administrator-configured endpoint. Do **not** enable Nextcloud's global `allow_local_remote_servers` for this app; it would switch off Nextcloud's protection against requests to internal hosts for every feature, including this app's retrieval of user-supplied torrent URLs. The app's **Allow private network downloads** policy is separate and only governs user-submitted source URLs.

### Shared directories and permissions

A successful API connection does not transfer downloaded files to Nextcloud. Nextcloud must be able to read the same staging files through a shared volume or host mount.

For example, mount `/srv/downloads/aria2` as `/downloads` in aria2 and as `/downloads/aria2` in Nextcloud. Mount `/srv/downloads/qbittorrent` as `/downloads` in qBittorrent and as `/downloads/qbittorrent` in Nextcloud. Set the two directory fields accordingly. Both paths must be absolute and refer to the same files from their respective containers.

Each task uses its own directory below `<downloader directory>/nddownloader_qbit/<user namespace>/<task ID>`. The app rejects unexpected paths, symlinks, special files, and tasks moved outside their assigned directory. Do not point staging at a Nextcloud user's internal data directory.

Use a shared filesystem group and a group-readable/writable umask such as `002`. The Nextcloud PHP and cron processes need read/traverse access for importing, and write access when explicitly deleting source data. Large imports require enough quota and free destination space.

If the staging directory and a local, unencrypted Nextcloud data directory are on the same filesystem, files are copied directly by the kernel. XFS (created with `reflink=1`, the default) and Btrfs share the data blocks of both copies: even very large imports finish almost immediately and need no additional space, and deleting or changing one copy does not affect the other. Separate bind mounts of the same filesystem work; separate Btrfs subvolumes and other filesystems do not qualify. In all other cases, files are streamed through the Nextcloud filesystem API and verified with SHA-256, and the source and imported copy consume storage twice.

While Nextcloud's Antivirus app is active, imports are streamed so that files are scanned before they appear. To import directly anyway, run `occ config:app:set nddownloader_qbit direct_local_import --value yes`. The Antivirus app then only checks these files in its background scan, which reports or deletes infected files depending on its settings. The value `no` streams every import; `auto` is the default.

The root `docker-compose.yml` provides a deployment example with separate staging volumes. Set `NEXTCLOUD_DB_PASSWORD`, `MARIADB_ROOT_PASSWORD`, and `ARIA2_RPC_SECRET` before starting it. Its downloaders use `/downloads/aria2` and `/downloads/qbittorrent`, so use those same paths in both directory fields. The default shared group is GID `33`, matching `www-data` in the Debian-based Nextcloud Apache image. If overriding `DOWNLOAD_GID`, use a group that the actual PHP and cron workers belong to; Docker `group_add` alone may not survive a server process dropping privileges. Existing staging files must already have suitable ownership and permissions; initialization changes only the two staging roots. The example also runs a `cron` container for background imports (after the first start, switch Nextcloud to cron with `occ background:cron`) and keeps the downloaders on their own network, separate from the database. That separation does not filter the downloaders' internet egress; add host firewall rules as described below. Review mounts and port bindings before deployment.

### Nextcloud AIO

Use AIO's documented `NEXTCLOUD_MOUNT` configuration on the mastercontainer to expose the chosen host staging directory to the Nextcloud container. Point the app's local-directory settings to the paths actually visible inside Nextcloud. A network route to qBittorrent alone is insufficient. Keep the Nextcloud cron process on the same mount and permission setup.

## Task and import behavior

- New tasks stay pinned to the selected downloader and its configured endpoint/download directory. Changing the default affects new tasks only; running tasks cannot be moved between downloaders.
- Changing a downloader's endpoint or download directory makes its old tasks unavailable until the original configuration is restored. Credential rotation and corrections to the local mount path do not change task identity.
- An empty destination means the user's Nextcloud root. The Downloads page initially suggests `Downloads`; the Files dialog uses the selected folder.
- Download status and import status are separate. A torrent can be imported while it is seeding, or after seeding is stopped. Checking/moving files must finish before import.
- A timed job schedules per-task import jobs. The poll interval is 60 seconds, but actual latency depends on Nextcloud's cron schedule and job queue; this is not a guarantee of an import within 60 seconds.
- Failed imports are retried automatically with growing delays (about five hours over ten attempts); after that, automatic retries pause until **Retry import** is used. An unreachable downloader does not count as an import failure; it is re-checked every five minutes (hourly while it is disabled or reconfigured). Closing the browser does not stop server-side jobs.
- If an import is interrupted while copying, its partially written temporary file is deleted (it moves to the user's trash bin, which does not count towards the quota). Removing or forgetting a task also deletes unfinished temporary import files.
- A download request that the downloader rejects (for example wrong credentials, or qBittorrent refusing the torrent) is reported immediately and no task is created. Only an uncertain outcome (such as a connection lost after sending) keeps a pending task that is reconciled in the background.
- Imports into the same target folder run one after another; a waiting import stays pending and does not count as failed.
- Existing destination files are not overwritten. Names are chosen once and recorded; content and file identity are checked when resuming an interrupted import.
- Submitting a torrent already owned by the same user reuses that task. Torrents owned by another user or created outside this app are not automatically adopted.
- **Remove task** opens a confirmation dialog in both the Downloads page and Files dialog. The **Also delete the source files staged in the downloader** option is unchecked by default; selecting it changes the confirmation button to explicitly include source deletion. Canceling sends no request. Source deletion waits until the downloader confirms task removal and is limited to the recorded files inside the task directory; listed files that were never written are treated as already deleted. A pending removal is shown as pending until confirmed. Neither mode deletes the imported Nextcloud copy. Legacy tasks offer history removal only.
- **Forget** appears when **Remove** cannot complete: the task's downloader is unavailable, disabled or was reconfigured, or a removal attempt failed. It deletes the task record in Nextcloud; if the downloader can still be reached, its task is stopped and removed as well so nothing keeps running without an owner. A disabled or reconfigured downloader is not contacted, and a task that was moved to another directory in the downloader is left alone. Staged source files are kept. Tasks of a disabled or reconfigured downloader do not count towards the per-user active-task limit.

Keep downloader sessions persistent. For aria2, configure session loading/saving with `--force-save=true` (as in the example compose file) so completed but not yet imported downloads survive a restart, and retain completed results long enough for the app to import them; automatic history purging can remove information the importer still needs. A magnet that aria2 restarts after a restart is found again through its submission and re-bound automatically. Removing a task purges its aria2 result immediately, so removed downloads are not restored from the session file.

## URL policies and network boundaries

Administrators can set domain allow/deny lists, private-network access, and a per-user active-task limit shared across both downloaders. Settings are saved together so policy changes are applied consistently.

URL checks apply to submitted direct URLs and remote torrent metadata URLs. IPv4-mapped IPv6 literals and DNS answers use the same policy as their embedded IPv4 address, regardless of textual spelling. Loopback, unspecified, link-local metadata, multicast, and reserved IPv4 targets remain blocked. Private subnets and the shared `100.64.0.0/10` range require the private-network setting. Remote torrent metadata for qBittorrent is fetched by Nextcloud with up to five redirects; each destination is checked against the URL policies and Nextcloud's own internal-host protection. Domain allowlists must include any download/CDN hosts used by the redirect chain. Downloader credentials, cookies, and Referer headers are not sent to torrent URLs. The private-network setting does not bypass Nextcloud's protection for torrent URLs on private addresses (upload the `.torrent` file instead).

**The URL checks only see the submitted URL; they are not a network boundary for aria2.** aria2 resolves host names again when it downloads and always follows HTTP redirects (it has no option to disable them), so a public URL can redirect aria2 to an internal address and the response would be imported into the submitting user's files. The app stops aria2 from following Metalink documents, which would otherwise start further downloads of unvalidated URLs. Torrent trackers, peers and web seeds can likewise make either downloader contact arbitrary hosts.

If your users are not fully trusted, or the downloaders can reach anything sensitive (router or NAS admin pages, other containers, a cloud metadata service), enforce the boundary on the network:

- Run the downloaders on their own container network that does not include the database or other internal services (the example `docker-compose.yml` does this).
- Block outbound traffic from the downloaders to loopback, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `100.64.0.0/10`, `169.254.0.0/16` and the IPv6 equivalents (`fc00::/7`, `fe80::/10`) with a host firewall, or route them through an egress proxy that enforces this.
- Limit the app to trusted groups.

Downloader credentials are sent only to the configured backend endpoint, never to a torrent metadata URL.

## Migrating from the upstream `nddownloader` app

`nddownloader_qbit` is a separate app with its own settings and task table; nothing is taken over from the upstream `nddownloader` app (or from this fork's 2.0.x releases, which still used that ID).

1. Back up the Nextcloud database, app configuration, and staging data.
2. Finish or record downloads still managed by the old app, then disable it: `occ app:disable nddownloader`.
3. Install and enable `nddownloader_qbit`, and enter the aria2 and/or qBittorrent settings again.
4. Re-add downloads that are still needed. Files already imported into Nextcloud are not affected.

This fork retains upstream author credits. Local build artifacts are unsigned; upstream screenshots do not imply an independently registered or signed App Store release. See `docs/RELEASING.md` for release boundaries.

## Development and verification

Run the behavior tests with assertions enabled:

```sh
php -d zend.assertions=1 -d assert.exception=1 tests/run_tests.php
node --check js/app.js
node --check js/files-menu.js
node --check js/admin-settings.js
```

The tests cover downloader protocol handling, settings, ownership, duplicate torrents, retry/removal state, and filesystem import boundaries. Some URL policy tests resolve public hostnames and need DNS access.

For a manual browser check of the removal confirmation component, serve the repository on loopback (for example, `php -S 127.0.0.1:8765 -t .`) and open `/tests/frontend/delete-confirmation-component.html`. The harness uses the real shared dialog without calling a downloader API. Check both full Nextcloud entry points separately when changing their handlers or asset loading.

`docker-compose.test.yml` and `tests/integration/run.sh` provide an isolated Nextcloud/MariaDB/aria2/qBittorrent environment with loopback-only access. The integration smoke creates local test downloads, checks import through Nextcloud storage, and retains sources for seeding. Use the script's help output for setup, existing-project checks, and scoped cleanup. Test credentials are local-development fixtures, not deployment secrets.

Build the installable archive:

```sh
bash scripts/build-release.sh
```

The archive is written under `build/`. This command does not publish a release or upload anything to the App Store.

## Troubleshooting

- **Connection test fails:** verify the saved endpoint, credentials, qBittorrent version, and network access from Nextcloud. A reverse proxy must forward WebAPI requests and authentication correctly.
- **Download complete, import fails:** inspect the task's import error; check the local mount mapping, shared permissions, user quota, and source-file presence. Retry after correcting the cause.
- **No import with the browser closed:** check Nextcloud's background-job mode and cron health. The page is not the import worker.
- **Backend changed / unavailable:** restore the endpoint and download-directory settings used when the task was created. The app deliberately avoids sending old task IDs to a different backend instance.
- **Seeding files remain after removal:** this is the default. Request source deletion explicitly if those files are no longer needed. Imported Nextcloud files must be managed through Nextcloud Files.

## License and attribution

ND Downloader is licensed under the [GNU Affero General Public License v3.0 or later](LICENSE). The original project and author are credited in `appinfo/info.xml`; this fork adds the dual-backend implementation. Portions of the original interface and protocol design were derived from [Motrix](https://github.com/agalwood/Motrix), under the MIT License; see [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
