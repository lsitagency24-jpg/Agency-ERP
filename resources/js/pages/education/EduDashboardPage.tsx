import { ErrorState, Skeleton } from '@/components/States';
import { Button, Card, LinkButton, PageHeader, SelectInput } from '@/components/ui';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Taka } from '../accounts/shared';
import type { MessageKey } from '@/i18n';
import { CompanyPicker, nm, useEduScope, type Ref } from './kit';

type Planned = { state: 'planned' };
type Money = { state: 'ok'; value: string };
type Count = { state: 'count'; value: number };
type Pipe = { state: 'ok'; pipeline: Record<string, number>; ready_for_admission: number };
type Work = { state: 'ok'; followups_today: number; followups_overdue: number; new_today: number; unassigned: number };
type Dash = { data: {
    cards: { students_total: Planned | Count; admissions_today: Planned | Count; leads_total: Planned | Count; leads_today: Planned | Count; collection_total: Money; due_total: Money };
    education: { courses_active: number; categories_active: number; batches_running: number; batches_planned: number; batches_upcoming: number };
    twelve_months: { month: string; collected: string; expenses: string }[];
    upcoming_payments: { id: string; number: string | null; due_date: string | null; outstanding: string }[];
    upcoming_classes: { batch: string; code: string; course: string | null; course_bn: string | null; branch: string | null; days: string[]; time_start: string | null; time_end: string | null; today: boolean }[];
    branches: (Ref & { batches_running: number; batches_planned: number; collected: string; dues: string })[];
    lead_pipeline: Planned | Pipe; todays_work: Planned | Work; crm: { can: { lead: boolean; followup: boolean; campaign: boolean } } | null;
    attendance: Planned | ({ state: 'ok'; date: string; classes_today: number; pending: number; rate: number | null; can_take: boolean; records: { present: number; absent: number; late: number; leave: number }; students: { present: number; absent: number; late: number; leave: number };
        batch_wise: { id: string; name: string; present: number; absent: number; late: number; leave: number; rate: number | null }[]; branch_wise: { id: string | null; name: string; name_bn: string | null; present: number; absent: number; late: number; leave: number; rate: number | null }[] });
    exams?: Planned | { state: 'ok'; upcoming: number; today: number; completed: number; marks_pending: number; awaiting_approval: number; published: number; pass_rate: number | null; passed_attempts: number; failed_attempts: number;
        pending: { id: string; code: string; name: string; exam_date: string }[]; can: { create: boolean; marks: boolean; review: boolean } };
    certificates?: Planned | { state: 'ok'; eligible_awaiting: number; issued_today: number; issued_month: number; pending_approvals: number; can_generate: boolean };
    money_scope: string;
} };

const num = (s: string) => Number(s.replace(/,/g, '')) || 0;

function Tile({ label, v, testId }: { label: string; v: Planned | Money | Count; testId: string }) {
    const { t } = useApp();
    return (
        <Card className="min-h-[88px]">
            <p className="text-xs text-muted">{label}</p>
            <p className="mt-1 text-xl font-semibold" data-testid={testId}>{v.state === 'planned' ? <span className="text-sm font-normal text-muted" title={t('edu.plannedHint')}>{t('edu.planned')}</span> : v.state === 'count' ? v.value : <Taka v={v.value} />}</p>
        </Card>
    );
}

