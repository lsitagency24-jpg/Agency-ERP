import { DataTable } from '@/components/DataTable';
import { ErrorState } from '@/components/States';
import { Button, Card, Field, SelectInput, TextArea, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Link } from 'react-router-dom';
import { Dialog } from '../accounts/shared';
import type { MessageKey } from '@/i18n';
import { apiFail, dhakaNow, FollowupDialog, LeadFormDialog, LeadStatusBadge, nm, PriorityBadge, TextDialog, useFmt, type CrmCompany, type Followup, type Lead, type Page, type Src } from './kit';

const qsOf = (o: Record<string, string | undefined>) => new URLSearchParams(Object.entries(o).filter(([, v]) => v) as [string, string][]).toString();

type Metrics = {
    total: number; new: number; today: number; active: number; hot: number; warm: number; cool: number; enrolled: number; lost: number; unassigned: number; ready_for_admission: number;
    followups_today: number; followups_upcoming: number; followups_overdue: number; followups_overdue_leads: number; followups_completed: number; pipeline: Record<string, number>; conversion_rate: number | null; awaiting_first_contact: number;
};
type Ov = { data: Metrics; sources: (Src & { leads: number })[] };

type Tone = 'success' | 'danger' | 'warning' | 'info' | 'primary';

/** Summary card: coloured top edge, big coloured number, soft round mark (same look as the owner's reference). */
export function Kpi({ label, value, to, testId, tone = 'primary', color }: { label: string; value: number | string; to?: string; testId: string; tone?: Tone; color?: string }) {
    const body = (<><p className="tnum text-lg font-bold leading-tight" style={{ color: 'var(--tone)' }} data-testid={testId}>{value}</p><p className="truncate text-[11px] text-muted">{label}</p></>);
    return (
        <div className="kpi-card" style={{ ['--tone' as string]: color ?? (tone === 'primary' ? 'var(--primary)' : `var(--${tone}-fg)`), ['--tone-soft' as string]: color ? `color-mix(in srgb, ${color} 14%, transparent)` : `var(--${tone}-soft, var(--primary-soft))` }}>
            {to ? <Link to={to} className="relative z-10 block hover:underline">{body}</Link> : <div className="relative z-10">{body}</div>}
        </div>
    );
}

export function Section({ title, children, testId }: { title: string; children: React.ReactNode; testId?: string }) {
    return (
        <section data-testid={testId}>
            <h3 className="mb-2 flex items-center gap-2 text-sm font-semibold"><span className="inline-block h-4 w-1 rounded-full bg-[var(--danger)]" aria-hidden="true" />{title}</h3>
            {children}
        </section>
    );
}

const PERIODS = ['all', 'today', 'week', 'month', 'year'] as const;
type Period = (typeof PERIODS)[number];

/** From and to dates (Bangladesh calendar) for a period; the week starts on Saturday. */
function periodRange(p: Period): { from?: string; to?: string } {
    if (p === 'all') return {};
    const today = dhakaNow().slice(0, 10);
    const d = new Date(`${today}T00:00:00Z`);
    const iso = (x: Date) => x.toISOString().slice(0, 10);
    if (p === 'today') return { from: today, to: today };
    if (p === 'week') { const back = (d.getUTCDay() + 1) % 7; const st = new Date(d.getTime() - back * 86400000); return { from: iso(st), to: today }; }
    if (p === 'month') return { from: `${today.slice(0, 8)}01`, to: today };
    return { from: `${today.slice(0, 4)}-01-01`, to: today };
}

