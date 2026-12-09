# Known Issues and Limits (end of Phase 01)

| ID | Issue | Impact | Plan |
|----|-------|--------|------|
| K-01 | ~~Not deployed~~ Deployed live 2026-12-08 (see K-13..K-17). | — | — |
| K-02 | Hostinger shared hosting: no SSH/Composer/Node reachable from our tools; `exec`-type functions disabled. App must be shipped as a pre-built package; first-admin and setup commands must run in-process. | Deployment is more manual | Owner decision on VPS vs shared (U-01) |
| K-03 | `lsitoffice.lsitagency.com` was not found on the connected hosting account. Preview was chosen on the `plush…hostingersite.com` site instead. | Final domain not verified | Owner to point/create the subdomain; explicit approval before any cut-over |
| K-04 | Tested on MariaDB 10.11; host reports 12.3. | Low risk, not proven | Run migrations on a staging DB first |
| K-05 | No two-factor authentication, no automated backups, no email delivery. Dashboard shows them as "Not configured". | Security hardening pending | Phases 01.x/12; U-17 (mail provider) |
| K-06 | Password-reset form shows server validation text in English if the server rejects the password. | Minor Bangla gap | Add Bangla validation lines (`lang/bn`) |
| K-07 | Companies, branches and users are **read-only**; there is no UI to create users or roles yet (first admin via CLI only). | By design for Phase 01 | Phase 02 |
| K-08 | Dashboard has no revenue/expense/profit/cash tiles. They are intentionally absent until the accounting modules exist. | By design | Phases 02+ |
| K-09 | Browser tests are a Playwright script run by hand (Chromium); not wired into CI. | Regressions caught manually | Add CI in Phase 02 |
| K-10 | Phase 00 commit was never pushed (no remote). Phase 01 work is uncommitted in the sandbox. | Work exists only in this sandbox | Owner to create a **private** repository or ask for a zip |
| K-11 | WordPress theme `lsit-erp-software` created earlier on the plush preview site is still there (and was seen active). | Possible unwanted theme on preview site | Owner to decide keep/revert/delete; nothing will be deleted without a request |
| K-12 | The sandbox dev database and any dev credential files are not part of the release and must not be uploaded. | Secret hygiene | Package script excludes `.env`, `database.sqlite`, `storage/app/private` |
| K-13 | Deployed **without a backup**, on the owner's explicit instruction. The old WordPress files were moved (not deleted) to `/home/u849379485/wp-old-plush-20261208`; its 35 database tables were left untouched. | WordPress is gone from the site | To restore: move that folder's contents back into `public_html` (hPanel File Manager) |
| K-14 | The app shares the old WordPress database (no table-name clashes were found; Phase 01 asked for an independent DB). | Not isolated | Create a dedicated database in hPanel and migrate before Phase 02 |
| K-15 | Novamira is a WordPress plugin, so the connection to this site ended when WordPress was moved. No other deployment channel is set up for updates. | Cannot push fixes from here | Owner: enable SSH or Git deploy in hPanel, or upload release zips via File Manager |
| K-16 | Live `robots.txt` was the scaffold default (allows crawling). The page carries `noindex`; repo now has `Disallow: /` but it is not yet on the server. | Low | Ship with the next deploy |
| K-17 | Live verification done: public routes, security headers, 401/419/404 behaviour, wrong-password login. **Not done:** owner sign-in on the live domain, dashboards on live, mobile/browser pass on live, HTTPS check on `lsitoffice.lsitagency.com` itself (sandbox could only reach the plush host name). | Partial live QA | Owner signs in and reports; then full live browser pass |

## Phase 02 additions (2026-12-08)

| ID | Issue | Impact | Plan |
|----|-------|--------|------|
| K-18 | **Phase 02 is NOT deployed.** No server write channel exists (Novamira is a WordPress plugin and WordPress was removed; no SSH/Git deploy; the live site was unreachable from the sandbox when checked). A verified production backup could therefore not be created from here. | Live site still runs Phase 01 | Owner chooses: enable SSH/Git deploy, or upload the release zip + updater via File Manager (see `DEPLOYMENT_GUIDE.md`), or explicitly authorize another channel |
| K-19 | `deploy/phase02-updater.php` has a placeholder `DOCROOT` and `TOKEN`; the owner (or we, with the real path) must set them. It was simulated in the sandbox on MariaDB (success and forced-failure rollback) but **never run on Hostinger**. | Real-host behaviour unproven | Run pre-flight first; only then `confirm=yes` |
| K-20 | The app still shares the old WordPress database (K-14). The updater's SQL backup is a PHP dump of the tables, not a hosting-level snapshot. | Backup is app-level only | Prefer an hPanel backup before updating; create a dedicated DB |
| K-21 | Name uniqueness (company/branch) is enforced in the application, not by a DB index. | Two simultaneous requests could in theory both pass | Add a DB unique index in a later additive migration |
| K-22 | Foreign-record actions may answer 403 or 404 depending on which check fires first; both deny access. | None (no data change) | Cosmetic |
| K-23 | Only the 5 core modules are implemented; all others are shown as Planned and can be marked enabled but are never operational. | By design | Later phases |
| K-24 | Phase 02 browser run (44 checks) was Chromium only, in the sandbox; MariaDB 12.3 (host version) untested; no real-phone or Firefox/Safari run; no automated accessibility scanner. | Partial browser coverage | Later |
| K-25 | Logo responses use `Cache-Control: no-store` (global security header), so logos reload each visit. | Minor performance | Optional private cache later |
| K-26 | Users/roles management UI is still absent (Planned). Live `robots.txt` still permissive until the next deploy (K-16). 2FA, scheduled backups and mail remain unconfigured. | Production security blockers | Phase 12 / owner input |

