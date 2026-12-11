import { ErrorState, Skeleton } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, StatusBadge, TextInput } from '@/components/ui';
import { api, basePath } from '@/lib/api';
import type { MessageKey } from '@/i18n';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { apiFail, CompanyPicker, useEduScope } from './kit';

type Opts = { data: { permissions: Record<string, boolean>; branches: { id: string; name: string }[]; courses: { id: string; name: string }[]; reports: string[] } };
type Cert = { id: string; code: string | null; status: string; pdf_status: string; version: number; issue_date: string | null; name: string | null; course: string | null; duration: string | null; branch: string | null; downloadable: boolean; verify_url: string | null;
    student: { id: string; name: string; code: string } | null; history?: { action: string; by: string | null; note: string | null; created_at: string }[]; corrections?: { id: string; reason: string; status: string; changes: Record<string, string> }[] };
type Elig = { eligible: boolean; reason: string | null; evidence: string[]; missing: string[]; can_confirm_manually: boolean; existing: string | null; needs_english?: string[] };
type Stu = { id: string; code: string; name: string; status: string; course: string | null; eligibility: Elig };
type Paged<T> = { data: T[]; meta: { total: number; page: number; last_page: number } };

const k = (s: string) => s as MessageKey;
const CARDS = ['eligible_students', 'pending', 'draft', 'issued', 'issued_today', 'issued_month', 'reissued', 'revoked'];
const tone = (s: string) => (s === 'issued' ? 'success' : s === 'revoked' ? 'danger' : s === 'draft' || s === 'awaiting_approval' ? 'warning' : 'neutral') as 'success' | 'danger' | 'warning' | 'neutral';
const dl = (path: string) => { window.location.href = `${basePath()}/api/v1/education/certificates${path}`; };

export default function EduCertificatesPage() {
    const { t } = useApp();
    const sc = useEduScope();
    const [sp, setSp] = useSearchParams();
    const tab = sp.get('tab') ?? 'overview';
    const co = sc.company?.id ?? '';
    const opts = useFetch<Opts>(co ? `/education/certificates/options?company=${co}` : null, [co]);
    if (sc.error) return <ErrorState onRetry={sc.reload} title={t('edu.loadError')} />;
    if (!sc.loading && !sc.company) return <Card><p className="text-sm text-muted">{t('edu.noWorkspace')}</p></Card>;
    const can = opts.data?.data.permissions ?? {};
    const tabs: [string, boolean][] = [['overview', true], ['generate', !!can.draft], ['bulk', !!can.bulk], ['history', true], ['verify', true], ['reports', !!can.reports], ['settings', !!can.template || !!can.numbering]];
    return (
        <div className="ceo-glass space-y-4" data-testid="cert-page">
            <PageHeader title={t('cert.title')} description={t('cert.sub')} />
            <div className="ov-bar"><div className="ov-bar-row">
                <CompanyPicker companies={sc.companies} value={co} onChange={sc.setCompany} />
                <div className="flex flex-wrap gap-2" role="tablist">{tabs.filter(([, ok]) => ok).map(([key]) => <Button key={key} variant={tab === key ? 'primary' : 'secondary'} role="tab" aria-selected={tab === key} onClick={() => setSp({ tab: key })} data-testid={`cert-tab-${key}`}>{t(k(`cert.tab.${key}`))}</Button>)}</div>
            </div></div>
            {opts.error && !opts.data && <Card><ErrorState onRetry={opts.reload} title={t('edu.loadError')} /></Card>}
            {!opts.data && !opts.error && <Skeleton className="h-40" />}
            {opts.data && tab === 'overview' && <Overview co={co} can={can} go={(x) => setSp({ tab: x })} />}
            {opts.data && tab === 'generate' && <Generate co={co} opts={opts.data} can={can} initial={sp.get('student')} />}
            {opts.data && tab === 'bulk' && <Bulk co={co} opts={opts.data} />}
            {opts.data && tab === 'history' && <History co={co} can={can} />}
            {opts.data && tab === 'verify' && <Verify co={co} />}
            {opts.data && tab === 'reports' && <Reports co={co} opts={opts.data} />}
            {opts.data && tab === 'settings' && <Settings co={co} can={can} />}
        </div>
    );
}

