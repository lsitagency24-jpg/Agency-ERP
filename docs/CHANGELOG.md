# Changelog

Format: newest first. Each entry lists what changed, why, and which docs were updated.
Versioning begins when the first application release exists (semantic versioning proposed).

## [Unreleased]

### 2026-12-08 — Phase 01 deployed live (owner-instructed)
App unpacked to `/home/u849379485/lsit-business-os` (outside the web root); `.env` created on the server with a new APP_KEY; public files placed in `public_html`; first CEO created through a one-time self-deleting installer; old WordPress files moved to `/home/u849379485/wp-old-plush-20261208`. Repo: `robots.txt` now disallows all. See `KNOWN_ISSUES.md` K-13..K-17.

### 2026-12-08 — Phase 01: Core Foundation (sandbox build, not deployed)
Added: standalone Laravel 13 + React 19/TypeScript/Tailwind app; REST `/api/v1` (15 endpoints, see `API_DOCUMENTATION.md`); migrations for organization, users, scoped access, platform tables; scoped RBAC and company/branch isolation; hash-chained audit log; `lsit:setup`, `lsit:create-admin`, `lsit:audit-verify`; app shell, four dashboards, companies/branches/settings/audit/account pages; EN/BN, light/dark; tests (PHPUnit, Vitest, Playwright script); `API_DOCUMENTATION.md`, `TESTING_REPORT.md`, `KNOWN_ISSUES.md`.
Fixed during testing: unknown-username login returned HTTP 500 (security); mobile overflow; hamburger/collapse visibility.
Changed: architecture decision P-02 (Inertia) replaced by React SPA + REST (see `DECISION_LOG.md` A-15). `CLAUDE.md`, `IMPLEMENTATION_STATUS.md`, `DECISION_LOG.md`, `DEPLOYMENT_GUIDE.md` updated.
Not done: deployment, domain cut-over, 2FA, backups, mail, real-mail reset test (see `KNOWN_ISSUES.md`).

### 2026-12-08 — Phase 00: Project initialization and architecture audit
Added (documentation only; no application code):
- `CLAUDE.md` — standing instructions for all Claude sessions.
- `docs/PROJECT_OVERVIEW.md`, `MASTER_REQUIREMENTS.md`, `SYSTEM_ARCHITECTURE.md`, `DATABASE_DESIGN.md`, `ROLE_PERMISSION_MATRIX.md`, `ACCOUNTING_RULES.md`, `DESIGN_SYSTEM.md`, `SECURITY_POLICY.md`, `DEVELOPMENT_ROADMAP.md`, `IMPLEMENTATION_STATUS.md`, `CHANGELOG.md`, `DECISION_LOG.md`, `TESTING_STRATEGY.md`, `DEPLOYMENT_GUIDE.md`, `DATA_MIGRATION_PLAN.md`.
- New local Git repository initialised (branch `main`) in the Phase 00 sandbox.

Changed: nothing (no pre-existing files).
Removed: nothing.
Not done by design: no scaffold, no migrations, no installs, no production access.
