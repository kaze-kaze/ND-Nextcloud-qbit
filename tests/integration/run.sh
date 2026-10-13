#!/usr/bin/env bash
set -euo pipefail

SMOKE_CONTAINER_ID=""
SMOKE_CONTAINER_PATHS=()

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
COMPOSE_FILE="${ROOT_DIR}/docker-compose.test.yml"
PHP_BIN="${PHP_BIN:-php}"
NC_ADMIN_USER="${NC_ADMIN_USER:-integration-admin}"
ARIA2_RPC_SECRET="${ARIA2_RPC_SECRET:-nd-integration-aria2-secret}"
DOWNLOAD_GID="${DOWNLOAD_GID:-33}"
export DOWNLOAD_GID
if [[ ! "$DOWNLOAD_GID" =~ ^[0-9]+$ ]]; then
	echo "DOWNLOAD_GID must be a numeric group ID." >&2
	exit 2
fi

usage() {
	cat <<'USAGE'
Usage:
  bash tests/integration/run.sh start
  bash tests/integration/run.sh check <existing-project-name>
  bash tests/integration/run.sh cleanup <project-name>

start creates an isolated Nextcloud 34 + MariaDB + qBittorrent 5.2.4 + aria2 stack.
check runs real aria2 and qBittorrent imports against an already-running project and never starts it.
cleanup removes only the explicitly named nddit-* Compose project and its project-scoped volumes.
The smoke retains test tasks and files under an ND-Smoke-* folder in the test Nextcloud account.
USAGE
}

compose() {
	local project_name="$1"
	shift
	docker compose --project-name "$project_name" --project-directory "$ROOT_DIR" --file "$COMPOSE_FILE" "$@"
}

cleanup_smoke_file() {
	if [[ -n "$SMOKE_CONTAINER_ID" && ${#SMOKE_CONTAINER_PATHS[@]} -gt 0 ]]; then
		docker exec --user root "$SMOKE_CONTAINER_ID" rm -f "${SMOKE_CONTAINER_PATHS[@]}" >/dev/null 2>&1 || true
	fi
}

validate_project_name() {
	if [[ ! "$1" =~ ^nddit-[0-9]+-[0-9]+-[0-9]+$ ]]; then
		echo "Refusing operation: expected an exact nddit-* project name." >&2
		exit 2
	fi
}

cleanup_project() {
	validate_project_name "$1"
	compose "$1" down --volumes --remove-orphans
}

start_project() {
	local project_name nextcloud_port
	project_name="nddit-$(date +%s)-$$-$((RANDOM * 32768 + RANDOM))"
	compose "$project_name" up --detach --build --wait
	compose "$project_name" exec -T --user www-data nextcloud php occ app:enable nddownloader_qbit >/dev/null
	# Deliberately no allow_local_remote_servers: downloader endpoints must work with Nextcloud's default protection.
	compose "$project_name" exec -T --user www-data nextcloud php occ config:system:delete allow_local_remote_servers >/dev/null
	nextcloud_port="$(compose "$project_name" port nextcloud 80 | awk -F: '{print $NF}')"
	echo "Integration stack is ready."
	echo "Project: $project_name"
	echo "Nextcloud: http://127.0.0.1:$nextcloud_port"
	echo "Cleanup: bash tests/integration/run.sh cleanup $project_name"
	echo "Test credentials are controlled by NC_ADMIN_USER and NC_ADMIN_PASSWORD."
}

check_project() {
	local project_name="$1" qbt_password container_id smoke_container_path http_smoke_container_path smoke_status
	validate_project_name "$project_name"
	if [[ -z "$(compose "$project_name" ps --quiet nextcloud)" ]]; then
		echo "No Nextcloud container exists in the requested project." >&2
		exit 1
	fi
	if ! command -v "$PHP_BIN" >/dev/null 2>&1; then
		echo "PHP was not found. Set PHP_BIN to the PHP 8.3, 8.4, or 8.5 executable." >&2
		exit 1
	fi
	"$PHP_BIN" -l "$ROOT_DIR/tests/integration/smoke.php" >/dev/null
	"$PHP_BIN" -l "$ROOT_DIR/tests/integration/http-smoke.php" >/dev/null

	# Prepare only the two backend-specific directories in this test project's staging volume.
	compose "$project_name" exec -T --user root -e DOWNLOAD_GID nextcloud sh -c \
		'mkdir -p /downloads/aria2 /downloads/qbittorrent && chown "1000:$DOWNLOAD_GID" /downloads/aria2 /downloads/qbittorrent && chmod 2775 /downloads/aria2 /downloads/qbittorrent'

	qbt_password="${QBT_PASSWORD:-}"
	if [[ -z "$qbt_password" ]]; then
		qbt_password="$(compose "$project_name" logs --no-color --tail=500 qbittorrent 2>/dev/null \
			| sed -nE 's/.*[Tt]emporary password is provided for this session: ([^[:space:]]+).*/\1/p' \
			| tail -n 1)"
	fi
	if [[ -z "$qbt_password" ]]; then
		echo "qBittorrent login is unavailable; set QBT_PASSWORD in the environment and retry." >&2
		exit 1
	fi
	export SMOKE_USER_ID="$NC_ADMIN_USER"
	export ARIA2_RPC_SECRET
	export QBT_USERNAME="${QBT_USERNAME:-admin}"
	export QBT_PASSWORD="$qbt_password"
	unset qbt_password

	container_id="$(compose "$project_name" ps -q nextcloud)"
	smoke_container_path="/tmp/nddownloader-smoke-$$-$RANDOM.php"
	http_smoke_container_path="/tmp/nddownloader-http-smoke-$$-$RANDOM.php"
	SMOKE_CONTAINER_ID="$container_id"
	SMOKE_CONTAINER_PATHS=("$smoke_container_path" "$http_smoke_container_path")
	trap cleanup_smoke_file EXIT
	docker cp "$ROOT_DIR/tests/integration/smoke.php" "$container_id:$smoke_container_path" >/dev/null
	docker cp "$ROOT_DIR/tests/integration/http-smoke.php" "$container_id:$http_smoke_container_path" >/dev/null
	if compose "$project_name" exec -T --user www-data \
		-e SMOKE_USER_ID -e ARIA2_RPC_SECRET -e QBT_USERNAME -e QBT_PASSWORD \
		nextcloud php -d zend.assertions=1 -d assert.exception=1 "$smoke_container_path"; then
		if compose "$project_name" exec -T --user www-data -e SMOKE_USER_ID \
			nextcloud php -d zend.assertions=1 -d assert.exception=1 "$http_smoke_container_path"; then
			smoke_status=0
		else
			smoke_status=$?
		fi
	else
		smoke_status=$?
	fi
	cleanup_smoke_file
	trap - EXIT
	return "$smoke_status"
}

case "${1:-}" in
	start)
		[[ $# -eq 1 ]] || { usage >&2; exit 2; }
		start_project
		;;
	check)
		[[ $# -eq 2 ]] || { usage >&2; exit 2; }
		check_project "$2"
		;;
	cleanup)
		[[ $# -eq 2 ]] || { usage >&2; exit 2; }
		cleanup_project "$2"
		;;
	*)
		usage >&2
		exit 2
		;;
esac