function Overview({ co, can, go }: { co: string; can: Record<string, boolean>; go: (t: string) => void }) {
    const { t } = useApp();
    const d = useFetch<{ data: Record<string, number> }>(`/education/certificates/overview?company=${co}`, [co]);
    if (d.error && !d.data) return <Card><ErrorState onRetry={d.reload} title={t('edu.loadError')} /></Card>;
    if (!d.data) return <Skeleton className="h-32" />;
    return (
        <>
            <div className="grid grid-cols-2 gap-3 md:grid-cols-4">{CARDS.map((c) => <Card key={c}><p className="text-xs text-muted">{t(k(`cert.c.${c}`))}</p><p className="text-2xl font-semibold" data-testid={`cert-card-${c}`}>{d.data!.data[c]}</p></Card>)}</div>
            <div className="flex flex-wrap gap-2">
                {can.draft && <Button onClick={() => go('generate')} data-testid="cert-quick-generate">{t('cert.a.generate')}</Button>}
                {can.bulk && <Button variant="secondary" onClick={() => go('bulk')}>{t('cert.a.bulk')}</Button>}
                <Button variant="secondary" onClick={() => go('history')}>{t('cert.a.history')}</Button>
                <Button variant="secondary" onClick={() => go('verify')}>{t('cert.a.verify')}</Button>
            </div>
        </>
    );
}

