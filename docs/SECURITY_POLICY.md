# Security Policy

Status: requirements are **Approved** (owner, Master Prompt §14 and §8). Mechanisms are **Proposed**. Nothing is implemented yet.

## 1. Principles
Server-side enforcement always. Least privilege. Defence in depth (scope + policy + FK + test). Everything sensitive is logged. Secrets never in code, docs, logs, screenshots, commits or reports.

## 2. Authentication
- Individual accounts only; no shared logins.
- Passwords hashed (Argon2id preferred, bcrypt acceptable); minimum length 12; breached/common-password check; no composition theatre; no forced periodic rotation without cause.
- No default production passwords. First CEO/Super Admin account is created by a one-time console command run by an authorized person on the server, with a password supplied at that moment (never stored in repo or docs).
- No public registration for staff or admin accounts. Accounts are created by authorized administrators; users set their own password through a time-limited single-use link.
- Two-factor (TOTP) mandatory for CEO, Super Admin, Accountant, and anyone with approval or posting permissions; recovery codes shown once; 2FA reset only by an authorized admin with audit entry and re-verification.
- Rate limiting + progressive lockout on login, password reset, 2FA; generic error messages (no account enumeration).
- Sessions: secure/HttpOnly/SameSite cookies; regenerate ID on login; idle timeout (e.g. 30 min privileged, 8 h standard — configurable) and absolute timeout; concurrent-session list with revocation; password change revokes other sessions.
- Re-authentication required for sensitive actions (change roles, close period, reverse entry, change bank details, export large data).

## 3. Authorization
See `ROLE_PERMISSION_MATRIX.md`. Policies on every action; scoped queries; 404 (not 403) for foreign-company records to avoid leaking existence; permission changes are audited and take effect immediately.

## 4. Company and branch isolation
Global scope + composite foreign keys + scoped route binding + group-context service + isolation test suite (see `SYSTEM_ARCHITECTURE.md` §4). A failing isolation test blocks release.

## 5. Input, output and web security
- Server-side validation for every request (Form Requests); never trust client checks.
- SQL injection: Eloquent/query builder bindings only; raw SQL reviewed and parameterized.
- XSS: React escaping by default; no `dangerouslySetInnerHTML` without sanitization and review; strict Content-Security-Policy; sanitize any rich text on input and output.
- CSRF protection on all state-changing requests (session auth).
- Security headers: HSTS, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `Permissions-Policy` (camera/microphone/geolocation disabled), frame-ancestors none.
- CORS closed by default.
- Mass-assignment protection; explicit fillable lists.
- Dependency hygiene: lockfiles, `composer audit` and `npm audit` in CI, scheduled updates.

## 6. Files and documents
Private disk outside web root; authorized streaming downloads; MIME and extension allow-list; size limits; random storage names; optional malware scan; per-file access logging for financial and HR documents; no public URLs. See `SYSTEM_ARCHITECTURE.md` §8.

## 7. Audit and security logging
- `audit_logs`: who did what, when, from where, before/after (sensitive fields redacted), request ID. Append-only (DB trigger + hash chain). Retention ≥ 7 years for financial events (to be confirmed with legal/accounting advice).
- `security_events`: failed logins, lockouts, 2FA changes, role/permission changes, session revocation, device registration, exports, downloads of sensitive files, period reopen, cross-company group access.
- Logs never contain passwords, tokens, 2FA secrets, full card/bank numbers or document contents.
- Alerts for repeated failures, privilege changes, off-hours privileged logins (configurable).

## 8. Registered devices and manager monitoring (transparent only)
Allowed:
- Registered office-device inventory (name, type, registration status, approving admin).
- Authorized user sessions, last application connection, login/session history, in-app activity timeline, manual check-in/out.
- Session revocation and device revocation.
- Heartbeat only from an authorized, disclosed agent **if** one is later approved.

