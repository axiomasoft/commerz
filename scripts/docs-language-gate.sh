#!/usr/bin/env bash
# Documentation language gate: public documentation (excluding docs/discovery/**) and README.md are English-only.
set -euo pipefail

cd "$(dirname "$0")/.."

leaked=$(find docs README.md \
  \( -path docs/discovery -o -path docs/node_modules -o -path docs/.vitepress \) -prune \
  -o -type f -name '*.md' -print0 \
  | xargs -0 -r grep -lP '[а-яА-ЯёЁ]' || true)

if [ -n "$leaked" ]; then
    echo "[docs-language] FAIL — Cyrillic text in English documentation:" >&2
    echo "$leaked" | sed 's/^/  - /' >&2
    exit 1
fi

echo "[docs-language] OK — public documentation is English-only."
