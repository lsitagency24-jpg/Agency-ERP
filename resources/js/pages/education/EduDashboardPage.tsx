import { ErrorState, Skeleton } from '@/components/States';
import { Button, Card, LinkButton, PageHeader, SelectInput } from '@/components/ui';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Taka } from '../accounts/shared';
import type { MessageKey } from '@/i18n';
import { CompanyPicker, nm, useEduScope, type Ref } from './kit';

type Planned = { state: 'planned' };
type Money = { state: 'ok'; value: string };
type Dash = { data: {
    cards: { students_total: Planned; admissions_today: Planned; leads_total: Planned; leads_today: Planned; collection_total: Money; due_total: Money };
    education: { courses_active: number; categories_active: number; batches_running: number; batches_planned: number; batches_upcoming: number };
    twelve_months: { month: string; collected: string; expenses: string }[];
    upcoming_payments: { id: string; number: string | null; due_date: string | null; outstanding: string }[];
    upcoming_classes: { batch: string; code: string; course: string | null; course_bn: string | null; branch: string | null; days: string[]; time_start: string | null; time_end: string | null; today: boolean }[];
    branches: (Ref & { batches_running: number; batches_planned: number; collected: string; dues: string })[];
    money_scope: string;
} };

const num = (s: string) => Number(s.replace(/,/g, '')) || 0;

function Tile({ label, v, testId }: { label: string; v: Planned | Money; testId: string }) {
    const { t } = useApp();
    return (
        <Card className="min-h-[88px]">
            <p className="text-xs text-muted">{label}</p>
            <p className="mt-1 text-xl font-semibold" data-testid={testId}>{v.state === 'planned' ? <span className="text-sm font-normal text-muted" title={t('edu.plannedHint')}>{t('edu.planned')}</span> : <Taka v={v.value} />}</p>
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
                                {([['edu.qa.newLead'], ['edu.qa.newAdmission']] as const).map(([k]) => <Button key={k} variant="secondary" disabled title={t('edu.plannedHint')}>{t(k as MessageKey)} · {t('edu.qa.soon')}</Button>)}
                                <LinkButton to="/finance/payments" variant="secondary">{t('edu.qa.collect')}</LinkButton>
                                {co?.can_manage_courses && <LinkButton to="/education/courses" variant="secondary">{t('edu.qa.addCourse')}</LinkButton>}
                                {co?.can_manage_batches && <LinkButton to="/education/batches" variant="secondary">{t('edu.qa.addBatch')}</LinkButton>}
                                <LinkButton to="/finance/expenses" variant="secondary">{t('edu.qa.addExpense')}</LinkButton>
                            </div>
                        </Card>
                    </div>
                    <div className="grid gap-4 lg:grid-cols-3">
                        <Card title={t('edu.sec.today')}><p className="text-sm text-muted">{t('edu.planned')} — {t('edu.plannedHint')}</p></Card>
                        <Card title={t('edu.sec.pipeline')}><p className="text-sm text-muted">{t('edu.planned')} — {t('edu.plannedHint')}</p></Card>
                        <Card title={t('edu.sec.upcomingPay')}>
                            {x.upcoming_payments.length === 0 ? <p className="text-sm text-muted">{t('edu.noUpcomingPay')}</p> : (
                                <ul className="space-y-1 text-sm" data-testid="edu-upcoming-pay">{x.upcoming_payments.map((p) => <li key={p.id} className="flex justify-between gap-2"><span>{p.number} · {p.due_date}</span><Taka v={p.outstanding} /></li>)}</ul>
                            )}
                        </Card>
                    </div>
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
