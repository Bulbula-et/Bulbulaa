# Bulbula.et — System Archaeology & Complete Codebase Understanding

**Report date:** 2026-11-30 (Africa/Addis_Ababa)
**Repository:** `Bulbula-et/Bulbulaa`
**Branch analysed:** `arena/93e36eaf-bulbulaa`, whose tip is `d665462` (29 commits on top of the session base `0e7690c`). `main` sits at `a4ddea2`; the branch carries the same tree as `main` plus this document.
**Phase:** *Understanding only.* No production code, schema, route, configuration, test or UI file was modified while producing this report. The only artifact is this document.
**Supersedes:** `docs/SYSTEM_ARCHAEOLOGY_2026-11-29.md`, which described the codebase at commit `0e7690c` — before the catalogue was converted into a broker-listing marketplace and before the media, taxonomy-image and diagnostics work. That report is now factually wrong in several places (see §U).

**Labels used throughout**

| Label | Meaning |
|---|---|
| **FACT** | Directly verified in this repository, at the cited path/symbol. |
| **INFERENCE** | Strongly supported by several source references, not proven end-to-end (needs a live PHP/MySQL/browser run). |
| **UNKNOWN** | Not establishable from the repository. |
| **POTENTIAL CONCERN** | Plausible defect or risk visible in code; not demonstrated to be exploitable or broken. |
| **DOC MISMATCH** | Documentation asserts behaviour the code does not implement (or the reverse). Code wins. |

---

# A. Executive System Summary

Bulbula.et is a **server-rendered, framework-free PHP 8.2+ application** serving three distinct audiences from one codebase and one database:

1. **Public discovery** — home page, free-text search with alias-aware suggestions, two-level category catalogue, area catalogue, category×area pages, nearby discovery, listing (branch) profiles, public correction/problem reports, policy pages, dynamic `robots.txt`/sitemap. *(FACT — `src/Controllers/Public/*`.)*
2. **Customer accounts** — password sign-in, email one-time codes, Google Identity, Telegram Mini App linking, saved listings, reviews with moderation and appeals, account/session management, data export, 30-day self-service deletion, email change. *(FACT — `src/Controllers/Customer/*`, `src/Services/Customer*`, `AccountSessionService`, `GoogleIdentityService`, `TelegramInitDataVerifier`.)*
3. **Staff Operations Console** (`/staff`, 57 routes) — password + RFC 6238 TOTP, OPERATOR/ADMINISTRATOR roles, listing onboarding, QC verification and publication, listing lifecycle and inventory closure, multi-photo media, taxonomy/area reference data including category cover images, review moderation, appeal decisions, report triage, sponsorship campaigns (approval gated), first-party analytics, append-only audit log, privacy requests, staff/RBAC administration, versioned email templates, zero-restart configuration and cache control. *(FACT — `config/routes.php` lines 60–145; `src/Controllers/Staff/*`.)*

**The product's central invariant (FACT).** A listing becomes publicly visible only when **all** of the following hold:

- an active `GRANTED` row exists in `business_permissions` for its business (`ListingOpsService::performQcAndPublish()`),
- the latest `verification_reviews` row has `outcome = 'PASSED'` (`PublicationGate::evaluate()`),
- at least one active `media_assets` row exists for the branch (`ListingOpsService::performQcAndPublish()` — new in the marketplace work),
- `branches.publication_status = 'PUBLISHED'`, `availability_status ∈ {AVAILABLE, RESERVED}`, and `expires_at` is null or future (`BranchRepository::activeListingSql()`).

**If the live site answers with plain text —** *"Bulbula.et is temporarily unavailable while secure production configuration is completed."* — the request never reached the router. That string comes from `public_html/index.php:48`, i.e. `Config::productionProblems()` or `ProductionGuard::problems()` returned a non-empty list. The reasons are logged under `Production configuration blocked` and are, exhaustively: app secret shorter than 32 chars or containing `change_this`/`development`; `security.require_staff_login` false; `gates.D_45_STAFF_2FA_REQUIRED` false; `app.debug` true; `app.preview_features` true; `database.driver` not `mysql`; no active Staff administrator; or **an active staff account whose password is `password` or `BulbulaStaff2026!`** (S-23). *(FACT — both guards read in full.)*

**Security-critical findings at a glance (all FACT):** a dev-mode staff password backdoor that **permanently rewrites the stored hash** (§S-23, CRITICAL); a development OTP preview that prints working sign-in codes on screen whenever the host is not in production (§S-18); three readiness gates that do nothing and one that reads a different source than its switch writes (§S-17); an unauthenticated analytics endpoint that can inflate any live sponsorship campaign (§S-20); and a migration file that stops the CLI migrator from loading at all (§S-0).

**Scale (FACT, counted at HEAD):** 168 PHP files in `src/` (18,419 lines); 121 routes (46 GET / 75 POST, 57 under `/staff`); 30 controllers; 32 services; 20 repositories; 17 core classes; 16 domain classes; 49 PHP templates; 25 JS + 23 CSS files; 26 baseline tables plus 5 created only by migrations; 13 migrations; 46 foreign keys; 22 PHPUnit test classes plus shell/JS harnesses.

---

# B. Technology Stack (verified)

| Area | What is actually used | Evidence |
|---|---|---|
| Language / runtime | PHP `^8.2`; CI matrix 8.2, 8.3, 8.4 | `composer.json`, `.github/workflows/ci.yml` |
| Framework | **None.** Hand-written front controller, regex router, PSR-4 autoloader | `public_html/index.php`, `src/Core/Router.php`, `src/Core/Autoloader.php` |
| Database | MySQL 8 / MariaDB 10.6+ **or** SQLite 3 through one PDO path | `src/Core/Database.php`, `database/schema_v1_mysql.sql`, migrations branch on `$driver` |
| ORM | **None.** Repositories build SQL strings with bound parameters | `src/Repositories/*` |
| Auth libraries | `robthree/twofactorauth` (TOTP), `google/apiclient` (ID token), `tg/tgwebvalid` (Telegram `initData`) | `composer.json`; `StaffTwoFactorService`, `GoogleIdentityService` |
| Mail | `phpmailer/phpmailer` behind `Contracts\MailTransport` → `Infrastructure\PhpMailerTransport` | `src/Core/Mailer.php`, `src/Contracts/MailTransport.php` |
| HTML sanitising | `ezyang/htmlpurifier` | `composer.json` |
| Logging | `monolog/monolog` 3 (JSON to rotating file) | `src/Core/Logger.php` |
| Front-end | Server-rendered PHP templates + vanilla JS modules; no SPA, no bundler at runtime | `src/Views/*`, `public_html/assets/js/*` |
| Build-time JS | `esbuild` producing `password-strength.js` and `email-editor.js` (grapesjs) | `package.json`, `assets-src/` |
| Styling | Hand-written CSS with custom properties; per-surface stylesheets | `public_html/assets/css/*` |
| Caching | File cache with tag manifest, TTL, generation counter | `src/Core/Cache.php` |
| Sessions | Native PHP files in `storage/sessions`, two isolated cookie realms | `src/Core/Session.php` |
| Testing | PHPUnit 11.5 (unit/security), PHPStan level 2, shell concurrency and E2E scripts | `phpunit.xml`, `phpstan.neon`, `tests/` |
| Deployment | Shared hosting (Apache/LiteSpeed) + `.htaccess`; cPanel guide | `public_html/.htaccess`, `DEPLOY_CPANEL.md` |
| Queue / cron / websockets | **None in the repository** | no worker, queue or crontab file exists |

---

# C. Repository Architecture

```
public_html/            single front controller + .htaccess + assets/ + media/ (gitignored uploads)
config/                 routes.php (121 routes), env.json (non-secret defaults), env.local.json (gitignored)
src/
  Core/                 infrastructure: Database, Router, Request, Response, Session, Csrf, Cache, Config,
                        View, Logger, ErrorHandler, Mailer, RateLimiter, SecurityHeaders, ProductionGuard,
                        LiveReload, Autoloader
  Domain/               Enums (8), Policies (6), ValueObjects (2): pure decision logic, no I/O except Config
  Services/             32 orchestration/business services
  Repositories/         20 SQL data-access classes
  Controllers/          Public (8), Customer (5), Staff (17)
  Views/                layouts + public + customer + staff templates (49 PHP files)
  Database/             Migration interface + MigrationRunner
  Contracts/, Infrastructure/   mail transport seam + PHPMailer adapter
database/               schema_v1_mysql.sql, migrations/ (13), seeds/, patches/ (SQL for hosts without CLI),
                        migrate.php, init_sqlite.php, generate_robots.php, purge_due_customer_deletions.php,
                        reset_legacy_prototype.sql
storage/                cache/ logs/ sessions/ rate_limits/ permissions_private/ bulbula_v1.sqlite
tools/                  healthcheck.php, log_lookup.php, create_staff.php, reset_catalogue.php
tests/                  Unit/ (22 classes), bootstrap, phpstan-bootstrap, shell E2E/rehearsal scripts
docs/, *.md             design and audit narrative (secondary evidence only — see §U)
```

---

# D. Application Architecture & Request Lifecycle

