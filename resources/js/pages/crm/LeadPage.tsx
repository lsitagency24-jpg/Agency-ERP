import { ErrorState } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, TextArea, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { Dialog } from '../accounts/shared';
import type { MessageKey } from '@/i18n';
import { ReviewPanel } from './extras';
import { apiFail, FollowupDialog, LeadStatusBadge, nm, PriorityBadge, TextDialog, useCrmScope, useFmt, type Followup, type Lead } from './kit';

type Detail = {
    data: Lead; timeline: { id: string; type: string; is_communication: boolean; description: string | null; occurred_at: string; by: string | null }[]; followups: Followup[];
    assignments: { at: string; from: string | null; to: string | null; by: string | null; note: string | null }[]; status_history: { at: string; from: string | null; to: string; reason: string | null; by: string | null }[];
    reviews: { at: string; from: string; to: string; note: string | null; by: string | null }[];
    visits: { id: string; visited_at: string; purpose: string | null; contact_person: string | null }[];
};
const TABS = ['overview', 'course', 'followups', 'timeline', 'attribution', 'assignment', 'admission', 'history'] as const;

function Row({ k, v }: { k: string; v: React.ReactNode }) {
    return <div className="flex justify-between gap-4 border-b border-border py-2 text-sm"><dt className="text-muted">{k}</dt><dd className="text-right font-medium">{v ?? '—'}</dd></div>;
}

