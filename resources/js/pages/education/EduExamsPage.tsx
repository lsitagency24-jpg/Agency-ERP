import { ErrorState, Skeleton } from '@/components/States';
import { Button, Card, PageHeader, SelectInput, TextInput } from '@/components/ui';
import { api, basePath } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { Dialog, today } from '../accounts/shared';
import { apiFail, CompanyPicker, nm, useEduScope } from './kit';
import { Exam, ExamOpts, ExamStatus, fmtTime, k, pctText, Report } from './examKit';

type Overview = { data: { cards: Record<string, number | null>; upcoming: Exam[]; pending_marks: Exam[]; pending_approval: Exam[]; recent_published: Exam[];
    course_wise: Grp[]; batch_wise: Grp[]; branch_wise: Grp[] } };
type Grp = { id: string | null; name: string; name_bn: string | null; attempts: number; pass: number; fail: number; absent: number; pass_rate: number | null };
type Page = { data: Exam[]; meta: { total: number; page: number; last_page: number } };

const CARDS = ['total', 'upcoming', 'running', 'completed', 'cancelled', 'today', 'marks_pending', 'awaiting_review', 'awaiting_approval', 'awaiting_publish', 'published', 'passed_students', 'failed_students', 'absent_students', 'pass_rate', 'pending_corrections'];
const REPORTS = ['schedule', 'register', 'student_result', 'course', 'batch', 'branch', 'instructor_submission', 'pending_marks', 'published', 'passed', 'failed', 'absent', 'merit', 'retakes', 'corrections'];

export default function EduExamsPage() {
    const { t, locale } = useApp();
    const sc = useEduScope();
    const [sp, setSp] = useSearchParams();
    const tab = sp.get('tab') ?? 'overview';
    const co = sc.company?.id ?? '';
    const opts = useFetch<ExamOpts>(co ? `/education/exams/options?company=${co}` : null, [co]);
    const [creating, setCreating] = useState(false);
    if (sc.error) return <ErrorState onRetry={sc.reload} title={t('edu.loadError')} />;
    if (!sc.loading && !sc.company) return <Card><p className="text-sm text-muted">{t('edu.noWorkspace')}</p></Card>;
    const can = opts.data?.data.can;
    const tabs: [string, string][] = [['overview', 'ex.tab.overview'], ['exams', 'ex.tab.exams'], ['schedule', 'ex.tab.schedule'], ['marks', 'ex.tab.marks'], ['results', 'ex.tab.results'], ['merit', 'ex.tab.merit'], ['reports', 'ex.tab.reports'], ...(can?.settings ? [['settings', 'ex.tab.settings']] : [])] as [string, string][];
    return (
        <div className="ceo-glass space-y-4" data-testid="ex-page">
            <PageHeader title={t('ex.title')} description={t('ex.sub')} actions={can?.manage ? <Button onClick={() => setCreating(true)} data-testid="ex-create">{t('ex.a.create')}</Button> : undefined} />
            <div className="ov-bar"><div className="ov-bar-row">
                <CompanyPicker companies={sc.companies} value={co} onChange={sc.setCompany} />
                <div className="flex flex-wrap gap-2" role="tablist">{tabs.map(([key, l]) => <Button key={key} variant={tab === key ? 'primary' : 'secondary'} role="tab" aria-selected={tab === key} onClick={() => setSp({ tab: key })} data-testid={`ex-tab-${key}`}>{t(k(l))}</Button>)}</div>
            </div></div>
            {opts.error && !opts.data && <Card><ErrorState onRetry={opts.reload} title={t('edu.loadError')} /></Card>}
            {!opts.data && !opts.error && <Skeleton className="h-40" />}
            {opts.data && tab === 'overview' && <OverviewTab co={co} can={opts.data.data.can} onCreate={() => setCreating(true)} />}
            {opts.data && tab === 'exams' && <ListTab co={co} opts={opts.data} />}
            {opts.data && tab === 'schedule' && <ScheduleTab co={co} opts={opts.data} />}
            {opts.data && tab === 'marks' && <ListTab co={co} opts={opts.data} marks />}
            {opts.data && tab === 'results' && <ListTab co={co} opts={opts.data} resultStatus="published" />}
            {opts.data && tab === 'merit' && <MeritTab co={co} />}
            {opts.data && tab === 'reports' && <ReportsTab co={co} can={opts.data.data.can.export} />}
            {opts.data && tab === 'settings' && <SettingsTab co={co} opts={opts.data} reload={opts.reload} />}
            {opts.data && creating && <ExamForm co={co} opts={opts.data} onClose={() => setCreating(false)} />}
            <span hidden>{locale}</span>
        </div>
    );
}

