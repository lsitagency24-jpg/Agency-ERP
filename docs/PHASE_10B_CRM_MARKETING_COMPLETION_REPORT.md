# Phase 10B completion report: CRM, visitors, follow-ups and marketing (Life Support IT Institute)

Status: built and tested in the sandbox on branches `phase-10b-crm` and `phase-10b-step3`. **Not deployed.** Stop after Phase 10B; Phase 10C is not started.

## What exists (implemented and tested)
- Central lead engine (`App\Services\Crm`): visitors, leads, one primary source per lead (dynamic sources, 13 defaults), priority (Hot/Warm/Cool) separate from status, pipeline, assignment and assignment history, follow-ups (schedule, complete, reschedule, cancel, overdue), communication timeline, status history, duplicate warning by normalised phone (returning visitor links to the existing lead), "ready for admission" without creating any student.
- Screens at `/education/crm`: overview, leads, visitors, follow-ups, sources, pipeline, reports, notifications bell; lead profile `/education/crm/leads/:id` with eight tabs and quick call/WhatsApp/copy.
- Marketing at `/education/marketing`: campaigns, lead attribution, spend recorded as normal Phase 05 expenses (the BDT 3,000 manager limit applies; waiting expenses are "pending", not "spent"), no double counting (one expense = one campaign, idempotency key), cost per lead only with recorded spend and at least one lead.
- Education dashboard cards, today's work, pipeline and quick actions; mandatory CEO overview integration (`CrmOverviewProvider`: lead cards, sources, cost, company and branch rows, overdue alert), all from `CrmQuery::metrics` so every screen shows the same number.
- 11 reports, print, CSV (formula-injection safe, audited), in-app notifications (once per event), optional manager review with history, audit logging, 14 CRM permissions and 5 role templates.
- Safety: company module `education_crm` is on only for Life Support IT; other companies show "not implemented"; no legacy data was imported; no fake data.

## Not built or not proven (honest list)
- Migrations were never run on MariaDB (K-43); no backup/restore proof, no MFA, live site not opened.
- No email/SMS/push notifications (K-44); no duplicate merge, no admission link, no configurable review policy (K-45); no screen for linking an old expense to a campaign (K-46); no dedicated staff workspace beyond the CRM page, and ORG-001 manager/staff dashboards remain (K-47).
- Phase 07 approval workflow does not exist; marketing expenses use the Phase 05 gate.
- Existing-company CEO/Education numbers for other sectors are unchanged.

## Deploy plan (only on the owner's "live push")
Fast-forward `main`, run `bash scripts/build-deploy-branch.sh --push`; migrations are additive. Before the push: run the three Phase 10B migrations on a MariaDB copy.

## Bangla summary (বাংলা সারাংশ)
Life Support IT-এর জন্য CRM তৈরি হয়েছে: ভিজিটর ও লিড নেওয়া, সোর্স, অগ্রাধিকার, দায়িত্ব দেওয়া, ফলো-আপ, যোগাযোগের টাইমলাইন, মার্কেটিং ক্যাম্পেইন ও খরচ (অনুমোদনের নিয়মসহ), নোটিফিকেশন, ম্যানেজার রিভিউ, রিপোর্ট ও নিরাপদ CSV। CEO ও Education ড্যাশবোর্ডে সংখ্যা নিজে থেকেই আসে। সব টেস্ট পাস, কিন্তু লাইভে দেওয়া হয়নি এবং MariaDB-তে নতুন migration চালানো হয়নি। ভর্তি (admission), ইমেইল/SMS নোটিফিকেশন ও ডুপ্লিকেট মার্জ এখনো বাকি। Phase 10C শুরু করা হয়নি।
