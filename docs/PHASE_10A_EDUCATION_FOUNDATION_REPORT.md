# Phase 10A - Education foundation (Life Support IT Institute)

Status: **step 1 built and tested in the sandbox (v0.10.0-step1). NOT deployed.** This report is updated when the owner approves a live push.

## 1. Implemented
- Education workspace (company module `education`), dashboard, course categories, courses, class batches, company sidebar, CEO overview education block, audit logs, permissions, tests.
- Not touched: old Student Management website, legacy data (nothing imported).

## 2. Sidebar
Global sidebar unchanged except one entry "Education workspace". Inside `/education` the menu follows the screenshot structure: Dashboard; CRM and marketing; Students; Finance; Office; Planning; Reports and system. Built items link; planned items are disabled with a "Planned" tag. Screenshots (sandbox run): `global-sidebar.png`, `workspace-dashboard.png`, `dashboard-bn-dark.png`, `dashboard-390.png`, `dashboard-768.png`.

## 3. Dashboard
Six summary cards (students, admissions today, leads, leads today = Planned; collection and due = real, company-wide), active courses, running and upcoming batches, 12-month collected vs expenses, quick actions (New lead and New admission disabled as Planned; the rest open real pages), upcoming payments (real invoices), running classes (real batches), branch-wise table. Today's work and lead pipeline show Planned.

## 4. Categories, courses, batches
- Categories: create, edit, search, status, archive/restore, Bangla names. Four editable starters seeded for the Institute only.
- Courses: code, name (EN/BN), category, description, duration + unit, optional total classes, fee (exact, minor units), all branches or chosen branches, status, archive. Archive refused while planned/running batches exist.
- Batches: code, name, course, branch (locked after creation), instructor (active staff of the company), dates, class days and time, capacity, status; branch managers see and manage only their branch; running batches cannot be archived.

## 5. Database
New tables: `course_categories`, `courses`, `course_branches`, `class_batches` (migration `2026_12_18_000001`, additive).

## 6. API
`GET /api/v1/education/options|dashboard|categories|courses|courses/{id}|batches|batches/{id}`; `POST/PUT categories, courses, batches`; `POST .../{id}/archive|restore`.

## 7. Shared modules
Money and dues use Simple Accounts and the billing service; expenses and payments open the existing pages (no duplicate posting); staff come from Phase 03 employees; audit logs use the shared logger.

## 8. CEO integration
`EducationOverviewProvider` gives real courses, running and upcoming batches and category counts per company. Students, admissions, fees outstanding, attendance, certificates stay unavailable.

## 9. Tests
Run in the sandbox: PHPUnit (see final numbers in the hand-off message), vitest, TypeScript, production build, browser check (`tests/e2e/education-check.cjs`: sidebar, dashboard, CRUD, Bangla, dark, 390 and 768 widths).

## 10. Not verified / limitations
No MariaDB run of the new migration, no backup restore proof, no MFA proof. Mobile Point already has education modules switched on from its template (see A-P10A-5). Fees are not linked to invoices until admission exists.

## 11. Next requirements
Leads and follow-ups, admission, students, attendance, exams, certificates, class routine; LSIT-ORG-001 steps (company-scoped roles, manager and staff dashboards, review workflow).

## Bangla summary (বাংলা সারসংক্ষেপ)
ধাপ ১ তৈরি ও পরীক্ষা হয়েছে, কিন্তু লাইভ হয়নি। লাইফ সাপোর্ট আইটি ইনস্টিটিউটের জন্য আলাদা শিক্ষা ওয়ার্কস্পেস, কোর্স ক্যাটাগরি, কোর্স, ক্লাস ব্যাচ, ড্যাশবোর্ড ও সাইডবার মেনু হয়েছে। ভর্তি, শিক্ষার্থী, উপস্থিতি, পরীক্ষা, সনদ এখনো "পরিকল্পিত"।