function ExamTable({ rows, marks }: { rows: Exam[]; marks?: boolean }) {
    const { t } = useApp();
    return (
        <div className="overflow-x-auto"><table className="w-full text-sm" data-testid="ex-table"><thead><tr className="text-left text-muted"><th>{t('ex.f.code')}</th><th>{t('ex.f.name')}</th><th>{t('ex.f.batch')}</th><th>{t('ex.f.date')}</th><th>{t('ex.f.status')}</th><th>{t('ex.f.result')}</th><th /></tr></thead><tbody>
            {rows.map((e) => (
                <tr key={e.id} className="border-t border-border"><td className="py-1">{e.code}</td><td><Link className="text-link hover:underline" to={`/education/exams/${e.id}`}>{e.name}</Link></td><td>{e.batch?.name}</td><td>{e.exam_date} {fmtTime(e)}</td>
                    <td><ExamStatus s={e.status} kind="st" /></td><td><ExamStatus s={e.result_status} kind="rs" /></td>
                    <td className="text-right">{marks ? <Link className="text-link hover:underline" to={`/education/exams/${e.id}/marks`}>{t('ex.a.marks')}</Link> : <Link className="text-link hover:underline" to={`/education/exams/${e.id}`}>{t('ex.a.open')}</Link>}</td></tr>
            ))}
        </tbody></table></div>
    );
}

function OverviewTab({ co, can, onCreate }: { co: string; can: ExamOpts['data']['can']; onCreate: () => void }) {
    const { t, locale } = useApp();
    const d = useFetch<Overview>(`/education/exams/overview?company=${co}`, [co]);
    if (d.error && !d.data) return <Card><ErrorState onRetry={d.reload} title={t('edu.loadError')} /></Card>;
    if (!d.data) return <Skeleton className="h-40" />;
    const x = d.data.data;
    const lists: [string, Exam[]][] = [['ex.s.upcoming', x.upcoming], ['ex.s.pending_marks', x.pending_marks], ['ex.s.pending_approval', x.pending_approval], ['ex.s.recent_published', x.recent_published]];
    const grp = (title: string, g: Grp[]) => (
        <Card title={t(k(title))}>{g.length === 0 ? <p className="text-sm text-muted">{t('ex.none')}</p> : <table className="w-full text-sm"><thead><tr className="text-left text-muted"><th /><th className="text-right">{t('ex.o.pass')}</th><th className="text-right">{t('ex.o.fail')}</th><th className="text-right">{t('ex.o.absent')}</th><th className="text-right">%</th></tr></thead><tbody>
            {g.map((r) => <tr key={r.id ?? r.name} className="border-t border-border"><td className="py-1">{nm(r, locale)}</td><td className="text-right">{r.pass}</td><td className="text-right">{r.fail}</td><td className="text-right">{r.absent}</td><td className="text-right">{pctText(r.pass_rate)}</td></tr>)}</tbody></table>}</Card>
    );
    return (
        <>
            <div className="flex flex-wrap gap-2">
                {can.manage && <Button onClick={onCreate} data-testid="ex-qa-create">{t('ex.a.create')}</Button>}
                {can.marks && <Link className="rounded border border-border px-3 py-1.5 text-sm" to="/education/exams?tab=marks">{t('ex.a.marks')}</Link>}
                <Link className="rounded border border-border px-3 py-1.5 text-sm" to="/education/exams?tab=results">{t('ex.a.results')}</Link>
            </div>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-testid="ex-cards">
                {CARDS.map((c) => <Card key={c}><p className="text-xs text-muted">{t(k(`ex.c.${c}`))}</p><p className="mt-1 text-xl font-semibold" data-testid={`ex-card-${c}`}>{c === 'pass_rate' ? pctText(x.cards[c]) : (x.cards[c] ?? '—')}</p></Card>)}
            </div>
            <div className="grid gap-4 lg:grid-cols-2">
                {lists.map(([title, rows]) => <Card key={title} title={t(k(title))} flush>{rows.length === 0 ? <p className="p-4 text-sm text-muted">{t('ex.none')}</p> : <ExamTable rows={rows} />}</Card>)}
            </div>
            <div className="grid gap-4 lg:grid-cols-3">{grp('ex.s.course_wise', x.course_wise)}{grp('ex.s.batch_wise', x.batch_wise)}{grp('ex.s.branch_wise', x.branch_wise)}</div>
        </>
    );
}

