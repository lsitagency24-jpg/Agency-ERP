import { ConfirmDialog } from '@/components/ConfirmDialog';
import { ErrorState, Skeleton } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useMemo, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { apiFail, CompanyPicker, useEduScope } from './kit';
import { DeclarationList, docUrl, type Detail, type Edits, k, money, monthName, opsFrom, type Op, ReportGrid, StatusChip, type Summary } from './monthlyKit';

type Opts = { data: { branches: { id: string; name: string; name_bn: string | null }[]; year: number; month: number; deadline_day: number | null; template_version: number } };
type Paged = { data: Summary[]; meta: { total: number; page: number; last_page: number } };

export default function EduMonthlyReportPage() {
    const { t } = useApp();
    const sc = useEduScope();
    const [sp, setSp] = useSearchParams();
    const id = sp.get('id');
    const co = sc.company?.id ?? '';
    if (sc.error) return <ErrorState onRetry={sc.reload} title={t('edu.loadError')} />;
    if (!sc.loading && !sc.company) return <Card><p className="text-sm text-muted">{t('edu.noWorkspace')}</p></Card>;
    return (
        <div className="ceo-glass space-y-4" data-testid="rep-page">
            <PageHeader title={t('rep.title')} description={t('rep.sub')} />
            <div className="ov-bar"><div className="ov-bar-row"><CompanyPicker companies={sc.companies} value={co} onChange={(c) => { sc.setCompany(c); setSp({}); }} /></div></div>
            {co && !id && <ReportList co={co} open={(x) => setSp({ id: x })} />}
            {co && id && <Editor key={id} id={id} back={() => setSp({})} />}
        </div>
    );
}

function ReportList({ co, open }: { co: string; open: (id: string) => void }) {
    const { t, locale } = useApp();
    const opts = useFetch<Opts>(`/education/monthly-reports/options?company=${co}`, [co]);
    const list = useFetch<Paged>(`/education/monthly-reports?company=${co}`, [co]);
    const [branch, setBranch] = useState(''); const [year, setYear] = useState(''); const [month, setMonth] = useState('');
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    useEffect(() => { if (opts.data) { setBranch((b) => b || opts.data!.data.branches[0]?.id || ''); setYear((y) => y || String(opts.data!.data.year)); setMonth((m) => m || String(opts.data!.data.month)); } }, [opts.data]);
    const create = async () => {
        setBusy(true); setErr('');
        try { open((await api<{ data: Detail }>('POST', '/education/monthly-reports', { company: co, branch, year: Number(year), month: Number(month) })).data.id); }
        catch (e) { const ex = (e as { data?: { existing?: string } }).data?.existing; if (ex) open(ex); else setErr(apiFail(e, t('rep.err.generic'))); }
        finally { setBusy(false); }
    };
    return (
        <>
            <Card title={t('rep.new')}>
                {opts.error && !opts.data && <ErrorState onRetry={opts.reload} title={t('edu.loadError')} />}
                {!opts.data && !opts.error && <Skeleton className="h-16" />}
                {opts.data && opts.data.data.branches.length === 0 && <p className="text-sm text-muted">{t('rep.noBranch')}</p>}
                {opts.data && opts.data.data.branches.length > 0 && <div className="grid gap-2 md:grid-cols-4">
                    <Field id="rep-branch" label={t('rep.branch')}><SelectInput id="rep-branch" value={branch} onChange={(e) => setBranch(e.target.value)} data-testid="rep-branch">{opts.data.data.branches.map((b) => <option key={b.id} value={b.id}>{locale === 'bn' && b.name_bn ? b.name_bn : b.name}</option>)}</SelectInput></Field>
                    <Field id="rep-month" label={t('rep.month')}><SelectInput id="rep-month" value={month} onChange={(e) => setMonth(e.target.value)} data-testid="rep-month">{Array.from({ length: 12 }, (_, i) => <option key={i} value={i + 1}>{monthName(i + 1, locale)}</option>)}</SelectInput></Field>
                    <Field id="rep-year" label={t('rep.year')}><TextInput id="rep-year" value={year} onChange={(e) => setYear(e.target.value)} data-testid="rep-year" /></Field>
                    <div className="flex items-end"><Button loading={busy} onClick={create} data-testid="rep-create">{t('rep.create')}</Button></div>
                </div>}
                {opts.data?.data.deadline_day && <p className="mt-2 text-xs text-muted">{t('rep.deadlineIs')} {opts.data.data.deadline_day}</p>}
                {err && <p className="mt-2 text-sm text-danger" role="alert">{err}</p>}
            </Card>
            <Card title={t('rep.mine')}>
                {list.error && !list.data && <ErrorState onRetry={list.reload} title={t('edu.loadError')} />}
                {!list.data && !list.error && <Skeleton className="h-24" />}
                {list.data && list.data.data.length === 0 && <p className="text-sm text-muted">{t('rep.none')}</p>}
                {list.data && list.data.data.length > 0 && <div className="overflow-x-auto"><table className="w-full text-sm" data-testid="rep-list"><thead><tr className="text-left text-muted"><th>{t('rep.ref')}</th><th>{t('rep.branch')}</th><th>{t('rep.period')}</th><th>{t('rep.status')}</th><th className="text-right">{t('rep.profit')}</th><th /></tr></thead><tbody>
                    {list.data.data.map((r) => <tr key={r.id} className="border-t border-border"><td className="py-1">{r.reference}</td><td>{r.branch?.name}</td><td>{monthName(r.month, locale)} {r.year}</td><td><StatusChip s={r.status} /></td><td className="text-right tabular-nums">{money(r.totals.profit)}</td><td className="text-right"><Button variant="secondary" onClick={() => open(r.id)}>{t('rep.open')}</Button></td></tr>)}</tbody></table></div>}
            </Card>
        </>
    );
}

