# Установка, веб-серверы и обновление через Git

Полное руководство по развёртыванию IAR, настройке Apache и nginx и безопасному обновлению репозитория через `git pull` без потери пользовательских настроек и маршрутов.

Связанные разделы: [справочник конфигурации](configuration.md), [маршруты в пути](path-routing.md), [панель диагностики `/health/`](health-panel.md).

---

## 1. Системные требования

| Компонент | Минимум | Рекомендуется | Примечание |
| :--- | :---: | :---: | :--- |
| **PHP** | **≥ 7.0** | **8.1 – 8.4** | На PHP 7.0–8.0 работает встроенный движок `legacy.php`; с PHP 8.1 при наличии `vendor/` включается основной движок `src/` |
| **`ext-gd`** | обязательно | с поддержкой WebP и AVIF | Без GD растровые изображения не масштабируются — IAR отдаёт оригиналы |
| **`ext-zlib`** | желательно | да | Нужен для сжатия PNG без потерь (`png_optimize`); без него шаг безопасно пропускается |
| **`ext-exif`** | необязательно | да | Нужен для автоповорота JPEG-фотографий по тегу EXIF Orientation (в основном движке) |
| **`ext-imagick`** | необязательно | да (если есть SVG) | Нужен для растеризации SVG в PNG/WebP/JPEG/AVIF; без него SVG отдаётся как есть |
| **Composer** | не требуется | да (для PHP ≥ 8.1) | Без `vendor/` автоматически работает `legacy.php` |
| **Веб-сервер** | любой с PHP | Apache 2.4 (`mod_rewrite`, `mod_headers`) или nginx + PHP-FPM | Для коротких URL и прямой отдачи статики из `cache/` |

Проверить возможности конкретного сервера можно через встроенную [панель диагностики `/health/`](health-panel.md) или консольным скриптом:

```bash
php tools/compression-proof.php
```

---

## 2. Установка

### Способ А — готовая сборка `dist` (рекомендуется, без Composer)

В репозитории есть служебная ветка **`dist`** — это всегда самая свежая **готовая к работе** сборка: боевой код + уже собранный runtime-`vendor/` (`intervention/image`), без тестов и dev-инструментов. На сервере ничего доустанавливать не нужно.

```bash
cd /путь/к/корню/сайта
git clone --depth 1 --branch dist https://github.com/sergey0002/iar.git iar
```