Prohibited (never to be built): keystroke capture, private message monitoring, webcam or microphone recording, hidden screenshots, personal-device tracking, any collection the employee has not been told about.
A browser cannot observe OS activity; the system must not imply it can. "Logged in" is not "productive"; attendance, application activity and productivity metrics are kept separate.
Any future endpoint agent requires: separate written approval, written employee notice and consent where required by law, access limited to named roles, defined retention and deletion, and its own security review.
Employees can see what is recorded about them (transparency page).

## 9. Data protection and privacy
- Personal data minimization; employee/student/client records only for stated purposes.
- Encrypted in transit (TLS 1.2+). Encrypted at rest for backups; sensitive columns (2FA secrets, identity numbers) application-encrypted.
- Retention and deletion schedule defined per data class (to be set with the owner; financial records are retained, not deleted).
- Export of personal or financial data is permissioned and audited.
- Bangladesh data-protection and tax/record-keeping requirements to be reviewed with local legal/accounting advice before production (not assessed in Phase 00).

## 10. Secrets management
`.env` never committed (`.gitignore` verified in Phase 01); `.env.example` has placeholders only; production secrets set directly on the server with file mode 600, owned by the deploy user; rotated on staff change or suspected exposure; separate secrets per environment; backup encryption keys stored apart from backups; CI secrets in the CI secret store. A pre-commit secret scan (e.g. gitleaks) is required.

## 11. Production protection
`APP_DEBUG=false`, generic error pages with reference ID, no stack traces to users, directory listing off, hidden files blocked, `storage/` and `.env` not web-accessible, separate DB users (runtime vs migration), DB reachable only locally/privately, firewall, SSH keys only, fail2ban, automatic security updates, monitored disk/memory/queues.

## 12. Backups and recovery
Encrypted, off-site, tested restores (see `SYSTEM_ARCHITECTURE.md` §9). Target RPO/RTO to be agreed (U-10). Disaster-recovery runbook in `DEPLOYMENT_GUIDE.md`.

## 13. Incident response (outline)
Detect → contain (revoke sessions, rotate secrets, lock accounts) → preserve logs → assess impact (which company/data) → notify owner → fix → post-incident review recorded in `DECISION_LOG.md`.

## 14. Security testing (see `TESTING_STRATEGY.md`)
Automated tenant-isolation tests, permission matrix tests, authentication/lockout tests, file-download authorization tests, dependency audits, static analysis, and a pre-production security review/penetration test before go-live (Phase 13).

## 15. Phase 03 — accounts, passwords, sessions (implemented)
- **Passwords:** hashed only. Administrators never choose a person's password: creation and reset generate a one-time password (14 characters + digits) returned in the API response once, never logged, audited or stored in plain text. The person must change it at first sign-in; an admin reset signs out every session. Email delivery is **not configured**, so the administrator hands it over securely (stated in the UI).
- **Session control:** suspend/archive/reset/role or permission change revokes the person's sessions so the change applies at the next request. Sessions are shown by a salted-hash reference, never the raw id.
- **Monitoring limits:** only sign-ins, failures, logouts, resets, revocations and the browser's last request time are recorded. No screen, keystroke, location or private-message capture.
- **Delegation:** see `ROLE_PERMISSION_MATRIX.md` §8. Cross-company access answers 404.
- **Audit:** every user/role/override/limit/salary change writes a hash-chained audit row; salary amounts and passwords are never in audit rows. `lsit:audit-verify` stays clean after the Phase 03 flows (tested).
- **Still required:** two-factor authentication for privileged roles (not built), email delivery for resets, per-device registration (Phase 18).

## Phase 04 accounting security notes
- Authorization on the server per book scope (404 outside scope); posting, reversal, opening authorization and period close/reopen are separate permissions.
- Financial actions are written to the append-only hash-chained audit log. The chain detects edits made through the application and by `lsit:audit-verify`; it cannot stop a database administrator from altering rows (K-38).
- No card/account/wallet numbers, PINs or passwords are stored; only masked identifiers.
- MFA and verified backups are still outstanding (K-13, K-32, K-40): restrict real financial entry on production until the owner has decided.
