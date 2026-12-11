import { EmptyState, ErrorState, Skeleton } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, StatusBadge, TextArea, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import type { MessageKey } from '@/i18n';
import { useState } from 'react';
import { apiFail } from './kit';
import { Frame, todayStr } from './StaffPages';

const k = (s: string) => s as MessageKey;
const fmt = (v: string | null) => (v === null ? '—' : Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));

type Rec = { id: string; kind: string; title: string; details: string | null; staff: { id: string; name: string } | null; date: string | null; period: string | null; amount: string | null; quantity: number | null; extra: string | null; status: string; note: string | null; created_at: string };
type StaffOpt = { id: string; name: string; name_bn: string | null; status: string };
type Listing = { rows: Rec[]; staff: StaffOpt[]; total?: string };

const STATUSES: Record<string, string[]> = { assignment: ['open', 'done', 'cancelled'], complaint: ['received', 'in_progress', 'resolved'], asset: ['in_use', 'stored', 'damaged', 'disposed'] };
const tone = (s: string) => (['done', 'resolved'].includes(s) ? 'success' : ['cancelled', 'disposed'].includes(s) ? 'neutral' : ['damaged'].includes(s) ? 'danger' : 'warning') as 'success' | 'neutral' | 'danger' | 'warning';

// ============================================================ assignments / complaints / assets (one shape, three screens)

