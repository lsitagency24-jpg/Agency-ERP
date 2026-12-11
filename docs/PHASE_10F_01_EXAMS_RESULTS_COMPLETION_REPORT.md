# LSIT-010F-01 — Exams and Results Management: completion report

Sector: Life Support IT Institute, workspace `/education`. Status: **built and tested in the sandbox, NOT deployed** (waiting for the owner's "live push"). Certificates are not started.

## 1. Scope delivered
Exam categories, exams with configurable components, scheduling, roster, exam attendance, marks entry grid, central result calculator, grading policies, review / approve / publish workflow, merit list, marksheet, corrections, retakes, student profile section, education dashboard integration, 15 reports with CSV and print, in-app notifications, audit logging, English and Bangla.

## 2. Not touched (by instruction)
`/ceo`, its sidebar and APIs; other companies; Certificates (stays "Planned"); finance, ledger and payments; public portal; legacy import; SMS / WhatsApp / email.

## 3. Database (additive migration `2026_12_26_000001_phase10f_exams_results`)
Eleven new tables, see `docs/DATABASE_DESIGN.md`. Unique constraints: exam code per company, roster (exam + student), marks (exam + student + component), results (exam + student + revision), result reference. Optimistic locking through `edu_exams.version`. No existing table was changed.

## 4. Backend
`ResultCalculator` (the only place that computes), `ExamService`, `ExamInsights`, `ExamSettings`, `ExamNotifier`, `ExamController`, 34 routes under `/api/v1/education/exams` plus two student endpoints. Module `examinations` is implemented and enabled by `lsit:setup`; ten new `education.exam.*` permissions (see `docs/ROLE_PERMISSION_MATRIX.md`).

## 5. Frontend
`EduExamsPage` (Overview, Examinations, Exam Schedule, Marks Entry, Results, Merit List, Reports, Grading Settings), `EduExamDetailPage`, `EduExamMarksPage` (spreadsheet-style grid, arrow / Enter navigation, search, filters, draft, submit, unsaved-changes warning), `EduMarksheetPage` (A4 print, English / Bangla, draft label when unpublished), `StudentExams` section in the student profile, exams block and quick actions on the Education dashboard.

## 6. Rules implemented
Exam lifecycle (draft, scheduled, in progress, completed, cancelled) is separate from result lifecycle (not started, entry, submitted, review, approved, published, returned). Absent is never zero. Missing required marks mean incomplete and block approval and publication. A required component that is absent is a fail; optional missing components are excluded. Component pass marks and overall pass percentage are both enforced. Grade ranges cannot overlap or leave gaps; no policy is switched on automatically. Nobody approves their own submission; correction approval needs a different user. Published results are immutable: a correction creates a new revision and keeps the original. Retakes are separate linked exams.

## 7. Test results (honest)
| Check | Result |
|---|---|
| PHPUnit full suite (SQLite) | PASS: 298 tests, 296 passed, 2 skipped (as before), 0 failed |
| New `ExamTest` (24 tests: calculator, categories, creation, conflicts, reschedule, marks validation, workflow, no self-approval, corrections, retakes, merit ties, isolation, reports, CSV, finance and attendance untouched) | PASS |
| `npx tsc --noEmit` | PASS |
| `npm run build` | PASS |
| Browser check `tests/e2e/exams-check.cjs` (create exam, marks entry, rejection of 55 in a 50 cell, submit, second user approves and publishes, marksheet, merit, report, grading example, dashboard, student profile, `/ceo` still loads, no page errors) | PASS (17 of 17) |
| `lsit:audit-verify`, `lsit:accounting-verify` on the throw-away database | PASS |
| `migrate --pretend` | PASS |
| MariaDB migration and real concurrency test | NOT EXECUTED in this round (MariaDB was not started). Optimistic locking is covered by a SQLite stale-version test only. Run before production. |
| Bangla / dark mode / mobile screenshots | NOT EXECUTED for the exam screens (English light desktop screenshots only). |
| Live site check | NOT POSSIBLE from the sandbox. |

## 8. Known limitations
Unweighted components only (no weighted scoring); no common exam across several batches; no server-side PDF (browser print only); institute logo not served on the marksheet; "withheld" result outcome not implemented; notifications are computed when opened (no background job); attendance-based exam eligibility has no threshold because the owner has not defined one; certificate eligibility is not decided (the `certificate-data` endpoint only exposes facts); CEO exam provider is deferred (the dashboard block is the contract).

## 9. Deployment
Nothing was pushed. Update is additive (one new migration, `lsit:setup` seeds the exam categories and permissions). Take the usual backup decision with the owner before "live push".

## 10. Stop
LSIT-010F-01 is complete. Certificates (010F-02 or later) are not started.