export default function LeadPage() {
    const { id = '' } = useParams();
    const { t, locale, toast } = useApp();
    const f = useFmt();
    const sc = useCrmScope();
    const d = useFetch<Detail>(`/crm/leads/${id}`, []);
    const [tab, setTab] = useState<(typeof TABS)[number]>('overview');
    const [dlg, setDlg] = useState<'follow' | 'assign' | 'edit' | 'status' | 'note' | 'lost' | 'reopen' | null>(null);
    const [comm, setComm] = useState<'note' | 'call' | 'whatsapp'>('note');
    const [busy, setBusy] = useState(false);

    if (d.error && !d.data) return <ErrorState onRetry={d.reload} title={d.error.status === 404 ? t('crm.none') : t('crm.loadError')} />;
    const l = d.data?.data;
    if (!l) return <Card><p className="text-sm text-muted">{t('common.loading')}</p></Card>;
    const company = sc.companies.find((c) => c.id === l.company_id) ?? sc.company;
    const can = company?.can;
    const open = !['archived', 'enrolled'].includes(l.status);
    const run = async (path: string, body: unknown = {}) => { setBusy(true); try { await api('POST', `/crm/leads/${l.id}/${path}`, body); toast('success', t('crm.saved')); d.reload(); } catch (e) { toast('error', apiFail(e, t('crm.failed'))); } finally { setBusy(false); } };
    const done = () => { setDlg(null); d.reload(); };
    const copy = async () => { try { await navigator.clipboard.writeText(l.phone); toast('success', t('crm.act.copied')); } catch { /* clipboard unavailable */ } };
    const staff = (company?.staff ?? []).filter((s) => s.branches.includes(l.branch.id));

    return (
        <>
            <p className="mb-2 text-sm"><Link className="text-link hover:underline" to="/education/crm?tab=leads">‹ {t('crm.p.back')}</Link></p>
            <PageHeader title={`${locale === 'bn' && l.name_bn ? l.name_bn : l.name} · ${l.lead_no}`} description={`${l.phone} · ${nm(l.branch, locale)} · ${nm(l.source, locale)}`} actions={
                <span className="flex flex-wrap gap-2" data-testid="lead-actions">
                    <a className="btn btn-secondary rounded-lg border border-border px-3 py-2 text-sm" href={`tel:${l.phone_tel}`} data-testid="lead-call">{t('crm.act.call2')}</a>
                    <a className="btn btn-secondary rounded-lg border border-border px-3 py-2 text-sm" href={l.whatsapp_url} target="_blank" rel="noopener noreferrer">{t('crm.act.wa')}</a>
                    <Button variant="secondary" onClick={() => void copy()}>{t('crm.act.copy')}</Button>
                </span>} />
            <div className="mb-4 flex flex-wrap items-center gap-2" data-testid="lead-head">
                <PriorityBadge p={l.priority} /><LeadStatusBadge s={l.status} />
                {l.next_followup_at && <span className={`text-sm ${l.overdue ? 'font-medium text-danger-fg' : 'text-muted'}`}>{t('crm.col.next')}: {f.dt(l.next_followup_at)}{l.overdue ? ` · ${t('crm.overdue')}` : ''}</span>}
                <span className="text-sm text-muted">{t('crm.col.assigned')}: {l.assigned_to?.name ?? t('crm.unassigned')}</span>
            </div>
            <div className="mb-4 flex flex-wrap gap-2" data-testid="lead-buttons">
                {can?.edit && open && <Button variant="secondary" onClick={() => setDlg('edit')} data-testid="act-edit">{t('crm.act.edit')}</Button>}
                {can?.assign && open && <Button variant="secondary" onClick={() => setDlg('assign')} data-testid="act-assign">{l.assigned_to ? t('crm.act.reassign') : t('crm.act.assign')}</Button>}
                {can?.followup && open && l.status !== 'lost' && <Button variant="secondary" onClick={() => setDlg('follow')} data-testid="act-followup">{t('crm.act.followup')}</Button>}
                {can?.edit && open && <Button variant="secondary" onClick={() => { setComm('note'); setDlg('note'); }} data-testid="act-note">{t('crm.act.note')}</Button>}
                {can?.edit && open && <Button variant="secondary" onClick={() => { setComm('call'); setDlg('note'); }} data-testid="act-call">{t('crm.act.call')}</Button>}
                {can?.edit && open && <Button variant="secondary" onClick={() => { setComm('whatsapp'); setDlg('note'); }}>{t('crm.act.whatsapp')}</Button>}
                {can?.edit && open && l.status !== 'lost' && <Button variant="secondary" onClick={() => setDlg('status')} data-testid="act-status">{t('crm.act.status')}</Button>}
                {can?.edit && open && l.status !== 'lost' && l.status !== 'admission_pending' && l.course && <Button variant="secondary" loading={busy} onClick={() => void run('ready')} data-testid="act-ready">{t('crm.act.ready')}</Button>}
                {can?.edit && open && l.status !== 'lost' && <Button variant="secondary" onClick={() => setDlg('lost')} data-testid="act-lost">{t('crm.act.lost')}</Button>}
                {can?.edit && l.status === 'lost' && <Button variant="secondary" onClick={() => setDlg('reopen')} data-testid="act-reopen">{t('crm.act.reopen')}</Button>}
                {can?.archive && l.status !== 'archived' && l.status !== 'enrolled' && <Button variant="secondary" loading={busy} onClick={() => { if (window.confirm(t('crm.confirmArchive'))) void run('archive'); }} data-testid="act-archive">{t('crm.act.archive')}</Button>}
                {can?.archive && l.status === 'archived' && <Button variant="secondary" loading={busy} onClick={() => void run('restore')}>{t('crm.act.restore')}</Button>}
            </div>
            <div className="mb-4 flex flex-wrap gap-1 border-b border-border" role="tablist">
                {TABS.map((x) => <button key={x} type="button" role="tab" aria-selected={tab === x} onClick={() => setTab(x)} data-testid={`ptab-${x}`} className={`-mb-px border-b-2 px-3 py-2 text-sm ${tab === x ? 'border-primary font-semibold' : 'border-transparent text-muted hover:text-fg'}`}>{t(`crm.p.tab.${x}` as MessageKey)}</button>)}
            </div>

            {tab === 'overview' && (
                <Card><dl>
                    <Row k={t('crm.col.phone')} v={l.phone} /><Row k={t('crm.form.alt')} v={l.alt_phone} /><Row k={t('crm.form.email')} v={l.email} /><Row k={t('crm.form.area')} v={l.area} />
                    <Row k={t('crm.p.primarySource')} v={nm(l.source, locale)} /><Row k={t('crm.p.channel')} v={l.channel ? t(`crm.meth.${l.channel}` as MessageKey) : null} />
                    <Row k={t('crm.p.createdBy')} v={l.created_by?.name} /><Row k={t('crm.p.created')} v={f.dt(l.created_at)} /><Row k={t('crm.col.activity')} v={f.dt(l.last_activity_at)} />
                    {l.lost_reason && <Row k={t('crm.form.reason')} v={l.lost_reason} />}<Row k={t('crm.form.notes')} v={l.notes} />
                </dl>
                    {d.data!.visits.length > 0 && <div className="mt-4"><h3 className="mb-1 text-sm font-semibold">{t('crm.p.visits')}</h3><ul className="text-sm">{d.data!.visits.map((v) => <li key={v.id}>{f.dt(v.visited_at)} {v.purpose ? `· ${v.purpose}` : ''}</li>)}</ul></div>}
                </Card>)}
            {tab === 'course' && <Card>{l.course || l.category ? <dl><Row k={t('crm.f.category')} v={l.category ? nm(l.category, locale) : null} /><Row k={t('crm.col.course')} v={l.course ? nm(l.course, locale) : null} />{(l.courses ?? []).length > 0 && <Row k={t('crm.p.tab.course')} v={(l.courses ?? []).map((c) => c.name).join(', ')} />}</dl> : <p className="text-sm text-muted">{t('crm.p.noCourse')}</p>}</Card>}
            {tab === 'followups' && (
                <Card>{d.data!.followups.length === 0 ? <p className="text-sm text-muted">{t('crm.p.noFollowups')}</p> : (
                    <ul className="space-y-2 text-sm" data-testid="lead-followups">{d.data!.followups.map((x) => (
                        <li key={x.id} className="rounded-lg border border-border p-2"><span className={x.overdue ? 'font-medium text-danger-fg' : 'font-medium'}>{f.dt(x.due_at)}</span> · {t(`crm.meth.${x.method}` as MessageKey)} · {t(`crm.fs.${x.status}` as MessageKey)}
                            {x.purpose && <span className="text-muted"> · {x.purpose}</span>}{x.outcome && <p className="text-muted">{x.outcome}</p>}</li>))}</ul>)}</Card>)}
            {tab === 'timeline' && (
                <Card>{d.data!.timeline.length === 0 ? <p className="text-sm text-muted">{t('crm.p.noTimeline')}</p> : (
                    <ol className="space-y-2 text-sm" data-testid="lead-timeline">{d.data!.timeline.map((x) => (
                        <li key={x.id} className="rounded-lg border border-border p-2"><span className="font-medium">{f.dt(x.occurred_at)}</span> · {x.type.replace(/_/g, ' ')} · <span className="text-muted">{x.is_communication ? t('crm.p.comm') : t('crm.p.noteOnly')}{x.by ? ` · ${x.by}` : ''}</span>
                            {x.description && <p>{x.description}</p>}</li>))}</ol>)}</Card>)}
            {tab === 'attribution' && <Card><p className="text-sm">{t('crm.p.attrib')}</p><dl className="mt-2"><Row k={t('crm.p.primarySource')} v={nm(l.source, locale)} /><Row k={t('crm.form.campaign')} v={l.campaign ? `${l.campaign.campaign_no} · ${l.campaign.name}` : t('crm.mk.noCampaign')} /></dl></Card>}
            {tab === 'assignment' && (
                <Card>{d.data!.assignments.length === 0 ? <p className="text-sm text-muted">{t('crm.p.noAssign')}</p> : (
                    <ul className="space-y-2 text-sm">{d.data!.assignments.map((a, i) => <li key={i} className="rounded-lg border border-border p-2">{f.dt(a.at)} · {a.from ?? t('crm.unassigned')} → <b>{a.to}</b> <span className="text-muted">({a.by})</span>{a.note && <p className="text-muted">{a.note}</p>}</li>)}</ul>)}</Card>)}
            {tab === 'admission' && <Card><p className="text-sm" data-testid="lead-admission">{t('crm.p.admission')}</p><p className="mt-2 text-sm font-medium">{t(`crm.s.${l.status}` as MessageKey)}</p></Card>}
            {tab === 'history' && <div className="space-y-4">
                <ReviewPanel leadId={l.id} status={l.review_status} canEdit={!!can?.edit} canReview={!!can?.review} history={d.data!.reviews ?? []} onChanged={d.reload} />
                <Card>{d.data!.status_history.length === 0 ? <p className="text-sm text-muted">{t('crm.p.noHistory')}</p> : (
                    <ul className="space-y-2 text-sm">{d.data!.status_history.map((h, i) => <li key={i} className="rounded-lg border border-border p-2">{f.dt(h.at)} · {h.from ? t(`crm.s.${h.from}` as MessageKey) : '—'} → <b>{t(`crm.s.${h.to}` as MessageKey)}</b> <span className="text-muted">{h.by ? `(${h.by})` : ''}</span>{h.reason && <p className="text-muted">{h.reason}</p>}</li>)}</ul>)}</Card></div>}

            {dlg === 'follow' && company && <FollowupDialog leadId={l.id} methods={sc.meta?.methods ?? []} onClose={() => setDlg(null)} onDone={done} />}
            {dlg === 'note' && <TextDialog title={t(comm === 'note' ? 'crm.act.note' : comm === 'call' ? 'crm.act.call' : 'crm.act.whatsapp')} label={t('crm.form.text')} onClose={() => setDlg(null)} onSubmit={async (text) => { await api('POST', `/crm/leads/${l.id}/activities`, { type: comm, text }); toast('success', t('crm.saved')); done(); }} />}
            {dlg === 'lost' && <TextDialog title={t('crm.act.lost')} label={t('crm.form.reason')} onClose={() => setDlg(null)} onSubmit={async (text) => { await api('POST', `/crm/leads/${l.id}/lost`, { reason: text }); toast('success', t('crm.saved')); done(); }} />}
            {dlg === 'reopen' && <TextDialog title={t('crm.act.reopen')} label={t('crm.form.reason')} onClose={() => setDlg(null)} onSubmit={async (text) => { await api('POST', `/crm/leads/${l.id}/reopen`, { reason: text }); toast('success', t('crm.saved')); done(); }} />}
            {dlg === 'assign' && <AssignDialog staff={staff} current={l.assigned_to?.id} onClose={() => setDlg(null)} onSubmit={async (user, note) => { await api('POST', `/crm/leads/${l.id}/assign`, { user, note: note || null }); toast('success', t('crm.saved')); done(); }} />}
            {dlg === 'status' && <StatusDialog current={l.status} options={(sc.meta?.manual_statuses ?? []).filter((s) => s !== 'lost')} onClose={() => setDlg(null)} onSubmit={async (s) => { await api('POST', `/crm/leads/${l.id}/status`, { status: s }); toast('success', t('crm.saved')); done(); }} />}
            {dlg === 'edit' && company && <EditDialog lead={l} company={company} onClose={() => setDlg(null)} onDone={done} />}
        </>
    );
}

