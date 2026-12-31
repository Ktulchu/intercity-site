# Блог InterCity: реализация и проверка

Ветка `feature/blog-seo` создана от актуального на начало работы `origin/main`, commit `a50de3d24d2a567a15565b41f128175b7d93679f`. Merge и deployment не выполнялись.

## Источник контента

Изучены действующий [список блога](https://intercity44.ru/blog), доступные через веб-просмотр публикации и исходники `C:/Сайты/intersity.site` (только чтение):

- `frontend/config/main.php`, `common/components/SefRule.php`: Yii SefRule сопоставлял путь с `alias.url`, затем использовал controller/action/safe.
- `common/models/Category.php::saveAll()`: alias составлялся из адреса родителя и сохранённого `category.seourl`. Самостоятельная транслитерация при чтении отсутствует.
- `frontend/controllers/CategoryController.php` и `frontend/views/category/view.php`: опубликованные дочерние category, title из content.title с fallback на name, H1 из content.h1, description из content.meta_description, анонсы из content.anons.
- Локальный SELECT существующей общей БД: корень category 3, семь опубликованных статей 23, 22, 20, 18, 17, 16, 15. Их URL и заголовки совпадают с перечнем ссылок действующего списка. В выборке `/blog` и `/blog/%` других записей нет.

Используются прежние `category`, `content`, `alias`, оригиналы фотографий в `public/userdata/images/content`, оригинальный фон `public/images/24d9573_1.jpg`. Таблицы `article`/`article_seo` для этого блога не используются. Копии текстов в приложении, новая БД, изменения схемы, административная панель и запись в общую CRM не создавались. Локальный снимок публичных записей для сравнения находится только в игнорируемом `var/blog-source.json`, в Git не включён.

## Результат

`/blog` и страницы статей обслуживает Symfony Routing и отдельный BlogController. Контент, SEO и ссылки формируются Twig на сервере. Блог не добавляет JavaScript или Vue. Существующий Bootstrap обеспечивает сетку: <768 px одна карточка, 768–991 px две, от 992 px три. Карточки полупрозрачные белые; фото 8:5 с object-fit:cover, анонсы ограничены четырьмя строками через CSS, кнопки выровнены снизу. Исходные анонсы не сокращаются в БД.

Статья выводит оригинальное изображение без обрезки, полный текст, H1, хлебные крошки и возврат к списку. Безопасный HTML сохраняет абзацы, заголовки, списки и выделения. Общий PublicCatalog::html не применяется: он удаляет абзацы по словам, что нарушало бы требование полного оригинального текста.

В общий гостевой navbar добавлен только fallback-пункт «Блог», если источник меню ещё не содержит `/blog`. Поэтому пункт есть и в горизонтальном, и в мобильном меню без дублирования. Главная, кабинет, авторизация, регистрации, API и бизнес-логика трансферов не изменены. Разметка шапки, футера, оригинальные логотипы и анимация заголовка сохранены.

## URL и SEO

Полная таблица восьми известных публичных страниц: [blog-url-map.csv](blog-url-map.csv). Старый и новый URL каждой страницы совпадают; миграционные редиректы для них не нужны. `%E2%80%93` — существующий символ «–», `%3A` — двоеточие; percent encoding не означает новый slug.

| Старая страница, путь после `/blog` | Новый путь | Локальный HTTP |
|---|---|---|
| пустой путь | `/blog` | 200 |
| `/zakazat-taksi-kostroma-–-moskva` | тот же | 200 |
| `/kostroma-kurskij-vokzal` | тот же | 200 |
| `/transfer-kostroma-–-leningradskij-vokzal` | тот же | 200 |
| `/transfer-kostroma-–-yaroslavskij-vokzal` | тот же | 200 |
| `/komfort-i-udobstvo-transfera-kostroma---vnukovo` | тот же | 200 |
| `/transfer-kostroma-–-sheremetevo:-prostoj-sposob-popast-v-aeroport` | тот же | 200 |
| `/udobnyj-transfer-kostroma-–-domodedovo` | тот же | 200 |

Существующие slug не генерируются заново. Путь декодируется ровно один раз; выходные ссылки кодируются по сегментам. Проверены верхний/нижний регистр percent encoding, кириллица, тире, двоеточие и HEAD. Title, description и H1 сохранены из существующего источника, включая пустую description списка. Краевые пробелы title браузер стандартно убирает в DOM, исходный Twig их сохраняет.

Canonical каждой страницы абсолютный, без query string. Единый базовый URL задаётся существующей переменной окружения `DEFAULT_URI`, параметром Symfony `site_uri` и Twig-переменной `canonical_root`. В production задать `DEFAULT_URI=https://intercity44.ru`, локально — `http://localhost:8082`; завершающий `/` нормализуется. HTTP Host и X-Forwarded-Host для SEO-адресов не используются. Константа BlogCatalog::ORIGIN удалена. Дополнительный alias одной записи, `/category/view?id=...`, `/BLOG` и устаревшая пагинация с `?page=` направляются одним 301 на корневой относительный адрес (`/blog` или `/blog/...`) в текущем сайте. Ссылки и изображения, включая og:image, также относительны корню; og:url использует тот же настроенный URL, что canonical. Общий CMS fallback не может отдать вторую версию блога из-за регистронезависимой collation MySQL. Несуществующие и неопубликованные записи возвращают 404; снятие с публикации корня скрывает статьи. Известные tracking query не меняют canonical.

Sitemap содержит URL списка и всех опубликованных статей ровно по одному на запись, с тем же базовым URL из DEFAULT_URI и кодированием, что canonical. Неопубликованные записи и дополнительные aliases в блоговую часть sitemap не попадают. `/robots.txt` формируется Symfony через Twig с `Content-Type: text/plain` и ссылкой `DEFAULT_URI/sitemap.xml`; статический public/robots.txt удалён. Правила индексации сохранены. XML sitemap остаётся доступен и по прежним служебным aliases; это один и тот же документ. Таблица URL выше фиксирует существующие production-адреса; их SEF-пути одинаковы при любом настроенном домене.

Для новых записей подготовлен `BlogCatalog::newSlug()` и команда `php bin/console app:blog:slug CATEGORY_ID "Заголовок"`: Unicode-slug с уникальным ID, ограничением длины и проверкой конфликтов с существующими aliases. Команда только предлагает адрес, ничего не записывает. Это вспомогательный шаг для существующего процесса публикации: сохранить предложенный slug один раз при создании alias новой записи; при редактировании заголовка оставлять seourl и alias.url прежними. Изменять уже существующую запись через команду нельзя. Внешний старый редактор остаётся прежним; он технически позволяет вручную менять seourl, поэтому неизменность опубликованных URL должна сохраняться и в редакционном процессе.

## Проверки

Все локальные проверки завершены успешно:

| Проверка | Результат |
|---|---|
| Восемь существующих URL, title/description/H1/canonical | Совпадают с источником; HTTP 200 |
| Полные тексты семи статей | Совпадают после нормализации HTML/пробелов; абзацы не вырезаны |
| Изображения | Все фото статей, логотипы загружаются; naturalWidth > 0 |
| 404/301, опубликованность, Unicode, aliases, защита от дублей | Новые PHP-тесты проходят на MySQL 5.7.13, включая реальные запросы Symfony; записи откатываются |
| Без JavaScript | Список, тексты, ссылки, SEO и изображения доступны |
| 320, 390, 768, 1024, 1440 px | 1/1/2/3/3 колонки, равная высота в ряду, кнопки снизу, нет горизонтального переполнения |
| Разная длина заголовков и анонсов | Проверена на семи оригинальных публикациях |
| Мобильное меню с JavaScript | Переключатель раскрывает пункт «Блог» |
| Шапка и футер | Разметка не менялась, кроме добавления пункта меню; логотипы и rainbow-анимация проверены, скриншоты просмотрены |
| Браузерные SEO/визуальные проверки | 202 успешные проверки на localhost: [blog-checks.json](blog-checks.json), включая переход по 301 без ухода на другой домен |
| Конфигурация базового URL | Два прогона Symfony/MySQL: `http://localhost:8083` и `https://preview.intercity.example/`; canonical, og:url, sitemap и robots используют только конфигурацию, несмотря на посторонние Host/X-Forwarded-Host. 301, ссылки и изображения относительны корню; завершающий slash не удваивается |
| Существующий acceptance.php | 34 проверки |
| Существующий booking_regression.php | 54 проверки |
| Существующий http_acceptance.py | 177 проверок на восстановленных штатных fixtures site_qa |
| Существующий booking_frontend.cjs | 20 тестов |
| mail_delivery.php | Успех |
| Composer validate, lint:container, lint:twig, PHP syntax | Успех; Composer выводит существующее предупреждение о владельце Git checkout в контейнере |
| CI | Новый blog_regression.php добавлен в существующий mysql57 job; удалённый результат виден в Draft PR |

Ограничение production-аудита: прямые HTTPS-запросы из локальной среды завершились TLS handshake timeout для всех адресов, включая robots/sitemap. Это зафиксировано в [blog-production-audit.json](blog-production-audit.json). Веб-просмотр смог прочитать список и часть публикаций, но не предоставил все HTTP-статусы и robots/sitemap. Поэтому полное совпадение production-БД с локальным снимком, неизвестные URL вне доступного источника и production HTTP-статусы не объявляются проверенными. Таблица отражает весь доступный перечень (локальные aliases плюс ссылки действующего списка), а не результат доступа к production-БД. Перед deployment нужно повторить read-only аудит из среды с доступом к production.

## Скриншоты

- Десктоп: [список 1440](screenshots/blog/list-1440.png), [статья 1440](screenshots/blog/article-1440.png).
- Мобильный: [список 390](screenshots/blog/list-390.png), [статья 390](screenshots/blog/article-390.png).
- В той же папке сохранены список и статья на 320, 768 и 1024 px.

## Изменённые файлы

- `.github/workflows/ci.yml` — регрессионный тест блога в CI.
- `src/Repository/BlogCatalog.php` — чтение прежнего CMS, canonical aliases, безопасный полный HTML, предложение нового slug.
- `src/Controller/BlogController.php`, `src/Command/BlogSlugCommand.php`.
- `src/Controller/ContentController.php` — sitemap, динамический robots.txt и защита от обхода canonical через старые маршруты.
- `src/Http/PageResponder.php` — использует существующий единый параметр site_uri для canonical_root.
- `.env.local.example` — пояснение настройки DEFAULT_URI в production.
- `templates/base.html.twig` — fallback-ссылка «Блог».
- `templates/blog/{layout,index,article}.html.twig`, `templates/blog/sitemap.xml.twig`.
- `public/css/blog.css`, `templates/content/robots.txt.twig` (вместо статического `public/robots.txt`).
- `tests/blog_regression.php`, `tests/blog_browser.py`.
- `tools/blog-inspect.php`, `tools/blog-public-audit.py` — read-only аудит и воспроизведение сверки.
- `docs/blog-seo.md`, `docs/blog-checks.json`, `docs/blog-production-audit.json`, `docs/blog-url-map.csv`.
- `docs/screenshots/blog/{list,article}-{320,390,768,1024,1440}.png` — десять скриншотов.

## Воспроизведение

```powershell
docker compose exec -T site_php php tools/blog-inspect.php | Set-Content -Encoding utf8 var/blog-source.json
python -B tests/blog_browser.py
python -B tools/blog-public-audit.py
docker compose -f tests/compose.yaml exec -T --user www-data php php tests/blog_regression.php
docker compose -f tests/compose.yaml exec -T --user www-data -e DEFAULT_URI=https://preview.intercity.example/ php php tests/blog_regression.php
```

Первые две команды используют только публичное содержимое локальной CMS на 8082. Для браузерной сверки другого настроенного базового URL передать ожидаемый `DEFAULT_URI` в окружении запуска Python; `BLOG_SCREENSHOTS=0` сохраняет прежние скриншоты. Два последних прогона требуют уже заполненного изолированного site_qa; тест не создаёт/изменяет схему и откатывает свои записи. Альтернативный домен проверяется полными запросами Symfony в изолированном процессе с переопределённым DEFAULT_URI; внешние DNS, сертификат и deployment для него не нужны. Рабочая локальная конфигурация не изменяется.
