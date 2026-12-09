# Тестирование и инструменты диагностики

Все наборы автоматических проверок и консольные инструменты измерений IAR. CI-воркфлоу из репозитория удалён — проверки запускаются вручную (см. §5).

Связанные разделы: [архитектура и безопасность](architecture.md), [контроль версий оригинала](version-control.md), [сжатие без потерь](compression.md).

---

## 1. Наборы тестов

Для разработки используйте ветку `main` и выполните `composer install` без флага `--no-dev`. Ветка `release/2.0` предназначена для стабильных поставок, а готовая сборка `dist` содержит только runtime-зависимости.

Тестовая инфраструктура спроектирована в соответствии с концепцией портабельности: проверить весь проект (включая 100% покрытие строк и реальные HTTP-ответы) можно **как через стандартный стек Composer / PHPUnit, так и вообще без dev-зависимостей и расширений Xdebug / PCOV**.

| Набор | Команда запуска | Требования | Что проверяет |
| :--- | :--- | :--- | :--- |
| **Юнит-тесты (PHPUnit)** | `vendor/bin/phpunit --testsuite unit` *(или `composer test`)* | PHP ≥ 8.1 + dev-зависимости | Все 22 тестовых класса в `tests/Unit/*` (743 теста): валидация конфига и параметров, геометрия кропа и ресайза, переговоры о формате, кеш-ключ, гонки `CacheStore`, `PathRouter`, `ImageOptimizer`, `Bootstrap`, паритет `legacy.php` и политики ввода-вывода. |
| **Портативный юнит-раннер** | `php tests/run.php` *(или `composer test-portable`)* | PHP ≥ 8.1 + runtime `vendor/` (PHPUnit не нужен) | Тот же набор `tests/Unit/*` поверх встроенного `tests/Support/phpunit-polyfill.php`. Поддерживает фильтр `IAR_TEST_FILTER=PathRouterTest`. |
| **Интеграционные HTTP-сценарии** | `php tools/integration.php run` *(или `composer test-integration`)* | PHP ≥ 8.1 | Поднимает встроенный сервер PHP и прогоняет **70 сквозных HTTP-сценариев** (`tests/Integration/scenarios.php`): реальные статусы, `ETag`/`304`, редиректы, `HEAD`/`POST`, спецсимволы в путях (`&`, `[ ]`, пробелы, кириллица), `aliases.json`, сбои и отсутствие `vendor/`. |
| **Кросс-версионные политики `legacy.php`** | `php tests/legacy-compat.php` | **PHP 7.0 – 8.4**, только `ext-gd` | Работа резервного движка без Composer: ресайз, кроп, форматы, заголовки, `aliases.json`, анимация, отказ записи, фатальные ошибки (83–85 проверок). |
| **Кросс-версионный контроль версий** | `php tests/legacy-version.php` | **PHP 7.0 – 8.4**, только `ext-gd` | Инвалидация при подмене оригинала с сохранением `mtime`, режимы `size` / `ctime` / `md5` / `off`, сохранность соседних размеров `srcset` (40 проверок). |
| **Проверки панели `/health/`** | `php tests/health.php` *(или `composer health`)* | **PHP 7.0 – 8.4**, только `ext-gd` | Выключенное состояние без пароля (`403`), форма входа (`401`), CSRF, смена пароля, блокировка перебора, порядок секций `1 → 2 → 3`, агрегация дерева кеша, отсутствие утечек пароля в HTML; пакетный движок: парсер имён, восемь категорий классификации, раздельная очистка и `wipe`, чекпоинт с имитацией обрыва, адаптация пачки `T`/`M`-оверрайдами, диспетчер AJAX, CSP-билдер и nonce-рендер; квота `cache_max_size` в справочнике и в секции 3; JSON-API `api=info` / `api=warm` (284 проверки). Запуск — вручную, CI-воркфлоу удалён. |

---

## 2. Контроль 100% покрытия кода

Покрытие боевых исходников (`src/**`, `index.php`, `legacy.php`) контролируется порогом **100.00%** двумя независимыми механизмами:

### Способ А — PHPUnit + PCOV / Xdebug (`clover.xml`)

```bash
composer coverage
composer coverage-gate
```

`tools/coverage-gate.php` разбирает `clover.xml`, считает операторы (`stmt`) в `src/`, `index.php` и `legacy.php` и завершается с ненулевым кодом при покрытии ниже `100%`.

### Способ Б — Портативный инструментатор без расширений

Работает в любой сборке PHP ≥ 8.1 без Xdebug и PCOV: копирует исходники во временный каталог `.cov/`, вставляет учёт строк на уровне лексера `token_get_all()` и агрегирует попадания из юнит-тестов и HTTP-запросов встроенного сервера:

