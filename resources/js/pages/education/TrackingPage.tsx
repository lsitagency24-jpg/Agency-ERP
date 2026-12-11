import { EmptyState, ErrorState, Skeleton } from '@/components/States';
import { Card, Field, PageHeader, StatusBadge, TextInput } from '@/components/ui';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { CompanyPicker, nm, useEduScope } from './kit';
import { todayStr } from './StaffPages';

type Week = { date: string; manager_present: boolean; cash_closed: boolean; staff_present: number; reports: number };
type Branch = {
    branch: { id: string; name: string; name_bn: string | null };
    managers: { name: string; status: string | null; check_in: string | null; check_out: string | null; report: boolean }[];
    staff: { total: number; present: number; reports: number };
    cash: { closed: boolean; difference: string | null; last_closed: string | null };
    work: { open: number; overdue: number; complaints_open: number };
    student_attendance_sessions: number;
    week: Week[];
};
type Data = { date: string; days: string[]; branches: Branch[] };

const Yes = ({ ok, yes, no }: { ok: boolean; yes: string; no: string }) => <StatusBadge tone={ok ? 'success' : 'danger'}>{ok ? yes : no}</StatusBadge>;

function Tile({ label, children, test }: { label: string; children: React.ReactNode; test?: string }) {
    return <div className="rounded-lg border border-border p-3"><div className="text-xs text-muted">{label}</div><div className="mt-1 text-sm font-semibold" data-testid={test}>{children}</div></div>;
}

function BranchCard({ x }: { x: Branch }) {
    const { t, locale } = useApp();
    const none = x.managers.length === 0;
    return (
        <Card title={nm(x.branch, locale)} className="space-y-3">
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Tile label={t('trk.manager')} test="trk-manager">
                    {none ? <StatusBadge tone="warning">{t('trk.noManagerRow')}</StatusBadge> : x.managers.map((m, i) => (
                        <div key={i}>{m.name}<div className="mt-1">{m.status ? <StatusBadge tone="success">{t('trk.came')} {m.check_in ?? ''}{m.check_out ? ` – ${m.check_out}` : ''}</StatusBadge> : <StatusBadge tone="danger">{t('trk.notCame')}</StatusBadge>}</div></div>
                    ))}
                </Tile>
                <Tile label={t('trk.managerReport')}>{none ? '—' : <Yes ok={x.managers.every((m) => m.report)} yes={t('trk.sent')} no={t('trk.notSent')} />}</Tile>
                <Tile label={t('trk.staffPresent')} test="trk-staff">{x.staff.present} / {x.staff.total}</Tile>
                <Tile label={t('trk.reports')} test="trk-reports">{x.staff.reports} / {x.staff.total}</Tile>
                <Tile label={t('trk.cash')} test="trk-cash"><Yes ok={x.cash.closed} yes={`${t('trk.closed')}${x.cash.difference && Number(x.cash.difference) !== 0 ? ` (${t('trk.diff')} ${x.cash.difference})` : ''}`} no={t('trk.notClosed')} />{!x.cash.closed && x.cash.last_closed && <div className="mt-1 text-xs font-normal text-muted">{t('trk.lastClosed')}: {x.cash.last_closed}</div>}</Tile>
                <Tile label={t('trk.studentAtt')} test="trk-sessions">{x.student_attendance_sessions}</Tile>
                <Tile label={t('trk.openWork')} test="trk-work">{x.work.open}{x.work.overdue > 0 && <span className="ml-2 text-danger">({x.work.overdue} {t('trk.overdue')})</span>}</Tile>
                <Tile label={t('trk.complaints')} test="trk-complaints">{x.work.complaints_open}</Tile>
            </div>
            <div className="overflow-x-auto"><table className="w-full text-xs" data-testid="trk-week">
                <thead><tr className="text-left text-muted"><th className="px-2 py-1">{t('off.date')}</th><th className="px-2 py-1">{t('trk.manager')}</th><th className="px-2 py-1">{t('trk.cash')}</th><th className="px-2 py-1">{t('trk.staffPresent')}</th><th className="px-2 py-1">{t('trk.reports')}</th></tr></thead>
                <tbody>{x.week.map((w) => <tr key={w.date} className="border-t border-border"><td className="px-2 py-1">{w.date}</td><td className="px-2 py-1">{w.manager_present ? '✔ ' + t('trk.came') : '✘ ' + t('trk.notCame')}</td><td className="px-2 py-1">{w.cash_closed ? '✔' : '✘'}</td><td className="px-2 py-1">{w.staff_present}</td><td className="px-2 py-1">{w.reports}</td></tr>)}</tbody>
            </table></div>
        </Card>
    );
}

export function TrackingPage() {
    const { t, locale } = useApp();
    const sc = useEduScope();
    const [date, setDate] = useState(todayStr());
    const d = useFetch<{ data: Data }>(sc.company ? `/education/tracking?company=${sc.company.id}&date=${date}` : null, [sc.company?.id, date]);
    if (sc.error) return <ErrorState onRetry={sc.reload} title={t('edu.loadError')} />;
    if (sc.loading) return <Skeleton className="h-40" />;
    return (
        <div className="ceo-glass space-y-4" data-testid="trk-page">
            <PageHeader title={t('trk.title')} description={t('trk.sub')} />
            <Card><div className="flex flex-wrap items-end gap-4">
                {sc.company && <CompanyPicker companies={sc.companies} value={sc.company.id} onChange={(id) => sc.setCompany(id)} />}
                <Field label={t('off.date')} id="trk-date"><TextInput id="trk-date" type="date" max={todayStr()} value={date} onChange={(e) => e.target.value && setDate(e.target.value)} data-testid="trk-date" /></Field>
            </div></Card>
            {d.error && !d.data ? <ErrorState onRetry={d.reload} /> : !d.data ? <Skeleton className="h-40" /> : d.data.data.branches.length === 0 ? <EmptyState title={t('trk.none')} /> : d.data.data.branches.map((b) => <BranchCard key={b.branch.id} x={b} />)}
            <p className="text-xs text-muted">{sc.company ? nm(sc.company, locale) : ''} — {t('trk.note')}</p>
        </div>
    );
}
