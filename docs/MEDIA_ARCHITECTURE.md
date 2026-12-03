# Bulbula.et — Media Architecture (Listing & Category Photos)

**Status:** implemented · **Date:** 2026-12-02 · **Audience:** engineers and anyone deploying, debugging or auditing image handling

---

## 1. Why this document exists

A production incident (2026-12-02) showed uploaded photos as broken for both a fresh upload and a photograph uploaded days earlier, while `curl` against the static path returned 404 even though the files existed with correct permissions. Two structural facts made that failure possible and hard to diagnose:

1. User uploads lived **inside the web root** (`public_html/media/...`), so image availability depended on the docroot→filesystem mapping, static `.htaccess` pass-through rules, edge caches and file permissions — all outside application control, none covered by tests.
2. The database stored **URLs** (`/media/...`), not storage references, so the app could not distinguish "file missing" from "web misconfigured", and tooling could not relocate storage without rewriting every consumer.

This document describes the replacement design and its operational contract.

---

## 2. Requirements

- **R1. Robust serving on shared hosting.** No dependence on docroot mapping, static pass-through, or edge caches for uploaded media.
- **R2. Confidentiality boundaries.** Unpublished/draft media must not be reachable by guessing or reusing URLs; arbitrary visitors must not be able to download media that is not part of public inventory.
- **R3. Hot-link resistance for non-public media.** Links minted for private previews must be short-lived bearer credentials, never enumerable or extensible.
- **R4. Operational simplicity.** No object storage, no extra services; works on Apache/LiteSpeed shared hosting and in local SQLite/MySQL environments.
- **R5. Integrity of uploads.** Byte-level MIME validation, decode/re-encode, metadata stripping (EXIF), dimension/size bounds, random filenames. (Unchanged from the previous pipeline, kept deliberately.)
- **R6. Auditability & lifecycle.** Removal stays permissioned, reasoned, quarantined and audit-logged.
- **R7. Migration safety.** Existing production data must be movable with an idempotent, dry-run-first tool; rollback must be defined.

## 3. Non-goals (explicitly out of scope)

- **Screenshot-proof images do not exist.** Any photo rendered in a browser can be captured with the OS. The design raises the bar against scraping, hot-linking, enumeration and casual redistribution; it does not — cannot — stop a determined person with a screen. No watermarking was chosen (product decision, 2026-12-02); if that changes, watermarked derivatives slot into `MediaController` without schema changes.
- CDN integration, image resizing-on-demand, WebP/AVIF negotiation, storage quota accounting. The GD re-encode caps output at 1600×1200 JPEG; derivatives are generated at upload time only.
- Private per-customer photo libraries (there is no such feature today).

---

## 4. Architecture overview

```
  Browser <img>
      │
      ▼
  GET /media/{folder}/{owner}/{hex}.jpg[?e=<exp>&s=<sig>]
      │
      ▼
  public_html/.htaccess   ── /media/* is FORCED through index.php (never static)
      │
      ▼
  MediaController::show()
      │  1. canonical key check  (<folder>/<id>/<32hex>.jpg; rejects traversal)
      │  2. signature valid & unexpired?  ── yes ────────────────────────┐
      │     no                                                         │ 200
      │  3. isPubliclyVisible(key)?  (DB: active media of a PUBLISHED   │ immutable
      │     listing, or an existing category cover — else uniform 404)  │ (public)
      │     no ───────────────► 404                                    │ no-store
      ▼                                                                ▼
  storage/media/<folder>/<id>/<hex>.jpg   (outside the webroot, PHP-read only)
```

### 4.1 Components

| Component | File | Role |
|---|---|---|
| Object store | `src/Services/MediaStore.php` | Root resolution (config `media.storage_dir`), key validation, safe paths, quarantine/restore/purge |
| URL signer | `src/Services/MediaUrlService.php` | HMAC-SHA256 signed expiring URLs; 5-minute expiry bucketing for cache stability |
| Delivery | `src/Controllers/Public/MediaController.php` | Single authorisation point for reading media; streams bytes with strict headers |
| Upload pipeline | `src/Services/MediaUploadService.php` | GD re-encode (unchanged) + storage via MediaStore; returns `m:` references |
| Lifecycle/removal | `src/Services/MediaLifecycleService.php` (uses MediaStore quarantine) | Audited, reasoned, quarantined removal — unchanged semantics |
| Views | `View::media($path, $signed=false)` in `src/Core/View.php` | Emits public or signed URLs; central point used by all templates and helpers (`branchImage`, `categoryImageFor`) |
| Migration | `tools/media_migrate.php` | Dry-run-first, idempotent migrator for legacy webroot files + DB references |

### 4.2 Object keys and the `file_path` contract

`media_assets.file_path` and `categories.image_path` store an **opaque object key**, not a URL:

```
m:branches/8/9f2c1ab3….jpg      listing photo (branch 8)
m:categories/3/17ab….jpg        category cover
```