function Months({ rows }: { rows: Dash['data']['twelve_months'] }) {
    const { t } = useApp();
    const max = Math.max(1, ...rows.flatMap((r) => [num(r.collected), num(r.expenses)]));
    return (
        <div data-testid="edu-months">
            <div className="flex h-40 items-end gap-2" role="img" aria-label={t('edu.sec.months')}>
                {rows.map((r) => (
                    <div key={r.month} className="flex flex-1 flex-col items-center justify-end gap-1">
                        <div className="flex h-32 w-full items-end justify-center gap-0.5">
                            <div className="w-2 rounded-t bg-primary" style={{ height: `${(num(r.collected) / max) * 100}%` }} title={`${t('edu.collected')} ${r.collected}`} />
                            <div className="w-2 rounded-t bg-warning-fg" style={{ height: `${(num(r.expenses) / max) * 100}%` }} title={`${t('edu.expenses')} ${r.expenses}`} />
                        </div>
                        <span className="text-[10px] text-muted">{r.month.slice(5)}</span>
                    </div>
                ))}
            </div>
            {rows.every((r) => num(r.collected) === 0 && num(r.expenses) === 0) && <p className="mt-2 text-xs text-muted" data-testid="edu-months-empty">{t('edu.noMoney')}</p>}
            <p className="mt-2 flex gap-4 text-xs text-muted"><span><span className="mr-1 inline-block h-2 w-2 rounded-sm bg-primary" />{t('edu.collected')}</span><span><span className="mr-1 inline-block h-2 w-2 rounded-sm bg-warning-fg" />{t('edu.expenses')}</span></p>
        </div>
    );
}

