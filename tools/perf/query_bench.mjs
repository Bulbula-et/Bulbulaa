/**
 * Query bench for the Bulbula hot paths.
 *
 * Why this exists: the archaeology pass flagged three performance items
 * (S-9 SHOW COLUMNS per request, S-10 the correlated cover-image subquery,
 * S-15 the staff scan on every production request). Changing SQL without
 * numbers is guessing, so this harness measures the real statements against
 * the committed SQLite fixture and against a synthetic catalogue large enough
 * for growth effects to show.
 *
 * The SQL is read out of src/Repositories/BranchRepository.php, so the bench
 * cannot drift away from the code it is judging.
 *
 * Run:  npm install sql.js --no-save
 *       node tools/perf/query_bench.mjs [--runs=150] [--branches=5000]
 *
 * Engine caveat: this runs SQLite compiled to WebAssembly, not MySQL. Treat
 * the absolute microseconds as indicative and the *ratios* and query plans as
 * the finding. tools/perf/query_bench.php repeats the same measurements against
 * the real database on the server.
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const args = Object.fromEntries(
  process.argv.slice(2).map((a) => {
    const [k, v] = a.replace(/^--/, '').split('=');
    return [k, v ?? 'true'];
  }),
);
const RUNS = Number(args.runs ?? 150);
const TARGET_BRANCHES = Number(args.branches ?? 5000);

const { default: initSqlJs } = await import('sql.js');
const SQL = await initSqlJs();

function readPhpConstant(file, name, startMarker) {
  const text = fs.readFileSync(path.join(root, file), 'utf8');
  const start = text.indexOf(startMarker);
  if (start === -1) throw new Error(`${name} not found in ${file}`);
  const open = text.indexOf('"', start);
  const close = text.indexOf('";', open);
  return text.slice(open + 1, close);
}

// The production SELECT, straight from the repository.
let publicSelect = readPhpConstant('src/Repositories/BranchRepository.php', 'BASE_PUBLIC_SELECT', 'BASE_PUBLIC_SELECT =');
publicSelect = publicSelect.replace('%CATEGORY_IMAGE%', 'c.image_path AS primary_category_image');

const withoutCover = publicSelect.replace(
  /\(\s*SELECT m\.file_path[\s\S]*?\) AS cover_image_url/,
  'NULL AS cover_image_url',
);
if (withoutCover === publicSelect) throw new Error('cover-image subquery not located — bench would lie');

const ACTIVE = "(br.publication_status = 'PUBLISHED' AND br.availability_status IN ('AVAILABLE','RESERVED') AND (br.expires_at IS NULL OR br.expires_at > CURRENT_TIMESTAMP))";

const QUERIES = {
  'listing page (24 rows, with cover)': `${publicSelect} WHERE ${ACTIVE} ORDER BY br.published_at DESC, br.id DESC LIMIT 24`,
  'listing page (24 rows, no cover)': `${withoutCover} WHERE ${ACTIVE} ORDER BY br.published_at DESC, br.id DESC LIMIT 24`,
  'home featured (9 rows, with cover)': `${publicSelect} WHERE ${ACTIVE} ORDER BY br.published_at DESC, br.id DESC LIMIT 9`,
  'column probe (SHOW COLUMNS equivalent)': 'PRAGMA table_info(categories)',
  'production guard (staff scan)': 'SELECT email, role, password_hash, totp_enabled, totp_secret_enc FROM staff_users WHERE is_active = 1',
  'dashboard totals (7 scalar subqueries)': `SELECT
      (SELECT COUNT(*) FROM branches WHERE publication_status = 'PUBLISHED') AS published_branches,
      (SELECT COUNT(*) FROM branches WHERE publication_status = 'PUBLISHED' AND is_verified = 1) AS verified_branches,
      (SELECT COUNT(*) FROM branches WHERE publication_status IN ('DRAFT', 'PENDING_QC')) AS draft_or_qc_branches,
      (SELECT COUNT(*) FROM reviews WHERE status = 'PENDING_MODERATION') AS pending_reviews,
      (SELECT COUNT(*) FROM public_reports WHERE workflow_status = 'OPEN') AS open_reports,
      (SELECT COALESCE(SUM(profile_views), 0) FROM branch_daily_analytics) AS total_profile_views,
      (SELECT COALESCE(SUM(action_call_clicks + action_map_clicks + action_website_clicks), 0) FROM branch_daily_analytics) AS total_contact_actions`,
  'dashboard top branches (group by)': `SELECT br.branch_name_en, bz.name_en AS business_name_en,
      SUM(bda.profile_views) AS views, SUM(bda.action_call_clicks) AS calls, SUM(bda.action_map_clicks) AS directions
    FROM branch_daily_analytics bda
    INNER JOIN branches br ON br.id = bda.branch_id
    INNER JOIN businesses bz ON bz.id = br.business_id
    GROUP BY bda.branch_id, br.branch_name_en, bz.name_en ORDER BY views DESC LIMIT 10`,
};

function loadDb(scaleBranches) {
  const db = new SQL.Database(fs.readFileSync(path.join(root, 'storage/bulbula_v1.sqlite')));
  // The fixture predates the category-image migration; production has it.
  try { db.run('ALTER TABLE categories ADD COLUMN image_path TEXT NULL'); } catch {}

  const current = db.exec('SELECT COUNT(*) FROM branches')[0].values[0][0];
  if (scaleBranches > current) grow(db, current, scaleBranches);
  return db;
}

function insertFromTemplate(db, table, templateRow, overrides) {
  const cols = Object.keys(templateRow).filter((c) => c !== 'id');
  const sql = `INSERT INTO ${table} (${cols.join(',')}) VALUES (${cols.map(() => '?').join(',')})`;
  db.run(sql, cols.map((c) => (c in overrides ? overrides[c] : templateRow[c])));
}

function grow(db, from, to) {
  const branch = db.exec('SELECT * FROM branches LIMIT 1')[0];
  const bCols = branch.columns;
  const branchRow = Object.fromEntries(bCols.map((c, i) => [c, branch.values[0][i]]));

  const business = db.exec('SELECT * FROM businesses LIMIT 1')[0];
  const bizRow = Object.fromEntries(business.columns.map((c, i) => [c, business.values[0][i]]));

  const areaId = db.exec('SELECT id FROM areas LIMIT 1')[0].values[0][0];
  const catId = db.exec('SELECT id FROM categories LIMIT 1')[0].values[0][0];
  const staffId = db.exec('SELECT id FROM staff_users LIMIT 1')[0].values[0][0];
  const permissionId = db.exec('SELECT id FROM business_permissions LIMIT 1')[0].values[0][0];

  db.run('BEGIN');
  for (let i = from; i < to; i++) {
    const bizId = 100000 + i;
    insertFromTemplate(db, 'businesses', bizRow, {
      id: bizId,
      slug: `bench-business-${i}`,
      name_en: `Benchmark Brokerage ${i}`,
      primary_category_id: catId,
      created_by_staff_id: staffId,
      lifecycle_status: 'ACTIVE',
    });
    insertFromTemplate(db, 'branches', branchRow, {
      id: 100000 + i,
      business_id: bizId,
      branch_slug: `bench-branch-${i}`,
      branch_name_en: `Benchmark Listing ${i}`,
      area_id: areaId,
      active_permission_id: permissionId,
      publication_status: 'PUBLISHED',
      availability_status: 'AVAILABLE',
      offer_type: i % 2 === 0 ? 'SALE' : 'RENT',
      price_amount: 1000000 + i * 1000,
      published_at: '2026-11-01 00:00:00',
    });
    // Every listing gets two gallery photos so the cover subquery has real work.
    for (const [n, suffix] of [[0, ''], [1, '-b']]) {
      db.run(
        `INSERT INTO media_assets (id, business_id, branch_id, permission_id, media_type, file_path, alt_text_en, display_order, uploaded_by_staff_id)
         VALUES (?, ?, ?, ?, 'GALLERY_PHOTO', ?, ?, ?, ?)`,
        [100000 + i * 2 + n, bizId, 100000 + i, permissionId, `storage/uploads/bench-${i}${suffix}.jpg`, `Benchmark Listing ${i}`, n, staffId],
      );
    }
    if (i % 4 === 0) {
      db.run(
        `INSERT INTO branch_daily_analytics (branch_id, metric_date, surface, profile_views, action_call_clicks, action_map_clicks, action_website_clicks)
         VALUES (?, ?, ?, ?, ?, ?, ?)`,
        [100000 + i, `2026-11-${String((i % 28) + 1).padStart(2, '0')}`, 'WEB', i % 40, i % 7, i % 5, i % 3],
      );
    }
    if (i % 5 === 0) {
      db.run(
        'INSERT INTO search_query_logs (query_normalized, results_count, surface, created_at) VALUES (?, ?, ?, ?)',
        [`bench query ${i % 300}`, i % 3 === 0 ? 0 : 4, 'WEB', '2026-11-20 10:00:00'],
      );
    }
  }
  db.run('COMMIT');
}

function time(fn) {
  const t0 = process.hrtime.bigint();
  fn();
  return Number(process.hrtime.bigint() - t0) / 1e6;
}

function bench(db, sql) {
  const stmt = db.prepare(sql);
  stmt.step();
  stmt.getAsObject();
  stmt.free();
  for (let i = 0; i < 25; i++) db.exec(sql);
  const samples = [];
  for (let i = 0; i < RUNS; i++) samples.push(time(() => db.exec(sql)));
  samples.sort((a, b) => a - b);
  return {
    median: samples[Math.floor(samples.length / 2)],
    p95: samples[Math.floor(samples.length * 0.95)],
  };
}

function plan(db, sql) {
  try {
    return db.exec('EXPLAIN QUERY PLAN ' + sql)[0].values.map((r) => r.slice(3).join(' ')).join(' | ');
  } catch (e) {
    return 'plan unavailable: ' + e.message;
  }
}

const results = [];
for (const [label, scale] of [['seed fixture', 0], [`${TARGET_BRANCHES} branches`, TARGET_BRANCHES]]) {
  const db = loadDb(scale);
  const counts = db.exec(`SELECT
      (SELECT COUNT(*) FROM branches), (SELECT COUNT(*) FROM businesses),
      (SELECT COUNT(*) FROM media_assets), (SELECT COUNT(*) FROM branch_daily_analytics)`)[0].values[0];
  console.log(`\n## ${label} — branches ${counts[0]}, businesses ${counts[1]}, media ${counts[2]}, analytics rows ${counts[3]}`);
  console.log('| query | median ms | p95 ms |');
  console.log('|---|---:|---:|');
  for (const [name, sql] of Object.entries(QUERIES)) {
    const r = bench(db, sql);
    results.push({ label, name, ...r });
    console.log(`| ${name} | ${r.median.toFixed(3)} | ${r.p95.toFixed(3)} |`);
  }
  console.log('\nplans:');
  for (const key of ['listing page (24 rows, with cover)', 'dashboard totals (7 scalar subqueries)']) {
    console.log(`- ${key}: ${plan(db, QUERIES[key])}`);
  }
  db.close();
}

const find = (label, name) => results.find((r) => r.label === label && r.name === name);
const large = `${TARGET_BRANCHES} branches`;
const withCover = find(large, 'listing page (24 rows, with cover)');
const noCover = find(large, 'listing page (24 rows, no cover)');
if (withCover && noCover) {
  console.log(`\ncover subquery cost at ${large}: ${(withCover.median - noCover.median).toFixed(3)} ms per 24-row page (${(withCover.median / Math.max(noCover.median, 0.0001)).toFixed(2)}x)`);
}
