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

## Phase 03 endpoints (all under `/api/v1`, session cookie + CSRF; JSON errors `{code, message}`)
Users: `GET /users` (search, status, role, company, branch, sort, dir, page, per_page), `GET /users/summary`, `POST /users` (header `Idempotency-Key` optional; returns `initial_password` once), `GET|PATCH /users/{id}`, `POST /users/{id}/suspend|activate|archive|restore`, `POST /users/{id}/reset-password`, `POST /users/{id}/roles`, `DELETE /users/{id}/roles/{assignment}`, `GET|PUT /users/{id}/overrides`, `DELETE /users/{id}/overrides/{id}`, `GET /users/{id}/login-history|sessions|activity`, `DELETE /users/{id}/sessions[/ {ref}]`.
Self: `GET /me/sessions`, `DELETE /me/sessions/{ref}`, `POST /me/sessions/revoke-others`, `GET /me/login-history`.
Managers: `GET /managers`, `GET /managers/{id}`, `PUT /managers/{id}/expense-limit`.
Workforce: `GET|POST /employees`, `GET|PATCH /employees/{id}`, `POST /employees/{id}/status`, `POST /employees/{id}/compensation`, `GET|POST /departments`, `PATCH|POST archive|restore /departments/{id}`, same for `/designations`.
Access: `GET /roles`, `GET /roles/{id}`, `POST /roles`, `PATCH /roles/{id}`, `POST /roles/{id}/duplicate|archive|restore`, `GET /permissions`.
Rules: every route has a permission middleware plus a scope check on the target; users outside the caller's scope answer 404 (no existence leak); mutating routes are rate-limited (`throttle`); a user with a temporary password gets `403 password_change_required` everywhere except `/me`, `/auth/change-password`, `/auth/logout`. Error codes: `last_administrator`, `protected_role`, `privilege_escalation`, `self_change_forbidden`, `planned_permission`, `role_in_use`, `above_limit`, `employment_ended`, `duplicate_username|phone|email`.

## Safe delete (Phase 03.2)
`DELETE /business-types/{code}`, `/companies/{id}`, `/branches/{id}`, `/users/{id}`, `/departments/{id}`, `/designations/{id}` — each needs its `*.delete` permission (see ROLE_PERMISSION_MATRIX). Success: `200 {"deleted": true}`. If anything references the record: `409 {"code":"in_use","message":"…Archive it instead.","usage":[{"table":"branches","count":2}]}` and nothing is deleted. Also possible: 403 (permission, self-delete, protected role), 404 (out of scope), 422 `last_administrator` / `primary_unit`. Throttled to 20 requests per minute.

## Accounting (Phase 04) — `/api/v1/accounting`
All routes need the permission shown; books outside the caller's scope answer 404. Money fields are decimal strings ("1234.50"); JSON numbers are rejected.
| Method and path | Permission |
|---|---|
| GET `/overview`, `/books`, `/accounts`, `/financial-periods` | `accounting.chart.view` |
| POST `/books/initialize`, `/books/initialize-group`; PATCH `/books/{uuid}` | `accounting.book.manage` |
| POST/PATCH `/accounts`, POST `/accounts/{uuid}/archive|restore` | `accounting.chart.manage` |
| GET `/financial-accounts`, `/reports/cash-bank` | `accounting.cashbank.view` |
| POST/PATCH `/financial-accounts` | `accounting.financial_account.manage` |
| GET `/journals`, `/journals/{uuid}` | `accounting.journal.view` |
| POST `/journals`, PUT `/journals/{uuid}`, POST `/journals/{uuid}/cancel` | `accounting.journal.draft` |
| POST `/journals/{uuid}/post` (idempotent; replay answers 200 `replayed:true`) | `accounting.journal.post` |
| POST `/journals/{uuid}/reverse` (reason >= 5 chars) | `accounting.journal.reverse` |
| POST `/fiscal-years` | `accounting.period.manage` |
| POST `/financial-periods/{uuid}/close|lock` / `reopen` (reason >= 10) | `accounting.period.close` / `accounting.period.reopen` |
| GET/PUT `/opening-balances`, POST `.../{uuid}/submit` / `.../{uuid}/post` | `accounting.opening.manage` / `accounting.opening.authorize` |
| GET `/ledger`, `/trial-balance` | `accounting.ledger.view`, `accounting.trial_balance.view` |
| GET `/reports/profit-loss|balance-sheet|account-balances` | `accounting.statement.view` |
Every request needs `book={uuid}`. Errors use `{code, message}`; common codes: `unbalanced`, `period_closed`, `module_disabled`, `unsafe_identifier`, `foreign_currency_planned`, `circular_hierarchy`.


