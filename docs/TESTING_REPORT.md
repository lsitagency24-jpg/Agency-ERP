# Testing Report — Phase 01

Date: 2026-12-08. Environment: **sandbox only** (Ubuntu 24.04, PHP 8.3, Node 22, Chromium via Playwright). Nothing below was run against the live server. Results are exactly what was executed.

| # | Check | Tool | Result |
|---|-------|------|--------|
| 1 | Backend feature + unit tests (27 tests, 102 assertions) on SQLite in-memory | `php artisan test` | **PASS** |
| 2 | Same 27 tests on a real **MariaDB 10.11** database (utf8mb4) | `php artisan test` with `DB_CONNECTION=mariadb` | **PASS** |
| 3 | Migrations from empty on MariaDB 10.11; `lsit:setup` twice (second run changed nothing); `lsit:audit-verify` | artisan | **PASS** |
| 4 | Frontend unit tests: EN/BN key parity, placeholder parity, formatters (BDT minor units, Asia/Dhaka, Bangla names) — 7 tests | `npm test` (Vitest) | **PASS** |
| 5 | TypeScript strict type-check | `npm run typecheck` | **PASS** |
| 6 | Production build | `npm run build` | **PASS** (≈ 335 kB JS / 103 kB gzip, 26 kB CSS) |
| 7 | Real-browser run, 22 checks, Chromium 1366×800 and 375×740 (`tests/e2e/browser-check.cjs`) | Playwright | **PASS** 22/22 |

## What the automated tests prove
Login success/failure with identical generic error for unknown user and wrong password; inactive users blocked; throttling (429 + Retry-After); session id changes on login; logout audited; no password or raw login identifier in audit logs; no public registration route; honest 503 when mail is not configured; password rules; 401 for guests on every protected API; company and branch isolation including 404 (not 403) for other companies' records; employees get 403 on settings/audit; context switching to a foreign company refused; server redirects for URL typing (guest and unauthorised); security headers (CSP, nosniff, frame); setup idempotent and creates no users; BDT 3,000 threshold stored as `300000` minor units in settings; audit hash chain verifies and detects tampering; audit rows immutable via the model; secrets redacted; `lsit:create-admin` refuses a duplicate email, never prints the password, writes the credential file with mode 0600; `.env`/vendor/etc. not inside `public/`.

Browser checks: guest redirect, wrong password message, CEO dashboard, no fake finance numbers (clear "not shown" notice), 6 companies listed, dark theme, Bangla switch, deep-link and reload on nested routes, settings shows ৳ 3,000, audit page shows events, skip-link first in tab order, sign-out confirmation dialog, API 401 after sign-out, company-manager redirect away from `/settings` and API limited to own company, no horizontal scroll at 375 px, mobile drawer opens, no unexpected console errors (the only filtered messages are the deliberate 401s).

## Defects found and fixed during testing
1. **Security: unknown-username sign-in returned HTTP 500** (the dummy hash used for timing-equalisation was not a valid bcrypt string). That would have revealed which accounts exist. Fixed; covered by `test_wrong_password_and_unknown_user_give_identical_generic_error`.
2. Mobile layout overflowed horizontally (wide table inside a grid cell). Fixed (`min-w-0`, single-column grid); re-verified.
3. Desktop showed the mobile hamburger / mobile showed the collapse button (utility-class conflict). Fixed; re-verified.
4. A test assumption was wrong: `lsit:create-admin` refuses duplicate **emails**, it does not limit the number of administrators. Test corrected to match the real, intended rule.

## NOT EXECUTED (do not treat as passed)
- Anything on the live server / plush preview (no deployment has happened).
- MariaDB **12.3** (the version reported by the host); only 10.11 was tested.
- Real email delivery and the full password-reset-by-email flow (no mail transport configured).
- Firefox, Safari, real phones; automated accessibility scanner (axe/Lighthouse). Colour pairs were measured by hand; keyboard skip link and dialog were checked in Chromium only.
- Load / performance, backup and restore, penetration testing.
- Two-factor authentication (not built).
- Verification that the WordPress site is unchanged after deployment (nothing deployed).

---

# Testing Report — Phase 02 (Company, Branch & Dynamic Business Management)

Date: 2026-12-08. Environment: **sandbox only**. Nothing below was run on the live server. Results are exactly what was executed.

