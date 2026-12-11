import { ErrorState, Skeleton } from '@/components/States';
import { Button, Card, KpiCard, PageHeader, SelectInput, TextArea, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { apiFail } from '../finance/kit';
import { DeclarationList, docUrl, type Detail, type Edits, k, money, monthName, opsFrom, ReportGrid, StatusChip, type Summary } from '../education/monthlyKit';

type Ov = { data: { year: number; month: number; expected: number; submitted: number; not_submitted: number; missing: number; awaiting_review: number; approved: number;
    branches: { branch: { id: string; name: string; name_bn: string | null }; company: { name: string }; report: string | null; state: string; deadline: string | null }[] } };
type Paged = { data: Summary[]; meta: { total: number; page: number; last_page: number } };
type Notes = { data: { unread: number; items: { id: string; type: string; meta: Record<string, string>; read: boolean; at: string }[] } };

export default function CeoMonthlyReportsPage() {
    const { t } = useApp();
    const [sp, setSp] = useSearchParams();
    const id = sp.get('id');
    return (
        <div className="ceo-glass space-y-4" data-testid="ceo-rep-page">
            <PageHeader title={t('crep.title')} description={t('crep.sub')} />
            {id ? <Review key={id} id={id} back={() => setSp({})} /> : <Inbox open={(x) => setSp({ id: x })} />}
        </div>
    );
}

function Inbox({ open }: { open: (id: string) => void }) {
    const { t, locale } = useApp();
    const now = new Date();
    const [year, setYear] = useState(String(now.getFullYear())); const [month, setMonth] = useState(String(now.getMonth() + 1)); const [status, setStatus] = useState(''); const [page, setPage] = useState(1);
    const ov = useFetch<Ov>(`/ceo/monthly-reports/overview?year=${year}&month=${month}`, [year, month]);
    const qs = `year=${year}&month=${month}&status=${status}&page=${page}`;
    const list = useFetch<Paged>(`/ceo/monthly-reports?${qs}`, [qs]);
    const notes = useFetch<Notes>('/ceo/monthly-reports/notifications', []);
    const read = async () => { await api('POST', '/ceo/monthly-reports/notifications/read'); notes.reload(); };
    const o = ov.data?.data;
    return (
        <>
            <div className="ov-bar"><div className="ov-bar-row">
                <SelectInput value={month} onChange={(e) => { setMonth(e.target.value); setPage(1); }} aria-label={t('rep.month')} data-testid="ceo-rep-month">{Array.from({ length: 12 }, (_, i) => <option key={i} value={i + 1}>{monthName(i + 1, locale)}</option>)}</SelectInput>
                <TextInput value={year} onChange={(e) => { setYear(e.target.value); setPage(1); }} aria-label={t('rep.year')} className="w-24" />
                <SelectInput value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} aria-label={t('rep.status')}><option value="">{t('crep.allStatus')}</option>{['submitted', 'under_review', 'corrected', 'approved', 'archived'].map((s) => <option key={s} value={s}>{t(k(`rep.s.${s}`))}</option>)}</SelectInput>
            </div></div>
            {ov.error && !ov.data && <Card><ErrorState onRetry={ov.reload} title={t('edu.loadError')} /></Card>}
            {!ov.data && !ov.error && <Skeleton className="h-24" />}
            {o && <div className="grid grid-cols-2 gap-3 md:grid-cols-6" data-testid="ceo-rep-cards">
                {(['expected', 'submitted', 'not_submitted', 'missing', 'awaiting_review', 'approved'] as const).map((c) => <KpiCard key={c} label={t(k(`crep.c.${c}`))} value={o[c]} icon="log" testId={`ceo-rep-c-${c}`} />)}</div>}
            {o && o.branches.length > 0 && <Card title={t('crep.byBranch')}><ul className="text-sm" data-testid="ceo-rep-branches">{o.branches.map((b) => <li key={b.branch.id} className="flex flex-wrap items-center gap-2 border-t border-border py-1 first:border-0">
                <span className="font-medium">{locale === 'bn' && b.branch.name_bn ? b.branch.name_bn : b.branch.name}</span><span className="text-muted">{b.company.name}</span>
                {['not_started', 'missing'].includes(b.state) ? <span className={b.state === 'missing' ? 'text-danger' : 'text-muted'}>{t(k(`crep.st.${b.state}`))}</span> : <StatusChip s={b.state} />}
                {b.report && <Button variant="secondary" onClick={() => open(b.report!)}>{t('rep.open')}</Button>}</li>)}</ul></Card>}
            <Card title={t('crep.inbox')}>
                {list.error && !list.data && <ErrorState onRetry={list.reload} title={t('edu.loadError')} />}
                {!list.data && !list.error && <Skeleton className="h-24" />}
                {list.data && list.data.data.length === 0 && <p className="text-sm text-muted">{t('crep.none')}</p>}
                {list.data && list.data.data.length > 0 && <div className="overflow-x-auto"><table className="w-full text-sm" data-testid="ceo-rep-list"><thead><tr className="text-left text-muted"><th>{t('rep.ref')}</th><th>{t('rep.branch')}</th><th>{t('rep.period')}</th><th>{t('crep.manager')}</th><th>{t('rep.status')}</th><th className="text-right">{t('rep.profit')}</th><th /></tr></thead><tbody>
                    {list.data.data.map((r) => <tr key={r.id} className="border-t border-border"><td className="py-1">{r.reference}{r.revision > 0 && <span className="ml-1 text-muted">R{r.revision}</span>}</td><td>{r.branch?.name}</td><td>{monthName(r.month, locale)} {r.year}</td><td>{r.responsible}</td><td><StatusChip s={r.status} /></td><td className="text-right tabular-nums">{money(r.totals.profit)}</td><td className="text-right"><Button variant="secondary" onClick={() => open(r.id)} data-testid={`ceo-rep-open-${r.reference}`}>{t('rep.open')}</Button></td></tr>)}</tbody></table></div>}
                {list.data && list.data.meta.last_page > 1 && <div className="mt-2 flex gap-2"><Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>‹</Button><span className="text-sm">{page} / {list.data.meta.last_page}</span><Button variant="secondary" disabled={page >= list.data.meta.last_page} onClick={() => setPage(page + 1)}>›</Button></div>}
            </Card>
            {notes.data && notes.data.data.items.length > 0 && <Card title={`${t('crep.notes')} (${notes.data.data.unread})`} actions={notes.data.data.unread > 0 ? <Button variant="secondary" onClick={read}>{t('crep.markRead')}</Button> : undefined}>
                <ul className="text-sm" data-testid="ceo-rep-notes">{notes.data.data.items.slice(0, 10).map((n) => <li key={n.id} className={`border-t border-border py-1 first:border-0 ${n.read ? 'text-muted' : ''}`}>{t(k(`crep.n.${n.type}`))} {n.meta?.reference ?? ''}</li>)}</ul></Card>}
        </>
    );
}

