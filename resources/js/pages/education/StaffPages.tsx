import { ConfirmDialog } from '@/components/ConfirmDialog';
import { PasswordRevealDialog } from '@/components/people';
import { EmptyState, ErrorState, Notice, Skeleton } from '@/components/States';
import { Button, Card, Field, LinkButton, PageHeader, SelectInput, StatusBadge, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import type { MessageKey } from '@/i18n';
import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { apiFail, CompanyPicker, nm, useEduScope } from './kit';

const k = (s: string) => s as MessageKey;
const fmt = (v: string | number | null | undefined) => (v === null || v === undefined || v === '' ? '—' : Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
export const todayStr = () => new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Dhaka' });
const BRANCH_KEY = 'lsit.edu.branch';

/** Company + branch the manager is working on. The server still checks both on every request. */
function useBranchScope() {
    const sc = useEduScope();
    const branches = sc.company?.branches ?? [];
    const [b, setB] = useState(() => { try { return sessionStorage.getItem(BRANCH_KEY) ?? ''; } catch { return ''; } });
    const branch = branches.find((x) => x.id === b) ?? branches[0] ?? null;
    useEffect(() => { if (branch) { try { sessionStorage.setItem(BRANCH_KEY, branch.id); } catch { /* not remembered */ } } }, [branch]);
    return { sc, company: sc.company, branch, branches, setBranch: setB };
}

function ScopeBar({ s }: { s: ReturnType<typeof useBranchScope> }) {
    const { t, locale } = useApp();
    if (s.sc.companies.length < 2 && s.branches.length < 2) return null;
    return (
        <div className="ov-bar"><div className="ov-bar-row">
            <CompanyPicker companies={s.sc.companies} value={s.company?.id ?? ''} onChange={(c) => { s.sc.setCompany(c); s.setBranch(''); }} />
            {s.branches.length > 1 && (
                <label className="ov-field ov-inline">{t('stf.branch')}
                    <SelectInput value={s.branch?.id ?? ''} onChange={(e) => s.setBranch(e.target.value)} data-testid="stf-branch">{s.branches.map((x) => <option key={x.id} value={x.id}>{nm(x, locale)}</option>)}</SelectInput>
                </label>
            )}
        </div></div>
    );
}

/** Shared page frame: loading / no workspace / no branch / content. */
export function Frame({ title, sub, actions, test, children }: { title: string; sub: string; actions?: React.ReactNode; test: string; children: (c: { co: string; br: string }) => React.ReactNode }) {
    const { t } = useApp();
    const s = useBranchScope();
    if (s.sc.error) return <ErrorState onRetry={s.sc.reload} title={t('edu.loadError')} />;
    if (s.sc.loading) return <Skeleton className="h-40" />;
    if (!s.company) return <Card><p className="text-sm text-muted">{t('edu.noWorkspace')}</p></Card>;
    return (
        <div className="ceo-glass space-y-4" data-testid={test}>
            <PageHeader title={title} description={sub} actions={actions} />
            <ScopeBar s={s} />
            {s.branch ? children({ co: s.company.id, br: s.branch.id }) : <Card><p className="text-sm text-muted">{t('stf.noBranch')}</p></Card>}
        </div>
    );
}

type StaffRow = { id: string; name: string; name_bn: string | null; username: string; phone: string | null; title: string | null; status: string; monthly_salary: string | null };

// ============================================================ my staff (list)

export function StaffListPage() {
    const { t } = useApp();
    return (
        <Frame test="stf-page" title={t('stf.title')} sub={t('stf.sub')} actions={<LinkButton to="/education/staff/new" data-testid="stf-add">+ {t('stf.add')}</LinkButton>}>
            {({ co, br }) => <StaffTable co={co} br={br} />}
        </Frame>
    );
}

function StaffTable({ co, br }: { co: string; br: string }) {
    const { t, toast } = useApp();
    const q = `?company=${co}&branch=${br}`;
    const list = useFetch<{ data: StaffRow[] }>(`/education/staff${q}`, [co, br]);
    const [edit, setEdit] = useState<{ id: string; title: string; salary: string; username: string } | null>(null);
    const [stop, setStop] = useState<StaffRow | null>(null);
    const [reset, setReset] = useState<StaffRow | null>(null);
    const [secret, setSecret] = useState<{ password: string; username: string } | null>(null);
    const [busy, setBusy] = useState(false);
    const run = async (fn: () => Promise<unknown>) => { setBusy(true); try { await fn(); list.reload(); } catch (e) { toast('error', apiFail(e, t('stf.err'))); } finally { setBusy(false); } };
    if (list.error && !list.data) return <ErrorState onRetry={list.reload} />;
    if (!list.data) return <Skeleton className="h-32" />;
    const rows = list.data.data;
    if (rows.length === 0) return <EmptyState title={t('stf.empty')} />;
    return (
        <Card flush>
            <div className="overflow-x-auto"><table className="w-full text-sm" data-testid="stf-table">
                <thead><tr className="text-left text-muted"><th className="px-3 py-2">{t('stf.name')}</th><th className="px-3 py-2">{t('stf.role')}</th><th className="px-3 py-2">{t('stf.phone')}</th><th className="px-3 py-2 text-right">{t('stf.salary')}</th><th className="px-3 py-2">{t('stf.status')}</th><th /></tr></thead>
                <tbody>{rows.map((r) => (
                    <tr key={r.id} className="border-t border-border" data-testid={`stf-row-${r.username}`}>
                        <td className="px-3 py-2"><div className="font-medium">{r.name_bn || r.name}</div>{edit?.id === r.id ? <TextInput aria-label={t('stf.usernameLabel')} autoCapitalize="none" className="!h-8" value={edit.username} onChange={(e) => setEdit({ ...edit, username: e.target.value })} data-testid="stf-edit-user" /> : <div className="text-xs text-muted">{t('stf.usernameLabel')}: {r.username}</div>}</td>
                        <td className="px-3 py-2">{edit?.id === r.id ? <TextInput aria-label={t('stf.role')} value={edit.title} onChange={(e) => setEdit({ ...edit, title: e.target.value })} /> : (r.title ?? '—')}</td>
                        <td className="px-3 py-2">{r.phone ?? '—'}</td>
                        <td className="px-3 py-2 text-right tabular-nums">{edit?.id === r.id && r.monthly_salary !== null ? <TextInput aria-label={t('stf.salary')} inputMode="decimal" className="text-right" value={edit.salary} onChange={(e) => setEdit({ ...edit, salary: e.target.value })} /> : fmt(r.monthly_salary)}</td>
                        <td className="px-3 py-2"><StatusBadge tone={r.status === 'active' ? 'success' : 'neutral'}>{t(r.status === 'active' ? 'stf.active' : 'stf.stopped')}</StatusBadge></td>
                        <td className="whitespace-nowrap px-3 py-2 text-right">
                            {edit?.id === r.id ? (
                                <>
                                    <Button loading={busy} onClick={() => run(async () => { await api('PUT', `/education/staff/${r.id}`, { title: edit.title, username: edit.username, ...(r.monthly_salary !== null ? { monthly_salary: edit.salary } : {}) }); setEdit(null); })}>{t('stf.save')}</Button>{' '}
                                    <Button variant="secondary" onClick={() => setEdit(null)}>{t('stf.cancel')}</Button>
                                </>
                            ) : (
                                <>
                                    <Button variant="secondary" onClick={() => setEdit({ id: r.id, title: r.title ?? '', salary: r.monthly_salary ?? '', username: r.username })}>{t('stf.edit')}</Button>{' '}
                                    <Button variant="secondary" onClick={() => setReset(r)} data-testid={`stf-reset-${r.username}`}>{t('stf.reset')}</Button>{' '}
                                    {r.status === 'active'
                                        ? <Button variant="secondary" onClick={() => setStop(r)} data-testid={`stf-stop-${r.username}`}>{t('stf.stop')}</Button>
                                        : <Button variant="secondary" onClick={() => run(() => api('POST', `/education/staff/${r.id}/restart`))}>{t('stf.restart')}</Button>}
                                </>
                            )}
                        </td>
                    </tr>
                ))}</tbody>
            </table></div>
            <ConfirmDialog open={!!stop} title={t('stf.stop')} body={t('stf.stopHint')} confirmLabel={t('stf.stop')} danger busy={busy} onCancel={() => setStop(null)}
                onConfirm={() => run(async () => { await api('POST', `/education/staff/${stop!.id}/stop`); setStop(null); })} />
            <ConfirmDialog open={!!reset} title={t('stf.reset')} body={t('stf.resetHint')} confirmLabel={t('stf.reset')} busy={busy} onCancel={() => setReset(null)}
                onConfirm={() => run(async () => { const res = await api<{ initial_password: string; username: string }>('POST', `/education/staff/${reset!.id}/reset-password`); setReset(null); setSecret({ password: res.initial_password, username: res.username }); })} />
            <PasswordRevealDialog password={secret?.password ?? null} username={secret?.username} onClose={() => setSecret(null)} />
        </Card>
    );
}

// ============================================================ add staff

export function StaffFormPage() {
    const { t, toast } = useApp();
    const navigate = useNavigate();
    return (
        <Frame test="stf-new" title={t('stf.add')} sub={t('stf.sub')}>
            {({ co, br }) => <HireForm co={co} br={br} done={() => navigate('/education/staff')} toast={toast} />}
        </Frame>
    );
}

function HireForm({ co, br, done, toast }: { co: string; br: string; done: () => void; toast: (kind: 'success' | 'error' | 'info', text: string) => void }) {
    const { t } = useApp();
    const [f, setF] = useState({ name: '', name_bn: '', title: '', phone: '', email: '', username: '', monthly_salary: '' });
    const [err, setErr] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [secret, setSecret] = useState<{ password: string; username: string } | null>(null);
    const set = (key: keyof typeof f, v: string) => { setF((s) => ({ ...s, [key]: v })); setErr((x) => ({ ...x, [key]: '' })); };
    const submit = async () => {
        const next: Record<string, string> = {};
        if (!f.name.trim()) next.name = t('err.fieldRequired');
        setErr(next);
        if (Object.keys(next).length) return;
        setBusy(true);
        const opt = (v: string) => (v.trim() === '' ? null : v.trim());
        try {
            const res = await api<{ initial_password: string; username: string }>('POST', '/education/staff', { company: co, branch: br, name: f.name.trim(), name_bn: opt(f.name_bn), title: opt(f.title), phone: opt(f.phone), email: opt(f.email), username: opt(f.username), monthly_salary: opt(f.monthly_salary) });
            toast('success', t('stf.hired'));
            setSecret({ password: res.initial_password, username: res.username });
        } catch (e) { toast('error', apiFail(e, t('stf.err'))); } finally { setBusy(false); }
    };
    return (
        <Card>
            <div className="grid max-w-3xl gap-4 sm:grid-cols-2">
                <Field label={t('stf.name')} id="stf-name" error={err.name}><TextInput id="stf-name" value={f.name} onChange={(e) => set('name', e.target.value)} invalid={!!err.name} data-testid="stf-f-name" /></Field>
                <Field label={t('stf.nameBn')} id="stf-name-bn"><TextInput id="stf-name-bn" value={f.name_bn} onChange={(e) => set('name_bn', e.target.value)} /></Field>
                <Field label={t('stf.role')} id="stf-title" hint={t('stf.roleHint')}><TextInput id="stf-title" value={f.title} onChange={(e) => set('title', e.target.value)} /></Field>
                <Field label={t('stf.salary')} id="stf-salary" hint={t('stf.salaryHint')}><TextInput id="stf-salary" inputMode="decimal" value={f.monthly_salary} onChange={(e) => set('monthly_salary', e.target.value)} data-testid="stf-f-salary" /></Field>
                <Field label={t('stf.phone')} id="stf-phone" error={err.phone}><TextInput id="stf-phone" inputMode="tel" value={f.phone} onChange={(e) => set('phone', e.target.value)} invalid={!!err.phone} data-testid="stf-f-phone" /></Field>
                <Field label={t('stf.email')} id="stf-email"><TextInput id="stf-email" type="email" value={f.email} onChange={(e) => set('email', e.target.value)} /></Field>
                <Field label={t('stf.username')} id="stf-user" hint={t('stf.usernameHint')}><TextInput id="stf-user" autoCapitalize="none" value={f.username} onChange={(e) => set('username', e.target.value)} data-testid="stf-f-user" /></Field>
            </div>
            <div className="mt-5"><Button loading={busy} onClick={submit} data-testid="stf-hire">{t('stf.hire')}</Button></div>
            <PasswordRevealDialog password={secret?.password ?? null} username={secret?.username} onClose={() => { setSecret(null); done(); }} />
        </Card>
    );
}

// ============================================================ staff attendance (manager)

type Mark = { date: string; status: string; source: string; note: string | null; check_in: string | null; check_out: string | null } | null;
type DayData = { data: { date: string; staff: { id: string; name: string; name_bn: string | null; title: string | null; staff_status: string; mark: Mark }[]; summary: Record<string, number> } };
type MonthData = { data: { days_in_month: number; staff: { id: string; name: string; name_bn: string | null; present: number; late: number; absent: number; leave: number; days: Record<string, string> }[] } };
const STATUSES = ['present', 'late', 'absent', 'leave'] as const;
const dot: Record<string, string> = { present: 'bg-green-500', late: 'bg-amber-500', absent: 'bg-red-500', leave: 'bg-sky-500' };

export function StaffAttendancePage() {
    const { t } = useApp();
    return <Frame test="stfa-page" title={t('stf.att.title')} sub={t('stf.att.sub')}>{({ co, br }) => <AttendanceBody co={co} br={br} />}</Frame>;
}

function AttendanceBody({ co, br }: { co: string; br: string }) {
    const { t, locale, toast } = useApp();
    const [date, setDate] = useState(todayStr());
    const [notes, setNotes] = useState<Record<string, string>>({});
    const [warn, setWarn] = useState('');
    const q = `?company=${co}&branch=${br}`;
    const day = useFetch<DayData>(`/education/staff-attendance/day${q}&date=${date}`, [co, br, date]);
    const month = useFetch<MonthData>(`/education/staff-attendance/month${q}&year=${date.slice(0, 4)}&month=${Number(date.slice(5, 7))}`, [co, br, date.slice(0, 7)]);
    const mark = async (id: string, status: string) => {
        setWarn('');
        try { await api('POST', '/education/staff-attendance/mark', { staff: id, date, status, note: notes[id] || null }); day.reload(); month.reload(); }
        catch (e) { const code = (e as { code?: string }).code; if (code === 'note_required') setWarn(t('stf.noteNeeded')); else toast('error', apiFail(e, t('stf.err'))); }
    };
    const d = day.data?.data;
    return (
        <>
            <Card>
                <div className="flex flex-wrap items-end gap-4">
                    <Field label={t('stf.date')} id="stfa-date"><TextInput id="stfa-date" type="date" max={todayStr()} value={date} onChange={(e) => e.target.value && setDate(e.target.value)} data-testid="stfa-date" /></Field>
                    {d && <div className="flex flex-wrap gap-3 pb-1 text-sm" data-testid="stfa-summary">
                        <span>{t('stf.present')}: <b>{d.summary.present}</b></span><span>{t('stf.late')}: <b>{d.summary.late}</b></span><span>{t('stf.absent')}: <b>{d.summary.absent}</b></span><span>{t('stf.leave')}: <b>{d.summary.leave}</b></span><span>{t('stf.notMarked')}: <b>{d.summary.not_marked}</b></span>
                    </div>}
                </div>
                {warn && <div className="mt-3"><Notice tone="warning">{warn}</Notice></div>}
            </Card>
            {day.error && !d ? <ErrorState onRetry={day.reload} /> : !d ? <Skeleton className="h-32" /> : d.staff.length === 0 ? <EmptyState title={t('stf.empty')} /> : (
                <Card flush><div className="overflow-x-auto"><table className="w-full text-sm" data-testid="stfa-table">
                    <thead><tr className="text-left text-muted"><th className="px-3 py-2">{t('stf.name')}</th><th className="px-3 py-2">{t('stf.in')} / {t('stf.out')}</th><th className="px-3 py-2">{t('stf.status')}</th><th className="px-3 py-2">{t('stf.note')}</th></tr></thead>
                    <tbody>{d.staff.map((r) => (
                        <tr key={r.id} className="border-t border-border" data-testid={`stfa-row-${r.id}`}>
                            <td className="px-3 py-2"><div className="font-medium">{locale === 'bn' && r.name_bn ? r.name_bn : r.name}</div><div className="text-xs text-muted">{r.title ?? ''}</div></td>
                            <td className="whitespace-nowrap px-3 py-2 tabular-nums">{r.mark?.check_in ?? '—'} / {r.mark?.check_out ?? '—'}{r.mark && <div className="text-xs text-muted">{t(r.mark.source === 'self' ? 'stf.self' : 'stf.byManager')}</div>}</td>
                            <td className="px-3 py-2"><div className="flex flex-wrap gap-1">{STATUSES.map((s) => (
                                <Button key={s} variant={r.mark?.status === s ? 'primary' : 'secondary'} className="!h-8 !px-2.5" onClick={() => mark(r.id, s)} data-testid={`stfa-${r.id}-${s}`}>{t(k(`stf.${s}`))}</Button>
                            ))}</div></td>
                            <td className="px-3 py-2"><TextInput aria-label={t('stf.note')} className="!h-8 min-w-40" value={notes[r.id] ?? r.mark?.note ?? ''} onChange={(e) => setNotes((n) => ({ ...n, [r.id]: e.target.value }))} /></td>
                        </tr>
                    ))}</tbody>
                </table></div></Card>
            )}
            {month.data && month.data.data.staff.length > 0 && (
                <Card title={t('stf.month')} subtitle={t('stf.monthHint')}>
                    <div className="overflow-x-auto"><table className="text-xs" data-testid="stfa-month"><thead><tr className="text-left text-muted"><th className="pr-3">{t('stf.name')}</th>{Array.from({ length: month.data.data.days_in_month }, (_, i) => <th key={i} className="px-0.5 text-center font-normal">{i + 1}</th>)}<th className="pl-3">P</th><th className="px-1">L</th><th className="px-1">A</th><th className="px-1">V</th></tr></thead>
                        <tbody>{month.data.data.staff.map((s) => (
                            <tr key={s.id} className="border-t border-border"><td className="whitespace-nowrap py-1 pr-3">{locale === 'bn' && s.name_bn ? s.name_bn : s.name}</td>
                                {Array.from({ length: month.data!.data.days_in_month }, (_, i) => <td key={i} className="px-0.5 text-center">{s.days[i + 1] ? <span className={`inline-block h-2.5 w-2.5 rounded-full ${dot[s.days[i + 1]]}`} title={t(k(`stf.${s.days[i + 1]}`))} /> : ''}</td>)}
                                <td className="pl-3 tabular-nums">{s.present}</td><td className="px-1 tabular-nums">{s.late}</td><td className="px-1 tabular-nums">{s.absent}</td><td className="px-1 tabular-nums">{s.leave}</td></tr>
                        ))}</tbody></table></div>
                </Card>
            )}
        </>
    );
}

// ============================================================ my attendance (staff)

type MineData = { data: { is_staff: boolean; office_start?: string; date: string; today: Mark; recent: NonNullable<Mark>[] } };

export function MyAttendancePage() {
    const { t, toast } = useApp();
    const mine = useFetch<MineData>('/education/my-attendance');
    const [busy, setBusy] = useState(false);
    const press = async (what: 'check-in' | 'check-out') => {
        setBusy(true);
        try { await api('POST', `/education/my-attendance/${what}`); mine.reload(); } catch (e) { toast('error', apiFail(e, t('stf.err'))); } finally { setBusy(false); }
    };
    if (mine.error && !mine.data) return <ErrorState onRetry={mine.reload} />;
    if (!mine.data) return <Skeleton className="h-40" />;
    const d = mine.data.data;
    return (
        <div className="ceo-glass space-y-4" data-testid="mya-page">
            <PageHeader title={t('stf.my.title')} description={t('stf.my.sub')} />
            {d.office_start && <p className="text-sm text-muted" data-testid="mya-start">{t('stf.my.officeStart', { time: d.office_start })}</p>}
            {!d.is_staff ? <Card><p className="text-sm text-muted">{t('stf.my.not')}</p></Card> : (
                <>
                    <Card>
                        <div className="flex flex-wrap items-center gap-4">
                            <Button className="!h-12 !px-6 text-base" disabled={!!d.today?.check_in} loading={busy} onClick={() => press('check-in')} data-testid="mya-in">{t('stf.my.arrive')}</Button>
                            <Button variant="secondary" className="!h-12 !px-6 text-base" disabled={!d.today?.check_in || !!d.today?.check_out} loading={busy} onClick={() => press('check-out')} data-testid="mya-out">{t('stf.my.leave')}</Button>
                            <div className="text-sm" data-testid="mya-status">
                                {d.today?.check_in && <div>{t('stf.my.done', { time: d.today.check_in })}</div>}
                                {d.today?.check_out && <div>{t('stf.my.left', { time: d.today.check_out })}</div>}
                            </div>
                        </div>
                    </Card>
                    <Card title={t('stf.my.recent')} flush>
                        <table className="w-full text-sm"><tbody>{d.recent.map((r) => (
                            <tr key={r.date} className="border-t border-border first:border-0"><td className="px-3 py-2">{r.date}</td><td className="px-3 py-2"><span className={`mr-2 inline-block h-2.5 w-2.5 rounded-full ${dot[r.status]}`} />{t(k(`stf.${r.status}`))}</td><td className="px-3 py-2 tabular-nums">{r.check_in ?? '—'} / {r.check_out ?? '—'}</td></tr>
                        ))}</tbody></table>
                    </Card>
                </>
            )}
        </div>
    );
}

// ============================================================ salary

type SalaryData = { data: { staff: { id: string; name: string; name_bn: string | null; title: string | null; staff_status: string; monthly_salary: string | null; present: number; late: number; absent: number; leave: number;
    payment: { amount: string; paid_on: string; state: string | null; txn_no: string | null } | null; can_pay: boolean }[]; accounts: { id: string; name: string; name_bn: string | null; type: string }[]; totals: { monthly: string; paid: string } } };

export function StaffSalaryPage() {
    const { t } = useApp();
    return <Frame test="sal-page" title={t('stf.sal.title')} sub={t('stf.sal.sub')}>{({ co, br }) => <SalaryBody co={co} br={br} />}</Frame>;
}

function SalaryBody({ co, br }: { co: string; br: string }) {
    const { t, locale, toast } = useApp();
    const now = new Date();
    const [year, setYear] = useState(now.getFullYear()); const [month, setMonth] = useState(now.getMonth() + 1);
    const data = useFetch<SalaryData>(`/education/salary?company=${co}&branch=${br}&year=${year}&month=${month}`, [co, br, year, month]);
    const [open, setOpen] = useState<string | null>(null);
    const [form, setForm] = useState({ account: '', method: 'cash', amount: '' });
    const [busy, setBusy] = useState(false); const [msg, setMsg] = useState('');
    const d = data.data?.data;
    const begin = (id: string, salary: string | null) => { setOpen(id); setMsg(''); setForm({ account: d?.accounts[0]?.id ?? '', method: 'cash', amount: salary ?? '' }); };
    const pay = async (id: string) => {
        if (!form.account) { setMsg(t('stf.sal.noAccount')); return; }
        setBusy(true); setMsg('');
        try { await api('POST', '/education/salary/pay', { staff: id, year, month, account: form.account, method: form.method, amount: form.amount || null }); toast('success', t('stf.sal.recorded')); setOpen(null); data.reload(); }
        catch (e) { setMsg(apiFail(e, t('stf.err'))); } finally { setBusy(false); }
    };
    const months = Array.from({ length: 12 }, (_, i) => i + 1);
    const stateLabel = (s: string | null) => (s === 'paid' ? t('stf.sal.paid') : s === 'waiting_approval' ? t('stf.sal.waiting') : s === 'rejected' || s === 'cancelled' ? t('stf.sal.rejected') : t('stf.sal.notPaid'));
    return (
        <>
            <Card>
                <div className="flex flex-wrap items-end gap-4">
                    <Field label={t('stf.sal.month')} id="sal-month"><SelectInput id="sal-month" value={month} onChange={(e) => setMonth(Number(e.target.value))} data-testid="sal-month">{months.map((m) => <option key={m} value={m}>{new Intl.DateTimeFormat(locale === 'bn' ? 'bn-BD' : 'en-GB', { month: 'long' }).format(new Date(2000, m - 1, 1))}</option>)}</SelectInput></Field>
                    <Field label={t('stf.sal.year')} id="sal-year"><SelectInput id="sal-year" value={year} onChange={(e) => setYear(Number(e.target.value))}>{[now.getFullYear() - 1, now.getFullYear(), now.getFullYear() + 1].map((y) => <option key={y} value={y}>{y}</option>)}</SelectInput></Field>
                </div>
                <p className="mt-3 text-xs text-muted">{t('stf.sal.approvalNote')}</p>
            </Card>
            {data.error && !d ? <ErrorState onRetry={data.reload} /> : !d ? <Skeleton className="h-32" /> : d.staff.length === 0 ? <EmptyState title={t('stf.empty')} /> : (
                <Card flush><div className="overflow-x-auto"><table className="w-full text-sm" data-testid="sal-table">
                    <thead><tr className="text-left text-muted"><th className="px-3 py-2">{t('stf.name')}</th><th className="px-3 py-2 text-right">{t('stf.sal.monthly')}</th><th className="px-3 py-2">{t('stf.sal.days')}</th><th className="px-3 py-2">{t('stf.status')}</th><th /></tr></thead>
                    <tbody>{d.staff.map((r) => (
                        <FragmentRow key={r.id}>
                            <tr className="border-t border-border" data-testid={`sal-row-${r.id}`}>
                                <td className="px-3 py-2"><div className="font-medium">{locale === 'bn' && r.name_bn ? r.name_bn : r.name}</div><div className="text-xs text-muted">{r.title ?? ''}</div></td>
                                <td className="px-3 py-2 text-right tabular-nums">{r.monthly_salary === null ? <span className="text-xs text-warning">{t('stf.sal.noSalary')}</span> : fmt(r.monthly_salary)}</td>
                                <td className="px-3 py-2 tabular-nums text-muted">{r.present} / {r.late} / {r.absent} / {r.leave}</td>
                                <td className="px-3 py-2">{r.payment ? <StatusBadge tone={r.payment.state === 'paid' ? 'success' : r.payment.state === 'waiting_approval' ? 'warning' : 'danger'}>{stateLabel(r.payment.state)}{r.payment.state === 'paid' ? ` · ${fmt(r.payment.amount)}` : ''}</StatusBadge> : <StatusBadge tone="neutral">{stateLabel(null)}</StatusBadge>}</td>
                                <td className="px-3 py-2 text-right">{r.can_pay && <Button onClick={() => begin(r.id, r.monthly_salary)} data-testid={`sal-pay-${r.id}`}>{t('stf.sal.pay')}</Button>}</td>
                            </tr>
                            {open === r.id && (
                                <tr className="border-t border-border bg-slate-50/60" data-testid="sal-form"><td colSpan={5} className="px-3 py-3">
                                    <div className="flex flex-wrap items-end gap-3">
                                        <Field label={t('stf.sal.amount')} id="sal-amt" hint={t('stf.sal.amountHint')}><TextInput id="sal-amt" inputMode="decimal" className="text-right" value={form.amount} onChange={(e) => setForm({ ...form, amount: e.target.value })} data-testid="sal-amount" /></Field>
                                        <Field label={t('stf.sal.account')} id="sal-acc"><SelectInput id="sal-acc" value={form.account} onChange={(e) => setForm({ ...form, account: e.target.value })} data-testid="sal-account">{d.accounts.map((a) => <option key={a.id} value={a.id}>{nm(a, locale)}</option>)}</SelectInput></Field>
                                        <Field label={t('stf.sal.method')} id="sal-met"><SelectInput id="sal-met" value={form.method} onChange={(e) => setForm({ ...form, method: e.target.value })}>{['cash', 'bank', 'bkash', 'nagad', 'rocket', 'other'].map((m) => <option key={m} value={m}>{m}</option>)}</SelectInput></Field>
                                        <Button loading={busy} onClick={() => pay(r.id)} data-testid="sal-confirm">{t('stf.sal.confirm')}</Button>
                                        <Button variant="secondary" onClick={() => setOpen(null)}>{t('stf.cancel')}</Button>
                                    </div>
                                    {msg && <p className="mt-2 text-sm text-danger" role="alert">{msg}</p>}
                                </td></tr>
                            )}
                        </FragmentRow>
                    ))}</tbody>
                    <tfoot><tr className="border-t-2 border-border font-semibold"><td className="px-3 py-2">{t('stf.sal.totalMonthly')}</td><td className="px-3 py-2 text-right tabular-nums" data-testid="sal-total">{fmt(d.totals.monthly)}</td><td /><td className="px-3 py-2 tabular-nums">{t('stf.sal.totalPaid')}: <span data-testid="sal-paid">{fmt(d.totals.paid)}</span></td><td /></tr></tfoot>
                </table></div></Card>
            )}
        </>
    );
}
const FragmentRow = ({ children }: { children: React.ReactNode }) => <>{children}</>;

// ============================================================ daily cash

type Handout = { id: string; given_on: string; given_to: string; amount: string; purpose: string | null; returned: string; remaining: string; status: string };
type CashData = { data: { date: string; accounts: number; shared_accounts: boolean; opening: string; cash_in: string; cash_out: string; expected: string; with_people: string;
    closing: { counted: string; expected: string; difference: string; note: string | null; closed_at: string } | null; recent: { date: string; expected: string; counted: string; difference: string }[]; handouts: Handout[] } };

export function CashPage() {
    const { t } = useApp();
    return <Frame test="cash-page" title={t('stf.cash.title')} sub={t('stf.cash.sub')}>{({ co, br }) => <CashBody co={co} br={br} />}</Frame>;
}

function CashBody({ co, br }: { co: string; br: string }) {
    const { t, toast } = useApp();
    const [date, setDate] = useState(todayStr());
    const q = `?company=${co}&branch=${br}&date=${date}`;
    const data = useFetch<CashData>(`/education/cash${q}`, [co, br, date]);
    const [counted, setCounted] = useState(''); const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false); const [msg, setMsg] = useState('');
    const d = data.data?.data;
    useEffect(() => { if (d) { setCounted(d.closing?.counted ?? ''); setNote(d.closing?.note ?? ''); setMsg(''); } }, [d?.date, d?.closing?.counted, d?.expected]); // eslint-disable-line react-hooks/exhaustive-deps
    // Difference is shown live in whole paisa so it can never drift from the server's integer maths.
    const minor = (v: string) => Math.round(Number(String(v).replace(/,/g, '')) * 100);
    const diff = d && counted.trim() !== '' && Number.isFinite(minor(counted)) ? minor(counted) - minor(d.expected) : null;
    const close = async () => {
        setBusy(true); setMsg('');
        try { await api('POST', '/education/cash/close', { company: co, branch: br, date, counted, note: note || null }); toast('success', t('stf.cash.closed')); data.reload(); }
        catch (e) { setMsg(apiFail(e, t('stf.err'))); } finally { setBusy(false); }
    };
    return (
        <>
            <Card><Field label={t('stf.date')} id="cash-date"><TextInput id="cash-date" type="date" max={todayStr()} value={date} onChange={(e) => e.target.value && setDate(e.target.value)} data-testid="cash-date" /></Field></Card>
            {data.error && !d ? <ErrorState onRetry={data.reload} /> : !d ? <Skeleton className="h-40" /> : (
                <>
                    {d.accounts === 0 && <Notice tone="warning">{t('stf.cash.noAccount')}</Notice>}
                    {d.shared_accounts && <p className="text-xs text-muted">{t('stf.cash.shared')}</p>}
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-testid="cash-figures">
                        {([['stf.cash.opening', d.opening, 'cash-opening'], ['stf.cash.in', d.cash_in, 'cash-in'], ['stf.cash.out', d.cash_out, 'cash-out'], ['stf.cash.expected', d.expected, 'cash-expected']] as const).map(([key, val, tid]) => (
                            <Card key={key}><div className="text-xs text-muted">{t(k(key))}</div><div className="mt-1 text-xl font-semibold tabular-nums" data-testid={tid}>{fmt(val)}</div></Card>
                        ))}
                    </div>
                    <Card>
                        <div className="flex flex-wrap items-end gap-4">
                            <Field label={t('stf.cash.counted')} id="cash-counted"><TextInput id="cash-counted" inputMode="decimal" className="text-right" value={counted} onChange={(e) => setCounted(e.target.value)} data-testid="cash-counted" /></Field>
                            <div className="pb-2 text-sm" data-testid="cash-diff">{diff !== null && <span className={diff === 0 ? 'text-success' : 'text-danger'}>{t('stf.cash.diff')}: {(diff / 100).toLocaleString('en-US', { minimumFractionDigits: 2 })} · {diff === 0 ? t('stf.cash.match') : diff > 0 ? t('stf.cash.more') : t('stf.cash.less')}</span>}</div>
                        </div>
                        {diff !== null && diff !== 0 && <div className="mt-3 max-w-xl"><Field label={t('stf.cash.reason')} id="cash-note"><TextInput id="cash-note" value={note} onChange={(e) => setNote(e.target.value)} data-testid="cash-note" /></Field></div>}
                        {msg && <p className="mt-2 text-sm text-danger" role="alert">{msg}</p>}
                        <div className="mt-4 flex items-center gap-3"><Button loading={busy} disabled={d.accounts === 0 || counted.trim() === ''} onClick={close} data-testid="cash-close">{t('stf.cash.close')}</Button>{d.closing && <span className="text-xs text-muted">{t('stf.cash.closedAt', { time: d.closing.closed_at })}</span>}</div>
                    </Card>
                    {d.recent.length > 0 && <Card title={t('stf.cash.recent')} flush><table className="w-full text-sm"><tbody>{d.recent.map((r) => <tr key={r.date} className="border-t border-border first:border-0"><td className="px-3 py-2">{r.date}</td><td className="px-3 py-2 text-right tabular-nums">{fmt(r.expected)}</td><td className="px-3 py-2 text-right tabular-nums">{fmt(r.counted)}</td><td className={`px-3 py-2 text-right tabular-nums ${Number(r.difference) === 0 ? '' : 'text-danger'}`}>{fmt(r.difference)}</td></tr>)}</tbody></table></Card>}
                    <Handouts co={co} br={br} date={date} list={d.handouts} total={d.with_people} reload={data.reload} />
                </>
            )}
        </>
    );
}

function Handouts({ co, br, date, list, total, reload }: { co: string; br: string; date: string; list: Handout[]; total: string; reload: () => void }) {
    const { t, toast } = useApp();
    const [f, setF] = useState({ given_to: '', amount: '', purpose: '' });
    const [ret, setRet] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const give = async () => {
        setBusy(true);
        try { await api('POST', '/education/cash/handouts', { company: co, branch: br, given_on: date, given_to: f.given_to, amount: f.amount, purpose: f.purpose || null }); setF({ given_to: '', amount: '', purpose: '' }); reload(); }
        catch (e) { toast('error', apiFail(e, t('stf.err'))); } finally { setBusy(false); }
    };
    const settle = async (id: string, all: boolean) => {
        try { await api('POST', `/education/cash/handouts/${id}/settle`, { returned: all ? null : ret[id] || null, close: all }); setRet((r) => ({ ...r, [id]: '' })); reload(); }
        catch (e) { toast('error', apiFail(e, t('stf.err'))); }
    };
    return (
        <Card title={t('stf.cash.people')} subtitle={t('stf.cash.peopleHint')}>
            <div className="mb-3 text-sm">{t('stf.cash.withPeople')}: <b className="tabular-nums" data-testid="cash-with-people">{fmt(total)}</b></div>
            <div className="flex flex-wrap items-end gap-3">
                <Field label={t('stf.cash.to')} id="ho-to"><TextInput id="ho-to" value={f.given_to} onChange={(e) => setF({ ...f, given_to: e.target.value })} data-testid="ho-to" /></Field>
                <Field label={t('stf.cash.amount')} id="ho-amt"><TextInput id="ho-amt" inputMode="decimal" className="text-right" value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} data-testid="ho-amount" /></Field>
                <Field label={t('stf.cash.purpose')} id="ho-why"><TextInput id="ho-why" value={f.purpose} onChange={(e) => setF({ ...f, purpose: e.target.value })} /></Field>
                <Button loading={busy} disabled={!f.given_to.trim() || !f.amount.trim()} onClick={give} data-testid="ho-add">{t('stf.cash.give')}</Button>
            </div>
            {list.length === 0 ? <p className="mt-4 text-sm text-muted">{t('stf.cash.none')}</p> : (
                <div className="mt-4 overflow-x-auto"><table className="w-full text-sm" data-testid="ho-table"><tbody>{list.map((h) => (
                    <tr key={h.id} className="border-t border-border">
                        <td className="px-2 py-2 whitespace-nowrap">{h.given_on}</td><td className="px-2 py-2"><div className="font-medium">{h.given_to}</div><div className="text-xs text-muted">{h.purpose ?? ''}</div></td>
                        <td className="px-2 py-2 text-right tabular-nums">{fmt(h.amount)}</td><td className="px-2 py-2 text-right tabular-nums text-muted">{t('stf.cash.returned')}: {fmt(h.returned)}</td>
                        <td className="px-2 py-2 text-right tabular-nums">{t('stf.cash.remaining')}: {fmt(h.remaining)}</td>
                        <td className="whitespace-nowrap px-2 py-2 text-right">{h.status === 'open' ? <>
                            <TextInput aria-label={t('stf.cash.returned')} inputMode="decimal" className="!h-8 !w-24 text-right" value={ret[h.id] ?? ''} onChange={(e) => setRet((r) => ({ ...r, [h.id]: e.target.value }))} />{' '}
                            <Button variant="secondary" className="!h-8" disabled={!(ret[h.id] ?? '').trim()} onClick={() => settle(h.id, false)}>{t('stf.cash.settle')}</Button></> : <StatusBadge tone="success">{t('stf.cash.settled')}</StatusBadge>}</td>
                    </tr>
                ))}</tbody></table></div>
            )}
        </Card>
    );
}