## CEO overview (Phase 04A)
Permission: `dashboard.ceo.view` or `dashboard.admin.view` (CEO, Super Admin; managers and accountants get 403).
| Endpoint | Notes |
|---|---|
| GET `/ceo/overview` | Query: `range` (today, yesterday, this_week, this_month, previous_month, this_year, all_time, custom), `from`, `to`, `company`, `branch`, `business_type`, `manager`, `category`, `source`, `sections`, `refresh=1`. Invalid filters answer 422 (`invalid_range`, `invalid_company`, `invalid_branch`, `invalid_business_type`, `invalid_manager`). Cached 30 s per user and filters. |
| GET `/ceo/overview/filters` | Options limited to what the user may see. |
| GET/PUT/DELETE `/ceo/overview/preferences` | Per-user layout (sections order, hidden, range, company, density, collapsed). |
Availability states: `available`, `no_records`, `not_configured`, `not_implemented`, `partially_available`, `restricted`, `error`. Money is returned as decimal strings.

## Simple Accounts (`/api/v1/simple-accounts`, permission `simple.entry.view`)
| Endpoint | Notes |
|---|---|
| GET `/summary` | Query: `range`, `from`, `to`, `company`, `branch`, `category`. Returns billed, collected, expenses, profit, dues, by_company, by_category. Money as decimal strings. |
| GET `/options` | Companies (can_record, branch_required), branches, categories. |
| GET `/entries` | Paginated (25), filters as above plus `kind`, `status`. |
| POST `/entries` | Needs `simple.entry.record`. Income may include a received amount. Errors: invalid_amount, future_date, branch_required, ... |
| POST `/entries/{id}/payments` | Receive a payment on an income entry (over_due refused). |
| POST `/entries/{id}/void` | Needs `simple.entry.void`; `reason` 5+ characters. |


## Finance (`/api/v1/finance`, permission `simple.entry.view`) — Phase 05
| Route | Notes |
|---|---|
| GET `/options` | Categories, accounts, companies, branches, limits visible to the user. |
| GET `/dashboard` | Manager panel figures (earned income, expenses, pending, held). |
| GET `/transactions`, `/transactions/{id}` | Server-side filters, search, sort, pagination; detail with status history. |
| POST `/income`, POST `/expenses` | Create. Optional `idempotency_key`; a retry returns the existing entry with `duplicate: true`. Over-limit expense becomes `pending_approval`. |
| PUT `/transactions/{id}` | Edit a draft only. |
| POST `/transactions/{id}/submit` `/cancel` | Draft to recorded or pending; cancel draft/pending/rejected. |
| POST `/transactions/{id}/approve` `/reject` | Needs `simple.entry.approve`. |
| POST `/transactions/{id}/reverse` `/correct` | Reason 5+ characters. A correction needing approval is refused (`correction_needs_approval`). |
| POST `/transactions/{id}/payments` | Receive money on earned income. |
| GET/POST/DELETE `/transactions/{id}/attachments` | Private files, 5 MB, 5 per entry; download through the API. |
| GET `/transactions/{id}/document` | Receipt/voucher data. |
| POST/PUT `/categories`, `/accounts` | Needs `simple.category.manage` / `simple.account.manage`. |
| GET/POST/PUT `/recurring-expenses`, POST `.../generate` | Needs `simple.recurring.manage`; generates drafts only. |
| GET `/reports?group=category|branch|manager|account|company` | Earned income, receipts, held funds, expenses, pending, net cash movement (not profit). |

## Phase 10B CRM API (`/api/v1/crm`)
All routes need the company module `education_crm` ON and the permission shown; scope is enforced on the server (company, branch, own-record rule). Errors are `{code, message}`.