function Review({ id, back }: { id: string; back: () => void }) {
    const { t, locale, toast } = useApp();
    const q = useFetch<{ data: Detail }>(`/ceo/monthly-reports/${id}`, [id]);
    const [d, setD] = useState<Detail | null>(null);
    const [edits, setEdits] = useState<Edits>({}); const [reason, setReason] = useState(''); const [comment, setComment] = useState('');
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(''); const [showOrig, setShowOrig] = useState(false);
    useEffect(() => { if (q.data) setD(q.data.data); }, [q.data]);
    const dirty = Object.keys(edits).length > 0;
    useEffect(() => { const h = (e: BeforeUnloadEvent) => { if (dirty) e.preventDefault(); }; window.addEventListener('beforeunload', h); return () => window.removeEventListener('beforeunload', h); }, [dirty]);
    const call = async (name: string, path: string, body?: object, msg?: string) => {
        setBusy(name); setErr('');
        try { const r = await api<{ data: Detail }>('POST', `/ceo/monthly-reports/${id}/${path}`, body); setD(r.data); setEdits({}); setReason(''); setComment(''); if (msg) toast('success', msg); }
        catch (e) { setErr(apiFail(e, t('rep.err.generic'))); } finally { setBusy(''); }
    };
    if (q.error && !d) return <Card><ErrorState onRetry={q.reload} title={t('edu.loadError')} /></Card>;
    if (!d) return <Skeleton className="h-64" />;
    const grid = showOrig && d.original ? { ...d, data: d.original.data } : d;
    return (
        <div className="space-y-4" data-testid="ceo-rep-review">
            <Card>
                <div className="flex flex-wrap items-center gap-3">
                    <Button variant="secondary" onClick={() => { if (!dirty || window.confirm(t('rep.unsaved'))) back(); }}>‹ {t('rep.back')}</Button>
                    <div><p className="font-semibold">{d.reference} — {d.branch?.name}</p><p className="text-xs text-muted">{monthName(d.month, locale)} {d.year} · {d.responsible} · {t('rep.version')} {d.template_version}{d.revision > 0 ? ` · R${d.revision}` : ''}</p></div>
                    <StatusChip s={d.status} />
                </div>
                <div className="mt-3 flex flex-wrap gap-2">
                    {d.status === 'submitted' && <Button variant="secondary" loading={busy === 'review'} onClick={() => call('review', 'review')} data-testid="ceo-start-review">{t('crep.startReview')}</Button>}
                    {d.can.approve && <Button loading={busy === 'approve'} disabled={dirty} onClick={() => call('approve', 'approve', undefined, t('crep.approved'))} data-testid="ceo-approve">{t('crep.approve')}</Button>}
                    {d.status === 'approved' && d.can.revise && <Button variant="secondary" loading={busy === 'archive'} onClick={() => call('archive', 'archive')}>{t('crep.archive')}</Button>}
                    <Button variant="secondary" onClick={() => window.open(docUrl(true, d.id, 'pdf'), '_blank')} data-testid="ceo-pdf">{t('rep.pdf')}</Button>
                    <Button variant="secondary" onClick={() => window.open(docUrl(true, d.id, 'print'), '_blank')}>{t('rep.print')}</Button>
                    {d.original && d.revision > 0 && <Button variant="secondary" onClick={() => window.open(docUrl(true, d.id, 'pdf', 'original'), '_blank')}>{t('crep.originalPdf')}</Button>}
                    {d.original && d.revision > 0 && <Button variant="secondary" onClick={() => setShowOrig(!showOrig)} data-testid="ceo-toggle-original">{showOrig ? t('crep.showCurrent') : t('crep.showOriginal')}</Button>}
                </div>
                {d.original && <p className="mt-2 text-xs text-muted">{t('crep.snapshot')}: {new Date(d.original.submitted_at).toLocaleString(locale === 'bn' ? 'bn-BD' : 'en-GB', { timeZone: 'Asia/Dhaka' })} · SHA-256 {String((d.original as unknown as { sha256?: string }).sha256 ?? '').slice(0, 12)}…</p>}
                {err && <p className="mt-2 text-sm text-danger" role="alert" data-testid="ceo-rep-error">{err}</p>}
            </Card>
            <ReportGrid d={grid} edits={edits} editable={d.can.revise && !showOrig} canRows={false} onEdit={(p, v) => setEdits({ ...edits, [p]: v })} />
            <DeclarationList d={d} ticked={[]} />
            {d.can.revise && !showOrig && <Card title={t('crep.correct')}>
                <p className="mb-2 text-sm text-muted">{t('crep.correctNote')}</p>
                <TextInput value={reason} onChange={(e) => setReason(e.target.value)} placeholder={t('crep.reason')} data-testid="ceo-reason" />
                <div className="mt-2"><Button loading={busy === 'revise'} disabled={!dirty || reason.trim().length < 5} onClick={() => call('revise', 'revise', { reason, ops: opsFrom(d, edits, true) }, t('crep.corrected'))} data-testid="ceo-revise">{t('crep.saveCorrection')}</Button></div>
            </Card>}
            {d.revisions.length > 0 && <Card title={t('crep.revisions')}><ul className="text-sm" data-testid="ceo-revisions">{d.revisions.map((v) => <li key={v.revision} className="border-t border-border py-1 first:border-0"><b>R{v.revision}</b> · {v.by} · {v.reason}
                <ul className="ml-4 text-xs text-muted">{v.changes.map((c, i) => <li key={i}>{c.path}: {String(c.old ?? '—')} → {String(c.new ?? '—')}</li>)}</ul></li>)}</ul></Card>}
            <Card title={t('crep.comments')}>
                <ul className="text-sm" data-testid="ceo-comments">{d.comments.map((c, i) => <li key={i} className="border-t border-border py-1 first:border-0">{c.by}: {c.body}</li>)}</ul>
                {d.can.revise && <div className="mt-2 flex gap-2"><TextArea rows={2} value={comment} onChange={(e) => setComment(e.target.value)} placeholder={t('crep.commentHint')} /><Button variant="secondary" disabled={!comment.trim()} loading={busy === 'comment'} onClick={() => call('comment', 'comment', { body: comment })}>{t('crep.addComment')}</Button></div>}
            </Card>
            {d.events.length > 0 && <Card title={t('rep.history')}><ul className="text-sm">{d.events.map((e, i) => <li key={i} className="border-t border-border py-1 first:border-0">{new Date(e.at).toLocaleString(locale === 'bn' ? 'bn-BD' : 'en-GB', { timeZone: 'Asia/Dhaka' })} — {t(k(`rep.ev.${e.action}`))} {e.by ? `· ${e.by}` : ''}</li>)}</ul></Card>}
        </div>
    );
}