function Generate({ co, opts, can, initial }: { co: string; opts: Opts; can: Record<string, boolean>; initial: string | null }) {
    const { t, toast } = useApp();
    const [q, setQ] = useState(''); const [branch, setBranch] = useState(''); const [course, setCourse] = useState('');
    const qs = `company=${co}&q=${encodeURIComponent(q)}&branch=${branch}&course=${course}`;
    const list = useFetch<Paged<Stu>>(`/education/certificates/students?${qs}`, [qs]);
    const [sel, setSel] = useState<Stu | null>(null); const [en, setEn] = useState<Record<string, string>>({});
    const [cert, setCert] = useState<Cert | null>(null);
    const [busy, setBusy] = useState(false); const [err, setErr] = useState('');
    const [confirm, setConfirm] = useState(false); const [note, setNote] = useState('');
    useEffect(() => { if (initial) setQ(initial); }, [initial]);
    const run = async (fn: () => Promise<Cert | void>) => { setBusy(true); setErr(''); try { const r = await fn(); if (r) setCert(r); } catch (e) { setErr(apiFail(e, t('cert.err.generic'))); } finally { setBusy(false); } };
    const draft = () => run(async () => (await api<{ data: Cert }>('POST', '/education/certificates', { student: sel!.id, confirm_completion: confirm, note, english: en })).data);
    const act = (a: string) => run(async () => { const r = await api<{ data: Cert }>('POST', `/education/certificates/${cert!.id}/${a}`, {}); if (a === 'issue') toast('success', t('cert.issued')); return r.data; });
    if (cert) {
        return (
            <Card>
                <div className="mb-3 flex flex-wrap items-center gap-2"><StatusBadge tone={tone(cert.status)}>{t(k(`cert.s.${cert.status}`))}</StatusBadge><span className="text-sm">{cert.name} — {cert.course} ({cert.duration})</span>{cert.code && <b data-testid="cert-code">{cert.code}</b>}</div>
                {err && <p className="mb-2 text-sm text-danger" role="alert">{err}</p>}
                {cert.status !== 'issued' && <iframe title="preview" className="h-[480px] w-full rounded border border-border" src={`${basePath()}/api/v1/education/certificates/${cert.id}/preview`} data-testid="cert-preview" />}
                <div className="mt-3 flex flex-wrap gap-2">
                    {cert.status === 'draft' && can.issue && <Button loading={busy} onClick={() => act('issue')} data-testid="cert-issue">{t('cert.a.issue')}</Button>}
                    {cert.status === 'draft' && <Button variant="secondary" onClick={() => act('submit')}>{t('cert.a.submit')}</Button>}
                    {cert.status === 'awaiting_approval' && can.approve && <Button variant="secondary" onClick={() => act('approve')}>{t('cert.a.approve')}</Button>}
                    {cert.status === 'awaiting_approval' && can.issue && <Button loading={busy} onClick={() => act('issue')}>{t('cert.a.issue')}</Button>}
                    {cert.status === 'issued' && can.download && <><Button onClick={() => dl(`/${cert.id}/download`)} data-testid="cert-download">{t('cert.a.download')}</Button><Button variant="secondary" onClick={() => window.open(`${basePath()}/api/v1/education/certificates/${cert.id}/download?print=1`, '_blank')}>{t('cert.a.print')}</Button></>}
                    {(cert.status === 'draft' || cert.status === 'awaiting_approval') && <Button variant="secondary" onClick={() => run(async () => { await api('POST', `/education/certificates/${cert.id}/discard`, {}); setCert(null); setSel(null); })}>{t('cert.a.discard')}</Button>}
                    <Button variant="secondary" onClick={() => { setCert(null); setSel(null); }}>{t('cert.a.another')}</Button>
                </div>
            </Card>
        );
    }
    return (
        <Card>
            <div className="mb-3 grid gap-2 md:grid-cols-4">
                <TextInput placeholder={t('cert.search')} value={q} onChange={(e) => setQ(e.target.value)} data-testid="cert-search" />
                <SelectInput value={branch} onChange={(e) => setBranch(e.target.value)}><option value="">{t('cert.allBranches')}</option>{opts.data.branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</SelectInput>
                <SelectInput value={course} onChange={(e) => setCourse(e.target.value)}><option value="">{t('cert.allCourses')}</option>{opts.data.courses.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</SelectInput>
            </div>
            {list.error && !list.data && <ErrorState onRetry={list.reload} title={t('edu.loadError')} />}
            {!list.data && !list.error && <Skeleton className="h-24" />}
            {list.data && list.data.data.length === 0 && <p className="text-sm text-muted">{t('cert.none')}</p>}
            {list.data && list.data.data.length > 0 && <div className="overflow-x-auto"><table className="w-full text-sm"><thead><tr className="text-left text-muted"><th>{t('cert.f.student')}</th><th>{t('cert.f.course')}</th><th>{t('cert.f.eligibility')}</th><th /></tr></thead><tbody>
                {list.data.data.map((s) => <tr key={s.id} className={`border-t border-border ${sel?.id === s.id ? 'bg-surface-2' : ''}`}><td className="py-1">{s.name} <span className="text-muted">{s.code}</span></td><td>{s.course}</td>
                    <td>{s.eligibility.eligible ? <StatusBadge tone="success">{t('cert.eligible')}</StatusBadge> : <StatusBadge tone="warning">{t(k(`cert.r.${s.eligibility.reason}`))}</StatusBadge>}
                        {s.eligibility.missing.length > 0 && <Link className="ml-2 text-link hover:underline" to={`/education/students/${s.id}`}>{t('cert.fixProfile')}: {s.eligibility.missing.join(', ')}</Link>}</td>
                    <td className="text-right"><Button variant="secondary" disabled={!!s.eligibility.existing || (!s.eligibility.eligible && !s.eligibility.can_confirm_manually)} onClick={() => { setSel(s); setConfirm(false); setNote(''); setEn({}); }} data-testid={`cert-pick-${s.code}`}>{t('cert.a.select')}</Button></td></tr>)}
            </tbody></table></div>}
            {sel && <div className="mt-4 space-y-2 rounded border border-border p-3">
                <p className="text-sm font-medium">{sel.name} — {sel.course}</p>
                {!sel.eligibility.eligible && <><label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={confirm} onChange={(e) => setConfirm(e.target.checked)} data-testid="cert-confirm" />{t('cert.confirmCompletion')}</label>
                    <TextInput placeholder={t('cert.confirmNote')} value={note} onChange={(e) => setNote(e.target.value)} /></>}
                {(sel.eligibility.needs_english ?? []).length > 0 && <div className="space-y-2" data-testid="cert-english"><p className="text-sm text-muted">{t('cert.needEnglish')}</p>
                    {(sel.eligibility.needs_english ?? []).map((f) => <Field key={f} id={`cert-en-${f}`} label={t(k(`cert.en.${f}`))}><TextInput value={en[f] ?? ''} onChange={(e) => setEn({ ...en, [f]: e.target.value })} id={`cert-en-${f}`} data-testid={`cert-en-${f}`} /></Field>)}</div>}
                {err && <p className="text-sm text-danger" role="alert">{err}</p>}
                <Button loading={busy} disabled={(!sel.eligibility.eligible && !(confirm && note.trim())) || (sel.eligibility.needs_english ?? []).some((f) => !(en[f] ?? '').trim())} onClick={draft} data-testid="cert-generate">{t('cert.a.generate')}</Button>
            </div>}
        </Card>
    );
}

function Bulk({ co, opts }: { co: string; opts: Opts }) {
    const { t } = useApp();
    const [branch, setBranch] = useState(''); const [course, setCourse] = useState('');
    const qs = `company=${co}&branch=${branch}&course=${course}&only_eligible=1&per_page=100`;
    const list = useFetch<Paged<Stu>>(`/education/certificates/students?${qs}`, [qs]);
    const [pick, setPick] = useState<string[]>([]); const [res, setRes] = useState<{ student: string; result: string; certificate?: string; code?: string; error?: string }[] | null>(null);
    const [busy, setBusy] = useState(false); const [err, setErr] = useState('');
    const names = new Map((list.data?.data ?? []).map((s) => [s.id, s.name]));
    const run = async () => { setBusy(true); setErr(''); try { setRes((await api<{ data: typeof res }>('POST', '/education/certificates/bulk', { company: co, students: pick })).data); list.reload(); } catch (e) { setErr(apiFail(e, t('cert.err.generic'))); } finally { setBusy(false); } };
    const post = async (format: 'zip' | 'pdf') => {
        const ids = (res ?? []).filter((r) => r.certificate).map((r) => r.certificate!);
        const form = document.createElement('form'); form.method = 'POST'; form.action = `${basePath()}/api/v1/education/certificates/bulk/download?company=${co}`;
        const tok = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/); void tok;
        try {
            const r = await fetch(form.action, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: '*/*', 'X-XSRF-TOKEN': decodeURIComponent(tok?.[1] ?? '') }, body: JSON.stringify({ certificates: ids, format }) });
            if (!r.ok) throw new Error(String(r.status));
            const a = document.createElement('a'); a.href = URL.createObjectURL(await r.blob()); a.download = `certificates.${format}`; a.click(); URL.revokeObjectURL(a.href);
        } catch { setErr(t('cert.err.download')); }
    };
    return (
        <Card>
            <div className="mb-3 grid gap-2 md:grid-cols-3">
                <SelectInput value={branch} onChange={(e) => setBranch(e.target.value)}><option value="">{t('cert.allBranches')}</option>{opts.data.branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</SelectInput>
                <SelectInput value={course} onChange={(e) => setCourse(e.target.value)}><option value="">{t('cert.allCourses')}</option>{opts.data.courses.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</SelectInput>
            </div>
            {!list.data && <Skeleton className="h-24" />}
            {list.data && list.data.data.length === 0 && <p className="text-sm text-muted">{t('cert.none')}</p>}
            {list.data && list.data.data.length > 0 && <><label className="mb-2 flex items-center gap-2 text-sm"><input type="checkbox" checked={pick.length === list.data.data.length} onChange={(e) => setPick(e.target.checked ? list.data!.data.map((s) => s.id) : [])} />{t('cert.selectAll')}</label>
                <ul className="max-h-72 overflow-auto text-sm">{list.data.data.map((s) => <li key={s.id}><label className="flex items-center gap-2 py-0.5"><input type="checkbox" checked={pick.includes(s.id)} onChange={(e) => setPick(e.target.checked ? [...pick, s.id] : pick.filter((x) => x !== s.id))} />{s.name} <span className="text-muted">{s.code} · {s.course}</span></label></li>)}</ul></>}
            {err && <p className="mt-2 text-sm text-danger" role="alert">{err}</p>}
            <div className="mt-3 flex flex-wrap gap-2"><Button loading={busy} disabled={pick.length === 0} onClick={run} data-testid="cert-bulk-run">{t('cert.a.bulkIssue')} ({pick.length})</Button>
                {res && <><Button variant="secondary" onClick={() => post('zip')}>{t('cert.a.zip')}</Button><Button variant="secondary" onClick={() => post('pdf')}>{t('cert.a.combined')}</Button></>}</div>
            {res && <table className="mt-3 w-full text-sm" data-testid="cert-bulk-result"><tbody>{res.map((r) => <tr key={r.student} className="border-t border-border"><td className="py-1">{names.get(r.student) ?? r.student}</td><td>{t(k(`cert.bulk.${r.result}`))}</td><td>{r.code ?? r.error}</td></tr>)}</tbody></table>}
        </Card>
    );
}

function History({ co, can }: { co: string; can: Record<string, boolean> }) {
    const { t, toast } = useApp();
    const [status, setStatus] = useState(''); const [q, setQ] = useState(''); const [page, setPage] = useState(1);
    const qs = `company=${co}&status=${status}&q=${encodeURIComponent(q)}&page=${page}`;
    const d = useFetch<Paged<Cert>>(`/education/certificates?${qs}`, [qs]);
    const [open, setOpen] = useState<Cert | null>(null); const [reason, setReason] = useState(''); const [fix, setFix] = useState(''); const [err, setErr] = useState('');
    const show = async (id: string) => { setErr(''); setOpen((await api<{ data: Cert }>('GET', `/education/certificates/${id}`)).data); };
    const post = async (path: string, body: object, msg: string) => { setErr(''); try { await api('POST', `/education/certificates/${path}`, body); toast('success', msg); setOpen(null); setReason(''); setFix(''); d.reload(); } catch (e) { setErr(apiFail(e, t('cert.err.generic'))); } };
    return (
        <Card>
            <div className="mb-3 grid gap-2 md:grid-cols-3"><TextInput placeholder={t('cert.search')} value={q} onChange={(e) => { setQ(e.target.value); setPage(1); }} />
                <SelectInput value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}><option value="">{t('cert.allStatus')}</option>{['draft', 'awaiting_approval', 'issued', 'superseded', 'revoked'].map((s) => <option key={s} value={s}>{t(k(`cert.s.${s}`))}</option>)}</SelectInput></div>
            {d.error && !d.data && <ErrorState onRetry={d.reload} title={t('edu.loadError')} />}
            {!d.data && !d.error && <Skeleton className="h-24" />}
            {d.data && d.data.data.length === 0 && <p className="text-sm text-muted">{t('cert.none')}</p>}
            {d.data && d.data.data.length > 0 && <div className="overflow-x-auto"><table className="w-full text-sm" data-testid="cert-history"><thead><tr className="text-left text-muted"><th>{t('cert.f.number')}</th><th>{t('cert.f.student')}</th><th>{t('cert.f.course')}</th><th>{t('cert.f.status')}</th><th>{t('cert.f.date')}</th><th /></tr></thead><tbody>
                {d.data.data.map((c) => <tr key={c.id} className="border-t border-border"><td className="py-1">{c.code ?? '—'}{c.version > 1 && <span className="ml-1 text-muted">v{c.version}</span>}</td><td>{c.name}</td><td>{c.course}</td><td><StatusBadge tone={tone(c.status)}>{t(k(`cert.s.${c.status}`))}</StatusBadge></td><td>{c.issue_date ?? '—'}</td>
                    <td className="text-right"><Button variant="secondary" onClick={() => show(c.id)}>{t('cert.a.open')}</Button></td></tr>)}</tbody></table></div>}
            {d.data && d.data.meta.last_page > 1 && <div className="mt-2 flex gap-2"><Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>‹</Button><span className="text-sm">{page} / {d.data.meta.last_page}</span><Button variant="secondary" disabled={page >= d.data.meta.last_page} onClick={() => setPage(page + 1)}>›</Button></div>}
            {open && <div className="mt-4 space-y-2 rounded border border-border p-3" data-testid="cert-detail">
                <p className="font-medium">{open.code ?? t('cert.s.draft')} — {open.name}</p>
                {open.verify_url && <p className="text-xs text-muted break-all">{open.verify_url}</p>}
                <div className="flex flex-wrap gap-2">
                    {open.downloadable && can.download && <><Button onClick={() => dl(`/${open.id}/download`)}>{t('cert.a.download')}</Button><Button variant="secondary" onClick={() => window.open(`${basePath()}/api/v1/education/certificates/${open.id}/download?print=1`, '_blank')}>{t('cert.a.print')}</Button></>}
                </div>
                {open.status === 'issued' && can.correct && <div className="flex flex-wrap gap-2"><TextInput placeholder={t('cert.fixName')} value={fix} onChange={(e) => setFix(e.target.value)} /><TextInput placeholder={t('cert.reason')} value={reason} onChange={(e) => setReason(e.target.value)} />
                    <Button variant="secondary" disabled={!fix || reason.length < 5} onClick={() => post(`${open.id}/corrections`, { reason, changes: { name: fix } }, t('cert.correctionSent'))}>{t('cert.a.correct')}</Button></div>}
                {open.corrections?.filter((x) => x.status === 'pending').map((x) => can.correct_approve && <div key={x.id} className="flex flex-wrap items-center gap-2 text-sm">{x.reason}: {JSON.stringify(x.changes)}
                    <Button onClick={() => post(`corrections/${x.id}/decide`, { approve: true }, t('cert.correctionApproved'))}>{t('cert.a.approve')}</Button><Button variant="secondary" onClick={() => post(`corrections/${x.id}/decide`, { approve: false }, t('cert.correctionRejected'))}>{t('cert.a.reject')}</Button></div>)}
                {open.status === 'issued' && can.revoke && <div className="flex flex-wrap gap-2"><TextInput placeholder={t('cert.reason')} value={reason} onChange={(e) => setReason(e.target.value)} />
                    <Button variant="secondary" disabled={reason.length < 5} onClick={() => post(`${open.id}/revoke`, { reason }, t('cert.revoked'))} data-testid="cert-revoke">{t('cert.a.revoke')}</Button></div>}
                {err && <p className="text-sm text-danger" role="alert">{err}</p>}
                <ul className="text-xs text-muted">{open.history?.map((h, i) => <li key={i}>{h.created_at.slice(0, 16).replace('T', ' ')} · {h.action} · {h.by ?? ''} {h.note ?? ''}</li>)}</ul>
            </div>}
        </Card>
    );
}

