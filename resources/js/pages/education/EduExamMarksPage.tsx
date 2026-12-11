import { ErrorState, Skeleton } from '@/components/States';
import { Button, Card, PageHeader, SelectInput, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { apiFail } from './kit';
import { Comp, Exam, ExamStatus, k, pctText } from './examKit';

type Row = { student: string; student_code: string; name: string; attendance: string | null; marks: Record<string, { attendance: string | null; marks: string | null }>;
    result: { outcome: string; obtained: string | null; maximum: string | null; percent: string | null; grade: string | null; missing: unknown[] } };
type Sheet = { data: { exam: Exam; components: Comp[]; rows: Row[]; can: Record<string, boolean> } };
type Edit = { att: string; marks: Record<string, string> };

const ATT = ['', 'present', 'absent', 'excused'];

export default function EduExamMarksPage() {
    const { id = '' } = useParams();
    const { t, toast } = useApp();
    const s = useFetch<Sheet>(`/education/exams/${id}/marks`, [id]);
    const [edit, setEdit] = useState<Record<string, Edit>>({});
    const [dirty, setDirty] = useState(false); const [q, setQ] = useState(''); const [filter, setFilter] = useState('all'); const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const grid = useRef<HTMLTableElement>(null);
    const x = s.data?.data;
    useEffect(() => {
        if (!x) return;
        setEdit(Object.fromEntries(x.rows.map((r) => [r.student, { att: r.attendance ?? '', marks: Object.fromEntries(x.components.map((c) => [String(c.id), r.marks[String(c.id)]?.marks ?? ''])) }])));
        setDirty(false);
    }, [s.data]); // eslint-disable-line react-hooks/exhaustive-deps
    useEffect(() => {
        const h = (e: BeforeUnloadEvent) => { if (dirty) { e.preventDefault(); e.returnValue = t('ex.unsaved'); } };
        window.addEventListener('beforeunload', h);
        return () => window.removeEventListener('beforeunload', h);
    }, [dirty, t]);
    const rows = useMemo(() => (x?.rows ?? []).filter((r) => {
        const e = edit[r.student];
        if (q && !`${r.student_code} ${r.name}`.toLowerCase().includes(q.toLowerCase())) return false;
        if (filter === 'absent') return e?.att === 'absent';
        if (filter === 'unmarked') return !e || (e.att !== 'absent' && e.att !== 'excused' && Object.values(e.marks).some((v) => v === ''));
        if (filter === 'incomplete') return r.result.outcome === 'incomplete';
        return true;
    }), [x, edit, q, filter]);
    if (s.error && !s.data) return s.error.status === 404 ? <Card><p className="text-sm text-muted">{t('ex.none')}</p></Card> : <ErrorState onRetry={s.reload} title={t('edu.loadError')} />;
    if (!x) return <Skeleton className="h-48" />;
    const locked = !x.can.marks;
    const setAtt = (st: string, v: string) => { setEdit((p) => ({ ...p, [st]: { ...p[st], att: v, marks: v === 'absent' || v === 'excused' ? Object.fromEntries(Object.keys(p[st].marks).map((c) => [c, ''])) : p[st].marks } })); setDirty(true); };
    const setMark = (st: string, c: string, v: string) => { setEdit((p) => ({ ...p, [st]: { ...p[st], att: p[st].att || 'present', marks: { ...p[st].marks, [c]: v } } })); setDirty(true); };
    const move = (ev: React.KeyboardEvent<HTMLInputElement>, ri: number, ci: number) => {
        const d = ev.key === 'ArrowDown' || ev.key === 'Enter' ? 1 : ev.key === 'ArrowUp' ? -1 : 0;
        if (!d) return;
        ev.preventDefault();
        (grid.current?.querySelector<HTMLInputElement>(`input[data-cell="${ri + d}-${ci}"]`))?.focus();
    };
    const save = async (submit: boolean) => {
        setBusy(true); setErr('');
        const body = { version: x.exam.version, submit, rows: x.rows.map((r) => { const e = edit[r.student]; return { student: r.student, attendance: e.att || null, components: x.components.map((c) => ({ id: c.id, marks: e.marks[String(c.id)] === '' ? null : e.marks[String(c.id)] })) }; }) };
        try { await api('PATCH', `/education/exams/${id}/marks`, body); setDirty(false); toast('success', t(submit ? 'ex.done' : 'ex.saved')); s.reload(); } catch (e) { setErr(apiFail(e, t('ex.failed'))); } finally { setBusy(false); }
    };
    return (
        <div className="ceo-glass space-y-4" data-testid="ex-marks-page">
            <PageHeader title={`${x.exam.code} · ${x.exam.name}`} description={t('ex.tab.marks')} actions={<Link className="text-sm text-link hover:underline" to={`/education/exams/${id}`} onClick={(e) => { if (dirty && !window.confirm(t('ex.unsaved'))) e.preventDefault(); }}>{t('ex.a.back')}</Link>} />
            <div className="ov-bar"><div className="ov-bar-row">
                <ExamStatus s={x.exam.result_status} kind="rs" />
                <label className="ov-field ov-inline">{t('ex.search')}<TextInput value={q} onChange={(e) => setQ(e.target.value)} data-testid="ex-m-search" /></label>
                <label className="ov-field ov-inline"><SelectInput value={filter} onChange={(e) => setFilter(e.target.value)} data-testid="ex-m-filter">{['all', 'unmarked', 'absent', 'incomplete'].map((f) => <option key={f} value={f}>{t(k(`ex.fl.${f}`))}</option>)}</SelectInput></label>
            </div></div>
            <p className="text-xs text-muted">{t('ex.keyHint')} {t('ex.absentNote')}</p>
            <Card flush>
                {rows.length === 0 ? <p className="p-4 text-sm text-muted">{t('ex.none')}</p> : (
                    <div className="overflow-x-auto"><table ref={grid} className="w-full text-sm" data-testid="ex-marks-grid"><thead><tr className="text-left text-muted"><th>ID</th><th>{t('ex.col.student')}</th><th>{t('ex.col.attendance')}</th>
                        {x.components.map((c) => <th key={c.id} className="text-right">{c.name} (/{c.max})</th>)}<th className="px-3 text-right">{t('ex.col.total')}</th><th className="px-2">{t('ex.col.result')}</th></tr></thead><tbody>
                        {rows.map((r, ri) => {
                            const e = edit[r.student] ?? { att: '', marks: {} }; const off = e.att === 'absent' || e.att === 'excused';
                            return (
                                <tr key={r.student} className="border-t border-border" data-testid="ex-m-row"><td className="py-1 pr-2">{r.student_code}</td><td className="pr-2">{r.name}</td>
                                    <td><SelectInput disabled={locked} value={e.att} onChange={(ev) => setAtt(r.student, ev.target.value)} aria-label={t('ex.col.attendance')} data-testid="ex-m-att">{ATT.map((a) => <option key={a} value={a}>{t(k(`ex.at.${a || 'not_marked'}`))}</option>)}</SelectInput></td>
                                    {x.components.map((c, ci) => <td key={c.id} className="px-1"><TextInput className="w-20 text-right" inputMode="decimal" disabled={locked || off} data-cell={`${ri}-${ci}`} data-testid="ex-m-cell" aria-label={`${r.name} ${c.name}`} value={e.marks[String(c.id)] ?? ''} onChange={(ev) => setMark(r.student, String(c.id), ev.target.value)} onKeyDown={(ev) => move(ev, ri, ci)} /></td>)}
                                    <td className="px-3 text-right">{r.result.obtained ?? '—'}/{r.result.maximum ?? '—'} {r.result.percent ? `(${pctText(r.result.percent)})` : ''}</td><td><ExamStatus s={r.result.outcome} kind="o" /></td></tr>
                            );
                        })}
                    </tbody></table></div>
                )}
            </Card>
            {err && <p className="text-sm text-danger-fg" role="alert" data-testid="ex-error">{err}</p>}
            {!locked && <div className="flex flex-wrap items-center gap-2"><Button variant="secondary" loading={busy} onClick={() => save(false)} data-testid="ex-m-draft">{t('ex.a.draft')}</Button><Button loading={busy} onClick={() => save(true)} data-testid="ex-m-submit">{t('ex.a.submit')}</Button>{dirty && <span className="text-xs text-warning-fg" data-testid="ex-dirty">{t('ex.unsaved')}</span>}</div>}
        </div>
    );
}
