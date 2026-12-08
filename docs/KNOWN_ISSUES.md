# Known Issues and Limits (end of Phase 01)

| ID | Issue | Impact | Plan |
|----|-------|--------|------|
| K-01 | Not deployed anywhere. Built and tested in a sandbox only. | No live system yet | Needs owner approvals listed in `DEPLOYMENT_GUIDE.md` §Phase 01 |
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