| # | Check | Tool | Result |
|---|-------|------|--------|
| 1 | 71 backend tests (451 assertions) on SQLite in-memory | `php artisan test` | **PASS** 71/71 |
| 2 | The same 71 tests on MariaDB 10.11 (temporary DB, later dropped) | `php artisan test`, `DB_CONNECTION=mariadb` | **PASS** 71/71 |
| 3 | Frontend unit tests (11: EN/BN parity, formatters, money parsing) | `npm test` | **PASS** 11/11 |
| 4 | TypeScript strict check | `npm run typecheck` | **PASS** |
| 5 | Production build | `npm run build` | **PASS** (≈ 418 kB JS / 121 kB gzip) |
| 6 | Real-browser run, 44 checks, Chromium: desktop, mobile 375 px (no horizontal overflow), dark, Bangla, manager restrictions, double-click create sends exactly 1 request, logo shown, lifecycle, switcher persistence (`tests/e2e/phase02-check.cjs`) | Playwright | **PASS** 44/44 |
| 7 | **Upgrade simulation A:** Phase 01 SQLite DB (built from commit f069a22, with admin edits) → Phase 02 `migrate` + `lsit:setup`: 6 companies, 7 branches, 1 user, password hash, audit chain, edited names and threshold 300000 preserved; CEO +13 permissions; Company Manager got no create permission | artisan | **PASS** |
| 8 | **Upgrade simulation B:** in-place ALTER on populated MariaDB tables | artisan | **PASS** |
| 9 | **Updater simulation:** pre-flight, SQL backup, folder swap, migrate, setup, audit-verify, self-delete on MariaDB; forced failure → automatic rollback and old code still works on migrated DB | `deploy/phase02-updater.php` in /tmp | **PASS** (sandbox only) |

## What the tests prove (Phase 02)
Company create/edit/activate/deactivate/archive/restore with audit rows and no-op updates writing none; invalid transitions → 422; no DELETE routes (405); unique codes; search/filter/sort/pagination; creation is one transaction (initial unit + modules + audit); threshold stored as integer minor units, inheritance Global→Company→Branch, permission-gated; logo accepts png/jpg/webp, rejects SVG, oversize and fake images, never exposes paths; branch rules (unique code per company, primary unit, company immutable, inactive company cannot get branches); business types (generated immutable code, archive/restore, template edit does not change companies); module registry (planned never operational, essential modules locked, template idempotent and non-destructive); company manager isolation (403/404, no state change); guests get 401; "All companies" only for group-wide users; EN/BN key parity; audit hash chain still verifies.

## Defects found and fixed during Phase 02 testing
Guests received 404 instead of 401 on bound routes; company-name sort differed between SQLite and MariaDB; module checklist counted core modules as 0; updater simulation exposed dev `bootstrap/cache` files in the release (excluded) and unrestored `robots.txt`/`theme-init.js` on rollback (now backed up and restored).

## NOT EXECUTED (do not treat as passed)
- **Any deployment or test on the live server** (blocked, see K-18); no live smoke test; no live browser run.
- Production backup (could not be created/verified from the sandbox).
- MariaDB 12.3; Firefox/Safari/real phones; axe/Lighthouse; real email; load/performance tests; updater on real Hostinger hosting.

