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
import { ACCENTS, emptyFilters, type Avail, type FilterState, type Options, type Overview, type Prefs } from './types';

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

function Stat({ label, children, testId, tone = 'neutral' }: { label: string; children: React.ReactNode; testId?: string; tone?: string }) {
    return (
        <div className="ov-stat" style={{ ['--accent' as string]: TONES[tone] ?? TONES.neutral }}>
            <p className="ov-stat-label">{label}</p>
            <p className="t-kpi tnum mt-2 break-words" data-testid={testId}>{children}</p>
        </div>
    );
}

function PerfChart({ rows, labels }: { rows: { id: string; name: string; income: number; expense: number }[]; labels: { income: string; expense: string; empty: string } }) {
    const max = Math.max(0, ...rows.flatMap((r) => [r.income, r.expense]));
    if (rows.length === 0 || max <= 0) return <p className="ov-perf-empty">{labels.empty}</p>;
    return (
        <div data-testid="perf-chart">
            <div className="ov-perf-bars" role="img" aria-label={rows.map((r) => `${r.name}: ${labels.income} ${r.income}, ${labels.expense} ${r.expense}`).join('; ')}>
                {rows.map((r) => (
                    <div key={r.id} className="ov-perf-col" title={`${r.name}\n${labels.income}: ${r.income.toLocaleString()}\n${labels.expense}: ${r.expense.toLocaleString()}`}>
                        <div className="ov-perf-pair">
                            <span className="ov-bar-inc" style={{ height: `${Math.max(2, (r.income / max) * 100)}%` }} />
                            <span className="ov-bar-exp" style={{ height: `${Math.max(2, (r.expense / max) * 100)}%` }} />
                        </div>
                        <span className="ov-perf-lbl">{r.name}</span>
                    </div>
                ))}
            </div>
            <p className="ov-perf-legend"><i className="ov-bar-inc" />{labels.income}<i className="ov-bar-exp" />{labels.expense}</p>
        </div>
    );
}