| Route | Notes |
|---|---|
| GET `/options` | Companies with the CRM, branches, sources, courses, batches, campaigns, assignable staff and the caller's `can` flags. |
| GET `/overview` | Metrics from `CrmQuery::metrics` (`crm.dashboard.view`). |
| GET/POST `/leads`, GET/PUT `/leads/{id}` | List with tabs/filters; create (409 `possible_duplicate` unless `confirm_duplicate`); edit (incl. `campaign`). |
| POST `/leads/{id}/assign|status|activities|reopen|lost|ready|archive|restore`, POST `/leads/bulk-assign` | Status changes keep history; Enrolled is impossible by hand. |
| POST `/leads/{id}/review` | `decision` = submitted (staff, `crm.lead.edit`) or reviewed/approved/returned (`crm.review.manage`; returned needs a reason). |
| GET/POST `/visitors`, GET/POST/PUT `/sources`, POST `/sources/{id}/archive|restore` | One primary source per lead; sources are archived, never deleted. |
| GET/POST `/followups`, POST `/followups/{id}/complete|reschedule|cancel` | Reschedule keeps history. |
| GET/POST/PUT `/campaigns`, GET `/campaigns/{id}|analytics|options`, POST `/campaigns/{id}/status` | `crm.campaign.view` / `crm.campaign.manage`. |
| GET `/education/students/options`, GET/POST `/education/students`, GET/POST `/education/students/{id}`, GET `.../photo`, POST `.../payments` | `education.student.view` / `.manage`. Admission creates the invoice, advance receipt, student and CRM enrolment in one transaction. Update is POST (multipart photo). Payment cannot exceed the due. |
| GET `/campaigns/marketing`, GET/POST `/campaigns/messages`, DELETE `/campaigns/messages/{id}` | Marketing dashboard figures (today/month/total, 12-month series); SMS count records (add/remove needs `crm.campaign.manage`, audited). Cost comes only from recorded campaign expenses. |
| POST `/campaigns/{id}/expenses`, POST `.../expenses/link`, DELETE `.../expenses/{entry}` | Spend is a Phase 05 expense (`FinanceService::record`, idempotency key, approval limit applies). One expense belongs to one campaign. |
| GET `/reports`, GET `/reports/{key}` (+`format=csv`) | 11 reports; filters `company, branch, source, course, priority, status, from, to`. CSV needs `crm.report.export`, is audited and formula-safe (a leading `=`, `+`, `-`, `@`, tab or CR gets an apostrophe). |
| GET `/notifications`, POST `/notifications/read` | Computed when opened; each event once per user. |

## Phase 10E - attendance (`/api/v1/education/attendance`, module `student_attendance`)
| Route | Notes |
|---|---|
| GET `/options`, `/routine`, `/dashboard`, `/roster`, `/sessions`, `/sessions/{id}`, `/corrections`, `/report/{daily|monthly|students|batches|courses|instructors}` | `education.attendance.view`; reports of at most 93 days for instructor submission. |
| POST `/sessions` (`submit` true/false), `/sessions/{id}/submit`, `/sessions/{id}/corrections` | `education.attendance.take`; 409 `already_submitted`, 422 `incomplete`. |
| POST `/sessions/{id}/review`, `/corrections/{id}/decide` | `education.attendance.manage`. |

## Exams and results (LSIT-010F-01), all under `/api/v1/education/exams`
options, overview, notifications, report/{type} (`?format=csv`), categories, grading-policies, corrections (+ `/corrections/{id}/decide`), list/create, `{id}` show/patch, roster, schedule, reschedule, cancel, start, marks (GET sheet / PATCH save with `version`, `submit`), submit, review, return, approve, publish, results, merit, marksheet/{student}, retake, `{id}/corrections`. Also `GET /education/students/{uuid}/results` and `/certificate-data`. Every call needs the `examinations` module ON and the matching `education.exam.*` permission; errors use `{code, message}`.

## Certificates (LSIT-010F-02), under `/api/v1/education/certificates` (module `certificates` + `education.certificate.*`)
`GET options|overview|students|verify|settings|report/{type}[?format=csv]|student/{studentId}`, `GET /` (list), `GET /{id}`, `GET /{id}/preview` (watermarked PDF, no number/QR), `GET /{id}/download[?print=1]` (stored PDF only), `POST /` (draft; 409 `duplicate`), `POST /{id}/submit|approve|issue|discard|revoke|corrections`, `POST /corrections/{id}/decide`, `POST /bulk`, `POST /bulk/download` (zip|pdf), `PUT /settings`. Public: `GET /verify/certificate/{token}` (HTML, no login, throttled, noindex).