function Verify({ co }: { co: string }) {
    const { t } = useApp();
    const [q, setQ] = useState(''); const [r, setR] = useState<{ found: boolean; certificate?: Cert } | null>(null); const [err, setErr] = useState('');
    const [cam, setCam] = useState(false); const video = useRef<HTMLVideoElement>(null); const stream = useRef<MediaStream | null>(null);
    const check = async (v: string) => { setErr(''); try { setR((await api<{ data: { found: boolean; certificate?: Cert } }>('GET', `/education/certificates/verify?company=${co}&q=${encodeURIComponent(v)}`)).data); } catch (e) { setErr(apiFail(e, t('cert.err.generic'))); } };
    const stop = () => { stream.current?.getTracks().forEach((x) => x.stop()); stream.current = null; setCam(false); };
    useEffect(() => stop, []);
    const scan = async () => {
        const BD = (window as unknown as { BarcodeDetector?: new (o: object) => { detect: (v: HTMLVideoElement) => Promise<{ rawValue: string }[]> } }).BarcodeDetector;
        if (!BD || !navigator.mediaDevices?.getUserMedia) { setErr(t('cert.scan.unsupported')); return; }
        try {
            stream.current = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }); setCam(true);
            await new Promise((x) => setTimeout(x, 50)); if (video.current) { video.current.srcObject = stream.current; await video.current.play(); }
            const det = new BD({ formats: ['qr_code'] });
            const tick = async () => { if (!stream.current || !video.current) return; const f = await det.detect(video.current).catch(() => []); if (f[0]) { stop(); setQ(f[0].rawValue); check(f[0].rawValue); return; } setTimeout(tick, 400); };
            tick();
        } catch { stop(); setErr(t('cert.scan.denied')); }
    };
    return (
        <Card>
            <div className="flex flex-wrap gap-2"><TextInput className="max-w-sm" placeholder={t('cert.verify.ph')} value={q} onChange={(e) => setQ(e.target.value)} data-testid="cert-verify-input" /><Button onClick={() => check(q)} disabled={!q.trim()} data-testid="cert-verify-go">{t('cert.a.verify')}</Button>
                {!cam ? <Button variant="secondary" onClick={scan}>{t('cert.a.scan')}</Button> : <Button variant="secondary" onClick={stop}>{t('cert.a.stopScan')}</Button>}</div>
            {cam && <video ref={video} className="mt-3 max-h-64 rounded" muted playsInline />}
            {err && <p className="mt-2 text-sm text-danger" role="alert">{err}</p>}
            {r && !r.found && <p className="mt-3 text-sm" data-testid="cert-verify-none">{t('cert.verify.none')}</p>}
            {r?.certificate && <div className="mt-3 text-sm" data-testid="cert-verify-found"><StatusBadge tone={tone(r.certificate.status)}>{t(k(`cert.s.${r.certificate.status}`))}</StatusBadge> <b>{r.certificate.code}</b> — {r.certificate.name}, {r.certificate.course} ({r.certificate.duration}), {r.certificate.issue_date}</div>}
        </Card>
    );
}

