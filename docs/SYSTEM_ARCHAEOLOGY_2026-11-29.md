# Bulbula.et V1 — System Archaeology & Complete Codebase Understanding Report

**Report date:** 2026-11-29
**Repository:** `Bulbula-et/Bulbulaa`
**Branch / commit analysed:** `arena/93e36eaf-bulbulaa` @ `0e7690c` ("Keep Staff MFA enrollment from causing public 503 outages")
**Scope:** the entire tracked repository (328 files; ~17,900 lines of PHP/JS/CSS/SQL source, excluding `vendor/` and `node_modules/` which are not present)
**Phase:** *Understanding only.* No production code, schema, route, configuration, test, or UI file was modified. The only artifact added is this report.

---

## How to read this document

Every non-trivial statement carries one of:

| Label | Meaning |
|---|---|
| **FACT** | Directly verified from source in this repository. |
| **INFERENCE** | Strongly supported by multiple source references, but not proven end-to-end (e.g. needs a live MySQL/browser run). |
| **UNKNOWN** | Insufficient evidence in the repository. |
| **POTENTIAL CONCERN — REQUIRES VERIFICATION** | A plausible defect/risk observed in code, not demonstrably exploitable/broken from source alone. |
| **DOCUMENTATION / IMPLEMENTATION MISMATCH** | Narrative documentation asserts something the code does not do (or vice versa). |

Evidence is cited as `path` + symbol (`Class::method`), with line numbers where verified.

---

# A. Executive System Summary

**Bulbula.et is a server-rendered, framework-free PHP 8.2+ local-business discovery platform for Bole Bulbula, Addis Ababa**, delivered as three surfaces from one codebase:

1. **Public discovery surface** (anonymous-browsable): homepage, free-text search + alias-aware autocomplete, 2-level category catalogue, area catalogue, category-by-area pages, "nearby" distance discovery, business/branch profiles, review display, public problem/correction reports, policy pages, dynamic sitemap and robots.txt.
2. **Customer account surface**: Google Identity sign-in, email one-time-code sign-in, **plus password registration/login/recovery** (see §U — an acknowledged scope deviation), profile, saved businesses, branch reviews (1–5 rating, pre-publication moderation, 30-day edit window, withdraw, appeal), device/session management, email change, data export, self-service account deletion with a 30-day restore window, Telegram Mini App identity linking.
3. **Internal Staff Operations Console** (`/staff`, web-only): password + RFC 6238 TOTP, role-based access (OPERATOR / ADMINISTRATOR), permissioned listing onboarding, QC verification & publication gate, listing lifecycle, media management, taxonomy/area reference data, review moderation & appeals, public report triage, staff-managed sponsorship campaigns, first-party analytics, append-only audit log, privacy requests, staff/RBAC administration, versioned transactional email templates, and zero-restart configuration/cache control.

**Core product invariant (verified in code):** *no branch listing becomes publicly visible without a linked `GRANTED` business permission AND a `PASSED` quality-control review* — enforced by `Bulbula\Domain\Policies\PublicationGate::evaluate()` and applied in `ListingOpsService::performQcAndPublish()`. Public queries additionally hard-filter `branches.publication_status = 'PUBLISHED'`.

**Arithmetic of the system:** 116 routes (44 GET / 72 POST) → 30 controllers → 31 services (12 of which are "policy/orchestration", rest adapters/mailers) → 19 repositories → 25 baseline tables + 6 migration-created tables on MySQL 8/MariaDB 10.6+ *or* SQLite 3 (dual driver, same PDO code path). Templates are plain PHP views (47 files). There is no framework, no ORM, no queue, no websocket, no client-side SPA state.

---

# B. Technology Stack (verified)

