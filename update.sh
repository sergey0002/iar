#!/usr/bin/env bash
# Обновление IAR до самой свежей сборки ветки dist — одной командой.
# Локальные config.local.php, aliases.local.json, cache/ и log/ не затрагиваются.
set -euo pipefail
DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REMOTE="${IAR_DIST_REMOTE:-origin}"
BRANCH="${IAR_DIST_BRANCH:-dist}"
git -C "$DIR" fetch --depth 1 "$REMOTE" "$BRANCH"
git -C "$DIR" reset --hard FETCH_HEAD
echo "IAR обновлён до $(git -C "$DIR" rev-parse --short HEAD)"