function Gauge({ title, rate, total, na }: { title: string; rate: string; total: string; na: string }) {
    return (
        <div className="ov-gauge" data-testid="lead-conversion">
            <svg viewBox="0 0 200 110" aria-hidden="true">
                {Array.from({ length: 17 }, (_, i) => <line key={i} x1="100" y1="12" x2="100" y2="26" strokeWidth="7" strokeLinecap="round" className="ov-tick" transform={`rotate(${-120 + i * 15} 100 100)`} />)}
            </svg>
            <p className="ov-gauge-val">—</p>
            <p className="ov-gauge-sub">{rate}</p>
            <p className="ov-gauge-na">{na}</p>
            <p className="ov-gauge-total">{title}: {total}</p>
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
    const canSimple = can('simple.entry.view');
    const simpleOf = (id: string) => data?.simple?.by_company.find((x) => x.id === id)?.amounts;
    const openSector = (id: string) => {
        try { localStorage.setItem('lsit.sa.filters', JSON.stringify({ range: filters.range === 'custom' ? 'all_time' : filters.range, company: id })); } catch { /* ignore */ }
        nav('/accounts');
    };

    const updated = data ? formatDateTime(data.meta.generated_at, locale) : '';

    const body: Record<string, React.ReactNode> = {
        leads: data?.leads && (
            <div>
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4 xl:grid-cols-6" data-testid="lead-cards">
                    {Object.keys(data.leads.metrics).slice(0, detailed ? 11 : 6).map((k) => (
                        <Stat key={k} tone="lead" label={t(`ov.lead.${k}` as MessageKey)}>{data.leads?.metrics[k] === null ? <span className="text-base font-medium text-muted">{t('ov.a.not_implemented')}</span> : (k === 'conversion_rate' ? `${formatNumber(data.leads!.metrics[k] as number, locale)}%` : formatNumber(data.leads!.metrics[k] as number, locale))}</Stat>
                    ))}
                </div>
                <div className="mt-3"><Unavailable a={data.leads.availability} text={t('ov.leads.none')} />{data.leads.drilldown && <Button variant="secondary" onClick={() => go(data.leads!.drilldown!.to)} data-testid="lead-open">{t('ov.leads.open')}</Button>}</div>
            </div>
        ),
        lead_sources: data?.lead_sources && (
            <div>
                <ul className="ov-src-grid" data-testid="lead-source-tiles">
                    {data.lead_sources.sources && data.lead_sources.sources.length > 0
                        ? data.lead_sources.sources.map((x) => <li key={x.key} className="ov-src"><b>{formatNumber(x.leads, locale)}</b><span>{locale === 'bn' && x.name_bn ? x.name_bn : x.name}</span></li>)
                        : data.lead_sources.registry_defaults.map((k) => <li key={k} className="ov-src"><b>—</b><span>{t(`ov.src.${k}` as MessageKey)}</span></li>)}
                </ul>
                {data.lead_sources.cost && (
                    <p className="mt-3 text-sm" data-testid="lead-cost">{data.lead_sources.cost.available
                        ? <>{t('ov.src.cost')}: <b className="tnum">{data.lead_sources.cost.spent}</b> · {t('ov.src.costCpl')}: <b className="tnum">{data.lead_sources.cost.cost_per_lead}</b></>
                        : <span className="text-muted">{t('ov.src.costNone')}</span>}</p>)}
                <div className="mt-3"><Unavailable a={data.lead_sources.availability} text={t('ov.src.none')} /></div>
            </div>
        ),
        financials: data?.simple && (
            <div data-testid="fin-section">
                <div className="ov-combined ov-combined-strip">
                    <p className="ov-combined-title">{filters.company ? nm(options?.companies.find((c) => c.id === filters.company) ?? { name: '—', name_bn: null }) : t('ov.fin.combined')}</p>
                    <p className="ov-combined-sub">{t(`ov.range.${filters.range}` as MessageKey)}{data.meta.filters.from ? ` · ${data.meta.filters.from} → ${data.meta.filters.to}` : ''}</p>
                </div>
                {data.simple.amounts === null ? (
                    <Unavailable a={data.simple.availability} text={t('ov.fin.restricted')} />
                ) : (
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <Stat tone="revenue" label={t('sa.income')} testId="fin-income"><Money v={data.simple.amounts.collected} /></Stat>
                        <Stat tone="expense" label={t('sa.expense')} testId="fin-expense"><Money v={data.simple.amounts.expenses} /></Stat>
                        <Stat tone="profit" label={t('sa.profit')} testId="fin-profit"><Money v={data.simple.amounts.profit} /></Stat>
                        <Stat tone="hold" label={t('sa.dues')} testId="fin-dues"><Money v={data.simple.amounts.dues} /></Stat>
                    </div>
                )}
                {data.simple.amounts && (
                    <div className="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-3">
                        <div className="ov-panel lg:col-span-2">
                            <h4 className="ov-panel-h">{t('ov.perf.title')}</h4>
                            <p className="ov-panel-sub">{t('ov.perf.sub')}</p>
                            <PerfChart
                                labels={{ income: t('ov.perf.income'), expense: t('ov.perf.expense'), empty: t('ov.perf.empty') }}
                                rows={(data.companies ?? []).map((c) => ({ id: c.id, name: nm(c), income: Number(simpleOf(c.id)?.collected ?? 0), expense: Number(simpleOf(c.id)?.expenses ?? 0) }))}
                            />
                        </div>
                        <div className="ov-panel">
                            <h4 className="ov-panel-h">{t('ov.conv.title')}</h4>
                            <Gauge title={t('ov.conv.total')} rate={t('ov.conv.rate')} total="—" na={t('ov.a.not_implemented')} />
                        </div>
                    </div>
                )}
                {data.simple.amounts && (data.simple.pending_requests || data.simple.amounts.held || data.simple.receivables) && (
                    <div className="mt-3 flex flex-wrap items-center gap-x-6 gap-y-1 text-sm" data-testid="fin-extra">
                        {data.simple.pending_requests && <span data-testid="fin-pending">{t('fin.dash.pending')}: <strong>{data.simple.pending_requests.count}</strong> (<Money v={data.simple.pending_requests.total} />){data.simple.pending_requests.count > 0 && canSimple && <button type="button" className="ml-2 text-link hover:underline" onClick={() => go('/finance/expenses')}>{t('fin.expenses.title')}</button>}</span>}
                        {data.simple.receivables && <span data-testid="fin-receivables">{t('bil.ov.receivables')}: <Money v={data.simple.receivables.total} /> ({t('bil.ov.overdue')}: <Money v={data.simple.receivables.overdue} />){canSimple && <button type="button" className="ml-2 text-link hover:underline" onClick={() => go('/finance/receivables')}>{t('nav.fin_receivables')}</button>}</span>}
                        {data.simple.customer_advances !== undefined && data.simple.customer_advances !== '0.00' && <span data-testid="fin-advances">{t('bil.ov.advances')}: <Money v={data.simple.customer_advances} /></span>}
                        {data.simple.amounts.held !== undefined && <span data-testid="fin-held">{t('fin.dash.held')}: <Money v={data.simple.amounts.held} /></span>}
                    </div>
                )}
                <div className="mt-3 flex flex-wrap items-center gap-3 text-xs text-muted">
                    <span>{t('sa.basis')}</span>
                    {canSimple && <Button variant="secondary" onClick={() => go('/accounts')}>{t('ov.fin.open')}</Button>}
                </div>
            </div>
        ),
        companies: data?.companies && (
            data.companies.length === 0 ? <EmptyState title={t('ov.co.empty')} icon="building" /> : (
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3" data-testid="company-panels">
                    {data.companies.map((c, i) => (
                        <article key={c.id} className="ov-co" style={{ ['--accent' as string]: ACCENTS[i % ACCENTS.length] }}>
                            <header className="ov-co-head">
                                <span className="ov-co-dot" aria-hidden="true" />
                                <h3 className="min-w-0 flex-1 truncate">{nm(c)}</h3>
                            </header>
                            <ul className="ov-co-rows">
                                <li><span>{t('ov.co.branches')}</span><b>{formatNumber(c.branches_count, locale)}</b></li>
                                <li><span>{t('ov.co.managers')}</span><b>{c.managers.count === null ? t('ov.a.restricted') : formatNumber(c.managers.count, locale)}</b></li>
                                <li><span>{t('ov.co.leads')}</span>{c.leads?.metrics ? <b data-testid={`co-leads-${c.id}`}>{formatNumber(c.leads.metrics.total as number, locale)}</b> : <b className="ov-co-na">{t(c.leads?.availability === 'restricted' ? 'ov.a.restricted' : 'ov.a.not_implemented')}</b>}</li>
                                {c.education && <li data-testid={`edu-courses-${c.id}`}><span>{t('edu.coursesActive')}</span><b>{formatNumber(c.education.metrics.courses_active, locale)}</b></li>}
                                {c.education && <li><span>{t('edu.batchesRunning')}</span><b>{formatNumber(c.education.metrics.batches_active, locale)}</b></li>}
                                {detailed && <li><span>{t('ov.co.daily')}</span><b className="ov-co-na">{t('ov.a.not_implemented')}</b></li>}
                            </ul>
                            <dl className="ov-co-tiles">
                                <div><dt>{t('sa.income')}</dt><dd><Money v={simpleOf(c.id)?.collected} strong /></dd></div>
                                <div><dt>{t('sa.expense')}</dt><dd><Money v={simpleOf(c.id)?.expenses} strong /></dd></div>
                                <div><dt>{t('sa.profit')}</dt><dd><Money v={simpleOf(c.id)?.profit} strong /></dd></div>
                                <div><dt>{t('sa.dues')}</dt><dd><Money v={simpleOf(c.id)?.dues} strong /></dd></div>
                            </dl>
                            <footer className="ov-co-foot">
                                <span>{c.business_type ? nm(c.business_type) : '—'}</span>
                                {canSimple ? <button type="button" onClick={() => openSector(c.id)} className="font-semibold" style={{ color: 'var(--accent)' }}>{t('ov.co.view')}</button> : <Link to={c.drilldown.to}>{t('ov.co.view')}</Link>}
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
                        { key: 'l', header: t('ov.br.leads'), render: (r) => (r.leads?.metrics ? <span className="tnum">{formatNumber(r.leads.metrics.total as number, locale)}</span> : <span className="text-muted">{t('ov.a.not_implemented')}</span>) },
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
                {data.alerts.items.filter((a) => !['draft_journals', 'books_not_initialized', 'no_open_period'].includes(a.key)).length === 0 ? <EmptyState title={t('ov.al.empty')} icon="check" /> : (
                    <ul className="divide-y divide-border" data-testid="alert-list">
                        {data.alerts.items.filter((a) => !['draft_journals', 'books_not_initialized', 'no_open_period'].includes(a.key)).map((a, i) => (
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
            <div className="ov-bar" data-testid="filter-bar" role="search" aria-label={t('ov.f.range')}>
                <div className="ov-bar-row">
                    <label className="ov-field ov-inline">{t('ov.f.range')}
                        <SelectInput value={filters.range} onChange={(e) => set({ range: e.target.value })} data-testid="range-select">
                            {(options?.ranges ?? ['today', 'yesterday', 'this_week', 'this_month', 'previous_month', 'this_year', 'all_time', 'custom']).map((r) => <option key={r} value={r}>{t(`ov.range.${r}` as MessageKey)}</option>)}
                        </SelectInput>
                    </label>
                    {filters.range === 'custom' && (
                        <>
                            <label className="ov-field ov-inline">{t('ov.f.from')}<DateInput value={filters.from} max={filters.to || undefined} onChange={(e) => set({ from: e.target.value })} /></label>
                            <label className="ov-field ov-inline">{t('ov.f.to')}<DateInput value={filters.to} min={filters.from || undefined} onChange={(e) => set({ to: e.target.value })} /></label>
                        </>
                    )}
                    <label className="ov-field ov-inline">{t('ov.f.company')}
                        <SelectInput value={filters.company} onChange={(e) => set({ company: e.target.value, branch: '' })} data-testid="company-select">
                            <option value="">{t('ov.f.all')}</option>
                            {(options?.companies ?? []).map((c) => <option key={c.id} value={c.id}>{nm(c)}</option>)}
                        </SelectInput>
                    </label>
                    <label className="ov-field ov-inline">{t('ov.f.branch')}
                        <SelectInput value={filters.branch} onChange={(e) => set({ branch: e.target.value })}>
                            <option value="">{t('ov.f.all')}</option>
                            {branches.map((b) => <option key={b.id} value={b.id}>{nm(b)}</option>)}
                        </SelectInput>
                    </label>
                    <span className="ov-bar-spacer" />
                    {data && <span className="ov-bar-meta" data-testid="last-updated">{t('ov.updated', { time: updated })}</span>}
                    <Button variant="secondary" loading={loading} onClick={() => void load(true)}>{t('ov.refresh')}</Button>
                    <Button variant="secondary" onClick={() => setCustomize((v) => !v)} aria-expanded={customize}>{t('ov.customize')}</Button>
                    <Button variant="secondary" onClick={() => window.print()} title={t('ov.exportSoon')}>{t('ov.print')}</Button>
                </div>
                <details className="ov-more">
                    <summary>{t('ov.f.more')} · {t('ov.basis')}</summary>
                    <div className="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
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
                        <label className="ov-field">{t('ov.f.category')}<SelectInput disabled><option>{t('ov.f.notApplicable')}</option></SelectInput></label>
                        <label className="ov-field">{t('ov.f.source')}<SelectInput disabled><option>{t('ov.f.notApplicable')}</option></SelectInput></label>
                    </div>
                    <ul className="mt-3 list-disc space-y-0.5 pl-5 text-xs text-muted"><li>{t('ov.basis.period')}</li><li>{t('ov.basis.balance')}</li><li>{t('ov.basis.backlog')}</li></ul>
                    <button type="button" className="ov-clear mt-2 text-xs font-semibold text-link underline underline-offset-2" onClick={() => { setFilters(emptyFilters); void setContext(null, null); }}>{t('ov.f.clear')}</button>
                </details>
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