## Addendum — Git auto-deploy support (v0.2.1), sandbox only
| Check | Result |
|---|---|
| 6 new PHPUnit tests for `lsit:post-deploy` + backup (no-op without version, backup before update, same version is no-op, new version re-runs, failed backup stops and gives up after 3 attempts then `--force` works, first-run data-folder preparation copies and never moves, refuses without `.env`). Two of them need a code folder without `.env` and are skipped on the dev sandbox; they pass (6/6) when `.env` is temporarily moved | **PASS** (full suite 75 passed + 2 skipped = 77; 6/6 with `.env` moved) |
| Simulated deploy: built `deploy` tree (8,179 files) copied into a fake web root; cron command run 3×: first run backup (26 tables, 151 rows) → migrate → setup → audit-verify → OK; second and third runs no-ops; Phase 01 data (6 companies, 1 user) intact; new columns present | **PASS** (SQLite) |
| Same tree served by **Apache + PHP 8.3 with the root .htaccess**: `/login` 200, `/api/v1/me` 401, `/.env` `/artisan` `/composer.json` `/DEPLOY_VERSION` `/storage/logs/laravel.log` 403, `/vendor/autoload.php` and `/config/app.php` do not return files; real sign-in 200, 6 companies listed, logo upload 200 and stored under `lsit-data` | **PASS** (Apache, sandbox) |
**NOT EXECUTED:** anything on Hostinger/LiteSpeed; MariaDB for this flow (the backup writer's MariaDB branch `SHOW CREATE TABLE` is untested here, though the earlier updater used the same approach); cron on the real host; concurrent-visitor behaviour during a real deploy.

# Testing Report — Phase 03 (Users, Managers, Employees, Permissions)
| # | Check | Result |
|---|---|---|
| 1 | `php artisan test` on SQLite | **PASS** 95 passed, 2 skipped (97) |
| 2 | Same suite on MariaDB 10.11 (temporary DB, dropped) | **PASS** 95 passed, 2 skipped |
| 3 | `npm test` (Vitest) | **PASS** 11/11 (no new unit tests; UI covered by the browser run) |
| 4 | `npm run typecheck`, `npm run build` | **PASS** |
| 5 | Browser run `tests/e2e/phase03-check.cjs` (Chromium, desktop 1366 + mobile 390, English + Bangla + dark) | **PASS** 23 checks incl. forced password change, double-click create, suspend, role matrix, scoped manager |
New feature tests (`tests/Feature/Phase03PeopleTest.php`, 20): create + one-time password + hash, unique username/duplicates, rollback, idempotency key, IDOR/company isolation, suspend/archive/restore, no self/last-CEO suspension, admin reset, anti-escalation, planned permissions rejected, deny override wins, custom role lifecycle and protection, employee company/branch isolation, employment end suspends login, salary minor units/history/restricted view/audit has no amounts, manager limit hierarchy, sessions scoped, dashboard cards real + scoped, audit chain intact, first-login forced change.
**NOT EXECUTED:** Firefox/Safari/real phones; MariaDB 12.3; real email; load tests; 2FA (not built); anything on Hostinger; automated accessibility scan. Mobile tables scroll horizontally inside their card.

## Phase 03.2 — safe delete (executed in the sandbox)
| # | Check | Result |
|---|---|---|
| 1 | `tests/Feature/SafeDeleteTest.php` (9 tests): unused records deleted, used records refused with reasons, real removal (not soft), user guards, permission default | PASS |
| 2 | Full PHPUnit suite on SQLite after updating three old "no delete" assertions | 104 passed, 2 skipped (106) |
| 3 | Delete tests + branch/company suites on MariaDB 10.11 (foreign-key introspection differs per driver) | 53 passed |
| 4 | Browser `tests/e2e/safe-delete-check.cjs` (11 checks incl. Bangla) and regressions phase02 (44/44), phase03 (all), phase03-1 UI (all) on a fresh database | PASS |
Not tested: MariaDB 12.3, Firefox/Safari, deleting on the live server.

## Phase 04 — accounting (sandbox)
| # | Run | Result |
|---|-----|--------|
| 1 | Full PHPUnit on SQLite (includes 35 `AccountingEngineTest` tests: scenarios A-G, validation, periods, opening balances, ledger paging, trial balance, isolation, permissions, audit, rollback, tamper detection, precision) | 141 tests, 139 passed, 2 skipped |
| 2 | Full PHPUnit on MariaDB 10.11.14 | 141 tests, 139 passed, 2 skipped |
| 3 | `php tests/concurrency/accounting-concurrency.php` on MariaDB (multi-process) | 8 processes posting one draft: 1 posted, 7 replays; 20 drafts by 4 processes: unique gapless numbers; 4 concurrent reversals: exactly 1; verifier clean. ALL PASSED |
| 4 | Vitest | 15 passed (4 files, incl. exact-money helpers) |
| 5 | `npm run typecheck`, `npm run build` | clean; build OK (bundle-size warning only) |
| 6 | Browser `tests/e2e/phase04-check.cjs` on a throw-away SQLite DB (books, opening balances, journal create/post/reverse, ledger, trial balance, periods, reports, 390 px overflow, dark, Bangla, console errors) | ALL PASSED; screenshots in `docs/screenshots/phase04/` |
| 7 | `lsit:accounting-verify` and `lsit:audit-verify` after the browser run | both clean |
Not run: any test against the live site or live data; real-bank/MFS reconciliation; load testing; MFA; backup/restore drill; Safari/Firefox.

## Phase 10B (CRM and marketing), 2026-12
| # | What | Result |
|---|---|---|
| 1 | `php artisan test` (SQLite) | 248 tests, 246 passed, 2 skipped (MariaDB-only), 0 failed |
| 2 | New: CrmTest (15), CrmMarketingTest (6), CrmOverviewIntegrationTest (5), CrmInsightsTest (5) | pass |
| 3 | `npm test` (vitest), `tsc`, `npm run build` | pass |
| 4 | Browser checks on a throw-away SQLite DB: `crm-check`, `marketing-check`, `crm-dashboards-check`, `crm-insights-check` | all steps pass; no horizontal overflow at 390 and 768; no console errors |
Not run: MariaDB run of the new migrations; the live site; any backup/restore drill; MFA; Safari/Firefox; the 53-item list was covered by the tests above but not as a literal one-to-one checklist.
