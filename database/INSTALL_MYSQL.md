# Installing Bulbula on MySQL / MariaDB (cPanel + phpMyAdmin)

This replaces the two mistakes that produced the `#1064 … near '<?php'` error:

1. **`database/migrations/*.php` are PHP programs, not SQL.** phpMyAdmin cannot run them.
   The only SQL file you import is `database/schema_v1_mysql.sql` (and, optionally,
   `database/seeds/seed_v1_pilot.sql`).
2. **The database you currently have is an older prototype**, not this schema. Its tables
   share names with the real ones but have different columns (`branches.label`,
   `branches.status`, `categories.name`, `permission_records`, `audit_entries`, …).
   It holds no business data — only 16 rows in a `migrations` bookkeeping table.

---

## 0. Back up first

phpMyAdmin → your database → **Export** → *Quick* → **Go**. Keep the `.sql` file.

## 1. Start from a clean schema

The prototype tables must be **completely gone** before the schema is imported. If any of
them survives, MySQL keeps the old version (because of `IF NOT EXISTS`) and the next error
is `#1005 … errno: 150 "Foreign key constraint is incorrectly formed"` — the new child
tables then reference a `categories` / `areas` / `businesses` whose id types do not match.

**Option A — new database (recommended, non-destructive)**

cPanel → **MySQL® Databases** → create e.g. `arkeonet_bulbula` → create a user → **Add User to Database** with *All Privileges*. Skip to step 2.

**Option B — empty the existing database**

Either:

- phpMyAdmin → select `arkeonet_bulbulaet` → **Operations** → *Drop the database* → then
  recreate it; **or**
- phpMyAdmin → **SQL** tab → paste the **whole** contents of
  `database/reset_legacy_prototype.sql` → **Go** (one script, not statement by statement —
  the `FOREIGN_KEY_CHECKS` wrapper and the child-first order are what make it work).

Either way the database must end up with **zero tables**:

```sql
SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE();  -- 0
```

**How to tell you are still on the prototype** (`#1451` on `DROP TABLE sub_cities` and
`#1005` on `category_aliases` both mean “old tables still there”):

```sql
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND ((TABLE_NAME = 'categories' AND COLUMN_NAME = 'id')
    OR (TABLE_NAME = 'branches'   AND COLUMN_NAME = 'status'));
```

| Result | Meaning |
| --- | --- |
| `categories.id = bigint(20) unsigned` and a `branches.status` row exists | still the prototype — reset again |
| `categories.id = int(10) unsigned` and no `branches.status` row | correct V1 schema |

## 2. Import the schema (the real SQL file)

phpMyAdmin → select the database → **Import** tab → *Choose File* →
`database/schema_v1_mysql.sql` → **Go**.

That file is plain SQL: 26 tables, `CREATE TABLE IF NOT EXISTS`, foreign keys applied at the
end. Expect “Import has been successfully finished, 26 queries executed”.

## 3. Load the demo catalogue (optional)

Import `database/seeds/seed_v1_pilot.sql` the same way — 3 brokers, 10 listings
(including one **SOLD** and one **RENTED** record), QC rows, timeline, one sponsored campaign.

Skip this on a real launch; add real listings from the staff console instead.

## 4. Point the app at the database

Create `config/env.local.json` on the server (never committed) and override only what differs:

```json
{
  "app": {
    "env": "production",
    "debug": false,
    "url": "https://your-domain.example",
    "secret_key": "<64 random characters>"
  },
  "database": {
    "driver": "mysql",
    "host": "localhost",
    "port": 3306,
    "database": "arkeonet_bulbula",
    "username": "arkeonet_bulbula",
    "password": "<db password>",
    "charset": "utf8mb4"
  }
}
```

`database.driver` must be `mysql`; the SQLite fallback is only for the local preview.

## 5. Upgrading a host that has no shell access (phpMyAdmin)

`database/migrations/*.php` cannot be imported, and a host without SSH has no way to run
them. `database/patches/` holds the SQL equivalents. Apply them **in filename order**, once,
in phpMyAdmin → **SQL** (or **Import**):