export default function EduDashboardPage() {
    const { t, locale } = useApp();
    const sc = useEduScope();
    const [branch, setBranch] = useState('');
    const d = useFetch<Dash>(sc.company ? `/education/dashboard?company=${sc.company.id}${branch ? `&branch=${branch}` : ''}` : null, [sc.company?.id, branch]);
    // A branch manager has no company-wide view: when "all branches" is refused, open their own branch instead of an error.
    useEffect(() => { if (d.error && !branch && sc.company?.branches?.length) setBranch(sc.company.branches[0].id); }, [d.error, branch, sc.company]);
    if (sc.error) return <ErrorState onRetry={sc.reload} title={t('edu.loadError')} />;
    if (!sc.loading && !sc.company) return <Card><p className="text-sm text-muted">{t('edu.noWorkspace')}</p></Card>;
    const x = d.data?.data;
    const co = sc.company;
    return (
        <div className="ceo-glass space-y-5" data-testid="edu-dashboard">
            <PageHeader title={t('edu.dash.title')} description={co ? `${nm(co, locale)} — ${t('edu.dash.sub')}` : t('edu.dash.sub')} />
            <div className="ov-bar" role="search"><div className="ov-bar-row">
                <CompanyPicker companies={sc.companies} value={co?.id ?? ''} onChange={(id) => { setBranch(''); sc.setCompany(id); }} />
                <label className="ov-field ov-inline">{t('edu.branch')}<SelectInput value={branch} onChange={(e) => setBranch(e.target.value)} data-testid="edu-branch"><option value="">{t('edu.allBranches')}</option>{(co?.branches ?? []).map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></label>
            </div></div>
            {d.error && !x && <Card><ErrorState onRetry={d.reload} title={t('edu.loadError')} /></Card>}
            {!x && !d.error && <div className="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">{Array.from({ length: 6 }).map((_, i) => <Skeleton key={i} className="h-[88px]" />)}</div>}
            {x && (
                <>
                    <div className="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                        <Tile label={t('edu.card.students')} v={x.cards.students_total} testId="card-students" />
                        <Tile label={t('edu.card.admissionsToday')} v={x.cards.admissions_today} testId="card-admissions" />
                        <Tile label={t('edu.card.leads')} v={x.cards.leads_total} testId="card-leads" />
                        <Tile label={t('edu.card.leadsToday')} v={x.cards.leads_today} testId="card-leads-today" />
                        <Tile label={t('edu.card.collection')} v={x.cards.collection_total} testId="card-collection" />
                        <Tile label={t('edu.card.due')} v={x.cards.due_total} testId="card-due" />
                    </div>
                    <p className="text-xs text-muted">{t('edu.moneyScope')}</p>
                    <div className="grid gap-3 sm:grid-cols-3">
                        <Card><p className="text-xs text-muted">{t('edu.coursesActive')}</p><p className="mt-1 text-xl font-semibold" data-testid="edu-courses-active">{x.education.courses_active}</p></Card>
                        <Card><p className="text-xs text-muted">{t('edu.batchesRunning')}</p><p className="mt-1 text-xl font-semibold" data-testid="edu-batches-running">{x.education.batches_running}</p></Card>
                        <Card><p className="text-xs text-muted">{t('edu.batchesUpcoming')}</p><p className="mt-1 text-xl font-semibold">{x.education.batches_upcoming}</p></Card>
                    </div>
                    <div className="grid gap-4 lg:grid-cols-3">
                        <div className="lg:col-span-2"><Card title={t('edu.sec.months')}><Months rows={x.twelve_months} /></Card></div>
                        <Card title={t('edu.sec.quick')}>
                            <div className="grid gap-2" data-testid="edu-quick">
                                {x.attendance.state === 'ok' && x.attendance.can_take && <LinkButton to="/education/attendance?tab=take" data-testid="qa-attendance">{t('att.take')}</LinkButton>}
                                {x.exams?.state === 'ok' && x.exams.can.create && <LinkButton to="/education/exams?tab=exams" variant="secondary" data-testid="qa-exam-create">{t('ex.a.create')}</LinkButton>}
                                {x.exams?.state === 'ok' && x.exams.can.marks && <LinkButton to="/education/exams?tab=marks" variant="secondary" data-testid="qa-exam-marks">{t('ex.a.marks')}</LinkButton>}
                                {x.certificates?.state === 'ok' && x.certificates.can_generate && <LinkButton to="/education/certificates?tab=generate" variant="secondary" data-testid="qa-cert-generate">{t('cert.quick')}</LinkButton>}
                                {x.exams?.state === 'ok' && <LinkButton to="/education/exams?tab=results" variant="secondary" data-testid="qa-exam-results">{t('ex.a.results')}</LinkButton>}
                                {x.crm?.can.lead && <LinkButton to="/education/crm?tab=leads&new=lead" variant="secondary" data-testid="qa-lead">{t('edu.qa.newLead')}</LinkButton>}
                                {x.crm?.can.lead && <LinkButton to="/education/crm?tab=visitors&new=visitor" variant="secondary" data-testid="qa-visitor">{t('crm.add.visitor')}</LinkButton>}
                                {x.crm?.can.followup && <LinkButton to="/education/crm?tab=followups" variant="secondary" data-testid="qa-followup">{t('crm.add.followup')}</LinkButton>}
                                {x.crm?.can.campaign && <LinkButton to="/education/marketing?new=1" variant="secondary" data-testid="qa-campaign">{t('crm.mk.new')}</LinkButton>}
                                <Button variant="secondary" disabled title={t('edu.plannedHint')}>{t('edu.qa.newAdmission' as MessageKey)} · {t('edu.qa.soon')}</Button>
                                <LinkButton to="/finance/payments" variant="secondary">{t('edu.qa.collect')}</LinkButton>
                                {co?.can_manage_courses && <LinkButton to="/education/courses" variant="secondary">{t('edu.qa.addCourse')}</LinkButton>}
                                {co?.can_manage_batches && <LinkButton to="/education/batches" variant="secondary">{t('edu.qa.addBatch')}</LinkButton>}
                                <LinkButton to="/finance/expenses" variant="secondary">{t('edu.qa.addExpense')}</LinkButton>
                            </div>
                        </Card>
                    </div>
                    <div className="grid gap-4 lg:grid-cols-3">
                        <Card title={t('edu.sec.today')}>{x.todays_work.state === 'ok' ? (
                            <ul className="space-y-1 text-sm" data-testid="edu-today-work">
                                <li className="flex justify-between"><Link className="text-link hover:underline" to="/education/crm?tab=followups&view=today">{t('ov.lead.followups_today')}</Link><b className="tnum">{x.todays_work.followups_today}</b></li>
                                <li className="flex justify-between"><Link className="text-link hover:underline" to="/education/crm?tab=followups&view=overdue">{t('ov.lead.followups_overdue')}</Link><b className="tnum">{x.todays_work.followups_overdue}</b></li>
                                <li className="flex justify-between"><Link className="text-link hover:underline" to="/education/crm?tab=leads&view=new">{t('ov.lead.new')}</Link><b className="tnum">{x.todays_work.new_today}</b></li>
                                <li className="flex justify-between"><Link className="text-link hover:underline" to="/education/crm?tab=leads&view=unassigned">{t('ov.lead.unassigned')}</Link><b className="tnum">{x.todays_work.unassigned}</b></li>
                            </ul>) : <p className="text-sm text-muted">{t('edu.planned')} — {t('edu.plannedHint')}</p>}</Card>
                        <Card title={t('edu.sec.pipeline')}>{x.lead_pipeline.state === 'ok' ? (
                            <ul className="space-y-1 text-sm" data-testid="edu-pipeline">{(['hot', 'warm', 'cool', 'enrolled', 'lost'] as const).map((k) => <li key={k} className="flex justify-between"><span>{t(k === 'enrolled' ? 'crm.s.enrolled' : k === 'lost' ? 'crm.s.lost' : (`crm.pr.${k}` as MessageKey))}</span><b className="tnum">{(x.lead_pipeline as Pipe).pipeline[k]}</b></li>)}
                                <li className="flex justify-between border-t border-border pt-1"><Link className="text-link hover:underline" to="/education/crm?tab=leads&view=ready">{t('crm.s.admission_pending')}</Link><b className="tnum">{x.lead_pipeline.ready_for_admission}</b></li></ul>) : <p className="text-sm text-muted">{t('edu.planned')} — {t('edu.plannedHint')}</p>}</Card>
                        <Card title={t('edu.sec.upcomingPay')}>
                            {x.upcoming_payments.length === 0 ? <p className="text-sm text-muted">{t('edu.noUpcomingPay')}</p> : (
                                <ul className="space-y-1 text-sm" data-testid="edu-upcoming-pay">{x.upcoming_payments.map((p) => <li key={p.id} className="flex justify-between gap-2"><span>{p.number} · {p.due_date}</span><Taka v={p.outstanding} /></li>)}</ul>
                            )}
                        </Card>
                    </div>
                    {x.attendance.state === 'ok' && (() => { const a = x.attendance; return (
                        <Card title={t('att.dash.title')} actions={<Link className="text-sm text-link hover:underline" to="/education/attendance">{t('att.dash.open')}</Link>}>
                            <div className="grid gap-3 sm:grid-cols-3 lg:grid-cols-7" data-testid="edu-attendance">
                                {([['att.todayClasses', a.classes_today], ['att.s.present', a.records.present], ['att.s.absent', a.records.absent], ['att.s.late', a.records.late], ['att.s.leave', a.records.leave], ['att.rate', a.rate == null ? '—' : `${a.rate}%`], ['att.pending', a.pending]] as [MessageKey, string | number][]).map(([k, v]) => (
                                    <div key={k}><p className="text-xs text-muted">{t(k)}</p><p className="text-lg font-semibold tnum" data-testid={`dash-${k}`}>{v}</p></div>))}
                            </div>
                            <p className="mt-2 text-xs text-muted">{t('att.unitNote')}</p>
                            {(a.batch_wise.length > 0 || a.branch_wise.length > 0) && <div className="mt-3 grid gap-4 lg:grid-cols-2 text-sm">
                                <table><thead><tr className="text-left text-muted"><th>{t('att.batch')}</th><th className="text-right">{t('att.rate')}</th></tr></thead><tbody>{a.batch_wise.map((b) => <tr key={b.id}><td>{b.name}</td><td className="text-right">{b.rate == null ? '—' : `${b.rate}%`}</td></tr>)}</tbody></table>
                                <table><thead><tr className="text-left text-muted"><th>{t('edu.col.branch')}</th><th className="text-right">{t('att.rate')}</th></tr></thead><tbody>{a.branch_wise.map((b) => <tr key={b.id ?? b.name}><td>{nm(b, locale)}</td><td className="text-right">{b.rate == null ? '—' : `${b.rate}%`}</td></tr>)}</tbody></table>
                            </div>}
                        </Card>); })()}
                    {x.exams?.state === 'ok' && (() => { const e = x.exams; return (
                        <Card title={t('ex.dash.title')} actions={<Link className="text-sm text-link hover:underline" to="/education/exams">{t('ex.dash.open')}</Link>}>
                            <div className="grid gap-3 sm:grid-cols-4 lg:grid-cols-7" data-testid="edu-exams">
                                {([['ex.c.today', e.today], ['ex.c.upcoming', e.upcoming], ['ex.c.marks_pending', e.marks_pending], ['ex.c.awaiting_approval', e.awaiting_approval], ['ex.c.published', e.published], ['ex.c.pass_rate', e.pass_rate == null ? '—' : `${e.pass_rate}%`], ['ex.c.completed', e.completed]] as [MessageKey, string | number][]).map(([kk, v]) => (
                                    <div key={kk}><p className="text-xs text-muted">{t(kk)}</p><p className="mt-1 text-xl font-semibold">{v}</p></div>
                                ))}
                            </div>
                            {e.pending.length > 0 && <ul className="mt-3 divide-y divide-border text-sm" data-testid="edu-exams-pending">{e.pending.map((p) => <li key={p.id} className="flex justify-between py-1.5"><Link className="text-link hover:underline" to={`/education/exams/${p.id}`}>{p.code} · {p.name}</Link><span className="text-muted">{p.exam_date}</span></li>)}</ul>}
                        </Card>); })()}
                    {x.certificates?.state === 'ok' && (() => { const e = x.certificates; return (
                        <Card title={t('cert.cardTitle')} actions={<Link className="text-sm text-link hover:underline" to="/education/certificates">{t('ex.dash.open')}</Link>}>
                            <div className="grid gap-3 sm:grid-cols-4" data-testid="edu-certs">
                                {([['cert.dash.eligible', e.eligible_awaiting], ['cert.dash.today', e.issued_today], ['cert.dash.month', e.issued_month], ['cert.dash.pending', e.pending_approvals]] as [MessageKey, number][]).map(([kk, v]) => (
                                    <div key={kk}><p className="text-xs text-muted">{t(kk)}</p><p className="mt-1 text-xl font-semibold">{v}</p></div>
                                ))}
                            </div>
                        </Card>); })()}
                    <Card title={t('edu.sec.upcomingClasses')}>
                        {x.upcoming_classes.length === 0 ? <p className="text-sm text-muted">{t('edu.noClasses')}</p> : (
                            <ul className="divide-y divide-border text-sm" data-testid="edu-classes">{x.upcoming_classes.map((c) => (
                                <li key={c.code} className="flex flex-wrap justify-between gap-2 py-2"><span className="font-medium">{c.batch} · {locale === 'bn' && c.course_bn ? c.course_bn : c.course}</span>
                                    <span className="text-muted">{c.branch} · {c.days.map((dd) => t(`edu.day.${dd}` as MessageKey)).join(', ')} {c.time_start ? `${c.time_start}–${c.time_end}` : ''}{c.today ? ` · ${t('edu.today')}` : ''}</span></li>
                            ))}</ul>
                        )}
                    </Card>
                    <Card title={t('edu.sec.branches')}>
                        <div className="overflow-x-auto"><table className="w-full text-sm" data-testid="edu-branches"><thead><tr className="text-left text-muted"><th>{t('edu.col.branch')}</th><th className="text-right">{t('edu.col.running')}</th><th className="text-right">{t('edu.col.planned')}</th><th className="text-right">{t('edu.col.collected')}</th><th className="text-right">{t('edu.col.dues')}</th></tr></thead>
                            <tbody>{x.branches.map((b) => <tr key={b.id}><td>{nm(b, locale)}</td><td className="text-right">{b.batches_running}</td><td className="text-right">{b.batches_planned}</td><td className="text-right"><Taka v={b.collected} /></td><td className="text-right"><Taka v={b.dues} /></td></tr>)}</tbody></table></div>
                    </Card>
                </>
            )}
        </div>
    );
}
