import { EmptyState, ErrorState, Skeleton } from '@/components/States';
import { Button, Card, Field, PageHeader, StatusBadge, TextInput } from '@/components/ui';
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
type Counts = { present: number; late: number; absent: number; leave: number; not_marked: number };
type Month = {
    month: string; working_days: number; manager: Counts; staff: Counts;
    late_list: { name: string; is_manager: boolean; date: string; check_in: string | null }[];
    reports: { received: number; expected: number }; cash: { closed_days: number; working_days: number };
    work: { given: number; done: number; open: number; late_open: number }; complaints: { received: number; solved: number };
};
type Data = { date: string; days: string[]; month: string | null; office_start: string; branches: (Branch & { month_summary?: Month })[] };

const COLORS: Record<string, string> = { present: '#1D9E75', late: '#D98E04', absent: '#D64545', leave: '#3B82F6', not_marked: '#9CA3AF' };

/** Plain SVG pie: every slice also has its number and percentage in the legend, so nothing depends on colour alone. */
function Pie({ title, counts, labels, test }: { title: string; counts: Record<string, number>; labels: Record<string, string>; test: string }) {
    const keys = Object.keys(counts);
    const total = keys.reduce((a, x) => a + counts[x], 0);
    const R = 50; const C = 2 * Math.PI * R;
    let off = 0;
    return (
        <div className="rounded-lg border border-border p-3" data-testid={test}>
            <div className="mb-2 text-sm font-semibold">{title}</div>
            {total === 0 ? <p className="text-xs text-muted">—</p> : (
                <div className="flex flex-wrap items-center gap-4">
                    <svg viewBox="0 0 120 120" width="120" height="120" role="img" aria-label={title}>
                        <g transform="rotate(-90 60 60)">{keys.filter((x) => counts[x] > 0).map((x) => {
                            const len = (counts[x] / total) * C; const el = <circle key={x} cx="60" cy="60" r={R} fill="none" stroke={COLORS[x]} strokeWidth="22" strokeDasharray={`${len} ${C - len}`} strokeDashoffset={-off} />; off += len; return el;
                        })}</g>
                    </svg>
                    <ul className="space-y-1 text-xs">{keys.map((x) => <li key={x} className="flex items-center gap-2"><span className="inline-block h-3 w-3 rounded-sm" style={{ background: COLORS[x] }} />{labels[x]}: <b className="tabular-nums" data-testid={`${test}-${x}`}>{counts[x]}</b><span className="text-muted">({Math.round((counts[x] / total) * 100)}%)</span></li>)}</ul>
                </div>
            )}
        </div>
    );
}

function MonthBlock({ m, start }: { m: Month; start: string }) {
    const { t } = useApp();
    const L: Record<string, string> = { present: t('trk.onTime'), late: t('trk.lateWord'), absent: t('trk.absent'), leave: t('trk.leave'), not_marked: t('trk.noRecord') };
    const pct = (a: number, b: number) => (b > 0 ? `${a} / ${b} (${Math.round((a / b) * 100)}%)` : '—');
    return (
        <div className="space-y-3" data-testid="trk-month">
            <p className="text-xs text-muted">{t('trk.monthNote', { days: String(m.working_days), start })}</p>
            <div className="grid gap-3 lg:grid-cols-2">
                <Pie title={t('trk.pieManager')} counts={{ present: m.manager.present, late: m.manager.late, not_marked: m.manager.not_marked + m.manager.absent, leave: m.manager.leave }} labels={L} test="pie-manager" />
                <Pie title={t('trk.pieStaff')} counts={m.staff} labels={L} test="pie-staff" />
            </div>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Tile label={t('trk.reports')}>{pct(m.reports.received, m.reports.expected)}</Tile>
                <Tile label={t('trk.cashDays')}>{pct(m.cash.closed_days, m.cash.working_days)}</Tile>
                <Tile label={t('trk.workDone')}>{pct(m.work.done, m.work.given)}{m.work.late_open > 0 && <span className="ml-2 text-danger">({m.work.late_open} {t('trk.overdue')})</span>}</Tile>
                <Tile label={t('trk.complaintsSolved')}>{pct(m.complaints.solved, m.complaints.received)}</Tile>
            </div>
            <div className="rounded-lg border border-border p-3">
                <div className="mb-2 text-sm font-semibold">{t('trk.lateList')}</div>
                {m.late_list.length === 0 ? <p className="text-xs text-muted">{t('trk.noLate')}</p> : (
                    <table className="w-full text-xs" data-testid="trk-late"><tbody>{m.late_list.map((x, i) => <tr key={i} className="border-t border-border first:border-0"><td className="px-2 py-1">{x.date}</td><td className="px-2 py-1">{x.name}{x.is_manager ? ` (${t('trk.managerWord')})` : ''}</td><td className="px-2 py-1 tabular-nums">{x.check_in}</td></tr>)}</tbody></table>
                )}
            </div>
        </div>
    );
}

