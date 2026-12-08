# Phase 03 Completion Report — User, Manager, Employee & Permission Management (v0.3.0)

Date: 2026-12-08. Scope: LSIT-003 only. Phase 04 was **not** started.

## 1. Summary
Phase 03 is **built and tested in the sandbox** and committed to the local `main` branch. It is **NOT deployed** to https://lsitoffice.lsitagency.com/ (see §22). The live site is unchanged.

## 2. Pre-check
Read `CLAUDE.md`, status, decision log, roadmap, Phase 02 report. Phase 02 (companies/branches/modules/settings/switcher) is itself still not live; Phase 03 builds on it and both must ship together.

## 3. Database changes
One additive migration (`2026_12_11_000001_phase03_users_workforce`): extra columns on users/roles/permissions/departments; new tables designations, employees, employee_branches, compensation_profiles, user_permission_overrides, assignment_history, login_events. Nothing dropped or renamed; `down()` empty on purpose. Details: `DATABASE_DESIGN.md` §8.

## 4. Features delivered
User management (create, edit, suspend, activate, archive, restore, admin password reset), one-time passwords with forced change, login history, session list/revoke (own and permitted others), managers (multiple per company/branch), employees (6 types, 6 statuses, single company, authorised branches, login status separate from employment), departments and designations (company-scoped, archive keeps history), roles page (7 system roles kept, custom roles with scope limits, duplicate, archive unused, protected CEO/Super Admin), permission catalog with Planned flags, user overrides (deny wins), assignment history, manager spending-limit foundation, salary-structure foundation, CEO dashboard people cards and manager table, navigation, EN/BN, light/dark, mobile.

## 5. Security
Server-side permission + scope checks on every route; out-of-scope users answer 404; no self-change; protected roles CEO-only; anti-escalation; last-CEO guard; rate limits on mutations; idempotency key against duplicate create; passwords hashed and never in logs/audit; audit hash chain verified intact (`lsit:audit-verify`). See `SECURITY_POLICY.md` §15.

## 6. Tests actually run
| Run | Result |
|---|---|
| PHPUnit, SQLite | 95 passed, 2 skipped (97) |
| PHPUnit, MariaDB 10.11 | 95 passed, 2 skipped |
| Vitest | 11 passed |
| Typecheck, build | pass |
| Browser (Chromium, desktop/mobile, EN/BN, dark) | 23 checks passed |
Screenshots: `docs/screenshots/phase03/`. Script: `tests/e2e/phase03-check.cjs` (throw-away users, temporary database).

## 7. Not executed / limits
Firefox/Safari/real phones; MariaDB 12.3; real email; 2FA (not built); load tests; accessibility scanner; anything on Hostinger. Mobile tables scroll sideways. Salary and spending limit are foundations only (no payroll, no expense workflow).

## 8. Known issues
K-30 … K-37 in `KNOWN_ISSUES.md`.

## 22. Deployment status — honest
**Not deployed. Live not verified.** This environment cannot reach the live site (requests time out), has no verified write channel to the server, and no verified full backup exists. Per the rules (non-destructive deploy only, verified backup, no insecure public scripts, owner approval for pushes) nothing was pushed or uploaded. Path to live: owner confirms the Git-deploy cutover plan (`DEPLOYMENT_GUIDE.md`: cron job first, backup, `lsit-data/.env`), then the `deploy` branch is built and pushed on the owner's explicit go-ahead; then smoke-test with a temporary account and keep the rollback path ready.

## Not in scope (untouched)
Accounting, expense workflow, daily closing, attendance, payroll, education, agency projects, driving, land, performance scoring, device/desktop monitoring.