export function OverviewTab({ company, go }: { company: CrmCompany; go: (tab: string, extra?: Record<string, string>) => void }) {
    const { t, locale } = useApp();
    const f = useFmt();
    const [mine, setMine] = useState(false);
    const [period, setPeriod] = useState<Period>('all');
    const [newest, setNewest] = useState(false);
    const r = periodRange(period);
    const ov = useFetch<Ov>(`/crm/overview?${qsOf({ company: company.id, mine: mine ? '1' : undefined, from: r.from, to: r.to })}`, [period, mine]);
    const list = useFetch<Page<Lead>>(`/crm/leads?${qsOf({ company: company.id, tab: 'all', from: r.from, to: r.to, sort: newest ? '-created' : 'created', per_page: '100' })}`, [period, newest]);
    if (ov.error && !ov.data) return <ErrorState onRetry={ov.reload} title={t('crm.loadError')} />;
    const m = ov.data?.data;
    if (!m) return <Card><p className="text-sm text-muted">{t('common.loading')}</p></Card>;
    const L = (v: string) => `/education/crm?tab=leads&view=${v}`;
    const rows = list.data?.data ?? [];
    return (
        <div className="space-y-3" data-testid="crm-overview">
            <div className="flex flex-wrap items-center gap-2">
                <div className="flex flex-wrap gap-1" role="tablist" aria-label={t('crm.ov.period')}>
                    {PERIODS.map((p) => <button key={p} type="button" role="tab" aria-selected={period === p} className={`rounded-full border px-3 py-1 text-xs ${period === p ? 'border-primary bg-primary text-primary-fg' : 'border-border hover:bg-surface-2'}`} onClick={() => setPeriod(p)} data-testid={`period-${p}`}>{t(`crm.pe.${p}` as MessageKey)}</button>)}
                </div>
                <label className="ml-auto flex items-center gap-2 text-sm"><input type="checkbox" checked={mine} onChange={(e) => setMine(e.target.checked)} /> {t('crm.ov.mine')}</label>
            </div>
            <Section title={t('crm.ov.summary')}>
                <div className="kpi-grid">
                    <Kpi tone="success" label={t('crm.kpi.total')} value={m.total} to={L('all')} testId="kpi-total" />
                    <Kpi tone="danger" label={t('crm.kpi.new')} value={m.new} to={L('new')} testId="kpi-new" />
                    <Kpi tone="info" label={t('crm.kpi.today')} value={m.today} testId="kpi-today" />
                    <Kpi tone="warning" label={t('crm.kpi.active')} value={m.active} testId="kpi-active" />
                </div>
            </Section>
            <Section title={t('crm.ov.followups')}>
                <div className="kpi-grid">
                    <Kpi tone="warning" label={t('crm.kpi.fuToday')} value={m.followups_today} to="/education/crm?tab=followups&view=today" testId="kpi-fu-today" />
                    <Kpi tone="info" label={t('crm.kpi.fuUpcoming')} value={m.followups_upcoming} to="/education/crm?tab=followups&view=upcoming" testId="kpi-fu-upcoming" />
                    <Kpi tone="danger" label={t('crm.kpi.fuOverdue')} value={m.followups_overdue} to="/education/crm?tab=followups&view=overdue" testId="kpi-fu-overdue" />
                    <Kpi tone="danger" label={t('crm.kpi.fuOverdueLeads')} value={m.followups_overdue_leads} to={L('overdue')} testId="kpi-fu-overdue-leads" />
                </div>
            </Section>
            <p className="text-xs text-muted">{t('crm.ov.note')}</p>
            <Section title={t('crm.ov.priority')}>
                <div className="kpi-grid">
                    <Kpi tone="danger" label={t('crm.kpi.hot')} value={m.hot} testId="kpi-hot" />
                    <Kpi tone="warning" label={t('crm.kpi.warm')} value={m.warm} testId="kpi-warm" />
                    <Kpi tone="info" label={t('crm.kpi.cool')} value={m.cool} testId="kpi-cool" />
                    <Kpi tone="primary" label={t('crm.kpi.awaiting')} value={m.awaiting_first_contact} to={L('all')} testId="kpi-awaiting" />
                </div>
            </Section>
            <Section title={t('crm.ov.sources')} testId="crm-sources-chart">
                {ov.data!.sources.length === 0 ? <Card><p className="text-sm text-muted">{t('crm.none')}</p></Card> : (
                    <div className="kpi-grid">{ov.data!.sources.map((s) => (
                        <button key={s.id} type="button" className="text-left" onClick={() => go('leads', { source: s.id })}>
                            <Kpi label={nm(s, locale)} value={s.leads} testId={`src-${s.id}`} color={s.color ?? '#4f46e5'} />
                        </button>))}
                    </div>)}
            </Section>
            <Section title={t('crm.ov.entries')} testId="crm-entries">
                <div className="mb-2 flex items-center justify-between text-xs text-muted">
                    <span>{list.data ? `${rows.length} / ${list.data.meta.total}` : ''}</span>
                    <label className="flex items-center gap-2"><input type="checkbox" checked={newest} onChange={(e) => setNewest(e.target.checked)} data-testid="entries-newest" /> {t('crm.ov.newest')}</label>
                </div>
                <Card flush>
                    <DataTable caption={t('crm.ov.entries')} loading={list.loading && !list.data} rows={rows} rowKey={(x) => x.id} pageSize={1000}
                        empty={{ title: t('crm.none'), icon: 'users' }}
                        columns={[
                            { key: 'no', header: t('crm.col.no'), render: (x) => <Link className="text-link hover:underline" to={`/education/crm/leads/${x.id}`}>{x.lead_no}</Link> },
                            { key: 'n', header: t('crm.col.name'), render: (x) => <span className="font-medium">{locale === 'bn' && x.name_bn ? x.name_bn : x.name}</span> },
                            { key: 'p', header: t('crm.col.phone'), render: (x) => <a className="text-link hover:underline" href={`tel:${x.phone_tel}`}>{x.phone}</a> },
                            { key: 'c', header: t('crm.col.course'), render: (x) => (x.course ? nm(x.course, locale) : x.category ? nm(x.category, locale) : '—') },
                            { key: 's', header: t('crm.col.source'), render: (x) => nm(x.source, locale) },
                            { key: 'b', header: t('crm.col.branch'), render: (x) => nm(x.branch, locale) },
                            { key: 'pr', header: t('crm.col.priority'), render: (x) => <PriorityBadge p={x.priority} /> },
                            { key: 'cr', header: t('crm.p.created'), render: (x) => f.dt(x.created_at) },
                        ]} />
                </Card>
                {list.data && list.data.meta.total > rows.length && <p className="mt-2 text-xs text-muted">{t('crm.ov.more')} <button type="button" className="text-link hover:underline" onClick={() => go('leads')}>{t('crm.tab.leads')}</button></p>}
            </Section>
        </div>
    );
}