```bash
php tools/coverage-portable.php build
php tests/coverage-run.php
php tools/integration.php run
php tools/coverage-portable.php report 100
```

Единственные строки, зависящие от наличия в системе `imageavif` и `ext-imagick`, помечены `@codeCoverageIgnore` для минимальных сборок GD и отдельно проверяются в строгом режиме с отключением всех маркеров игнорирования (`IAR_STRICT_COVERAGE=1`).

---

## 3. Инструменты доказательств и диагностики в `tools/`

| Утилита | Команда | Назначение |
| :--- | :--- | :--- |
| `tools/cache.php` | `php tools/cache.php stats` / `clean` / `wipe` | Боевое CLI-обслуживание кеша (PHP 7.0+, см. [раздел о кеше](cache.md)). |
| `tools/compression-proof.php` | `php tools/compression-proof.php` | Таблица «до / после» для сжатия JPEG/PNG/WebP с автоматической попиксельной проверкой отсутствия потерь (код `1` при изменении пикселей). |
| `tools/version-proof.php` | `php tools/version-proof.php` | Наглядная демонстрация пересборки кеша при подмене файла с тем же `mtime` и сравнение `size` / `ctime` / `md5`. |
| `tools/version-cost.php` | `php tools/version-cost.php [--file=путь]` | Микробенчмарк стоимости `stat()` против раздельных вызовов и против `md5_file()` со сбросом `clearstatcache`. |
| `tools/io-probe.php` | `php tools/io-probe.php build / reset / report / guard` | Подсчёт и трассировка каждого файлового вызова на реальном HTTP-запросе; команда `guard <оригинал>` падает с кодом `1`, если на cache hit прочитан или захеширован оригинал. |

Пример полного цикла проверки отсутствия чтения оригинала на cache hit:

```bash
php tools/io-probe.php build
php tools/integration.php setup 0 /tmp/iar-probe
php tools/integration.php payload 0 0 /tmp/iar-probe "" probe > /tmp/iar-hit.json
php tests/Integration/step.php /tmp/iar-hit.json    # прогрев (MISS)
php tools/io-probe.php reset
php tests/Integration/step.php /tmp/iar-hit.json    # проверяемый запрос (HIT)
php tools/io-probe.php guard /tmp/iar-probe/photo.jpg
php tools/io-probe.php report
```

---

## 4. Статический анализ, стиль кода и мутационное тестирование

При установленных dev-зависимостях Composer доступны все проверки качества кода:

```bash
composer stan        # PHPStan (уровень 6, src/ + index.php)
composer cs          # PHP-CS-Fixer --dry-run --diff (@PSR12, strict_types, короткие массивы)
composer mutation    # Infection (порог MSI >= 90%, Covered MSI >= 90%)
composer test-legacy # Полный прогон legacy-наборов и CLI кеша
```

Обратите внимание: конфигурация `.php-cs-fixer.dist.php` проверяет каталоги `src/`, `tests/`, `tools/`, а также корневые файлы `index.php` и `config.php`.

---

## 5. CI: воркфлоу удалён, проверки запускаются вручную

Файл `.github/workflows/ci.yml` удалён из репозитория: пайплайны GitHub Actions не используются, зелёный чек в pull request не требуется. Все проверки выполняются вручную на месте — состав бывшей матрицы сохранён ниже как чек-лист того, что стоит прогнать перед релизом:

1. **`test` (PHP 8.1, 8.2, 8.3, 8.4):** валидация `composer.json`, синтаксический линт всех `.php`, PHPUnit, 70 интеграционных HTTP-сценариев, `tests/health.php`, `tools/compression-proof.php`.
2. **`legacy` (матрица из 10 версий: PHP 7.0, 7.1, 7.2, 7.3, 7.4, 8.0, 8.1, 8.2, 8.3, 8.4 без Composer):** линт автономных файлов, `tests/legacy-compat.php`, `tests/legacy-version.php`, `tools/version-proof.php`, `tests/health.php`, `tools/compression-proof.php`, `tools/cache.php`.
3. **`portable` (без PHPUnit и dev-зависимостей):** `tests/run.php`, барьер `io-probe guard` в режиме по умолчанию и в режиме `md5`, портативный гейт 100% покрытия строк.
4. **`coverage` (PCOV + Infection):** `clover.xml`, `tools/coverage-gate.php` (порог 100%), мутационное тестирование Infection (`MSI ≥ 90%`).
5. **`minimal` (минимальная сборка GD без `exif`/дополнительных энкодеров):** проверка защитных веток деградации.
6. **`imagick` (`ext-imagick` + AVIF + `IAR_STRICT_COVERAGE=1`):** проверка растеризации SVG и строгое 100% покрытие без игнорируемых строк.
7. **`static-analysis`:** PHPStan и проверка код-стайла PHP-CS-Fixer.
