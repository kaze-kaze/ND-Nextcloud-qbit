# Releasing this fork

This repository is a fork of ND Downloader by NotUrNio. It currently retains the upstream `nddownloader` app ID for in-place upgrades. Retaining an ID or author credit does not grant access to the upstream certificate, signing key, App Store account, or release permissions.

## Local release candidate

1. Update `appinfo/info.xml` and `CHANGELOG.md` together.
2. Run `make test` using PHP 8.3–8.5 and Node.js. The repository uses its own assertion-enabled behavior-test runner; it does not use PHPUnit.
3. Run the real integration smoke against an isolated project, following `tests/integration/run.sh` help. Check the settings page, both creation entry points, pause/resume, removal, and a browser-independent import.
4. Run `bash scripts/build-release.sh`. Both the Makefile and release workflow invoke this script and share its packaging manifest.
5. Inspect `build/nddownloader-<version>.tar.gz` and its SHA-256 checksum. It must contain exactly one top-level `nddownloader/` folder with runtime code, assets, license, attribution, and release notes; no test credentials, temporary browser output, or development dependencies.
6. Install the archive into a disposable Nextcloud instance before deploying it to an existing installation. Back up the target database, app configuration, and staging files before upgrading.

Build output is **unsigned**. Building does not push commits, create tags, deploy the app, or publish a release. The build script replaces only its named output artifacts and removes only its own temporary staging directory. `make clean` removes only the current-version archive, generic archive, and checksum; other build files are preserved.

## GitHub release automation

The release workflow runs only when a `v<version>` tag is pushed. It verifies the tag matches `appinfo/info.xml`, checks PHP and JavaScript syntax, runs behavior tests with assertions enabled, invokes the local packaging script, and creates a **draft** GitHub release with archives and checksums.

Tagging, pushing, and publishing remain deliberate maintainer actions. Review the draft and test results before making it public. The workflow does not read an upstream signing secret or upload anything to the Nextcloud App Store.

## Nextcloud App Store boundary

For an independently published fork, first decide whether to obtain authorization for the existing app identity or introduce a distinct app ID and a reviewed configuration/database migration. Do not request certificates or publish releases while claiming to be the original author.

After identity and ownership are settled, follow the current official Nextcloud signing and App Store documentation using credentials issued for that identity. Keep private keys outside the repository. No key-generation or App Store submission step is automated here.

`docs/PUBLISH_AUDIT.md` is historical upstream material and is not a current approval or verification report. The screenshots referenced in app metadata also predate the dual-backend interface and must be updated before a public store submission.