function ListTab({ co, opts, marks, resultStatus }: { co: string; opts: ExamOpts; marks?: boolean; resultStatus?: string }) {
    const { t } = useApp();
    const [status, setStatus] = useState(''); const [batch, setBatch] = useState(''); const [q, setQ] = useState(''); const [page, setPage] = useState(1);
    const qs = new URLSearchParams({ company: co, page: String(page), ...(status ? { status } : {}), ...(batch ? { batch } : {}), ...(q ? { q } : {}), ...(resultStatus ? { result_status: resultStatus } : {}) }).toString();
    const d = useFetch<Page>(`/education/exams?${qs}`, [qs]);
    const rows = (d.data?.data ?? []).filter((e) => !marks || ['in_progress', 'completed'].includes(e.status));
    return (
        <>
            <div className="ov-bar"><div className="ov-bar-row">
                <label className="ov-field ov-inline">{t('ex.f.batch')}<SelectInput value={batch} onChange={(e) => { setBatch(e.target.value); setPage(1); }}><option value="">{t('edu.f.all')}</option>{opts.data.batches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</SelectInput></label>
                {!resultStatus && <label className="ov-field ov-inline">{t('ex.f.status')}<SelectInput value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}><option value="">{t('edu.f.all')}</option>{['draft', 'scheduled', 'in_progress', 'completed', 'cancelled'].map((s) => <option key={s} value={s}>{t(k(`ex.st.${s}`))}</option>)}</SelectInput></label>}
                <label className="ov-field ov-inline">{t('ex.search')}<TextInput value={q} onChange={(e) => { setQ(e.target.value); setPage(1); }} /></label>
            </div></div>
            {d.error && !d.data && <Card><ErrorState onRetry={d.reload} title={t('edu.loadError')} /></Card>}
            <Card flush>{!d.data ? <Skeleton className="h-24" /> : rows.length === 0 ? <p className="p-4 text-sm text-muted">{t('ex.none')}</p> : <ExamTable rows={rows} marks={marks} />}</Card>
            {d.data && d.data.meta.last_page > 1 && <div className="flex gap-2"><Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>‹</Button><span className="text-sm">{page} / {d.data.meta.last_page}</span><Button variant="secondary" disabled={page >= d.data.meta.last_page} onClick={() => setPage(page + 1)}>›</Button></div>}
        </>
    );
}

