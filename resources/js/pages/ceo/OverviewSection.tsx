import { DataTable } from '@/components/DataTable';
import { EmptyState, ErrorState, Notice, Skeleton } from '@/components/States';
import { Icon } from '@/components/Icons';
import { Button, Card, DateInput, SelectInput, StatusBadge } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { formatDateTime, formatNumber, localName } from '@/lib/format';
import { groupMoney } from '@/lib/money';
import { en, type MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { ACCENTS, emptyFilters, type Amounts, type Avail, type FilterState, type Options, type Overview, type Prefs } from './types';

const FKEY = 'lsit.ceo.filters';
const BOOK_KEY = 'lsit.acc.book';
const SECTION_ORDER = ['leads', 'lead_sources', 'financials', 'companies', 'categories', 'branches', 'managers', 'alerts', 'details'];
const hasKey = (k: string): k is MessageKey => k in en;

function loadFilters(): FilterState {
    try {
        return { ...emptyFilters, ...(JSON.parse(localStorage.getItem(FKEY) ?? '{}') as Partial<FilterState>) };
    } catch {
        return emptyFilters;
    }
}

function query(f: FilterState): string {
    const p = new URLSearchParams({ range: f.range });
    if (f.range === 'custom') {
        if (f.from) p.set('from', f.from);
        if (f.to) p.set('to', f.to);
    }
    (['company', 'branch', 'business_type', 'manager'] as const).forEach((k) => f[k] && p.set(k, f[k]));
    return p.toString();
}

export function AvailBadge({ a }: { a: Avail }) {
    const { t } = useApp();
    const tone = a === 'available' ? 'success' : a === 'partially_available' || a === 'restricted' ? 'warning' : a === 'error' ? 'danger' : 'neutral';
    return <StatusBadge tone={tone}>{t(`ov.a.${a}` as MessageKey)}</StatusBadge>;
}

function Money({ v, strong = false }: { v: string | null | undefined; strong?: boolean }) {
    if (v === null || v === undefined) return <span className="text-muted">—</span>;
    const g = groupMoney(v);
    return <span className={`tnum ${g.startsWith('-') ? 'text-danger-fg' : ''} ${strong ? 'font-semibold' : ''}`}>৳ {g}</span>;
}

function Unavailable({ a, text }: { a: Avail; text: string }) {
    return (
        <div className="flex flex-wrap items-center gap-3 rounded-lg border border-dashed border-border-strong bg-surface-2 px-4 py-3 text-sm text-muted">
            <AvailBadge a={a} /><span>{text}</span>
        </div>
    );
}

const TONES: Record<string, string> = { revenue: '#059669', expense: '#e11d48', profit: '#4f46e5', cash: '#0d9488', hold: '#d97706', lead: '#2563eb', neutral: '#64748b' };
const FIN_TONE: Record<string, string> = { revenue: 'revenue', other_income: 'revenue', expenses: 'expense', net_profit: 'profit', receivables: 'lead', payables: 'hold', cash: 'cash', bank: 'cash', mfs: 'cash', customer_advances: 'hold', govt_fees: 'hold', client_funds: 'hold' };

function Stat({ label, children, testId, tone = 'neutral' }: { label: string; children: React.ReactNode; testId?: string; tone?: string }) {
    return (
        <div className="ov-stat" style={{ ['--accent' as string]: TONES[tone] ?? TONES.neutral }}>
            <p className="ov-stat-label">{label}</p>
            <p className="t-kpi tnum mt-2 break-words" data-testid={testId}>{children}</p>
        </div>
    );
}

export default function OverviewSection() {
    const { t, locale, can, toast, me, setContext } = useApp();
    const nav = useNavigate();
    const [stored, setFilters] = useState<FilterState>(loadFilters);
    // Company and branch follow the header selector (one shared scope), so changing either place updates both.
    const ctxCompany = me?.context.company_id ?? '';
    const ctxBranch = me?.context.branch_id ?? '';
    const filters = useMemo<FilterState>(() => ({ ...stored, company: ctxCompany, branch: ctxBranch }), [stored, ctxCompany, ctxBranch]);
    const [options, setOptions] = useState<Options | null>(null);
    const [prefs, setPrefs] = useState<Prefs | null>(null);
    const [data, setData] = useState<Overview | null>(null);
    const [error, setError] = useState<ApiError | null>(null);
    const [loading, setLoading] = useState(true);
    const [customize, setCustomize] = useState(false);
    const inflight = useRef(false);
    const filtersRef = useRef(filters);
    filtersRef.current = filters;
    const [rev, setRev] = useState(0);

    const load = useCallback(async (manual = false) => {
        if (inflight.current) return; // never overlap requests
        inflight.current = true;
        setLoading(true);
        try {
            const qs = query(filtersRef.current) + (manual ? '&refresh=1' : '');
            setData(await api<Overview>('GET', `/ceo/overview?${qs}`));
            setError(null);
        } catch (e) {
            const err = e instanceof ApiError ? e : new ApiError(0, 'error', 'Error');
            if (err.status === 422) {
                // A stale or invalid filter (for example a removed branch) is cleared instead of failing the page.
                setFilters(emptyFilters);
                localStorage.removeItem(FKEY);
                void setContext(null, null);
                toast('info', t('ov.err.filter'));
            } else setError(err);
        } finally {
            inflight.current = false;
            setLoading(false);
        }
    }, [t, toast, setContext]);

    useEffect(() => {
        localStorage.setItem(FKEY, JSON.stringify({ ...filters, company: '', branch: '' }));
        void load();
    }, [filters, load, rev]);

    useEffect(() => {
        api<{ data: Options }>('GET', '/ceo/overview/filters').then((r) => setOptions(r.data)).catch(() => undefined);
        api<{ data: Prefs }>('GET', '/ceo/overview/preferences').then((r) => setPrefs(r.data)).catch(() => undefined);
    }, []);

    // Auto refresh: every N seconds, on tab focus, paused while hidden.
    const every = (data?.meta.refresh_seconds ?? 60) * 1000;
    useEffect(() => {
        const tick = () => document.visibilityState === 'visible' && void load();
        const id = window.setInterval(tick, every);
        const onVis = () => document.visibilityState === 'visible' && void load();
        document.addEventListener('visibilitychange', onVis);
        window.addEventListener('focus', onVis);
        return () => {
            window.clearInterval(id);
            document.removeEventListener('visibilitychange', onVis);
            window.removeEventListener('focus', onVis);
        };
    }, [every, load]);

    const set = (patch: Partial<FilterState>) => {
        const { company, branch, ...rest } = patch;
        if (Object.keys(rest).length) setFilters((f) => ({ ...f, ...rest }));
        if (company !== undefined || branch !== undefined) void setContext((company ?? filters.company) || null, branch !== undefined ? branch || null : company !== undefined ? null : filters.branch || null);
    };
    const branches = useMemo(() => (options?.branches ?? []).filter((b) => !filters.company || b.company === filters.company), [options, filters.company]);
    const nm = (x: { name: string; name_bn: string | null }) => localName(x, locale);

    const savePrefs = async (patch: Partial<Prefs>) => {
        try {
            const r = await api<{ data: Prefs }>('PUT', '/ceo/overview/preferences', patch);
            setPrefs(r.data);
            toast('success', t('ov.saved'));
        } catch { toast('error', t('ov.err.title')); }
    };
    const resetPrefs = async () => {
        try {
            const r = await api<{ data: Prefs }>('DELETE', '/ceo/overview/preferences');
            setPrefs(r.data);
            toast('success', t('ov.resetDone'));
        } catch { toast('error', t('ov.err.title')); }
    };

    const order = (prefs?.sections ?? SECTION_ORDER).filter((s) => SECTION_ORDER.includes(s));
    SECTION_ORDER.forEach((s) => !order.includes(s) && order.push(s));
    const hidden = prefs?.hidden ?? [];
    const detailed = prefs?.density === 'detailed';
    const move = (s: string, d: -1 | 1) => {
        const i = order.indexOf(s), j = i + d;
        if (j < 0 || j >= order.length) return;
        const next = [...order];
        [next[i], next[j]] = [next[j], next[i]];
        void savePrefs({ sections: next });
    };

    // Drill-downs open only pages that already exist; accounting pages remember the book that was clicked.
    const go = (to: string, book?: string | null) => {
        if (book) localStorage.setItem(BOOK_KEY, book);
        nav(to);
    };
    const canFin = can('accounting.statement.view');

    const updated = data ? formatDateTime(data.meta.generated_at, locale) : '';
    const fin = data?.financials;
    const finKeys: (keyof Amounts)[] = ['revenue', 'other_income', 'expenses', 'net_profit', 'receivables', 'payables', 'cash', 'bank', 'mfs', 'customer_advances', 'govt_fees', 'client_funds'];

    const body: Record<string, React.ReactNode> = {
        leads: data?.leads && (
            <div>
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4 xl:grid-cols-6" data-testid="lead-cards">
                    {Object.keys(data.leads.metrics).slice(0, detailed ? 11 : 6).map((k) => (
                        <Stat key={k} tone="lead" label={t(`ov.lead.${k}` as MessageKey)}>{data.leads?.metrics[k] === null ? <span className="text-base font-medium text-muted">{t('ov.a.not_implemented')}</span> : formatNumber(data.leads!.metrics[k] as number, locale)}</Stat>
                    ))}
                </div>
                <div className="mt-3"><Unavailable a={data.leads.availability} text={t('ov.leads.none')} /></div>
            </div>
        ),
        lead_sources: data?.lead_sources && (
            <Card>
                <Unavailable a={data.lead_sources.availability} text={t('ov.src.none')} />
                <p className="mt-3 text-xs font-medium text-muted">{t('ov.src.defaults')}</p>
                <ul className="mt-2 flex flex-wrap gap-2">
                    {data.lead_sources.registry_defaults.map((k) => <li key={k}><StatusBadge tone="neutral">{t(`ov.src.${k}` as MessageKey)}</StatusBadge></li>)}
                </ul>
            </Card>
        ),
        financials: fin && (
            <div data-testid="fin-section">
                <div className="mb-3 flex flex-wrap items-center gap-3 text-sm">
                    <AvailBadge a={fin.availability} />
                    <span className="text-muted">{t('ov.fin.included', { n: formatNumber(fin.included_companies.length, locale) })}</span>
                    {fin.excluded_companies.length > 0 && <span className="text-muted">{t('ov.fin.excluded', { n: formatNumber(fin.excluded_companies.length, locale) })}</span>}
                    {canFin && <Button variant="secondary" onClick={() => go('/accounting/reports')}>{t('ov.fin.open')}</Button>}
                </div>
                {fin.availability === 'partially_available' && <div className="mb-3"><Notice tone="warning">{t('ov.fin.partial')}</Notice></div>}
                {fin.amounts === null ? (
                    <Unavailable a={fin.availability} text={fin.availability === 'restricted' ? t('ov.fin.restricted') : t('ov.fin.none')} />
                ) : (
                    <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                        {finKeys.slice(0, detailed ? 12 : 8).map((k) => <Stat key={k} tone={FIN_TONE[k]} label={t(`ov.fin.${k}` as MessageKey)} testId={`fin-${k}`}><Money v={fin.amounts![k]} /></Stat>)}
                        <Stat tone="neutral" label={t('ov.fin.collection')}><span className="text-base font-medium text-muted">{t('ov.a.not_implemented')}</span></Stat>
                        <Stat tone="cash" label={t('ov.fin.treasury')}>
                            {fin.central_treasury.amounts ? <Money v={fin.central_treasury.amounts.cash_total} /> : <span className="text-base font-medium text-muted">{t(fin.central_treasury.availability === 'not_applicable' ? 'ov.a.not_applicable' : 'ov.a.not_configured')}</span>}
                        </Stat>
                    </div>
                )}
                <p className="mt-3 text-xs text-muted">{t('ov.fin.collectionNa')} {t('ov.fin.consolidation')}</p>
            </div>
        ),
        companies: data?.companies && (
            data.companies.length === 0 ? <EmptyState title={t('ov.co.empty')} icon="building" /> : (
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3" data-testid="company-panels">
                    {data.companies.map((c, i) => (
                        <article key={c.id} className="overflow-hidden rounded-xl border border-border bg-surface shadow-[var(--shadow)]" style={{ borderTop: `4px solid ${ACCENTS[i % ACCENTS.length]}` }}>
                            <header className="flex items-center gap-3 px-4 pt-3">
                                <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-sm font-semibold text-white" style={{ background: ACCENTS[i % ACCENTS.length] }} aria-hidden="true">{Array.from(nm(c))[0]?.toUpperCase()}</span>
                                <div className="min-w-0 flex-1"><h3 className="truncate text-sm font-semibold">{nm(c)}</h3><p className="truncate text-xs text-muted">{c.business_type ? nm(c.business_type) : '—'} · {c.code}</p></div>
                                <AvailBadge a={c.financial.availability} />
                            </header>
                            <dl className="grid grid-cols-2 gap-x-4 gap-y-2 px-4 py-3 text-sm">
                                <div><dt className="text-xs text-muted">{t('ov.fin.revenue')}</dt><dd><Money v={c.financial.amounts?.revenue} strong /></dd></div>
                                <div><dt className="text-xs text-muted">{t('ov.fin.net_profit')}</dt><dd><Money v={c.financial.amounts?.net_profit} strong /></dd></div>
                                <div><dt className="text-xs text-muted">{t('ov.fin.expenses')}</dt><dd><Money v={c.financial.amounts?.expenses} /></dd></div>
                                <div><dt className="text-xs text-muted">{t('ov.fin.cash_total')}</dt><dd><Money v={c.financial.amounts?.cash_total} /></dd></div>
                                {detailed && <div><dt className="text-xs text-muted">{t('ov.fin.receivables')}</dt><dd><Money v={c.financial.amounts?.receivables} /></dd></div>}
                                {detailed && <div><dt className="text-xs text-muted">{t('ov.fin.payables')}</dt><dd><Money v={c.financial.amounts?.payables} /></dd></div>}
                                <div><dt className="text-xs text-muted">{t('ov.co.branches')}</dt><dd className="tnum">{formatNumber(c.branches_count, locale)}</dd></div>
                                <div><dt className="text-xs text-muted">{t('ov.co.managers')}</dt><dd className="tnum">{c.managers.count === null ? <span className="text-muted">{t('ov.a.restricted')}</span> : formatNumber(c.managers.count, locale)}</dd></div>
                                <div><dt className="text-xs text-muted">{t('ov.co.leads')}</dt><dd className="text-muted">{t('ov.a.not_implemented')}</dd></div>
                                <div><dt className="text-xs text-muted">{t('ov.co.daily')}</dt><dd className="text-muted">{t('ov.a.not_implemented')}</dd></div>
                            </dl>
                            <footer className="flex items-center justify-between border-t border-border px-4 py-2.5 text-xs">
                                <span className="text-muted">{t('ov.co.sectorNa')}</span>
                                <Link to={c.drilldown.to} className="font-medium text-link hover:underline">{t('ov.co.view')}</Link>
                            </footer>
                        </article>
                    ))}
                </div>
            )
        ),
        categories: data?.categories && <Card><Unavailable a={data.categories.availability} text={t('ov.cat.none')} /><p className="mt-3 text-xs text-muted">{t('ov.cat.notAllocated')}</p></Card>,
        branches: data?.branches && (
            <Card flush>
                <DataTable
                    caption={t('ov.s.branches')}
                    rows={data.branches.rows}
                    rowKey={(r) => r.id}
                    pageSize={8}
                    empty={{ title: t('ov.br.empty'), icon: 'branch' }}
                    columns={[
                        { key: 'n', header: t('ov.br.name'), render: (r) => <span className="font-medium">{nm(r)}<span className="block text-xs font-normal text-muted">{r.code}</span></span> },
                        { key: 'c', header: t('ov.br.company'), render: (r) => nm(r.company) },
                        { key: 'm', header: t('ov.br.managers'), render: (r) => (r.managers === null ? <span className="text-muted">{t('ov.a.restricted')}</span> : r.managers.length ? r.managers.map((m) => (typeof m === 'string' ? m : nm(m))).join(', ') : '—') },
                        { key: 'r', header: t('ov.br.revenue'), className: 'text-right', render: (r) => <Money v={r.financial.amounts?.revenue} /> },
                        { key: 'e', header: t('ov.br.expenses'), className: 'text-right', render: (r) => <Money v={r.financial.amounts?.expenses} /> },
                        { key: 'p', header: t('ov.br.profit'), className: 'text-right', render: (r) => <Money v={r.financial.amounts?.net_profit} /> },
                        { key: 'l', header: t('ov.br.leads'), render: () => <span className="text-muted">{t('ov.a.not_implemented')}</span> },
                    ]}
                />
            </Card>
        ),
        managers: data?.managers && (
            data.managers.availability === 'restricted' ? <Unavailable a="restricted" text={t('ov.mg.restricted')} /> : (
                <Card flush>
                    <DataTable
                        caption={t('ov.s.managers')}
                        rows={data.managers.rows}
                        rowKey={(r) => r.id}
                        pageSize={8}
                        empty={{ title: t('ov.mg.empty'), icon: 'users' }}
                        columns={[
                            { key: 'n', header: t('ov.mg.name'), render: (r) => <span className="font-medium">{nm(r)}</span> },
                            { key: 's', header: t('ov.mg.scope'), render: (r) => (r.roles ?? []).map((x) => (x.branch ? nm(x.branch) : x.company ? nm(x.company) : '')).filter(Boolean).join(', ') || '—' },
                            { key: 'a', header: t('ov.mg.last'), render: (r) => (r.last_activity_at ? formatDateTime(r.last_activity_at, locale) : '—') },
                            { key: 'st', header: t('ov.mg.status'), render: (r) => <StatusBadge tone={r.status === 'active' ? 'success' : 'warning'}>{t(`user.status.${r.status}` as MessageKey)}</StatusBadge> },
                        ]}
                    />
                    <p className="border-t border-border px-5 py-2.5 text-xs text-muted">{t('ov.mg.unavailable')}</p>
                </Card>
            )
        ),
        alerts: data?.alerts && (
            <Card flush>
                {data.alerts.items.length === 0 ? <EmptyState title={t('ov.al.empty')} icon="check" /> : (
                    <ul className="divide-y divide-border" data-testid="alert-list">
                        {data.alerts.items.map((a, i) => (
                            <li key={`${a.key}-${a.company}-${i}`} className="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm">
                                <span className="min-w-0"><span className="font-medium">{hasKey(`ov.al.${a.key}`) ? t(`ov.al.${a.key}` as MessageKey) : a.key}</span>{a.count > 1 && <span className="tnum"> ({formatNumber(a.count, locale)})</span>}{a.company_name && <span className="text-muted"> · {a.company_name}</span>}</span>
                                <Button variant="secondary" onClick={() => go(a.to, a.book)}>{t('ov.al.open')}</Button>
                            </li>
                        ))}
                    </ul>
                )}
                <div className="border-t border-border px-5 py-3 text-xs text-muted">
                    <p className="mb-1.5 font-medium">{t('ov.al.pending')}</p>
                    <ul className="flex flex-wrap gap-1.5">{data.alerts.not_implemented.map((n) => <li key={n.key}><StatusBadge tone="neutral">{n.key.replaceAll('_', ' ')}</StatusBadge></li>)}</ul>
                </div>
            </Card>
        ),
        details: data && (
            <details className="group rounded-xl border border-border bg-surface shadow-[var(--shadow)]">
                <summary className="flex cursor-pointer list-none items-center justify-between gap-3 rounded-xl px-5 py-3.5">
                    <span><span className="block text-base font-semibold">{t('ov.det.title')}</span><span className="block text-xs text-muted">{t('ov.det.hint')}</span></span>
                    <Icon name="chevronDown" size={16} className="shrink-0 text-muted transition-transform group-open:rotate-180" />
                </summary>
                <div className="space-y-4 border-t border-border px-5 py-4">
                    {Object.entries(data.catalog).map(([mod, metrics]) => (
                        <div key={mod}>
                            <p className="mb-1 text-sm font-semibold capitalize">{t('ov.det.module', { name: mod })}</p>
                            <ul className="space-y-1 text-xs text-muted">
                                {Object.entries(metrics).map(([k, [kind, def]]) => <li key={k}><code className="text-fg">{k}</code> · <StatusBadge tone="neutral">{t(`ov.kind.${kind}` as MessageKey)}</StatusBadge> {def}</li>)}
                            </ul>
                        </div>
                    ))}
                </div>
            </details>
        ),
    };

    const visible = order.filter((s) => !hidden.includes(s));

    return (
        <section aria-label={t('ov.title')} className="space-y-5" data-testid="ceo-overview">
            <div className="ov-hero" data-testid="filter-bar" role="search" aria-label={t('ov.f.range')}>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="ov-hero-title">{t('ov.title')}</h2>
                <div className="flex flex-wrap items-center gap-2 text-xs ov-hero-meta">
                    {data && <span data-testid="last-updated">{t('ov.updated', { time: updated })}</span>}
                    <span>· {t('ov.auto', { n: data?.meta.refresh_seconds ?? 60 })}</span>
                    <Button variant="secondary" loading={loading} onClick={() => void load(true)}>{t('ov.refresh')}</Button>
                    <Button variant="secondary" onClick={() => setCustomize((v) => !v)} aria-expanded={customize}>{t('ov.customize')}</Button>
                    <Button variant="secondary" onClick={() => window.print()} title={t('ov.exportSoon')}>{t('ov.print')}</Button>
                </div>
            </div>

            <div className="ov-filters">
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <label className="ov-field">{t('ov.f.range')}
                        <SelectInput value={filters.range} onChange={(e) => set({ range: e.target.value })} data-testid="range-select">
                            {(options?.ranges ?? ['today', 'yesterday', 'this_week', 'this_month', 'previous_month', 'this_year', 'all_time', 'custom']).map((r) => <option key={r} value={r}>{t(`ov.range.${r}` as MessageKey)}</option>)}
                        </SelectInput>
                    </label>
                    {filters.range === 'custom' && (
                        <>
                            <label className="ov-field">{t('ov.f.from')}<DateInput value={filters.from} max={filters.to || undefined} onChange={(e) => set({ from: e.target.value })} /></label>
                            <label className="ov-field">{t('ov.f.to')}<DateInput value={filters.to} min={filters.from || undefined} onChange={(e) => set({ to: e.target.value })} /></label>
                        </>
                    )}
                    <label className="ov-field">{t('ov.f.company')}
                        <SelectInput value={filters.company} onChange={(e) => set({ company: e.target.value, branch: '' })} data-testid="company-select">
                            <option value="">{t('ov.f.all')}</option>
                            {(options?.companies ?? []).map((c) => <option key={c.id} value={c.id}>{nm(c)}</option>)}
                        </SelectInput>
                    </label>
                    <label className="ov-field">{t('ov.f.branch')}
                        <SelectInput value={filters.branch} onChange={(e) => set({ branch: e.target.value })}>
                            <option value="">{t('ov.f.all')}</option>
                            {branches.map((b) => <option key={b.id} value={b.id}>{nm(b)}</option>)}
                        </SelectInput>
                    </label>
                    <label className="ov-field">{t('ov.f.type')}
                        <SelectInput value={filters.business_type} onChange={(e) => set({ business_type: e.target.value })}>
                            <option value="">{t('ov.f.all')}</option>
                            {(options?.business_types ?? []).map((b) => <option key={b.code} value={b.code}>{nm(b)}</option>)}
                        </SelectInput>
                    </label>
                    <label className="ov-field">{t('ov.f.manager')}
                        <SelectInput value={filters.manager} onChange={(e) => set({ manager: e.target.value })}>
                            <option value="">{t('ov.f.all')}</option>
                            {(options?.managers ?? []).map((m) => <option key={m.id} value={m.id}>{nm(m)}</option>)}
                        </SelectInput>
                    </label>
                    <label className="ov-field">{t('ov.f.category')}
                        <SelectInput disabled aria-describedby="na-cat"><option>{t('ov.f.notApplicable')}</option></SelectInput>
                    </label>
                    <label className="ov-field">{t('ov.f.source')}
                        <SelectInput disabled aria-describedby="na-src"><option>{t('ov.f.notApplicable')}</option></SelectInput>
                    </label>
                </div>
                <div className="mt-3 flex flex-wrap items-center justify-between gap-2 text-xs ov-hero-meta">
                    <details><summary className="cursor-pointer font-medium">{t('ov.basis')}</summary>
                        <ul className="mt-1 list-disc space-y-0.5 pl-5"><li>{t('ov.basis.period')}</li><li>{t('ov.basis.balance')}</li><li>{t('ov.basis.backlog')}</li></ul>
                    </details>
                    <button type="button" className="ov-clear font-semibold underline underline-offset-2" onClick={() => { setFilters(emptyFilters); void setContext(null, null); }}>{t('ov.f.clear')}</button>
                </div>
            </div>
            </div>

            {customize && prefs && (
                <Card title={t('ov.customize')} actions={<Button variant="secondary" onClick={() => void resetPrefs()}>{t('ov.reset')}</Button>}>
                    <div className="mb-3 flex items-center gap-2 text-sm">
                        <span className="text-muted">{t('ov.density')}:</span>
                        {(['compact', 'detailed'] as const).map((d) => <Button key={d} variant={prefs.density === d ? 'primary' : 'secondary'} onClick={() => void savePrefs({ density: d })}>{t(`ov.density.${d}` as MessageKey)}</Button>)}
                    </div>
                    <ul className="divide-y divide-border">
                        {order.map((s, i) => (
                            <li key={s} className="flex items-center justify-between gap-2 py-2 text-sm">
                                <span className={hidden.includes(s) ? 'text-muted line-through' : ''}>{t(`ov.s.${s}` as MessageKey)}</span>
                                <span className="flex gap-1">
                                    <Button variant="secondary" disabled={i === 0} onClick={() => move(s, -1)} aria-label={`${t('ov.up')}: ${t(`ov.s.${s}` as MessageKey)}`}>↑</Button>
                                    <Button variant="secondary" disabled={i === order.length - 1} onClick={() => move(s, 1)} aria-label={`${t('ov.down')}: ${t(`ov.s.${s}` as MessageKey)}`}>↓</Button>
                                    <Button variant="secondary" onClick={() => void savePrefs({ hidden: hidden.includes(s) ? hidden.filter((h) => h !== s) : [...hidden, s] })}>{hidden.includes(s) ? t('ov.show') : t('ov.hide')}</Button>
                                </span>
                            </li>
                        ))}
                    </ul>
                </Card>
            )}

            {error && !data && <Card><ErrorState onRetry={() => setRev((n) => n + 1)} title={t('ov.err.title')} /></Card>}
            {loading && !data && !error && (
                <div role="status" className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4"><span className="sr-only">{t('common.loading')}</span>{[0, 1, 2, 3].map((i) => <Skeleton key={i} className="h-24 !rounded-xl" />)}</div>
            )}
            {error && data && <Notice tone="warning">{t('ov.err.title')}</Notice>}
            {data && visible.map((s) => body[s] ? (
                <section key={s} aria-label={t(`ov.s.${s}` as MessageKey)} data-section={s} className="ov-section">
                    <h3 className="ov-h">{t(`ov.s.${s}` as MessageKey)}</h3>
                    {body[s]}
                </section>
            ) : null)}
            {data && hidden.length > 0 && <p className="text-xs text-muted">{t('ov.hidden')}: {hidden.map((h) => t(`ov.s.${h}` as MessageKey)).join(', ')}</p>}
        </section>
    );
}