const VIEWS = ['all', 'new', 'today', 'upcoming', 'overdue', 'unassigned', 'converted', 'lost', 'archived', 'mine', 'ready'];

export function LeadsTab({ company, init, onAddLead, onAddVisitor }: { company: CrmCompany; init: Record<string, string>; onAddLead: () => void; onAddVisitor: () => void }) {
    const { t, locale } = useApp();
    const f = useFmt();
    const [view, setView] = useState(init.view ?? 'all'); const [q, setQ] = useState(''); const [branch, setBranch] = useState(''); const [source, setSource] = useState(init.source ?? '');
    const [priority, setPriority] = useState(''); const [course, setCourse] = useState(''); const [assigned, setAssigned] = useState(''); const [page, setPage] = useState(1);
    const qs = qsOf({ company: company.id, tab: view, q, branch, source, priority, course, assigned, page: String(page), per_page: '25' });
    const list = useFetch<Page<Lead>>(`/crm/leads?${qs}`, []);
    const rows = list.data?.data ?? [];
    return (
        <div className="space-y-3">
            <div className="flex flex-wrap gap-1" role="tablist" aria-label={t('crm.f.view')}>
                {VIEWS.map((v) => <button key={v} type="button" role="tab" aria-selected={view === v} className={`rounded-full border px-3 py-1 text-xs ${view === v ? 'border-primary bg-primary text-primary-fg' : 'border-border hover:bg-surface-2'}`} onClick={() => { setView(v); setPage(1); }} data-testid={`view-${v}`}>{t(`crm.v.${v}` as MessageKey)}</button>)}
            </div>
            <div className="ov-bar" role="search"><div className="ov-bar-row">
                <label className="ov-field ov-inline flex-1">{t('crm.f.search')}<TextInput value={q} onChange={(e) => { setQ(e.target.value); setPage(1); }} data-testid="crm-search" /></label>
                <label className="ov-field ov-inline">{t('crm.f.branch')}<SelectInput value={branch} onChange={(e) => { setBranch(e.target.value); setPage(1); }}><option value="">{t('crm.f.all')}</option>{company.branches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline">{t('crm.f.source')}<SelectInput value={source} onChange={(e) => { setSource(e.target.value); setPage(1); }}><option value="">{t('crm.f.all')}</option>{company.sources.map((s) => <option key={s.id} value={s.id}>{nm(s, locale)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline">{t('crm.f.priority')}<SelectInput value={priority} onChange={(e) => { setPriority(e.target.value); setPage(1); }}><option value="">{t('crm.f.all')}</option>{['hot', 'warm', 'cool'].map((p) => <option key={p} value={p}>{t(`crm.pr.${p}` as MessageKey)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline">{t('crm.f.course')}<SelectInput value={course} onChange={(e) => { setCourse(e.target.value); setPage(1); }}><option value="">{t('crm.f.all')}</option>{company.courses.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></label>
                {company.staff.length > 0 && <label className="ov-field ov-inline">{t('crm.f.assigned')}<SelectInput value={assigned} onChange={(e) => { setAssigned(e.target.value); setPage(1); }}><option value="">{t('crm.f.all')}</option><option value="none">{t('crm.unassigned')}</option>{company.staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</SelectInput></label>}
            </div></div>
            {list.error && !list.data && <Card><ErrorState onRetry={list.reload} title={t('crm.loadError')} /></Card>}
            <Card flush>
                <DataTable caption={t('crm.tab.leads')} loading={list.loading && !list.data} rows={rows} rowKey={(r) => r.id} pageSize={1000}
                    empty={{ title: t('crm.none'), icon: 'users' }}
                    columns={[
                        { key: 'no', header: t('crm.col.no'), render: (r) => <Link className="text-link hover:underline" to={`/education/crm/leads/${r.id}`}>{r.lead_no}</Link> },
                        { key: 'n', header: t('crm.col.name'), render: (r) => <span className="font-medium">{locale === 'bn' && r.name_bn ? r.name_bn : r.name}</span> },
                        { key: 'p', header: t('crm.col.phone'), render: (r) => <a className="text-link hover:underline" href={`tel:${r.phone_tel}`}>{r.phone}</a> },
                        { key: 'c', header: t('crm.col.course'), render: (r) => (r.course ? nm(r.course, locale) : r.category ? nm(r.category, locale) : '—') },
                        { key: 's', header: t('crm.col.source'), render: (r) => nm(r.source, locale) },
                        { key: 'b', header: t('crm.col.branch'), render: (r) => nm(r.branch, locale) },
                        { key: 'a', header: t('crm.col.assigned'), render: (r) => r.assigned_to?.name ?? <span className="text-muted">{t('crm.unassigned')}</span> },
                        { key: 'pr', header: t('crm.col.priority'), render: (r) => <PriorityBadge p={r.priority} /> },
                        { key: 'st', header: t('crm.col.status'), render: (r) => <LeadStatusBadge s={r.status} /> },
                        { key: 'nx', header: t('crm.col.next'), render: (r) => (r.next_followup_at ? <span className={r.overdue ? 'font-medium text-danger-fg' : ''}>{f.dt(r.next_followup_at)}{r.overdue ? ` · ${t('crm.overdue')}` : ''}</span> : '—') },
                        { key: 'la', header: t('crm.col.activity'), render: (r) => f.dt(r.last_activity_at) },
                        { key: 'x', header: '', render: (r) => <Link className="text-link hover:underline text-sm" to={`/education/crm/leads/${r.id}`}>{t('crm.act.open')}</Link> },
                    ]} />
            </Card>
            {list.data && list.data.meta.last_page > 1 && (
                <div className="flex items-center justify-between text-sm"><span>{list.data.meta.total}</span>
                    <span className="flex gap-2"><Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>‹</Button><span className="self-center">{page} / {list.data.meta.last_page}</span><Button variant="secondary" disabled={page >= list.data.meta.last_page} onClick={() => setPage(page + 1)}>›</Button></span></div>)}
            <div className="hidden"><button type="button" onClick={onAddLead} /><button type="button" onClick={onAddVisitor} /></div>
        </div>
    );
}

type Visit = { id: string; visited_at: string; purpose: string | null; contact_person: string | null; lead: { id: string; lead_no: string; name: string; phone: string; status: string }; branch: string | null; source: string | null; recorded_by: string | null };
export function VisitorsTab({ company }: { company: CrmCompany }) {
    const { t } = useApp(); const f = useFmt();
    const [branch, setBranch] = useState(''); const [from, setFrom] = useState(''); const [to, setTo] = useState('');
    const list = useFetch<Page<Visit>>(`/crm/visitors?${qsOf({ company: company.id, branch, from, to, per_page: '50' })}`, []);
    const { locale } = useApp();
    return (
        <div className="space-y-3">
            <div className="ov-bar"><div className="ov-bar-row">
                <label className="ov-field ov-inline">{t('crm.f.branch')}<SelectInput value={branch} onChange={(e) => setBranch(e.target.value)}><option value="">{t('crm.f.all')}</option>{company.branches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline">{t('crm.f.from')}<TextInput type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></label>
                <label className="ov-field ov-inline">{t('crm.f.to')}<TextInput type="date" value={to} onChange={(e) => setTo(e.target.value)} /></label>
            </div></div>
            {list.error && !list.data && <Card><ErrorState onRetry={list.reload} title={t('crm.loadError')} /></Card>}
            <Card flush><DataTable caption={t('crm.tab.visitors')} loading={list.loading && !list.data} rows={list.data?.data ?? []} rowKey={(r) => r.id} pageSize={1000} empty={{ title: t('crm.none'), icon: 'users' }}
                columns={[
                    { key: 'd', header: t('crm.col.visited'), render: (r) => f.dt(r.visited_at) },
                    { key: 'n', header: t('crm.col.name'), render: (r) => <Link className="text-link hover:underline" to={`/education/crm/leads/${r.lead.id}`}>{r.lead.name}</Link> },
                    { key: 'p', header: t('crm.col.phone'), render: (r) => r.lead.phone },
                    { key: 'b', header: t('crm.col.branch'), render: (r) => r.branch ?? '—' },
                    { key: 'u', header: t('crm.col.purpose'), render: (r) => r.purpose ?? '—' },
                    { key: 'c', header: t('crm.col.contact'), render: (r) => r.contact_person ?? '—' },
                    { key: 's', header: t('crm.col.source'), render: (r) => r.source ?? '—' },
                    { key: 'st', header: t('crm.col.status'), render: (r) => <LeadStatusBadge s={r.lead.status} /> },
                    { key: 'by', header: t('crm.col.by'), render: (r) => r.recorded_by ?? '—' },
                ]} /></Card>
        </div>
    );
}

const FVIEWS = ['today', 'tomorrow', 'week', 'upcoming', 'overdue', 'completed', 'range'];
export function FollowupsTab({ company, methods, init }: { company: CrmCompany; methods: string[]; init: Record<string, string> }) {
    const { t, toast, locale } = useApp(); const f = useFmt();
    const [view, setView] = useState(init.view && FVIEWS.includes(init.view) ? init.view : 'today'); const [branch, setBranch] = useState(''); const [assigned, setAssigned] = useState(''); const [priority, setPriority] = useState('');
    const [from, setFrom] = useState(''); const [to, setTo] = useState('');
    const list = useFetch<Page<Followup>>(`/crm/followups?${qsOf({ company: company.id, view, branch, assigned, priority, from, to, per_page: '100' })}`, []);
    const [act, setAct] = useState<{ kind: 'complete' | 'cancel' | 'reschedule'; f: Followup } | null>(null);
    const done = () => { setAct(null); list.reload(); };
    return (
        <div className="space-y-3">
            <div className="flex flex-wrap gap-1" role="tablist">{FVIEWS.map((v) => <button key={v} type="button" role="tab" aria-selected={view === v} className={`rounded-full border px-3 py-1 text-xs ${view === v ? 'border-primary bg-primary text-primary-fg' : 'border-border hover:bg-surface-2'}`} onClick={() => setView(v)} data-testid={`fv-${v}`}>{t(`crm.fv.${v}` as MessageKey)}</button>)}</div>
            <div className="ov-bar"><div className="ov-bar-row">
                <label className="ov-field ov-inline">{t('crm.f.branch')}<SelectInput value={branch} onChange={(e) => setBranch(e.target.value)}><option value="">{t('crm.f.all')}</option>{company.branches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}</SelectInput></label>
                {company.staff.length > 0 && <label className="ov-field ov-inline">{t('crm.f.assigned')}<SelectInput value={assigned} onChange={(e) => setAssigned(e.target.value)}><option value="">{t('crm.f.all')}</option>{company.staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</SelectInput></label>}
                <label className="ov-field ov-inline">{t('crm.f.priority')}<SelectInput value={priority} onChange={(e) => setPriority(e.target.value)}><option value="">{t('crm.f.all')}</option>{['hot', 'warm', 'cool'].map((p) => <option key={p} value={p}>{t(`crm.pr.${p}` as MessageKey)}</option>)}</SelectInput></label>
                {view === 'range' && <><label className="ov-field ov-inline">{t('crm.f.from')}<TextInput type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></label><label className="ov-field ov-inline">{t('crm.f.to')}<TextInput type="date" value={to} onChange={(e) => setTo(e.target.value)} /></label></>}
            </div></div>
            {list.error && !list.data && <Card><ErrorState onRetry={list.reload} title={t('crm.loadError')} /></Card>}
            <Card flush><DataTable caption={t('crm.tab.followups')} loading={list.loading && !list.data} rows={list.data?.data ?? []} rowKey={(r) => r.id} pageSize={1000} empty={{ title: t('crm.none'), icon: 'calendar' }}
                columns={[
                    { key: 'd', header: t('crm.col.due'), render: (r) => <span className={r.overdue ? 'font-medium text-danger-fg' : ''}>{f.dt(r.due_at)}{r.overdue ? ` · ${t('crm.overdue')}` : ''}</span> },
                    { key: 'n', header: t('crm.col.name'), render: (r) => (r.lead ? <Link className="text-link hover:underline" to={`/education/crm/leads/${r.lead.id}`}>{r.lead.name} · {r.lead.lead_no}</Link> : '—') },
                    { key: 'p', header: t('crm.col.phone'), render: (r) => r.lead?.phone ?? '—' },
                    { key: 'm', header: t('crm.col.method'), render: (r) => t(`crm.meth.${r.method}` as MessageKey) },
                    { key: 'u', header: t('crm.col.purpose'), render: (r) => r.purpose ?? '—' },
                    { key: 'a', header: t('crm.col.assigned'), render: (r) => r.assigned_to?.name ?? '—' },
                    { key: 'pr', header: t('crm.col.priority'), render: (r) => <PriorityBadge p={r.priority} /> },
                    { key: 's', header: t('crm.col.status'), render: (r) => t(`crm.fs.${r.status}` as MessageKey) },
                    { key: 'x', header: '', render: (r) => company.can.followup && r.status === 'scheduled' ? (
                        <span className="flex gap-3 text-sm">
                            <button type="button" className="text-link hover:underline" onClick={() => setAct({ kind: 'complete', f: r })} data-testid="fu-complete">{t('crm.act.complete')}</button>
                            <button type="button" className="text-link hover:underline" onClick={() => setAct({ kind: 'reschedule', f: r })}>{t('crm.act.reschedule')}</button>
                            <button type="button" className="text-link hover:underline" onClick={() => setAct({ kind: 'cancel', f: r })}>{t('crm.act.cancel')}</button>
                        </span>) : null },
                ]} /></Card>
            {act?.kind === 'complete' && <TextDialog title={t('crm.act.complete')} label={t('crm.form.outcome')} required={false} onClose={() => setAct(null)} onSubmit={async (text) => { await api('POST', `/crm/followups/${act.f.id}/complete`, { outcome: text || null }); toast('success', t('crm.saved')); done(); }} />}
            {act?.kind === 'cancel' && <TextDialog title={t('crm.act.cancel')} label={t('crm.form.reason')} onClose={() => setAct(null)} onSubmit={async (text) => { await api('POST', `/crm/followups/${act.f.id}/cancel`, { reason: text }); toast('success', t('crm.saved')); done(); }} />}
            {act?.kind === 'reschedule' && <FollowupDialog followupId={act.f.id} methods={methods} onClose={() => setAct(null)} onDone={done} />}
        </div>
    );
}

type SrcRow = Src & { code: string; description: string | null; sort_order: number; status: string; leads: number };
export function SourcesTab({ company, canonical }: { company: CrmCompany; canonical: string[] }) {
    const { t, locale, toast } = useApp();
    const list = useFetch<{ data: SrcRow[] }>(`/crm/sources?company=${company.id}`, []);
    const [form, setForm] = useState<{ id: string | null; v: { name: string; name_bn: string; canonical: string; color: string; sort_order: string; description: string } } | null>(null);
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const manage = company.can.sources;
    const save = async () => {
        if (!form) return; setBusy(true); setErr('');
        try {
            const v = form.v; const body = { ...v, name_bn: v.name_bn || null, color: v.color || null, description: v.description || null, sort_order: Number(v.sort_order) || 0 };
            if (form.id) await api('PUT', `/crm/sources/${form.id}`, body); else await api('POST', '/crm/sources', { ...body, company: company.id });
            toast('success', t('crm.saved')); setForm(null); list.reload();
        } catch (e) { setErr(apiFail(e, t('crm.failed'))); } finally { setBusy(false); }
    };
    const toggle = async (s: SrcRow) => { try { await api('POST', `/crm/sources/${s.id}/${s.status === 'archived' ? 'restore' : 'archive'}`, {}); toast('success', t('crm.saved')); list.reload(); } catch (e) { toast('error', apiFail(e, t('crm.failed'))); } };
    return (
        <div className="space-y-3">
            <div className="flex items-center justify-between"><p className="text-xs text-muted">{t('crm.src.hint')}</p>{manage && <Button onClick={() => { setErr(''); setForm({ id: null, v: { name: '', name_bn: '', canonical: 'other', color: '', sort_order: '100', description: '' } }); }} data-testid="add-source">{t('crm.src.add')}</Button>}</div>
            {list.error && !list.data && <Card><ErrorState onRetry={list.reload} title={t('crm.loadError')} /></Card>}
            <Card flush><DataTable caption={t('crm.tab.sources')} loading={list.loading && !list.data} rows={list.data?.data ?? []} rowKey={(r) => r.id} pageSize={1000} empty={{ title: t('crm.none') }}
                columns={[
                    { key: 'n', header: t('crm.src.name'), render: (r) => <span className="flex items-center gap-2 font-medium"><span className="h-3 w-3 rounded-full" style={{ background: r.color ?? '#94a3b8' }} />{nm(r, locale)}</span> },
                    { key: 'k', header: t('crm.src.canonical'), render: (r) => r.canonical },
                    { key: 'l', header: t('crm.col.leads'), className: 'text-right', render: (r) => r.leads },
                    { key: 's', header: t('crm.col.status'), render: (r) => (r.status === 'archived' ? t('crm.s.archived') : '✓') },
                    { key: 'x', header: '', render: (r) => manage ? (
                        <span className="flex gap-3 text-sm">
                            <button type="button" className="text-link hover:underline" onClick={() => { setErr(''); setForm({ id: r.id, v: { name: r.name, name_bn: r.name_bn ?? '', canonical: r.canonical, color: r.color ?? '', sort_order: String(r.sort_order), description: r.description ?? '' } }); }}>{t('crm.act.edit')}</button>
                            <button type="button" className="text-link hover:underline" onClick={() => void toggle(r)}>{r.status === 'archived' ? t('crm.act.restore') : t('crm.act.archive')}</button>
                        </span>) : null },
                ]} /></Card>
            <Dialog open={!!form} title={form?.id ? t('crm.src.edit') : t('crm.src.add')} onClose={() => setForm(null)}>
                {form && (
                    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void save(); }}>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field label={t('crm.src.name')} id="s-n"><TextInput id="s-n" required value={form.v.name} onChange={(e) => setForm({ ...form, v: { ...form.v, name: e.target.value } })} /></Field>
                            <Field label={t('crm.src.nameBn')} id="s-b"><TextInput id="s-b" value={form.v.name_bn} onChange={(e) => setForm({ ...form, v: { ...form.v, name_bn: e.target.value } })} /></Field>
                        </div>
                        <Field label={t('crm.src.canonical')} id="s-c"><SelectInput id="s-c" value={form.v.canonical} onChange={(e) => setForm({ ...form, v: { ...form.v, canonical: e.target.value } })}>{canonical.map((c) => <option key={c} value={c}>{c}</option>)}</SelectInput></Field>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field label={t('crm.src.color')} id="s-o"><TextInput id="s-o" value={form.v.color} onChange={(e) => setForm({ ...form, v: { ...form.v, color: e.target.value } })} /></Field>
                            <Field label={t('crm.src.order')} id="s-r"><TextInput id="s-r" inputMode="numeric" value={form.v.sort_order} onChange={(e) => setForm({ ...form, v: { ...form.v, sort_order: e.target.value.replace(/\D/g, '') } })} /></Field>
                        </div>
                        <Field label={t('crm.src.desc')} id="s-d"><TextArea id="s-d" rows={2} value={form.v.description} onChange={(e) => setForm({ ...form, v: { ...form.v, description: e.target.value } })} /></Field>
                        {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setForm(null)}>{t('common.cancel')}</Button><Button type="submit" loading={busy} data-testid="save-source">{t('common.save')}</Button></div>
                    </form>)}
            </Dialog>
        </div>
    );
}

export function PipelineTab({ company }: { company: CrmCompany }) {
    const { t, locale } = useApp();
    const ov = useFetch<Ov>(`/crm/overview?company=${company.id}`, []);
    const list = useFetch<Page<Lead>>(`/crm/leads?${qsOf({ company: company.id, tab: 'all', per_page: '100' })}`, []);
    if ((ov.error && !ov.data) || (list.error && !list.data)) return <ErrorState onRetry={() => { ov.reload(); list.reload(); }} title={t('crm.loadError')} />;
    const rows = list.data?.data ?? [];
    const open = rows.filter((r) => !['enrolled', 'lost', 'archived'].includes(r.status));
    const cols: { key: string; leads: Lead[] }[] = [
        { key: 'hot', leads: open.filter((r) => r.priority === 'hot') }, { key: 'warm', leads: open.filter((r) => r.priority === 'warm') }, { key: 'cool', leads: open.filter((r) => r.priority === 'cool') },
        { key: 'enrolled', leads: rows.filter((r) => r.status === 'enrolled') }, { key: 'lost', leads: rows.filter((r) => r.status === 'lost') },
    ];
    return (
        <div className="space-y-2" data-testid="crm-pipeline">
            <p className="text-xs text-muted">{t('crm.ov.note')}</p>
            <div className="grid gap-3 md:grid-cols-5">
                {cols.map((c) => (
                    <Card key={c.key} title={`${t(`crm.pipe.${c.key}` as MessageKey)} · ${ov.data?.data.pipeline[c.key] ?? '…'}`}>
                        <ul className="space-y-2">{c.leads.slice(0, 20).map((l) => (
                            <li key={l.id} className="rounded-lg border border-border p-2 text-sm"><Link className="font-medium text-link hover:underline" to={`/education/crm/leads/${l.id}`}>{locale === 'bn' && l.name_bn ? l.name_bn : l.name}</Link>
                                <p className="text-xs text-muted">{l.lead_no} · {l.course ? nm(l.course, locale) : nm(l.source, locale)}</p></li>))}
                            {c.leads.length === 0 && <li className="text-xs text-muted">{t('crm.none')}</li>}
                        </ul>
                    </Card>))}
            </div>
        </div>
    );
}
export { LeadFormDialog };
