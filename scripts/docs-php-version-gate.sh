#!/usr/bin/env bash
# Docs PHP-version drift gate: forbids advertising a PHP version below the root composer.json floor.
set -euo pipefail

cd "$(dirname "$0")/.."

floor=$(grep -oP '"php"\s*:\s*"[^"]*?\K[0-9]+\.[0-9]+' composer.json | head -1)
if [ -z "$floor" ]; then
    echo "[docs-php] FAIL — could not read PHP floor from composer.json" >&2
    exit 1
fi

major=${floor%%.*}
minor=${floor##*.}

patterns=()
for m in $(seq 0 $((minor - 1))); do
    patterns+=("${major}\\.${m}")
done
for maj in $(seq 5 $((major - 1))); do
    patterns+=("${maj}\\.[0-9]+")
done

if [ ${#patterns[@]} -eq 0 ]; then
    echo "[docs-php] OK — floor PHP ${floor} has no lower version to guard against."
    exit 0
fi

regex="(^|[^[:alnum:]_])php([[:space:]]+version)?[[:space:]]*([><=^~]+[[:space:]]*)?($(IFS='|'; echo "${patterns[*]}"))([^[:digit:]]|$)"

echo "[docs-php] Floor from composer.json: PHP ${floor}. Scanning active docs and README.md..."

hits=$(grep -rnEi --include='*.md' --exclude-dir='discovery' --exclude-dir='.vitepress' --exclude-dir='node_modules' "${regex}" docs README.md || true)

if [ -n "$hits" ]; then
    echo "[docs-php] FAIL — docs advertise a PHP version below the composer floor (PHP ${floor}):" >&2
    echo "$hits" | sed 's/^/  - /' >&2
    exit 1
fi

echo "[docs-php] OK — no active docs reference a PHP version below PHP ${floor}."