function ScheduleTab({ co, opts }: { co: string; opts: ExamOpts }) {
    const { t } = useApp();
    const [view, setView] = useState<'day' | 'week' | 'month'>('week'); const [date, setDate] = useState(today()); const [batch, setBatch] = useState(''); const [branch, setBranch] = useState('');
    const d0 = new Date(date + 'T00:00:00');
    const from = new Date(d0); const to = new Date(d0);
    if (view === 'week') { from.setDate(d0.getDate() - d0.getDay()); to.setDate(from.getDate() + 6); } else if (view === 'month') { from.setDate(1); to.setMonth(d0.getMonth() + 1, 0); }
    const iso = (x: Date) => `${x.getFullYear()}-${String(x.getMonth() + 1).padStart(2, '0')}-${String(x.getDate()).padStart(2, '0')}`;
    const qs = new URLSearchParams({ company: co, from: iso(from), to: iso(to), per_page: '100', ...(batch ? { batch } : {}), ...(branch ? { branch } : {}) }).toString();
    const d = useFetch<Page>(`/education/exams?${qs}`, [qs]);
    const rows = [...(d.data?.data ?? [])].filter((e) => e.status !== 'cancelled').sort((a, b) => (a.exam_date + (a.start_time ?? '')).localeCompare(b.exam_date + (b.start_time ?? '')));
    const days = [...new Set(rows.map((r) => r.exam_date))];
    return (
        <>
            <div className="ov-bar"><div className="ov-bar-row">
                <div className="flex gap-2">{(['day', 'week', 'month'] as const).map((v) => <Button key={v} variant={view === v ? 'primary' : 'secondary'} onClick={() => setView(v)} data-testid={`ex-view-${v}`}>{t(k(`ex.view.${v}`))}</Button>)}</div>
                <label className="ov-field ov-inline">{t('ex.f.date')}<TextInput type="date" value={date} onChange={(e) => setDate(e.target.value)} /></label>
                <label className="ov-field ov-inline">{t('ex.f.batch')}<SelectInput value={batch} onChange={(e) => setBatch(e.target.value)}><option value="">{t('edu.f.all')}</option>{opts.data.batches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline">{t('edu.branch')}<SelectInput value={branch} onChange={(e) => setBranch(e.target.value)}><option value="">{t('edu.f.all')}</option>{opts.data.branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</SelectInput></label>
            </div></div>
            {!d.data ? <Skeleton className="h-24" /> : days.length === 0 ? <Card><p className="text-sm text-muted">{t('ex.none')}</p></Card> : days.map((day) => <Card key={day} title={day} flush><ExamTable rows={rows.filter((r) => r.exam_date === day)} /></Card>)}
        </>
    );
}

function MeritTab({ co }: { co: string }) {
    const { t } = useApp();
    const [exam, setExam] = useState('');
    const list = useFetch<Page>(`/education/exams?company=${co}&result_status=published&per_page=100`, [co]);
    const m = useFetch<{ data: { policy: string; rows: { position: number; student_code: string; name: string; obtained: string; maximum: string; percent: string; grade: string | null; outcome: string }[] } }>(exam ? `/education/exams/${exam}/merit` : null, [exam]);
    return (
        <>
            <Card><label className="ov-field">{t('ex.f.name')}<SelectInput value={exam} onChange={(e) => setExam(e.target.value)} data-testid="ex-merit-exam"><option value="">{t('ex.pickExam')}</option>{(list.data?.data ?? []).map((e) => <option key={e.id} value={e.id}>{e.code} · {e.name}</option>)}</SelectInput></label></Card>
            {exam && m.error && <Card><ErrorState onRetry={m.reload} title={t('edu.loadError')} /></Card>}
            {m.data && <Card flush><p className="p-3 text-xs text-muted">{t('ex.meritPolicy')}</p>
                <div className="overflow-x-auto"><table className="w-full text-sm" data-testid="ex-merit"><thead><tr className="text-left text-muted"><th>{t('ex.col.position')}</th><th>ID</th><th>{t('ex.col.student')}</th><th className="text-right">{t('ex.col.total')}</th><th className="text-right">{t('ex.col.percent')}</th><th>{t('ex.col.grade')}</th><th>{t('ex.col.result')}</th></tr></thead><tbody>
                    {m.data.data.rows.map((r) => <tr key={r.student_code} className="border-t border-border"><td className="py-1">{r.position}</td><td>{r.student_code}</td><td>{r.name}</td><td className="text-right">{r.obtained}/{r.maximum}</td><td className="text-right">{pctText(r.percent)}</td><td>{r.grade}</td><td>{t(k(`ex.o.${r.outcome}`))}</td></tr>)}</tbody></table></div></Card>}
        </>
    );
}

function ReportsTab({ co, can }: { co: string; can: boolean }) {
    const { t } = useApp();
    const [type, setType] = useState('schedule'); const [page, setPage] = useState(1);
    const qs = `company=${co}&page=${page}`;
    const d = useFetch<Report>(`/education/exams/report/${type}?${qs}`, [type, qs]);
    const x = d.data?.data;
    return (
        <>
            <div className="ov-bar"><div className="ov-bar-row">
                <label className="ov-field ov-inline">{t('ex.rep.pick')}<SelectInput value={type} onChange={(e) => { setType(e.target.value); setPage(1); }} data-testid="ex-report-type">{REPORTS.map((r) => <option key={r} value={r}>{r.replace(/_/g, ' ')}</option>)}</SelectInput></label>
                {can && <Button variant="secondary" onClick={() => { window.location.href = `${basePath()}/api/v1/education/exams/report/${type}?${qs}&format=csv`; }} data-testid="ex-csv">{t('ex.a.csv')}</Button>}
                <Button variant="secondary" onClick={() => window.print()}>{t('ex.a.print')}</Button>
            </div></div>
            {d.error && !d.data && <Card><ErrorState onRetry={d.reload} title={t('edu.loadError')} /></Card>}
            <Card flush>{!x ? <Skeleton className="h-24" /> : x.rows.length === 0 ? <p className="p-4 text-sm text-muted">{t('ex.none')}</p> : (
                <div className="overflow-x-auto"><table className="w-full text-sm" data-testid="ex-report"><thead><tr className="text-left text-muted">{x.columns.map((c) => <th key={c}>{c.replace(/_/g, ' ')}</th>)}</tr></thead><tbody>
                    {x.rows.map((r, i) => <tr key={i} className="border-t border-border">{x.columns.map((c) => <td key={c} className="py-1 pr-3">{r[c] ?? '—'}</td>)}</tr>)}</tbody></table></div>)}</Card>
            {x && x.meta.last_page > 1 && <div className="flex gap-2"><Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>‹</Button><span className="text-sm">{page} / {x.meta.last_page}</span><Button variant="secondary" disabled={page >= x.meta.last_page} onClick={() => setPage(page + 1)}>›</Button></div>}
        </>
    );
}

type CompRow = { name: string; kind: string; max_marks: string; pass_marks: string; required: boolean };

function ExamForm({ co, opts, onClose }: { co: string; opts: ExamOpts; onClose: () => void }) {
    const { t, locale, toast } = useApp();
    const nav = useNavigate();
    const o = opts.data;
    const [f, setF] = useState({ branch: '', batch: '', category: '', grading_policy: '', name: '', exam_date: today(), start_time: '10:00', end_time: '12:00', venue: '', examiner: '', pass_percent: '40', instructions: '' });
    const [comps, setComps] = useState<CompRow[]>([{ name: 'Theory', kind: 'theory', max_marks: '100', pass_marks: '', required: true }]);
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const set = (key: string, v: string) => setF((p) => ({ ...p, [key]: v }));
    const batches = o.batches.filter((b) => b.status !== 'completed' || true).filter((b) => !f.branch || b.branch_id === f.branch);
    const pickCat = (id: string) => {
        set('category', id);
        const d = o.categories.find((c) => c.id === id)?.defaults;
        if (d?.components?.length) setComps(d.components.map((c) => ({ name: c.name, kind: c.kind ?? 'custom', max_marks: String(c.max_marks), pass_marks: '', required: true })));
        if (d?.pass_percent != null) set('pass_percent', String(d.pass_percent));
    };
    const total = comps.reduce((s, c) => s + (Number(c.max_marks) || 0), 0);
    const save = async (schedule: boolean) => {
        setBusy(true); setErr('');
        try {
            const r = await api<{ data: { id: string } }>('POST', '/education/exams', { company: co, ...f, schedule, components: comps.map((c) => ({ ...c, pass_marks: c.pass_marks || null })) });
            toast('success', t('ex.saved')); nav(`/education/exams/${r.data.id}`);
        } catch (e) { setErr(apiFail(e, t('ex.failed'))); } finally { setBusy(false); }
    };
    return (
        <Dialog open title={t('ex.a.create')} onClose={onClose}>
            <div className="grid gap-3 sm:grid-cols-2" data-testid="ex-form">
                <label className="ov-field">{t('edu.branch')}<SelectInput value={f.branch} onChange={(e) => { set('branch', e.target.value); set('batch', ''); }} data-testid="ex-f-branch"><option value="">—</option>{o.branches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></label>
                <label className="ov-field">{t('ex.f.batch')}<SelectInput value={f.batch} onChange={(e) => set('batch', e.target.value)} data-testid="ex-f-batch"><option value="">—</option>{batches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</SelectInput></label>
                <label className="ov-field">{t('ex.f.category')}<SelectInput value={f.category} onChange={(e) => pickCat(e.target.value)}><option value="">—</option>{o.categories.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></label>
                <label className="ov-field">{t('ex.f.policy')}<SelectInput value={f.grading_policy} onChange={(e) => set('grading_policy', e.target.value)}><option value="">{t('ex.f.none')}</option>{o.policies.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</SelectInput></label>
                <label className="ov-field sm:col-span-2">{t('ex.f.name')}<TextInput value={f.name} onChange={(e) => set('name', e.target.value)} data-testid="ex-f-name" /></label>
                <label className="ov-field">{t('ex.f.date')}<TextInput type="date" value={f.exam_date} onChange={(e) => set('exam_date', e.target.value)} data-testid="ex-f-date" /></label>
                <label className="ov-field">{t('ex.f.venue')}<TextInput value={f.venue} onChange={(e) => set('venue', e.target.value)} /></label>
                <label className="ov-field">{t('ex.f.start')}<TextInput type="time" value={f.start_time} onChange={(e) => set('start_time', e.target.value)} /></label>
                <label className="ov-field">{t('ex.f.end')}<TextInput type="time" value={f.end_time} onChange={(e) => set('end_time', e.target.value)} /></label>
                <label className="ov-field">{t('ex.f.examiner')}<SelectInput value={f.examiner} onChange={(e) => set('examiner', e.target.value)}><option value="">{t('ex.f.none')}</option>{o.examiners.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></label>
                <label className="ov-field">{t('ex.f.pass')}<TextInput type="number" min="0" max="100" value={f.pass_percent} onChange={(e) => set('pass_percent', e.target.value)} /></label>
            </div>
            <h3 className="mt-4 text-sm font-semibold">{t('ex.comp.title')} · {t('ex.f.total')}: <span data-testid="ex-total">{total}</span></h3>
            <div className="mt-2 space-y-2">
                {comps.map((c, i) => (
                    <div key={i} className="grid grid-cols-12 items-end gap-2" data-testid="ex-comp-row">
                        <label className="ov-field col-span-4">{t('ex.comp.name')}<TextInput value={c.name} onChange={(e) => setComps(comps.map((x, j) => (j === i ? { ...x, name: e.target.value } : x)))} data-testid="ex-c-name" /></label>
                        <label className="ov-field col-span-3">{t('ex.comp.kind')}<SelectInput value={c.kind} onChange={(e) => setComps(comps.map((x, j) => (j === i ? { ...x, kind: e.target.value } : x)))}>{o.kinds.map((x) => <option key={x} value={x}>{t(k(`ex.kind.${x}`))}</option>)}</SelectInput></label>
                        <label className="ov-field col-span-2">{t('ex.comp.max')}<TextInput inputMode="decimal" value={c.max_marks} onChange={(e) => setComps(comps.map((x, j) => (j === i ? { ...x, max_marks: e.target.value } : x)))} data-testid="ex-c-max" /></label>
                        <label className="ov-field col-span-2">{t('ex.comp.pass')}<TextInput inputMode="decimal" value={c.pass_marks} onChange={(e) => setComps(comps.map((x, j) => (j === i ? { ...x, pass_marks: e.target.value } : x)))} /></label>
                        <Button variant="secondary" disabled={comps.length < 2} onClick={() => setComps(comps.filter((_, j) => j !== i))} aria-label={t('ex.comp.remove')}>×</Button>
                    </div>
                ))}
                <Button variant="secondary" onClick={() => setComps([...comps, { name: '', kind: 'custom', max_marks: '', pass_marks: '', required: true }])} data-testid="ex-add-comp">{t('ex.comp.add')}</Button>
            </div>
            {err && <p className="mt-3 text-sm text-danger-fg" role="alert" data-testid="ex-error">{err}</p>}
            <div className="mt-4 flex flex-wrap justify-end gap-2"><Button variant="secondary" onClick={onClose}>{t('common.cancel')}</Button><Button variant="secondary" loading={busy} onClick={() => save(false)} data-testid="ex-save-draft">{t('ex.a.draft')}</Button><Button loading={busy} onClick={() => save(true)} data-testid="ex-save">{t('ex.a.schedule')}</Button></div>
        </Dialog>
    );
}

type Cat = { id: string; name: string; name_bn: string | null; status: string };
type Pol = { id: string; name: string; status: string; is_default: boolean; ranges: { min: string; max: string; grade: string; point: string | null; is_pass: boolean }[] };
const EXAMPLE = [['0', '40', 'F', '', false], ['40', '50', 'C', '2', true], ['50', '60', 'B', '3', true], ['60', '70', 'A-', '3.5', true], ['70', '80', 'A', '4', true], ['80', '100', 'A+', '5', true]] as const;

function SettingsTab({ co, opts, reload }: { co: string; opts: ExamOpts; reload: () => void }) {
    const { t, locale, toast } = useApp();
    const cats = useFetch<{ data: Cat[] }>(`/education/exams/categories?company=${co}`, [co]);
    const pols = useFetch<{ data: Pol[] }>(`/education/exams/grading-policies?company=${co}`, [co]);
    const [cn, setCn] = useState(''); const [cb, setCb] = useState(''); const [pn, setPn] = useState('');
    const [ranges, setRanges] = useState<{ min: string; max: string; grade: string; point: string; is_pass: boolean }[]>([]); const [err, setErr] = useState('');
    const run = async (fn: () => Promise<unknown>, after: () => void) => { setErr(''); try { await fn(); toast('success', t('ex.saved')); after(); reload(); } catch (e) { setErr(apiFail(e, t('ex.failed'))); } };
    return (
        <>
            {err && <p className="text-sm text-danger-fg" role="alert" data-testid="ex-set-error">{err}</p>}
            <Card title={t('ex.g.cats')}>
                <div className="mb-3 flex flex-wrap items-end gap-2">
                    <label className="ov-field">{t('ex.g.catName')}<TextInput value={cn} onChange={(e) => setCn(e.target.value)} data-testid="ex-cat-name" /></label>
                    <label className="ov-field">{t('ex.g.catBn')}<TextInput value={cb} onChange={(e) => setCb(e.target.value)} /></label>
                    <Button onClick={() => run(() => api('POST', '/education/exams/categories', { company: co, name: cn, name_bn: cb || null }), () => { setCn(''); setCb(''); cats.reload(); })} data-testid="ex-cat-add">{t('ex.g.add')}</Button>
                </div>
                <ul className="divide-y divide-border text-sm">{(cats.data?.data ?? []).map((c) => <li key={c.id} className="flex items-center justify-between py-1.5"><span className={c.status === 'archived' ? 'text-muted line-through' : ''}>{nm(c, locale)}</span>
                    {c.status === 'active' && <Button variant="secondary" onClick={() => run(() => api('POST', `/education/exams/categories/${c.id}/archive`, { company: co }), cats.reload)}>{t('ex.g.archive')}</Button>}</li>)}</ul>
            </Card>
            <Card title={t('ex.g.policies')}>
                <p className="mb-2 text-xs text-muted">{t('ex.g.example')}</p>
                <div className="mb-2 flex flex-wrap items-end gap-2"><label className="ov-field">{t('ex.g.policyName')}<TextInput value={pn} onChange={(e) => setPn(e.target.value)} data-testid="ex-pol-name" /></label>
                    <Button variant="secondary" onClick={() => setRanges(EXAMPLE.map((r) => ({ min: r[0], max: r[1], grade: r[2], point: r[3], is_pass: r[4] })))} data-testid="ex-pol-example">{t('ex.g.template')}</Button>
                    <Button variant="secondary" onClick={() => setRanges([...ranges, { min: '', max: '', grade: '', point: '', is_pass: true }])}>{t('ex.g.addRange')}</Button></div>
                {ranges.map((r, i) => (
                    <div key={i} className="mb-1 grid grid-cols-12 gap-2" data-testid="ex-range">
                        {(['min', 'max', 'grade', 'point'] as const).map((key) => <TextInput key={key} className="col-span-2" aria-label={t(k(`ex.g.${key}`))} placeholder={t(k(`ex.g.${key}`))} value={r[key]} onChange={(e) => setRanges(ranges.map((x, j) => (j === i ? { ...x, [key]: e.target.value } : x)))} />)}
                        <label className="col-span-2 flex items-center gap-1 text-xs"><input type="checkbox" checked={r.is_pass} onChange={(e) => setRanges(ranges.map((x, j) => (j === i ? { ...x, is_pass: e.target.checked } : x)))} />{t('ex.g.isPass')}</label>
                        <Button variant="secondary" className="col-span-2" onClick={() => setRanges(ranges.filter((_, j) => j !== i))}>×</Button>
                    </div>
                ))}
                {ranges.length > 0 && <Button className="mt-2" onClick={() => run(() => api('POST', '/education/exams/grading-policies', { company: co, name: pn, ranges: ranges.map((r) => ({ ...r, point: r.point || null })) }), () => { setPn(''); setRanges([]); pols.reload(); })} data-testid="ex-pol-save">{t('common.save')}</Button>}
                <ul className="mt-3 divide-y divide-border text-sm">{(pols.data?.data ?? []).map((p) => <li key={p.id} className="py-1.5"><div className="flex items-center justify-between"><span>{p.name}{p.is_default ? ` · ${t('ex.g.default')}` : ''}</span>{p.status === 'active' && <Button variant="secondary" onClick={() => run(() => api('POST', `/education/exams/grading-policies/${p.id}/archive`, { company: co }), pols.reload)}>{t('ex.g.archive')}</Button>}</div>
                    <p className="text-xs text-muted">{p.ranges.map((r) => `${r.min}-${r.max}: ${r.grade}`).join(' · ')}</p></li>)}</ul>
            </Card>
            <span hidden>{opts.data.policies.length}</span>
        </>
    );
}
