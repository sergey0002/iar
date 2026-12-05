#!/usr/bin/env bash
#
# Сборка runtime-ветки `dist` из текущего (или указанного) коммита.
#
# В ветку попадает только то, что нужно для работы IAR на сервере:
#   * боевой код: index.php, legacy.php, src/, health/, config.php, aliases.json, .htaccess;
#   * собранный runtime-vendor (только intervention/image + intervention/gif);
#   * CLI управления кешем tools/cache.php (работает без Composer);
#   * README/CHANGELOG/LICENSE/docs и update.sh для обновления одной командой.
#
# Исключается всё dev-окружение: tests/, tools/* (кроме cache.php),
# phpunit/phpstan/infection/cs-fixer конфиги и их зависимости.
#
# Использование:
#   bash tools/build-dist.sh                 # собрать из HEAD
#   bash tools/build-dist.sh --push          # собрать и запушить origin dist
#   bash tools/build-dist.sh --push <ref>    # собрать из <ref> и запушить
#
# Без CI: запускайте скрипт вручную после каждого релиза — ветка `dist`
# всегда будет содержать самую свежую рабочую сборку.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PUSH=0
REF="HEAD"

for arg in "$@"; do
    case "$arg" in
        --push) PUSH=1 ;;
        -*) echo "Неизвестный флаг: $arg" >&2; exit 2 ;;
        *) REF="$arg" ;;
    esac
done

SRC_SHA="$(git -C "$ROOT" rev-parse --short "$REF")"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/iar-dist.XXXXXX")"
# Временный каталог удаляем только при публикации или ошибке;
# локальную сборку оставляем, чтобы её можно было забрать.
cleanup() { [ "${KEEP:-0}" -eq 1 ] || rm -rf "$WORK"; }
trap cleanup EXIT

echo "==> Экспорт $REF ($SRC_SHA) в $WORK"
git -C "$ROOT" archive "$REF" | tar -x -C "$WORK"

echo "==> Удаление dev-окружения"
rm -rf "$WORK/tests" "$WORK/.cov" "$WORK/.probe"
# docs/ оставляем целиком: это пользовательская документация, на неё ссылается README.
rm -f "$WORK/phpunit.xml.dist" "$WORK/phpstan.neon" "$WORK/infection.json5" \
      "$WORK/.php-cs-fixer.dist.php" "$WORK/.php-cs-fixer.cache" "$WORK/.gitignore" \
      "$WORK/composer.phar"
# tools/: оставляем только CLI кеша, он нужен в эксплуатации и работает на legacy.php.
find "$WORK/tools" -mindepth 1 -maxdepth 1 ! -name 'cache.php' -exec rm -rf {} + 2>/dev/null || true

echo "==> Очистка composer.json от dev-частей"
php -r '
$f = $argv[1];
$j = json_decode(file_get_contents($f), true, 512, JSON_THROW_ON_ERROR);
unset($j["require-dev"], $j["autoload-dev"], $j["scripts"], $j["scripts-descriptions"]);
if (isset($j["config"]["allow-plugins"])) {
    unset($j["config"]["allow-plugins"]);
}
file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
' "$WORK/composer.json"

echo "==> Ставим только runtime-зависимости"
(
    cd "$WORK"
    COMPOSER_ROOT_VERSION=2.0.0 composer install \
        --no-dev --optimize-autoloader --classmap-authoritative \
        --no-interaction --no-progress --quiet
)

echo "==> Служебные файлы ветки dist"
cat > "$WORK/.gitignore" <<'GITIGNORE'
# Ветка dist: vendor/ СОБРАН и отслеживается намеренно.
/cache/*
!/cache/.gitkeep
/log/*
!/log/.gitkeep
/config.local.php
/aliases.local.json
*.log
.DS_Store
Thumbs.db
GITIGNORE

cat > "$WORK/update.sh" <<'UPDATER'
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
UPDATER
chmod +x "$WORK/update.sh"

echo "==> Инициализация ветки dist"
git -C "$WORK" init -q -b dist
git -C "$WORK" add -A
git -C "$WORK" -c user.name="iar-build" -c user.email="iar-build@localhost" \
    commit -q -m "dist: runtime build of $REF ($SRC_SHA)"

echo "==> Готово. Размер сборки: $(du -sh "$WORK" | cut -f1), пакетов в vendor: $(find "$WORK/vendor" -mindepth 2 -maxdepth 2 -type d ! -path '*/composer' | wc -l)"

if [ "$PUSH" -eq 1 ]; then
    echo "==> Публикация в origin dist (force)"
    git -C "$WORK" remote add origin "$(git -C "$ROOT" remote get-url origin)"
    git -C "$WORK" push -q --force origin dist
    echo "Опубликовано: $(git -C "$ROOT" remote get-url origin) (ветка dist)"
else
    KEEP=1
    echo "Локальная сборка: $WORK"
    echo "Для публикации повторите с --push (каталог будет пересоздан)."
fi