function Records({ kind, co, br }: { kind: 'assignment' | 'complaint' | 'asset'; co: string; br: string }) {
    const { t, toast } = useApp();
    const q = `?company=${co}&branch=${br}`;
    const list = useFetch<{ data: Listing }>(`/education/office/${kind}${q}`, [co, br, kind]);
    const blank = { title: '', details: '', staff: '', date: '', extra: '', quantity: '1' };
    const [f, setF] = useState(blank);
    const [notes, setNotes] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const T = (key: string) => t(k(`off.${key}`));
    const add = async () => {
        setBusy(true);
        try {
            await api('POST', `/education/office/${kind}${q}`, { company: co, branch: br, title: f.title, details: f.details || null, staff: f.staff || null, date: f.date || null, extra: f.extra || null, quantity: kind === 'asset' ? Number(f.quantity) : null });
            setF(blank); list.reload();
        } catch (e) { toast('error', apiFail(e, t('off.err'))); } finally { setBusy(false); }
    };
    const change = async (id: string, body: Record<string, unknown>) => {
        try { await api('PUT', `/education/office/${kind}/${id}`, body); list.reload(); } catch (e) { toast('error', apiFail(e, t('off.err'))); }
    };
    if (list.error && !list.data) return <ErrorState onRetry={list.reload} />;
    if (!list.data) return <Skeleton className="h-32" />;
    const { rows, staff } = list.data.data;
    const ok = f.title.trim() !== '' && (kind !== 'assignment' || f.staff !== '');
    const code = kind === 'assignment' ? 'as' : kind === 'complaint' ? 'cp' : 'at';
    return (
        <>
            <Card>
                <div className="flex flex-wrap items-end gap-3">
                    <Field label={t('off.title')} id="of-title"><TextInput id="of-title" value={f.title} onChange={(e) => setF({ ...f, title: e.target.value })} data-testid="of-title" /></Field>
                    {kind === 'assignment' && <Field label={T('as.to')} id="of-staff"><SelectInput id="of-staff" value={f.staff} onChange={(e) => setF({ ...f, staff: e.target.value })} data-testid="of-staff"><option value="">{T('as.pick')}</option>{staff.filter((s) => s.status === 'active').map((s) => <option key={s.id} value={s.id}>{s.name_bn || s.name}</option>)}</SelectInput></Field>}
                    {kind === 'assignment' && <Field label={T('as.due')} id="of-date"><TextInput id="of-date" type="date" value={f.date} onChange={(e) => setF({ ...f, date: e.target.value })} /></Field>}
                    {kind === 'complaint' && <Field label={T('cp.from')} id="of-extra"><TextInput id="of-extra" value={f.extra} onChange={(e) => setF({ ...f, extra: e.target.value })} /></Field>}
                    {kind === 'asset' && <Field label={T('at.qty')} id="of-qty"><TextInput id="of-qty" inputMode="numeric" className="text-right" value={f.quantity} onChange={(e) => setF({ ...f, quantity: e.target.value })} data-testid="of-qty" /></Field>}
                    {kind === 'asset' && <Field label={T('at.place')} id="of-extra"><TextInput id="of-extra" value={f.extra} onChange={(e) => setF({ ...f, extra: e.target.value })} /></Field>}
                    <Field label={t('off.details')} id="of-details"><TextInput id="of-details" value={f.details} onChange={(e) => setF({ ...f, details: e.target.value })} /></Field>
                    <Button loading={busy} disabled={!ok} onClick={add} data-testid="of-add">{T(`${code}.add`)}</Button>
                </div>
            </Card>
            {rows.length === 0 ? <EmptyState title={t('off.empty')} /> : (
                <Card flush><div className="overflow-x-auto"><table className="w-full text-sm" data-testid="of-table"><tbody>{rows.map((r) => (
                    <tr key={r.id} className="border-t border-border first:border-0 align-top" data-testid={`of-row-${r.title}`}>
                        <td className="px-3 py-2"><div className="font-medium">{r.title}</div>{r.details && <div className="text-xs text-muted">{r.details}</div>}</td>
                        <td className="px-3 py-2 text-xs text-muted">
                            {r.staff && <div>{r.staff.name}</div>}
                            {kind === 'assignment' && r.date && <div>{T('as.due')}: {r.date}</div>}
                            {kind === 'complaint' && <div>{[r.date, r.extra].filter(Boolean).join(' · ')}</div>}
                            {kind === 'asset' && <div>{T('at.qty')}: {r.quantity}{r.extra ? ` · ${r.extra}` : ''}</div>}
                        </td>
                        <td className="px-3 py-2"><StatusBadge tone={tone(r.status)}>{t(k(`off.st.${r.status}`))}</StatusBadge></td>
                        <td className="whitespace-nowrap px-3 py-2 text-right">
                            {kind === 'complaint' && r.status !== 'resolved' && <TextInput aria-label={T('cp.solution')} placeholder={T('cp.solution')} className="!mb-1 !h-8" value={notes[r.id] ?? ''} onChange={(e) => setNotes((n) => ({ ...n, [r.id]: e.target.value }))} />}
                            {kind === 'complaint' && r.status === 'resolved' && r.note && <div className="mb-1 text-xs text-muted">{r.note}</div>}
                            <SelectInput aria-label={t('off.status')} className="!h-8" value={r.status} onChange={(e) => change(r.id, { status: e.target.value, ...(kind === 'complaint' && e.target.value === 'resolved' ? { note: notes[r.id] ?? r.note } : {}) })}>
                                {STATUSES[kind].map((s) => <option key={s} value={s}>{t(k(`off.st.${s}`))}</option>)}
                            </SelectInput>
                        </td>
                    </tr>
                ))}</tbody></table></div></Card>
            )}
        </>
    );
}

function RecordsPage({ kind, code, test }: { kind: 'assignment' | 'complaint' | 'asset'; code: string; test: string }) {
    const { t } = useApp();
    return <Frame test={test} title={t(k(`off.${code}.title`))} sub={t(k(`off.${code}.sub`))}>{({ co, br }) => <Records kind={kind} co={co} br={br} />}</Frame>;
}
export const AssignmentsPage = () => <RecordsPage kind="assignment" code="as" test="off-assign" />;
export const ComplaintsPage = () => <RecordsPage kind="complaint" code="cp" test="off-complaints" />;
export const AssetsPage = () => <RecordsPage kind="asset" code="at" test="off-assets" />;

// ============================================================ monthly budget (a plan, never an accounting entry)

