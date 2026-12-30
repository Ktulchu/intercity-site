# Реализованные маршруты

Фактические маршруты Symfony (`debug:router`) на 29.12.2026. Список CMS aliases ниже получен чтением локальной БД CRM. Закрытые маршруты требуют авторизации или подтверждения конкретного гостевого заказа.

С 30.12.2026 создание и подтверждение индивидуальных заявок разрешено только после входа. Для неавторизованных GET старых маршрутов оформления возвращается перенаправление на `/individual-transfer`, POST — 403. Общие AJAX-методы сохраняются. Исторический гостевой просмотр/печать остаётся с прежней проверкой доступа. [Отчёт](account-only-booking.md).

| Имя | Методы | URL |
|---|---|---|
| `account` | GET | `/account` |
| `account_user` | GET | `/user` |
| `account_orders` | GET | `/user/orders` |
| `account_closed` | GET | `/user/close` |
| `account_unpaid` | GET | `/user/booking` |
| `account_statement` | GET | `/user/payment` |
| `profile` | GET, POST | `/profile` |
| `profile_legacy` | GET, POST | `/user/profile` |
| `signup` | GET, POST | `/signup` |
| `signup_legacy` | GET, POST | `/user/signup` |
| `verification` | GET | `/user/verify-email` |
| `verification_resend` | GET, POST | `/user/resend-verification-email` |
| `verification_resend_legacy` | GET, POST | `/site/resend-verification-email` |
| `password_request` | GET, POST | `/user/password-reset` |
| `password_request_legacy` | GET, POST | `/request-password-reset` |
| `password_request_auth` | GET, POST | `/auth/password-reset` |
| `password_reset` | GET, POST | `/user/reset-password` |
| `password_reset_auth` | GET, POST | `/auth/reset-password` |
| `site_individual` | GET | `/individual-transfer` |
| `booking_new` | GET, POST | `/transfer/individual` |
| `booking_create_legacy` | GET, POST | `/transfer/create` |
| `guest_booking` | GET, POST | `/guest/create` |
| `guest_booking_legacy` | GET, POST | `/steps/create` |
| `booking_edit` | GET, POST | `/transfer/update` |
| `booking_step1` | GET, POST | `/steps/step1` |
| `booking_step2` | GET, POST | `/steps/step2` |
| `booking_step3` | GET, POST | `/steps/step3` |
| `guest_orders` | GET | `/guest` |
| `guest_orders_index` | GET | `/guest/index` |
| `guest_orders_legacy` | GET | `/steps/index` |
| `booking_cancel` | GET, POST | `/transfer/delete` |
| `guest_cancel` | GET, POST | `/guest/del` |
| `guest_cancel_legacy` | GET, POST | `/steps/del` |
| `guest_quote` | GET | `/guest/setprice` |
| `guest_quote_legacy` | GET | `/steps/setprice` |
| `partner_quote` | GET | `/transfer/price` |
| `guest_time` | GET | `/guest/setcartime` |
| `guest_time_legacy` | GET | `/steps/setcartime` |
| `individual_time_legacy` | GET | `/api/setcar` |
| `ticket_pdf` | GET | `/transfer/ticket` |
| `guest_ticket` | GET | `/guest/ticket` |
| `guest_ticket_legacy` | GET | `/steps/ticket` |
| `ticket_html` | GET | `/transfer/ticket-html` |
| `contact` | GET, POST | `/contact` |
| `contacts_legacy` | GET, POST | `/kontakty` |
| `contacts_yii` | GET, POST | `/site/contact` |
| `privacy` | GET | `/site/confidecial` |
| `privacy_legacy` | GET | `/site/personal-data` |
| `sitemap` | GET | `/sitemap` |
| `sitemap_xml` | GET | `/sitemap.xml` |
| `sitemap_typo` | GET | `/saitmap.xml` |
| `sitemap_legacy` | GET | `/site/xml` |
| `category_legacy` | GET | `/category/view` |
| `guest_print` | GET, POST | `/guest/print` |
| `guest_print_legacy` | GET, POST | `/steps/print` |
| `site_home` | GET | `/` |
| `site_home_legacy` | GET | `/home` |
| `site_login` | GET, POST | `/login` |
| `site_login_legacy` | GET, POST | `/user/login` |
| `site_login_auth` | GET | `/auth/login` |
| `site_logout` | POST | `/logout` |
| `content_page` | GET | `/{path}` |

## Публичные CMS aliases

- `/pamyatka-passazhiru`
- `/blog`
- `/pravila`
- `/user-soglashenie`
- `/blog/udobnyj-transfer-kostroma-–-domodedovo`
- `/blog/transfer-kostroma-–-sheremetevo:-prostoj-sposob-popast-v-aeroport`
- `/blog/komfort-i-udobstvo-transfera-kostroma---vnukovo`
- `/blog/transfer-kostroma-–-yaroslavskij-vokzal`
- `/blog/transfer-kostroma-–-leningradskij-vokzal`
- `/blog/kostroma-kurskij-vokzal`
- `/blog/zakazat-taksi-kostroma-–-moskva`
- `/ceny`
- `/contact`

`/raspisanie`, групповые и платёжные маршруты отсутствуют. Исторический групповой тип допустим только строкой общей истории авторизованного владельца.