**Bootstrap order (FACT — `public_html/index.php`):**
autoload → `Config::load(config/env.json)` (+ optional `env.local.json`) → `SecurityHeaders::apply()` → `Logger::initialize(X-Request-ID | random)` → `ErrorHandler::register()` → fail-closed production guard (`Config::productionProblems()` ∪ `ProductionGuard::problems()` → 503 plain text) → timezone → `LiveReload::autoRefreshModifiedScripts()` (OPcache/stat refresh) → optional `?__flush=token` cache+OPcache purge (constant-time compare) → `Session::startForPath($path)` → `Router` → `Response::send()`.

**Routing (FACT — `src/Core/Router.php`):**
- The constructor **rejects** any `/staff…` route that omits an `access` policy (fail-closed at boot).
- Dispatch: exact method match, `{param}` → named regex group + `rawurldecode`, then for `/staff…` calls `StaffAccessPolicy::authorize(access, request)` **before** instantiating the controller.
- Controllers are resolved as `Bulbula\Controllers\<Class>` and constructed with `new $fqcn()` — there is **no DI container**; each controller instantiates its own services/repositories in constructor defaults. *(POTENTIAL CONCERN: tight coupling, but consistent and deliberate.)*
- Unknown class/action returns HTML `500` naming the class/action — internal class names can appear in a response body. *(POTENTIAL CONCERN — information disclosure, low severity, not attacker-controlled.)*

**Layering (FACT):** Controller → Service → Repository → `Database` (static PDO helpers). Domain policies are pure static functions invoked by services. Views receive plain arrays and never query. *(INFERENCE: no service→controller or repository→service edges exist; verified by inspecting imports in `src/Repositories/*` and `src/Domain/*`.)*

**Response contract (FACT — `src/Core/Response.php`):** `html()`, `json()`, `redirect()` (302 default), `download()`; `send()` emits headers (including JSON content-type + no-store for JSON) and body.

---

# E. Module-by-Module Explanation

| Module | Responsibility (verified) |
|---|---|
| `Core` | Request/response, routing, config, DB access, sessions, CSRF, caching, logging, error handling, security headers, rate limiting, view rendering, OPcache reload, production guard |
| `Domain\Policies` | `PublicationGate` (listing completeness + permission + QC), `QcReviewPolicy` (QC checklist/outcome), `ListingLifecyclePolicy` (publication-state adjacency + reason length), `ListingClosurePolicy` (inventory-state adjacency, reason codes, 200-day tombstone), `ReviewPolicy` (rating/text validation, 30-day edit window, mean), `SponsorshipPolicy` (role, D-39 gate, format, target category, target branch PUBLISHED, date order) |
| `Services` | Onboarding and validation, QC/publish, lifecycle/inventory, media lifecycle and upload processing, taxonomy/reference data, discovery aggregation, reviews/moderation/appeals, reports, campaigns, analytics, audit, email templates, configuration, customer auth/registration/sessions/export/mailers, Google/Telegram identity, staff auth/2FA/access policy, diagnostics |
| `Repositories` | One class per aggregate: SQL only, bound parameters, tag-based cache on hot public reads |
| `Controllers\Public` | Home, search, categories, areas, branch profile, nearby, reports, policy pages |
| `Controllers\Customer` | Sign-in/registration/OTP/Google/Telegram, profile + sessions + email, reviews, save/unsave |
| `Controllers\Staff` | Dashboard, listings (register + onboarding + edit + media + lifecycle + inventory + history), verification/QC, taxonomy, locations, moderation, appeals, reports, campaigns, analytics, audit, privacy, staff/RBAC, email templates, settings (+ diagnostics), sign-in/2FA |
| `Views` | Layouts (`public`, `customer`, `staff`) + per-feature templates; escaping via `View::e()` |

---

# F. File-Level Map (the files that matter for change safety)

| File | Responsibility |
|---|---|
| `public_html/index.php` | Whole bootstrap; production fail-closed gate; session realm; dispatch |
| `config/routes.php` | 121 route declarations; staff routes carry `access` (`guest` 4, `authenticated` 31, `administrator` 23) |
| `src/Core/Database.php` | Static PDO helpers + `columnExists()` (schema introspection, memoised, never throws) |
| `src/Core/Session.php` | Two cookie realms (`/staff` vs public), idle/absolute expiry, `flash`, `regenerate`, `invalidate` |
| `src/Core/Cache.php` | `remember/get/put/invalidateTags/flushAll` over per-key files + manifest |
| `src/Core/View.php` | Escaping, asset versioning, image fallbacks, template render, standalone error page |
| `src/Services/ListingOnboardingService.php` | `validate()` field contract + `onboard()` creates business/branch/permission/history |
| `src/Services/ListingOpsService.php` | `performQcAndPublish()` (QC record → gate → publish transactionally), `publishFromRegister()` |
| `src/Services/ListingLifecycleService.php` | `transition()`, `updateListingDetails()`, `changeAvailability()`, `finalize()` — all audited + history |
| `src/Services/MediaLifecycleService.php` | `addPhotos()` (≤12 active), `remove()` (quarantine + audit), `revokePermission()` |
| `src/Services/MediaUploadService.php` | `process($file,$ownerId,$folder)` — MIME/dimension/size validation, GD re-encode, random filename |
| `src/Services/ReferenceDataService.php` | Category/area CRUD, aliases, `setCategoryImage()`, `deleteCategory()` guards, cache invalidation |
| `src/Repositories/BranchRepository.php` | All public + staff listing queries; `publicSelect()` degrades when `categories.image_path` is absent |
| `src/Services/DiagnosticsService.php` | Read-only schema check + recent-exception reader surfaced in `/staff/settings` |
| `src/Services/StaffAuthService.php` / `StaffTwoFactorService.php` | Password + TOTP (sodium-encrypted secrets), rehash-on-login, rate limits |
| `src/Services/StaffAccessPolicy.php` | Fail-closed route policy (`guest`/`authenticated`/`administrator`) |
| `tools/healthcheck.php` / `tools/log_lookup.php` | Deployment checks; request-id → exception facts (CLI) |

---

# G. Function / Class / Component Map (behaviour, not names)

**`PublicationGate::evaluate($business,$branch,$permission,$latestQc)`** — FACT: requires business `name_en`, a primary category, branch `branch_name_en`, `area_id` + `sub_city_en`, a valid `OfferType`, price > 0, ISO-4217 currency, at least one photo (enforced by caller), a `GRANTED` permission, and latest QC `PASSED`; returns `['allowed'=>bool,'violations'=>string[]]`.

**`QcReviewPolicy::evaluate($outcome,$checklist,$notes,$preparerId,$reviewerId,$otherReviewerAvailable)`** — FACT: outcome must be one of `PASSED|RETURNED_FOR_FIXES|REJECTED`; `PASSED` requires all four checklist booleans (`permission_verified`, `coordinates_checked`, `category_checked`, `price_terms_checked`); non-`PASSED` requires ≥10-character notes; **self-review is now always permitted** and `self_review_fallback` is returned in the checklist. The `$otherReviewerAvailable` parameter is accepted but **unused** (dead parameter — the caller still computes `hasOtherActiveReviewer`).

**`ListingOpsService::performQcAndPublish()`** — FACT: loads branch → preparer attribution (fails if absent) → policy → (self-review blank notes replaced with a fixed sentence) → `GRANTED` permission required → ≥1 active media required for `PASSED` → single transaction: insert `verification_reviews`, re-read latest QC, evaluate gate, update branch status/permission linkage, update business lifecycle, append history, audit → commit → invalidate caches.

**`ListingOpsService::publishFromRegister($branchId,$staffId)`** — FACT: thin wrapper that calls `performQcAndPublish()` with `PASSED` and all four checklist flags set; i.e. the register's one-click publish still records a QC row and still requires permission + photo.

**`ListingLifecycleService::transition()`** — FACT: validates target against `ListingLifecyclePolicy::TRANSITIONS`, requires 10–500 char reason, writes status + `listing_status_history` + audit inside a transaction, invalidates `branches/businesses/categories/areas/campaigns`.

**`ListingLifecycleService::changeAvailability()` / `finalize()`** — FACT: inventory axis (`AVAILABLE/RESERVED/SOLD/RENTED/WITHDRAWN/EXPIRED`) via `ListingClosurePolicy`, reason codes (`OWNER_SOLD`, `OWNER_RENTED`, `OWNER_WITHDREW`, `OFF_PLATFORM`, `DUPLICATE`, `FRAUD`, `EXPIRED`, `OTHER`), optional final price; closing a listing also unpublishes it so it cannot stay publicly discoverable.

**`MediaUploadService::process()`** — FACT: requires GD + fileinfo; rejects non-HTTP uploads, >8 MiB, non-`image/jpeg|png|webp`, <320×240 or >30 MP; re-encodes to JPEG ≤1600×1200 (quality 86) into `/media/<folder>/<ownerId>/<32hex>.jpg`; returns `file_path` relative to the public root. `deleteProcessed()/quarantine()` only accept `/media/branches/<id>/<32hex>.jpg`.

**`ReferenceDataService::setCategoryImage()`** — FACT: rejects any path not prefixed `/media/categories/`, deletes the previous file when replaced or cleared, audits `CATEGORY_IMAGE_SET|CATEGORY_IMAGE_REMOVED`, invalidates `categories`+`branches`.

**`Database::columnExists()`** — FACT: `PRAGMA table_info` (SQLite) or `SHOW COLUMNS … LIKE` (MySQL), memoised per request, swallows failures as "absent". Used by `BranchRepository::publicSelect()` and `DiagnosticsService`.

