# “Something went wrong” — what that page proves and how to find the cause

**Reported:** `https://discoverbulbula.arkeonethiopia.com/` answers with
*“Something went wrong — Please try again. If the problem continues, reference request
35c6da8c5e9cecb8b4f235d8daebeafd0.”* Small type, no styling.

---

## 1. The page identifies its own origin

That exact markup is `ErrorHandler::sendSafeResponse()` (`src/Core/ErrorHandler.php:56–68`),
which is registered in `public_html/index.php` as the **uncaught exception / fatal error**
handler. It is not:

| page | what produces it | what it looks like |
|---|---|---|
| router 500 | `Router::serverError()` → `View::renderStandaloneError(500, …)` | styled, badge, “Return to Bulbula Brokers Directory” button |
| missing template | `View::render()` → `renderStandaloneError(500, 'Missing View Template')` | same styled page, different title |
| 404 | controllers → `renderStandaloneError(404, …)` | styled, “Not Found” |
| production guard | `index.php:41–50` | **plain text**, “temporarily unavailable while secure production configuration is completed” |
| **this page** | `ErrorHandler` | unstyled, single line with a request id |

Two conclusions follow, and they are facts, not guesses:

1. **PHP works, the app booted, configuration passed.** The production guard never fired,
   so `app.env=production`, `app.debug=false`, the secret is long enough, D-45 is on and an
   active administrator exists. The failure is *after* bootstrap.
2. **The failure is a thrown exception or a fatal error, not a handled error path** — it
   escaped every controller. On the public catalogue the overwhelmingly likely thrower is
   the database (`PDOException`), because that is the only thing in the request path that
   runs a string of SQL written by hand.

## 2. The cause, in order of probability

| # | Cause | Why it fits | Proof |
|---|---|---|---|
| **A** | **The deployed `BranchRepository` still contains the missing comma** that made `BASE_PUBLIC_SELECT` a syntax error (fixed in `f219feb`, merged as `3cd5783`, **not yet deployed when the report arrived**). | The home page runs three `listPublishedForHome()` calls (`DiscoveryService::getHomePayload()`), all built on `publicSelect()`. A malformed SELECT throws on `prepare()` → uncaught → this page. Every catalogue route fails; the staff console and API-free pages may still work. | `php tools/smoke_public.php` → `SQLSTATE 42000, driver code 1064` on *home listings* |
| **B** | The deployed database is older than the deployed code (`1054 Unknown column`, `1146 Missing table`). | Documented risk S-1: code shipped ahead of the schema; the 2026-10-11 dump is a different, older schema. | `php tools/smoke_public.php` → `1054`/`1146`, and `php tools/healthcheck.php` lists the missing columns |
| **C** | The database credentials/DB name in `config/env.local.json` are wrong (`1045`, `1049`, `2002`). | Every page that touches the database fails. | `php tools/healthcheck.php` → `database connection` FAIL |

Before 2026-12-01 **all three looked identical from a browser**, and `tools/healthcheck.php`
reported PASS for them: it inspected the deployment, listed tables and columns, but never
**executed** a statement the site actually runs.

## 3. What changed so it cannot happen silently again

- `tools/smoke_public.php` (new) — runs the real public read paths in order (taxonomy, areas,
  home listings ×3, full home payload, search, autocomplete, branch profile, sitemap) and on
  the first failure prints the exception class, message, `file:line`, `SQLSTATE`, the MySQL
  driver code with a plain-language meaning, and the failing SQL.
- `tools/healthcheck.php` — now ends its database section with **`public listing query
  executes`**, so the health check itself prepares and runs the listing statement.
- `src/Repositories/BranchRepository.php` — the comma fix (PR #31).
- `tests/Unit/BranchQueryTest.php` — prepares and runs the statement against the fixture, so
  the class of fault fails CI instead of production.

## 4. Run this on the host, in this order

```bash
cd ~/public_html            # or wherever index.php lives
git log --oneline -1         # is it 3cd5783 or later?
php tools/smoke_public.php   # the cause, in plain text
php tools/log_lookup.php 35c6da8c5e9cecb8b4f235d8daebeafd0   # the logged exception, same answer
php tools/healthcheck.php    # only if smoke passes and the browser still fails
```

No shell on the host? The log line is a single JSON object:

```bash
grep -m1 '35c6da8c5e9cecb8b4f235d8daebeafd0' storage/logs/bulbula*.log
```

`exception.class`, `exception.file`, `exception.line`, `exception.sqlstate` and
`exception.driver_code` name the fault exactly. Nothing user-visible is in there and
nothing here prints credentials.

## 5. Apply the fix

1. Deploy `main` at `3cd5783` or later — `git pull` in the web root. The deployment is
   `git pull` only: `vendor/` is committed and there is no build step.
2. If the smoke test reports `1054` / `1146`, the database is behind the code: apply
   `database/patches/*.sql` in the order given in `database/INSTALL_MYSQL.md` §5.
3. Clear the deployment caches from the browser (no shell needed):
   `/__flush=<app.cache_refresh_token>` — this also clears OPcache, so a stale bytecode
   cache cannot keep serving the broken file after upload.
4. Re-run `php tools/smoke_public.php`; it must end with *“OK — every public read path
   answered.”*
