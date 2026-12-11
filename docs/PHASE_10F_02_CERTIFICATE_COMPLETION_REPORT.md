# LSIT-010F-02 Completion Report - Automatic Certificate Generation, Original PDF Template and QR Verification

Status: built and tested in the sandbox. NOT deployed (waiting for the owner's "live push"). Result labels: PASS / FAIL / NOT EXECUTED.

## 1. Scope
Inside `/education/certificates` only. `/ceo`, its sidebar and APIs untouched. No other company, no new design, no student self-service, no WhatsApp/email delivery, no fees, no legacy import, no financial change.

## 2-4. Original PDF analysis, structure, fonts (analysis of the owner's file; the file itself is not committed because it holds a real student's data)
- A4 landscape 841.9 x 595.3 pt, one page, no rotation. Live (non-flattened) text, so dynamic text can be removed from the content stream. 3 masked raster images (watermark, logo, signatures); everything else is vector.
- Embedded subset fonts: Times New Roman (regular/bold), Roboto Medium (name), Roboto Bold (VERIFY/ISSUE), Franklin Gothic Heavy, Corbel Bold. Subsets cannot render new text, so new text uses full metric-compatible fonts: Tinos (for Times New Roman) and Roboto Medium/Bold (Apache-2.0, see `resources/certificate/FONT_LICENSES.md`).
- The original carried Illustrator private data, a page thumbnail, XMP metadata and the student's name as the document title. All stripped.

## 5-7. Master template, field map, hidden data
`scripts/certificate/build_master.py` removes the sample text operators (name, VERIFY, ISSUE, course, duration, and the father/mother/date values) from the content stream; fixed labels ("Father's Name:" etc.) stay. Nothing is covered by white boxes. Coordinates were read from the content stream (`CertificateLayout`). Scan of master: sample name, father, DOB, number absent from text and objects - PASS (also an automated test).

## 8. Engine
FPDI (imports the master page) + TCPDF (overlay text, vector QR). Pure PHP, runs on Hostinger. `vendor/` already ships in the deploy branch. Output: one page, embedded fonts, hash stored.

## 9-12. Dynamic fields
Verify number, issue date DD-MM-YYYY (Asia/Dhaka), name (uppercase, centered, shrinks to a minimum then refuses - never clipped; test PASS), course line (bold name + "(Three Month)" from the course duration, never invented; missing duration is refused), father, mother, DOB DD/MM/YYYY, QR (62 pt = about 21.9 mm, ECC Q, 6 pt white quiet zone, below the ISSUE date).

## 13. Visual fidelity
300 dpi comparison against the original with dynamic areas excluded: 7,616,785 static pixels, 0 differ (max diff 0) - PASS (`scripts/certificate/compare.py`). Side-by-side looked identical. Small known difference: new text uses Tinos/Roboto full fonts instead of the original subsets (very slightly different glyph rendering).

## 14. QR
The QR decodes (zxing) from the downloaded PDF at 300 dpi to `/verify/certificate/{token}` - PASS. Printed-paper/phone-camera scan: NOT EXECUTED.

## 15-17. Numbering, token, eligibility
Number `LSIT000001` (prefix and length configurable) from a row-locked sequence (`lockForUpdate`), assigned only at issue inside the same transaction as the PDF; a PDF failure rolls the number back. Public token: 40 random characters, separate from the number. Eligibility is configurable and traceable: student status completed OR a published pass, or an authorised manual confirmation with a written note. No attendance or marks threshold is invented. Fees never block. Missing father/mother/DOB/course duration blocks with a link to fix the profile. One live certificate per student (unique key, 409 on repeat).

## 18-22. Lifecycle, issue, reprint, correction, revoke
Draft, Awaiting approval, Issued, Superseded, Revoked. Issue is idempotent. Download and print serve the stored PDF after a SHA-256 integrity check (tampered file refused - test PASS); no new record. Snapshot at issue is immutable (test PASS). Correction needs a reason and a different approver; approval issues a NEW number and supersedes the old one; failure restores the old one. Revoke needs a reason, is audited, and the public page shows "Revoked" at once without the reason.

## 23. Public verification
`/verify/certificate/{token}`: no login, throttled (30/min), noindex, no-store. Shows institute, number, name, course, duration, issue date, status (Valid / Revoked / Superseded / Not found). Never shows father, mother, DOB, mobile, email, address, payments or a PDF - PASS (test). Unknown or malformed tokens answer the same "not found" page.

## 24. Internal verify and QR scan
Verify by number or link. Camera scan only on a button click, uses the browser's built-in QR detector, camera stopped after scan, nothing stored. Browsers without the detector get a message to type the number. Camera scan itself: NOT EXECUTED (no camera in the sandbox).

## 25. Template settings
Shows the locked template version, hash and field map. Numbering, prefix and policy are editable by users with the numbering permission. Uploading and versioning NEW templates is NOT built (the schema supports versions); only the locked original is available. Listed as a limitation.

## 26. Storage
Private `local` disk, `certificates/{company}/{number}-{random}.pdf`, sanitized download names, hash stored. Back up the storage folder with the database.

## 27-28. Bulk, reports
Bulk: up to 100 students, per-student result, idempotent, ZIP and combined PDF of stored files. Reports: daily, monthly, branch, course, batch, pending, reissued, revoked; date and branch filters; CSV through the formula-safe `CrmReportService::safeCell`; print.

## 29-31. Integration
Education dashboard: certificates block (eligible, issued today/month, pending approvals) and a Generate Certificate quick action; nothing removed. Student profile: Certificates section with eligibility and download. CEO: only the reusable `CertificateService::dashboardBlock` contract (not wired).

## 32-33. Permissions and audit
12 permissions `education.certificate.*` (sensitive ones flagged). CEO, Super Admin, Company Manager all; Branch Manager scoped to own branches (no revoke, template, numbering, correction approval); instructors none. Enforced on the server; every action audited (and a per-certificate history). `lsit:audit-verify`: intact.

## 34. Bangla names - LIMITATION
TCPDF cannot shape Bengali and no Bengali font could be bundled. Bangla-script names, parent names are blocked with a clear message (Latin names only). Needs a shaping-capable engine plus a Bengali font to lift.

## 35. Tests
- `tests/Feature/CertificateTest.php`: 19 tests, 230 assertions - PASS (numbering, duplicates, idempotency, reprint, integrity, public privacy, snapshot, revoke, correction, eligibility, manual confirmation, missing data, long name, Bangla block, bulk ZIP/PDF, preview, permissions/isolation, reports/CSV, missing duration, master scan).
- Full suite: 317 tests, 315 passed, 2 skipped, 0 failed - PASS. Two older tests were updated for the new implemented module (module list, operational count).
- `npx tsc --noEmit`: PASS. `npm run build`: PASS.
- Browser (throw-away DB, `tests/e2e/certificates-check.cjs`): overview 8 cards, generate, preview, issue, number, PDF download, public page valid and private, dashboard block, profile list, revoke then public "Revoked", no page errors - PASS.
- NOT EXECUTED: MariaDB migration and concurrent-issue test (sandbox has SQLite only; row lock is used but not exercised under real concurrency), `lsit:accounting-verify` (needs a migrated ledger; no financial code changed), phone scan of a printed certificate, camera scan, real-hosting render.

## 36. Known issues / limits
Bangla names; uploads of new templates; the PDF has an unused non-embedded Helvetica font reference from the engine (no text uses it); font glyph shapes differ marginally from the original subsets; certificate pages for revoked/superseded numbers remain downloadable by authorised users (marked in the history).

## 37. Deployment
Not deployed. After "live push": `main` push, then `bash scripts/build-deploy-branch.sh --push`. The post-deploy cron runs the migration and setup (new permissions attach to existing roles then). Additive only; no data touched.
