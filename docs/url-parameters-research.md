# Способы передачи размеров: что использует индустрия и что стоит добавить в IAR

Исследование URL-API десяти сервисов ресайза + вывод, какие параметры имеет смысл
добавить в IAR, какой ценой и с каким риском.

Дата исследования: 27.11.2026. Связанные документы: [маршруты в пути](path-routing.md),
[контроль версий](version-control.md).

## Коротко

* Индустрия почти везде разделяет **размер** (`w`, `h`) и **трактовку размера**
  (`fit`/`m`/`c_`). «Максимальная ширина» — это не отдельный параметр, а режим
  «вписать и не увеличивать». В IAR это уже есть: `?w=800` = `m=fit`.
* Значит, IAR не отстаёт по способам передачи: query, пресеты и макросы в пути
  уже работают. Не хватает **выразительности**: компактного `s=800x600`,
  потолков `mw`/`mh`, режимов «вписать с увеличением», «обрезать без увеличения»
  и «точный размер с полями», а также `ar` и `dpr`.
* Самое дешёвое и полезное: **`s=800x600` / `s=800x` / `s=x600`** (чистый синтаксис,
  ноль изменений в геометрии и в именах кеша) и **`mw`/`mh`** (лента с фото
  разной формы). Остальное — по потребности.
* Автоматический размер по заголовкам браузера (`w_auto`) для IAR **не подходит**:
  он ломает правило «один URL — один файл» и раздувает кеш.

---

## 1. Что уже умеет IAR (точка отсчёта)

| Способ | Пример | Где реализовано |
| :--- | :--- | :--- |
| Query-параметры | `?w=800&h=600&m=cover&g=top` | `src/Http/Request.php` |
| Пресет по имени последней папки | `/iar/thumb/photo.jpg` | `aliases.json` → `presets` |
| Макрос ширины/высоты в папке | `/iar/x-1000/photo.jpg`, `/iar/y-600/photo.jpg` | `aliases.json` → `macros` |
| Псевдоним каталога | `/iar/z/file.png` → `/z/s/d/f/file.png` | `aliases.json` → `aliases` |
| Значения по умолчанию | `default_mode`, `default_gravity` | `config.php` |

Важные свойства, которые уже есть и которые надо сохранить:

* **Query важнее пресета**: `/iar/thumb/photo.jpg?w=500` даёт 500, а не 300
  (`Request::mergeParams`, комментарий в коде: «Параметры из пути — это значения по умолчанию»).
* **Пресет и query дают один и тот же кеш-файл**: ключ строится из нормализованных
  `ResizeParams`, а не из строки запроса. Это проверяется тестом паритета.
* `m=fit` **никогда не увеличивает** маленькую картинку (`scaleDown`),
  а `m=cover` — **увеличивает** (`ratio = max(...)`, legacy.php:1239).
* Всё, что больше `max_width`/`max_height`, обрезается до лимита.

Вывод: у IAR уже есть три из пяти способов передачи (query, пресеты, путь-макросы).
Не хватает не «способов», а **выразительности самих размеров**.

---

## 2. Пять способов передачи параметров — сравнение