function Reports({ co, opts }: { co: string; opts: Opts }) {
    const { t } = useApp();
    const [type, setType] = useState('daily'); const [from, setFrom] = useState(''); const [to, setTo] = useState('');
    const qs = `company=${co}&from=${from}&to=${to}`;
    const d = useFetch<{ data: { columns: string[]; rows: (string | number)[][] } }>(`/education/certificates/report/${type}?${qs}`, [type, qs]);
    return (
        <>
            <div className="ov-bar"><div className="ov-bar-row">
                <SelectInput value={type} onChange={(e) => setType(e.target.value)} data-testid="cert-report-type">{opts.data.reports.map((r) => <option key={r} value={r}>{t(k(`cert.rep.${r}`))}</option>)}</SelectInput>
                <TextInput type="date" value={from} onChange={(e) => setFrom(e.target.value)} /><TextInput type="date" value={to} onChange={(e) => setTo(e.target.value)} />
                <Button variant="secondary" onClick={() => { window.location.href = `${basePath()}/api/v1/education/certificates/report/${type}?${qs}&format=csv`; }}>{t('cert.a.csv')}</Button>
                <Button variant="secondary" onClick={() => window.print()}>{t('cert.a.print')}</Button>
            </div></div>
            {d.error && !d.data && <Card><ErrorState onRetry={d.reload} title={t('edu.loadError')} /></Card>}
            <Card flush>{!d.data ? <Skeleton className="h-24" /> : d.data.data.rows.length === 0 ? <p className="p-4 text-sm text-muted">{t('cert.none')}</p> :
                <div className="overflow-x-auto"><table className="w-full text-sm" data-testid="cert-report"><thead><tr className="text-left text-muted">{d.data.data.columns.map((c) => <th key={c}>{c}</th>)}</tr></thead><tbody>
                    {d.data.data.rows.map((r, i) => <tr key={i} className="border-t border-border">{r.map((c, j) => <td key={j} className="py-1 pr-3">{c}</td>)}</tr>)}</tbody></table></div>}</Card>
        </>
    );
}

