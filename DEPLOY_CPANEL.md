# Bulbula.et V1 — Shared Hosting (cPanel + MySQL) Deployment Guide

This guide walks through deploying **Bulbula.et V1** to any standard shared hosting environment (`cPanel`, `DirectAdmin`, or `Plesk` running PHP 8.2+ and MySQL 8.0+ / MariaDB 10.6+) with **zero server restarts required**.

---

## 1. Directory Layout on Shared Hosting

Place the application root one level above your public web root (or point your addon domain's document root to `public_html/`):

```text
/home/cpanel_user/bulbula/
├── config/
│   ├── env.json                 # Hot-reloaded JSON configuration (no restart needed)
│   └── routes.php               # Declarative HTTP route table (33 routes)
├── database/
│   ├── schema_v1_mysql.sql      # Production MySQL 8.0+ / MariaDB 10.6+ schema (16 tables)
│   ├── seeds/seed_v1_pilot.sql  # Bole Bulbula V1 pilot seed data
│   └── init_sqlite.php          # Optional SQLite initializer for local/staging environments
├── public_html/                 # Web Server Document Root
│   ├── .htaccess                # Rewrite rules, security headers, cache-control
│   ├── index.php                # Single Front Controller
│   ├── robots.txt
│   └── assets/                  # CSS, JS, GSAP, Logo, and Photographic Card Assets
├── src/                         # PSR-4 Application Source (Core, Domain, Repositories, Services, Controllers, Views)
└── storage/                     # Writable by PHP (chmod 755/775, outside public_html)
    ├── cache/                   # File-based cache with atomic epoch invalidation
    ├── logs/                    # Application error & security logs
    ├── permissions_private/     # Private business permission artifacts (C-19)
    ├── rate_limits/             # IP & session rate-limiter buckets (C-32)
    └── sessions/                # Hardened PHP session storage
```

---

## 2. Install Mature Authentication & Mail Dependencies

Bulbula.et pins production dependencies in `composer.lock`:

- `phpmailer/phpmailer` — mature SMTP and transactional email transport.
- `google/apiclient` — official Google Identity ID-token verification.
- `robthree/twofactorauth` — standalone zero-dependency RFC 6238 TOTP verification for Staff Gate D-45.

PHP must include:

- `ext-sodium` for encrypted Staff TOTP secrets.
- `ext-fileinfo` for server-side image MIME detection.
- `ext-gd` for safe image decoding, resizing, metadata stripping, and JPEG re-encoding.

In cPanel, enable these under **Select PHP Version → Extensions** before deployment.

From cPanel Terminal (or locally before upload), run from the application root:

```bash
composer install --no-dev --prefer-dist --optimize-autoloader
composer audit --no-dev
```

The generated `vendor/` directory must exist on the server but is intentionally not committed. If the hosting account does not provide Composer, run the command locally with the same PHP version and upload the resulting `vendor/` directory.

The front controller loads `vendor/autoload.php` before Bulbula.et's internal PSR-4 loader. Do not enable Google login or production OTP email until `composer install` succeeds and `/staff/settings` reports successful SMTP delivery.

---

## 3. Database Setup (MySQL / MariaDB via phpMyAdmin)

1. In **cPanel -> MySQL Databases**, create a database (e.g., `cpaneluser_bulbula`) and a database user with `ALL PRIVILEGES`.
2. Open **phpMyAdmin**, select the new database, and import:
   - First: `database/schema_v1_mysql.sql`
   - Second: `database/seeds/seed_v1_pilot.sql` (pilot/staging only; do not import known staff credentials in production).
3. Run the framework-free migration runner from cPanel Terminal:

```bash
php database/migrate.php status
php database/migrate.php migrate
```

Migrations are ordered, checksummed, batch-tracked, locked against concurrent deployment, and idempotent. Never edit an applied migration; add a new timestamped file in `database/migrations/`.

### Database compatibility gate

CI validates both deterministic SQLite development behavior and the production SQL path against MariaDB 10.11 using native `pdo_mysql`. It imports `database/schema_v1_mysql.sql`, applies migrations twice for idempotency, and runs authenticated mutation workflows. Do not merge schema or repository SQL changes while either database job is failing.

### Browser security policy

All responses receive a nonce-based Content Security Policy, restrictive Permissions Policy, `nosniff`, strict referrer handling, and cross-origin isolation controls. Production additionally emits one-year HSTS and upgrades insecure subresources. Framing is denied except for same-origin and Telegram Web origins required by the Mini App. Do not add inline scripts without `SecurityHeaders::nonce()` or external hosts without a reviewed CSP update.

### Mandatory production preflight

Set `app.preview_features=false` (or `BULBULA_PREVIEW_FEATURES=0`). Production starts only with debug and preview disabled, strict Staff login, MySQL, a unique application secret, at least one active Administrator, no known pilot password (`password` or `BulbulaStaff2026!`), and encrypted TOTP enrollment for every active Staff account. Never import `database/seeds/seed_v1_pilot.sql` into production; if pilot data was imported, replace all Staff credentials and complete TOTP before serving web traffic.

### Staff authorization policy

Every `/staff` route must declare an explicit `guest`, `authenticated`, or `administrator` access policy in `config/routes.php`. The router fails during construction if a Staff route omits policy metadata, and checks authorization before constructing its controller. Never add a Staff route without selecting the least-privileged policy.

### Live configuration safety

Administrator-managed settings are stored in ignored `config/env.local.json`; server environment variables remain authoritative. Updates are field-allowlisted, format-validated, lock-serialized, written through a `0600` temporary file, synchronized, and atomically activated. Secret values are never returned to the settings view or audit log. Keep `config/` outside direct web access and ensure PHP can write only the local overlay and `storage/config-update.lock`.

### Session security

Production forces `Secure`, `HttpOnly`, and appropriate `SameSite` session cookies independently of proxy headers. Default server-side limits are a 30-minute idle / 8-hour absolute Staff session and a 7-day idle / 14-day absolute Customer session. Override only through `BULBULA_STAFF_SESSION_IDLE`, `BULBULA_STAFF_SESSION_ABSOLUTE`, `BULBULA_CUSTOMER_SESSION_IDLE`, and `BULBULA_CUSTOMER_SESSION_ABSOLUTE` environment values.

### Production logs

Structured JSON logs rotate daily under `storage/logs/` and retain fourteen files. Ensure PHP can write this directory while it remains inaccessible from the web root. Every HTTP response includes an `X-Request-ID`; use that value to correlate a user-visible failure with its log record. Never expose or download logs publicly.

---

## 3. Configure `config/env.json` (Hot-Reloaded on Every Request)

Never place production credentials in tracked `config/env.json`. Copy `config/env.local.example.json` to the ignored `config/env.local.json`, set file permissions to `0600`, and enter deployment-specific values there. On hosts that support environment variables, use the documented `BULBULA_*` variables instead; they take precedence over both JSON layers.

```bash
cp config/env.local.example.json config/env.local.json
chmod 600 config/env.local.json
```

Example local overlay:

```json
{
  "app": {
    "name": "Bulbula.et",
    "env": "production",
    "debug": false,
    "url": "https://bulbula.et",
    "timezone": "Africa/Addis_Ababa"
  },
  "database": {
    "driver": "mysql",
    "host": "127.0.0.1",
    "port": 3306,
    "database": "cpaneluser_bulbula",
    "username": "cpaneluser_dbuser",
    "password": "YOUR_STRONG_DB_PASSWORD",
    "charset": "utf8mb4"
  },
  "cache": {
    "enabled": true,
    "default_ttl": 300
  }
}
```

> **Zero-Restart Guarantee:** `Bulbula\Core\Config` reloads the tracked defaults, ignored local overlay, and server environment on each request. The Staff Settings page updates the local overlay using a locked temporary file plus atomic rename.

Supported production environment variables include `BULBULA_APP_ENV`, `BULBULA_APP_DEBUG`, `BULBULA_APP_URL`, `BULBULA_APP_SECRET`, `BULBULA_DB_*`, `BULBULA_STAFF_LOGIN_REQUIRED`, `BULBULA_GOOGLE_CLIENT_*`, `BULBULA_TELEGRAM_BOT_*`, `BULBULA_MAIL_*`, `BULBULA_MEDIA_STORAGE_DIR` and `BULBULA_MEDIA_URL_TTL`. See `src/Core/Config.php` for the exact mapping.

---

## 4b. Media Storage (uploaded photos)

User-uploaded images are **not** served from the web root. The application writes them to `storage/media/<folder>/<id>/<random>.jpg` (override with `BULBULA_MEDIA_STORAGE_DIR`, e.g. an absolute path outside the app) and streams them through `/media/<folder>/<id>/<name>.jpg`, which enforces visibility rules and signed, expiring URLs. See **`docs/MEDIA_ARCHITECTURE.md`** for the full design, the threat model and the rollback procedure.

**Deploy order matters once, on first rollout of this change:**

1. Upload the new files and do the usual `git pull`.
2. Run `php tools/media_migrate.php` (dry run), then `php tools/media_migrate.php --apply` — this moves the existing `public_html/media/**` photos into `storage/media/**` and rewrites `media_assets.file_path` / `categories.image_path` to object keys. It is idempotent; re-run until it reports zero moves.
3. Confirm `php tools/healthcheck.php` passes.
4. Open a listing-edit page: photos must render. `public_html/media/` can then be emptied manually (keep the directory and its deny-all `.htaccess`).

---

## 5. Zero-Restart Cache & OPcache Refresh

- **Automatic Static Asset Cache-Busting:** `View::asset('css/components.css')` appends `?v=<filemtime>` automatically, so browsers and Telegram Mini App WebViews immediately fetch updated CSS/JS/images after any file edit.
- **One-Click Staff Console Cache Flush:** Visit `/staff` and click **"Flush Cache & OPcache"** (`POST /staff/system/flush-cache`) to atomically increment the cache epoch in `storage/cache/_manifest.json`, remove stale `.cache.json` files, and invalidate PHP OPcache scripts without restarting Apache or PHP-FPM.