| Способ | Кто использует | Плюсы | Минусы |
| :--- | :--- | :--- | :--- |
| **Query** `?w=800&h=600` | imgix, weserv, Directus, Shopify, Glide | читается, легко генерировать, легко кинуть в `srcset` | часть CDN требует явной настройки «учитывать query в кеш-ключе»; URL длиннее |
| **Путь с параметрами** `/w_800,h_600,c_fill/photo.jpg` | Cloudinary, Cloudflare (`/cdn-cgi/image/width=800,.../`), Thumbor (`/800x600/smart/`), imgproxy (`/rs:fit:800:600/`), Statamic (`/fit-crop-w-100-h-50/`) | URL выглядит как файл → кешируется любым CDN и прокси; удобно подписывать HMAC | нужен парсер пути; порядок сегментов важен; сложнее писать руками |
| **Суффикс в имени файла** `photo-800x600.jpg`, `photo_450x450.jpg` | WordPress, старый Shopify | максимально «статично», работает без rewrite | размер нельзя отличить от настоящего имени файла; коллизии; трудно менять |
| **Пресеты / варианты** `?key=thumb`, `/public`, `presets: {hero: …}` | Cloudflare variants, Directus `key`, Glide/Statamic presets, **IAR `aliases.json`** | короткие URL, размеры меняются централизованно, меньше мусора в кеше | нужен файл конфигурации; неочевидно, что внутри |
| **HTTP-заголовки** `Sec-CH-Width`, `Sec-CH-DPR`, `Accept` | Cloudinary `w_auto`, ImageKit `w-auto`, imgix | один URL на все устройства, браузер сам сообщает размер | только Chromium-семейство; нужен `Accept-CH` и `sizes`; `Vary` раздувает кеш |

Для IAR вывод простой: **query остаётся основным**, путь-макросы уже есть и их стоит
достроить, суффикс в имени файла добавлять не нужно (он ломает главный принцип —
имя кеш-файла самодостаточно и выводимо из оригинала).

---

## 3. Как индустрия выражает «ширину / макс. ширину / высоту / обе»

Ключевая идея у всех одна: **размер задаётся отдельно, а трактовка размера — отдельно**.
Один и тот же `w=800&h=600` означает разное в зависимости от режима.

| Сервис | Размер | «Вписать, не увеличивать» | «Вписать, можно увеличивать» | «Точный размер с обрезкой» | «Растянуть» | «Точный размер с фоном» |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **imgix** | `w`, `h` | `fit=max` | `fit=clip` (по умолчанию) | `fit=crop` | `fit=scale` | `fit=fill` / `fillmax` |
| **Cloudinary** | `w_`, `h_` | `c_limit` | `c_fit` | `c_fill` / `c_lfill` (без увеличения) | `c_scale` | `c_pad` / `c_lpad` |
| **Cloudflare** | `width`/`w`, `height`/`h` | `fit=scale-down` (по умолчанию) | `fit=contain` | `fit=cover` / `fit=crop` (без увеличения) | `fit=squeeze` | `fit=pad` |
| **Glide (PHP)** | `w`, `h` | `fit=max` | `fit=contain` (по умолчанию) | `fit=crop` | `fit=stretch` | `fit=fill` |
| **weserv** | `w`, `h` (px или `%`) | `fit=inside` + `&we` | `fit=inside` (по умолчанию) | `fit=cover` | `fit=fill` | `fit=contain` + `cbg` |
| **ImageKit** | `w-`, `h-` | `c-at_max` | `c-at_max_enlarge` | `c-maintain_ratio` / `..._no_enlarge` | `c-force` | `cm-pad_resize` |
| **Directus** | `width`, `height` | `fit=inside` + `withoutEnlargement` | `fit=inside` | `fit=cover` | — | `fit=contain` |
| **Shopify** | `width`, `height` | всегда (увеличения нет вообще) | — | `crop=center\|top\|…` | — | `pad_color` |
| **Thumbor** | `/800x600/` | `filters:no_upscale()` | по умолчанию | `/800x600/smart/` | — | — |
| **imgproxy** | `rs:fit:800:600` | `rs:fit:800:600:0` | `rs:fit:800:600:1` | `rs:fill:800:600` | `rs:force` | `rs:fit` + `ex:` (extend) |
| **IAR сейчас** | `w`, `h` | **`m=fit`** | **нет** | `m=cover` (увеличивает) | `m=resize` | **нет** |

Отсюда видны три дырки в IAR:

1. **Вписать с увеличением** — маленькую картинку нельзя дотянуть до рамки,
   не обрезав её (`m=cover` обрежет, `m=resize` исказит пропорции).
2. **Обрезать без увеличения** — `m=cover` всегда тянет маленький оригинал вверх;
   аналога Cloudflare `fit=crop` / Cloudinary `c_lfill` нет.