const Yes = ({ ok, yes, no }: { ok: boolean; yes: string; no: string }) => <StatusBadge tone={ok ? 'success' : 'danger'}>{ok ? yes : no}</StatusBadge>;

function Tile({ label, children, test }: { label: string; children: React.ReactNode; test?: string }) {
    return <div className="rounded-lg border border-border p-3"><div className="text-xs text-muted">{label}</div><div className="mt-1 text-sm font-semibold" data-testid={test}>{children}</div></div>;
}

function BranchCard({ x, start }: { x: Branch & { month_summary?: Month }; start: string }) {
    const { t, locale } = useApp();
    const none = x.managers.length === 0;
    return (
        <Card title={nm(x.branch, locale)} className="space-y-3">
            {x.month_summary ? <MonthBlock m={x.month_summary} start={start} /> : <>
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
            </>}
        </Card>
    );
}

export function TrackingPage() {
    const { t, locale } = useApp();
    const sc = useEduScope();
    const [date, setDate] = useState(todayStr());
    const [mode, setMode] = useState<'day' | 'month'>('day');
    const [month, setMonth] = useState(todayStr().slice(0, 7));
    const d = useFetch<{ data: Data }>(sc.company ? `/education/tracking?company=${sc.company.id}&date=${date}${mode === 'month' ? `&month=${month}` : ''}` : null, [sc.company?.id, date, mode, month]);
    if (sc.error) return <ErrorState onRetry={sc.reload} title={t('edu.loadError')} />;
    if (sc.loading) return <Skeleton className="h-40" />;
    return (
        <div className="ceo-glass space-y-4" data-testid="trk-page">
            <PageHeader title={t('trk.title')} description={t('trk.sub')} />
            <Card><div className="flex flex-wrap items-end gap-4">
                {sc.company && <CompanyPicker companies={sc.companies} value={sc.company.id} onChange={(id) => sc.setCompany(id)} />}
                <div className="flex gap-2" role="tablist">
                    <Button variant={mode === 'day' ? 'primary' : 'secondary'} onClick={() => setMode('day')} data-testid="trk-mode-day">{t('trk.byDay')}</Button>
                    <Button variant={mode === 'month' ? 'primary' : 'secondary'} onClick={() => setMode('month')} data-testid="trk-mode-month">{t('trk.byMonth')}</Button>
                </div>
                {mode === 'day'
                    ? <Field label={t('off.date')} id="trk-date"><TextInput id="trk-date" type="date" max={todayStr()} value={date} onChange={(e) => e.target.value && setDate(e.target.value)} data-testid="trk-date" /></Field>
                    : <Field label={t('off.bg.month')} id="trk-month"><TextInput id="trk-month" type="month" max={todayStr().slice(0, 7)} value={month} onChange={(e) => e.target.value && setMonth(e.target.value)} data-testid="trk-month-input" /></Field>}
            </div></Card>
            {d.error && !d.data ? <ErrorState onRetry={d.reload} /> : !d.data ? <Skeleton className="h-40" /> : d.data.data.branches.length === 0 ? <EmptyState title={t('trk.none')} /> : d.data.data.branches.map((b) => <BranchCard key={b.branch.id} x={b} start={d.data?.data.office_start ?? ''} />)}
            <p className="text-xs text-muted">{sc.company ? nm(sc.company, locale) : ''} — {t('trk.note')}</p>
        </div>
    );
}
