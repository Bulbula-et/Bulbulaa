# Change Contract & Impact Analysis — Business Directory → Broker Listing Platform

**Protocol:** UNIVERSAL AI SOFTWARE CHANGE, PATCH & UPDATE PROTOCOL v1.0 (§4, §6, §10, §11, §12, §16, §31)
**Date:** 2026-11-29
**Branch:** `arena/93e36eaf-bulbulaa` @ `0e7690c`
**Status:** `BLOCKED — REQUIRED INFORMATION MISSING` (4 decisions below). **No code has been changed.**
**Companion document:** `docs/SYSTEM_ARCHAEOLOGY_2026-11-29.md` (system as it exists today)

---

## 1. REQUEST (as stated)

> "Change this system to a broker system instead of business discovery… the platform lists different kinds of things — houses, cars, rentals, sales and similar. The backend and admin panel get rebranded to handle this, especially rental and sale, managing publishing and taking down sold/rented items, keeping all records even sold and rented. Do the system-level changes first; the public website rebranding comes after."

### 1.1 Structured specification

| Element | Extracted requirement |
|---|---|
| **Use case** | NEW FEATURE + DATABASE + UI/UX (domain conversion, staged) |
| **Objective** | Convert the entity being advertised from *a business branch* to *a broker's inventory item* (property, vehicle, land, commercial space, equipment), with sale/rent offer types, price, item attributes, and an auditable open→closed lifecycle. |
| **Current problem** | The platform models businesses (brand → branch → proof-of-authorisation → QC → publish). Everything downstream — search, cards, detail page, staff forms, QC checklist, analytics, sponsorship, sitemap — assumes "a shop you can visit", with opening hours, services, "Open now", business reviews. None of that expresses "3-bedroom apartment for rent, 18,000 ETB/month, Bole" or "Toyota Vitz 2015 for sale, 1.4M ETB". |
| **Desired behaviour** | (a) Staff console creates and manages *listings* with kind + offer type + price + attributes; (b) publication still passes QC and the authority/permission gate; (c) a listing can be reserved, sold, rented, withdrawn or expired, with the commercial outcome, final price, actor, reason and date **retained permanently**; (d) closed listings leave the active inventory but never leave the system; (e) public site shows price/offer/kind and filters by them. |
| **Scope (this task)** | Data model, domain rules, staff console, public query layer, analytics counters, seeds, tests. **Not** the visual rebrand (name, logo, copywriting, colour system) — that is the next task. |
| **Constraints** | No framework, no ORM, no DI container, no queue. Keep: publication gate invariant, QC independence, permission/authority gate, per-realm sessions, CSRF on every mutation, append-only audit, dual MySQL/SQLite support, checksum-locked migrations, tagged file cache. Support PHP 8.2+. Do not break existing auth, media, mail, config or email-template subsystems. |
| **Acceptance criteria** | See §9 per phase. Summarised: a listing can be created with kind/offer/price, published through QC, filtered publicly by offer/kind/price, marked SOLD **or** RENTED with final price and reason, disappears from active inventory, remains fully readable in an archive with an immutable timeline; all existing routes still pass their access policy; no auth/CSRF/security control weakened. |
| **Non-goals (explicit)** | Rebranding/copy, new logo/design system, multilingual UI, broker payments/invoicing, messaging/chat, map SDK integration, mobile app, changing the authentication model, changing the email subsystem, changing hosting/deployment. |

### 1.2 Why this is a domain conversion, not a find-and-replace

Verified in the existing implementation (see archaeology report §G, §H, §L):

- `PublicationGate::evaluate()` requires `businesses.name_en`, `branches.branch_name_en`, `area_id` **and** `sub_city_en` **and** `address_line_en`, plus a `GRANTED` permission and a `PASSED` QC review.
- `QcReviewPolicy::evaluate()` hard-codes exactly three checklist keys: `permission_verified`, `coordinates_checked`, `category_checked`.
- `DiscoveryService::enrichSingleBranch()` computes `OpeningHours::evaluateNow()` and a 7-day hours table for every card; `searchOrganic()` matches `landmark_notes_en`, category aliases, etc.
- `branches` carries `opening_hours_status`, `opening_hours_json`, `services_products_json`, `is_primary_branch`, `published_rating_avg` — all business-branch concepts.
- Only one metric axis exists (`branch_daily_analytics`: views/call/map/website/email/share), and `branches.publication_status` has no notion of *sold*.