function AssignDialog({ staff, current, onClose, onSubmit }: { staff: { id: string; name: string }[]; current?: string; onClose: () => void; onSubmit: (user: string, note: string) => Promise<void> }) {
    const { t } = useApp(); const [u, setU] = useState(staff.find((s) => s.id !== current)?.id ?? ''); const [n, setN] = useState(''); const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    return (
        <Dialog open title={t('crm.act.assign')} onClose={onClose}>
            <form className="space-y-3" onSubmit={async (e) => { e.preventDefault(); setBusy(true); setErr(''); try { await onSubmit(u, n); } catch (x) { setErr(apiFail(x, t('crm.failed'))); } finally { setBusy(false); } }}>
                <Field label={t('crm.f.assigned')} id="as-u"><SelectInput id="as-u" required value={u} onChange={(e) => setU(e.target.value)}><option value="">{t('crm.pick')}</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</SelectInput></Field>
                <Field label={t('crm.form.notes')} id="as-n"><TextInput id="as-n" value={n} onChange={(e) => setN(e.target.value)} /></Field>
                {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={onClose}>{t('common.cancel')}</Button><Button type="submit" loading={busy} disabled={!u} data-testid="assign-save">{t('common.save')}</Button></div>
            </form>
        </Dialog>
    );
}

function StatusDialog({ current, options, onClose, onSubmit }: { current: string; options: string[]; onClose: () => void; onSubmit: (s: string) => Promise<void> }) {
    const { t } = useApp(); const [s, setS] = useState(current); const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    return (
        <Dialog open title={t('crm.act.status')} onClose={onClose}>
            <form className="space-y-3" onSubmit={async (e) => { e.preventDefault(); setBusy(true); setErr(''); try { await onSubmit(s); } catch (x) { setErr(apiFail(x, t('crm.failed'))); } finally { setBusy(false); } }}>
                <Field label={t('crm.f.status')} id="st"><SelectInput id="st" value={s} onChange={(e) => setS(e.target.value)}>{options.map((o) => <option key={o} value={o}>{t(`crm.s.${o}` as MessageKey)}</option>)}</SelectInput></Field>
                {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={onClose}>{t('common.cancel')}</Button><Button type="submit" loading={busy} data-testid="status-save">{t('common.save')}</Button></div>
            </form>
        </Dialog>
    );
}

function EditDialog({ lead, company, onClose, onDone }: { lead: Lead; company: NonNullable<ReturnType<typeof useCrmScope>['company']>; onClose: () => void; onDone: () => void }) {
    const { t, locale, toast } = useApp();
    const [v, setV] = useState({ name: lead.name, phone: lead.phone, priority: lead.priority, course: lead.course?.id ?? '', source: lead.source.id, campaign: lead.campaign?.id ?? '', notes: lead.notes ?? '', area: lead.area ?? '' });
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const courses = company.courses.filter((c) => c.all_branches || c.branches.includes(lead.branch.id));
    return (
        <Dialog open title={t('crm.act.edit')} onClose={onClose}>
            <form className="space-y-3" onSubmit={async (e) => { e.preventDefault(); setBusy(true); setErr(''); try { await api('PUT', `/crm/leads/${lead.id}`, { ...v, course: v.course || null, campaign: v.campaign || null }); toast('success', t('crm.saved')); onDone(); } catch (x) { setErr(apiFail(x, t('crm.failed'))); } finally { setBusy(false); } }}>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field label={t('crm.form.name')} id="e-n"><TextInput id="e-n" required value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} /></Field>
                    <Field label={t('crm.form.phone')} id="e-p"><TextInput id="e-p" required value={v.phone} onChange={(e) => setV({ ...v, phone: e.target.value })} /></Field>
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field label={t('crm.form.priority')} id="e-pr"><SelectInput id="e-pr" value={v.priority} onChange={(e) => setV({ ...v, priority: e.target.value })}>{['hot', 'warm', 'cool'].map((p) => <option key={p} value={p}>{t(`crm.pr.${p}` as MessageKey)}</option>)}</SelectInput></Field>
                    <Field label={t('crm.form.course')} id="e-c"><SelectInput id="e-c" value={v.course} onChange={(e) => setV({ ...v, course: e.target.value })}><option value="">—</option>{courses.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></Field>
                </div>
                <Field label={t('crm.p.primarySource')} id="e-s"><SelectInput id="e-s" value={v.source} onChange={(e) => setV({ ...v, source: e.target.value })}>{company.sources.map((s) => <option key={s.id} value={s.id}>{nm(s, locale)}</option>)}</SelectInput></Field>
                {company.campaigns.length > 0 && <Field label={t('crm.form.campaign')} id="e-cp"><SelectInput id="e-cp" value={v.campaign} onChange={(e) => setV({ ...v, campaign: e.target.value })}><option value="">—</option>{company.campaigns.map((c) => <option key={c.id} value={c.id}>{c.campaign_no} · {c.name}</option>)}</SelectInput></Field>}
                <Field label={t('crm.form.area')} id="e-a"><TextInput id="e-a" value={v.area} onChange={(e) => setV({ ...v, area: e.target.value })} /></Field>
                <Field label={t('crm.form.notes')} id="e-no"><TextArea id="e-no" rows={3} value={v.notes} onChange={(e) => setV({ ...v, notes: e.target.value })} /></Field>
                {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={onClose}>{t('common.cancel')}</Button><Button type="submit" loading={busy} data-testid="edit-save">{t('common.save')}</Button></div>
            </form>
        </Dialog>
    );
}
