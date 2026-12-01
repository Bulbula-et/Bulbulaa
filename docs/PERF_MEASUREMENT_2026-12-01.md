# Hot-path query measurement — 2026-12-01

**Why:** the archaeology register lists three performance items — **S-9** (a schema
probe on every request), **S-10** (a correlated cover-image subquery inside the
public listing SELECT) and **S-15** (a full staff scan on every production
request). Changing SQL on intuition is how a working page becomes a slow one, so
nothing is rewritten until it is measured.

**Harnesses**

| file | engine | where it runs |
|---|---|---|
| `tools/perf/query_bench.mjs` | SQLite compiled to WebAssembly (`sql.js`) | anywhere with Node — no PHP needed |
| `tools/perf/query_bench.php` | the configured database (`Database::pdo()`) | the real host, **MySQL** |

Both read the listing SQL out of `src/Repositories/BranchRepository.php` itself
(the private `publicSelect()`), so the bench cannot drift away from the code it
judges. Both are read-only.

---

## The first finding was not a performance problem

The bench refused to prepare its very first statement: `near "c": syntax error`.
`BASE_PUBLIC_SELECT` contains a `%CATEGORY_IMAGE%` token, substituted with either
`c.image_path AS primary_category_image` or `NULL AS primary_category_image` — and
the token had **no trailing comma**, so every generated SELECT read

```sql
c.icon_key AS primary_category_icon,
c.image_path AS primary_category_image      <-- no comma
c.listing_profile AS listing_profile,
```

Both substitutions are broken, so every query built on `publicSelect()` — home,
search, category, area, branch profile, the staff listing console — failed at
`prepare()`. That is a 500 on the public catalogue, and it has been there since
the token was introduced in the merge of #28 (`a4ddea2`).

Fixed by restoring the comma in the constant (`src/Repositories/BranchRepository.php`),
with two guards: `tests/Unit/BranchQueryTest.php` prepares the real statement
against the committed fixture, and asserts the token is comma-terminated in the
source (the `NULL` fallback branch is not reachable in a single PHP process
because both the probe and the select are memoised).

---

## Results — 5 000 branches, 9 980 media rows, 1 253 analytics rows

SQLite-in-WASM, 80 timed runs after 25 warm-up runs, seed fixture grown in
memory. Median / p95 in milliseconds.

| query | median ms | p95 ms |
|---|---:|---:|
| listing page (24 rows, **with** cover) | 6.382 | 7.525 |
| listing page (24 rows, **no** cover) | 1.753 | 2.192 |
| home featured (9 rows, with cover) | 7.785 | 10.167 |
| column probe (schema introspection) | 0.024 | 0.035 |
| production guard (staff scan) | 0.022 | 0.038 |
| dashboard totals (7 scalar subqueries) | 3.423 | 3.628 |
| dashboard top branches (group by) | 0.237 | 0.290 |

**Cover subquery: 4.63 ms of a 6.38 ms page — 3.6× the rest of the query.**

At the 10-branch seed size the same page is 0.43 ms, i.e. the cost grows with the
catalogue, which is the point: the bench grows the data, not the clock.

Query plans (SQLite fixture, which ships **no** indexes on `branches` or
`media_assets`):

```
listing page : SCAN br | SEARCH bz/c/a USING INTEGER PRIMARY KEY | CORRELATED SCALAR SUBQUERY 1 | SCAN m | USE TEMP B-TREE FOR ORDER BY (×2)
dashboard    : SCAN CONSTANT ROW + SCALAR SUBQUERY 1…7, each SCAN (branches, reviews, public_reports, branch_daily_analytics)
```

---

## Verdicts

| item | measured | verdict |
|---|---|---|
| **S-9** per-request `SHOW COLUMNS` | 0.024 ms, once per request (`columnExists()` memoises), and it fails soft | **Do not touch.** It is a round-trip, not a cost, and removing it would trade a real outage guard for nothing. |
| **S-15** staff scan on every production request | 0.022 ms on a staff table that holds tens of rows | **Not a performance problem.** If it is changed, it is an architecture decision (fetch the one staff row the request needs), not an optimisation — and it can wait. |
| **S-10** correlated cover subquery | 4.63 ms of 6.38 ms per page at 5 000 branches, 3.6× the query without it | **Real, but not yet proven on MySQL.** The subquery's `OR` spans two columns (`branch_id`, `business_id`), which defeats a single index, and its `ORDER BY` sorts on a computed key, so it filesorts. Measure with `tools/perf/query_bench.php` on the host before rewriting. |

## What this bench cannot tell you

- **It is not MySQL.** SQLite-in-WASM has different plan choices, no buffer pool,
  and a different cost model. Absolute microseconds are indicative; the ratio
  between the two listing variants and the shape of the plan are the findings.
- **The fixture has no indexes.** `idx_listing_browse`, `idx_branch_pub_area`,
  `idx_media_branch_active` and `idx_media_biz_active` exist in
  `database/schema_v1_mysql.sql` but not in `storage/bulbula_v1.sqlite`, so the
  `SCAN br` / `SCAN m` lines above are a worst case, not production.
- Production numbers therefore come from `tools/perf/query_bench.php`, which
  prints the driver, the row counts, median/p95 and `EXPLAIN` per query.

## Reproduce

```bash
# no PHP needed
npm install sql.js --no-save
node tools/perf/query_bench.mjs --runs=150 --branches=5000

# on the host, against the real database
php tools/perf/query_bench.php --runs=150
```