type Settings = { prefix: string; padding: number; next_number: number; policy: Record<string, boolean>; template: { version: number; locked: boolean; sha256: string; fields: Record<string, { label: string; x: number; y: number; size: number; max_width: number }>; qr: { x: number; y: number; size: number } } };

function Settings({ co, can }: { co: string; can: Record<string, boolean> }) {
    const { t, toast } = useApp();
    const d = useFetch<{ data: Settings }>(`/education/certificates/settings?company=${co}`, [co]);
    const [f, setF] = useState<{ prefix: string; padding: string; policy: Record<string, boolean> } | null>(null); const [err, setErr] = useState('');
    useEffect(() => { if (d.data) setF({ prefix: d.data.data.prefix, padding: String(d.data.data.padding), policy: d.data.data.policy }); }, [d.data]);
    if (d.error && !d.data) return <Card><ErrorState onRetry={d.reload} title={t('edu.loadError')} /></Card>;
    if (!d.data || !f) return <Skeleton className="h-32" />;
    const s = d.data.data;
    const save = async () => { setErr(''); try { await api('PUT', `/education/certificates/settings?company=${co}`, { prefix: f.prefix, padding: Number(f.padding), policy: f.policy }); toast('success', t('cert.saved')); d.reload(); } catch (e) { setErr(apiFail(e, t('cert.err.generic'))); } };
    return (
        <div className="grid gap-4 md:grid-cols-2">
            <Card title={t('cert.set.numbering')}>
                <p className="mb-2 text-sm text-muted">{t('cert.set.next')}: {f.prefix}{String(s.next_number).padStart(Number(f.padding) || 6, '0')}</p>
                <div className="grid grid-cols-2 gap-2"><TextInput value={f.prefix} disabled={!can.numbering} onChange={(e) => setF({ ...f, prefix: e.target.value.toUpperCase() })} /><TextInput type="number" value={f.padding} disabled={!can.numbering} onChange={(e) => setF({ ...f, padding: e.target.value })} /></div>
                {(['require_approval', 'allow_manual_confirmation', 'require_completed_or_pass'] as const).map((p) => <label key={p} className="mt-2 flex items-center gap-2 text-sm"><input type="checkbox" disabled={!can.numbering} checked={!!f.policy[p]} onChange={(e) => setF({ ...f, policy: { ...f.policy, [p]: e.target.checked } })} />{t(k(`cert.pol.${p}`))}</label>)}
                {err && <p className="mt-2 text-sm text-danger" role="alert">{err}</p>}
                {can.numbering && <Button className="mt-3" onClick={save}>{t('cert.a.save')}</Button>}
            </Card>
            <Card title={t('cert.set.template')}>
                <p className="text-sm">{t('cert.set.version')} {s.template.version} · {s.template.locked ? t('cert.set.locked') : ''}</p>
                <p className="break-all text-xs text-muted">SHA-256 {s.template.sha256}</p>
                <table className="mt-2 w-full text-xs"><tbody>{Object.entries(s.template.fields).map(([key, v]) => <tr key={key} className="border-t border-border"><td className="py-1">{v.label}</td><td>x {v.x}</td><td>y {v.y}</td><td>{v.size}pt</td></tr>)}
                    <tr className="border-t border-border"><td className="py-1">QR</td><td>x {s.template.qr.x}</td><td>y {s.template.qr.y}</td><td>{s.template.qr.size}pt</td></tr></tbody></table>
                <p className="mt-2 text-xs text-muted">{t('cert.set.lockedNote')}</p>
            </Card>
        </div>
    );
}