- `m:` marks the current scheme. Legacy rows hold `/media/...` (webroot-relative); **reads accept both** until migration runs.
- Keys match `^(branches|categories|businesses)/[0-9]+/[a-f0-9]{32}\.jpg$`. Anything else is rejected — no traversal, no dot-segments, no absolute paths, no other extensions.
- Files are named with 128 bits of entropy from `random_bytes(16)`.

### 4.3 Two delivery modes

**(a) Public, stable, immutable** — `View::media($path)` → `/media/branches/8/<hex>.jpg`, no signature.
The controller serves it only when `isPubliclyVisible()` passes (active photo of a live listing — `PUBLISHED` or `TEMPORARILY_CLOSED`, matching the site's live-inventory predicate — or an existing category cover). Response:
`Cache-Control: public, max-age=31536000, immutable`. Public inventory is public by definition, so this is not a weakening of the model; it keeps pages cacheable and CDN-friendly.

**(b) Signed, expiring, private** — `View::media($path, true)` → `/media/<key>?e=<exp>&s=<base64url(hmac)>`.
HMAC-SHA256 over `media-url:v1:<key>:<exp>` with `app.secret_key`. Used by the staff console for previews of unpublished media. Response: `Cache-Control: private, no-store, max-age=0`.
Expiry is quantised to 5-minute buckets so a page render produces stable URLs within a window (browser cache works) while signatures still rotate ~hourly (default TTL 3600 s; config `media.url_ttl_seconds`, env `BULBULA_MEDIA_URL_TTL`; clamped 60…86400).

There is deliberately **no** "private but cacheable" mode, no long-lived shared tokens, no unsigned fallback for restricted media.

### 4.4 Authorisation decision (order matters)

1. Key shape invalid → **uniform 404** (existence never leaks).
2. Valid signature & unexpired → serve (`private, no-store`).
3. No signature (or invalid/expired) → DB check `isPubliclyVisible()` (same uniform 404 on failure or DB error; fail closed). Live-inventory predicate mirrors `BranchRepository::liveListingSql()`.
4. Absolute path resolved via `realpath` confinement inside the storage root (symlink-safe) → stream with fixed JPEG headers.

`businesses/` keys have no public semantics yet and fail closed (404 without a signature).

### 4.5 Response headers (all media)

`Content-Type: image/jpeg` · `Content-Length` · `X-Content-Type-Options: nosniff` · `Content-Disposition: inline; filename="photo.jpg"` · `Content-Security-Policy: default-src 'none'; sandbox`. Global `SecurityHeaders` still apply (`img-src 'self' data: https:` permits same-origin embedding).

### 4.6 Removal lifecycle (unchanged, now out-of-webroot)

Staff removal requires an audit reason ≥ 10 chars → CSRF → `MediaLifecycleService::remove()`:
`quarantine()` (rename to `storage/media/.quarantine/<random>.jpg`, same filesystem) → DB deactivation + audit atomically → `purgeQuarantine()` (unlink) with rollback on failure. Category covers follow the equivalent `ReferenceDataService::setCategoryImage()` path. Permission withdrawal (`C-23`) quarantines **all** affected media before revoking; any failure restores everything.

---

## 5. Threat model

| Threat | Mitigation |
|---|---|
| Guessing object keys | 128-bit random names; unguessable by construction |
| Enumeration via `/media/` | Uniform 404; no directory listing; route only matches canonical shape |
| Accessing unpublished media | Signature required; `isPubliclyVisible()` gate; uniform 404 otherwise |
| Reusing/forging signatures | HMAC over key+expiry; `hash_equals`; far-future expiries rejected; 5-minute bucketing; no client-supplied parameters enter the payload |
| Cross-listing substitution | Key includes owner id and is signed as a whole; a signature for object A is invalid for object B |
| MIME spoofing / polyglot files | GD byte-level decode; JPEG-only re-encode strips EXIF and embedded payloads; `finfo` double check; `nosniff` |
| Path traversal | Strict key regex; `realpath` confinement in `MediaStore::absolute()`; quarantine restore confined to storage root |
| SVG/HTML smuggling | Upload rejects non JPEG/PNG/WebP; output is always JPEG; CSP sandbox on every media response |
| Metadata leakage (GPS, device) | Re-encoding strips EXIF/IPTC/XMP |
| CSRF on upload/remove | Existing CSRF tokens; removal is staff-authenticated and reason-audited |
| Insider copying originals via URL | Out-of-webroot storage: no static path exists at all; reads only through the authorised route |
| Screenshot / OS-level capture | **Not mitigable.** See "Non-goals" |
| Backups leaking photos | Storage root contains only user media; excluded from git; encrypt backups as usual (infra concern) |

**Signed URLs in logs:** the route logs the object key only, never the query-string signature. Views must not place signed URLs into analytics events (none implemented).

---

## 6. Configuration reference

| Config key | Env | Default | Meaning |
|---|---|---|---|
| `media.storage_dir` | `BULBULA_MEDIA_STORAGE_DIR` | `storage/media` | Object root. Absolute paths supported (e.g. `/home/user/bulbula-data/media`) for storage outside the app tree |
| `media.url_ttl_seconds` | `BULBULA_MEDIA_URL_TTL` | `3600` | Signed-URL lifetime; clamped 60–86400 |

Tracked defaults live in `config/env.json`; local overrides in `config/env.local.json`; precedence as usual (`env.json` < `env.local.json` < server env vars).

**Git hygiene:** `storage/media/` and `storage/media_quarantine/` are git-ignored (deployment data). `.gitkeep` files keep the directories present. **Never run `git clean -fdx` on a server holding uploads** — it deletes them. Back the directory up like the database, not like source code.

---

## 7. Deployment runbook

**First rollout of this change:**

1. Upload new code (normal deploy).
2. `php tools/media_migrate.php` — review the dry run (moves nothing).
3. `php tools/media_migrate.php --apply` — moves files, rewrites `media_assets.file_path` and `categories.image_path` to `m:` keys inside one transaction. Idempotent: re-run until "files moved … : 0" and "legacy rows : 0".
4. `php tools/healthcheck.php` — must pass, including "media storage root writable" and "media paths migrated".
5. Open a listing-edit page and a listing with a permission-pending photo: photos render; remove-photo works with a ≥10-character reason.
6. Optionally empty `public_html/media/` (keep the directory and its deny-all `.htaccess`).

**Rollback:** revert the code; the worst durable change is DB values `m:…`, which the previous code cannot read. If you must roll back *before* re-running the migrator backwards: restore code **and** keep the migration tool (it is safe to keep); the route-agnostic form `m:key` can be mapped by a compatibility shim — or simply accept that rollback means "deploy previous release + database reference rewrite is not supported; instead fix forward". Practically: roll forward. The migration itself is additive (it never deletes data, only relocates it) and the previous failure mode (404s) is strictly worse than this design's.

**Fresh installs** never see legacy paths: everything is born as `m:` keys. No migration needed.

---

## 8. Migrator semantics (`tools/media_migrate.php`)

- Dry run by default; `--apply` performs changes; CLI only.
- Walks `public_html/media/{branches,categories,businesses}/<id>/<32hex>.jpg` (case-insensitive name match, lowercased keys).
- `rename()` within one filesystem, else copy+verify+unlink; existing storage file with identical size wins (webroot duplicate removed), different size **fails the item**, never overwrites.
- DB rewrite is a separate step in one transaction: it re-checks `LIKE '/media/%'`, rewrites only keys that pass validation, skips everything else with a report.
- Files present in **neither** location are reported (orphans need manual review); rows in neither are untouched.
- Exit codes: 0 ok/dry-run · 2 directory creation · 3 DB error (transaction rolled back) · 4 some files failed (re-run is safe).

After a successful apply, existing image URLs are **byte-identical** (`/media/<same key>`), so immutable cache entries on browsers/CDNs remain valid.

---

## 9. Operations

- **Backup:** `storage/media/` alongside the database. Restoring the DB without storage recreates the exact 2026-12-02 incident.
- **Monitoring:** `php tools/healthcheck.php` covers storage writability and legacy-reference detection. Storage full → uploads fail loudly ("Media storage directory is unavailable"), reads unaffected.
- **Pruning:** `storage/media/.quarantine/` is transient; removal failures restore the original file. Retention beyond 7 days indicates failed removals and should alert.
- **Capacity:** uploads are capped at 8 MiB input, output typically ≤ 500 KB. Quota management is an operational concern, not code.

## 10. Known limitations

- No responsive `srcset` (single JPEG derivative). Mobile downloads the 1600px file; acceptable at current traffic; revisit with real bandwidth data (`docs/PERF_MEASUREMENT_*.md`).
- Slight TTFB cost on **first** hit per object per cache tier (PHP streams the bytes). Steady-state is served from browser cache (immutable) or edge cache.
- Unsigned public reads for `PUBLISHED` inventory are by design. If a listing is unpublished after sharing, previously cached immutable responses may persist in browsers up to their TTL. The authoritative record is the database; the photo is still removed from all pages immediately.
- `X-Sendfile`/`X-Accel-Redirect` acceleration hooks are not implemented; if delivery ever becomes hot, they are drop-in headers in `MediaController`.

## 11. Testing

- `tests/Unit/MediaStoreTest.php` — key validation, legacy/current scheme parsing, confinement, quarantine/restore/purge, idempotent delete.
- `tests/Unit/MediaUrlServiceTest.php` — URL shape, TTL bucketing, round-trip verify, tamper/expiry/malformed rejection, stable-window URLs.
- `tests/Unit/MediaUploadServiceTest.php` — full GD pipeline against the new storage contract (upload → `m:` key → quarantine → restore → delete).
- `tests/e2e_flows.sh` — end-to-end upload (multipart), `m:` DB assertion, storage-path existence, MIME check, audited removal.
- Manual in staging: broken-image repro steps → verify 200 with correct JPEG bytes for public listings; 404 without signature for a draft listing's photo; 200 with staff-signed URL.