**`StaffAuthService::authenticate()`** — FACT: rate limit 8 attempts / 600 s per hashed IP; `password_verify` with transparent rehash; legacy-known-password check via `ProductionGuard::isKnownPilotPassword()`; on success either starts a 2FA challenge (`staff_2fa_pending_id`, 5-minute window) or finalises the login with session regeneration.

**`StaffTwoFactorService`** — FACT: 6-digit / 30-second TOTP, one-step drift, secrets encrypted with libsodium secretbox; provisioning URI only (QR rendering deliberately stubbed).

**`Session::startForPath()`** — FACT: staff cookie `bulbula_staff_sid` path `/staff`, `SameSite=Strict`, idle 1,800 s, absolute 28,800 s; public/customer cookie `bulbula_cust_sid` path `/`, `SameSite=Lax`, idle 7 days, absolute 14 days; `use_strict_mode`, `use_only_cookies`, `httponly`, `secure` when HTTPS or production.

---

# H. Database Architecture

**Engine/driver:** one PDO class; `database.schema_v1_mysql.sql` (26 tables, InnoDB, utf8mb4) is the baseline for MySQL/MariaDB; SQLite is supported and used for local runs (`storage/bulbula_v1.sqlite`). *(FACT)*

**Entities (26 baseline):** `system_gates`, `staff_users`, `categories`, `category_aliases`, `areas`, `area_aliases`, `businesses`, `business_secondary_categories`, `business_permissions`, `branches`, `listing_status_history`, `verification_reviews`, `media_assets`, `customers`, `customer_otp_tokens`, `customer_saved_businesses`, `reviews`, `review_appeals`, `review_appeal_decisions`, `public_reports`, `sponsorship_campaigns`, `sponsorship_daily_metrics`, `search_query_logs`, `branch_daily_analytics`, `privacy_requests`, `audit_logs`.

**Created only by migrations:** `account_sessions`, `customer_telegram_links`, `google_auth_bridges`, `email_template_active`, `email_template_revisions`. *(FACT — `database/migrations/*`.)*

**Constraints (FACT):** 46 foreign keys, overwhelmingly `ON DELETE RESTRICT`; `categories.parent_id` self-FK with `RESTRICT`; aliases cascade from their parent; unique keys on slugs, alias terms, gate keys; FULLTEXT index `ft_branch_search` on branch name/address/landmark for MySQL.

**Marketplace columns added to `branches`** (FACT — `20261129000000…`, mirrored in the schema file): `offer_type`, `price_amount`, `price_currency`, `price_period`, `price_negotiable`, `available_from`, `expires_at`, `attributes_json`, `bedrooms`, `bathrooms`, `size_sqm`, `furnishing`, `vehicle_year`, `mileage_km`, `transmission`, `fuel_type`, `item_condition`; plus `categories.listing_profile` and `categories.image_path`.

**Indexes for the marketplace:** `idx_listing_offer_price`, `idx_listing_expiry`, `idx_listing_browse`. *(FACT.)*

**Migration runner (FACT — `src/Database/MigrationRunner.php`):** table `schema_migrations(version, description, checksum_sha256, batch, applied_at)`; checksum mismatch blocks; each migration runs in a transaction except statements MySQL auto-commits (DDL); `down()` exists per migration but several are intentionally no-ops to avoid data loss (e.g. the catalogue foundation retains columns).

**Data-flow facts:** public reads go through `BranchRepository` (cached 300 s with tags `branches,categories,areas`); staff register reads are uncached; every state-changing service writes `audit_logs` and, for listings, `listing_status_history`.

---

# I. Route & API Map

- **121 routes** — 46 GET, 75 POST; no PUT/PATCH/DELETE (state changes are POST + CSRF). *(FACT)*
- **Staff:** 57 routes, all carrying `access` (enforced twice: router constructor validation + `StaffAccessPolicy` at dispatch). *(FACT)*
- **Public (16 GET + 1 POST):** `/`, `/search`, `/api/v1/autocomplete`, `/categories`, `/c/{category_slug}`, `/areas`, `/a/{area_slug}`, `/a/{area_slug}/{category_slug}`, `/nearby`, `/b/{business_slug}`, `/b/{business_slug}/{branch_slug}`, `/about`, `/policies/{policy_slug}`, `/sitemap.xml`, `/robots.txt`, plus `POST /reports`. *(FACT — `config/routes.php` lines 14–30.)*
- **Customer:** `/auth/*` (password, OTP request/verify, Google, Telegram handoff), `/account/*` (profile, sessions, email change, reviews, saves, privacy export/deletion). *(FACT)*
- **JSON endpoints** exist but are in-page AJAX, not an integration API: `GET /api/v1/autocomplete` (consumed by `public_html/assets/js/modules/autocomplete.js:93`), plus JSON responses in `SearchController`, `BranchProfileController` (save/report), `Customer\AuthController`, `Customer\SaveController`, `Customer\TelegramAuthController`, and `Staff\ListingController` (media upload). *(FACT — grep of `Response::json`.)*
- No OpenAPI/versioned contract beyond the `/api/v1/autocomplete` path; **UNKNOWN** whether anything outside the site calls it.

---

# J. Authentication & Authorization (verified)

**Staff.** Email + password (bcrypt; rehash on login) → optional TOTP (required when the D-45 gate or role demands it — INFERENCE from `StaffAuthController`; policy object holds the rule) → session in the staff realm. Role comes from `staff_users.role` mapped to `StaffRole::{OPERATOR, ADMINISTRATOR}`. Authorization is enforced **server-side only**, per route, before the controller exists. Unauthenticated staff requests redirect to `/staff/login?return_to=…`; non-administrator access to an admin route returns a 403 page.

**Customer identity paths.** Password (`CustomerAuthService::signInWithPassword`), email OTP (6 digits, HMAC-SHA256 at rest, 5 requests/10 min per email+IP, 10-minute TTL, stored only after successful delivery outside preview mode), Google ID token (`GoogleIdentityService::verifyIdToken`), Telegram `initData` HMAC (`TelegramInitDataVerifier::verify`). Signed-in devices are tracked in `account_sessions` by SHA-256 of a session token, with per-device revoke and “revoke others”.

**Sensitive operations** (password change, email change, deletion, export) require a fresh `SENSITIVE_ACTION` OTP.

**CSRF.** Every state-changing form posts `_csrf`; `Csrf::verify()` uses `hash_equals`. Controllers verify before acting and flash "Security token expired." on failure. *(FACT — checked across staff controllers.)*

**Uploads.** The only upload path is `MediaUploadService` (MIME sniffing via `finfo`, GD re-encode to JPEG, random 32-hex names, 8 MiB / 30 MP / 1600×1200 caps). Uploaded files are additionally constrained at the web-server layer: `public_html/media/.htaccess` denies `.php|.phtml|.phar|.cgi|.pl|.py|.sh|.htaccess`, sets `php_flag engine off` where `mod_php` is present, sends `nosniff`, and applies a sandboxing CSP (`default-src 'none'; img-src 'self'`). *(FACT — both files read.)*

---

# K. State Management

| State | Where it lives | Lifetime |
|---|---|---|
| Staff session | PHP session file, `bulbula_staff_sid`, path `/staff` | idle 30 min / absolute 8 h |
| Customer session | PHP session file, `bulbula_cust_sid`, path `/` | idle 7 d / absolute 14 d |
| 2FA challenge | session keys `staff_2fa_pending_*` | 5 min (service-enforced) |
| Flash messages | session, consumed by layout | next render |
| Public query results | file cache, tagged, 300 s | invalidated on writes |
| Rate-limit buckets | `storage/rate_limits/*` files | per-bucket window |
| Config overrides | `config/env.local.json` written atomically | until changed |
| Domain state | MySQL/SQLite | durable |

No client-side store, no cookies beyond session + CSRF, no `localStorage` use for business data. *(FACT — grep of `public_html/assets/js`.)*

---

# L. Business Rules Extracted from Source