| Order | Patch | Adds |
|---|---|---|
| 1 | `2026_11_29_listing_catalogue.sql` | `categories.listing_profile`, the 17 listing columns on `branches` (offer type, price, item attributes), 2 indexes |
| 2 | `2026_11_29_listing_availability.sql` | `branches.availability_status` and the closure record, 1 index |
| 3 | `2026_11_29_listing_status_history.sql` | the `listing_status_history` table |
| 4 | `2026_11_29_category_image.sql` | `categories.image_path` |

Every patch asks `information_schema` before it changes anything, so re-running one is
harmless, and running `php database/migrate.php migrate` later still works: the migrations
check the same things and then record themselves in `schema_migrations`.

If a page still fails after importing, run `php tools/healthcheck.php` (CLI) or open
`/staff` and read the schema notice; both compare the applied migration set with the files.

## 6. Record migration state (optional, needs CLI)

Only if you have SSH/Terminal and `vendor/` present:

```bash
php database/migrate.php status     # every migration should say PENDING or APPLIED
php database/migrate.php migrate
```

The migrations are guarded (`ADD COLUMN` only when missing, `CREATE TABLE IF NOT EXISTS`),
so running them after importing the schema is safe and simply records the versions in
`schema_migrations`. The running site does **not** read that table, so skipping this step
does not break anything.

## 7. Verify

Run in phpMyAdmin → **SQL**:

```sql
SELECT COUNT(*) AS tables_now
FROM information_schema.tables
WHERE table_schema = DATABASE();          -- expect 26 (27 once migrate ran)

SHOW COLUMNS FROM branches LIKE 'availability_status';   -- must exist (VARCHAR)
SHOW COLUMNS FROM categories LIKE 'listing_profile';     -- must exist (VARCHAR)
SELECT COUNT(*) FROM listing_status_history;             -- 0 before seed, 13 after seed
SELECT availability_status, COUNT(*) FROM branches GROUP BY 1;
```

Then open the site: the homepage should list apartments/villa/cars with prices,
and `/search?offer_type=RENT` should filter to rentals.

---

## Why not just `php database/migrate.php migrate` on the old prototype?

The migrations are additive; they assume the V1 base tables exist. Against the prototype
they would add listing columns to the **wrong** `branches` table while `staff_users`,
`verification_reviews`, `media_assets`, `system_gates`, etc. would still be missing — the
app would fail on the first query. The base schema has to be correct first.

## Why the seed file is safe to import on MariaDB 11.4

Every literal in the seed matches its `ENUM(...)` definition (`OPERATOR`/`ADMINISTRATOR`,
lifecycle status, `PUBLISHED`, `PASSED`, `GRANTED`, `ACTIVE`, `OPEN`). The whole seed was
checked against the schema's enumerations before this file was added.

---

## 8. “Something went wrong” (Service unavailable page)

That page comes from the application's own error handler (`src/Core/ErrorHandler.php`), so
PHP is running and the app booted — something failed afterwards. It always prints a request
id; the cause is written to the log next to it.

**Read the log entry** (JSON, one object per line):

```bash
grep '820ea43633d09d1d3714b5d85370cc0a' storage/logs/bulbula.log
```

Look at `exception.class`, `exception.file`, `exception.line` and the first `trace` frame.
The message itself is hashed, but class + file + line identify the failure precisely, and
database failures also carry `exception.sqlstate` and `exception.driver_code`:

| `driver_code` | Meaning |
| --- | --- |
| 1045 | Access denied for user — wrong username/password, or user not attached to the database |
| 1049 | Unknown database — `database.database` does not exist |
| 1146 | Table doesn't exist — schema not imported into *this* database |
| 1054 | Unknown column — the table exists but is the old prototype shape |
| 1064 | Syntax error — the deployed PHP file is not the one that was tested (see §8.1) |
| 2002 | Cannot connect — wrong host (use `localhost` on cPanel) |

**Run the health check** (cPanel → Terminal, or any shell in the web root):

```bash
php tools/healthcheck.php
```

It reports PASS/FAIL for: PHP version and extensions, `vendor/`, Monolog/PHPMailer/Google
client, `env.local.json`, production-config guard, the database connection, all 26
application tables, the listing columns this code expects, **whether the public listing
query actually executes**, staff accounts, and writable `storage/*` directories. It never
prints credentials. Exit code 0 means “the app can serve”.

### 8.1 When the page appears but the health check is green

The health check inspects the deployment; it does not render a page. If it passes and the
browser still shows “Something went wrong”, reproduce the request:

```bash
php tools/smoke_public.php
```

It runs the real public read paths (taxonomy, areas, home listings, search, autocomplete,
branch profile, sitemap) and stops on the first failure with the exception class, message,
`file:line`, `SQLSTATE`, the MySQL driver code and the failing SQL::

```
FAIL home listings, 9 rows (the listing SELECT)
       PDOException: SQLSTATE[42000]: Syntax error or access violation: 1064 …
       at …/src/Repositories/BranchRepository.php:…
       SQLSTATE 42000, driver code 1064
       -> syntax error — this file is not the one that was tested; check the deployment
```

`1064` on the listing query means the deployed `BranchRepository.php` is older than
`main` — the `%CATEGORY_IMAGE%` token lost its comma between commits and turned the public
SELECT into a syntax error. `git pull` (commit `3cd5783` or later), then flush through the
browser with `/__flush=<app.cache_refresh_token>` so OPcache drops the old bytecode.

| Log shows | Meaning | Fix |
| --- | --- | --- |
| `PDOException … Unknown database` | `database.database` in `env.local.json` is wrong | use the exact cPanel DB name (`account_dbname`) |
| `PDOException … Access denied` | wrong user/password, or the user is not attached to the DB | cPanel → MySQL Databases → Add User to Database |
| `PDOException … Table '…branches' doesn't exist` | schema never imported | step 2, then check `SELECT COUNT(*) … information_schema.tables` = 26 |
| `PDOException … Unknown column 'br.availability_status'` | schema is the old prototype | step 1 reset, then re-import |
| `Error … Class "Monolog\Logger" not found` | `vendor/` missing on the server | `composer install` locally, commit `vendor/`, pull |
| `RuntimeException … Unable to create secure log directory` | `storage/` not writable | `chmod 0750 storage storage/*` with the correct owner |
| `RuntimeException … checksum has changed` | a migration file was edited after being applied | restore the file, or add a new migration |

If you see the **plain-text** message “Bulbula.et is temporarily unavailable while secure
production configuration is completed.”, that is a different guard: `app.env` is
`production` but a production setting is unsafe (secret too short, staff login or 2FA gate
off, debug on, or `database.driver` not `mysql`). The health check lists the exact problems.

---

## 9. Upgrading an existing V1 database to the listings release

Symptom (from `php tools/healthcheck.php`): the base tables exist and hold data, but

```
FAIL all 26 application tables      missing: listing_status_history
FAIL column categories.listing_profile    schema is older than this code
FAIL column branches.offer_type           schema is older than this code
FAIL column branches.price_amount         schema is older than this code
FAIL column branches.availability_status  schema is older than this code
FAIL column branches.final_price_amount   schema is older than this code
```

The database was built before the listing release. **Do not re-import the schema** — that
would be a fresh install and you would lose data. Apply the migrations, which are additive
and guarded (they only add what is missing):

```bash
php database/migrate.php status     # 12 migrations: baseline + 8 account/email + 3 listing
php database/migrate.php migrate
php tools/healthcheck.php           # must end with 0 failure(s)
```

`migrate` records every version in `schema_migrations` and preserves all rows. The baseline
migration only verifies that the core tables exist — it never drops anything.

### After the upgrade

1. **Reload the site.** Existing listings render with `For sale` and `Price on request`
   until you fill in the real offer and price.
2. **Give the categories their item family** (the migration defaults everything to
   `GENERIC`, which means “no property/vehicle fields”):

   ```sql
   SELECT id, parent_id, slug, name_en FROM categories ORDER BY id;
   ```

   Then, matching your own slugs:

   ```sql
   UPDATE categories SET listing_profile = 'PROPERTY'
    WHERE slug IN ('property', 'houses-for-sale', 'apartments-for-rent', 'commercial-space');
   UPDATE categories SET listing_profile = 'VEHICLE'
    WHERE slug IN ('vehicles', 'cars-for-sale', 'cars-for-rent', 'trucks-buses');
   UPDATE categories SET listing_profile = 'LAND'
    WHERE slug IN ('land-plots', 'residential-land', 'commercial-land');
   -- everything else stays GENERIC
   ```

