#!/usr/bin/env bash
set -euo pipefail
ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"
PHP_BIN="${PHP_BIN:-php}"
NODE_BIN="${NODE_BIN:-node}"
while IFS= read -r -d '' source; do
    "$PHP_BIN" -l "$source" >/dev/null
done < <(find lib templates appinfo tests -type f -name '*.php' -print0)
while IFS= read -r -d '' source; do
    "$NODE_BIN" --check "$source"
done < <(find js l10n -type f -name '*.js' -print0)
"$PHP_BIN" -r 'foreach (["composer.json", "l10n/en.json"] as $file) { json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR); } if (simplexml_load_file("appinfo/info.xml") === false) { exit(1); }'
echo "PHP, JavaScript, JSON and application XML syntax checks passed."