1. **Publication requires permission + PASSED QC + ≥1 photo + PUBLISHED status** — `ListingOpsService::performQcAndPublish()`, `PublicationGate`, `BranchRepository::activeListingSql()`.
2. **QC outcome rules** — 4 mandatory flags for `PASSED`; ≥10-char notes for returned/rejected; **self-review allowed** (no independence requirement). — `QcReviewPolicy`.
3. **Listing completeness** — name, category, area + sub-city, offer type, price > 0, ISO-4217 currency, profile-specific attributes (property needs size or bedrooms; vehicle/other profiles validated similarly). — `PublicationGate`, `ListingOnboardingService::validate()`.
4. **Publication-state adjacency** — explicit table; every transition needs a 10–500 char reason; each writes history + audit. — `ListingLifecyclePolicy`, `ListingLifecycleService::transition()`.
5. **Inventory-state adjacency** — `AVAILABLE ⇄ RESERVED → SOLD|RENTED|WITHDRAWN`, terminal states return to `AVAILABLE` only; closing unpublishes; reason codes fixed; 200-day public tombstone constant. — `ListingClosurePolicy`.
6. **Media** — ≤12 active photos per listing; 8 MiB; 1600×1200 output; JPEG/PNG/WebP only; first photo becomes `COVER`; removals are quarantined then audited. — `MediaLifecycleService`, `MediaUploadService`.
7. **Taxonomy** — two levels only; a category with children cannot become a child; cannot deactivate while listings/active children reference it; cannot delete while referenced; alias uniqueness; `image_path` must live under `/media/categories/`. — `ReferenceDataService`, `TaxonomyRepository`.
8. **Reviews** — rating 1–5, ≤2,000 chars, at most one *active* review per customer per branch, enforced in the schema by `UNIQUE KEY uq_one_active_review_per_customer_branch (branch_id, customer_id, active_slot)`; new reviews start `PENDING_MODERATION`; 30-day edit window; staff decisions `PUBLISHED|REJECTED|REMOVED_BY_STAFF` with reason codes; published aggregates are copied onto the branch row. — `ReviewPolicy`, `ModerationService`, `schema_v1_mysql.sql` (reviews).
9. **Sponsorship** — Administrator only; D-39 gate must be enabled; only three formats; search/category formats need a target category; target branch must be PUBLISHED; end > start. — `SponsorshipPolicy`, `CampaignService`.
10. **Staff security** — 8 login attempts / 10 min per IP hash; 8 TOTP attempts / 5 min; secrets encrypted at rest; session regenerated on privilege change. — `StaffAuthService`.
11. **Customer OTP** — 6 digits, HMAC at rest, 5 requests / 10 min, 10-minute TTL, single-purpose codes. — `CustomerAuthService`.
12. **Deletion** — 30-day grace; sign-in restores; `database/purge_due_customer_deletions.php` hard-erases due accounts (no scheduler in repo). — `CustomerLifecycleMailer`, privacy repositories.
13. **System gates** — `system_gates` rows (D-31, D-39, D-40, D-45 …) toggle features; `GateRepository::isEnabled()` consulted by campaigns and (INFERENCE) 2FA requirement. — `GateRepository`, `DashboardController`.

---

# M. End-to-End Workflow Maps

**M1 — Record a listing (staff).** `POST /staff/listings/create` → `ListingController::create()` → `ListingOnboardingService::validate()` → `onboard()` transaction: create/find business, create branch (`DRAFT`), create `business_permissions` (`GRANTED`), append history, audit → redirect to `/staff/listings/{id}/edit` → photo upload (`POST …/media` → `MediaLifecycleService::addPhotos()` → `MediaUploadService::process()` → `media_assets` + audit) → publish (`POST …/publish` → `ListingOpsService::publishFromRegister()` → QC row → gate → status `PUBLISHED` → caches invalidated) → public page serves it via `BranchRepository` filters.

