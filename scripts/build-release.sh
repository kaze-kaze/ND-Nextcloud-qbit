#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
APP_ID="nddownloader_qbit"
VERSION="$(sed -nE 's#^[[:space:]]*<version>([^<]+)</version>[[:space:]]*$#\1#p' "${ROOT_DIR}/appinfo/info.xml")"
if [[ ! "$VERSION" =~ ^[0-9]+[.][0-9]+[.][0-9]+(-[A-Za-z0-9.-]+)?$ ]]; then
    echo "Invalid or missing application version." >&2
    exit 1
fi
BUILD_DIR="${ROOT_DIR}/build"
ARCHIVE_NAME="${APP_ID}-${VERSION}.tar.gz"
GENERIC_ARCHIVE="${APP_ID}.tar.gz"
if [[ -L "$BUILD_DIR" ]]; then
    echo "Refusing a symlinked build directory." >&2
    exit 1
fi
for artifact in "$ARCHIVE_NAME" "$GENERIC_ARCHIVE" "$ARCHIVE_NAME.sha256"; do
    if [[ -L "${BUILD_DIR}/${artifact}" || -d "${BUILD_DIR}/${artifact}" ]]; then
        echo "Refusing an output path that is a symlink or directory." >&2
        exit 1
    fi
done

if [[ "${1:-}" == "--clean" ]]; then
    # Only remove artifacts owned by this build; preserve other files under build/.
    for artifact in "$ARCHIVE_NAME" "$GENERIC_ARCHIVE" "$ARCHIVE_NAME.sha256"; do
        if [[ -f "${BUILD_DIR}/${artifact}" || -L "${BUILD_DIR}/${artifact}" ]]; then
            rm -- "${BUILD_DIR}/${artifact}"
        fi
    done
    exit 0
fi
if [[ $# -ne 0 ]]; then
    echo "Usage: bash scripts/build-release.sh [--clean]" >&2
    exit 2
fi
mkdir -p "$BUILD_DIR"
STAGING_DIR="$(mktemp -d "${BUILD_DIR}/.nddownloader-package.XXXXXXXX")"
cleanup() {
    if [[ "$STAGING_DIR" == "${BUILD_DIR}/.nddownloader-package."* && -d "$STAGING_DIR" && ! -L "$STAGING_DIR" ]]; then
        rm -r -- "$STAGING_DIR"
    fi
}
trap cleanup EXIT
mkdir "${STAGING_DIR}/${APP_ID}"
# This is the single packaging manifest used locally and by the release workflow.
for path in appinfo lib templates js css img l10n LICENSE THIRD_PARTY_NOTICES.md CHANGELOG.md README.md; do
    cp -R "${ROOT_DIR}/${path}" "${STAGING_DIR}/${APP_ID}/"
done
mkdir "${STAGING_DIR}/${APP_ID}/docs"
cp "${ROOT_DIR}/docs/RELEASING.md" "${STAGING_DIR}/${APP_ID}/docs/"
COPYFILE_DISABLE=1 tar --exclude=".DS_Store" --exclude="*.map" --exclude="._*" -czf "${STAGING_DIR}/${ARCHIVE_NAME}" -C "$STAGING_DIR" "$APP_ID"
mv -f "${STAGING_DIR}/${ARCHIVE_NAME}" "${BUILD_DIR}/${ARCHIVE_NAME}"
cp "${BUILD_DIR}/${ARCHIVE_NAME}" "${BUILD_DIR}/${GENERIC_ARCHIVE}"
(
    cd "$BUILD_DIR"
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$ARCHIVE_NAME" > "$ARCHIVE_NAME.sha256"
    else
        shasum -a 256 "$ARCHIVE_NAME" > "$ARCHIVE_NAME.sha256"
    fi
)
echo "Built unsigned archive: ${BUILD_DIR}/${ARCHIVE_NAME}"
echo "Checksum: ${BUILD_DIR}/${ARCHIVE_NAME}.sha256"