function Editor({ id, back }: { id: string; back: () => void }) {
    const { t, locale, toast } = useApp();
    const q = useFetch<{ data: Detail }>(`/education/monthly-reports/${id}`, [id]);
    const [d, setD] = useState<Detail | null>(null);
    const [edits, setEdits] = useState<Edits>({});
    const [err, setErr] = useState(''); const [busy, setBusy] = useState('');
    const [ticked, setTicked] = useState<string[]>([]); const [confirm, setConfirm] = useState(false); const [ack, setAck] = useState(false); const [key, setKey] = useState('');
    useEffect(() => { if (q.data) setD(q.data.data); }, [q.data]);
    const dirty = Object.keys(edits).length > 0;
    useEffect(() => { const h = (e: BeforeUnloadEvent) => { if (dirty) { e.preventDefault(); } }; window.addEventListener('beforeunload', h); return () => window.removeEventListener('beforeunload', h); }, [dirty]);
    const base = `/education/monthly-reports/${id}`;
    const run = async (name: string, fn: () => Promise<void>) => { setBusy(name); setErr(''); try { await fn(); } catch (e) { setErr(apiFail(e, t('rep.err.generic'))); } finally { setBusy(''); } };
    const put = (r: { data: Detail }) => { setD(r.data); setEdits({}); };
    const save = (extra: Op[] = []) => run('save', async () => {
        const ops = [...opsFrom(d!, edits, true), ...extra];
        if (ops.length === 0) return;
        put(await api<{ data: Detail }>('PATCH', `${base}/draft`, { lock_version: d!.lock_version, ops }));
        toast('success', t('rep.saved'));
    });
    const refresh = (overwrite: boolean) => run('refresh', async () => { put(await api<{ data: Detail }>('POST', `${base}/refresh`, { overwrite })); toast('success', t('rep.refreshed')); });
    const submit = () => run('submit', async () => {
        if (dirty) await save();
        const r = await api<{ data: Detail }>('POST', `${base}/submit`, { idempotency_key: key, lock_version: d!.lock_version, acknowledge_unavailable: ack, declarations: ticked });
        put(r); setConfirm(false); toast('success', t('rep.submitted'));
    });
    const pending = useMemo(() => d?.check?.unavailable.length ?? 0, [d]);
    if (q.error && !d) return <Card><ErrorState onRetry={q.reload} title={t('edu.loadError')} /></Card>;
    if (!d) return <Skeleton className="h-64" />;
    const editable = d.can.edit && d.status === 'draft';
    const decl = d.structure.declarations ?? [];
    const allTicked = decl.every((x) => ticked.includes(x.key));
    return (
        <div className="space-y-4" data-testid="rep-editor">
            <Card>
                <div className="flex flex-wrap items-center gap-3">
                    <Button variant="secondary" onClick={() => { if (!dirty || window.confirm(t('rep.unsaved'))) back(); }}>‹ {t('rep.back')}</Button>
                    <div><p className="font-semibold">{d.reference} — {d.branch ? (locale === 'bn' && d.branch.name_bn ? d.branch.name_bn : d.branch.name) : ''}</p>
                        <p className="text-xs text-muted">{monthName(d.month, locale)} {d.year} · {t('rep.version')} {d.template_version}{d.revision > 0 ? ` · R${d.revision}` : ''}</p></div>
                    <StatusChip s={d.status} />
                    {dirty && <span className="text-xs text-warning" data-testid="rep-dirty">{t('rep.unsavedShort')}</span>}
                </div>
                {d.locked && <p className="mt-2 rounded border border-border p-2 text-sm" data-testid="rep-locked">🔒 {t('rep.lockedNote')}</p>}
                <div className="mt-3 flex flex-wrap gap-2">
                    {editable && <Button loading={busy === 'save'} disabled={!dirty} onClick={() => save()} data-testid="rep-save">{t('rep.save')}</Button>}
                    {d.can.refresh && <Button variant="secondary" loading={busy === 'refresh'} onClick={() => { if (!dirty || window.confirm(t('rep.refreshAsk'))) void refresh(false); }} data-testid="rep-refresh">{t('rep.refresh')}</Button>}
                    {d.can.download && <><Button variant="secondary" onClick={() => window.open(docUrl(false, d.id, 'pdf'), '_blank')} data-testid="rep-pdf">{t('rep.pdf')}</Button>
                        <Button variant="secondary" onClick={() => window.open(docUrl(false, d.id, 'print'), '_blank')} data-testid="rep-print">{t('rep.print')}</Button></>}
                    {d.can.submit && pending > 0 && <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={ack} onChange={(e) => setAck(e.target.checked)} data-testid="rep-ack" />{t('rep.ackUnavailable')} ({pending})</label>}
                    {d.can.submit && <Button disabled={(pending > 0 && !ack) || !allTicked} title={allTicked ? undefined : t('rep.decl.needAll')} onClick={() => { setKey(crypto.randomUUID()); setConfirm(true); }} data-testid="rep-submit">{t('rep.submit')}</Button>}
                </div>
                {d.refreshed_at && <p className="mt-2 text-xs text-muted">{t('rep.refreshedAt')}: {new Date(d.refreshed_at).toLocaleString(locale === 'bn' ? 'bn-BD' : 'en-GB', { timeZone: 'Asia/Dhaka' })}</p>}
                {err && <p className="mt-2 text-sm text-danger" role="alert" data-testid="rep-error">{err}</p>}
            </Card>
            {editable && d.check && !d.check.ready && <p className="text-sm text-warning" data-testid="rep-required">{t('rep.requiredLeft')} ({d.check.required_missing.length})</p>}
            {editable && pending > 0 && <p className="text-sm text-muted">{t('rep.unavailableNote')} ({pending})</p>}
            <ReportGrid d={d} edits={edits} editable={editable} canRows={d.can.rows} onEdit={(p, v) => setEdits({ ...edits, [p]: v })}
                onAdd={(s) => void save([{ op: 'add_row', section: s }])} onRemove={(s, r) => void save([{ op: 'remove_row', section: s, row: r }])} />
            <DeclarationList d={d} ticked={ticked} onTick={d.can.submit ? (key, on) => setTicked(on ? [...ticked, key] : ticked.filter((x) => x !== key)) : undefined} />
            {d.events.length > 0 && <Card title={t('rep.history')}><ul className="text-sm" data-testid="rep-events">{d.events.map((e, i) => <li key={i} className="border-t border-border py-1 first:border-0">{new Date(e.at).toLocaleString(locale === 'bn' ? 'bn-BD' : 'en-GB', { timeZone: 'Asia/Dhaka' })} — {t(k(`rep.ev.${e.action}`))} {e.by ? `· ${e.by}` : ''} {e.note ? `· ${e.note}` : ''}</li>)}</ul></Card>}
            <ConfirmDialog open={confirm} title={t('rep.submitTitle')} body={t('rep.submitBody')} confirmLabel={t('rep.submit')} busy={busy === 'submit'} onConfirm={submit} onCancel={() => setConfirm(false)} />
        </div>
    );
}

