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