function Budget({ co, br }: { co: string; br: string }) {
    const { t, toast } = useApp();
    const [month, setMonth] = useState(todayStr().slice(0, 7));
    const q = `?company=${co}&branch=${br}&period=${month}`;
    const list = useFetch<{ data: Listing }>(`/education/office/budget${q}`, [co, br, month]);
    const [f, setF] = useState({ title: '', amount: '' });
    const [busy, setBusy] = useState(false);
    const add = async () => {
        setBusy(true);
        try { await api('POST', `/education/office/budget?company=${co}&branch=${br}`, { company: co, branch: br, title: f.title, amount: f.amount, period: month }); setF({ title: '', amount: '' }); list.reload(); }
        catch (e) { toast('error', apiFail(e, t('off.err'))); } finally { setBusy(false); }
    };
    const remove = async (id: string) => { try { await api('DELETE', `/education/office/budget/${id}`); list.reload(); } catch (e) { toast('error', apiFail(e, t('off.err'))); } };
    return (
        <>
            <Card><div className="flex flex-wrap items-end gap-3">
                <Field label={t('off.bg.month')} id="bg-month"><TextInput id="bg-month" type="month" value={month} onChange={(e) => e.target.value && setMonth(e.target.value)} data-testid="bg-month" /></Field>
                <Field label={t('off.bg.item')} id="bg-item"><TextInput id="bg-item" value={f.title} onChange={(e) => setF({ ...f, title: e.target.value })} data-testid="bg-item" /></Field>
                <Field label={t('off.bg.amount')} id="bg-amt"><TextInput id="bg-amt" inputMode="decimal" className="text-right" value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} data-testid="bg-amount" /></Field>
                <Button loading={busy} disabled={!f.title.trim() || !f.amount.trim()} onClick={add} data-testid="bg-add">{t('off.bg.add')}</Button>
            </div></Card>
            {list.error && !list.data ? <ErrorState onRetry={list.reload} /> : !list.data ? <Skeleton className="h-24" /> : list.data.data.rows.length === 0 ? <EmptyState title={t('off.empty')} /> : (
                <Card flush><table className="w-full text-sm" data-testid="bg-table"><tbody>
                    {list.data.data.rows.map((r) => <tr key={r.id} className="border-t border-border first:border-0"><td className="px-3 py-2">{r.title}</td><td className="px-3 py-2 text-right tabular-nums">{fmt(r.amount)}</td><td className="px-3 py-2 text-right"><Button variant="secondary" className="!h-8" onClick={() => remove(r.id)}>{t('off.bg.remove')}</Button></td></tr>)}
                    <tr className="border-t border-border font-semibold"><td className="px-3 py-2">{t('off.bg.total')}</td><td className="px-3 py-2 text-right tabular-nums" data-testid="bg-total">{fmt(list.data.data.total ?? null)}</td><td /></tr>
                </tbody></table></Card>
            )}
        </>
    );
}
export function BudgetPage() {
    const { t } = useApp();
    return <Frame test="off-budget" title={t('off.bg.title')} sub={t('off.bg.sub')}>{({ co, br }) => <Budget co={co} br={br} />}</Frame>;
}

// ============================================================ manager reads the daily reports

type Reports = { date: string; rows: Rec[]; not_submitted: string[] };

