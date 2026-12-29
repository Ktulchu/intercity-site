# Intercity Site

Separate public website and passenger account for the existing Intercity CRM.

## Compatibility

- PHP >= 8.3, Symfony 7.4.* (same declared Symfony line as `Ktulchu/intercity` CRM).
- Shared MySQL schema, **no site-owned migrations or schema updates**.
- CRM dev DB: MySQL 8.0 (currently CRM uses `8.0.46`). Production reportedly uses MySQL **5.7.13**; verify compatibility and integration against that server before deployment, and set `MYSQL_SERVER_VERSION=5.7.13` in production. MySQL 5.7 is end-of-life; plan an upgrade separately.
- Local target: `C:\Сайты\intercity`. The CRM should remain in a different directory.

## Local setup (Windows PowerShell)

```powershell
cd 'C:\Сайты'
git clone https://github.com/Ktulchu/intercity-site.git intercity
cd 'C:\Сайты\intercity'
Copy-Item .env .env.local
# Edit .env.local with the actual CRM development DB credentials and port.
docker compose build
docker compose run --rm php composer install
docker compose up -d
# http://localhost:8081
```

The site Docker Compose **does not start its own MySQL**. Reuse the CRM development database via `host.docker.internal:<published CRM mysql port>`; alternatively attach both stacks to one shared Docker network and use its service alias. CRM's original compose file does not publish MySQL, so configure an explicit dev-only port before using the example DATABASE_URL. Set the correct value in `.env.local`, which Symfony reads inside the mounted container; Docker Compose must not override it. Do not copy production credentials to the site repository.

## Implemented

- Public landing page, separate responsive layout, and login using CRM `user` table (`username`, `password_hash`, `status`).
- Separate security firewall and account route; only legacy role `9` (customer) is accepted; CRM administrative and partner accounts are excluded. This remains a pilot identity model, not verified passenger ownership.
- Account page sends `Cache-Control: private, no-store`.
- PWA manifest, SVG icon, install prompt, service worker caching **only public static assets**, never personal account pages.

## Remaining before launch

1. Confirm how *passengers* authenticate: CRM's `user` table distinguishes legacy roles 9 (customer), 10 (partner), 20 (administrator). The login currently allows role 9 only, but this is **not proof** of passenger ownership: verify identity and customer/order links before exposing it publicly.
2. Inventory existing public frontend, endpoints and bookings from the deployed site; port **only** selected pages/forms, not CRM admin code.
3. Link trips to authenticated customer via an audited owner relation, validate IDOR prevention; add booking, trips, ticket and payment features only afterward.
4. Check production MySQL 5.7.13 compatibility, data schemas, session isolation, security boundaries and secure HTTPS deployment.
5. Generate 192x192 and 512x512 PNG icons and test PWA installability and mobile layout on Android/iOS. Currently SVG icon is a placeholder.
6. Run `composer validate`, PHP lint, Symfony container/router and functional/security tests in a working PHP environment.

### Important

This repository is a **starter**, not a production-ready migration. Do not deploy it publicly with the pilot legacy role-9 account access until customer identity and ownership rules are resolved. It does not write to the database, and no existing frontend or business logic has yet been copied.