Если на сервере **PHP 7.0–8.0**, эта же сборка тоже подойдёт: `index.php` автоматически переключится на `legacy.php` (собранный `vendor/` просто не используется). Обновление такой установки — одна команда, см. [раздел 4](#4-обновление-одной-командой-из-ветки-dist).

### Способ Б — из исходников через Git + Composer

Для установки из стабильных исходников используйте `release/2.0`. Новые изменения проходят проверку в `main` и переходят в релиз отдельным решением при выпуске.

```bash
cd /путь/к/корню/сайта
git clone --branch release/2.0 https://github.com/sergey0002/iar.git iar
cd iar
```

Если на сервере **PHP ≥ 8.1**, установите runtime-зависимости основного движка (`intervention/image`):

```bash
composer install --no-dev --optimize-autoloader
```

Если глобального `composer` нет на сервере, скачайте локальный `composer.phar` (он уже добавлен в `.gitignore`):

```bash
php -r "copy('https://getcomposer.org/installer', 'cs.php');"
php cs.php --filename=composer.phar --quiet && rm cs.php
php composer.phar install --no-dev --optimize-autoloader
```

Если на сервере **PHP 7.0–8.0** или запускать Composer нельзя — ничего устанавливать не нужно: `index.php` автоматически переключится на `legacy.php`.

### Способ В — копирование архива

Скопируйте папку `iar/` в публичный каталог сайта (либо уже вместе с собранной папкой `vendor/`, либо без неё — во втором случае будет работать `legacy.php`). Готовый архив проще всего получить из ветки `dist`:

### Права доступа к файловой системе

Процессу PHP (обычно `www-data` / `nginx` / `apache`) требуются права на запись в два подкаталога внутри `iar/`:

* `iar/cache/` — для сохранения сгенерированных вариантов и `.lock`-файлов блокировки;
* `iar/log/` — для записи отладочного лога (если включён `logging => true`) и счётчика попыток входа в панель `/health/` (`log/health-auth.json`).

Оба каталога создаются автоматически с правами `0755`, если родительская папка `iar/` доступна на запись:

```bash
chown -R www-data:www-data /путь/к/корню/сайта/iar/cache /путь/к/корню/сайта/iar/log
chmod 755 /путь/к/корню/сайта/iar/cache /путь/к/корню/сайта/iar/log
```

### Переименование папки

Имя каталога `iar/` нигде жёстко не зашито: его можно назвать `/img/`, `/thumbs/`, `/resize/` и т. п. Все пути вычисляются от `__DIR__` и `$_SERVER['SCRIPT_NAME']`, а правила `.htaccess` написаны относительно текущего каталога. При использовании nginx достаточно заменить префикс `/iar/` в блоках `location`.

---

## 3. Настройка веб-сервера

### Apache

Готовый `.htaccess` лежит в корне папки `iar/` и `health/.htaccess` — в папке панели. Требуются модули `mod_rewrite`, `mod_headers` и директива `AllowOverride All` для каталога сайта.

Что делает комплектный `.htaccess`:

1. Отключает листинг каталогов (`Options -Indexes`).
2. Блокирует любые скрытые файлы и папки (`.git/`, `.env`, `.htaccess` и др.) кодом `403`.
3. Закрывает служебные каталоги `log/`, `vendor/`, `src/`, `docs/`, `tests/`, `tools/` кодом `403`.
4. Отдаёт уже существующие файлы в `cache/` силами самого Apache (без запуска PHP) с заголовками `Cache-Control: public, max-age=31536000, immutable` и `X-Content-Type-Options: nosniff`.
5. Передаёт запросы к изображениям в `index.php`, сохраняя исходные параметры запроса. Apache передаёт имя файла отдельной переменной, поэтому пробелы, `&`, `#` и другие символы в имени не меняют параметры.
6. Запрещает прямой вызов любых `.php`-файлов, кроме точек входа `index.php` и `health/index.php`.
7. Закрывает конфигурационные и сборочные файлы (`config.php`, `config.local.php`, `aliases.json`, `aliases.local.json`, `composer.json`, `composer.lock`, `*.log`).
8. Добавляет `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox` для `.svg` при прямой раздаче из кеша.

### nginx

В nginx файлы `.htaccess` не читаются — добавьте следующие блоки внутрь `server { ... }` (замените `/iar/` и путь к сокету `php-fpm` при необходимости):

```nginx
# 1. Скрытые файлы (.git, .htaccess, .env) и служебные ресурсы закрыты снаружи
location ~ ^/iar/(config(\.local)?\.php|aliases(\.local)?\.json|composer\.|phpunit\.xml|infection\.json|phpstan\.neon|src/|docs/|tests/|tools/|log/|vendor/|\.) {
    deny all;
}

# 2. Прямая отдача готовых файлов кеша силами nginx (без PHP)
location ^~ /iar/cache/ {
    try_files $uri @iar;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Cache-Control "public, max-age=31536000, immutable" always;

    location ~* \.svg$ {
        add_header X-Content-Type-Options "nosniff" always;
        add_header Cache-Control "public, max-age=31536000, immutable" always;
        add_header Content-Security-Policy "default-src 'none'; style-src 'unsafe-inline'; sandbox" always;
    }
}

# 3. Панель диагностики /iar/health/ (вход по паролю health_password)
location = /iar/health/ {
    index index.php;
    try_files /iar/health/index.php =404;
}

location = /iar/health/index.php {
    fastcgi_pass unix:/run/php/php-fpm.sock;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
}

location ~ ^/iar/health/(?!index\.php$).*\.php$ {
    deny all;
}

# 4. Точка входа обработчика изображений
location = /iar/index.php {
    fastcgi_pass unix:/run/php/php-fpm.sock;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
}

# Запрет прямого запуска любых других PHP-файлов внутри /iar/
location ~ ^/iar/.*\.php$ {
    deny all;
}

# 5. Все запросы к /iar/... сначала ищут готовый файл, иначе уходят в обработчик
location /iar/ {
    try_files $uri @iar;
}

location @iar {
    rewrite ^/iar/(.*)$ /iar/index.php?name=$1 last;
}
```

---

## 4. Безопасное обновление через Git без потери настроек

### Обновление одной командой из ветки `dist`

Если установка сделана из ветки `dist` (см. [Способ А](#2-установка)), обновление — это **одна команда**, Composer на сервере не нужен:

```bash
cd /путь/к/корню/сайта/iar
./update.sh
```

Скрипт `update.sh` (лежит в корне сборки) выполняет `git fetch --depth 1 origin dist` и `git reset --hard FETCH_HEAD`, то есть подтягивает самый свежий готовый снимок. Если предпочитаете без скрипта — тот же результат даёт одна строка:

```bash
git -C /путь/к/корню/сайта/iar fetch --depth 1 origin dist && git -C /путь/к/корню/сайта/iar reset --hard FETCH_HEAD
```

Безопасность: `config.local.php`, `aliases.local.json`, содержимое `cache/` и `log/` — **не отслеживаются** (перечислены в `.gitignore` ветки `dist`), поэтому `reset --hard` их не удаляет и не перезаписывает. `git reset --hard` откатывает только отслеживаемые файлы сборки к свежему снимку — не редактируйте в них ничего вручную.

> **Как поддерживается ветка `dist`.** Это генерируемая ветка: `tools/build-dist.sh` собирает runtime (боевой код + `vendor/` только с `intervention/image` + `intervention/gif`, без тестов и dev-зависимостей) и публикует её форс-пушем. Запускается вручную из ветки с релизным кодом после изменений — CI для этого не требуется:
>
> ```bash
> bash tools/build-dist.sh --push release/2.0
> ```
>
> Без флага `--push` скрипт просто соберёт снимок во временном каталоге для проверки.

### Почему нельзя редактировать `config.php` и `aliases.json` напрямую

Файлы `config.php` и `aliases.json` **отслеживаются в Git** как шаблоны со значениями по умолчанию. Если менять их прямо на сервере:

* `git pull` остановится с ошибкой конфликта при любом обновлении этих файлов в репозитории;
* случайный `git checkout -- .` или `git reset --hard` безвозвратно сотрёт пароль панели `/health/`, качество сжатия, пути и пользовательские псевдонимы;
* секреты (например, `health_password`) и внутренняя структура каталогов рискуют случайно попасть в коммит.

### Как хранить настройки правильно (механизм локальных файлов)

В IAR предусмотрены два локальных файла, которые **внесены в `.gitignore`**, **закрыты от HTTP в `.htaccess`** и **никогда не затрагиваются Git**:

| Назначение | Шаблон в Git (не трогать) | Ваш локальный файл (в `.gitignore`) |
| :--- | :--- | :--- |
| Параметры движка и пароль `/health/` | `config.php` | **`config.local.php`** |
| Псевдонимы каталогов, пресеты, макросы | `aliases.json` | **`aliases.local.json`** |

#### Шаг 1. Локальные настройки PHP — `config.local.php`

Создайте `config.local.php` рядом с `config.php` и укажите в нём **только те ключи, которые отличаются от значений по умолчанию**:

```php
<?php

declare(strict_types=1);

return [
    'jpeg_quality' => 85,
    'webp_quality' => 85,
    'health_password' => 'длинная-случайная-строка-минимум-20-символов',
    'aliases_file' => __DIR__ . '/aliases.local.json',
];
```

Все точки входа проекта (`src/Config.php`, аварийный загрузчик `src/Bootstrap.php`, резервный движок `legacy.php`, панель `health/` и CLI `tools/cache.php`) автоматически читают `config.php`, а затем накладывают поверх него массив из `config.local.php` (`array_merge`). Новые параметры, появляющиеся в будущих версиях IAR в `config.php`, подхватятся автоматически со своими безопасными значениями по умолчанию.

#### Шаг 2. Локальные маршруты — `aliases.local.json`

Если вы используете собственные псевдонимы каталогов или пресеты размеров:

1. Скопируйте шаблон:
   ```bash
   cp aliases.json aliases.local.json
   ```
2. Отредактируйте `aliases.local.json` под структуру своего сайта (или отключите маршрутизацию в `config.local.php`, указав `'aliases_file' => ''`, если демо-псевдонимы `z` и `img` из комплектного `aliases.json` вам не нужны).
3. Убедитесь, что в `config.local.php` прописан путь:
   ```php
   'aliases_file' => __DIR__ . '/aliases.local.json',
   ```

> **Технический нюанс для основного движка:** при обычной работе, при ошибках обработки (`ProcessingException`) и при ошибках конфигурации `Bootstrap` берёт путь к маршрутам из `aliases_file` (то есть из `aliases.local.json`). Лишь в крайнем случае фатального краха интерпретатора (`E_ERROR`, например исчерпание `memory_limit` до отправки заголовков) shutdown-обработчик основного движка не перечитывает конфиг и обращается только к файлу `aliases.json` рядом с `index.php` (в `legacy.php` даже shutdown использует уже загруженный `aliases_file`).

### Что защищено в `.gitignore` при обновлении

При выполнении `git pull` гарантированно остаются нетронутыми:

* `/config.local.php` — локальная конфигурация и пароль панели `/health/`;
* `/aliases.local.json` — локальные псевдонимы, пресеты и макросы;
* `/cache/*` — все сгенерированные миниатюры;
* `/log/*` — отладочные логи и `health-auth.json`;
* `/vendor/` и `/composer.phar` — установленные зависимости Composer.

### Штатная процедура обновления через Git

Когда все настройки вынесены в `config.local.php` и `aliases.local.json`, рабочее дерево остаётся чистым (`git status` не показывает изменённых отслеживаемых файлов), и обновление сводится к двум командам:

```bash
cd /путь/к/корню/сайта/iar

# 1. Подтянуть свежую версию без слияний
git pull --ff-only

# 2. Обновить зависимости (только если используется основной движок на PHP >= 8.1)
composer install --no-dev --optimize-autoloader
```

Сбрасывать кеш вручную не требуется: если в обновлении или настройках изменились параметры кодирования, отпечаток настроек в имени кеш-файла (`cache_key_config_hash => true`) сменится сам; при желании старые файлы можно убрать через `php tools/cache.php wipe`.

### Что делать, если `config.php` или `aliases.json` уже были изменены вручную

Если на действующем сервере правки уже внесены прямо в отслеживаемые файлы, перенесите их перед обновлением, чтобы не потерять ни одной настройки:

```bash
cd /путь/к/корню/сайта/iar

# 1. Посмотрите все сделанные вами изменения
git diff config.php aliases.json

# 2. Если менялся aliases.json — сохраните его как локальный файл маршрутов
cp aliases.json aliases.local.json

# 3. Перенесите изменённые ключи из git diff в config.local.php
#    (не забудьте добавить 'aliases_file' => __DIR__ . '/aliases.local.json', если скопировали маршруты)
nano config.local.php

# 4. Верните отслеживаемые шаблоны к чистому состоянию репозитория
git checkout -- config.php aliases.json

# 5. Проверьте, что git status чист, и выполните обновление
git status
git pull --ff-only
composer install --no-dev --optimize-autoloader
```

После этого проверьте действующие значения в панели `/health/` (секция **«Параметры конфигурации»** явно помечает каждый переопределённый ключ и предупреждает об опечатках в именах ключей).