function DailyReports({ co, br }: { co: string; br: string }) {
    const { t } = useApp();
    const [date, setDate] = useState(todayStr());
    const d = useFetch<{ data: Reports }>(`/education/office-reports?company=${co}&branch=${br}&date=${date}`, [co, br, date]);
    return (
        <>
            <Card><Field label={t('off.date')} id="dr-date"><TextInput id="dr-date" type="date" value={date} onChange={(e) => e.target.value && setDate(e.target.value)} data-testid="dr-date" /></Field></Card>
            {d.error && !d.data ? <ErrorState onRetry={d.reload} /> : !d.data ? <Skeleton className="h-24" /> : (
                <>
                    {d.data.data.rows.length === 0 ? <EmptyState title={t('off.dr.none')} /> : d.data.data.rows.map((r) => (
                        <Card key={r.id} title={r.staff?.name ?? ''}><p className="whitespace-pre-wrap text-sm" data-testid="dr-report">{r.details}</p></Card>
                    ))}
                    {d.data.data.not_submitted.length > 0 && <Card title={t('off.dr.missing')}><p className="text-sm text-muted" data-testid="dr-missing">{d.data.data.not_submitted.join(', ')}</p></Card>}
                </>
            )}
        </>
    );
}
export function DailyReportsPage() {
    const { t } = useApp();
    return <Frame test="off-daily" title={t('off.dr.title')} sub={t('off.dr.sub')}>{({ co, br }) => <DailyReports co={co} br={br} />}</Frame>;
}

// ============================================================ staff: my work + my daily report

type Mine = { assignments: Rec[]; report: Rec | null; recent: Rec[]; today: string };

export function MyWorkPage() {
    const { t, toast } = useApp();
    const d = useFetch<{ data: Mine }>('/education/my-work', []);
    const [text, setText] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    if (d.error && !d.data) return <ErrorState onRetry={d.reload} title={t('off.mw.noStaff')} />;
    if (!d.data) return <Skeleton className="h-40" />;
    const m = d.data.data;
    const body = text ?? m.report?.details ?? '';
    const send = async () => {
        setBusy(true);
        try { await api('POST', '/education/my-work/report', { details: body }); toast('success', t('off.mw.saved')); setText(null); d.reload(); }
        catch (e) { toast('error', apiFail(e, t('off.err'))); } finally { setBusy(false); }
    };
    const done = async (id: string) => { try { await api('POST', `/education/my-work/assignments/${id}/done`, {}); d.reload(); } catch (e) { toast('error', apiFail(e, t('off.err'))); } };
    return (
        <div className="ceo-glass space-y-4" data-testid="off-mywork">
            <PageHeader title={t('off.mw.title')} description={t('off.mw.sub')} />
            <Card title={t('off.mw.work')}>
                {m.assignments.length === 0 ? <p className="text-sm text-muted">{t('off.mw.nowork')}</p> : (
                    <table className="w-full text-sm" data-testid="mw-work"><tbody>{m.assignments.map((a) => (
                        <tr key={a.id} className="border-t border-border first:border-0 align-top">
                            <td className="px-2 py-2"><div className="font-medium">{a.title}</div>{a.details && <div className="text-xs text-muted">{a.details}</div>}</td>
                            <td className="px-2 py-2 text-xs text-muted">{a.date ? `${t('off.as.due')}: ${a.date}` : ''}</td>
                            <td className="px-2 py-2"><StatusBadge tone={tone(a.status)}>{t(k(`off.st.${a.status}`))}</StatusBadge></td>
                            <td className="px-2 py-2 text-right">{a.status === 'open' && <Button variant="secondary" className="!h-8" onClick={() => done(a.id)} data-testid="mw-done">{t('off.act.done')}</Button>}</td>
                        </tr>
                    ))}</tbody></table>
                )}
            </Card>
            <Card title={t('off.mw.report')}>
                <Field label={t('off.mw.write')} id="mw-text"><TextArea id="mw-text" rows={5} value={body} onChange={(e) => setText(e.target.value)} data-testid="mw-text" /></Field>
                <div className="mt-3"><Button loading={busy} disabled={body.trim() === ''} onClick={send} data-testid="mw-send">{t('off.mw.send')}</Button></div>
            </Card>
            {m.recent.length > 0 && <Card title={t('off.mw.recent')}>{m.recent.map((r) => <div key={r.id} className="border-t border-border py-2 first:border-0"><div className="text-xs text-muted">{r.date}</div><p className="whitespace-pre-wrap text-sm">{r.details}</p></div>)}</Card>}
        </div>
    );
}
