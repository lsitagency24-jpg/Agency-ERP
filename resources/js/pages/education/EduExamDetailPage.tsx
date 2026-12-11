import { ErrorState, Skeleton } from '@/components/States';
import { Button, Card, PageHeader, SelectInput, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { Dialog, today } from '../accounts/shared';
import { apiFail, useEduScope } from './kit';
import { Comp, Exam, ExamStatus, fmtTime, k, pctText } from './examKit';

type Detail = { data: Exam & { instructions: string | null; components: Comp[]; ranges: { min: string; max: string; grade: string }[]; grading_policy: { name: string } | null; retake_of: { id: string; code: string; name: string } | null;
    retakes: { id: string; code: string; name: string; attempt_type: string; attempt_no: number; result_status: string }[]; history: { action: string; note: string | null; at: string; by: string | null; to: string }[]; schedule_changes: { from: string; to: string; reason: string; at: string }[]; cancel_reason: string | null;
    can: Record<string, boolean> } };
type Roster = { data: { student: string; student_code: string; name: string; eligible: boolean; removed_reason: string | null }[] };
type Res = { data: { rows: { student: string; student_code: string; name: string; result: { outcome: string; obtained: string | null; maximum: string | null; percent: string | null; grade: string | null } }[] } };
type Corr = { data: { id: string; status: string; student: { code: string; name: string }; exam: { id: string }; reason: string; can_decide: boolean }[] };

export default function EduExamDetailPage() {
    const { id = '' } = useParams();
    const { t, toast } = useApp();
    const nav = useNavigate();
    const d = useFetch<Detail>(`/education/exams/${id}`, [id]);
    const roster = useFetch<Roster>(`/education/exams/${id}/roster`, [id]);
    const pub = d.data?.data.result_status === 'published';
    const res = useFetch<Res>(pub ? `/education/exams/${id}/results` : null, [id, pub]);
    const [dlg, setDlg] = useState<'' | 'cancel' | 'reschedule' | 'return' | 'retake' | 'correct'>('');
    const [f, setF] = useState({ reason: '', exam_date: today(), start_time: '10:00', end_time: '12:00', type: 'retake', student: '', component: '', marks: '' });
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    if (d.error && !d.data) return d.error.status === 404 ? <Card><p className="text-sm text-muted">{t('ex.none')}</p></Card> : <ErrorState onRetry={d.reload} title={t('edu.loadError')} />;
    if (!d.data) return <Skeleton className="h-48" />;
    const e = d.data.data; const can = e.can;
    const act = async (path: string, body: object = {}, msg = 'ex.done') => {
        setBusy(true); setErr('');
        try { const r = await api<{ data?: { id: string } }>('POST', `/education/exams/${id}/${path}`, body); toast('success', t(k(msg))); setDlg(''); d.reload(); roster.reload(); res.reload(); if (path === 'retake' && r.data?.id) nav(`/education/exams/${r.data.id}`); } catch (x) { setErr(apiFail(x, t('ex.failed'))); } finally { setBusy(false); }
    };
    const bt = (label: string, onClick: () => void, test: string, variant: 'primary' | 'secondary' = 'secondary') => <Button variant={variant} loading={busy} onClick={onClick} data-testid={test}>{t(k(label))}</Button>;
    return (
        <div className="ceo-glass space-y-4" data-testid="ex-detail">
            <PageHeader title={`${e.code} · ${e.name}`} description={`${e.batch?.name ?? ''} · ${e.exam_date} ${fmtTime(e)}`} actions={<Link className="text-sm text-link hover:underline" to="/education/exams">{t('ex.a.back')}</Link>} />
            <Card>
                <div className="flex flex-wrap items-center gap-3"><ExamStatus s={e.status} kind="st" /><ExamStatus s={e.result_status} kind="rs" /><span className="text-sm text-muted">{t('ex.f.total')}: {e.total_max} · {t('ex.f.pass')}: {pctText(e.pass_percent)} · {t('ex.f.students')}: {e.students}</span></div>
                {e.attempt_no > 1 && e.retake_of && <p className="mt-2 text-sm">{t('ex.f.attempt')} {e.attempt_no}: <Link className="text-link hover:underline" to={`/education/exams/${e.retake_of.id}`}>{e.retake_of.code}</Link></p>}
                {e.cancel_reason && <p className="mt-2 text-sm text-danger-fg">{e.cancel_reason}</p>}
                {err && !dlg && <p className="mt-2 text-sm text-danger-fg" role="alert" data-testid="ex-error">{err}</p>}
                <div className="mt-3 flex flex-wrap gap-2">
                    {can.schedule && bt('ex.a.schedule', () => act('schedule'), 'ex-act-schedule', 'primary')}
                    {can.start && bt('ex.a.start', () => act('start'), 'ex-act-start', 'primary')}
                    {can.reschedule && bt('ex.a.reschedule', () => { setErr(''); setDlg('reschedule'); }, 'ex-act-reschedule')}
                    {can.marks && <Link className="rounded bg-primary px-3 py-1.5 text-sm text-primary-fg" to={`/education/exams/${id}/marks`} data-testid="ex-act-marks">{t('ex.a.marks')}</Link>}
                    {can.review && e.result_status === 'submitted' && bt('ex.a.review', () => act('review'), 'ex-act-review')}
                    {can.return && bt('ex.a.return', () => { setErr(''); setDlg('return'); }, 'ex-act-return')}
                    {can.approve && bt('ex.a.approve', () => act('approve'), 'ex-act-approve', 'primary')}
                    {can.publish && bt('ex.a.publish', () => act('publish'), 'ex-act-publish', 'primary')}
                    {can.retake && bt('ex.a.retake', () => { setErr(''); setDlg('retake'); }, 'ex-act-retake')}
                    {can.correct && bt('ex.a.correct', () => { setErr(''); setDlg('correct'); }, 'ex-act-correct')}
                    {can.cancel && bt('ex.a.cancel', () => { setErr(''); setDlg('cancel'); }, 'ex-act-cancel')}
                </div>
            </Card>
            <Card title={t('ex.comp.title')}><table className="w-full text-sm"><thead><tr className="text-left text-muted"><th>{t('ex.comp.name')}</th><th className="text-right">{t('ex.comp.max')}</th><th className="text-right">{t('ex.comp.pass')}</th><th>{t('ex.comp.required')}</th></tr></thead><tbody>
                {e.components.map((c) => <tr key={c.id} className="border-t border-border"><td className="py-1">{c.name}</td><td className="text-right">{c.max}</td><td className="text-right">{c.pass ?? '—'}</td><td>{c.required ? '✓' : ''}</td></tr>)}</tbody></table>
                <p className="mt-2 text-xs text-muted">{e.grading_policy?.name ?? t('ex.f.none')}</p></Card>
            {pub && res.data && (
                <Card title={t('ex.tab.results')} flush><div className="overflow-x-auto"><table className="w-full text-sm" data-testid="ex-results"><thead><tr className="text-left text-muted"><th>ID</th><th>{t('ex.col.student')}</th><th className="text-right">{t('ex.col.total')}</th><th className="text-right">{t('ex.col.percent')}</th><th>{t('ex.col.grade')}</th><th>{t('ex.col.result')}</th><th /></tr></thead><tbody>
                    {res.data.data.rows.map((r) => <tr key={r.student} className="border-t border-border"><td className="py-1">{r.student_code}</td><td>{r.name}</td><td className="text-right">{r.result.obtained ?? '—'}/{r.result.maximum ?? '—'}</td><td className="text-right">{pctText(r.result.percent)}</td><td>{r.result.grade}</td><td>{t(k(`ex.o.${r.result.outcome}`))}</td>
                        <td className="text-right"><Link className="text-link hover:underline" to={`/education/exams/${id}/marksheet/${r.student}`}>{t('ex.a.marksheet')}</Link></td></tr>)}</tbody></table></div></Card>
            )}
            <Card title={t('ex.roster')} flush>{!roster.data ? <Skeleton className="h-16" /> : <div className="overflow-x-auto"><table className="w-full text-sm"><tbody>
                {roster.data.data.map((r) => <tr key={r.student ?? r.student_code} className="border-t border-border"><td className="py-1">{r.student_code}</td><td>{r.name}</td><td className="text-muted">{r.eligible ? '' : r.removed_reason}</td>
                    <td className="text-right"><Link className="text-link hover:underline" to={`/education/exams/${id}/marksheet/${r.student}`}>{t('ex.a.marksheet')}</Link></td></tr>)}</tbody></table></div>}</Card>
            <Card title={t('ex.history')}>{e.history.length === 0 && e.schedule_changes.length === 0 ? <p className="text-sm text-muted">{t('ex.none')}</p> : <ul className="space-y-1 text-sm" data-testid="ex-history">
                {e.schedule_changes.map((s, i) => <li key={`s${i}`}>{s.at.slice(0, 16).replace('T', ' ')} · {s.from} → {s.to} · {s.reason}</li>)}
                {e.history.map((h, i) => <li key={i}>{h.at.slice(0, 16).replace('T', ' ')} · {h.action} → {h.to} · {h.by}{h.note ? ` · ${h.note}` : ''}</li>)}</ul>}</Card>
            {pub && <CorrectionList examId={id} reload={d.reload} />}
            {e.retakes.length > 0 && <Card title={t('ex.a.retake')}><ul className="text-sm">{e.retakes.map((r) => <li key={r.id}><Link className="text-link hover:underline" to={`/education/exams/${r.id}`}>{r.code} · {r.name}</Link> ({r.attempt_type} #{r.attempt_no})</li>)}</ul></Card>}

            <Dialog open={dlg === 'cancel' || dlg === 'return'} title={t(dlg === 'cancel' ? 'ex.a.cancel' : 'ex.a.return')} onClose={() => setDlg('')}>
                <label className="ov-field">{t(dlg === 'cancel' ? 'ex.reason' : 'ex.note')}<TextInput value={f.reason} onChange={(x) => setF({ ...f, reason: x.target.value })} data-testid="ex-reason" /></label>
                {err && <p className="mt-2 text-sm text-danger-fg" role="alert">{err}</p>}
                <div className="mt-4 flex justify-end gap-2"><Button variant="secondary" onClick={() => setDlg('')}>{t('common.cancel')}</Button><Button loading={busy} onClick={() => act(dlg === 'cancel' ? 'cancel' : 'return', dlg === 'cancel' ? { reason: f.reason } : { note: f.reason })} data-testid="ex-dialog-ok">{t('common.save')}</Button></div>
            </Dialog>
            <Dialog open={dlg === 'reschedule' || dlg === 'retake'} title={t(dlg === 'retake' ? 'ex.a.retake' : 'ex.a.reschedule')} onClose={() => setDlg('')}>
                <div className="grid gap-3 sm:grid-cols-2">
                    {dlg === 'retake' && <label className="ov-field sm:col-span-2">{t('ex.f.attempt')}<SelectInput value={f.type} onChange={(x) => setF({ ...f, type: x.target.value })}><option value="retake">retake</option><option value="improvement">improvement</option></SelectInput></label>}
                    <label className="ov-field">{t('ex.f.date')}<TextInput type="date" value={f.exam_date} onChange={(x) => setF({ ...f, exam_date: x.target.value })} /></label>
                    <label className="ov-field">{t('ex.f.start')}<TextInput type="time" value={f.start_time} onChange={(x) => setF({ ...f, start_time: x.target.value })} /></label>
                    <label className="ov-field">{t('ex.f.end')}<TextInput type="time" value={f.end_time} onChange={(x) => setF({ ...f, end_time: x.target.value })} /></label>
                    {dlg === 'reschedule' && <label className="ov-field sm:col-span-2">{t('ex.reason')}<TextInput value={f.reason} onChange={(x) => setF({ ...f, reason: x.target.value })} /></label>}
                </div>
                {err && <p className="mt-2 text-sm text-danger-fg" role="alert">{err}</p>}
                <div className="mt-4 flex justify-end gap-2"><Button variant="secondary" onClick={() => setDlg('')}>{t('common.cancel')}</Button><Button loading={busy} onClick={() => act(dlg === 'retake' ? 'retake' : 'reschedule', dlg === 'retake' ? { type: f.type, exam_date: f.exam_date, start_time: f.start_time, end_time: f.end_time } : { exam_date: f.exam_date, start_time: f.start_time, end_time: f.end_time, reason: f.reason })} data-testid="ex-dialog-ok">{t('common.save')}</Button></div>
            </Dialog>
            <Dialog open={dlg === 'correct'} title={t('ex.a.correct')} onClose={() => setDlg('')}>
                <div className="grid gap-3">
                    <label className="ov-field">{t('ex.col.student')}<SelectInput value={f.student} onChange={(x) => setF({ ...f, student: x.target.value })} data-testid="ex-corr-student"><option value="">—</option>{(roster.data?.data ?? []).filter((r) => r.eligible).map((r) => <option key={r.student} value={r.student}>{r.student_code} · {r.name}</option>)}</SelectInput></label>
                    <label className="ov-field">{t('ex.comp.name')}<SelectInput value={f.component} onChange={(x) => setF({ ...f, component: x.target.value })} data-testid="ex-corr-comp"><option value="">—</option>{e.components.map((c) => <option key={c.id} value={String(c.id)}>{c.name} (/{c.max})</option>)}</SelectInput></label>
                    <label className="ov-field">{t('ex.col.total')}<TextInput inputMode="decimal" value={f.marks} onChange={(x) => setF({ ...f, marks: x.target.value })} data-testid="ex-corr-marks" /></label>
                    <label className="ov-field">{t('ex.reason')}<TextInput value={f.reason} onChange={(x) => setF({ ...f, reason: x.target.value })} data-testid="ex-corr-reason" /></label>
                </div>
                {err && <p className="mt-2 text-sm text-danger-fg" role="alert">{err}</p>}
                <div className="mt-4 flex justify-end gap-2"><Button variant="secondary" onClick={() => setDlg('')}>{t('common.cancel')}</Button><Button loading={busy} onClick={() => act('corrections', { student: f.student, reason: f.reason, changes: [{ component: f.component, marks: f.marks }] })} data-testid="ex-dialog-ok">{t('common.save')}</Button></div>
            </Dialog>
        </div>
    );
}

function CorrectionList({ examId, reload }: { examId: string; reload: () => void }) {
    const { t, toast } = useApp();
    const sc = useEduScope();
    const c = useFetch<Corr>(sc.company ? `/education/exams/corrections?company=${sc.company.id}&status=pending` : null, [sc.company?.id]);
        const [err, setErr] = useState('');
    const rows = (c.data?.data ?? []).filter((r) => r.status === 'pending' && r.exam.id === examId);
    if (c.data === null || rows.length === 0) return null;
    const decide = async (id: string, decision: string) => { setErr(''); try { await api('POST', `/education/exams/corrections/${id}/decide`, { decision }); toast('success', t('ex.done')); c.reload(); reload(); } catch (e) { setErr(apiFail(e, t('ex.failed'))); } };
    return (
        <Card title={t('ex.corr.pending')}>{err && <p className="text-sm text-danger-fg" role="alert">{err}</p>}<ul className="space-y-2 text-sm" data-testid="ex-corrections">
            {rows.map((r) => <li key={r.id} className="flex flex-wrap items-center justify-between gap-2"><span>{r.student.code} · {r.student.name} — {r.reason}</span>
                {r.can_decide && <span className="flex gap-2"><Button variant="secondary" onClick={() => decide(r.id, 'approve')} data-testid="ex-corr-approve">{t('ex.corr.approve')}</Button><Button variant="secondary" onClick={() => decide(r.id, 'reject')}>{t('ex.corr.reject')}</Button></span>}</li>)}</ul></Card>
    );
}
