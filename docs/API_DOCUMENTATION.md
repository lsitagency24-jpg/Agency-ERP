# API Documentation (Phase 01 + Phase 02)

Status: **Implemented** for the endpoints below (Phase 01). Everything else is Planned.
Base path: `/api/v1`. Format: JSON. Time values are ISO-8601 UTC; the UI converts to Asia/Dhaka. Money (later phases) is integer minor units + currency code.

## Authentication model
- Session cookie (HttpOnly, SameSite=Lax) + CSRF. The API routes sit inside Laravel's `web` middleware group on purpose; there are no tokens stored in the browser.
- The browser client reads the `XSRF-TOKEN` cookie and sends it as `X-XSRF-TOKEN` on every write.
- No public registration endpoint exists. Accounts are created only by an administrator (Phase 01: `php artisan lsit:create-admin`).

## Error shape
| HTTP | Meaning | Body |
|-----:|---------|------|
| 401 | Not signed in / invalid credentials | `{code, message}` (`invalid_credentials` for sign-in; same text for unknown user and wrong password) |
| 403 | Signed in but lacks the permission | `{message}` |
| 404 | Record does not exist **or is outside your company/branch scope** (no existence leak) | `{message}` |
| 422 | Validation error | `{message, errors:{field:[…]}}` or `{code:'invalid_token'}` |
| 429 | Throttled | `{code:'too_many_attempts', retry_after}` + `Retry-After` header |
| 503 | `mail_not_configured` when password recovery is requested but no mail driver is set | `{code, message}` |

## Endpoints
| Method & path | Auth | Permission | Purpose |
|---|---|---|---|
| POST `/auth/login` | – | – | Body `{login, password, remember?}`. Throttled 5/min per login+IP and 30/min per IP. Regenerates the session. |
| POST `/auth/logout` | yes | – | Ends session, audited. |
| POST `/auth/forgot-password` | – | – | `{email}`. 503 `mail_not_configured` unless a real mail driver is configured; otherwise a neutral answer. |
| POST `/auth/reset-password` | – | – | `{token,email,password,password_confirmation}`. Revokes all sessions of that user. |
| POST `/auth/change-password` | yes | – | `{current_password,password,password_confirmation}`. Other sessions are signed out. |
| GET `/me` | yes | – | User, roles, permissions, `home_path`, preferences, working context, authorised companies/branches, server-built navigation (implemented vs planned items). |
| PUT `/me/preferences` | yes | – | `{locale?: en\|bn, theme?: light\|dark, sidebar_collapsed?}` |
| POST `/me/context` | yes | – | `{company_id|null, branch_id|null}`. 404 if outside your scope. |
| GET `/dashboard` | yes | any `dashboard.*.view` | Scoped counts, company directory, recent activity (needs `system.audit.view`), live setup checks (needs `system.settings.view`), list of planned modules. **No financial figures exist yet.** |
| GET `/companies`, `/companies/{id}` | yes | `organization.company.view` | Extended in Phase 02 — see "Phase 02 endpoints" below. `{id}` is a ULID, never a numeric id. |
| GET `/branches`, `/branches/{id}` | yes | `organization.branch.view` | Extended in Phase 02 — see below. |
| GET `/settings` | yes | `system.settings.view` | Organization settings (incl. expense threshold, stored as `amount_minor: 300000`, BDT), module catalogue, non-secret environment facts. |
| GET `/audit-logs?action=&page=` | yes | `system.audit.view` | Newest first, 25 per page, filtered to the companies the user may audit. |

## Page routes (server-guarded)
`/login`, `/forgot-password`, `/reset-password/{token}` are public. Every other URL returns the React shell only after `SpaGuard` confirms a signed-in active user and the page permission; otherwise the server redirects (guest → `/login`, no permission → own dashboard). `/api/*` is never answered with the shell.

## Not implemented (Planned)
Create/update/delete of companies, branches, users, roles; two-factor authentication; every finance, HR, education, agency, driving, land, report and import/export endpoint.