**M2 — QC from the verification queue.** `GET /staff/verification` → checklist + outcome → `POST /staff/verification/{id}/qc` → `ListingOpsService::performQcAndPublish()` (same path as M1, with the operator's checklist and notes). A self-review is accepted; the register path fills a bookkeeping note when none was typed.

**M3 — Close a deal.** `POST /staff/listings/{id}/lifecycle` (state change) and `POST …/inventory` (availability) → policy validation → transactional status + history + audit → cache invalidation → the listing disappears from browse/search queries, but its **direct link keeps working for 200 days** as a closed-listing tombstone (`ListingClosurePolicy::PUBLIC_TOMBSTONE_DAYS`, applied in `BranchRepository` profile query via `tombstone_expired` cutoff). After the horizon, the profile returns the standard 404 page (`BranchProfileController::renderProfile`). *(FACT.)*

**M4 — Category cover image.** `POST /staff/taxonomy/save` (multipart) → `ReferenceDataService::saveCategory()` → optional `category_image` → `MediaUploadService::process(...,'categories')` → `setCategoryImage()` (path whitelist, old-file delete, audit, cache invalidation) → public cards/banners use `View::categoryImageFor()`.

**M5 — Customer review.** `POST /b/{slug}/review` (customer realm) → `ReviewPolicy::validateSubmission()` → repository insert as `PENDING_MODERATION` → staff moderation (`ModerationService::decideReview()`) → status + branch aggregates + notification → optional customer appeal (`ReviewAppealService::submit()` → admin `decide()`).

**M6 — Staff sign-in.** `POST /staff/login` → rate limit → password verify → (2FA required?) session `staff_2fa_pending_*` → `POST /staff/2fa` → TOTP verify → `finalizeLogin()` regenerates session, records `account_sessions`, audits.

**M7 — Customer sign-in (OTP).** `POST /auth/otp/request` → rate limit → HMAC code → SMTP delivery (template rendered from `email_template_active`) → `POST /auth/otp/verify` → token match + expiry → session + `account_sessions`.

**M8 — Deployment.** `git pull` (vendor is committed) → `php database/migrate.php migrate` **or** import a file from `database/patches/` → `php tools/healthcheck.php` → `/staff/settings` runtime health. *(INFERENCE: this is the intended path per `DEPLOY_CPANEL.md` and the health card copy; the repository cannot verify what the host actually runs.)*

---

# N. Status / State Transition Maps

**Publication (`branches.publication_status`)** — FACT:
`DRAFT → PENDING_QC | UNPUBLISHED` · `PENDING_QC → DRAFT | UNPUBLISHED` · `UNPUBLISHED → PENDING_QC` · `PERMANENTLY_CLOSED → PENDING_QC` · `TEMPORARILY_CLOSED → PENDING_QC | PERMANENTLY_CLOSED | UNPUBLISHED` · `PUBLISHED → TEMPORARILY_CLOSED | PERMANENTLY_CLOSED | UNPUBLISHED`.
*Publication itself is not a transition in this table* — it is written by `performQcAndPublish()` after the gate passes. `PASSED` QC does not by itself publish; the gate must also allow it.

**Inventory (`branches.availability_status`)** — FACT: `AVAILABLE → RESERVED | SOLD | RENTED | WITHDRAWN`; `RESERVED → AVAILABLE | SOLD | RENTED | WITHDRAWN`; `SOLD|RENTED|WITHDRAWN|EXPIRED → AVAILABLE`. Closing also forces unpublish.

**Sponsorship (`CampaignStatus`)** — FACT: enum has `DRAFT`, `PENDING_ADMIN_APPROVAL`, `APPROVED_SCHEDULED`, `ACTIVE`, `COMPLETED`, `TERMINATED_EARLY`. Verified writers: creation → `PENDING_ADMIN_APPROVAL` (`Staff\CampaignController:86`), approval → `ACTIVE` (`CampaignService::approveCampaign()` → `SponsorshipRepository::approveAndActivate()`), termination → `TERMINATED_EARLY` (`CampaignService::terminateEarly()`). **No code path writes `APPROVED_SCHEDULED` or `COMPLETED`** *(POTENTIAL CONCERN — enum states without writers; scheduling/completion is future work).*

**Reviews (`ReviewStatus`)** — FACT: `PENDING_MODERATION → PUBLISHED | REJECTED`, `PUBLISHED → REMOVED_BY_STAFF`, author-initiated `WITHDRAWN_BY_AUTHOR`.

---

# O. External Integrations

| Integration | Purpose | Evidence | Failure behaviour |
|---|---|---|---|
| SMTP (PHPMailer) | OTP, transactional mail | `Mailer`, `Infrastructure/PhpMailerTransport.php` | returns `['ok'=>false,'error'=>…]`; OTP is not persisted if delivery fails (production), controller surfaces a generic message |
| Google Identity | customer sign-in | `GoogleIdentityService::verifyIdToken()`, `google/apiclient` | returns typed error; no retry |
| Telegram Mini App | customer linking | `TelegramInitDataVerifier::verify()`, `tg/tgwebvalid` | invalid HMAC → rejected |
| Google browser handoff | bridging web ⇄ Telegram session | `GoogleBrowserHandoffService`, `google_auth_bridges` | short-lived bridge rows |
| Payments | **none implemented** | `SponsorshipPolicy` requires D-39 pending “billing and legal approval” | campaigns blocked by gate |

---

# P. Configuration & Environment

- `config/env.json` holds non-secret defaults (app URL, session names, timers, cache TTL, mail relay host/port placeholders); `config/env.local.json` (git-ignored) holds deployment overrides and is written atomically by `ConfigurationService`. *(FACT)*
- Environment variables are mapped into config by `Config::load()`; documented spellings include `BULBULA_*`/`DB_*` keys — exact list is in `Config::castEnvironmentValue`/`Config::load`. *(FACT for mechanism; UNKNOWN which variables the live host defines.)*
- **Production fail-closed gate:** `Config::productionProblems()` and `ProductionGuard::problems()` return a list; a non-empty list produces a 503 plain-text page and an error log entry. *(FACT — `public_html/index.php`.)*
- **Feature gates** live in `system_gates` (database), not in env: D-31 pilot scope, D-39 paid campaigns, D-40 launch geography, D-45 staff 2FA. *(FACT — `GateRepository`, dashboard labels.)*
- **Secrets:** SMTP password, `app.secret_key`, TOTP encryption key (`permissions_private/`), Google client secret — all read from config/env; none are committed. *(FACT for file layout; values deliberately not inspected.)*

---

# Q. Error Handling (actual behaviour)

- **Uncaught throwable:** `ErrorHandler` logs a JSON record (class, hashed message, file, line, truncated trace, plus SQLSTATE/driver code for `PDOException`), then emits a generic 500 page containing only a request id; `X-Request-ID` is also sent as a header and can be supplied by the client. *(FACT)*
- **Database errors:** propagate as `PDOException`; with `ERRMODE_EXCEPTION` and emulated prepares disabled. Two narrow exceptions absorb “schema is behind” only: the staff dashboard (1146/1054 → blank figures + banner) and the category-image save (any failure → flash explaining the migration). *(FACT)*
- **Validation errors:** services return `['ok'=>false,'error'=>string]`; controllers flash and redirect (POST/redirect/GET), never render a half-applied form. *(FACT — staff controllers.)*
- **Rate limits:** `RateLimiter::allow()` returns false → user-facing “too many attempts” messages. *(FACT)*
- **Silent-swallow behaviour:** `Cache::remember` falls back to computing on cache failure; `Database::columnExists` reports “absent” on error; `LiveReload` ignores OPcache failures. *(FACT — deliberate degradation.)*

---

# R. Dependency Graph (critical relationships)

```
index.php → Config, Logger, ErrorHandler, ProductionGuard, Cache, LiveReload, Session, Router
Router → StaffAccessPolicy → StaffAuthService → StaffRepository → Database
Controllers → Services → Repositories → Database
Services → Domain\\Policies (pure) ; Services → Cache, AuditService, Mailer
Views ← arrays only ; View → Config, SecurityHeaders nonce
```

**Hotspots (change here and expect broad effects):** `Database`, `Cache`, `Session`, `View::asset()`, `BranchRepository::publicSelect()` (used by ~8 public/staff queries), `ListingOpsService`, `ReferenceDataService`, `config/routes.php`, `public_html/index.php`.

---

# S. Potential Problems (documented, deliberately not fixed)

### S-0. CRITICAL — the migration runner cannot load the newest migration

`src/Database/Migration.php` declares three methods: `description()`, `up()`, `down()`.
`database/migrations/20261129000300_category_images.php` implements `description()` and `up()` but **no `down()`**.

`MigrationRunner::discover()` (line 113) does `$migration = require $file;` for every file in `database/migrations/`. Requiring that file declares an anonymous class that does not satisfy the `Migration` interface, which is a **PHP fatal error**. Consequences:

- `php database/migrate.php migrate` — **dies before applying anything**, including the three listing migrations that precede it in order? *(No: discovery requires every file first, so it dies before any migration runs at all.)*
- `php database/migrate.php status` and `rollback` — same fatal.
- `tests/Unit/MigrationRunnerTest` constructs a runner over the same real directory → the PHPUnit run dies too.

**This is the most likely reason `categories.image_path` never reached the live database**, and therefore the root cause behind the `/staff/listings` 500s reported earlier in this project (the code named a column the database never received). The `database/patches/2026_11_29_category_image.sql` file is the only working route to that column today.

*Evidence:* `src/Database/Migration.php` (interface), `database/migrations/20261129000300_category_images.php` (no `down()`; verified by search), `src/Database/MigrationRunner.php:113`, `database/migrate.php:11`. Runtime confirmation was not possible in this sandbox (no PHP binary), but the interface contract is unambiguous.

### S-00. Migration test is stale — CI cannot be trusted as a gate

`tests/Unit/MigrationRunnerTest::testBaselineAppliesOnceAndRollbackIsNonDestructive()` asserts the *exact* list of nine `2026-10-*` migrations returned by `migrate()`. The repository now ships **13** migrations, so the assertion cannot pass even after S-0 is fixed. Combined with S-0, the PHPUnit stage of `.github/workflows/ci.yml` is failing on `main`; anything merged after the listing-platform work has therefore not been gated by CI. *(FACT — test source vs `database/migrations/` contents.)*

### S-000. Category delete queries a table that does not exist

`ReferenceDataService::deleteCategory()` line 122 runs `SELECT COUNT(*) FROM campaigns WHERE target_category_id=:id`. There is no `campaigns` table; the campaigns live in `sponsorship_campaigns` (which does have `target_category_id`). The query throws SQLSTATE 42S02, the surrounding `catch` returns `'Category delete was rejected: ' . $e->getMessage()`, so:

- the "campaigns target this category" guard never works,
- **no category can be deleted at all**, even a genuinely unused one,
- the raw driver message is shown to the operator *(minor information disclosure)*.

*(FACT — verified by cross-referencing every table name used in `src/` against the schema and migrations; this is the only genuine unknown-table reference in the codebase.)*

### S-1. Deployment depends on CLI migrations. On a host without shell, the only path is `database/patches/*.sql`, and exactly one patch exists. *(POTENTIAL CONCERN — this is the most likely cause of the live “Something went wrong” reports: code deployed ahead of schema.)*
2. **`tools/healthcheck.php` does not compare `schema_migrations`** with `database/migrations/`; it checks a hand-maintained list of tables/columns. A new migration can therefore be pending while every check passes. *(POTENTIAL CONCERN — and it is why S-0 went unnoticed: nothing that runs on the host loads the migration classes except the CLI.)*
3. **Two sources of schema truth** — `database/schema_v1_mysql.sql` and the migrations — are maintained by hand. They currently agree for the marketplace columns, but nothing enforces that. *(POTENTIAL CONCERN: drift.)*
4. **Dashboard depends on analytics tables** (`branch_daily_analytics`, `search_query_logs`) that no other console page reads; now degrades with a notice instead of failing, which is a deliberate behaviour change and a masking risk if semantics drift.
5. **Duplicated log parsing** — `tools/log_lookup.php` and `DiagnosticsService` implement the same JSON-log reading. Deliberate (the CLI tool must work when the application cannot boot), but two code paths can diverge.
6. **Dead parameter** — `QcReviewPolicy::evaluate()` still takes `$otherReviewerAvailable` and the service still computes `StaffRepository::hasOtherActiveReviewer()`, though nothing uses the value. *(Dead code after the independence change.)*
7. **Enum states without writers** — `CampaignStatus::APPROVED_SCHEDULED`, `COMPLETED`.
8. **Router instantiates controllers directly and prints class/action names on failure** — no DI, minor information disclosure.
9. **Per-request schema introspection** — `publicSelect()` issues one `SHOW COLUMNS` per request (memoised per request, not across requests).
10. **Correlated cover-image subquery** — `BranchRepository` selects `(SELECT m.file_path … ORDER BY …)` per row, i.e. N+1 at the database level for list pages.
11. **`docs/V1_COMPLETION_AUDIT_2026-10-15.md` claims independent QC review is enforced** — no longer true (§U-1).
12. **`docs/LISTING_PLATFORM_TRANSITION_PLAN.md` names migrations and a CLI that do not exist** (§U-2).
13. **README still frames the product as a “local business discovery” directory**, while the product is now a broker listing marketplace (§U-3).
14. **No queue/cron in-repo**: expiry is lazy at query time; account purge is a manual/undocumented CLI step. *(POTENTIAL CONCERN if expected to run automatically.)*
15. **`ProductionGuard::problems()` issues a `SELECT … FROM staff_users` on every request** in production (to detect known pilot passwords). One extra query per request, and in production a missing `staff_users` table turns the whole site into the 503 page rather than a database error. *(FACT — `src/Core/ProductionGuard.php`.)*
16. **QC independence is enforced for review appeals but not for QC.** `ReviewAppealService::decide()` refuses the original moderator when another active Administrator exists, and requires a ≥20-char justification for the controlled fallback; `QcReviewPolicy` no longer requires any independence. The asymmetry may be intentional, but it is undocumented in the code. *(FACT.)*

### S-17. Three of the four readiness gates are inert, and one is read from a different source than the switch that writes it

`POST /staff/gates/toggle` (`DashboardController::toggleGate`) writes `system_gates`; `GateRepository::isEnabled()` reads that table and falls back to `Config::get('gates.<key>')`. Only one gate actually travels that path:

| Gate | Seeded in `seed_v1_pilot.sql` | Read by | Effect of toggling it |
|---|---|---|---|
| `D_39_PAID_CAMPAIGNS_ENABLED` | yes | `CampaignService:39`, `DiscoveryService:52/108/169`, `CampaignController:42` | **real** |
| `D_45_STAFF_2FA_REQUIRED` | yes | nothing through `GateRepository`; enforcement reads `Config::get()` in `StaffAuthService:66` and `Config::productionProblems():136` | **none** — the database row and the enforced policy are independent, so the dashboard checkbox can show "off" while two-factor stays mandatory (or the reverse) |
| `D_40_LAUNCH_AREA_BOUNDARY` | yes | nothing | **none** — publication is never restricted to the launch geography, although the dashboard presents this gate as the switch that does so |
| `D_31_OPERATIONAL_PILOT` | yes | nothing | **none** |

Two further defects compound this:

- `toggleGate()` does not validate `gate_key`, and `GateRepository::setGateState()` is an `UPDATE … WHERE gate_key = :key`. An unknown key is therefore a **silent no-op that still writes a `SYSTEM_GATE_TOGGLED` audit row and invalidates the gate/campaign caches** — the audit trail records a change that never happened.
- `config/env.json` ships `gates.D_40_STRICT_LAUNCH_AREA`, a key nothing reads and whose name does not match the seeded `D_40_LAUNCH_AREA_BOUNDARY`. Any operator who edits that key to change launch-area behaviour changes nothing.

*(FACT — every `D_*` token in `src/` was enumerated, not sampled; `setGateState` and `toggleGate` bodies read in full.)*

### S-18 (CORRECTED). The development OTP preview shows working sign-in codes on screen, and preview mode is what the committed config ships

`CustomerAuthService::issueEmailOtp()` computes `$isDev = Config::previewFeaturesEnabled()`, tolerates a delivery failure when it is true, and returns the plaintext code as `dev_preview_otp`. Five call sites stash it in the session, and — verified this pass — **every one of them is rendered by a view and cleared afterwards**:

| Session key | Rendered by | Cleared at |
|---|---|---|
| `otp_dev_preview` | `customer/login.php:26` (banner) and `:60` (pre-filled into the code input) | `AuthController:278` |
| `password_reset_dev_preview` | `customer/forgot-password.php:10` | `AuthController:202` |
| `email_verification_dev_preview` | `customer/profile.php:9` | `ProfileController:89` |
| `email_change_dev_preview` | `customer/profile.php:19` | `ProfileController:183` |
| `sensitive_action_dev_preview` | `customer/profile.php:20`, `:21` | `ProfileController:208`, `:260` |

The consequence is the opposite of a dead end: on any host whose `app.env` is not `production`, typing an address into the sign-in form displays a **valid one-time code for that address** without any access to its mailbox. Because the code is returned regardless of whether delivery succeeded, this also happens on a host with working SMTP. Whether it is live today depends entirely on `T-1` (the host's actual `app.env`), and `Config::productionProblems()` cannot answer that question because it returns `[]` for every non-production environment (see §S-21).

**Correction record.** An earlier revision of this report claimed these five keys were "rendered by no template and never cleared", and proposed adding rendering. That was wrong: the grep searched the session-key names while the views use camelCase locals (`$devOtp`, `$emailChangeDevPreview`, …). No code change was made for S-18; the risk is documentation- and deployment-level (keep `app.env=production`, or `app.preview_features=false`).

*(FACT — each of the five keys traced from `Session::set` to the template line that prints it and to the `Session::forget` that clears it.)*

### S-19. Email-design saves fail CSRF silently, lose the typed content, and redirect to the wrong template type

`EmailTemplateController::save()` and `publish()` both gate on `allowed()`, which returns `Csrf::verify(...) && currentRole()->canApproveCampaigns()`. On `false` they redirect to `/staff/email-templates` with **no flash message**, so an expired token and a missing role are indistinguishable and invisible. `save()` also does not stash the submitted subject/HTML/text/project, unlike `ListingController::record()` which preserves input in `_old_listing_input`; the operator's draft is destroyed by a token expiry. Even on the handled-exception path the redirect drops `type`, so the page returns to the default template (`registration_code`) rather than the one being edited.

*(FACT — controller read in full. This candidate was first flagged as "CSRF missing"; the check inside `allowed()` is real, the silent failure is the defect.)*

### S-20. The only unauthenticated write endpoint has no CSRF, no rate limit, no de-duplication, and accepts any live campaign id

`POST /b/{business_slug}/{branch_slug}/act` → `BranchProfileController::recordAction()` is the single POST handler of 75 with no `Csrf::verify()` call. It forwards caller-supplied `action_type` (whitelisted in `AnalyticsService:21-31`, so no injection) and caller-supplied `campaign_id` to `SponsorshipRepository::incrementMetric()`. Eligibility is checked (`status='ACTIVE'` and inside the flight window, `SponsorshipRepository:164`) but the campaign is **never tied to the branch being viewed**, and there is no per-visitor de-duplication.

Net effect: any third-party page (or a loop) can inflate `sponsorship_daily_metrics.clicks_count` for **any active campaign** without visiting the site, and can inflate a branch's `action_*_clicks` counters with no session at all. The numbers feed `getOperationalSummary()` and the sponsor-facing reporting, so this is a reporting-integrity defect, not a crash risk.

*(FACT — handler and repository bodies read; the analytics action-type whitelist verified explicitly to rule out a 500/injection path.)*

### S-21. The committed configuration is a development profile, and the environment bridge cannot reach most of the settings that matter

`config/env.json` — tracked in git — is a working development profile: `app.env=development`, `app.debug=true`, `app.preview_features=true`, `database.driver=sqlite`, `app.cache_refresh_token` empty. Production therefore depends entirely on `config/env.local.json` or environment variables. `Config::ENV_MAP` covers app/database/security-session/auth/mail, but **not** `gates.*`, `security.otp_expiry_seconds`, `security.otp_max_attempts`, `app.timezone`, `app.preview_features`… (that one is mapped), `cache.*`. In particular none of the three `gates.*` keys can be set from the environment, so a host that follows the documented "use `BULBULA_*` variables" advice still has to hand-edit JSON to change a gate — and per S-17, editing two of the three keys changes nothing anyway.

Outside this family, **14 keys in `config/env.json` are read by no code whatsoever** — including `app.base_url`, `app.debug` (only inside the production guard), `auth.google_client_secret` when Google sign-in is disabled, `gates.D_40_STRICT_LAUNCH_AREA`, and `security.*` session lengths that `Session` derives elsewhere. Dead configuration is worse than absent configuration: it advertises switches that do nothing.

*(FACT for the key-by-key `Config::get` census; see §O for the config model itself.)*

### S-22. `ReferenceDataService::aliasesAvailable()` interpolates a column and table name into SQL

`"SELECT 1 FROM {$table} WHERE {$column} = :value"` with `$table`/`$column` supplied by internal callers only (constants), so there is no injection today. It is flagged because it is the one place in `src/` that builds SQL by interpolation instead of binding, and the safety depends entirely on every future caller passing a literal rather than request data.

*(FACT — all other interpolated sites are `{$limit}` clauses clamped by `max()`/`min()` on integers.)*

*(Candidate rejected during this pass: `VerificationController::recordQc()` was suspected of reading `violations`/`published` where `ListingOpsService` returns `errors`. Reading the handler shows line 90 does use `$result['errors']`; the contract holds on both branches. Recorded here so the check is not re-run.)*

### S-23. CRITICAL — development mode contains a staff password backdoor that rewrites the stored hash, and it turns into a site-wide 503 afterwards

`StaffAuthService::authenticate()` lines 51–54:

```php
if (Config::previewFeaturesEnabled() && !$valid && $password === 'BulbulaStaff2026!') {
    $this->staffRepo->updatePasswordHash((int) $user['id'], password_hash($password, PASSWORD_BCRYPT));
    $valid = true;
}
```

`previewFeaturesEnabled()` is `app.env !== 'production' && app.preview_features` — precisely the state of the committed `config/env.json`. The consequences are not "a dev convenience":

1. **Any** existing staff email authenticates with the literal `BulbulaStaff2026!` on any host whose environment is not production. No knowledge of the real password is required.
2. The branch **persists** the backdoor password: `updatePasswordHash()` overwrites the account's real hash. Once an operator later sets `BULBULA_APP_ENV=production`, that account **still** authenticates with the public literal — the dev branch is dead but the credential it installed is not.
3. Two-factor does not close the hole on a fresh account: with an empty `totp_secret_enc`, `authenticate()` returns `needs_enrollment` with a **server-generated secret held in the session**, and `completeTwoFactor()` binds it to the account via `enableTotp()` (lines 111–129). Whoever holds the backdoor password therefore enrols *their own* authenticator and owns the account — including an Administrator account, which can publish email templates, toggle gates and read the audit log.
4. The backdoor is invisible in the audit trail as a backdoor: the login is recorded as an ordinary `STAFF_LOGIN_SUCCESS` (only *failed* passwords produce `STAFF_LOGIN_FAILED`; the dev branch never logs that it fired).
5. Afterwards, `ProductionGuard::isKnownPilotPassword()` matches the hash against `BulbulaStaff2026!` and `password`, and `public_html/index.php:41–50` turns that into a **site-wide plain-text 503** — the public site goes down, and the public message says nothing about the real cause. This is the most plausible explanation for a live "temporarily unavailable" page that persists after a correct deployment.

*(FACT — every line of the chain read: `StaffAuthService` 43–132, `StaffTwoFactorService` encrypt/decrypt, `ProductionGuard` 12–48, `index.php` 40–50. Exploitability on the live host depends on `T-1` — whether `app.env` there is really `production`; if it is, item 1 is inert but item 2 already happened if anyone signed in while it was not.)*

**Recommended operator action (not performed — analysis phase):** before switching the host to production, run `UPDATE staff_users SET password_hash = <new bcrypt>` for every active account, or clear `totp_enabled` and re-enrol deliberately. Then verify with `tools/healthcheck.php`.

### S-24. The production guard is all-or-nothing and its public message is deliberately uninformative

Both guards short-circuit every request (`index.php:41–50`) and emit the same plain-text 503 for twelve unrelated causes, so an operator cannot distinguish "app secret is the sample value" from "a staff account was compromised earlier today". The detail is only in the JSON log line `Production configuration blocked`. This is defensible security practice, but it makes the guard a silent outage machine unless the operator reads `storage/logs` — and per §R there is no alerting path. *(FACT; POTENTIAL CONCERN for operations.)*

### S-26 (CLOSED 2026-12-01). CRITICAL — the public listing SELECT has been a syntax error since the merge of #28

`BASE_PUBLIC_SELECT` carries a `%CATEGORY_IMAGE%` token that `publicSelect()` replaces with one column expression — `c.image_path AS primary_category_image`, or `NULL AS primary_category_image` when the column is missing. The token line in the constant ended **without a comma**, so every generated statement contained

```sql
c.icon_key AS primary_category_icon,
c.image_path AS primary_category_image
c.listing_profile AS listing_profile,
```

Both substitution branches are broken, so `prepare()` failed for **every** query built on `publicSelect()`: the home page, search, category and area pages, the branch profile, and the staff listing console. It was invisible to every check that was run on it — PHP parses, routes resolve, the CSRF sweep passes — because none of them execute SQL. It was found on 2026-12-01 by the perf bench (§Y-18), which refused to prepare the statement it had just read out of the repository. *(FACT — reproduced, fixed, guarded.)*

### S-27 (CLOSED 2026-12-01). The diagnostics validated the deployment, not the request

`tools/healthcheck.php` checked the PHP build, the extensions, the config, the guard, the table list, six columns and the migration state — and reported PASS on a site whose home page could not render, because it never executed a statement the site actually runs. "The health check is green" and "the page is a 500" were both true at the same time, which is what made the fault look unidentified. The check now ends its database section with `public listing query executes`, and `tools/smoke_public.php` reproduces the whole public read path outside a browser. *(FACT; CLOSED — §Y-20.)*

---

# T. Unknowns (cannot be established from the repository)

| # | Unknown |
|---|---|
| T-1 | Which database the live deployment actually uses, and whether its schema matches `main` (the 2026-10-11 dump supplied by the owner is a *different*, older schema). |
| T-2 | Whether the host can run CLI commands (`php database/migrate.php`, `tools/healthcheck.php`). |
| T-3 | PHP version, OPcache settings, `upload_max_filesize`/`post_max_size`, and whether GD/fileinfo/sodium are enabled on the host. |
| T-4 | SMTP relay credentials and deliverability. |
| T-5 | Google OAuth client configuration and Telegram bot token validity. |
| T-6 | Whether `database/purge_due_customer_deletions.php` and `database/generate_robots.php` are scheduled anywhere. |
| T-7 | Backup/restore practice in production. |
| T-8 | Any external consumer of the in-page JSON endpoints. |

---

# U. Documentation / Implementation Mismatches

**U-1 — QC independence (DOC MISMATCH).** `docs/V1_COMPLETION_AUDIT_2026-10-15.md` (C-21) and `docs/SYSTEM_ARCHAEOLOGY_2026-11-29.md` (§L) state that independent review is enforced whenever another active reviewer exists and that self-review needs justification. `QcReviewPolicy::evaluate()` now allows self-review unconditionally and `ListingOpsService::performQcAndPublish()` fills a bookkeeping note when none was typed. **Code is authoritative; the documents are stale.** *Corrected 2026-12-01: a dated status note was added to the audit; no history was rewritten.*

**U-2 — phantom migrations and CLI (DOC MISMATCH).** `docs/LISTING_PLATFORM_TRANSITION_PLAN.md` specifies `20261129000000_listing_kind_offer_price.php`, `…_listing_availability_and_closure.php`, `…_listing_search_indexes.php` and an optional `database/expire_listings.php`. The repository contains `…_listing_catalogue_foundation.php`, `…_listing_availability_closure.php`, `…_listing_status_history.php`, `…_category_images.php`; there is no `expire_listings.php`. Indexes named in the plan (`idx_listing_browse`) landed in a different migration than stated. *Corrected 2026-12-01: the plan now carries an "As built" note naming the four real migrations, and records that expiry is lazy, so no `expire_listings.php` exists.*

**U-3 — product framing (DOC MISMATCH).** `README.md` titles the project a “Bole Bulbula Local Business Discovery SaaS”; the implemented product is a broker listing marketplace (offers, prices, inventory closure, photos) with a brokerage console. *Corrected 2026-12-01: the README title and opening paragraph now describe the brokerage catalogue.*

**U-4 — V1 completion audit generally.** The audit predates the marketplace conversion (listing profiles, media, taxonomy images, diagnostics) and should be treated as historical, not current status.

---

# V. Change Impact Map

| If you change… | Expect to verify… |
|---|---|
| `BranchRepository` (any query) | public home/search/category/area/nearby/profile, staff register, analytics widgets, cache keys, `View::branchImage()` fallbacks |
| `publication_status` / `availability_status` semantics | `PublicationGate`, `ListingLifecyclePolicy`, `ListingClosurePolicy`, `activeListingSql`, public tombstones, analytics counts, campaigns (target must be PUBLISHED) |
| `QcReviewPolicy` / `performQcAndPublish()` | verification screen, register one-click publish, `verification_reviews`, history, audit, publication gate, campaign eligibility |
| `MediaUploadService` | listing photos, category images, public galleries, disk layout `/media/{branches|categories}/…`, quarantine/delete paths |
| `categories` table | taxonomy console, public catalogue, branch cards (`primary_category_image`), campaigns (target category), `schema_v1_mysql.sql` + a migration + a patch file |
| `Session` / `Csrf` | every staff and customer form; both cookie realms; 2FA challenge; rate limiting |
| `Cache` | public page freshness after listing/category/area edits; tag invalidation in every service write path |
| `config/routes.php` | router's fail-closed staff check; access policy coverage; 404 behaviour |
| `public_html/index.php` | the entire application, production guard, session realm selection, OPcache reload |
| `DiagnosticsService` / `tools/*` | operator's only browser-side way to explain a 500; no user-facing behaviour |

---

# W. Completeness Check & Analysis Queue

**Investigated in this pass:** repository structure, stack, entry points, routing, request lifecycle, core classes, domain policies, all service/repository/controller inventories, database schema + all 13 migrations + seeds, routes and access policies, authentication/authorization, sessions and CSRF, state, business rules, state machines, workflows, error handling, external integrations, configuration, dependency hotspots, tests/CI, tooling, and documentation claims.

**Static integrity checks run for this report (all read-only):**

| Check | Result |
|---|---|
| All 121 route handlers resolve to an existing controller method | 121 / 121 resolve |
| All `View::render('…')` template names resolve to a file | 24 distinct templates, 0 missing |
| Every table created by the schema/migrations is referenced somewhere in `src/` | 31 / 31 referenced |
| Every table named in `src/` SQL exists in the schema/migrations | 1 exception — `campaigns` (S-000) |
| Migration filenames unique, timestamp-ordered, valid pattern | yes |
| Every migration implements `Migration` (all three methods) | **no** — `20261129000300_category_images.php` lacks `down()` (S-0) |
| Migration test matches the shipped migration set | **no** (S-00) |
| PHP enum cases vs the DB `ENUM` for mirrored columns | 3 / 3 identical, 0 drift (campaign, review, publication status) |
| Test-suite calls resolve to an existing source method | 0 unresolved |
| Seeded readiness gates actually read by code | 1 of 4 (S-17) |
| Dev-preview OTP keys rendered by a view and cleared afterwards | 5 of 5 (S-18, corrected — the earlier 0-of-5 reading was a grep artefact) |
| `config/env.json` keys read by no code | 14 (S‑21) |
| `return_to` redirect targets validated on every staff form | yes — all sites prefix-check `/staff…`, so no open redirect |
| Staff-route access policy declared for every `/staff` route | yes — validated in `Router::__construct()`, fail-closed on unknown policy |
| Named-placeholder balance across literal SQL calls | **inconclusive** — 181 calls, 21 apparent mismatches, all traced to regex artefacts on jagged/heredoc SQL; no genuine mismatch found on manual inspection of the flagged sites |

**Verified by reading implementation:** `Router`, `Session`, `Database`, `View`, `ErrorHandler`, `Logger`, `Cache`, `RateLimiter`, `SecurityHeaders`, `ProductionGuard`, all six policies, `ListingOpsService`, `ListingLifecycleService`, `MediaUploadService`, `ReferenceDataService`, `TaxonomyController`, `SettingsController`, `DiagnosticsService`, `StaffAuthService`, `StaffTwoFactorService`, `CustomerAuthService` (OTP path), `ModerationService`, `AuditService`, `MigrationRunner`, `BranchRepository` (public select + listing queries), schema and migrations, CI workflow.

**Verified only by signature/grep (bodies not fully read):** `AccountSessionService`, `CampaignService`, `EmailTemplateService` internals, `GoogleBrowserHandoffService`, `CustomerDataExportService`, `ReviewAppealService` internals, customer/review controllers, `analytics` view plumbing, `public_html/media/.htaccess`.

**Not investigated:** `assets-src/` build sources in depth; shell rehearsals (`tests/*.sh`) line-by-line; `docs/third-party-licenses`; `AUDIT_2026-10-14.md` in full.

**Analysis status:** complete at the architectural and business-rule level; **partial** at the line-by-line level for the components listed above. Nothing was modified.

---

# X. Rule-37 Readiness

For any future change request I will first state, from this report: the exact feature, the files and symbols involved, the current traced workflow, the dependencies and database/API/UI implications, the regression surface (using §V), and only then the smallest modification. No redesign will be proposed unless explicitly requested.

---

# Y. Remediation Log (changes made after the analysis)

The analysis phase ended at commit `da9dcca`; the fixes below were made afterwards, under the Universal AI Software Change, Patch & Update Protocol, in the order the report recommended.

| # | Defect | Change | Files |
|---|---|---|---|
| 1 | **S-23** development password backdoor that rewrote stored hashes | Removed the `BulbulaStaff2026!` acceptance-and-rewrite branch from `StaffAuthService::authenticate()`. Sign-in is now password_verify only. Seeded development accounts still work because the seed hash really is that password. Added `StaffPasswordBackdoorTest` (3 tests) as a regression guard. | `src/Services/StaffAuthService.php`, `tests/Unit/StaffPasswordBackdoorTest.php` |
| 2 | **S-0** migration without `down()` stopped the CLI migrator from loading | Added a non-destructive `down()` (retain the column, matching the other 2026-11-29 migrations). All 13 migrations now satisfy the `Migration` interface. | `database/migrations/20261129000300_category_images.php` |
| 3 | **S-00** migration test hardcoded a stale nine-migration list | Expectations are now derived from the shipped files (`glob` + sort), so adding a migration no longer breaks the test; the SQLite fixture gained `branches.publication_status`, which the listing indexes require. | `tests/Unit/MigrationRunnerTest.php` |
| 4 | **S-17** D-45 written by the console but read from config; inert gates advertised as controls; unknown keys silently no-op'd | D-45 is now read from the gate register (config only as fallback) in both `StaffAuthService` and `ProductionGuard`, so the toggle has one effect everywhere. `toggleGate()` rejects unknown keys and refuses to disable D-45 in production (that would 503 the public site). The dashboard labels D-31/D-40 as launch-sign-off records with no runtime effect. `tools/healthcheck.php` now runs the live guard. | `src/Services/StaffAuthService.php`, `src/Core/ProductionGuard.php`, `src/Core/Config.php`, `src/Controllers/Staff/DashboardController.php`, `src/Views/staff/dashboard.php`, `tools/healthcheck.php`, `tests/Unit/ProductionGuardEnrollmentTest.php` |
| 5 | **S-000** category delete queried a table that does not exist | The guard now counts `sponsorship_campaigns`, so deletion of an unused category succeeds and the "campaigns target this category" block actually fires. The raw driver message is no longer shown to the operator; it is logged with the correlation id instead. | `src/Services/ReferenceDataService.php` |
| — | **S-18** retracted in part | No code change: the preview codes are rendered and cleared correctly; the corrected risk is deployment-level (see §S-18). | — |
| 6 | **S-19** email-template POSTs failed CSRF silently and destroyed the typed design | `save()` and `publish()` now report token expiry and role refusal separately, return the operator to the template they were editing, and keep a rejected submission (`email_template_pending`) so the editor reopens with the work intact. Requests larger than 200 KB are refused a session copy rather than bloating the session store. | `src/Controllers/Staff/EmailTemplateController.php`, `src/Views/staff/email-templates.php` |
| 7 | **S-20** unauthenticated analytics write that could inflate any live campaign | `POST /b/{…}/act` now requires the page's CSRF token (the public layout already exposed it on `<body>`) and is limited to 60 actions per minute per client hash; the beacon sends `_csrf`. Rejections are `403`/`429` JSON and write nothing. The e2e probe was updated to send a real token so it still tests the terminated-campaign rule rather than the CSRF rule. | `src/Controllers/Public/BranchProfileController.php`, `public_html/assets/js/core/surface-adapter.js`, `tests/e2e_flows.sh` |
| 8 | **S-22** identifiers interpolated into SQL in `aliasesAvailable()` | The SQL is chosen from a closed table+column map; an unknown pair fails closed. Behaviour for both callers is unchanged. | `src/Services/ReferenceDataService.php` |
| 9 | **S-1.2** health check could not see a pending or unloadable migration | `tools/healthcheck.php` compares the applied set with the shipped files through `MigrationRunner::status()`; an unloadable migration is reported as a failed check. This is the check that would have surfaced S-0 and the code-ahead-of-schema deploys. | `tools/healthcheck.php` |
| 10 | **S-1** a host without a shell had one SQL patch for four migrations | Added the three missing, idempotent SQL patches (catalogue, availability, status history) that mirror the PHP migrations column for column, and documented the import order in `database/INSTALL_MYSQL.md` §5. All 30 DDL statements were parsed as MySQL. | `database/patches/*.sql`, `database/INSTALL_MYSQL.md` |
| 11 | **S-21** the environment bridge could not reach any gate | `Config::ENV_MAP` gained `BULBULA_GATE_D31_PILOT`, `…D39_PAID_CAMPAIGNS`, `…D40_LAUNCH_AREA`, `…D45_STAFF_2FA`, cast as booleans, so the gate fallback is pinnable without editing JSON. The dead, misnamed `gates.D_40_STRICT_LAUNCH_AREA` key was removed from `config/env.json`. | `src/Core/Config.php`, `config/env.json` |
| 12 | **S-18/S-21** a preview code could still be displayed after the host was switched to production | The sign-in, password-recovery and account pages now read the stashed preview code only while `previewFeaturesEnabled()` is true, so a stale session cannot print a working code on a production host. `tools/healthcheck.php` also warns when a public `app.url` is served with a non-production `app.env`. | `src/Controllers/Customer/AuthController.php`, `src/Controllers/Customer/ProfileController.php`, `tools/healthcheck.php` |
| 13 | **S-8** router errors printed internal class and action names | A missing controller or action is logged with the path and answered with the branded 500 page instead of `Controller not found: Bulbula\…`. The 404 text no longer calls the product a "directory". | `src/Core/Router.php` |
| 14 | **S-25 (new)** `QcReviewPolicyTest` asserted the pre-change rule, so two tests could not pass | The policy deliberately allows self-review since the catalogue became brokerage-owned, but the test still required the opposite. The test now matches the shipped contract (self-review allowed and recorded, independent review marked, reasons required only for non-passing outcomes) and gained an unsupported-outcome case. | `tests/Unit/QcReviewPolicyTest.php` |
| 15 | **S-6** `QcReviewPolicy::evaluate()` took a flag nothing read | Removed the unused `$otherReviewerAvailable` parameter and the `StaffRepository::hasOtherActiveReviewer()` call made only to feed it. `StaffRepository::hasOtherActiveReviewer()` itself is now uncalled and left in place (harmless query helper). | `src/Domain/Policies/QcReviewPolicy.php`, `src/Services/ListingOpsService.php` |
| 16 | **U-1, U-2, U-3** documentation asserted behaviour that does not exist | The audit gained a dated status correction, the transition plan an "As built" note naming the four real migrations, and the README now describes the brokerage catalogue. No historical claim was silently rewritten. | `docs/V1_COMPLETION_AUDIT_2026-10-15.md`, `docs/LISTING_PLATFORM_TRANSITION_PLAN.md`, `README.md` |
| 17 | **S-26 (new, CRITICAL)** the public listing SELECT was a syntax error | The `%CATEGORY_IMAGE%` token in `BASE_PUBLIC_SELECT` had no trailing comma, so both substitutions produced `… AS primary_category_image` immediately followed by `c.listing_profile`, and `prepare()` failed for every query built on it. Restored the comma. Added `BranchQueryTest`, which prepares and runs the real statement against the committed fixture and pins the token's comma in the source. | `src/Repositories/BranchRepository.php`, `tests/Unit/BranchQueryTest.php` |
| 18 | — no defect: the performance items needed numbers first | Added two read-only benches that read the listing SQL out of `BranchRepository` itself: `tools/perf/query_bench.mjs` (SQLite-in-WASM, no PHP runtime required) and `tools/perf/query_bench.php` (the configured database, i.e. MySQL on the host). | `tools/perf/query_bench.mjs`, `tools/perf/query_bench.php`, `docs/PERF_MEASUREMENT_2026-12-01.md` |
| 19 | **S-9, S-10, S-15** measured; only one of the three survives contact with the numbers | S-9 (schema probe) 0.024 ms once per request — leave it. S-15 (staff scan) 0.022 ms — not a performance problem. S-10 (correlated cover subquery) 4.63 ms of a 6.38 ms page at 5 000 branches, 3.6× the query without it, and its `OR` across two columns plus computed-key `ORDER BY` defeat a single index — real, but it must be confirmed on MySQL with the PHP bench before the SQL is rewritten. | `docs/PERF_MEASUREMENT_2026-12-01.md` |
| 20 | **S-27 (new)** the diagnostics validated the deployment but never executed a request, so a green health check sat next to a 500 for weeks | Added `tools/smoke_public.php`, which runs the real public read paths (taxonomy, areas, home listings ×3, home payload, search, autocomplete, branch profile, sitemap) and prints the exception class, message, `file:line`, `SQLSTATE`, driver code and failing SQL on the first failure. `tools/healthcheck.php` now also executes the listing statement. Documented the triage in `docs/PRODUCTION_500_TRIAGE_2026-12-01.md` and added the no-shell administrator SQL to `database/INSTALL_MYSQL.md` §11. | `tools/smoke_public.php`, `tools/healthcheck.php`, `database/INSTALL_MYSQL.md`, `docs/PRODUCTION_500_TRIAGE_2026-12-01.md` |

**Still open:** S-2 (schema truth is still maintained twice — `schema_v1_mysql.sql` and the migrations), S-3, S-4, S-5, S-7, S-11 … S-14 and S-16 (S-9, S-15 measured as negligible; S-10 measured as real in SQLite and awaiting the MySQL run before any rewrite — see `docs/PERF_MEASUREMENT_2026-12-01.md`), U-4 (the audit remains historical by design), and the operator action in §S-23 (rotate every active staff credential).