So the work has a hard core (schema + rules + query layer) and a large soft surface (labels and templates). The plan below separates them so that the hard core can be verified before any visual rebranding.

---

## 2. BLOCKING DECISIONS (cannot be guessed — protocol §4, §30)

### Q1 — Who creates and closes listings?
| Option | Meaning | Impact |
|---|---|---|
| **A. Internal staff only** (recommended for phase 1) | Brokers send inventory by phone/WhatsApp; your operators enter it in `/staff/listings`. | Zero auth change. `staff_users` unchanged. Fastest, safest. |
| B. Broker logins | New `BROKER` role, scoped to its own `business_id`; can create/edit own listings but not publish or close. | Touches `StaffRole`, `StaffAccessPolicy`, `Router`, every staff query (ownership filter), `StaffUserController`, audit. Large, security-sensitive. |
| C. Public submission form | Brokers submit from the public site; staff approve. | New public POST surface, spam/rate-limit/CSRF work, draft storage, notification mail. Medium-large. |

**Recommendation:** A now, designed so that B can be added later without schema churn (listings already carry `business_id` + creator staff id). If you want B in this pass, say so — it changes the phase plan materially.

### Q2 — Existing database contents
| Option | Meaning |
|---|---|
| **A. Fresh start** (recommended if nothing real is live) | New migrations add columns; seed is replaced with broker/property/vehicle fixtures; pilot businesses are discarded. |
| B. Preserve existing rows | Same migrations with backfill: every existing branch gets `categories.listing_profile='GENERIC'` (item family comes from its category, never a hard-coded kind), `offer_type='SALE'`, `price_amount=NULL`, `availability_status='AVAILABLE'`; existing businesses become "brokers". |

Both are implemented by the same additive migrations; the difference is the backfill + whether the old seed is deleted. **This affects irreversibility, so it needs your answer.**

### Q3 — What happens to a SOLD / RENTED listing on the public site?
| Option | Meaning | Consequence |
|---|---|---|
| **A. Hidden from public, retained in console** (recommended) | Status set to closed + unpublished; only staff see it in the archive. | No stale ads, no "is it still available?" calls. Weak for SEO. |
| B. Visible with a SOLD/RENTED badge and final price | Stays indexed, proves track record, still excluded from active search. | Needs a "closed listings" public route + sitemap policy + `noindex` or `index` decision. |
| C. Visible for N days, then auto-archive | Hybrid. | Requires a scheduled job — **no cron exists in this repo** (archaeology §T-3), so it must be lazy-evaluated at query time or run manually. |

