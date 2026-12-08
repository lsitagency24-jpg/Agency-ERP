# Deployment Guide

Status: **Proposed**. Nothing is deployed. No production access was available in Phase 00, so every production fact below is marked unknown until the owner supplies it.

## 1. Information required from the owner (non-secret only)
Never send passwords, private keys, tokens or `.env` contents. Provide only:

1. Hosting type for lsitoffice.lsitagency.com: VPS (provider name, e.g. Hostinger VPS / other), or shared/managed hosting? Is the domain already pointing to a server?
2. Server OS and version (`cat /etc/os-release`).
3. PHP version and extensions (`php -v`, `php -m`) and whether PHP 8.3+ can be used.
4. Database: MySQL or MariaDB and version (`mysql --version`); whether a new empty database and a least-privilege user can be created.
5. Redis available? (`redis-server --version`).
6. Web server: Nginx or Apache; how virtual hosts are managed (panel such as hPanel/cPanel/CloudPanel vs manual).
7. Shell access: SSH available? sudo? Composer, Node, Git, cron and Supervisor available?
8. Existing sites/apps on the same server and their directories (so we never overwrite them).
9. SSL: certificate source (Let's Encrypt, Cloudflare, panel) and whether HTTPS is already active for the subdomain.
10. Resources: CPU cores, RAM, free disk (`nproc`, `free -h`, `df -h`).
11. Existing backups/snapshots provider and schedule.
12. Git remote location and who can access it.
13. DNS provider and whether a staging subdomain can be created.
14. Mail provider for system email (SMTP host — credentials entered later by the owner directly on the server, never in chat).

## 2. Environments

| Env | Purpose | Data | Access |
|-----|---------|------|--------|
| local | developer machine / sandbox | factories | developers |
| staging | rehearse every release, migration, import | sample/anonymized | basic auth or IP allow-list + app login |
| production | real operations | real | named users, 2FA for privileged roles |

Separate `.env`, database, storage, secrets and domain per environment.

## 3. Target production layout (Proposed)

```
/var/www/lsit-office/              # dedicated directory; no other site touched
  releases/2026XXXX-HHMM/          # each deploy
  shared/.env  shared/storage/     # persistent, not in Git
  current -> releases/...          # symlink served by Nginx (public/)
```
Dedicated Nginx server block and PHP-FPM pool; DB user limited to its own schema; queue workers under Supervisor; scheduler via cron (`* * * * * php artisan schedule:run`).

If hosting turns out to be shared hosting without SSH/Composer/queue workers, Phase 01 cannot start as designed; options (migrate to a VPS, or build artifacts locally and upload) must be decided first (U-01).

## 4. Release procedure (Proposed)
1. CI green on `main`; release tag created.
2. Confirm staging deploy passed smoke and E2E.
3. Owner/authorized person approves the production release (written).
4. Fresh verified backup (database + files) taken and its integrity checked.
5. Build assets (`npm ci && npm run build`), install `composer install --no-dev --optimize-autoloader`.
6. Enable maintenance mode; run reviewed migrations with the migration DB user (`migrate --force`); never `migrate:fresh`, `db:wipe`, `migrate:reset` or seeders that overwrite data in production.
7. Switch `current` symlink; reload PHP-FPM; restart queue workers.
8. Smoke checks (login page, health endpoint, one read path); disable maintenance mode.
9. Record release in `CHANGELOG.md` and `IMPLEMENTATION_STATUS.md`.
Rollback: switch symlink back to previous release; database changes are forward-fixed by a new migration (restore from backup only with explicit authorization).

## 5. Production safety rules
- Never reset, drop or truncate the production database. Never run destructive commands without explicit written authorization.
- Never deploy incomplete features; feature flags/module switches keep unfinished modules disabled.
- `APP_ENV=production`, `APP_DEBUG=false`, caches built (`config`, `route`, `view`, `event`).
- Secrets only on the server (file mode 600), never in Git or chat.
- Ensure `.env`, `storage/`, `vendor/`, `.git` are not web-reachable.

## 6. Server hardening checklist
SSH keys only, root login disabled, non-root deploy user, firewall (80/443 + restricted SSH), fail2ban, unattended security upgrades, time sync (UTC), log rotation, DB bound to localhost, Redis bound to localhost with password, TLS 1.2+/HSTS, automatic certificate renewal, disk and memory alerts.

## 7. Backups (details in `SYSTEM_ARCHITECTURE.md` §9)
Nightly encrypted DB + files, off-site, retention schedule, monthly restore test, failure alerts. Restore runbook is written and rehearsed on staging before go-live.

## 8. Monitoring
Health endpoint, uptime check, queue and failed-job alerts, error tracking with PII scrubbing, slow-query log, disk/memory/CPU alerts, certificate expiry alert.

## 9. Local development quick start (placeholder)
To be written in Phase 01 once the project is scaffolded (PHP 8.3, Composer, Node 22, MySQL/MariaDB, optional Redis). No commands are documented yet because nothing exists to run.

## 10. Go-live checklist (Phase 13)
All phases' tests green; security review done; backup+restore proven; staging soak; data migration reconciled and authorized; DNS/SSL verified; runbooks written; owner sign-off; rollback plan agreed.


## Phase 01 deployment plan for the plush preview (Proposed — nothing has been done)
Facts found by a read-only audit of the connected Hostinger account: shared hosting (LiteSpeed), PHP 8.3, MariaDB 12.3, `exec`-type functions disabled, no SSH/Composer/Node available to our tools, the WordPress site lives in `public_html`, no `lsitoffice` folder exists on that account.

Plan (each step needs the owner's approval first):
1. Owner takes/verifies a full WordPress backup in hPanel.
2. Owner creates an empty database + user in hPanel (credentials typed by the owner into the server `.env`, never in chat).
3. We build a release package in the sandbox (`composer install --no-dev`, `npm run build`), excluding `.env`, `database.sqlite`, `storage/app/private`, tests, `node_modules`.
4. App code goes **outside** the WordPress docroot (e.g. `~/lsit-business-os/`); only its `public/` contents are exposed through a **new sub-folder** or the new subdomain document root. WordPress files are never overwritten or deleted.
5. Run `migrate --force` (never `migrate:fresh`), `lsit:setup`, and `lsit:create-admin --generate` in-process; owner reads the one-time credential file, changes the password, deletes the file.
6. Verify: HTTPS, `.env` and `storage` not reachable, login, dashboards, WordPress still loads.
7. Domain cut-over to `lsitoffice.lsitagency.com` only after separate explicit approval.
Rollback: remove the new folder/subdomain mapping and drop only the new empty database; WordPress is untouched.

## Phase 02 release and update procedure (Proposed — NOT yet used on production)
Status: tooling built and simulated in the sandbox only (SQLite upgrade, MariaDB upgrade, full updater run, forced-failure rollback). **No production deployment of Phase 02 has happened** (see `KNOWN_ISSUES.md` K-18).

**Artefacts** (version 0.2.0): `scripts/build-release.sh` builds `lsit-business-os-0.2.0.zip` (no `.env`, no tests, no dev packages, no `bootstrap/cache/*.php`) and a `.sha256`; `deploy/phase02-updater.php` is a one-time, token-protected updater. Verify the zip against the `.sha256` before upload.

**Before updating (owner or us, with a real channel):**
1. Create a full hosting backup in hPanel (files + database) — the updater's own SQL dump is an app-level extra, not a replacement. Record where it is.
2. Upload the zip and `phase02-updater.php` to the ERP docroot (hPanel File Manager). Edit `DOCROOT` (the ERP subdomain's document-root path — currently a placeholder), `APP_DIR` if different, and set `TOKEN` to a long random value (never reuse, never share).
3. Open `…/phase02-updater.php?token=<TOKEN>` — **pre-flight only**: checks paths, `.env`, zip, PHP 8.3, zip extension, DB connection, 400 MB disk. Fix every listed problem.
4. Only then open with `&confirm=yes`.

**What the updater does:** SQL backup of ERP tables to `<home>/lsit-backups/` (mode 0600, outside docroot) → unpack beside the live app → copy `.env` and `storage/app/private` → swap folders (old app kept as `.bak-<time>`, old public build kept) → `migrate --force` (additive only) → `lsit:setup` (idempotent) → `lsit:audit-verify` → clear caches → delete itself and the zip. It never touches other sites, never drops/truncates, never prints secrets.

**Failure / rollback:** on any failure the updater swaps the old folders back automatically (the migration is additive, so Phase 01 code keeps working on the migrated database). Manual rollback: rename `lsit-business-os.bak-<time>` back and restore the old `public_html` build folder; the SQL backup is in `lsit-backups/`. **Do not** run `migrate:fresh`, `migrate:reset`, `db:wipe` or truncate anything.

**After updating — smoke test (not yet performed on live):** HTTPS loads, `.env`/`storage` not reachable, owner sign-in, `/companies` shows six companies, create → archive → restore a test company, switcher works, audit chain verifies (`lsit:audit-verify`), other sites on the account untouched.

**Alternatives for a channel:** enable SSH/Git deploy in hPanel (then `git pull`, `composer install --no-dev`, `php artisan migrate --force`, `php artisan lsit:setup`), or explicitly authorize another connection. Nothing is assumed.

## Git auto-deploy ("push, then it is live") — v0.2.1 (Proposed; built and simulated in the sandbox, NOT yet used on production)

**Idea.** Two branches in the GitHub repo: `main` = source code (what we edit; Hostinger never deploys it) and `deploy` = a ready-to-run build of `main` (code + `vendor` + compiled frontend, no secrets, no tests). Hostinger "Deploy from GitHub" is pointed at **`deploy`**, never at `main`. Pushing `deploy` updates the site.

**What keeps your data safe**
- Data is in the **database**, which Git never touches.
- The secret `.env`, uploaded logos, sessions and logs live in a **sibling folder `lsit-data`** (next to the website folder, outside the web root). A deploy replaces only the code folder; it never contains or overwrites `lsit-data`.
- Before any database change a **backup** is written to `lsit-data/backups/` (mode 0600, last 14 kept). Database updates are additive only (never drop/truncate/reset).
- A root `.htaccess` maps every web request into `public/`, so `.env`, `vendor`, `storage`, code are unreachable from the browser (verified in the sandbox on Apache: `/.env`, `/artisan`, `/composer.json`, `/storage/...` → 403, `/vendor/...` and `/config/...` do not return files).

**The automatic step.** A hPanel Cron Job (every minute) runs `php <site folder>/artisan lsit:post-deploy --legacy=<previous install folder>`. It does nothing unless the code version file `DEPLOY_VERSION` changed. On a new version it: backs up → `migrate --force` → `lsit:setup` (idempotent) → `lsit:audit-verify` → clears config/route/view caches → records the result in `lsit-data/deploy-state.json` and `lsit-data/logs/post-deploy.log`. After 3 failed attempts it stops (use `--force` after the cause is fixed). `--status` prints the last result. The `--legacy` option is used only the very first time, to copy (never move) the old `.env` and uploads into `lsit-data`.

**Daily flow.** I change code on `main`, run all tests, commit; `scripts/build-deploy-branch.sh` builds the `deploy` commit locally and shows what changed; only after your "push" do I run it with `--push`.

**Rollback.** Code: push the previous `deploy` commit again (seconds). Data: additive migrations mean the previous code still runs on the updated database; the pre-update backup is in `lsit-data/backups/` if ever needed.

**Known limits (be aware).** (1) Hostinger copies files while visitors browse, so a few seconds of mixed old/new files are possible during a deploy. (2) The first cut-over has about one minute of error pages until the cron has created `lsit-data` — avoid by copying `.env` and `storage/app/private` into `lsit-data` by hand first, or do it outside office hours. (3) **Tested on Hostinger (probe, 2026-12-08):** a deploy empties the target folder and clones the branch fresh (shallow, including a `.git` folder inside it); files created by hand there are deleted. So nothing that must survive may live in the code folder — which is exactly why `.env`, uploads, backups and logs live in `lsit-data` outside it. The `.git` folder is blocked from the web by the root `.htaccess`. (4) A failed database update is reported in the log/state only (no email yet).

## Phase 03 release (v0.3.0) — NOT deployed
The release is the same artefact path as Phase 02 (`scripts/build-release.sh` / `scripts/build-deploy-branch.sh`). The migration is additive; `lsit:post-deploy` takes a backup, runs `migrate --force`, `lsit:setup` (new permissions attach to existing roles only when newly introduced; new roles get defaults) and `lsit:audit-verify`. Phase 03 builds on Phase 02, so Phase 02 must be live first (or both ship together). Prerequisites unchanged: verified full backup, cron job in place, owner's explicit go-ahead. No public Artisan script is provided and none must be created. Rollback: restore the previous `deploy` commit and the SQL backup; the migration has no `down()` by design.

## Phase 04 release notes
Additive migration only (`2026_12_12_000001_phase04_accounting`); `lsit:post-deploy` runs backup -> migrate -> `lsit:setup` (attaches new permissions to CEO) -> verify. Never `migrate:fresh`. NOT deployed: needs a verified backup and owner approval. After deploy run `php artisan lsit:accounting-verify` and open the Accounting pages read-only; do not post test journals on the live database.