| K-27 | Git auto-deploy (v0.2.1) is built and simulated (Apache, SQLite) but **not run on Hostinger**. Probe result: Hostinger wipes the target folder on every deploy (confirmed) and leaves a `.git` folder inside it (blocked by `.htaccess`). Still unknown: how it handles ~8,000 vendor files, how long a deploy takes, how long visitors see errors while it re-clones. | Do not deploy `deploy` to the live folder before the probe result | Probe branch `deploy-probe` into a throw-away folder first |
| K-28 | The earlier `lsit-business-os-0.2.0.zip` accidentally contained a copy of the `release/` folder (nested zip). The build script now excludes it. | Zip was larger than needed; harmless | Rebuilt |
| K-29 | After a deploy, the database update runs within ~1 minute by cron, not instantly. A failed update is visible only in `lsit-data/logs/post-deploy.log` / `lsit:post-deploy --status`. | Short delay; no alert | Add an in-app status and email alert later |

| K-30 | **Phase 03 is NOT deployed** to https://lsitoffice.lsitagency.com/. No verified write channel to the server exists from this environment, and Phase 02 (its prerequisite) is also not live. | Live site still shows Phase 01 | Owner approves the Git-deploy cutover (`DEPLOYMENT_GUIDE.md`), then `deploy` branch is pushed. |
| K-31 | Passwords are not emailed (mail not configured). Administrators hand over the one-time password. | Manual hand-over | Configure mail in a later phase. |
| K-32 | No two-factor authentication yet; required before Accounting for CEO/Admin/Accountant. | Password-only privileged accounts | Plan before Phase 04. |
| K-33 | Session list works only with the database session driver (production). Elsewhere it says "not available". | None in prod | — |
| K-34 | Employee records can exist without a login (HR-created); linking an existing account to an existing employee is not in the UI yet. | Minor | Later phase. |
| K-35 | No separate manager-profile edit page: managers are edited through their user profile; manager "organization assignment" is the Company and Branch Access tab. | Minor | — |
| K-36 | Spending limit and salary structure are foundations only; nothing consumes them yet. | By design | Phases 5 and 14. |
| K-37 | Mobile tables scroll sideways; the Actions column may be off-screen until scrolled. | Minor | Card layout later. |

| K-38 | Ledger immutability and the audit hash chain are enforced in the application, not by database triggers; someone with direct database admin access could alter rows. | Integrity relies on access control and `lsit:accounting-verify` / `lsit:audit-verify` | Consider DB-level protection when the host allows. |
| K-39 | Foreign-currency postings and consolidated (group) reporting are not available. | By design | Later phase. |
| K-40 | No MFA and no verified backup/restore on production (K-13, K-32). Phase 04 data entry on the live site should wait for both. | Financial data at risk | Owner decision before real entries. |
| K-41 | Accounting audit rows appear in the general audit log, which is not separately restricted per sensitivity. | Viewers of the audit page see them | Later hardening. |
| K-42 | Journal lines have no branch picker in the form yet (the API supports `branch`). | Minor | Later. |
| K-43 | Phase 10B migrations were run on SQLite only, never on MariaDB (the campaign foreign key is MariaDB-only). | Run the migration on a copy first. | Before deploy. |
| K-44 | No email, SMS or push notifications; in-app only, computed when the user opens the bell. | Staff must open the CRM to see them. | Later. |
| K-45 | Duplicate-lead merge, an admission-linked conversion and a configurable review policy are not built. | Duplicates are warned and linked only. | Later. |
| K-46 | Linking an existing expense to a campaign exists in the API only (no screen). | New expenses are added from the campaign page. | Later. |
| K-47 | No dedicated staff workspace screen: staff use the CRM page ("mine", follow-up views, bell). Manager and staff dashboards beyond that are part of ORG-001. | Partial | ORG-001. |