3. **Optional: give pre-existing listings a first timeline entry** so the history page is
   not empty for them:

   ```sql
   INSERT INTO listing_status_history
       (branch_id, event_type, from_publication_status, to_publication_status,
        from_availability_status, to_availability_status, actor_type, reason_code, notes)
   SELECT br.id, 'CREATED', NULL, br.publication_status, NULL, br.availability_status,
          'SYSTEM', 'BACKFILL', 'Baseline record created during the listings upgrade'
   FROM branches br
   WHERE NOT EXISTS (SELECT 1 FROM listing_status_history h WHERE h.branch_id = br.id);
   ```

4. Open `/staff/listings` and set offer, price and item attributes on the existing rows,
   then continue with normal QC/publish.


---

## 10. Creating the staff administrator

Until an administrator exists, nobody can open `/staff/users`. Use the CLI:

```bash
php tools/create_staff.php --list
```

That prints every staff account with its role and whether two-factor is enrolled.

```bash
php tools/create_staff.php --email=you@yourdomain.com --name="Your Name" --role=ADMINISTRATOR
```

The password is prompted twice with echo off (12 characters minimum, known pilot passwords
refused). Then sign in at `/staff/login`: the console asks for a two-factor code, shows a QR
code, and the account is enrolled once you enter the 6-digit code. That enrollment is gate
D-45 and is required once per account.

Useful variants:

```bash
php tools/create_staff.php --list                                   # audit existing accounts
php tools/create_staff.php --email=admin@… --reset-password         # take over an existing account
php tools/create_staff.php --email=ops@… --name="Ops" --role=OPERATOR
```

Every run writes a `STAFF_ACCOUNT_CREATED` / `STAFF_PASSWORD_RESET` row to `audit_logs`
(`actor_type = SYSTEM`), and never prints the password. Once you are signed in, further
accounts, suspensions, password resets and 2FA recovery are all handled inside
`/staff/users`.

---

## 11. Creating the administrator from SQL (no shell access)

`tools/create_staff.php` is the preferred path. On a host without a shell — or when you
only have phpMyAdmin — insert the row directly. The table is `staff_users`; there is no
separate role table, and `ADMINISTRATOR` **is** the super-admin role.

**Step 1 — generate a bcrypt hash.** PHP's `password_verify()` reads bcrypt (`$2a$`/`$2y$`)
and Argon2id, nothing else. Never store a plain password and never reuse the pilot
passwords: the production guard refuses to serve the site while any active staff account
still uses `password` or `BulbulaStaff2026!`.

```bash
php -r "echo password_hash('PASTE-YOUR-PASSWORD', PASSWORD_BCRYPT, ['cost' => 12]), PHP_EOL;"
```

That prints something like `$2a$12$X6MTz…` (60 characters, starting `$2a$12$`).

**Step 2 — insert the account** (phpMyAdmin → SQL). Replace the two placeholders; the
password must be at least 12 characters.

```sql
INSERT INTO staff_users (email, full_name, role, password_hash, totp_secret_enc, totp_enabled, is_active)
VALUES (
    'owner@yourdomain.com',
    'Owner',
    'ADMINISTRATOR',
    '$2a$12$REPLACE_WITH_THE_HASH_FROM_STEP_1',
    NULL,
    0,
    1
)
ON DUPLICATE KEY UPDATE
    full_name       = VALUES(full_name),
    role            = 'ADMINISTRATOR',
    password_hash   = VALUES(password_hash),
    totp_secret_enc = NULL,
    totp_enabled    = 0,
    is_active       = 1;
```

The `ON DUPLICATE KEY UPDATE` makes it safe to re-run: if the email already exists, it
resets that account's password and re-enables it instead of failing on the unique key.

**Step 3 — sign in.** `/staff/login` with that email and password. Gate D-45 requires
two-factor authentication: the console shows a QR code and enrols the account the first
time you enter a 6-digit code. Keep the authenticator entry — losing it needs a database
reset (`totp_enabled = 0, totp_secret_enc = NULL`, then sign in again).

**Step 4 — confirm it took.**

```sql
SELECT id, email, role, is_active, totp_enabled, created_at FROM staff_users ORDER BY id;
```

Then `php tools/healthcheck.php` — the production guard needs at least one active
`ADMINISTRATOR`.

**Never commit a working hash.** A bcrypt hash of a known password in the repository is a
backdoor (this project has already removed one, S-23): the hash belongs in the database,
not in `database/`, `config/` or a patch file.