| Layer | Technology | Evidence |
|---|---|---|
| Language | PHP `^8.2` (`declare(strict_types=1)` everywhere) | `composer.json:require.php`, all `src/**` files |
| Runtime target | Shared hosting / cPanel (Apache/LiteSpeed), also PHP built-in server | `DEPLOY_CPANEL.md`, `public_html/.htaccess`, `public_html/router.php` |
| Framework | **None.** Hand-written PSR-4-ish autoloader, Router, Request/Response, View | `src/Core/Autoloader.php`, `Router.php` |
| Autoload | Composer for vendor libs + custom `Bulbula\` → `src/` loader | `public_html/index.php:14-33` |
| Database | Dual-driver PDO: **MySQL 8 / MariaDB 10.6+** (production) and **SQLite 3** (dev/CI) | `src/Core/Database.php`, `database/schema_v1_mysql.sql`, `database/init_sqlite.php` |
| ORM | None. Hand-written repositories, prepared statements, `PDO::ATTR_EMULATE_PREPARES => false` | `Database.php:33-47`, all `src/Repositories/*` |
| Migrations | Custom PHP migration files + checksum/batch runner + flock deployment lock | `src/Database/MigrationRunner.php`, `database/migrations/*` |
| Templating | Plain PHP templates, output escaping via `View::e()` (htmlspecialchars ENT_QUOTES) | `src/Core/View.php::e`, `src/Views/**` |
| Front-end | Server-rendered HTML5, CSS custom properties, vanilla ES modules, self-hosted GSAP, self-hosted Chart.js, self-hosted Font Awesome | `public_html/assets/**`, `package.json` |
| JS build | `esbuild` (only 2 bundles: password-strength/zxcvbn, GrapesJS email editor) | `package.json:scripts`, `assets-src/*.js` |
| Mail | **PHPMailer 6** behind `Core\Mailer` and a `Contracts\MailTransport` adapter | `src/Core/Mailer.php`, `src/Infrastructure/PhpMailerTransport.php` |
| Google Identity | **google/apiclient 2.18** ID-token verification | `src/Services/GoogleIdentityService.php` |
| TOTP | **robthree/twofactorauth 3.0**; secrets sealed with libsodium `secretbox` | `src/Services/StaffTwoFactorService.php` |
| Telegram | **tg/tgwebvalid 4.2** for `initData` HMAC verification, wrapped by a hardened adapter | `src/Services/TelegramInitDataVerifier.php` |
| HTML sanitisation | **ezyang/htmlpurifier** (email-template HTML) | `src/Services/EmailTemplateService.php::cleanHtml` |
| Logging | **Monolog 3** JSON rotating file handler (14 days, 0640), request-ID correlation, key redaction | `src/Core/Logger.php` |
| Cache | Custom atomic file cache with tag "epochs" + global epoch; OPcache/stat-cache invalidator | `src/Core/Cache.php`, `src/Core/LiveReload.php` |
| Sessions | Native PHP sessions, own `storage/sessions` dir, 0600/0700, two cookie realms | `src/Core/Session.php` |
| Rate limiting | Custom atomic `flock`-based fixed-window limiter | `src/Core/RateLimiter.php` |
| Security headers | Central CSP with per-request nonce, HSTS (prod), COOP/CORP, Permissions-Policy | `src/Core/SecurityHeaders.php` |
| Testing | PHPUnit 11 (21 unit/security test files), PHPStan level 2 (`src`, excluding views), `php -l` lint, shell E2E scripts, JS smoke test | `phpunit.xml`, `phpstan.neon`, `tests/**`, `.github/workflows/ci.yml` |
| CI | GitHub Actions: PHP matrix 8.2/8.3/8.4 + MariaDB 10.11 parity job | `.github/workflows/ci.yml` |
| Timezone | `Africa/Addis_Ababa` | `config/env.json:app.timezone`, `index.php:52` |

**Declared but unused by application code:** `monolog` (used via `Logger`), `ezyang/htmlpurifier` (only email templates), `tg/tgwebvalid` (Telegram), all verified as used. No dependency is present-but-unused. (FACT)

---

# C. Repository Architecture

```
/                      README, ENGINEERING_RULES, AUDIT_2026-10-14, DEPLOY_CPANEL
/.github/workflows     ci.yml (single pipeline, 2 jobs)
/assets-src            esbuild entrypoints (password strength, email editor)
/config                env.json (tracked defaults), env.local.example.json, routes.php
/database              schema_v1_mysql.sql, init_sqlite.php, migrate.php,
                       generate_robots.php, purge_due_customer_deletions.php,
                       migrations/*.php (9), seeds/seed_v1_pilot.sql
/docs                  audit/research/acceptance/runbook documents + third-party licences
/public_html           index.php (front controller), router.php (dev server),
                       .htaccess, assets/**, media/** (+ its own .htaccess)
/src
  /Core                17 files — infrastructure (no framework)
  /Contracts           1 file  — MailTransport interface
  /Infrastructure      1 file  — PhpMailerTransport
  /Database            2 files — Migration interface + MigrationRunner
  /Domain              /Enums (4), /Policies (5), /ValueObjects (2)
  /Repositories        19 files (SQL only)
  /Services            31 files (orchestration, security, mail, media, policy use)
  /Controllers         /Public (8), /Customer (5), /Staff (17)
  /Views               layouts (2), components (7), public (8), customer (10), staff (18)
/storage               bulbula_v1.sqlite (committed seed DB), cache/, logs/, sessions/,
                       rate_limits/, permissions_private/, media_quarantine (runtime)
/tests                 Unit (21), E2E shell/PHP scripts, phpstan bootstrap
```

**Architectural rule that is actually enforced in code:** `config/routes.php` is a flat registry; `Router::__construct()` throws `InvalidArgumentException` if any `/staff*` route lacks an `access` policy (`Router.php:16-24`). This is a real, enforced invariant rather than a convention.

**Layering as implemented:** `Controller → Service → Repository → Core\Database → PDO`. Exceptions to the layering, verified:
- Controllers occasionally query the database directly (`SaveController::toggle` → `Database::pdo()->prepare(...)`; `CampaignController::create` → raw INSERT; `DashboardController::toggleGate` → repository, fine).
- `Router` itself instantiates `StaffAccessPolicy` (a Service) — a deliberate cross-layer coupling for a mandatory security check.
- Views call `View::`, `Csrf::`, `SecurityHeaders::nonce()`, `Config::`, `Session::` directly (presentation-layer utilities), which is consistent.

---

# D. Application Architecture & Request Lifecycle

## D.1 Bootstrap (FACT — `public_html/index.php`)

1. `BULBULA_START_TIME`, `BULBULA_ROOT`, `BULBULA_PUBLIC` constants.
2. Optional `vendor/autoload.php`, then always `src/Core/Autoloader.php` → `Autoloader::register(src)`.
3. `Config::load(config/env.json)`.
4. `SecurityHeaders::apply()` (generates CSP nonce).
5. `Logger::initialize(X-Request-ID or random)` → `ErrorHandler::register()` → emits `X-Request-ID`.
6. **Production preflight:** `Config::productionProblems()`; if empty, `ProductionGuard::problems()` (DB query). Any problem ⇒ HTTP 503 + plain-text message + `exit` (lines 41–50).
7. `date_default_timezone_set(app.timezone)`.
8. `LiveReload::autoRefreshModifiedScripts()` when `cache.auto_opcache_check` (at most every 2s).
9. **Emergency flush hook:** if `app.cache_refresh_token` is non-empty and `?__flush=<token>` matches via `hash_equals`, flush file cache + OPcache, return JSON, exit.
10. `Request::capture()`; `Session::startForPath($request->path())` — *one* session realm per request (staff cookie `bulbula_staff_sid` path `/staff`; customer cookie `bulbula_cust_sid` path `/`).
11. `new Router(require config/routes.php)` → `dispatch(Request)` → `Response::send()` (which drops the PDO connection before output).

## D.2 Routing (FACT — `src/Core/Router.php`)

- Exact route patterns only; `{param}` is compiled to `(?P<param>[^/]+)` with `rawurldecode`.
- Method must match exactly (no HEAD→GET fallback, no OPTIONS handling).
- Staff routes: `StaffAccessPolicy::authorize(policy, request)` executes **before** the controller is constructed. Policies: `guest`, `authenticated`, `administrator`. Anonymous ⇒ `302 /staff/login?return_to=…`; wrong role ⇒ `403` standalone page.
- Unknown controller/action ⇒ `500` HTML (not 404). Unknown route ⇒ `404` via `View::renderStandaloneError`.

## D.3 Response contract (FACT — `src/Core/Response.php`)

`html()` sets `Cache-Control: no-store, no-cache, must-revalidate, max-age=0`; `json()` no-store; `download()` no-store + nosniff; `redirect()` no-store + `Location`. `send()` disconnects PDO, sets status/headers if not sent, echoes body.

## D.4 Control-flow map (verified, one page request)

```
Browser → .htaccess/router.php → index.php
  → Config/SecurityHeaders/Logger/ErrorHandler
  → Production preflight (may 503)
  → Session realm
  → Router.dispatch → StaffAccessPolicy (staff only)
  → Controller::action(Request)
      → CustomerAuthService.currentCustomer()   (session + account_sessions + optional Telegram link check)
      → Service (Discovery/Listing/Moderation/Campaign/…)
          → Repository(s) → Cache::remember(...) → Database::fetchAll/fetchOne/execute
          → Domain policies (PublicationGate, QcReviewPolicy, ReviewPolicy, SponsorshipPolicy, OpeningHours, Coordinates)
          → Analytics writes / AuditService append / Mailer
      → View::render(template, data, layout)  [components → layout]
  → Response::html/json/redirect/download → send()
```

**Note on rendering order (FACT):** `View::render()` executes the *template first* (buffered), then the layout in which `$content` is echoed — so layout-level `Session::flash()` reads occur after the page produced them, which is why flashes set during the *previous* request render correctly here.

---

# E. Module-by-Module Explanation

### E.1 `src/Core` — Infrastructure (17 files, 1,623 lines)

| Class | Responsibility (verified behaviour) |
|---|---|
| `Autoloader` | `Bulbula\` → `src/`, `require_once` on demand. |
| `Config` | Layered config: tracked `env.json` → `env.local.json` overlay → environment variables (highest). `ENV_MAP` of 30 `BULBULA_*` variables with typed casting. `productionProblems()` is the static preflight policy (secret strength, staff login required, D-45 gate, no debug, no preview, MySQL driver). |
| `Router` | See D.2. |
| `Request` | Immutable wrapper over `$_GET/$_POST/$_FILES/$_SERVER`; `path()` normalisation; `isTelegramMiniApp()` from `?surface=tg`, `tgWebAppPlatform`, or `X-Telegram-Mini-App: 1` (explicitly **not** an identity signal); `clientIpHash()` = HMAC-SHA256 of `REMOTE_ADDR` keyed by `app.secret_key`. |
| `Response` | See D.3. |
| `Session` | Session dir `storage/sessions` (0700), `use_strict_mode`, `use_only_cookies`, `use_trans_sid=0`, HttpOnly, SameSite Strict (staff) / Lax (customer), Secure if prod or HTTPS; absolute+idle expiry enforcement with silent renewal; 15-minute ID regeneration; `flash()`; `reset()`/`invalidate()`. |
| `Csrf` | 32-byte token in session, `hash_equals` verification, `field()` helper, `rotate()` on trust changes. |
| `Database` | Lazy singleton PDO (non-persistent, exceptions, assoc, no emulated prepares); SQLite path auto-initialises from `database/init_sqlite.php` if the file is missing; **MySQL connection failure falls back to SQLite when env ≠ production**; helpers `fetchAll/fetchOne/execute/insert/transaction/disconnect`. |
| `View` | `e()` escaping, `asset()` content-hash `?v=<sha256[0:12]>`, deterministic image fallbacks (category/area/branch maps), `render()` template+layout, `component()`, `renderStandaloneError()`. |
| `Cache` | `_manifest.json` with `global_epoch` + per-tag counters; entries store `expires_at`, `global_epoch`, `tag_epochs`; atomic `tmp`+`rename` writes; `remember()`, `get()`, `put()`, `invalidateTags()`, `flushAll()`; key→filename uses sanitised prefix + sha256. |
| `RateLimiter` | Atomic fixed-window: exclusive `flock`, timestamp array, 0600 files, **fail-closed** on any I/O error. Bucket filename is HMAC of key with app secret. |
| `Logger` | Monolog JSON rotating handler; request-id validation `[A-Za-z0-9_-]{8,64}`; recursive redaction of keys matching `password|secret|token|otp|totp|code|session`; exception messages stored as SHA-256, first 30 trace frames. |
| `ErrorHandler` | `set_exception_handler`/`set_error_handler`/shutdown fatal catcher → log + generic 500 page exposing only request ID. |
| `SecurityHeaders` | CSP (`default-src 'self'`, nonce'd `script-src` + accounts.google.com + telegram.org, `style-src 'self' 'unsafe-inline'`, `frame-ancestors 'self' + telegram.org`, `img-src data: https:`), Permissions-Policy, Referrer-Policy, nosniff, COOP `same-origin-allow-popups`, CORP `same-site`, `Origin-Agent-Cluster`, HSTS + `upgrade-insecure-requests` in production. |
| `ProductionGuard` | Production-only DB check: at least one active administrator; rejects active staff whose hash verifies against `password` or `BulbulaStaff2026!`. |
| `LiveReload` | Scans `config/`, `src/`, `public_html/` PHP mtimes and calls `opcache_invalidate`; `forceFlushAll()` also `opcache_reset()` + full walk. |
| `Mailer` | PHPMailer adapter: `smtp` (`ssl`/`tls`/none, timeout 12s) or PHP `mail()`; validates recipient and sender; returns `['ok'=>bool, 'error'|'transport']`; **never throws**. |

### E.2 `src/Domain` — Rules (11 files, 682 lines)

- **Enums:** `ListingStatus` (DRAFT, PENDING_QC, PUBLISHED, TEMPORARILY_CLOSED, PERMANENTLY_CLOSED, UNPUBLISHED; `isPubliclyVisible()` = PUBLISHED|TEMPORARILY_CLOSED), `ReviewStatus` (PENDING_MODERATION, PUBLISHED, REJECTED, WITHDRAWN_BY_AUTHOR, REMOVED_BY_STAFF; `occupiesActiveCustomerSlot()`), `CampaignStatus` (6 states + 3 approved formats), `StaffRole` (OPERATOR, ADMINISTRATOR + capability predicates).
- **Policies:** `PublicationGate` (business name/category/branch name/area+sub-city/address, GRANTED permission, latest QC = PASSED), `QcReviewPolicy` (3 mandatory checklist flags for PASS, ≥10-char notes for non-PASS, independent reviewer unless no other active staff, self-review justification), `ReviewPolicy` (rating validation 1–5 + ≤2000 chars, 30-day edit window, unweighted mean), `ListingLifecyclePolicy` (explicit transition adjacency table + 10–500 char reason), `SponsorshipPolicy` (admin role, D-39 gate, approved format, target category for 2 formats, target branch PUBLISHED, end > start).
- **Value objects:** `Coordinates` (range checks, bounding box, Haversine metres, formatted distance, Google Maps directions URL), `OpeningHours` (KNOWN/UNKNOWN/BY_APPOINTMENT; Addis local-time open/closed evaluation; 7-day table; never guesses when unknown).

### E.3 `src/Repositories` — SQL (19 files, 2,395 lines)

Responsibilities and notable SQL:
- `BranchRepository` — the discovery workhorse. `BASE_PUBLIC_SELECT` joins branches↔businesses↔categories↔areas. `listPublishedForHome`, `searchOrganic` (query across business name EN/AM, branch name, summary, category EN/AM, area EN/AM, landmark, category aliases, area aliases; category matches include children and secondary categories), `autocompleteSuggestions` (2 categories + 2 areas + 5 branches), `findNearby` (bounding box in SQL + Haversine in PHP), `findPublicBranchProfile` (profile + secondary categories + sibling branches + permitted media), `preparerStaffId`, `listAllForStaffConsole`, `updateStatusAndVerification`.
- `CustomerRepository` — lookup/create (`findOrCreateByEmail` also back-fills Google sub + email verification), password update, OTP issue/verify bookkeeping, saved-business toggle/list, privacy request creation, deletion grace/erase.
- `ReviewRepository` — published listing (cached), active-review lookup, moderation queue, create/edit/withdraw/moderate, `recalculateBranchRatingSummary` (denormalised `branches.published_rating_avg`, `published_review_count`).
- `PermissionRepository` — active GRANTED permission, QC review recording, latest QC.
- `GateRepository` — `system_gates` read-through (cached, fails to config default on DB error), `setGateState`.
- `SponsorshipRepository` — active placements (cached), staff listing with aggregated metrics, terminate, create draft (unused), approve/activate, `incrementMetric` (impression/click upsert-by-application).
- `AnalyticsRepository` — search query log, branch daily action counters, operational summary (totals, zero-result queries, top branches, 7-day activity, surface split).
- `AuditLogRepository` — append-only; `scrubSensitiveKeys` replaces forbidden keys with `[REDACTED_BY_C29_POLICY]`; no update/delete methods exist. **FACT.**
- `AccountSessionRepository` — device-session tokens (hashed), revocation by id/others/all/hash, expiry sweep.
- `GoogleAuthBridgeRepository`, `CustomerTelegramLinkRepository` — single-use handoff & HMAC'd Telegram identity links.
- `MediaRepository`, `TaxonomyRepository`, `AreaRepository`, `BusinessRepository`, `ReportRepository`, `PrivacyRequestRepository`, `ReviewAppealRepository`, `StaffRepository`.

### E.4 `src/Services` — Orchestration & Security (31 files, 2,955 lines)

Grouped by concern (all verified):

**Customer identity/auth:** `CustomerAuthService` (session resolution incl. Telegram-link revocation, password sign-in, OTP issue/verify with HMAC-SHA256, password reset, Google sign-in, Telegram sign-in, restore/permanent delete, logout), `CustomerRegistrationService` (email-proven registration: pending state in session, 10-min code, 5 attempts, rate limits, transaction + unique-violation handling), `CustomerPasswordPolicy` (Argon2id 19456/2/1, 8–128 chars, trivial-password blacklist), `GoogleIdentityService` (official client + iss/aud/exp/email_verified/sub checks), `GoogleBrowserHandoffService` (session-bound 5-minute browser handoff with flow secret), `TelegramInitDataVerifier` (rejects duplicate/ambiguous field names, requires `hash/auth_date/user`, ≤300s age, wraps `tgwebvalid`), `AccountSessionService` (per-device token lifecycle, device labels), `CustomerLifecycleMailer`, `CustomerSecurityMailer`, `CustomerDataExportService`.

**Staff identity/authz:** `StaffAuthService` (rate-limited password auth; TOTP required by gate; enrollment on first login; pending-challenge 300s; audited login; password change policy 12–128 + 3 classes; authenticator replacement flow; logout; dev-only preview switching), `StaffTwoFactorService` (robthree adapter, 6 digits/30s/±1 window, sodium secretbox keyed from app secret), `StaffAccessPolicy` (fail-closed route policy).

**Listing lifecycle:** `ListingOnboardingService` (validation, MySQL named lock + transaction, deterministic duplicate fingerprint over normalised name+area+address, creates business + GRANTED permission + primary branch in PENDING_QC, audit + cache invalidation), `ListingOpsService` (QC + publication gate transaction), `ListingLifecycleService` (state transitions with optimistic `WHERE publication_status = :from`, derived business status; `updateVerifiedDetails` returns live listings to PENDING_QC, and business-level changes cascade all published branches back to QC), `MediaLifecycleService` (quarantine-then-commit file replacement/removal, permission withdrawal cascade), `MediaUploadService` (byte MIME via finfo, GD decode/re-encode to JPEG stripping metadata, ≥320×240, ≤30 MP, ≤8 MiB, ≤1600×1200, random filename, atomic rename).

**Content/moderation/commercial:** `ModerationService`, `ReviewAppealService` (180-day appeal window, immutable snapshot rows, admin-only decision, independent-admin rule with documented fallback, uniqueness re-check on overturn, rating recalc, notification), `ReviewNotificationService` (best-effort, never rolls back), `CampaignService`, `StaffCampaignMailer`, `CustomerReviewMailer`, `ReferenceDataService` (taxonomy/area CRUD with hierarchy, alias, deactivation guards, transactions, before/after audit).

**Discovery:** `DiscoveryService` — home/search/category/nearby/branch payloads; sponsored slots fetched **separately** from organic; increments impressions; logs search queries; enriches with open-now, weekly hours, directions URL, services list, canonical URL, `is_saved`.

**Operations:** `AnalyticsService`, `AuditService`, `ConfigurationService` (whitelisted sections, strict validation, flock + atomic write of `config/env.local.json`, reload + cache flush, masked secret snapshots), `EmailTemplateService` + `EmailTemplateCatalog` (versioned revisions, HTMLPurifier, placeholder whitelist, origin-locked links/images, atomic publish/rollback, DB-less fallback).

### E.5 `src/Controllers` — 30 files, 3,140 lines
Detailed per-route behaviour is in §I. Pattern across all state-changing actions: **CSRF verify → authorisation (staff: route policy + explicit admin check where business rules demand it) → validate → service → `Session::flash` → redirect (POST/redirect/GET)**. Public analytics beacon is the single deliberate exception (see §S-3).

### E.6 `src/Views` — 47 files, 3,631 lines
`layouts/public.php` (CSP-friendly asset loading, Telegram bridge script, flash rendering, bottom nav, conditional password-strength + account-settings JS) and `layouts/staff.php` (role-filtered navigation, `noindex`, 2FA-labelled identity chip, admin-only cache-flush form, conditional Chart.js). Components: header (GET search form), footer, bottom-nav, branch-card, sponsored-slot, trust-badge, customer-google-signin (nonce'd GIS script). 18 staff templates, 10 customer templates, 8 public templates. All state-changing forms verified to include `_csrf` (only the two GET forms and the JS beacon omit it).

### E.7 `public_html/assets/js`
`core/surface-adapter.js` (Telegram capability detection, haptics, canonical sharing, `data-branch-action` `sendBeacon` analytics, `bulbula:surface-ready` event), `core/motion.js`, `core/confirm-actions.js`, `modules/telegram-customer-auth.js` (posts raw `initData` only to same-origin `/auth/telegram/session`; handles link/unlink/pause/resume/switch UX), `modules/autocomplete.js`, `modules/nearby.js` (geolocation enhancement), `modules/save-toggle.js`, `modules/password-forms.js`, `modules/account-settings.js`, `modules/modal-drawer.js`, `modules/branch-switcher.js`, `staff-shell.js`, `staff-charts.js`, vendor `gsap.min.js`, `password-strength.js`, `email-editor.js`, `chart.umd.min.js`.

---

# F. File-Level Map (important files, one line each)

| File | Responsibility |
|---|---|
| `public_html/index.php` | Front controller: autoload, config, headers, logging, preflight, cache-flush hook, session, dispatch. |
| `public_html/router.php` | Dev-server static passthrough + front controller. |
| `public_html/.htaccess` | Rewrite-all, dotfile denial, static caching headers, robots TTL. |
| `config/routes.php` | 116-route registry with staff access policies. |
| `config/env.json` | Tracked defaults (dev secret, SQLite, gates D-39=false, D-40/D-45=true). |
| `src/Core/*` | Infrastructure (see E.1). |
| `src/Services/CustomerAuthService.php` | All customer credential/session/identity flows (440 lines). |
| `src/Services/StaffAuthService.php` | Staff password+TOTP, RBAC role, password policy, logout. |
| `src/Services/DiscoveryService.php` | Public payload assembly, sponsorship separation, analytics. |
| `src/Repositories/BranchRepository.php` | All public listing SQL + cache keys. |
| `src/Domain/Policies/PublicationGate.php` | The hard publication invariant. |
| `src/Services/ListingOpsService.php` | QC record + gate → publish/return, transactional. |
| `src/Services/ListingLifecycleService.php` | Lifecycle transitions; correction → re-QC cascade. |
| `src/Services/MediaUploadService.php` / `MediaLifecycleService.php` | Secure image pipeline; quarantine-based media changes. |
| `src/Services/ModerationService.php` / `ReviewAppealService.php` | Review decisions; appeal machine. |
| `src/Services/CampaignService.php` / `SponsorshipRepository.php` | Sponsorship approval/termination + metrics. |
| `src/Services/ConfigurationService.php` | Whitelisted, validated, atomic, live config writes. |
| `src/Services/EmailTemplateService.php` | Versioned, sanitised email design storage/publish/render. |
| `src/Core/Cache.php`, `LiveReload.php` | Zero-restart invalidation strategy. |
| `database/schema_v1_mysql.sql` | Production schema (25 tables, FKs, CHECKs, FULLTEXT, generated columns). |
| `database/init_sqlite.php` | Destructive SQLite rebuild + pilot fixture (406 lines). |
| `database/migrations/2026*.php` | 9 additive migrations (see H.3). |
| `database/seeds/seed_v1_pilot.sql` | Bole Bulbula pilot data (gates, staff, taxonomy, branches, permissions, QC, reviews). |
| `database/purge_due_customer_deletions.php` | CLI job for 30-day deletion completion. |
| `database/generate_robots.php` | Writes static `public_html/robots.txt` from configured origin. |
| `tests/verify_v1_all.php` | Live HTTP route/data verification (public, API, SEO, staff redirects). |
| `tests/launch_assurance.php` | Deterministic HTML size/time/canonical baseline. |
| `tests/e2e_flows.sh`, `security_headers.sh`, `google_bridge_flow.sh`, `telegram_link_flow.sh` | Authenticated E2E, CSP/header, handoff, Telegram-link proofs. |
| `tests/Unit/*.php` | 21 unit/security suites (auth adapter, config security, registration, review policy, QC policy, lifecycle policy, media upload, rate limiter, session security, staff authz, TOTP, migration runner, logger, production guard enrolment, mailers, Telegram verifier, headers). |

---

# G. Function / Class / Component Map (behavioural, not name-based)

### G.1 `CustomerAuthService`
- `currentCustomer()` — **INPUT** session `customer_id`. **STEPS**: reject non-numeric; if a Telegram identity is bound in session, re-verify the link still maps to the same customer (else revoke current device session and clear session); `AccountSessionService::ensure('CUSTOMER', id)` (creates/validates hashed device token, rejects revoked/mismatched); load row (`findById` excludes `DELETED`); for Telegram sessions require `account_status === ACTIVE`. **RETURN** row or null. **SIDE EFFECTS** possible session revocation. Each call performs ≥2 DB reads (INFERENCE: hot path cost).
- `signInWithPassword()` — rate limit `customer_login:<md5(email:ipHash)>` 8/900s; lowercase email; `password_verify`; on failure audit `CUSTOMER_LOGIN_FAILED` and generic error; `PENDING_DELETION` → if within grace, set restore session + `restore_required`, else erase + mail + generic error; non-ACTIVE → generic error; Argon2id rehash; `Session::regenerate()`, clear Telegram identity, set `customer_id`, begin device session, audit success.
- `issueEmailOtp()` — purpose whitelist (SIGN_IN/VERIFY_EMAIL/PASSWORD_RESET/SENSITIVE_ACTION); email format; rate limit 5/600s; 6-digit `random_int`; **HMAC-SHA256(email:code, app.secret_key)**; TTL from config (600s); build HTML/text; `EmailTemplateService::render` with per-purpose fallback; `Mailer::send`; **if mail fails and not preview env → error, and no token stored**; store token; return `dev_preview_otp` only when `previewFeaturesEnabled()`.
- `verifyEmailOtp()` — normalises to digits, requires 6; latest unconsumed, purpose-scoped, unexpired row; max attempts from config; increment attempts **before** compare; `hash_equals`; consume; **`findOrCreateByEmail`** (so OTP sign-in creates an account); deletion handling; session rotate; Telegram identity cleared; device session; audit `method=EMAIL_OTP`.
- `verifyCustomerEmail`, `beginEmailChange`/`verifyCurrentEmailForChange`/`completeEmailChange` (two-stage: prove current inbox → code to new inbox → uniqueness re-check → update), `issueSensitiveActionOtp`/`verifySensitiveActionOtp` (10-minute request window, 5 attempts, sets `sensitive_action_confirmed_at`).
- `issuePasswordResetOtp` — **enumeration-safe**: always returns ok for unknown/inactive emails.
- `verifyPasswordResetOtp` / `completePasswordReset` — purpose-scoped code, 15-minute verified window, Argon2id, revoke other device sessions, security mail, audit.
- `resolveVerifiedGoogleIdentity`, `signInWithVerifiedGoogleIdentity`, `signInExistingGoogleCustomer` (never creates a customer for Telegram; handles deletion grace), `signInExistingTelegramCustomer` (requires active account AND a matching link).
- `pendingRestoreCustomer`, `restorePendingAccount`, `permanentlyDeletePendingAccount` (typed `DELETE` confirmation handled in controller), `logout` (audit, revoke device token, `Session::reset`, clear `_account_session_token`).

### G.2 `StaffAuthService`
- `currentStaff()` — if session `staff_id`: require `AccountSessionService::ensure('STAFF', id)` and active row. **Otherwise:** if `previewFeaturesEnabled()` **and** `security.require_staff_login` is false **and** no `staff_logged_out` flag → return staff `preview_staff_id` (default 1, an ADMINISTRATOR). This is the documented preview bypass (§S-2).
- `authenticate()` — rate limit `staff_login:<ipHash>` 8/600s; empty check; active lookup; `password_verify`; **dev-only acceptance of the literal pilot password `BulbulaStaff2026!` when preview features are on** (writes a new hash); bcrypt rehash; `gates.D_45_STAFF_2FA_REQUIRED` or existing `totp_enabled` ⇒ pending 2FA session (`staff_2fa_pending_id`, 300s), and if no stored secret, generate enrollment secret in session and return `needs_enrollment`; else finalize immediately (FACT: the gate defaults **true**, so in practice every staff login passes through TOTP).
- `pendingTwoFactor`, `enrollmentDetails`, `completeTwoFactor` (rate limit `staff_2fa:<ipHash>` 8/300s; verify with ±1 window; enroll = store encrypted secret; audit `STAFF_2FA_ENROLLED`), `finalizeLogin` (rotate session, set `staff_id` + preview id, device session, `last_login_at`, audit `STAFF_LOGIN_SUCCESS`).
- `verifyCurrentPassword`, `verifyCurrentAuthenticator`, `beginAuthenticatorReplacement`/`pendingAuthenticatorReplacement`/`completeAuthenticatorReplacement` (10-minute pending), `changePassword` (12–128 + upper/lower/digit + not-same), `logout` (revokes device token, `Session::reset`, sets `staff_logged_out`).

### G.3 `DiscoveryService`
- `getHomePayload()` — full taxonomy tree (active), all active areas with counts, 9 published branches ordered `is_verified DESC, rating DESC, id ASC`; **only if D-39 enabled** adds up to 2 homepage campaigns with impressions incremented.
- `search()` — resolves category/area slugs; `searchOrganic()` (limit ≤30); logs `search_query_logs` (normalised term or `[filter_only]`, area/category ids, result count); gated sponsored placements (impressions); returns organic and sponsored **in separate arrays** with taxonomy/areas for filters.
- `getCategoryDestination()` — 404-equivalent null if category or area unknown; organic limit 40; gated category sponsorship.
- `getNearbyPayload()` — validates coordinate ranges; bounding box + Haversine ≤ radius, sorted ascending; when no coordinates returns 6 default branches + area fallback list.
- `getBranchProfilePayload()` — public profile lookup (PUBLISHED or TEMPORARILY_CLOSED), **increments `profile_views`**, enriches, loads ≤30 published reviews, and the current customer's active review.
- `enrichSingleBranch()` — `OpeningHours` live state + 7-day table; `Coordinates` → directions URL (only when both lat/lng non-empty); JSON services list; canonical `/b/{business}/{branch}`; `is_saved` per customer.

### G.4 `ListingOpsService::performQcAndPublish()`
Branch must exist; preparer attribution = `COALESCE(businesses.updated_by_staff_id, branches.created_by_staff_id)`; `QcReviewPolicy::evaluate` (outcome whitelist, checklist for PASS, ≥10-char note otherwise, independent-review enforcement using `hasOtherActiveReviewer`); permission must be GRANTED (business-level); then in a transaction: insert `verification_reviews`, reload latest QC, `PublicationGate::evaluate`; on PASS **and** gate allowed → branch `PUBLISHED` + `is_verified=1` + `active_permission_id` + `last_verified_*` + `published_at`, business `PUBLISHED`, audit `BRANCH_QC_PASSED_AND_PUBLISHED`; otherwise branch → `DRAFT` (RETURNED_FOR_FIXES) or `PENDING_QC`, verification cleared, audit `BRANCH_QC_RECORDED`, returns violations. Failure ⇒ rollback + generic error.

### G.5 `ListingLifecycleService`
- `transition()` — branch must exist; `ListingLifecyclePolicy::evaluate(from→to, reason 10–500)`; transaction with `UPDATE … WHERE id=:id AND publication_status=:from` (optimistic concurrency; `rowCount() !== 1` aborts); `is_verified` preserved only for `TEMPORARILY_CLOSED`; recomputes business status (`PUBLISHED` if any published/temporarily-closed branch else CLOSED/UNPUBLISHED/DRAFT by target); audit; commit; cache tags `branches,businesses,categories,areas,campaigns`.
- `updateVerifiedDetails()` — validates name/address/hours; computes changed set (rejects no-op); if branch was live OR business identity changed ⇒ branch back to `PENDING_QC`, verification cleared, **all published branches of that business** returned to QC; business lifecycle recomputed; audit `LISTING_DETAILS_CORRECTED`.

### G.6 `MediaLifecycleService` / `MediaUploadService`
- `replaceCover()` — branch + its **active** GRANTED permission must match `branches.active_permission_id`; ALT text required; process image; quarantine all existing active COVERs (move out of webroot) → transaction: deactivate old, insert new COVER, audit → commit → purge quarantined files; any failure restores quarantined files and deletes the new processed file.
- `remove()` — ≥10-char reason; active branch media only; quarantine → deactivate + audit → purge.
- `revokePermission()` — ≥10-char reason; permission must be GRANTED and belong to branch's business; quarantine all assets; transaction: permission → REVOKED (+reason/time), all of the business's branches → UNPUBLISHED with permission link cleared and verification cleared, business → UNPUBLISHED, deactivate assets, audit; commit; purge.
- `MediaUploadService::process()` — GD + finfo presence; `UPLOAD_ERR_*` mapping; `is_file`/`is_uploaded_file`; actual+declared size ≤8 MiB; MIME by bytes ∈ {jpeg,png,webp}; `getimagesize` ≥320×240, ≤30 MP; `imagecreatefromstring`; scale to ≤1600×1200, white flatten, `imagecopyresampled`; write `tmp` then `rename` into `media/branches/{id}/{32-hex}.jpg`, 0644, JPEG q86. Path regex in `absolutePath()` prevents path traversal outside that pattern.

### G.7 `PublicationGate::evaluate()` — the hard invariant
Violations accumulate: missing `name_en`, missing `primary_category_id`, missing `branch_name_en`, missing `area_id`/`sub_city_en`, missing `address_line_en`, no permission, permission status ≠ GRANTED, no QC review, latest QC outcome ≠ PASSED. `allowed = violations === []`. **Note (FACT):** `latestQcForBranch()` returns the newest row by `id`, so a later RETURNED_FOR_FIXES/REJECTED correctly blocks publication even if an older QC passed.

### G.8 `ConfigurationService`
- `update(array)` — rejects unknown keys, requires all 15 whitelisted keys, validates, takes `flock` on `storage/config-update.lock` (0600), merges into `env.local.json`, **atomic** write, `Config::load()` + `Cache::flushAll()`, returns a non-sensitive summary.
- `updateSection(section, input)` — section whitelist (`security` / `auth` / `mail`) with per-section required keys and validators (OTP 120–3600s, review window 1–90 days, Google client-ID regex, Telegram username regex, host no-scheme, sender email, SMTP username charset, no CRLF in names, driver `smtp|mail`, encryption `tls|ssl|none`, port 1–65535, optional secrets accept the mask `••••••••` as "unchanged").
- `safeSnapshot()` — removes secrets and exposes `*_is_set` booleans to the settings view.

### G.9 `EmailTemplateService`
- `save()` — catalogue key required; placeholders whitelisted (`subject|message|code|minutes|name`) and required placeholder must exist in HTML **and** text; code emails must include `{{minutes}}`; HTMLPurifier with `URI.AllowedSchemes=https` and forbidden elements (`script,iframe,object,embed,form,svg,input,video,audio`); DOM scan rejects placeholders in attributes and any non-HTTPS or non-Bulbula link/image; new revision = `MAX(version)+1` in a transaction.
- `publish()` — validates revision belongs to key; atomic upsert into `email_template_active` (SQLite `ON CONFLICT` / MySQL `ON DUPLICATE KEY`).
- `render()` — loads active revision, substitutes whitelisted tokens (HTML values escaped), falls back to caller-supplied fallback whenever tables are missing (`42S02`/`no such table`), placeholders remain, or subject >250 chars; appends "never share this code" for code types.

---

# H. Database Architecture

## H.1 Engine, driver, connection
MySQL 8 / MariaDB 10.6+ InnoDB, `utf8mb4_unicode_ci`; SQLite 3 for local/CI. One PDO code path with **no emulated prepares**, **no persistent connections**, exceptions on error. `Response::send()` disconnects.

## H.2 Entities (baseline `database/schema_v1_mysql.sql`, 25 tables)

| Table | Purpose | Key constraints |
|---|---|---|
| `system_gates` | Readiness gates D-31/D-39/D-40/D-45 | PK `gate_key` |
| `staff_users` | Console accounts | UNIQUE email, role ENUM, `totp_secret_enc`, `totp_enabled`, `is_active` |
| `categories` | 2-level taxonomy | self-FK `ON DELETE RESTRICT`, CHECK depth/parent consistency, UNIQUE slug |
| `category_aliases` | Search synonyms (en/am/translit) | UNIQUE (category, alias) |
| `areas` | Controlled locations | UNIQUE slug, `is_launch_area` |
| `area_aliases` | Area synonyms | UNIQUE (area, alias) |
| `businesses` | Brand-level facts | UNIQUE slug, FK primary category, lifecycle ENUM, FULLTEXT(names) |
| `business_secondary_categories` | Extra categories | PK (business, category) |
| `business_permissions` | Permission evidence (the publication gate input) | ENUM status, ENUM method, `evidence_storage_path` (outside webroot) |
| `branches` | Physical branch facts | UNIQUE branch_slug, FK business/area/`active_permission_id`, publication ENUM, hours status ENUM + JSON, denormalised rating/count, coords, FULLTEXT |
| `verification_reviews` | QC history | FK branch/permission/preparer/reviewer, outcome ENUM, checklist JSON |
| `media_assets` | Permitted images | FK business/branch/permission, `is_active`, `file_path` |
| `customers` | Accounts (multi-provider) | UNIQUE email, UNIQUE `google_sub_id`, nullable password hash, status ENUM, `last_active_surface` |
| `customer_otp_tokens` | One-time codes | `code_hmac_sha256` CHAR(64), purpose, attempts, requester IP hash, expiry, consumed |
| `customer_saved_businesses` | Saves | PK (customer, business) |
| `reviews` | Branch reviews | generated `active_slot` + UNIQUE (branch, customer, active_slot) ⇒ *one active review*; CHECK rating 1–5 |
| `review_appeals` / `review_appeal_decisions` | Immutable appeal snapshots & final decisions | UNIQUE review_id / appeal_id |
| `public_reports` | Guest/customer corrections | target ENUM, CHECK (review reports require customer), queue index |
| `sponsorship_campaigns` | Paid placements | campaign_code UNIQUE, 3 formats, CHECK end>start, approval/termination audit columns |
| `sponsorship_daily_metrics` | Impressions/clicks per day/surface | PK (campaign, date, surface) |
| `search_query_logs` | First-party search analytics | generated `is_zero_result` |
| `branch_daily_analytics` | Per-branch daily counters | PK (branch, date, surface) |
| `privacy_requests` | Deletion / access / takedown | request type + status ENUMs |
| `audit_logs` | Append-only audit | actor type, action/entity codes, before/after JSON, 3 indexes |

Migration-created (6): `account_sessions`, `google_auth_bridges`, `customer_telegram_links`, `email_template_revisions`, `email_template_active`, `schema_migrations`. Effective total in a migrated database: **31 tables**.

## H.3 Migration history (9 files, `database/migrations/`)

1. `20261014000000_baseline_v1_schema` — verifies 10 required baseline tables exist (MySQL via `information_schema`, SQLite via `sqlite_master`); non-destructive `down()`.
2. `…010000_customer password_profiles` — adds `password_hash`, `phone_number`, `preferred_language`, `password_changed_at` if absent (idempotent, driver-aware).
3. `…020000_customer_otp_purposes` — adds `purpose` + composite index (MySQL).
4. `…030000_account_sessions` — revocable device sessions.
5. `…040000_customer_deletion_grace` — `deletion_requested_at`, `deletion_effective_at`, `deletion_reason_code/detail` + due index.
6. `…050000_review_appeals` — appeal + decision tables with FKs.
7. `…170000_google_browser_handoff` — `google_auth_bridges`.
8. `…180000_customer_telegram_links` — one-to-one link table.
9. `…200000_email_templates` — revisions + active pointer.

Runner guarantees: checksum drift on applied migrations aborts; exclusive `flock` (`storage/migration.lock`); batches; transactional where the driver supports it. (FACT)

## H.4 Queries / access patterns
- Public reads: tagged file cache in front of every heavy query (`branches:home:<n>`, `branches:search:<md5>:…`, `autocomplete:<md5>`, `branch:profile:<biz>:<branch|primary>`, `reviews:branch:<id>`, `taxonomy:tree:*`, `taxonomy:slug:*`, `areas:*`, `business:slug:*`, `gates:all`).
- All statements prepared with named parameters; LIKE searches pass `%term%` as bound parameters.
- Transactions used for: registration creation, listing onboarding, QC publish, lifecycle transitions, review edit/moderate/withdraw/appeal decision, media replacement/removal/permission revocation, reference-data saves, email-template revision + publish, privacy resolution.
- Denormalisation: `branches.published_rating_avg` / `published_review_count` recomputed transactionally on every review state change.
- Generated columns: `reviews.active_slot`, `search_query_logs.is_zero_result`.

## H.5 Conceptual data model
```
categories (1..2 levels) ──┐
areas ─────────────────────┼─→ branches ←── businesses ←── staff_users (creator/updater)
business_permissions ──────┘        │
        │                           ├─→ verification_reviews (QC history)
        └─→ media_assets ←──────────┘
customers ──→ reviews ──→ review_appeals ──→ review_appeal_decisions
customers ──→ customer_saved_businesses
customers ──→ customer_otp_tokens (by email, purpose-scoped)
customers ──→ account_sessions (hashed token)
customers ──→ customer_telegram_links (HMAC identity)
customers ──→ privacy_requests
businesses+branches ──→ sponsorship_campaigns ──→ sponsorship_daily_metrics
branches ──→ branch_daily_analytics ; search_query_logs (standalone)
(all actors) ──→ audit_logs
```

## H.6 Seed / fixture data
`database/seeds/seed_v1_pilot.sql` (MySQL) and `database/init_sqlite.php` (SQLite rebuild) seed: 4 gates (D-39 enabled in the MySQL seed, D-40, D-45, D-31), 3 staff users sharing the **same bcrypt hash for `BulbulaStaff2026!`**, 6 level-1 + 10 level-2 categories with Amharic labels and transliterated aliases, 4 areas, businesses/branches with GRANTED permissions and PASSED QC, reviews, campaigns, analytics and reports. `storage/bulbula_v1.sqlite` is committed so the app boots with zero configuration.

---

# I. Route & API Map

**Registry:** `config/routes.php` — 116 routes (44 GET, 72 POST); 17 public, 46 customer, 53 staff. There is **no REST API tier** beyond one JSON endpoint (`GET /api/v1/autocomplete`) and JSON responses used by a few same-origin form/JS flows (save toggle `_async`, Telegram session, Google bridge poll, branch action beacon). No authentication tokens for API clients; all identity is cookie-session based.

### I.1 Public (anonymous)
| Method | Route | Handler | Behaviour |
|---|---|---|---|
| GET | `/` | `Public\HomeController::index` | Home payload; sponsored slots only when D-39 enabled. |
| GET | `/search` | `Public\SearchController::index` | q/category/area/verified filters, logs query, organic+sponsored split. |
| GET | `/api/v1/autocomplete` | `SearchController::autocomplete` | JSON `{query, suggestions[]}` (categories/areas/branches), cached 300s. |
| GET | `/categories`, `/c/{category_slug}` | `CategoryController::index/show` | Catalogue and category destination (404 on unknown). |
| GET | `/areas`, `/a/{area_slug}` | `AreaController::index/show` | Area catalogue; area page = search with area filter. |
| GET | `/a/{area_slug}/{category_slug}` | `CategoryController::categoryByArea` | Indexable category-by-area page. |
| GET | `/nearby` | `NearbyController::index` | `lat/lng` optional, radius clamped 500–15000 m (default 3500). |
| GET | `/b/{business_slug}`, `/b/{biz}/{branch}` | `BranchProfileController::showBusiness/showBranch` | Profile + reviews + saved state; increments profile views. |
| POST | `/b/{biz}/{branch}/act` | `BranchProfileController::recordAction` | JSON `{ok:true}`; records action metric + campaign click. **No CSRF (by design, see §S-3).** |
| POST | `/reports/submit` | `Public\ReportController::submit` | CSRF + rate limit 10/600s; REVIEW targets require sign-in; redirects with flash. |
| GET | `/about`, `/policies/{policy_slug}` | `PolicyPageController::about/show` | Whitelisted policy slugs, unknown falls back to `about`. |
| GET | `/sitemap.xml` | `PolicyPageController::sitemap` | XML of static + taxonomy + areas + category-by-area + published branches. |
| GET | `/robots.txt` | `PolicyPageController::robots` | Origin-aware crawl rules + sitemap line. |

### I.2 Customer account
Auth: `/auth/login`, `/auth/password/login`, `/auth/register`, `/auth/register/verify` (GET+POST), `/auth/register/resend`, `/auth/restore-account` (GET/POST/`/delete`), `/auth/forgot-password` (GET/POST/`/verify`), `/auth/reset-password` (GET/POST), `/auth/otp/request`, `/auth/otp/verify`, `/auth/google/callback`, `/auth/google/bridge/start|wait|complete|continue|verify`, `/auth/logout`, `/auth/telegram/session`, `/account/telegram/unlink`.
Account: `/account` (profile dashboard), `/account/profile`, `/account/security-flow/cancel`, `/account/email/change(/current|/complete)`, `/account/sessions/others/revoke`, `/account/sessions/{id}/revoke`, `/account/email/verification/request|verify`, `/account/password`, `/account/privacy-request(/verify)`, `/account/saved`, `/account/saved/toggle`, `/account/reviews`, `/account/reviews/submit`, `/account/reviews/{id}/edit|withdraw|appeal`.

### I.3 Staff console (`/staff*`, every route carries an access policy)
`guest`: `login` (GET/POST), `2fa` (GET/POST).
`authenticated`: `logout`, dashboard `GET /staff`, `profile` (GET/POST), `profile/password`, `profile/sessions/others/revoke`, `profile/sessions/{id}/revoke`, `profile/authenticator/replace|confirm`, listings (`index`, `create`, `{id}/update`, `{id}/lifecycle`, `{id}/media`, `{id}/media/{media_id}/remove`, `{id}/permission/revoke`), verification (`index`, `{id}/qc`), moderation (`index`, `{id}/decide`), reports (`index`, `{id}/resolve`), campaigns (`index`, `create`), analytics, taxonomy `index`, locations `index`.
`administrator`: `system/flush-cache`, `gates/toggle`, taxonomy `save`, locations `save`, `review-appeals` (`index`, `{id}/decide`), `campaigns/{id}/approve|terminate`, `audit-logs`, `privacy-requests` (index + `{id}/resolve`), `users` (index, `create`, `{id}/toggle`, `{id}/password`, `{id}/2fa-reset`), `email-templates` (index, `save`, `publish`), `settings` (index, `save`, `test-email`).

**Cross-check performed:** all 53 staff routes appear in `Router` invariants and every corresponding controller action exists (verified by symbol scan). No route is registered for a non-existent method; no controller action is unreachable from the registry except private helpers (`AuthController::safeReturnTo`, `EmailTemplateController::allowed`).

---

# J. Authentication & Authorization (verified)

## J.1 Customer authentication
- **Google Identity Services:** `GoogleIdentityService::verifyIdToken` — requires configured client ID, `google/apiclient` present, exactly 3 JWT segments and ≤10 KB, then server-side verification; additionally re-checks `iss ∈ {accounts.google.com, https://accounts.google.com}`, `aud === client_id` (`hash_equals`), `exp > now`, valid **and verified** email, numeric `sub` (5–255 digits). Identity resolution links/creates a customer by email and back-fills `google_sub_id`, `email_verified_at`, `last_active_surface`.
- **Email OTP:** 6 digits, HMAC-SHA256 at rest, purpose-scoped, 600s TTL, 5 attempts, single-use, request limits 5/600s per (purpose,email,IP). In non-production the code is echoed back to the UI for preview (`dev_preview_otp`) — gated by `Config::previewFeaturesEnabled()`, which is false in production.
- **Passwords (in-scope deviation):** Argon2id (19 MiB, t=2, p=1), 8–128 chars, blacklist, rehash-on-verify; registration requires email proof before the account exists; login rate limit 8/900s.
- **Telegram Mini App:** raw `initData` posted to `/auth/telegram/session`; `TelegramInitDataVerifier` rejects duplicate/ambiguous keys, requires `hash/auth_date/user`, verifies HMAC via vendor, enforces `-300s ≤ auth_date ≤ +60s`, returns the numeric Telegram ID; `customer_telegram_links` stores `HMAC('telegram-user:'+id, app_secret)` ⇄ customer (both sides UNIQUE). Sign-in **never creates an account** and **never restores a pending deletion**. Explicit logout sets `telegram_auto_signin_paused` so a signed launch cannot silently undo the sign-out; `resume` requires explicit confirmation.
- **Sessions:** server-side PHP sessions in `storage/sessions`; `bulbula_cust_sid` (path `/`, SameSite Lax, 7-day idle / 14-day absolute) vs `bulbula_staff_sid` (path `/staff`, SameSite Strict, 30-min idle / 8-hour absolute); ID regenerated on every trust change and every 15 minutes; plus a separate revocable `account_sessions` token per device (hashed SHA-256, device label, `last_seen` throttled to 5 minutes).
- **Logout:** audit → revoke device token → `Session::reset()` (new ID) → clear device token → (customer) pause Telegram auto-sign-in. Google bridge artifacts are session-scoped and single-use.

## J.2 Staff authentication & authorization
- Password (bcrypt, `password_hash(PASSWORD_DEFAULT)`) **+ TOTP** (RFC 6238, 6 digits, 30s, ±1 step) — gate `D_45_STAFF_2FA_REQUIRED` defaults **true**, so a staff session is only granted after a verified authenticator code.
- First login after creation/reset: server generates the secret **in the session**, shows a provisioning URI, and persists the sodium-sealed secret only after the user proves possession with a valid code (`STAFF_2FA_ENROLLED` audit).
- TOTP secrets encrypted with `sodium_crypto_secretbox`, key = `sodium_crypto_generichash('bulbula.staff.totp.v1|' + app_secret)`; decryption failure is handled as a user-facing error, not a 500.
- RBAC: two roles; `StaffAccessPolicy` is applied in `Router` **before** controller instantiation, and several services re-check the role (`CampaignService` via `SponsorshipPolicy`, `SettingsController`, `StaffUserController`, `EmailTemplateController::allowed`, `DashboardController::toggleGate`). Audit-log and appeal views are admin-only routes.
- Staff password policy is stricter for self-service change (12–128 + 3 classes) than for admin-created/reset passwords (≥8, no complexity) — see §S-6.
- Preview mode (dev only): unauthenticated `/staff` resolves to staff #1 (ADMINISTRATOR) and a role-switch link exists — see §S-2.

## J.3 Authorization boundaries (as implemented)
| Boundary | Mechanism | Failure behaviour |
|---|---|---|
| Route-level (staff) | `Router` + `StaffAccessPolicy` (`guest`/`authenticated`/`administrator`) | 302 to login (anonymous) or 403 page (wrong role) |
| Service-level business rules | admin-only campaign approval, admin-only appeals, independent reviewer rules, admin-only gate toggles | typed error arrays → flash message |
| Object ownership | Reviews (edit/withdraw/appeal compare `customer_id`), sessions (typed `actor_type`+`actor_id` in SQL), saved businesses (own id), privacy requests (own id) | generic "not found"/silent no-op |
| Data-level | `branches.publication_status='PUBLISHED'` filters; `customers.account_status`; permission revocation cascade; account_sessions revocation | rows simply absent |
| CSRF | `Csrf::verify` in every state-changing controller action except the analytics beacon | flash + redirect (or 419 JSON for async save) |

---

# K. State Management

**Server state (authoritative):** the 31 database tables. **Session state (`$_SESSION`):** identity (`customer_id`, `staff_id`, `preview_staff_id`, `_telegram_user_id`, `_account_session_token`), CSRF token, lifecycle timestamps, flash messages, and short-lived workflow state:
- registration: `registration_pending` (email, display name, **password hash**, surface, code hash, expiry, attempts), `registration_dev_preview`
- sign-in OTP: `otp_pending_email`, `otp_dev_preview`
- password reset: `password_reset_email`, `password_reset_dev_preview`, `password_reset_customer_id`, `password_reset_verified_at` (15-min)
- email change: `email_change_new_email`, `email_change_stage` (CURRENT→NEW), `email_change_requested_at`
- sensitive actions: `sensitive_action_type`, `sensitive_action_requested_at`, `sensitive_action_confirmed_at` (5-min confirmation)
- restore flow: `restore_customer_id`, `restore_verified_at` (15-min)
- Google bridge: `google_bridge_flow`, `google_bridge_secret`, `google_bridge_return_to`
- staff 2FA: `staff_2fa_pending_id`, `staff_2fa_pending_at` (300s), `staff_2fa_enrollment_secret`, `staff_2fa_return_to`, `staff_totp_replace_secret/_at` (600s)
- Telegram: `telegram_auto_signin_paused`; staff: `staff_logged_out`
- misc: `otp_pending_*`, `email_verification_dev_preview`, `register_name`, `register_email`

**Cache state:** `storage/cache/*.cache.json` + `_manifest.json` (global epoch + tag epochs) + `_opcache_mtime.json`.

**Browser state:** no localStorage/sessionStorage usage was found; state is DOM attributes (`data-surface`, `data-telegram-auth-csrf`, `data-telegram-account`) and URL query parameters (search filters, `nearby` lat/lng/radius, `return_to`, `switch_staff` in preview).

**Refresh/logout semantics (FACT):** refresh re-reads server state; a stored workflow in session survives refresh (so the verification screen is reloadable) and is dropped on `Session::reset()`, on logout, or when its timestamp window lapses. Account deletion/logout revokes device sessions so other devices are logged out on next request.

---

# L. Business Rules Extracted from Source

1. **Publication (hard gate):** a branch is publicly listed only when `publication_status ∈ {PUBLISHED, TEMPORARILY_CLOSED}`, and can only *become* PUBLISHED through QC PASS + GRANTED permission + complete business/branch data (`PublicationGate`). (FACT)
2. **QC independence:** if any other active staff member exists, the QC reviewer may not be the preparer; otherwise self-review is allowed only with ≥10-char justification, recorded in audit/checklist. (FACT)
3. **Lifecycle adjacency:** PUBLISHED→{TEMPORARILY_CLOSED, PERMANENTLY_CLOSED, UNPUBLISHED}; TEMPORARILY_CLOSED→{PENDING_QC, PERMANENTLY_CLOSED, UNPUBLISHED}; PERMANENTLY_CLOSED→{PENDING_QC}; UNPUBLISHED→{PENDING_QC}; DRAFT→{PENDING_QC, UNPUBLISHED}; PENDING_QC→{DRAFT, UNPUBLISHED}. Every transition requires a 10–500 char reason, is audited, and recomputes the business status. `is_verified` survives only TEMPORARILY_CLOSED. (FACT)
4. **Correction re-verification:** editing a live listing's address/phone/hours returns that branch to PENDING_QC; editing brand-level identity/summary returns **all** published branches of the business to PENDING_QC. (FACT)
5. **Permission withdrawal:** revoking the permission unpublishes every branch of the business, clears verification and permission linkage, deactivates and quarantines all media tied to the permission. (FACT)
6. **Reviews:** integer 1–5 required, text optional ≤2000; one *active* review per customer per branch (DB-generated `active_slot` + UNIQUE); edits allowed within `security.review_edit_window_days` (30) and always re-enter PENDING_MODERATION; withdrawn/removed reviews free the slot; published ratings are an unweighted mean; only emails with a verified address may post or save. (FACT)
7. **Appeals:** only REJECTED or REMOVED_BY_STAFF reviews, only within 180 days of the moderation decision, one appeal per review, statement 20–2000 chars; only Administrators decide; the original moderator may not decide unless no other active Administrator exists (then ≥20-char justification); OVERTURNED is refused if another active review already occupies the slot; overturn republishes and recomputes the rating. (FACT)
8. **Sponsorship:** only three formats; SEARCH_PLACEMENT and CATEGORY_SPONSORSHIP require a target category; branch must be PUBLISHED; `ends_at > starts_at`; only Administrators approve; activation additionally blocked while gate D-39 is off; early termination requires a 10–500 char reason, preserves metrics, and notifies the creator without asserting billing/refund consequences; only impressions and clicks are recorded, and only while the campaign is ACTIVE and in window. (FACT)
9. **Operational hours:** never guess — KNOWN/UNKNOWN/BY_APPOINTMENT, evaluated in Africa/Addis_Ababa; "Closed Today"/"Closed Now" distinguished from "Hours Not Recorded". (FACT)
10. **Nearby:** radius clamped 500–15000 m, bounding-box prefilter then exact Haversine, sorted ascending; missing geolocation degrades to area browsing, never blocks the product. (FACT)
11. **Search:** published-only; matches aliases; category matching includes child categories and secondary categories; organic ordering (`is_verified`, rating, name) is independent of sponsorship; sponsored results are returned in a separate array. (FACT)
12. **Registration:** no customer row exists until the emailed code is consumed; existing email is rejected with guidance to sign in/recover; duplicate insert races are caught via SQLSTATE 23000. (FACT)
13. **Account deletion:** customer-initiated → `PENDING_DELETION` with a 30-day effective date; signing in within the window offers restore; after the window (or on explicit permanent deletion) identity fields are erased, email replaced with `deleted+<id>@privacy.invalid`, Telegram link/saves removed, sessions revoked, deletion notice mailed; staff cannot approve/deny customer-controlled deletion requests (`PrivacyRequestController::resolve` refuses ACCOUNT_DELETION). (FACT)
14. **Sensitive actions** (data export, deletion) require an emailed SENSITIVE_ACTION code confirmed within 5 minutes, and deletion additionally requires typing `DELETE` plus a reason code. (FACT)
15. **Email change** requires current password (when set), a code to the *old* inbox, then a code to the *new* inbox, then a uniqueness re-check; other device sessions are revoked; both inboxes are notified. (FACT)
16. **Staff MFA:** enrollment is mandatory at first login; TOTP reset can only be performed by a *different* Administrator and revokes that staff member's device sessions atomically. (FACT)
17. **Audit:** every consequential staff/customer action appends a row with actor, action code, entity, before/after (secrets scrubbed), optional reason; there is no update/delete path. (FACT)
18. **Configuration:** only 15 whitelisted settings can be changed from the UI; environment variables always win over the JSON overlay; changes are validated, written atomically, reloaded, and the cache is flushed in the same request. (FACT)

---

# M. End-to-End Workflow Maps

### M.1 Customer password registration
`GET /auth/register` → `register.php` (CSRF, zxcvbn indicator) → `POST /auth/register` → `AuthController::register` (CSRF, confirm match) → `CustomerRegistrationService::begin` (validate, uniqueness, rate limits, Argon2id hash, 6-digit code, EmailTemplate `registration_code`, mail) → pending state in session → `302 /auth/register/verify` → `POST` code → `verify` (5 attempts, `hash_equals`) → `Database::transaction(customers.createVerifiedWithPassword)` → `customer_id` + device session + audit `CUSTOMER_REGISTERED` → `302 /account`.

### M.2 Email OTP sign-in (creates account if new)
`POST /auth/otp/request` (CSRF) → `issueEmailOtp(SIGN_IN)` → mail → session `otp_pending_email` → `POST /auth/otp/verify` → `verifyEmailOtp` (purpose+expiry+attempts+HMAC) → consume → `findOrCreateByEmail` → session rotate + device session + audit `EMAIL_OTP` → `302 return_to`.

### M.3 Google sign-in (web)
`login.php` (nonce'd GIS) → `POST /auth/google/callback` (CSRF + credential) → `GoogleIdentityService::verifyIdToken` → `signInWithVerifiedGoogleIdentity` → `findOrCreateByEmail` (back-fills verification) → `signInExistingGoogleCustomer` (deletion-grace handling) → device session → `302 return_to`.

### M.4 Google sign-in inside the Telegram Mini App (browser handoff)
Mini App: `POST /auth/google/bridge/start` (CSRF, rate limit 5/600s) → `GoogleBrowserHandoffService::start` (32-byte flow + 32-byte source secret, both hashed, 300s) → session holds flow+secret → wait page shows external URL `/auth/google/bridge/continue?flow=…` → external browser page verifies Google in a normal browser (`/auth/google/bridge/verify`, CSRF + flow availability + 8/600s limit) → `resolveVerifiedGoogleIdentity(..., 'TELEGRAM_MINI_APP')` → `GoogleAuthBridgeRepository::complete(flowHash, customerId)` → Mini App polls `POST /auth/google/bridge/complete` (CSRF) → `status()` must be `ready` → atomic `consume()` (requires matching **source secret** + not consumed) → `signInExistingGoogleCustomer` → JSON `{status:'complete', redirect}`.

### M.5 Telegram link / sign-in / sign-out semantics
Every public page loads the Telegram bridge and `telegram-customer-auth.js`; with `initData` present the script posts `operation=status` → verifier → link lookup → one of `signed_in | paused | switch_confirmation | unlinked (+can_link/already_linked) | invalid_launch`. Linking requires an existing **Google-backed** session and explicit checkbox (`confirm=yes`); unlinking revokes all customer sessions and signs out; `switch` (different account) requires the target's name/email to be shown and explicit confirmation; `resume` is the only way to undo an explicit sign-out.

### M.6 Review lifecycle
`POST /account/reviews/submit` (auth, CSRF, verified email, branch exists, `ReviewPolicy::validateSubmission`) → if an active review exists and is within 30 days ⇒ `updateAndReturnToModeration` (`REVIEW_EDITED_PENDING`) else "window passed"; otherwise `createPendingReview` (`REVIEW_SUBMITTED_PENDING`) → `ReviewNotificationService::notify(SUBMITTED|EDITED)` → `/staff/moderation` → `decide` (`PUBLISHED|REJECTED|REMOVED_BY_STAFF` + reason + notes) → `ReviewRepository::applyModerationDecision` (transaction) + rating recalc + audit `REVIEW_MODERATED_*` + notify → cache tags `reviews,branches`. Customer `withdraw` ⇒ WITHDRAWN_BY_AUTHOR + recalc. Rejected/removed ⇒ `appeal` ⇒ admin decision (`UPHELD`/`OVERTURNED`).

### M.7 Listing onboarding → QC → publication
`/staff/listings` form → `POST /staff/listings/create` → `ListingOnboardingService::onboard` (validate reference data + representative evidence + phone; MySQL `GET_LOCK`; transaction; duplicate fingerprint check; insert business DRAFT, permission GRANTED, branch PENDING_QC; audit; cache invalidation) → `/staff/verification` → `POST /staff/verification/{id}/qc` → `ListingOpsService::performQcAndPublish` (policy → checklist → transaction → QC row → `PublicationGate` → PUBLISHED+verified or DRAFT/PENDING_QC) → public pages reflect it after cache tag invalidation.

### M.8 Listing maintenance / closure
`POST /staff/listings/{id}/update` → `ListingLifecycleService::updateVerifiedDetails` (validation, changed-set, re-QC cascade) → `POST /staff/listings/{id}/lifecycle` → `transition` (adjacency + reason + optimistic update + business status recompute + audit).

### M.9 Media replacement / removal / permission revocation
`POST /staff/listings/{id}/media` (multipart `branch_image` + alt) → `MediaLifecycleService::replaceCover` → `MediaUploadService::process` → quarantine old → transaction → audit. `…/media/{media_id}/remove` (reason ≥10). `…/permission/revoke` → permission REVOKED + all branches UNPUBLISHED + media deactivated+purged.

### M.10 Sponsorship
`POST /staff/campaigns/create` (inline INSERT, PENDING_ADMIN_APPROVAL, `Cache::flushAll()`) → `POST /staff/campaigns/{id}/approve` (admin route + `CampaignService::approveCampaign` → `SponsorshipPolicy` incl. D-39 → status ACTIVE) → discovery surfaces sponsored slots with impressions → clicks via `/b/{biz}/{branch}/act` with `campaign_id` → `POST /staff/campaigns/{id}/terminate` (reason, audit, mail, cache tag `campaigns`).

### M.11 Privacy / deletion
`POST /account/privacy-request` (SENSITIVE_ACTION code) → `POST /account/privacy-request/verify` → DATA_ACCESS ⇒ immediate JSON download (`CustomerDataExportService`); ACCOUNT_DELETION ⇒ `requestDeletion` (type DELETE + reason) → `createPrivacyRequest` sets PENDING_DELETION + 30-day date + row → mail + revoke other sessions + logout. Sign-in within window ⇒ restore page. `php database/purge_due_customer_deletions.php` (CLI) hard-erases due accounts and mails the deleted notice.

### M.12 Staff login with enrollment
`POST /staff/login` → `StaffAuthService::authenticate` → pending 2FA (+ enrollment secret if none) → `GET/POST /staff/2fa` (rate-limited) → `completeTwoFactor` → enroll or verify → `finalizeLogin` (session rotate, device session, audit) → `return_to` sanitised to `/staff*`.

---

# N. Status / State Transition Maps

**Branches (`branches.publication_status`)** — see L.3. Entry: `DRAFT` default; `PENDING_QC` from onboarding/lifecycle/re-correction; `PUBLISHED` only via QC PASS + gate; `TEMPORARILY_CLOSED` keeps verification; `UNPUBLISHED` on permission revocation (whole business); impossible transitions are rejected by the policy table. (FACT)

**Businesses (`businesses.lifecycle_status`)** (`PROSPECT|DRAFT|PUBLISHED|UNPUBLISHED|CLOSED|ARCHIVED`): set to DRAFT at onboarding; PUBLISHED on QC publish; recomputed on transitions (PUBLISHED if any public branch else CLOSED/UNPUBLISHED/DRAFT); UNPUBLISHED on revocation; PROSPECT and ARCHIVED exist in schema but **no code writes them** (see §S-15).

**Reviews (`reviews.status`)** (`PENDING_MODERATION → PUBLISHED | REJECTED | REMOVED_BY_STAFF`; `PUBLISHED → REMOVED_BY_STAFF`; `PENDING/PUBLISHED/REJECTED → WITHDRAWN_BY_AUTHOR`; `PUBLISHED → PENDING_MODERATION` on customer edit; `REJECTED/REMOVED → PUBLISHED` on appeal overturn). `active_slot` is a generated column, so WITHDRAWN/REMOVED free the unique slot automatically.

**Review appeals:** (none) → SUBMITTED (immutable snapshot) → decision `UPHELD | OVERTURNED` (append-only row; one decision per appeal).

**Campaigns:** DRAFT (schema only) → PENDING_ADMIN_APPROVAL (creation) → ACTIVE (approval, only if D-39 + policy) → COMPLETED (schema/date semantics; **no code path writes COMPLETED**) | TERMINATED_EARLY (admin, reasoned). `APPROVED_SCHEDULED` appears in the enum and in termination eligibility but **no code writes it** (§S-15).

**Customers (`customers.account_status`):** ACTIVE ↔ PENDING_DELETION (30-day grace) → DELETED (self-service or CLI job); SUSPENDED exists in schema but no code path sets it (§S-15).

**Staff TOTP:** created with `totp_enabled=1`, secret NULL → first login enrollment (secret in session) → enrolled (encrypted secret) → admin reset (NULL, sessions revoked) → re-enroll.

**Google bridge:** created (pending) → completed by browser → consumed by the originating session (single-use) → expired (300s) / purged after 24h.

**OTP tokens:** issued (unconsumed) → consumed | exhausted attempts | expired (no sweeper).

---

# O. External Integrations

| Service | Purpose | Integration point | Credentials | Failure handling |
|---|---|---|---|---|
| SMTP / PHP mail | Transactional email (OTP, registration, security, review, campaign notices) | `Core\Mailer` → PHPMailer; `MailTransport` adapter | `mail.*` config / `BULBULA_MAIL_*` | Returns `ok:false` with message; callers decide (OTP issue fails in production; security/review mails are best-effort; campaign notice failure is audited) |
| Google Identity Services | Customer sign-in | `GoogleIdentityService` (composer `google/apiclient`) + GIS script on login/bridge pages | `auth.google_client_id` | Typed error; user-facing message; no session granted |
| Telegram WebApp | Mini App surface + signed launch data | `telegram-web-app.js` (CSP-allowed), `TelegramInitDataVerifier` (composer `tg/tgwebvalid`) | `auth.telegram_bot_token`, `auth.telegram_bot_username` | `null` on any doubt (fail closed, no logging of raw data) |
| Google Maps | Directions hand-off only (no API key, no SDK) | `Coordinates::googleMapsDirectionsUrl()` link | none | Link simply absent without coordinates |
| Browser Geolocation | Optional nearby enhancement | `modules/nearby.js` | user permission | Falls back to area browsing |
| Web Share / clipboard | Share action | `surface-adapter.js` (`navigator.share`, Telegram `openTelegramLink`, clipboard, `prompt()`) | none | Progressive fallbacks |

No payment provider, SMS provider, cloud storage, queue/broker, monitoring SaaS, or third-party analytics is integrated. `Permissions-Policy` disables camera/mic/payment/USB.

---

# P. Configuration & Environment

**Precedence (FACT, `Config::load`):** `config/env.json` (tracked) → `config/env.local.json` (git-ignored, chmod 0600, written only by `ConfigurationService`) → `getenv()` for 30 `BULBULA_*` variables (highest). `ConfigurationService` writes only the local overlay; env vars remain authoritative (explicitly surfaced to the admin in the UI message).

**Tracked defaults (`config/env.json`):** env `development`, `debug:true`, `preview_features:true`, `url https://bulbula.et`, dev `secret_key` (contains "development" ⇒ rejected in production), SQLite driver, sessions names/limits, OTP 600s/5 attempts, `review_edit_window_days:30`, gates `D_39=false, D_40=true, D_45=true`, mail host/user placeholders, cache enabled 600s + auto opcache check.

**Production-required (verified by `Config::productionProblems()`):** env=production, secret ≥32 chars and not containing `change_this`/`development`, `security.require_staff_login=true`, `gates.D_45_STAFF_2FA_REQUIRED=true`, debug off, preview off, `database.driver=mysql`. `ProductionGuard` additionally requires an active administrator and rejects known pilot passwords.

**CLI entry points (verified `PHP_SAPI==='cli'` guards):** `database/migrate.php` (`status|migrate|rollback`), `database/purge_due_customer_deletions.php`, `database/generate_robots.php`, `database/init_sqlite.php` (**no CLI guard** — see §S-10).

**Deployment artifacts:** `public_html/.htaccess` (rewrite, dotfile denial, static caching, robots TTL), `public_html/media/.htaccess` (deny script execution, sandbox CSP), `DEPLOY_CPANEL.md`, `docs/SHARED_HOST_RECOVERY.md`, `docs/MAIL_DELIVERABILITY_ACCEPTANCE.md`.

**Expected but not present in the repository (verified absence):** a scheduled-job definition for `purge_due_customer_deletions.php` (no cron/plist/systemd unit anywhere); `vendor/` (must be produced by `composer install`); `config/env.local.json`; production `public_html/robots.txt` (generated); `.env` (not used — config is JSON); any web-server config for TLS/HSTS beyond PHP headers. All are documented as deployment responsibilities rather than invented here.

---

# Q. Error Handling (actual behaviour)

- **Uncaught exceptions/fatals:** `ErrorHandler` logs (message hashed, first 30 frames) and emits a minimal HTML 500 with a request ID; CLI is skipped.
- **PHP warnings/notices:** logged as hashed "PHP runtime error" entries and **swallowed** (`return true`) — they never alter the response.
- **Validation errors:** controllers convert service error arrays into `Session::flash('error', …)` and redirect (POST/redirect/GET); the UI shows `b-alert--error`.
- **Auth failures:** deliberately generic ("The email or password is incorrect.", "Invalid staff email or password."); account enumeration is avoided in password reset (`issuePasswordResetOtp` always returns ok) and in deletion-related sign-in paths.
- **DB errors:** `PDO::ERRMODE_EXCEPTION`; services that must not fail partially catch `Throwable`, roll back, log via `error_log`, and return typed errors with "no partial change" semantics (onboarding, lifecycle, QC, media, appeals, privacy resolution).
- **Mail failures:** never throw (`Mailer` catches PHPMailer + Throwable); OTP issuance fails in production; security/review mail is best-effort and audited as `SENT|FAILED`.
- **Analytics failures:** deliberately swallowed (non-blocking counters/logs).
- **External identity failures:** typed errors, no session change.
- **Rate limiter failures:** fail closed (deny).
- **Cache failures:** `Cache` uses `@`-suppressed I/O; a write failure means the next request recomputes; a manifest read failure resets to epoch 1.
- **Production preflight failure:** global 503 plain-text (fail closed) — see §S-1.
- **No retry logic exists anywhere** (mail, DB, external calls).

---

# R. Dependency Graph (critical relationships)

```
index.php
├── Core\Config ──────────────► config/env.json, env.local.json, getenv()
├── Core\SecurityHeaders
├── Core\Logger ──────────────► Monolog
├── Core\ErrorHandler ────────► Logger
├── Core\ProductionGuard ─────► Database ──► staff_users
├── Core\LiveReload ──────────► storage/cache/_opcache_mtime.json
├── Core\Session ─────────────► Config, Csrf
├── Core\Router ──────────────► config/routes.php, Services\StaffAccessPolicy
│                                  └── Services\StaffAuthService ──► StaffRepository, AuditService,
│                                      AccountSessionService, StaffTwoFactorService ──► robthree
└── Controllers (30)
     ├── DiscoveryService ──► 7 repositories + GateRepository + AnalyticsRepository
     ├── CustomerAuthService ──► CustomerRepository, AccountSessionService, AuditService,
     │                            CustomerPasswordPolicy, CustomerLifecycleMailer, CustomerSecurityMailer,
     │                            EmailTemplateService, Mailer
     ├── CustomerRegistrationService ──► CustomerRepository, CustomerPasswordPolicy, RateLimiter, Mailer
     ├── GoogleIdentityService ──► google/apiclient, Config
     ├── GoogleBrowserHandoffService ──► GoogleAuthBridgeRepository, RateLimiter
     ├── TelegramInitDataVerifier ──► tg/tgwebvalid, Config
     ├── ListingOnboardingService ──► Database, AuditService, Cache
     ├── ListingOpsService ──► BusinessRepository, BranchRepository, PermissionRepository,
     │                          StaffRepository, PublicationGate, QcReviewPolicy, AuditService
     ├── ListingLifecycleService ──► BranchRepository, ListingLifecyclePolicy, AuditService, Cache
     ├── MediaLifecycleService ──► MediaUploadService(GD/finfo), MediaRepository, PermissionRepository
     ├── ModerationService / ReviewAppealService ──► ReviewRepository, ReviewAppealRepository,
     │                                              StaffRepository, ReviewNotificationService, AuditService
     ├── CampaignService ──► SponsorshipRepository, BranchRepository, GateRepository,
     │                       SponsorshipPolicy, StaffCampaignMailer, AuditService
     ├── ConfigurationService ──► Config (reload) + Cache (flush) + storage/config-update.lock
     ├── EmailTemplateService ──► HTMLPurifier, EmailTemplateCatalog, Database
     └── Views ──► View, Csrf, SecurityHeaders::nonce, Config, Session
```

**Coupling hotspots (high fan-in):** `Core\Database` (every repository), `Core\Cache` (11 call sites), `Services\AuditService` (12 services/controllers), `Services\CustomerAuthService` (all customer controllers + every public controller for saved-state), `Services\StaffAuthService` (all staff controllers + `StaffAccessPolicy` + `Router`), `View` (all templates), `Config` (30+ files).

**Circular dependency check:** none found among namespaces. `Router → StaffAccessPolicy → StaffAuthService → AccountSessionService → Repositories` is acyclic. Services reference `Core\Cache` and `Core\Database` only.

---

# S. Potential Problems (documented, not fixed)

### S-1 Production preflight does a live DB read on **every** request and applies password verification
`public_html/index.php:41-50` calls `Config::productionProblems()` then `ProductionGuard::problems()`; the latter queries `staff_users` and calls `password_verify('password', $hash)` and `password_verify('BulbulaStaff2026!', $hash)` for **each active staff row** (`ProductionGuard::isKnownPilotPassword`). With bcrypt cost 10, that is ~50–100 ms per hash, i.e. **N × up to 2 bcrypt verifications per HTTP request in production**, and any DB hiccup converts to a site-wide 503 (the exact failure class of the 2026-10-16 incident that this branch's HEAD commit addresses). **FACT (code path) / INFERENCE (magnitude).** Recommend verification with a profiler before any change; documenting only.

### S-2 Dev "preview" staff authentication bypass
`StaffAuthService::currentStaff()`: with `previewFeaturesEnabled()` (env ≠ production **and** `app.preview_features`) and `security.require_staff_login=false` and no `staff_logged_out` flag, an unauthenticated visitor to `/staff` is treated as staff `preview_staff_id` (default **1**, seeded ADMINISTRATOR). `DashboardController::index` additionally honours `?switch_staff=1|2` (a GET state change, no CSRF) and `layouts/staff.php` renders a role-switch control. **FACT.** Mitigated in production by `Config::productionProblems()` requiring `require_staff_login` true and env `production`; risk exists whenever `app.env` is not exactly `production` on a public host.

### S-3 Public analytics beacon is unauthenticated, un-CSRF'd, and accepts a client-supplied campaign id
`POST /b/{business}/{branch}/act` (`BranchProfileController::recordAction`) has no CSRF check (intentional for `navigator.sendBeacon`), takes `action_type` from the body, takes `campaign_id` from the body, and — because it calls `getBranchProfilePayload()` to resolve the branch — **increments `profile_views` on every beacon** in addition to the intended action metric. Consequences: profile-view counters are inflated by design of the call path (e.g. each call/map/share click is also counted as a view), and click metrics can be attributed to any *currently active* campaign id. `SponsorshipRepository::incrementMetric` re-validates the campaign is ACTIVE and in-window, which limits but does not remove the issue. **FACT (mechanism) / POTENTIAL CONCERN (impact).**

### S-4 Concurrency guard for duplicate listing creation is MySQL-only
`ListingOnboardingService::onboard()` takes `SELECT GET_LOCK('bulbula_listing_onboarding', 5)` **only** when the driver is `mysql` (lines 28–33) and releases it in `finally`. On SQLite (dev/CI/preview) there is no serialisation; the duplicate check (`findDuplicate`, normalised name+area+address) runs inside a transaction, so a race can still create two near-identical businesses. Also, the duplicate check is advisory: no UNIQUE index enforces the "normalised fingerprint", and `findDuplicate` is a heuristic (`%`-match). Production is protected by the named lock, so impact is limited to dev/preview and to non-identical-but-duplicate submissions. **FACT (code) / POTENTIAL CONCERN (data hygiene).** *(Related verified non-issue: the SQL in `BranchRepository::updateStatusAndVerification()` uses distinct placeholders `:verified`, `:verified_flag`, `:verified_flag_2`, so no duplicate-named-parameter problem exists with `EMULATE_PREPARES=false`.)*

### S-5 Active-account state that lies: `totp_enabled = 1` with no secret
`StaffRepository::createStaff()` inserts `totp_enabled = 1, totp_secret_enc NULL`. `StaffAuthService::authenticate()` treats "no encrypted secret" as enrollment-required (correct), and the staff layout renders "2FA protected" for these accounts (`layouts/staff.php`). The state is intentional per `docs/STAFF_ENROLLMENT_AVAILABILITY_FIX_2026-10-16.md` but is semantically inverted. **FACT.**

### S-6 Inconsistent staff password policy
`StaffUserController::create` and `resetPassword` accept **≥8 characters, no composition rules**; `StaffAuthService::changePassword` requires **12–128 with upper+lower+digit**. Admins can therefore create weaker credentials than users may choose. **FACT.**

### S-7 Gate D-39 default polarity differs between readers
`DiscoveryService` calls `GateRepository::isEnabled('D_39_PAID_CAMPAIGNS_ENABLED', true)`; `CampaignService` and `CampaignController` call it with `false`. With a populated `system_gates` row they agree; if the row is missing and config is absent, discovery would show campaigns while approval stays blocked. **FACT (code) / low current risk** (`config/env.json:gates.D_39 = false`).

### S-8 Gate D-40 is presentational only
`D_40_LAUNCH_AREA_BOUNDARY` is seeded, displayed, and toggleable, and `areas.is_launch_area` is written by the location editor — but **no query filters by `is_launch_area`** and `app.default_launch_area_slug` is never read. Publication consequently is not actually restricted to the launch geography. **FACT (absence proven by repository-wide grep).**

### S-9 Silent MySQL→SQLite fallback outside production
`Database::connection()` catches `PDOException` and, when `app.env !== 'production'`, opens SQLite instead. On staging this can silently serve a *different* dataset than the configured database, masking configuration errors during acceptance testing. Also, the SQLite file is auto-created from `database/init_sqlite.php` if missing (see S-10). **FACT.**

### S-10 `database/init_sqlite.php` is reachable from a web request and is destructive
The script `unlink()`s the SQLite file and rebuilds it. It has **no `PHP_SAPI === 'cli'` guard** (unlike `migrate.php` and `purge_due_customer_deletions.php`), and `Database::connection()` may `require` it when the configured SQLite file is absent. Any future refactor that omits a guard on a public host could allow an unauthenticated destructive rebuild. **FACT (code) / POTENTIAL CONCERN.**

### S-11 Static `robots.txt` shadows the routed `/robots.txt`
When `database/generate_robots.php` has produced `public_html/robots.txt`, both `.htaccess` (line 13-14) and `router.php` (line 9-11) serve the static file, so `Public\PolicyPageController::robots` becomes unreachable. This is documented as intended (`docs/SHARED_HOST_RECOVERY.md`), but the two sources can drift (e.g. after changing `app.url`). **FACT.**

### S-12 Rate limits are keyed to `REMOTE_ADDR` only
`Request::clientIpHash()` and every limiter bucket use `REMOTE_ADDR`; no `X-Forwarded-For`/`CF-Connecting-IP` handling exists anywhere. Behind Cloudflare/Apache-proxy the address is the proxy's, so **all visitors share one bucket** (effective denial of OTP/staff login/report submission once the limit is reached). **FACT (code) / POTENTIAL CONCERN (deployment-dependent).**

### S-13 No per-IP limiter on OTP *verification*
`verifyEmailOtp`, `verifyPurposeOtp`, `verifyPasswordResetOtp`, `verifySensitiveActionOtp` rely on the per-token attempt counter (5) and the generic error message; there is no IP/session limiter on the verify endpoints (only on `issueEmailOtp`). Because a new token can be issued 5×/10 min, brute-force space is 6 digits × 5 attempts × 5 token issues per 10 minutes — low but not formally bounded per IP. **INFERENCE / POTENTIAL CONCERN.**

### S-14 Non-atomic metric increments (lost updates, silently swallowed)
`AnalyticsRepository::incrementBranchAction()` and `SponsorshipRepository::incrementMetric()` both do read-then-INSERT/UPDATE (no upsert, no transaction) and wrap everything in `catch (\Throwable) { /* non-blocking */ }` — verified in both files. Concurrent requests can therefore drop increments (or the INSERT can fail on the composite PK `(campaign_id, metric_date, surface)` / `(branch_id, metric_date, surface)` and be silently discarded). Consequence: sponsorship impressions/clicks and branch action counters are **approximate**, and a billing decision based on them would be unsound. No 500 is possible (exceptions swallowed). **FACT (code) / INFERENCE (magnitude).**

### S-15 Enum values with no writer
`businesses.lifecycle_status` `PROSPECT`/`ARCHIVED`, `customers.account_status` `SUSPENDED`, `sponsorship_campaigns.status` `DRAFT`/`APPROVED_SCHEDULED`/`COMPLETED`, and `public_reports.workflow_status` `IN_REVIEW` (only `OPEN`, `ESCALATED_LEGAL`? — `resolve` accepts any posted string) are declared in the schema but **no code path writes them** (verified by reading all writers). `ReportQueueController::resolve` accepts an arbitrary `workflow_status` string from the form and passes it straight to `UPDATE`, so invalid values are not rejected at the service layer. **FACT.**

### S-16 Dead / unused code (static analysis, not runtime-proof)
| Symbol | Evidence | Classification |
|---|---|---|
| `CustomerRepository::createWithPassword()` | no caller in `src/`, tests, or database scripts | VERIFIED UNUSED (static) |
| `SponsorshipRepository::createDraftCampaign()` | campaign creation is inlined in `CampaignController::create` | VERIFIED UNUSED; also **duplicated logic** |
| `BusinessRepository::create()` (and thus `syncSecondaryCategories()`'s only caller) | `findPotentialDuplicates`, `create` have no callers | VERIFIED UNUSED |
| `StaffRepository::listActiveStaff()` | no caller | VERIFIED UNUSED |
| `Config` key `app.default_launch_area_slug` | no reader | VERIFIED UNUSED |
| `MediaUploadService::deleteProcessed/restoreQuarantine/purgeQuarantine` | used by `MediaLifecycleService` | USED |
| `OpeningHours::formattedWeeklyTable()` | used in `DiscoveryService` | USED |

### S-17 Cache tag `businesses` is invalidated but never used as a cache tag
`ListingLifecycleService`, `MediaLifecycleService`, `ListingOnboardingService`, `ReferenceDataService` invalidate `['…','businesses',…]`, but every `Cache::remember()` tag list contains only `branches|categories|areas|reviews|campaigns|gates`. The `businesses` tag is therefore a no-op (harmless, but misleading). **FACT.**

### S-18 Unbounded table/file growth; only one retention job exists
No cleanup for `customer_otp_tokens` (expired/unconsumed), `search_query_logs`, `branch_daily_analytics`, `audit_logs`, `storage/rate_limits/*.json`, `storage/media_quarantine/*`. The only CLI retention job is `purge_due_customer_deletions.php`. `GoogleAuthBridgeRepository::purgeOld()` runs only when a new handoff starts. **FACT.**

### S-19 Email-editor data script has no CSP nonce
`src/Views/staff/email-templates.php:22` emits `<script id="email-template-data" type="application/json">` without a nonce while `SecurityHeaders` sets a nonce-based `script-src` with no `'unsafe-inline'`. Non-executable JSON script blocks are not blocked by Chromium/Firefox in practice, but this is exactly the kind of tag that breaks under stricter CSP implementations. **POTENTIAL CONCERN — REQUIRES VERIFICATION.**

### S-20 Search LIKE patterns do not escape user wildcards
`BranchRepository::searchOrganic()` builds `'%' . $qNorm . '%'` bound as parameters (no SQL injection), but `%`/`_` inside the user's query act as wildcards, so a query of `%` matches everything. Low impact (public read), but worth knowing. **FACT.**

### S-21 `storage/media_quarantine` is not git-ignored
`.gitignore` ignores `public_html/media/branches/` but not `storage/media_quarantine/` (which holds *moved* images during replacement/removal, briefly containing customer-licensed photos). `storage/permissions_private/*` is likewise not ignored (only a `.gitkeep` exists). **FACT.**

### S-22 One-request double session realm limitation
`Session::startForPath()` starts exactly one realm per request based on the path prefix; there is no way for a staff session to also see customer state in the same request (not currently needed). `Session::enforceLifecycle()` calls `regenerate(false)` (ID rotation without CSRF rotation) every 15 minutes, so a CSRF token can outlive multiple ID rotations until session end. **FACT / minor.**

### S-23 Concurrency gap in Google/OTP account creation
`CustomerRepository::findOrCreateByEmail()` is read-then-insert without a transaction or unique-violation catch; two simultaneous first-time Google/OTP sign-ins for the same new email can produce a duplicate-key `PDOException` → generic 500 page. Registration handles this explicitly (`SQLSTATE 23000`), which shows the project is aware of the pattern. **INFERENCE / POTENTIAL CONCERN.**

### S-24 Security posture notes (verified, not necessarily defects)
- CSP allows `style-src 'unsafe-inline'` (needed by inline styles in views/templates) and third-party script origins `accounts.google.com`, `telegram.org`.
- `frame-ancestors` allows `*.telegram.org` (required for Mini App embedding) — Telegram can therefore frame the authenticated site; sessions are `SameSite=Lax` for customers, `Strict` for staff.
- HSTS and `upgrade-insecure-requests` are only emitted when `app.env === 'production'`.
- Preview/dev features print OTPs and secrets to the UI (by design) and are blocked by the production preflight.

---

# T. Unknowns (cannot be established from this repository)

1. **Runtime PHP version actually deployed**, MySQL/MariaDB exact version, and whether OPcache is enabled with `validate_timestamps=0` — only the *assumed* CI matrix and README claim exist.
2. **Whether the seeded staff credentials (`BulbulaStaff2026!`) exist in the live production database** (the seed is a pilot fixture; `ProductionGuard` would 503).
3. **Whether any cron/scheduler executes `database/purge_due_customer_deletions.php`** — no definition in the repo (documented as an operational duty at most).
4. **Real Telegram Mini App behaviour on devices** (`docs/MANUAL_ACCESSIBILITY_TELEGRAM_ACCEPTANCE.md` lists this as manually verified by humans; no automated proof in the repo).
5. **Actual mail deliverability (SPF/DKIM/DMARC), inbox placement, and bounce handling** — only transport-acceptance is implemented and documented as non-proof.
6. **Existence/behaviour of Cloudflare or another reverse proxy** in front of the app (matters for S-12 and robots caching).
7. **Whether the `.htaccess` rules are honoured** by the real host (LiteSpeed vs Apache, `AllowOverride`, mod_headers availability).
8. **Legal/consent text correctness** of the policy pages (product/legal decision, not code).
9. **Data in production tables** (counts, real permissions evidence files, media files) — the committed SQLite file is a pilot fixture only.
10. **Whether CI is green on the current commit** (cannot run PHP in this sandbox; no PHP binary available).
11. **Any admin/ops tooling outside the repo** (backups, monitoring, log shipping) referenced only narratively.
12. **Why `SUSPENDED`/`PROSPECT`/`ARCHIVED`/`COMPLETED` states exist** — no writer and no documentation explains future intent beyond the enum comments.

---

# U. Documentation / Implementation Mismatches

| # | Document claim | Code reality | Verdict |
|---|---|---|---|
| U-1 | `README.md`: "**Password-free** access: Google Auth + Email OTP" and route comments "Password-free Customer Authentication" | Full password registration/login/recovery/change exists (`/auth/register`, `/auth/password/login`, `/auth/forgot-password`, `/account/password`, Argon2id) | **DOCUMENTATION / IMPLEMENTATION MISMATCH** — also acknowledged as a scope deviation in `docs/V1_COMPLETION_AUDIT_2026-10-15.md` |
| U-2 | `config/routes.php` header: "Maps all **40** V1 capabilities" | 116 routes across C-01…C-40 plus extra account/security routes | Cosmetic mismatch |
| U-3 | `config/routes.php` comment "3. STAFF INTERNAL OPERATIONS CONSOLE (… Gate D-45)" implies the whole console is MFA-protected | True for real logins, but in preview mode `/staff` is reachable unauthenticated (S-2) | Accurate for production; misleading for dev |
| U-4 | `Domain\ValueObjects\OpeningHours` docblock cites "Gate **D-04**" and `branches.opening_hours_json` cites D-04/D-44 | No D-04/D-44 gate rows, readers, or toggles exist; `system_gates` seeds only D-31/D-39/D-40/D-45 | DOCUMENTATION MISMATCH (naming only) |
| U-5 | `layouts/staff.php` shows "2FA protected" next to every staff identity | Accounts created by `StaffRepository::createStaff` have `totp_enabled=1` with **no secret** until first enrollment (S-5) | Misleading label |
| U-6 | `core/surface-adapter.js` docblock: "Telegram launch data is capability context only and is never Customer identity" | Confirmed in code: identity only after server-side verification **and** an explicit one-to-one link | Consistent (good) |
| U-7 | `docs/V1_COMPLETION_AUDIT` says C-40 is "launch-gated" and asks for fabricated permission contact data to be removed | Seed data uses realistic representative names/phones; nothing marks them as synthetic in the fixture | Risk noted by the project itself; **not** a code contradiction |
| U-8 | `README` "Zero-restart architecture: live config + generation-tagged file cache" | Verified: `ConfigurationService` + `Cache::flushAll`, `?__flush=` hook, `LiveReload` | Consistent |
| U-9 | `ENGINEERING_RULES.md`: "`vendor/` … must not be committed" | `vendor/` absent, `.gitignore` lists it | Consistent |
| U-10 | `docs/STAFF_ENROLLMENT_AVAILABILITY_FIX_2026-10-16.md` describes the current guard behaviour | Matches `ProductionGuard::problems()` exactly (no fatal for pending enrollment) | Consistent |
| U-11 | `routes.php` comment on `/staff/reports/{id}/resolve`: "Resolve / **Escalate** report" | The controller passes any posted `workflow_status` through; there is no escalation-specific logic or validation | Partially accurate |
| U-12 | `Public\PolicyPageController` accepts `editorial`/`verification`/`reviews`/`sponsorship`/`sponsored`/`privacy`/`terms` slugs | All render the same `public/policy.php` template driven by `policySlug` (single 143-line template) | Consistent, but each policy is a section of one template, not separate documents |

---

# V. Change Impact Map (for any future modification)

| If you change… | Re-verify at minimum |
|---|---|
| `Core\Session` / cookie names / lifetimes | Staff + customer login, CSRF, `/staff` isolation, account_sessions revocation, `tests/Unit/SessionSecurityTest.php`, `tests/e2e_flows.sh` |
| `Core\Router` / `config/routes.php` | Staff access-policy invariant (constructor throws), all 116 route reachability, `tests/verify_v1_all.php`, `layouts` nav links |
| `Csrf` / flash conventions | Every POST controller and every `<form>` in `src/Views/**` (only GET forms and the beacon may omit `_csrf`) |
| `Core\Config` / `ConfigurationService` / `env.json` keys | `productionProblems()` policy, `ConfigurationService::ALLOWED` + per-section validators, settings view, `tests/Unit/ConfigSecurityTest.php`, `ConfigurationServiceTest.php`, production preflight shell test |
| `ProductionGuard` / `index.php` preflight | Whole-site availability, `ProductionGuardEnrollmentTest.php`, `tests/production_preflight.sh` |
| `Core\Database` (driver, prepares, fallback) | Both CI jobs (SQLite + MariaDB), `MigrationRunnerTest.php`, every repository, S-4/S-9 implications |
| `Cache` keys/tags or `invalidateTags` usage | Public discovery freshness, staff writes, `Cache` manifest semantics (global epoch vs tag epoch), gate toggles (tag `gates` + `campaigns`) |
| `PublicationGate` / `QcReviewPolicy` / `ListingOpsService` | The hard publication invariant, `tests/Unit/QcReviewPolicyTest.php`, verification view, both CI parity jobs |
| `ListingLifecyclePolicy` / `ListingLifecycleService` | Transition table, `ListingLifecyclePolicyTest.php`, re-QC cascade, business status derivation, audit codes |
| `ReviewPolicy` / `ReviewRepository` / `ModerationService` | Rating aggregates, active-review uniqueness (generated column), edit window, moderation/appeal flows, `ReviewPolicyTest.php`, mailers |
| `ReviewAppealService` | Independent-admin rule, uniqueness-on-overturn rule, notification events, admin-only routes |
| `CustomerAuthService` / `CustomerRegistrationService` / `CustomerPasswordPolicy` | All customer surfaces, OTP purposes, deletion grace, device sessions, audit codes, `CustomerRegistrationTest.php`, `AuthenticationAdapterTest.php`, Telegram pause semantics |
| `StaffAuthService` / `StaffAccessPolicy` / `StaffTwoFactorService` | Every `/staff` route, MFA enrollment/reset, RBAC, preview bypass, `StaffAuthorizationPolicyTest.php`, `StaffTwoFactorServiceTest.php` |
| `GoogleIdentityService` / bridge service | Login page + bridge pages (nonces), handoff E2E script, CSP origins |
| `TelegramInitDataVerifier` / `TelegramAuthController` | Mini App linking, `tests/telegram_link_flow.sh`, `TelegramInitDataVerifierTest.php`, CSP `frame-ancestors` |
| `Mailer` / any mailer service / `EmailTemplateService` | All transactional mail, fallback rendering, catalogue keys, HTMLPurifier policy, `EmailTemplateServiceTest.php`, `CustomerReviewMailerTest.php`, `StaffCampaignMailerTest.php` |
| `MediaUploadService` / `MediaLifecycleService` | Quarantine semantics, permission linkage, `.htaccess` in `media/`, `MediaUploadServiceTest.php`, S-21 |
| `schema_v1_mysql.sql` / a new migration | SQLite fixture parity (`init_sqlite.php`), migration checksum rules (never edit an applied migration), both CI jobs, seed SQL, `MigrationRunnerTest.php` |
| Any view/layout | CSP nonce usage, asset `View::asset()` hashing, flash rendering order, accessibility acceptance doc, `launch_assurance.php`, `security_headers.sh` |
| Any public discovery SQL | Organic/campaign separation (C-16), `publication_status` filters, cache keys/tags, sitemap/robots output, analytics logging |

---

# W. Completeness Check & Analysis Queue

**Analysed in full (file read, not skimmed):** all 17 `src/Core`; all 30 `src/Controllers`; all 31 `src/Services`; all 19 `src/Repositories`; all 11 `src/Domain`; both `src/Database`; `src/Contracts`, `src/Infrastructure`; `public_html/index.php`, `router.php`, `.htaccess`, `media/.htaccess`; `config/routes.php`, `env.json`, `env.local.example.json`; `database/schema_v1_mysql.sql` (all 25 tables), all 9 migrations, `migrate.php`, `init_sqlite.php` (schema + seed sections), `purge_due_customer_deletions.php`, `seed_v1_pilot.sql` (head); `composer.json`, `package.json`, `phpstan.neon`, `phpunit.xml`, `.gitignore`, CI workflow; `README`, `ENGINEERING_RULES`, `DEPLOY_CPANEL` (headers), `AUDIT_2026-10-14`, `docs/V1_COMPLETION_AUDIT_2026-10-15`, `docs/STAFF_ENROLLMENT_AVAILABILITY_FIX_2026-10-16`, `docs/SHARED_HOST_RECOVERY`; both layouts; representative public/customer/staff views and all in-repo JS modules consumed by the layouts.

**Analysed structurally (enumerated, cross-referenced, not line-by-line):** every remaining `src/Views/**` template (all forms cross-checked for `_csrf` presence and POST targets against the route registry); all 21 `tests/Unit` (enumerated + representative bodies); E2E shell scripts (enumerated and their assertions summarised from their headers/uses); CSS files (existence/role only — no behavioural logic); the 25 image assets and third-party licence files.

| Checklist item | Status |
|---|---|
| Repository structure / inventory | ✅ (328 files enumerated) |
| Technology stack | ✅ verified from manifests + imports + code |
| Entry points | ✅ |
| Architecture layers | ✅ |
| Modules / important files | ✅ |
| Functions / classes / components | ✅ for all services, repositories, controllers, domain policies; views by responsibility |
| Routes / middleware / authz | ✅ 116 routes mapped; central policy verified |
| Database / models / migrations / seeds | ✅ |
| Auth / authz flows | ✅ |
| State management | ✅ (session keys enumerated) |
| Business rules / status machines | ✅ |
| Error handling | ✅ |
| External integrations | ✅ |
| Configuration / env dependencies | ✅ incl. expected-but-absent |
| Background jobs / scheduled tasks / webhooks | ✅ (only 3 CLI scripts; no cron definition, no webhooks) |
| File/storage operations | ✅ (media pipeline, quarantine, cache, logs, sessions, rate limits) |
| Data / control flows | ✅ |
| Security boundaries | ✅ with labelled concerns |
| Inconsistencies | ✅ §S, §U |
| Unknowns | ✅ §T |

**ANALYSIS COMPLETE WITH DOCUMENTED UNKNOWNS.** Nothing was skipped silently; §T lists precisely what cannot be established from the source, and §S/§U list every inconsistency found (with evidence), unfixed by instruction.

---

# X. Rule 37 Readiness (for any future change request)

Per `ENGINEERING_RULES.md` and the analysis protocol, the sequence for any future modification is:

1. Identify the exact feature and map it to §I (route) → §E/§G (controller/service) → §H (tables) → §M (workflow).
2. Enumeration of every affected file is possible directly from §F + the dependency graph in §R.
3. Use §V to determine regression surface *before* editing.
4. Preserve the invariants proven here: the publication gate, the unique active-review slot, CSRF-on-mutation, per-realm sessions, append-only audit, hostile-input handling in media/email templates, and the D-45 MFA requirement.
5. Make the smallest safe change; do not restructure the plain-PHP architecture, the JSON config model, or the file-cache model — they are deliberate constraints of the project (`ENGINEERING_RULES.md`, locked 2026-10-14).

---

*End of report. No source, schema, configuration, route, test, or UI file was modified during this analysis; the only added file is this document.*