3. **Точный размер с полями** — квадрат 300×300 из вертикального фото
   без потери краёв получить нельзя.

**Ловушка имён:** `crop` у imgix и Sanity = «заполнить рамку с увеличением»,
а `crop` у Cloudflare = «заполнить рамку **без** увеличения». Поэтому режимы
лучше называть по смыслу (`contain`, `cover`, `cover-down`, `pad`), а не
подглядывать чужие слова.

### 3.1 Отдельные «потолки» вместо режима

imgix пошёл дальше и добавил независимые ограничители: `max-w`, `max-h`, `min-w`, `min-h`.
Они работают только вместе с `fit=crop` и решают конкретную задачу — лента с
пользовательскими фото: «высота 200, но ширина не больше 1200», чтобы панорама
не растянула вёрстку ([max-w](https://docs.imgix.com/en-US/apis/rendering/size/maximum-width),
[max-h](https://docs.imgix.com/en-US/apis/rendering/size/maximum-height),
[min-w](https://docs.imgix.com/en-US/apis/rendering/size/minimum-width)).
Sanity использует тот же движок и те же параметры
([Image transformations](https://www.sanity.io/docs/apis-and-sdks/image-urls)).

Это ровно тот случай, который в IAR сейчас не выражается: `m=cover&h=200` даёт
квадрат/полосу любой ширины.

### 3.2 Размер как доля оригинала

* imgix: `w=0.5` — половина ширины, дробь 0…1
  ([Image Width](https://docs.imgix.com/en-US/apis/rendering/size/image-width)).
* Cloudinary: `w_0.5` — то же; `w_iw` — «исходная ширина».
* weserv: `w=50%` — процентами.

В IAR уже есть суффикс `p` для процентов в обрезке краёв (`ct=15p`), поэтому
`w=50p` будет выглядеть родным, а не заимствованным.

### 3.3 Соотношение сторон вместо второй стороны

Cloudinary и imgix позволяют задать `ar` (aspect ratio) и одну сторону:
`ar_16:9,c_fill,w_800` → 800×450
([Transformation reference](https://cloudinary.com/documentation/transformation_reference)).
Это удобнее, чем считать высоту в шаблоне, и безопаснее для вёрстки.

### 3.4 Плотность пикселей

`dpr` есть у imgix, Cloudinary (`dpr_2.0`), Cloudflare, weserv (1…8), Shopify (`scale: 2`).
Смысл: в шаблоне указывается CSS-размер, а картинка отдаётся в 2–3 раза больше
для retina ([Cloudinary](https://cloudinary.com/documentation/transformation_reference),
[weserv](https://wsrv.nl/docs/size)). У Cloudflare `dpr` ограничен двойкой
([Features](https://developers.cloudflare.com/images/optimization/features/)).

### 3.5 Автоматический размер по заголовкам браузера

Cloudinary `w_auto` + `c_limit`: браузер присылает `Sec-CH-Width` (реальная ширина
картинки в device-px) и `Sec-CH-DPR`, сервер округляет вверх до шага 100 px и
отдаёт `Vary: Sec-CH-Width, Sec-CH-DPR`. Обязательное условие — атрибут `sizes`
у `<img>`: без него заголовок `Width` не отправляется. Если подсказок нет,
работает fallback-ширина (`w_auto:100:360`)
([Cloudinary](https://cloudinary.com/documentation/responsive_server_side_client_hints),
[спецификация WICG](https://wicg.github.io/responsive-image-client-hints/)).
ImageKit дополнительно возвращает `Content-DPR`, чтобы браузер правильно
масштабировал округлённую картинку
([Image Transformation](https://imagekit.io/docs/image-transformation)).

---

## 4. Что стоит добавить в IAR

Приоритеты — по соотношению «польза / цена». Всё обратно совместимо: старые URL
продолжают работать и дают те же имена кеш-файлов.

### P1 — только синтаксис, геометрия не меняется

| Что | Пример | Зачем | Цена |
| :--- | :--- | :--- | :--- |
| Компактный размер `s` | `?s=800x600`, `?s=800x`, `?s=x600` | один параметр вместо двух; привычно по Shopify (`450x450`, `450x`, `x450`) | парсер + тесты; в ключ кеша не попадает отдельно — нормализуется в `w`/`h` |
| Длинные алиасы | `?width=800&height=600` | читаемость, совместимость с Directus/Cloudflare/Shopify | то же |
| Проценты | `?w=50p` | «половина оригинала» без знания его размеров | в ключ кеша пишется как `50p`, в пиксели переводится **только при генерации** — проверка актуальности не дорожает |
| Потолки `mw`/`mh` | `?m=cover&h=200&mw=1200` | лента: высота фиксирована, ширина ограничена | новая ветвь геометрии + тесты |

### P2 — новые режимы (закрывают реальные дырки)

| Что | Пример | Аналог | Зачем |
| :--- | :--- | :--- | :--- |
| `m=contain` | `?w=800&h=600&m=contain` | imgix `clip`, Cloudinary `c_fit`, Cloudflare `contain` | вписать **с увеличением** маленьких картинок, без искажений |
| `m=cover-down` | `?s=300x300&m=cover-down` | Cloudflare `crop`, Cloudinary `c_lfill`, ImageKit `..._no_enlarge` | точная рамка для больших фото, маленький оригинал отдаётся как есть — без мыла |
| `m=pad` + `bg` | `?w=300&h=300&m=pad&bg=fff` | Cloudinary `c_pad`, Glide `fill`, Cloudflare `pad` | точный квадрат для каталога без обрезки товара. Для обычной вёрстки дешевле CSS `object-fit: contain` — Cloudflare прямо это советует; `pad` нужен там, где CSS нет: `og:image`, письма, PDF |
| `ar` | `?ar=16:9&w=800&m=cover` | Cloudinary `ar_`, imgix `ar` | вторая сторона вычисляется, вёрстка не считается вручную |
| `dpr` | `?w=400&dpr=2` | все | retina без ручного умножения; лимиты `max_width` продолжают действовать |

### P3 — по желанию

| Что | Пример | Комментарий |
| :--- | :--- | :--- |
| Макрос размера в папке | `/iar/800x600/photo.jpg` | естественное продолжение уже существующих `x-1000` / `y-1000`; один парсер, ноль новых понятий |
| Алиасы режимов для мигрирующих | `m=max`, `m=limit`, `m=scale-down` → `fit`; `m=crop` → `cover`; `m=stretch` → `resize` | только **однозначные** имена. `fill` и `contain` у разных сервисов означают разное — их алиасить нельзя |
| Подпись HMAC | `/iar/sig/<hmac>/…` | нужна, только если параметры станут недоверенными. Сейчас злоупотребление уже ограничено `max_width`/`max_height` и лимитами входа |

### Что добавлять НЕ стоит

| Идея | Почему нет |
| :--- | :--- |
| `w=auto` по Client Hints | требует `Accept-CH`, работает не во всех браузерах, `Vary: Sec-CH-Width, Sec-CH-DPR` раздувает кеш и ломает главный принцип «один URL — один файл». Для IAR правильнее `srcset` + `sizes` |
| Суффикс в имени файла (`photo-800x600.jpg`) | неотличим от настоящего файла, ломает выводимость имени кеша и точечную чистку |
| Цепочки трансформаций (`/w_200,c_fill/e_blur:300/`) | у IAR одна операция на запрос; цепочки умножают варианты кеша и время генерации |
| Проценты через дробь (`w=0.5`) | конфликтует с целочисленной валидацией; `w=50p` однозначнее, уже в стиле проекта (`ct=15p`) и совпадает с Cloudflare, где `width=50p` — тоже проценты |
| `min-w`/`min-h` (imgix) | нижняя граница размера нужна редко, а вариантов кеша добавляет много; при необходимости закрывается `m=contain` |

---

## 5. Правила, без которых любой новый параметр сломает проект

1. **Канонический ключ кеша.** `?w=800`, `?width=800`, `?s=800x` и `/iar/x-800/`
   обязаны давать **один** файл. Иначе один и тот же кадр будет храниться
   в четырёх экземплярах, а точечная чистка перестанет находить все варианты.
   В IAR это уже обеспечено архитектурно: ключ строится из `ResizeParams`.
2. **Пресет — это значение по умолчанию.** Явный query всегда важнее
   (текущее поведение, менять нельзя).
3. **Лимиты применяются после всех вычислений.** `dpr`, `ar`, проценты и `mw`
   не должны обходить `max_width`/`max_height`/`max_input_*`.
4. **Мусор → 400, а не тихая подмена.** `s=800xabc`, `ar=0:9`, `dpr=99` — явная
   ошибка. Спорные комбинации — `X-Iar-Warning` (механизм уже есть для обрезки краёв).
5. **`Vary` только когда ответ реально зависит от заголовка.** Сейчас так работает
   `Accept`; для `dpr` из query `Vary` не нужен вовсе — размер уже в URL.
6. **Проверка актуальности не должна подорожать.** Новые параметры читаются
   из URL, а не из файла; на cache hit по-прежнему один `stat()`. Проценты
   (`w=50p`) хранятся в имени кеш-файла как есть и переводятся в пиксели только
   при генерации — иначе пришлось бы декодировать оригинал на каждом запросе.
7. **Один размер — один вариант.** `dpr` и `ar` вычисляются до построения ключа,
   поэтому `?w=400&dpr=2` и `?w=800` обязаны давать один файл, а не два.
   Исключение — проценты: `w=50p` нельзя свернуть в пиксели без чтения оригинала,
   поэтому в ключе он остаётся строкой `50p` (см. п. 6).
8. **Белый список пресетов расширяется вместе с API.** Сейчас пресет принимает
   только `w`, `h`, `m`, `g`, `fm`, `ct`, `cr`, `cb`, `cl`
   (`docs/path-routing.md`, §2.2). Любой новый параметр надо добавить туда же,
   иначе `/iar/thumb/…` и `?…` перестанут быть эквивалентными.
9. **Оба движка сразу.** Параметр живёт и в `src/`, и в `legacy.php`; расхождение
   ловится тестами паритета. Цена каждого нового параметра — двойная реализация.

---

## 6. Готовые рецепты для типовых задач

| Задача | Сейчас в IAR | С предложенными параметрами |
| :--- | :--- | :--- |
| Ширина не больше 800, высота любая | `?w=800` | `?s=800x` |
| Высота не больше 600, ширина любая | `?h=600` | `?s=x600` |
| Вписать в коробку 800×600 | `?w=800&h=600` | `?s=800x600` |
| Квадрат 300 с обрезкой по центру | `?w=300&h=300&m=cover` | `?s=300x300&m=cover` |
| Квадрат 300 без обрезки, белые поля | **нельзя** | `?s=300x300&m=pad&bg=fff` |
| Увеличить маленькую иконку до 200 | **нельзя без искажения** | `?s=200x200&m=contain` |
| Обложка 16:9 шириной 1200 | `?w=1200&h=675&m=cover` | `?ar=16:9&w=1200&m=cover` |
| Лента: высота 200, ширина ≤ 1200 | **нельзя** | `?h=200&m=cover&mw=1200` |
| Квадрат 300 из большого фото, но маленькое не тянуть | **нельзя** (`cover` увеличит) | `?s=300x300&m=cover-down` |
| Retina-вариант | `?w=800` (вручную ×2) | `?w=400&dpr=2` |
| Половина оригинала | **нельзя** | `?w=50p` |

---

## 7. Таблица перевода для мигрирующих с других сервисов

| Откуда | Их параметр | В IAR |
| :--- | :--- | :--- |
| Cloudinary | `c_limit,w_800` | `?w=800` (или `?s=800x`) |
| Cloudinary | `c_fit,w_800,h_600` | `?s=800x600&m=contain` (P2) |
| Cloudinary | `c_fill,w_300,h_300,g_face` | `?s=300x300&m=cover` (лицо не детектируется, `g=center`) |
| Cloudinary | `c_pad,w_300,h_300,b_white` | `?s=300x300&m=pad&bg=fff` (P2) |
| imgix | `fit=max&w=800` | `?w=800` |
| imgix | `fit=crop&h=200&max-w=1200` | `?h=200&m=cover&mw=1200` (P1) |
| Cloudflare | `width=800,fit=scale-down` | `?w=800` |
| Cloudflare | `width=300,height=300,fit=cover` | `?s=300x300&m=cover` |
| Cloudflare | `width=300,height=300,fit=crop` | `?s=300x300&m=cover-down` (P2) |
| Sanity / imgix | `h=200&fit=crop&max-w=1200` | `?h=200&m=cover&mw=1200` (P1) |
| Glide | `fit=max&w=800` | `?w=800` |
| Glide | `fit=crop&w=300&h=300&crop=center` | `?s=300x300&m=cover&g=center` |
| weserv | `w=300&h=300&fit=inside&we` | `?s=300x300` |
| Shopify | `width: 450, height: 450, crop: 'center'` | `?s=450x450&m=cover` |
| Thumbor | `/fit-in/800x600/` | `?s=800x600` |
| imgproxy | `rs:fit:800:600:0` | `?s=800x600` |

---

## 8. Источники

* imgix: [fit](https://docs.imgix.com/en-US/apis/rendering/size/resize-fit-mode),
  [w](https://docs.imgix.com/en-US/apis/rendering/size/image-width),
  [max-w](https://docs.imgix.com/en-US/apis/rendering/size/maximum-width),
  [max-h](https://docs.imgix.com/en-US/apis/rendering/size/maximum-height),
  [min-w](https://docs.imgix.com/en-US/apis/rendering/size/minimum-width)
* Cloudinary: [Transformation URL API reference](https://cloudinary.com/documentation/transformation_reference),
  [Responsive images using client hints](https://cloudinary.com/documentation/responsive_server_side_client_hints)
* Cloudflare: [Transform via URL](https://developers.cloudflare.com/images/optimization/transformations/url/),
  [все параметры, включая таблицу `fit` и `dpr`](https://developers.cloudflare.com/images/optimization/features/),
  [предопределённые варианты](https://developers.cloudflare.com/images/optimization/hosted-images/create-variants/)
* Glide/Statamic: [Image Manipulation (Glide)](https://statamic.dev/image-manipulation)
* weserv: [Size](https://wsrv.nl/docs/size), [Fit](https://wsrv.nl/docs/fit)
* ImageKit: [Resize and crop](https://imagekit.io/docs/image-resize-and-crop),
  [Image Transformation (client hints)](https://imagekit.io/docs/image-transformation),
  [миграция с Cloudinary](https://imagekit.io/docs/migration/cloudinary)
* Directus: [Transform Files](https://directus.io/docs/guides/files/transform)
* Shopify: [image_url](https://shopify.dev/docs/api/liquid/filters/image_url),
  [img_url (устаревший, строки размера `450x450`)](https://shopify.dev/docs/api/liquid/filters/img_url)
* Thumbor: [документация, раздел Usage](https://app.readthedocs.org/projects/thumbor/downloads/pdf/stable/)
* imgproxy: [формат URL и опции](https://wener.me/notes/service/media/server/imgproxy)
* Sanity (тот же движок, что imgix): [Image transformations](https://www.sanity.io/docs/apis-and-sdks/image-urls)
* Client Hints: [Responsive Image Client Hints (WICG)](https://wicg.github.io/responsive-image-client-hints/)