This changes the public route map and therefore the rebranding work. **Recommendation:** A, with the detail page still reachable by direct link for 30 days showing "no longer available" (so shared links don't 404), then 410.

### Q4 — Launch inventory kinds and attribute depth
| Option | Meaning |
|---|---|
| A. Generic only | `kind` + `offer_type` + price + free-text description + photo. Any category works immediately. |
| **B. Property + Vehicles with typed attributes** (recommended, matches "houses, cars, rentals, sales") | Property: bedrooms, bathrooms, size m², furnishing, floor. Vehicle: make, model, year, mileage, transmission, fuel, condition. Other kinds fall back to generic + JSON extras. |
| C. Property only first | Smaller, but cars are explicitly in your request. |

Option B is what the schema sketch below implements. Attributes beyond the typed set live in `attributes_json`, so adding a kind later needs no migration.

### Secondary decisions I will take as documented assumptions unless you object
1. **Reviews stay attached to listings for now** (`reviews.branch_id`). Buyer reviews of an item are unusual; broker-level reviews would be better, but moving the review subject is a separate, larger change and is **not** required to list/sell/rent. Flagged, not done.
2. **Opening hours / "Open now" / services** stop being displayed on listing pages; the columns and code stay (no destructive drop) and are simply unused by the listing UI. Removing them physically is a later cleanup.
3. **Currency fixed to ETB** as a column default, not a hard-coded string, so multi-currency is possible later.
4. **`businesses` = broker/agency, `branches` = listing.** This reuses the proven permission → QC → publication chain instead of building a parallel one (justification in §3).
5. **No physical table renames** in this task. Renames touch every query, migration checksum, cache key and test; they buy no behaviour. A rename can be a separate, isolated refactor later if you want the vocabulary to match.

---

## 3. MODEL DECISION — reuse the existing chain (justified)

Two viable designs:

**Design 1 — parallel model:** new `listings`, `listing_media`, `listing_history`, `listing_attributes` tables; the old `businesses`/`branches`/`business_permissions`/`verification_reviews` go dormant.
- Cost: duplicates discovery SQL, the publication gate, QC, media lifecycle, sponsorship targeting, analytics, sitemap, review linkage, caching; ~2,500 lines of new code and two write-paths to keep consistent. Directly conflicts with protocol §12 (minimum change) and §14 (reuse existing patterns).

**Design 2 — semantic remap (recommended):** keep the physical chain, reinterpret its roles.

| Existing table (verified) | New role | Why it already fits |
|---|---|---|
| `businesses` | **Broker / agency** (the party offering inventory) | Has name EN/AM, summary, description, website, lifecycle, creator staff, FULLTEXT. |
| `branches` | **Listing** (one advertised item) | Has title EN/AM, area, sub-city, address, landmark, lat/lng, phone/email, media, publication status, verification, `active_permission_id`, rating, analytics FK. ~80% of a listing. |
| `business_permissions` | **Authority to list** (title deed, mandate letter, vehicle registration, broker licence) | Same shape: representative, role, phone/email, method, evidence file outside webroot, granted/revoked. Anti-fraud value is *higher* here than in a directory. |
| `verification_reviews` | **Listing QC** (listing-level, not business-level) | Already stores outcome, checklist JSON, reviewer, notes, timing. |
| `media_assets` | **Listing photos** | Already branch-scoped, permission-linked, `is_active`, cover flag. |
| `branches.publication_status` | **Visibility axis** (unchanged) | Keeps every existing public query and the gate intact. |
| *new* `branches.availability_status` | **Inventory axis** (available/reserved/sold/rented/withdrawn/expired) | Orthogonal to visibility — so a sold item can be archived without touching QC semantics. |
| *new* `listing_status_history` | **Permanent record** | Append-only timeline per item, survives every state change. |

This keeps the two hard invariants — *authority evidence is required* and *QC must pass* — while adding the commercial layer. That is the smallest change that satisfies the request.

---

## 4. TARGET SCHEMA DELTA (additive only)

New migration files under `database/migrations/` (existing files are **never** edited — their checksums are enforced by `MigrationRunner`). Each migration must be driver-aware (MySQL + SQLite) like the existing ones.

> **As built (2026-11-29).** The four migrations that shipped are
> `20261129000000_listing_catalogue_foundation.php`,
> `20261129000100_listing_availability_closure.php`,
> `20261129000200_listing_status_history.php` and
> `20261129000300_category_images.php`. The filenames below are the ones this plan
> proposed and do not exist in the repository. There is no `database/expire_listings.php`:
> listing expiry is evaluated at query time, with no cron dependency. Hosts without a shell
> apply `database/patches/2026_11_29_*.sql` instead (see `database/INSTALL_MYSQL.md` §5).

### 4.1 `20261129000000_listing_kind_offer_price.php`

> **As built:** the migration keeps its historical filename (checksum-locked), but the
> item-family axis is **`categories.listing_profile`** (`PROPERTY|VEHICLE|LAND|GENERIC`),
> not a `listing_kind` column. There is no `branches.listing_kind` in the shipped schema.
```sql
ALTER TABLE branches
  ADD COLUMN listing_profile     VARCHAR(20)  NOT NULL DEFAULT 'GENERIC', -- lives on `categories`
  ADD COLUMN offer_type          VARCHAR(10)  NOT NULL DEFAULT 'SALE',   -- SALE|RENT|LEASE
  ADD COLUMN price_amount        DECIMAL(14,2) NULL,
  ADD COLUMN price_currency      CHAR(3)      NOT NULL DEFAULT 'ETB',
  ADD COLUMN price_period        VARCHAR(10)  NOT NULL DEFAULT 'ONE_TIME', -- ONE_TIME|MONTH|YEAR|WEEK|NIGHT
  ADD COLUMN price_negotiable    TINYINT(1)   NOT NULL DEFAULT 0,
  ADD COLUMN available_from      DATE         NULL,
  ADD COLUMN expires_at          DATETIME     NULL,          -- lazy expiry, no cron dependency
  ADD COLUMN attributes_json     JSON         NULL,          -- kind-specific extras
  ADD COLUMN bedrooms            TINYINT UNSIGNED NULL,
  ADD COLUMN bathrooms           TINYINT UNSIGNED NULL,
  ADD COLUMN size_sqm            DECIMAL(10,2) NULL,
  ADD COLUMN furnishing          VARCHAR(20)  NULL,          -- UNFURNISHED|SEMI|FURNISHED
  ADD COLUMN vehicle_year        SMALLINT UNSIGNED NULL,
  ADD COLUMN mileage_km          INT UNSIGNED NULL,
  ADD COLUMN transmission        VARCHAR(12)  NULL,          -- MANUAL|AUTOMATIC
  ADD COLUMN fuel_type           VARCHAR(12)  NULL,          -- PETROL|DIESEL|HYBRID|ELECTRIC|OTHER
  ADD COLUMN item_condition      VARCHAR(12)  NULL;          -- NEW|USED|REFURBISHED
```
(VARCHAR + service-side enum validation, matching how the SQLite fixture stores enums; MySQL gets no native ENUM to keep the two drivers' code identical. `init_sqlite.php` is rebuilt with the same columns.)

### 4.2 `20261129000100_listing_availability_and_closure.php`
```sql
ALTER TABLE branches
  ADD COLUMN availability_status  VARCHAR(12) NOT NULL DEFAULT 'AVAILABLE', -- AVAILABLE|RESERVED|SOLD|RENTED|WITHDRAWN|EXPIRED
  ADD COLUMN reserved_at          DATETIME NULL,
  ADD COLUMN closed_at            DATETIME NULL,
  ADD COLUMN closed_by_staff_id   BIGINT UNSIGNED NULL,
  ADD COLUMN close_reason_code    VARCHAR(40) NULL,   -- OWNER_SOLD|OWNER_RENTED|OWNER_WITHDREW|OFF_PLATFORM|DUPLICATE|FRAUD|EXPIRED|OTHER
  ADD COLUMN close_notes          VARCHAR(500) NULL,
  ADD COLUMN final_price_amount   DECIMAL(14,2) NULL, -- actual transaction price where known
  ADD COLUMN final_price_currency CHAR(3) NULL,
  ADD CONSTRAINT fk_listing_closed_staff FOREIGN KEY (closed_by_staff_id) REFERENCES staff_users(id) ON DELETE RESTRICT;
```

### 4.3 `20261129000200_listing_status_history.php` — the retention backbone
```sql
CREATE TABLE listing_status_history (
    id                       BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    branch_id                BIGINT UNSIGNED NOT NULL,
    event_type               VARCHAR(30) NOT NULL,  -- CREATED|QC_SUBMITTED|QC_PASSED|QC_RETURNED|QC_REJECTED|PUBLISHED|UNPUBLISHED|RESERVED|SOLD|RENTED|WITHDRAWN|EXPIRED|RELISTED|DETAILS_CORRECTED
    from_publication_status  VARCHAR(30) NULL,
    to_publication_status    VARCHAR(30) NULL,
    from_availability_status VARCHAR(20) NULL,
    to_availability_status   VARCHAR(20) NULL,
    price_amount             DECIMAL(14,2) NULL,
    price_currency           CHAR(3) NULL,
    actor_type               VARCHAR(12) NOT NULL,  -- STAFF|SYSTEM|CUSTOMER
    actor_id                 BIGINT UNSIGNED NULL,
    reason_code              VARCHAR(40) NULL,
    notes                    VARCHAR(500) NULL,
    created_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_lsh_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE RESTRICT,
    INDEX idx_lsh_branch (branch_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```
Append-only by construction: no update/delete method will be written (mirrors `AuditLogRepository`). `ON DELETE RESTRICT` means a listing with history can never be hard-deleted — which is exactly the "keep the record" requirement.

### 4.4 `20261129000300_listing_search_indexes.php`
```sql
ALTER TABLE branches
  ADD INDEX idx_listing_browse (publication_status, availability_status, offer_type, price_amount),
  ADD INDEX idx_listing_browse (publication_status, availability_status, area_id, category_id),
  ADD INDEX idx_listing_expiry (publication_status, expires_at);
```
`branches` has no index on price/kind today (verified: `idx_branch_pub_area`, `idx_branch_pub_coords`, `idx_branch_business` only), so filtering would table-scan.

### 4.5 Optional, only if Q3 = B/C
`businesses.contact_phone`, `businesses.contact_email`, `businesses.broker_type` for broker profile blocks; otherwise not needed.

---

## 5. STATE MACHINES

Two independent axes, deliberately not merged:

**Visibility (`branches.publication_status`)** — unchanged, still governed by `ListingLifecyclePolicy` + `PublicationGate` + QC:
`DRAFT → PENDING_QC → PUBLISHED ⇄ TEMPORARILY_CLOSED → PERMANENTLY_CLOSED`, plus `UNPUBLISHED`, `DRAFT`.

**Inventory (`branches.availability_status`)** — new, governed by a new `ListingClosurePolicy`:
```
AVAILABLE ──reserve──▶ RESERVED ──confirm──▶ SOLD | RENTED
    │                     │
    │                     └──release──▶ AVAILABLE
    ├──withdraw──────────▶ WITHDRAWN ──relist──▶ AVAILABLE
    ├──expire────────────▶ EXPIRED   ──relist──▶ AVAILABLE
    └──sell/rent directly▶ SOLD | RENTED ──relist──▶ AVAILABLE
```
Rules to enforce (mirroring the strictness of `ListingLifecyclePolicy`):
- SOLD/RENTED require `final_price_amount > 0`, `final_price_currency`, `close_reason_code` from a fixed set, and `close_notes` ≥ 10 chars when the reason is `OTHER`.
- Setting SOLD/RENTED also sets `closed_at`, `closed_by_staff_id`, and **either** keeps publication (Q3-B) **or** forces `UNPUBLISHED` (Q3-A). Either way an `UNPUBLISHED` listing can be re-published only through QC again if details changed.
- `RESERVED` is optional per kind (a rental may be reservable, a car may be).
- `relist` never erases the previous closure: it appends history and resets `availability_status='AVAILABLE'`, `closed_at=NULL`, `final_price_amount` stays on the history row.
- Expiry is **lazy** (`expires_at < now` excludes a listing from active queries and is rendered as expired) plus an optional CLI `database/expire_listings.php` mirroring `purge_due_customer_deletions.php`. No cron is assumed (archaeology §T-3).
- Every transition appends to `listing_status_history` **and** to `audit_logs` (staff actions), in one transaction.

---

## 6. IMPACT MAP (protocol §11)

### 6.1 DIRECT — must change

| Area | Files | Nature of change |
|---|---|---|
| Schema | `database/schema_v1_mysql.sql`, `database/init_sqlite.php`, `database/seeds/seed_v1_pilot.sql` | New columns/table/indexes mirrored for fresh installs; broker/property/vehicle fixture incl. one SOLD and one RENTED record. |
| Migrations | 4 new files (never edit the 9 existing) | Additive, driver-aware, checksum-safe. |
| Enums | new `src/Domain/Enums/ListingKind.php`, `OfferType.php`, `PricePeriod.php`, `AvailabilityStatus.php` | Value sets + `label()` + validation helpers, same style as `ListingStatus`. |
| Policy | new `src/Domain/Policies/ListingClosurePolicy.php`; `PublicationGate.php`; `QcReviewPolicy.php` | Closure transition table; gate adds kind/offer/price violations; QC checklist gains `price_terms_checked` and `photos_checked` (appended, existing keys untouched). |
| Repositories | `BranchRepository.php` (select columns, filters, sort, availability writes, archive/pending-expiry queries), new `ListingHistoryRepository.php` | All SQL changes; every statement stays prepared. |
| Services | `ListingOnboardingService.php` (new input schema + validation + duplicate fingerprint), `ListingLifecycleService.php` (`finalize`, `reserve`, `relist`, `withdraw`, `expire`), `ListingOpsService.php` (gate args + history rows), `DiscoveryService.php` (filters, price payload, availability labels, closed handling, home sections), `SponsorshipPolicy.php` / `CampaignService.php` (a closed listing cannot be sponsored), `AnalyticsService.php` (availability-aware counters) | Orchestration + transactions + audit + cache invalidation. |
| Controllers | `Public\HomeController`, `SearchController`, `CategoryController`, `AreaController`, `NearbyController`, `BranchProfileController`, `PolicyPageController` (sitemap/robots rules); `Staff\ListingController` (+ finalize/relist/reserve/withdraw), `VerificationController`, `DashboardController`, `AnalyticsController`, `CampaignController` | New inputs, filters, routes; CSRF + role checks as today. |
| Routes | `config/routes.php` — add `POST /staff/listings/{id}/finalize`, `/relist`, `/reserve`, `/withdraw`, optional `GET /staff/listings/archive`; keep every existing path stable so bookmarks, tests and the rebrand remain independent | Each new `/staff*` route must carry an `access` policy or `Router` throws at boot (verified invariant). |
| Views (public) | `layouts/public.php` (nav labels), `public/home.php`, `search.php`, `branch-profile.php`, `category-area.php`, `nearby.php`, `categories.php`, `areas.php`, `components/branch-card.php`, `components/sponsored-slot.php` | Price/offer/kind/availability presentation, filter controls, sold/rented states. |
| Views (staff) | `layouts/staff.php` (nav), `staff/listings.php`, `verification.php`, `dashboard.php`, `analytics.php`, `campaigns.php`, `reports.php`, `moderation.php` | Listing form fields, price/kind columns, archive filter, closure dialog, history timeline. |
| Assets | `public_html/assets/css/staff-listings.css`, `css/components.css` (or a new `css/listing.css` following the per-page convention), `js/staff-shell.js` only if a confirm dialog is needed | Price/badge/filter styling. |
| Tests | `tests/Unit/ListingClosurePolicyTest.php` (new), `tests/Unit/ListingKindTest.php` (new), `QcReviewPolicyTest.php` (update), `tests/verify_v1_all.php` (route list), `tests/launch_assurance.php` (if markup budget shifts), `tests/e2e_flows.sh` (closure flow) | Must pass before phase sign-off. |

### 6.2 INDIRECT — depends on changed behaviour, verify not necessarily edit

- `src/Core/Cache.php` consumers: new cache keys/tags for filtered search must be added to `invalidateTags` lists (`branches`, plus `campaigns` where sponsored results are involved). **Risk:** a new cache key that omits a tag serves stale prices after an edit.
- `src/Repositories/MediaRepository.php` + `MediaLifecycleService`: cover image is now the listing's primary photo; QC's `photos_checked` depends on it.
- `src/Repositories/AnalyticsRepository.php` + `branch_daily_analytics`: card impressions/views must not count closed listings.
- `src/Services/ReviewNotificationService`, `CustomerReviewMailer`, `ModerationService`: reviews still target listings; sold listings keep their reviews (historic record).
- `src/Services/CampaignService`, `SponsorshipRepository`: `target_branch_id` is now a listing id; approval must additionally require `availability_status='AVAILABLE'`.
- `src/Views/components/branch-switcher.js`, `modules/nearby.js`, `surface-adapter.js`: URL params/`data-` attributes must keep working with new filter query strings.
- `database/purge_due_customer_deletions.php`: deleting a customer must not touch listing history (no FK from history to customers; verified safe).

### 6.3 POTENTIAL — needs verification after implementation

- Free-text search relevance: adding `price`/`kind` to `searchOrganic()` may change ordering and the `search_query_logs` zero-result metric.
- `tests/launch_assurance.php` HTML-size and 2.0 s budget: filter markup + price blocks add bytes.
- Sitemap growth: closed listings must be excluded (or `noindex`) or the sitemap explodes with dead ads.
- MySQL `ALTER TABLE … ADD COLUMN` on a large `branches` table locks; on current pilot scale it is trivial, on production it needs a maintenance window (unknown deployment state).
- The QC checklist change alters the JSON shape stored in `verification_reviews.checklist`; old rows remain readable because `evaluate()` only runs on new submissions — verify the verification view tolerates missing keys.

### 6.4 UNRELATED — must remain untouched (regression surface)
Authentication (customer + staff), sessions, CSRF, rate limiter, `ProductionGuard`, config system, media upload pipeline internals, email templates/HTMLPurifier, Telegram/Google identity, privacy/deletion flows, audit scrub policy, `MigrationRunner` semantics, `Router` policy enforcement, `.htaccess`/CSP.

---

## 7. PHASED IMPLEMENTATION PLAN (protocol §31)

Each phase is independently shippable and reversible; no phase leaves the app between two incompatible shapes.

### Phase 1 — Schema foundation (no behaviour change)
1. Add 4 migrations (§4). All new columns nullable or defaulted, so every existing query and insert keeps working untouched.
2. Mirror columns/table in `database/schema_v1_mysql.sql` and `database/init_sqlite.php`.
3. Add `ListingHistoryRepository` with `append()` + `forListing()` (read-only), no callers yet.
4. **Acceptance:** `php database/migrate.php migrate` succeeds on SQLite and MySQL; `migrate.php status` clean; app boots; all 116 existing routes behave identically; `verify_v1_all.php` unchanged and green.
5. **Rollback:** `migrate.php rollback` drops only what this batch created (each migration has a safe `down()`; columns dropped only if empty of data).

### Phase 2 — Domain vocabulary + rules (+ tests)
1. Add the four enums.
2. Add `ListingClosurePolicy` (transition table + required fields per target + reason length rules), with unit tests covering every allowed and forbidden edge.
3. Extend `PublicationGate` with the category's `listing_profile`, `offer_type`, `price_amount > 0`, `price_currency`.
4. Extend `QcReviewPolicy` checklist with `price_terms_checked`, `photos_checked` (keep the 3 existing keys mandatory).
5. **Acceptance:** new unit tests pass; existing `QcReviewPolicyTest`/`PublicationGate` callers updated; no route changes yet.

### Phase 3 — Staff inventory management
1. `ListingOnboardingService`: accept and validate kind/offer/price/period/negotiable/attributes/expiry; keep the authority-evidence requirement (relabelled in the form, same table); adjust the duplicate fingerprint to include offer type and title.
2. `ListingLifecycleService`: `reserve()`, `finalize()` (SOLD/RENTED), `withdraw()`, `relist()`, `expire()` — each transactional, each appending history + audit, each invalidating `branches`/`campaigns` caches.
3. `ListingController`: new actions + routes; `listings.php` form and table (price, kind, offer, availability, age); archive filter; per-listing history timeline.
4. `DashboardController`: active/reserved/sold/rented/expired counts + median days-to-close (from history).
5. `VerificationController`: two new checklist boxes; gate errors rendered.
6. **Acceptance:** create → QC pass → publish → reserve → mark SOLD (final price + reason) → item leaves active table, appears in archive with timeline; mark RENTED on another; relist both; every action visible in `audit_logs`; unauthorised role gets 403; missing CSRF rejected.

### Phase 4 — Public presentation & filtering
1. `BranchRepository`: filters `offer_type`, category (`listing_profile` via category tree), `price_min/max`, `bedrooms`, `availability` (default AVAILABLE + PUBLISHED + not expired), sorts (newest, price asc/desc, relevance); keep organic vs sponsored separation.
2. `DiscoveryService`: payload gains price display (formatted with period), kind/offer labels, availability badge; home gains "For sale" / "For rent" sections; nearby unchanged; closed handling per Q3.
3. Public views: card + detail + filters + empty states; sitemap excludes closed/expired by default.
4. **Acceptance:** every filter combination returns correct sets (verified by seeded fixtures incl. SOLD/RENTED); closed items never appear in search/home/area/category/nearby/sponsored; latency within the launch budget; canonical URLs stable.

### Phase 5 — Records, retention & operations
1. Backfill history for pre-existing listings (`CREATED` + current state) — only if Q2 = preserve.
2. Archive view for brokers (`/staff/listings?availability=SOLD`) + CSV export of closed inventory (staff-only, CSRF-free GET, no PII beyond contact).
3. Optional `database/expire_listings.php` CLI; document that it needs a scheduler (which the repo currently does not define).
4. **Acceptance:** no listing can be hard-deleted; every closure is reproducible from history alone; export contains final price, dates and actor.

### Phase 6 — Rebranding (separate task, not started)
Name, copy, logo, palette, metadata, email templates, policy text, `README`, docs. Explicitly out of scope for this change.

---

## 8. DATA / MIGRATION STRATEGY

- New columns are nullable or defaulted, so the write path can be switched over without a dump/restore.
- Seed replacement depends on Q2. If "preserve", every existing `branches` row is backfilled to a `GENERIC` category `listing_profile`, `offer_type='SALE'`, `availability_status='AVAILABLE'`, `price_amount=NULL`, and the public UI must render "Price on request" for null prices (no invented numbers — protocol §29).
- MySQL `branches` ALTERs are metadata-only for nullable columns; the index creation is the only potentially slow step. Not benchmarked here (no DB available in this environment).
- `storage/bulbula_v1.sqlite` is a committed fixture: it must be regenerated by `php database/init_sqlite.php` after Phase 1, and the regenerated file committed, or the dev preview will not have the new columns.

## 9. SECURITY REVIEW CHECKLIST FOR THIS CHANGE (protocol §15, §25)

- Every new POST route: route-level `access` policy (or `Router` throws) **and** `Csrf::verify` in the action.
- Closure actions must check role (`OPERATOR` may not force-close? — decision: operators may close, administrators may reopen; follows existing campaign precedent where approval is admin-only).
- `final_price_amount` is commercially sensitive for the *seller*, not for the platform; it must never leak on public pages (Q3-B shows "SOLD", not the final price).
- New filters are bound parameters; LIKE wildcards already need escaping (pre-existing S-20, do not make it worse).
- No change to auth, sessions, rate limits, CSP, `ProductionGuard`.
- Audit rows must not contain buyer names/phones in `notes` beyond what the operator typed; `AuditLogRepository::scrubSensitiveKeys` continues to redact `token|secret|password|otp`.

## 10. VERIFICATION LIMITS (honest status)

This environment has **no PHP binary and no MySQL/SQLite server** (recorded during the audit). Therefore:
- Migrations, PHPUnit/PHPStan, and the route harness **cannot be executed here**.
- After implementation the required verification on your side is: `php database/migrate.php migrate`, `php -l` on changed files, `vendor/bin/phpunit`, `php tests/verify_v1_all.php <base-url>`, and one manual pass of create → QC → publish → sold → archive.
- Until those run, any completion report from me will be `COMPLETE — PARTIALLY VERIFIED`, not `COMPLETE — VERIFIED`.

---

## 11. WHAT I NEED FROM YOU

Answer §2 Q1–Q4 (recommended defaults marked). With those four answers, Phase 1 can be implemented and reviewed immediately, and Phases 2–3 follow without further questions. If you prefer, I can start Phase 1 now, because **every** answer to Q1–Q4 requires the same additive schema — but I will not do that ahead of your approval, per protocol §1 and §31.


---

## 9. Delivery status (2026-11-29)

Implemented on branch `arena/93e36eaf-bulbulaa`:

| Area | State |
| --- | --- |
| Schema (MySQL + SQLite mirrors, `listing_status_history`, commercial columns, `categories.listing_profile`) | done |
| Domain (`OfferType`, `PricePeriod`, `AvailabilityStatus`, `ListingProfile`, `ListingPrice`, `ListingClosurePolicy`, `PublicationGate`, `QcReviewPolicy`) | done |
| Services (`ListingOnboardingService`, `ListingLifecycleService`, `ListingOpsService`, `DiscoveryService`) | done |
| Staff console (record listing, filters, reserve/sell/rent/withdraw/re-open, history page, QC price checks) | done |
| Public surface (cards, profile + tombstone, home, search filters, sitemap) | done |
| Seed data + committed `storage/bulbula_v1.sqlite` | regenerated offline (schema + seed + analytics) |
| Rebranding (name + details) | **not started — deferred by user** |

Verification performed in the sandbox: PHP 8.3 grammar parse of all 217 PHP files,
route↔controller↔view cross-reference (0 missing), SQLite rebuild with
`PRAGMA foreign_key_check` clean and JSON payloads validated, pilot-visibility SQL
checked against the discovery predicates.

Verification the sandbox cannot perform (no PHP runtime): `php -l`, `php database/migrate.php migrate`,
`vendor/bin/phpunit`, `php tests/verify_v1_all.php <base-url>`.
