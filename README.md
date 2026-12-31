# InterCity — публичный сайт

Symfony 7.4 / PHP 8.3, самостоятельный публичный сайт и кабинет поверх существующей БД CRM. Перенесены выбранные публичные ресурсы старого сайта и его оформление. Административная часть, расписание, групповой трансфер и онлайн-оплата отсутствуют. Исторические групповые заявки видны только строками общей истории владельца, без действий.

Текущий результат и ограничения: [отчёт реализации](docs/implementation-status.md). Полный [список маршрутов](docs/implemented-routes.md), [аудит](docs/legacy-audit.md), [план](docs/migration-plan.md).

Гостевое оформление индивидуальных заявок отключено. Физическим лицам доступен [переход в MAX с QR-кодом](http://localhost:8082/individual-transfer); юридическим лицам и ИП — вход и регистрация. Старые GET оформления перенаправляются на этот экран, гостевые POST возвращают 403. [Изменения и регрессионные проверки](docs/account-only-booking.md).

## Локальный запуск

Рабочая директория: `C:/Сайты/intercity`. Старый сайт и CRM не копируются и не изменяются.

1. Создать `.env.local` из `.env.local.example`. Указать реквизиты **локальной** CRM, независимый случайный APP_SECRET, DEFAULT_URI и совместимый с CRM PASSENGER_DATA_KEY. Секреты не коммитить.
2. Запустить существующую локальную БД CRM. В варианте `compose.crm.yaml` сайт подключается к сети `intercity44crm_default`, серверу `intercity44_mysql`. Другую сеть можно задать переменной `CRM_NETWORK` в окружении Compose.
3. Выполнить:

```powershell
cd 'C:/Сайты/intercity'
./tools/start-local.ps1
```

Сайт: <http://localhost:8082>. Почта перехватывается Mailpit: <http://localhost:8026>. CRM может одновременно работать на своём порту 8080. Docker volume для vendor ускоряет PHP на Windows; runtime, сессии, журнал submit и очередь писем находятся в отдельном volume сайта. Порты и подсети настраиваются через SITE_PORT, MAILPIT_PORT, SITE_SUBNET.

`-Standalone` у скрипта отключает присоединение к сети CRM; в этом случае DATABASE_URL должен указывать на уже доступный сервер БД. Собственную MySQL обычный Compose сайта не создаёт. Не запускать migrations/schema:update/database:create для общей БД.

Опциональный `compose.crm-preview.yaml` нужен только для проверки параллельного запуска, когда отсутствует PHP-контейнер локальной CRM. Он использует существующий образ CRM, монтирует её исходники **только для чтения**, а runtime размещает в новом volume. Не включать этот профиль при уже работающем CRM PHP с сетевым именем `php`.

## Проверки

```powershell
docker compose -f compose.yaml -f compose.crm.yaml exec -T site_php composer validate --no-check-publish
docker compose -f compose.yaml -f compose.crm.yaml exec -T site_php php bin/console lint:container
docker compose -f compose.yaml -f compose.crm.yaml exec -T site_php php bin/console lint:twig templates
docker compose -f compose.yaml -f compose.crm.yaml exec -T site_php php tools/check-crm.php
python -B tools/audit_legacy.py --verify
```

Изолированный стенд запускает **точно MySQL 5.7.13**, собственную синтетическую БД `site_qa`, сайт на 8083 и Mailpit на 8027. Стенд не подключён к сети CRM. Сначала собрать образ и заполнить vendor скриптом запуска выше либо аналогичными командами CI.

```powershell
docker compose -f tests/compose.yaml up -d --wait
docker compose -f tests/compose.yaml exec -T php php tests/fixture.php
docker compose -f tests/compose.yaml exec -T php php tests/acceptance.php

docker compose -f tests/compose.yaml exec -T php php tests/booking_regression.php
docker compose -f tests/compose.yaml exec -T php php tests/mail_delivery.php
docker compose -f tests/compose.yaml exec -T php php tests/fixture.php
docker compose -f tests/compose.yaml exec -T --user www-data php php bin/console cache:clear --env=test
python -B tests/http_acceptance.py

node --test tests/booking_frontend.cjs
```

`fixture.php` пересоздаёт только тестовые таблицы, проверяя APP_ENV, имя/хост БД и точную версию MySQL. Его нельзя выполнять с реквизитами общей CRM. Пароли в fixtures относятся исключительно к синтетическим аккаунтам.

## Эксплуатация

- Для production установить `MYSQL_SERVER_VERSION=5.7.13`, независимые секреты, HTTPS и настоящий SMTP. Production DDL/права/доставка пока не проверены.
- Роли 9/10 допускаются только при status=10, служебный гостевой user 3 и администраторы исключены. Владение заявкой проверяется в SQL. Новые партнёры требуют ручной активации оператором CRM.
- Заявка записывается одной транзакцией со статусом 1. Цена, владелец, время, вместимость и допустимость изменения определяются сервером. После принятия/назначения/учтённого платежа изменение запрещено. Финансовые таблицы сайт только читает.
- После сбоя SMTP письмо сохраняется в `var/mail-retry` с правами 0600. Повтор: `php bin/console app:mail:retry` от пользователя www-data; в эксплуатации запускать раз в минуту. Просроченные коды/ссылки удаляются. Доставка at-least-once: сбой процесса после приёма SMTP может повторить письмо, но не заявку.
- Журнал `var/submissions` предотвращает повторный submit. При неизвестном результате транзакции запись остаётся pending, повтор блокируется до проверки оператором. Не удалять runtime volume между отправкой и разбором такого случая.
- PWA сохраняет только явный список статических файлов и общую offline-страницу. Личные HTML/PDF, ответы API, формы и POST не кэшируются. Для настоящего мобильного устройства нужен HTTPS; localhost разрешён для проверки в браузере.

После обновления исходников выполняйте `./tools/start-local.ps1`: скрипт восстанавливает права runtime, очищает и прогревает кеш от `www-data`, перечитывает конфигурацию Nginx. Не запускайте консольные проверки, создающие кеш, от root. Twig проверяет изменение файлов, а JavaScript формы имеет версию URL и `Cache-Control: no-cache`; Service Worker обновляет фиксированные ресурсы через сеть с кешем для offline. Открытая до обновления вкладка получает новый код при следующей навигации или перезагрузке.

Проверка формы личного кабинета, RCA и отдельные расхождения с CRM: [отчёт](docs/account-booking-validation.md).

Расчёт индивидуальной заявки использует общие правила Symfony CRM с отдельно согласованным выбором тарифа по отправлению: до 3 пассажиров — тип 2, от 4 — тип 4; последняя активная тарифная строка на расчётную дату отправления трансфера без фильтра категории клиента; `price1 = price2`, без комиссии компании и надбавки за услуги. Исторические заявки сохраняют записанные значения до явного редактирования. [Первоначальный отчёт о соответствии](docs/crm-booking-parity.md); [новое правило даты тарифа и влияние на CRM](docs/departure-tariff-crm-impact.md).

Сравнение с **реальными исходниками CRM** и её штатной формой запускается отдельным overlay. Нужны соседний checkout `../intercity44.crm` с установленным vendor и образ `intercity44crm-php:latest`. Другой путь задаётся переменной `CRM_DIRECTORY`. Исходники монтируются только для чтения; CRM получает отдельный runtime и только сеть QA, БД `site_qa`, порт 8084. Общая CRM на 8080 и её БД не используются.

```powershell
docker compose -f tests/compose.yaml -f tests/compose.crm.yaml up -d --wait
docker compose -f tests/compose.yaml exec -T php php tests/fixture.php
docker compose -f tests/compose.yaml exec -T --user www-data php php bin/console cache:clear --env=test
docker compose -f tests/compose.yaml -f tests/compose.crm.yaml exec -T --user www-data crm_php php bin/console cache:clear --env=prod --no-debug
docker compose -f tests/compose.yaml exec -T --user www-data php php tests/crm_comparison.php
python -B tests/crm_http.py
```

Сравнительный PHP-тест откачивает все записи своей транзакцией. HTTP-тест оставляет только синтетическую заявку в `site_qa`; следующий запуск fixture сбрасывает тестовые данные. Не запускайте fixture/сравнительные тесты одновременно с HTTP-прогоном. Перед повторным HTTP-прогоном очистите test-кеш, чтобы лимит отправок предыдущего прогона не влиял на результат. Для остановки добавленных сервисов: `docker compose -f tests/compose.yaml -f tests/compose.crm.yaml stop crm_nginx crm_php`.

После отдельного разрешения пользователя штатными формами CRM подготовлены локальные тестовые тарифы на ограниченный тестовый срок. Сквозная заявка создана сайтом и принята оператором CRM. Изменения и откат описаны в [журнале тестовых данных](docs/local-crm-test-data.md); production не затрагивался. Для ссылок оператору настроить CRM_BASE_URI. До принятия заявка открывается по ссылке из письма, после принятия появляется в основном списке CRM.

Merge и production deployment в этот этап не входят.

Аудит территориальных тарифов и Жуковского, проверенные источники БД, сравнительные суммы и изолированные регрессии: [отчёт](docs/transfer-geography-pricing-audit.md).

Автоматическое время Москва ↔ Волгореченск/Красное/Ярославль/Кострома, цепочка время → цена и проверки: [правила и результаты](docs/transfer-time-geography.md).
