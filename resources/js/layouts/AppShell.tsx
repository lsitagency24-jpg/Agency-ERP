import { Icon } from '@/components/Icons';
import { ConfirmDialog } from '@/components/ConfirmDialog';
import { Menu, MenuItem } from '@/components/Menu';
import { IconButton } from '@/components/ui';
import { localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import type { NavGroup } from '@/state/types';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';

const navIcon: Record<string, string> = {
    dashboard: 'dashboard', companies: 'building', branches: 'branch', business_types: 'layers', modules: 'layers', audit_logs: 'log', settings: 'settings',
    managers: 'user', employees: 'user', departments: 'building', designations: 'layers', user_management: 'user', roles_permissions: 'shield', active_sessions: 'lock',
    edu_workspace: 'briefcase', edu_my_attendance: 'check', edu_staff_team: 'users', edu_staff_attendance: 'check', edu_salary: 'log', edu_cash: 'briefcase', edu_assign: 'check', edu_tracking: 'users', edu_mgmt_attendance: 'check', edu_budget: 'log', edu_my_work: 'log', edu_daily_reports: 'log', edu_complaints: 'alert', edu_assets: 'briefcase', edu_dashboard: 'dashboard', edu_courses: 'layers', edu_batches: 'users', edu_admission: 'user', edu_students: 'users', edu_attendance: 'check', edu_exams: 'log', edu_certificates: 'shield', edu_monthly_report: 'log', ceo_monthly_reports: 'log', ceo_report_template: 'layers', edu_visitors: 'users', edu_marketing: 'activity', edu_categories: 'layers', edu_payments: 'briefcase', edu_accounts: 'briefcase', edu_expense: 'briefcase', edu_staff: 'user', edu_reports: 'activity', edu_activity: 'log', edu_users: 'shield',
    accounting_overview: 'dashboard', chart_of_accounts: 'layers', cash_bank_accounts: 'briefcase', journal_entries: 'log', general_ledger: 'log', trial_balance: 'activity', opening_balances: 'upload', financial_periods: 'clock', accounting_reports: 'activity',
};

const crumbKey = (path: string): MessageKey | null => {
    const map: Record<string, MessageKey> = {
        '/ceo': 'nav.dashboard', '/admin': 'nav.dashboard', '/manager': 'nav.dashboard', '/employee': 'nav.dashboard',
        '/companies': 'nav.companies', '/branches': 'nav.branches', '/settings': 'nav.settings',
        '/audit-logs': 'nav.audit_logs', '/account': 'top.account',
        '/users': 'nav.user_management', '/managers': 'nav.managers', '/employees': 'nav.employees', '/departments': 'nav.departments',
        '/designations': 'nav.designations', '/roles': 'nav.roles_permissions', '/sessions': 'nav.active_sessions',
        '/accounting': 'nav.accounting_overview', '/accounting/books': 'acc.books.title', '/accounting/accounts': 'nav.chart_of_accounts', '/accounting/financial-accounts': 'nav.cash_bank_accounts',
        '/accounting/journals': 'nav.journal_entries', '/accounting/ledger': 'nav.general_ledger', '/accounting/trial-balance': 'nav.trial_balance',
        '/accounting/opening-balances': 'nav.opening_balances', '/accounting/periods': 'nav.financial_periods', '/accounting/reports': 'nav.accounting_reports',
    };
    return map[path] ?? null;
};

/** Manual sync: drops any browser-side copies of the app files and reloads the newest version. */
async function syncNow(): Promise<void> {
    try {
        if ('caches' in window) await Promise.all((await caches.keys()).map((k) => caches.delete(k)));
    } catch {
        /* nothing cached by the app itself; the reload below still fetches fresh files */
    }
    window.location.reload();
}

const GROUPS_KEY = 'lsit.nav.closedGroups';
const readClosed = (): string[] => {
    try {
        return JSON.parse(localStorage.getItem(GROUPS_KEY) ?? '[]') as string[];
    } catch {
        return [];
    }
};

function Sidebar({ collapsed, mobileOpen, onClose }: { collapsed: boolean; mobileOpen: boolean; onClose: () => void }) {
    const { me, t, locale } = useApp();
    const [plannedOpen, setPlannedOpen] = useState(false);
    const [closed, setClosed] = useState<string[]>(readClosed);
    const { pathname } = useLocation();
    // Inside the education workspace the sidebar shows that company's own menu (same look, same behaviour).
    const inWorkspace = pathname === '/education' || pathname.startsWith('/education/');
    const workspace = inWorkspace ? me?.workspaces?.education ?? [] : [];
    const useWs = workspace.length > 0;
    // The CEO menu lists every company that has a ready workspace; each opens in its own browser tab.
    const hasEdu = (me?.navigation ?? []).some((g) => g.items.some((i) => i.key === 'edu_workspace' && i.status === 'implemented'));
    const eduCos = useFetch<{ data: { companies: { id: string; name: string; name_bn: string | null }[] } }>(hasEdu && !useWs ? '/education/options' : null, [hasEdu, useWs]);
    const wsCompanies = eduCos.data?.data.companies ?? [];
    const allCos = useFetch<{ data: { id: string; name: string; name_bn: string | null }[] }>(hasEdu && !useWs ? '/companies' : null, [hasEdu, useWs]);
    const readyIds = new Set(wsCompanies.map((c) => c.id));
    const waitingCos = (allCos.data?.data ?? []).filter((c) => !readyIds.has(c.id));
    const groups: NavGroup[] = useWs ? workspace : me?.navigation ?? [];

    const planned = useWs ? [] : groups
        .map((g) => ({ group: g.group, items: g.items.filter((i) => i.status === 'planned') }))
        .filter((g) => g.items.length);

    const toggle = (g: string) => {
        const next = closed.includes(g) ? closed.filter((x) => x !== g) : [...closed, g];
        setClosed(next);
        try {
            localStorage.setItem(GROUPS_KEY, JSON.stringify(next));
        } catch {
            /* storage unavailable: the section simply will not be remembered */
        }
    };

    // On mobile the drawer is always "expanded"; the 72px rail only exists on large screens.
    const labelHidden = collapsed ? 'lg:hidden' : '';

    return (
        <>
            {mobileOpen && <div className="fixed inset-0 z-30 bg-black/50 lg:hidden" onClick={onClose} aria-hidden="true" />}
            <aside
                id="sidebar"
                className={`sb-glass fixed inset-y-0 left-0 z-40 flex w-[248px] flex-col bg-navy text-sidebar-fg transition-transform lg:sticky lg:top-0 lg:h-screen lg:translate-x-0 lg:transition-[width] ${
                    mobileOpen ? 'translate-x-0' : '-translate-x-full'
                } ${collapsed ? 'sidebar-collapsed lg:w-[72px]' : 'lg:w-[248px]'}`}
            >
                <div className={`flex h-16 shrink-0 items-center gap-3 border-b border-[var(--sidebar-border)] px-4 ${collapsed ? 'lg:justify-center lg:px-0' : ''}`}>
                    <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-primary text-base font-bold text-white" aria-hidden="true">
                        L
                    </span>
                    <span className={`truncate text-[15px] font-semibold text-white ${labelHidden}`}>{t('app.name')}</span>
                    <button type="button" onClick={onClose} aria-label={t('common.close')} className="ml-auto rounded-lg p-1.5 text-sidebar-muted hover:bg-[var(--sidebar-hover)] hover:text-white lg:hidden">
                        <Icon name="close" size={18} />
                    </button>
                </div>

                <nav aria-label={t('nav.primary')} className="flex-1 overflow-y-auto overflow-x-hidden px-3 py-4">
                    {useWs && (
                        <Link to={me?.home_path ?? '/'} onClick={onClose} className={`mb-3 flex h-9 items-center gap-2 rounded-lg px-3 text-xs font-semibold text-sidebar-muted hover:bg-[var(--sidebar-hover)] hover:text-white ${collapsed ? 'lg:hidden' : ''}`} data-testid="ws-back">
                            <Icon name="chevronDown" size={14} className="rotate-90" />{t('nav.backToMain')}
                        </Link>
                    )}
                    {groups.map((g) => {
                        const active = g.items.filter((i) => i.status === 'implemented' && i.path);
                        const disabled = useWs ? g.items.filter((i) => i.status === 'planned') : [];
                        if (!active.length && !disabled.length) return null;
                        const open = collapsed || !closed.includes(g.group);
                        const label = t(`nav.group.${g.group}` as MessageKey);
                        const hasActive = active.some((i) => pathname === i.path || pathname.startsWith(`${i.path}/`));
                        return (
                            <div key={g.group} className="mb-3">
                                <button
                                    type="button"
                                    aria-expanded={open}
                                    aria-controls={`nav-g-${g.group}`}
                                    onClick={() => toggle(g.group)}
                                    className={`mb-1 flex w-full items-center justify-between rounded-lg px-3 py-1.5 text-[11px] font-semibold uppercase tracking-wider hover:bg-[var(--sidebar-hover)] ${hasActive && !open ? 'text-white' : 'text-sidebar-muted'} ${collapsed ? 'lg:hidden' : ''}`}
                                >
                                    {label}
                                    <Icon name="chevronDown" size={14} className={open ? '' : '-rotate-90'} />
                                </button>
                                {collapsed && <div className="mx-3 mb-2 hidden border-t border-[var(--sidebar-border)] first:hidden lg:block" aria-hidden="true" />}
                                <ul id={`nav-g-${g.group}`} className={`space-y-0.5 ${open ? '' : 'hidden'}`}>
                                    {g.group === 'education_workspace' && !useWs && wsCompanies.map((c) => (
                                        <li key={c.id}>
                                            <a href={`/education?company=${c.id}`} target="_blank" rel="noopener" onClick={onClose} data-tip={c.name} data-testid="ws-company"
                                                className={`nav-tip relative flex h-10 items-center gap-3 rounded-lg px-3 text-sm transition-colors hover:bg-[var(--sidebar-hover)] hover:text-white ${collapsed ? 'lg:justify-center lg:px-0' : ''}`}>
                                                <Icon name="briefcase" /><span className={`truncate ${labelHidden}`}>{locale === 'bn' && c.name_bn ? c.name_bn : c.name}</span>
                                            </a>
                                        </li>
                                    ))}
                                    {g.group === 'education_workspace' && !useWs && waitingCos.map((c) => (
                                        <li key={c.id} aria-disabled="true" title={t('edu.plannedHint')} data-testid="ws-planned" className={`flex h-9 items-center gap-3 px-3 text-sm text-sidebar-muted opacity-70 ${collapsed ? 'lg:hidden' : ''}`}>
                                            <Icon name="clock" size={16} /><span className="truncate">{locale === 'bn' && c.name_bn ? c.name_bn : c.name}</span>
                                            <span className="ml-auto shrink-0 rounded bg-[var(--sidebar-hover)] px-1.5 py-0.5 text-[10px]">{t('edu.planned')}</span>
                                        </li>
                                    ))}
                                    {active.filter(() => !(g.group === 'education_workspace' && !useWs && wsCompanies.length)).map((item) => {
                                        const text = t(`nav.${item.key}` as MessageKey);
                                        return (
                                            <li key={item.key}>
                                                <NavLink
                                                    to={item.path as string}
                                                    onClick={onClose}
                                                    data-tip={text}
                                                    aria-label={collapsed ? text : undefined}
                                                    className={({ isActive }) =>
                                                        `nav-tip relative flex h-10 items-center gap-3 rounded-lg px-3 text-sm transition-colors ${
                                                            isActive ? 'bg-[var(--sidebar-hover)] font-semibold text-white' : 'hover:bg-[var(--sidebar-hover)] hover:text-white'
                                                        } ${collapsed ? 'lg:justify-center lg:px-0' : ''}`
                                                    }
                                                >
                                                    {({ isActive }) => (
                                                        <>
                                                            {isActive && <span className="absolute left-0 top-2 bottom-2 w-[3px] rounded-r bg-[var(--sb-accent)]" aria-hidden="true" />}
                                                            <Icon name={navIcon[item.key] ?? 'info'} className={isActive ? 'text-[var(--sb-accent)]' : ''} />
                                                            <span className={`truncate ${labelHidden}`}>{text}</span>
                                                        </>
                                                    )}
                                                </NavLink>
                                            </li>
                                        );
                                    })}
                                    {disabled.map((item) => (
                                        <li key={item.key} aria-disabled="true" title={t('edu.plannedHint')} className={`flex h-9 items-center gap-3 px-3 text-sm text-sidebar-muted opacity-70 ${collapsed ? 'lg:hidden' : ''}`}>
                                            <Icon name="clock" size={16} /><span className="truncate">{t(`nav.${item.key}` as MessageKey)}</span>
                                            <span className="ml-auto shrink-0 rounded bg-[var(--sidebar-hover)] px-1.5 py-0.5 text-[10px]">{t('edu.planned')}</span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        );
                    })}

                    {planned.length > 0 && (
                        <div className={`border-t border-[var(--sidebar-border)] pt-3 ${collapsed ? 'lg:hidden' : ''}`}>
                            <button
                                type="button"
                                aria-expanded={plannedOpen}
                                aria-controls="planned-modules"
                                onClick={() => setPlannedOpen((o) => !o)}
                                className="flex w-full items-center justify-between rounded-lg px-3 py-1.5 text-[11px] font-semibold uppercase tracking-wider text-sidebar-muted hover:bg-[var(--sidebar-hover)]"
                            >
                                {t('nav.plannedModules')}
                                <Icon name="chevronDown" size={14} className={plannedOpen ? 'rotate-180' : ''} />
                            </button>
                            {plannedOpen && (
                                <div id="planned-modules" className="mt-1">
                                    <p className="px-3 pb-2 text-xs text-sidebar-muted">{t('nav.plannedHint')}</p>
                                    {planned.map((g) => (
                                        <ul key={g.group} className="mb-2">
                                            {g.items.map((i) => (
                                                <li key={i.key} aria-disabled="true" className="flex items-center justify-between px-3 py-1 text-xs text-sidebar-muted">
                                                    <span className="truncate">{t(`nav.${i.key}` as MessageKey)}</span>
                                                    {i.phase && <span className="ml-2 shrink-0 rounded bg-[var(--sidebar-hover)] px-1.5 py-0.5">{t('common.phase', { n: i.phase })}</span>}
                                                </li>
                                            ))}
                                        </ul>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}
                </nav>
            </aside>
        </>
    );
}

function GlobalSearch() {
    const { me, t, locale } = useApp();
    const navigate = useNavigate();
    const [q, setQ] = useState('');
    const root = useRef<HTMLDivElement>(null);

    const entries = useMemo(() => {
        const list: { id: string; label: string; hint: string; to: string }[] = [];
        me?.navigation.forEach((g) =>
            g.items.filter((i) => i.status === 'implemented' && i.path).forEach((i) =>
                list.push({ id: `n-${i.key}`, label: t(`nav.${i.key}` as MessageKey), hint: t(`nav.group.${g.group}` as MessageKey), to: i.path as string })),
        );
        me?.companies.forEach((c) => {
            list.push({ id: `c-${c.id}`, label: localName(c, locale), hint: t('nav.companies'), to: `/companies/${c.id}` });
            c.branches.forEach((b) => list.push({ id: `b-${b.id}`, label: `${localName(b, locale)} · ${localName(c, locale)}`, hint: t('nav.branches'), to: `/branches?company=${c.id}` }));
        });
        return list;
    }, [me, t, locale]);

    const term = q.trim().toLowerCase();
    const results = term ? entries.filter((e) => e.label.toLowerCase().includes(term)).slice(0, 8) : [];

    useEffect(() => {
        const onDown = (e: MouseEvent) => {
            if (!root.current?.contains(e.target as Node)) setQ('');
        };
        document.addEventListener('mousedown', onDown);
        return () => document.removeEventListener('mousedown', onDown);
    }, []);

    const go = (to: string) => {
        setQ('');
        navigate(to);
    };

    return (
        <div ref={root} className="relative w-full md:max-w-sm" role="search">
            <Icon name="search" size={16} className="pointer-events-none absolute left-3 top-3 text-muted" />
            <input
                type="search"
                value={q}
                onChange={(e) => setQ(e.target.value)}
                onKeyDown={(e) => {
                    if (e.key === 'Escape') setQ('');
                    if (e.key === 'Enter' && results[0]) go(results[0].to);
                }}
                placeholder={t('common.searchPlaceholder')}
                aria-label={t('common.search')}
                className="ctl h-10 w-full pl-9 pr-3 text-sm placeholder:text-muted"
            />
            {term && (
                <ul className="absolute z-40 mt-1 w-full rounded-xl border border-border bg-surface p-1.5 shadow-[var(--shadow-pop)]">
                    {results.length === 0 && <li className="px-3 py-2 text-sm text-muted">{t('common.noResults')}</li>}
                    {results.map((r) => (
                        <li key={r.id}>
                            <button type="button" onClick={() => go(r.to)} className="flex w-full items-center justify-between gap-2 rounded-lg px-3 py-2 text-left text-sm hover:bg-surface-2">
                                <span className="truncate">{r.label}</span>
                                <span className="shrink-0 text-xs text-muted">{r.hint}</span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

function Switchers() {
    const { me, t, locale, setContext, toast } = useApp();
    if (!me) return null;
    const companyId = me.context.company_id ?? '';
    const company = me.companies.find((c) => c.id === companyId);

    const change = async (c: string | null, b: string | null) => {
        try {
            await setContext(c, b);
            toast('info', t('top.switched'));
        } catch {
            toast('error', t('err.genericBody'));
        }
    };
    const sel = 'ctl h-10 w-full min-w-0 px-2.5 text-sm sm:max-w-[12rem]';

    return (
        <div className="grid min-w-0 grid-cols-2 items-center gap-2 sm:flex">
            <select aria-label={t('top.company')} className={sel} value={companyId} onChange={(e) => void change(e.target.value || null, null)}>
                {me.can_view_all_companies && <option value="">{t('top.allCompanies')}</option>}
                {me.companies.map((c) => (
                    <option key={c.id} value={c.id}>
                        {localName(c, locale)}{c.status === 'inactive' ? ` (${t('common.inactive')})` : ''}
                    </option>
                ))}
            </select>
            <select
                aria-label={t('top.branch')}
                className={sel}
                disabled={!company}
                value={me.context.branch_id ?? ''}
                onChange={(e) => void change(companyId || null, e.target.value || null)}
            >
                <option value="">{t('top.allBranches')}</option>
                {company?.branches.map((b) => (
                    <option key={b.id} value={b.id}>
                        {localName(b, locale)}{b.status === 'inactive' ? ` (${t('common.inactive')})` : ''}
                    </option>
                ))}
            </select>
        </div>
    );
}

function Topbar({ collapsed, onToggleMobile, onToggleCollapse }: { collapsed: boolean; onToggleMobile: () => void; onToggleCollapse: () => void }) {
    const { me, t, locale, theme, setLocale, setTheme, logout } = useApp();
    const navigate = useNavigate();
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);

    return (
        <header className="sticky top-0 z-20 border-b border-border bg-surface">
            <div className="flex flex-wrap items-center gap-x-2 gap-y-2 px-3 py-2.5 sm:px-6 lg:h-16 lg:flex-nowrap lg:py-0">
                <IconButton label={t('top.toggleSidebar')} className="lg:!hidden" onClick={onToggleMobile} aria-controls="sidebar">
                    <Icon name="menu" />
                </IconButton>
                <IconButton label={collapsed ? t('top.expand') : t('top.collapse')} className="max-lg:!hidden" onClick={onToggleCollapse}>
                    <Icon name={collapsed ? 'chevronsRight' : 'chevronsLeft'} />
                </IconButton>
                <div className="order-last flex w-full min-w-0 flex-col gap-2 sm:flex-row sm:items-center lg:order-none lg:flex-1">
                    <GlobalSearch />
                    <div className="sm:ml-auto">
                        <Switchers />
                    </div>
                </div>
                <div className="ml-auto flex shrink-0 items-center gap-1 lg:ml-0">
                    <IconButton data-testid="sync-button" label={t('top.sync')} title={t('top.sync')} onClick={() => void syncNow()}>
                        <Icon name="restore" />
                    </IconButton>
                    <IconButton data-testid="theme-toggle" label={theme === 'dark' ? t('top.themeLight') : t('top.themeDark')} onClick={() => setTheme(theme === 'dark' ? 'light' : 'dark')}>
                        <Icon name={theme === 'dark' ? 'sun' : 'moon'} />
                    </IconButton>
                    <button
                        type="button"
                        data-testid="lang-toggle"
                        onClick={() => setLocale(locale === 'en' ? 'bn' : 'en')}
                        aria-label={t('top.language')}
                        title={t('top.language')}
                        className="flex h-9 items-center gap-1.5 rounded-lg px-2.5 text-sm font-medium hover:bg-surface-2"
                    >
                        <Icon name="globe" />
                        {locale === 'en' ? 'বাংলা' : 'English'}
                    </button>
                    <Menu
                        label={t('top.profileMenu')}
                        trigger={
                            <>
                                <span className="flex h-8 w-8 items-center justify-center rounded-full bg-primary text-xs font-semibold text-white" aria-hidden="true">
                                    {me?.user.name.slice(0, 1).toUpperCase()}
                                </span>
                                <Icon name="chevronDown" size={14} />
                            </>
                        }
                    >
                        {(close) => (
                            <>
                                <div className="mb-1 border-b border-border px-3 pb-2.5 pt-1.5">
                                    <p className="truncate text-sm font-semibold">{me?.user.name}</p>
                                    <p className="truncate text-xs text-muted">{me?.user.email}</p>
                                    <p className="mt-1 truncate text-xs text-muted">{me?.roles.map((r) => (locale === 'bn' && r.name_bn ? r.name_bn : r.name)).join(', ')}</p>
                                </div>
                                <MenuItem onClick={() => { close(); navigate('/account'); }}>
                                    <Icon name="user" /> {t('top.account')}
                                </MenuItem>
                                <MenuItem danger onClick={() => { close(); setConfirm(true); }}>
                                    <Icon name="logout" /> {t('auth.signOut')}
                                </MenuItem>
                            </>
                        )}
                    </Menu>
                </div>
            </div>
            <ConfirmDialog
                open={confirm}
                title={t('auth.signOutTitle')}
                body={t('auth.signOutBody')}
                confirmLabel={t('auth.signOut')}
                busy={busy}
                onCancel={() => setConfirm(false)}
                onConfirm={async () => {
                    setBusy(true);
                    await logout();
                    setBusy(false);
                    setConfirm(false);
                    navigate('/login');
                }}
            />
        </header>
    );
}

function Breadcrumbs() {
    const { t, me } = useApp();
    const { pathname } = useLocation();
    const key = crumbKey(pathname);
    if (!key) return null;
    return (
        <nav aria-label={t('common.breadcrumb')} className="mb-4 text-xs text-muted">
            <ol className="flex flex-wrap items-center gap-1.5">
                <li>
                    <Link to={me?.home_path ?? '/'} className="hover:text-fg hover:underline">
                        {t('crumb.home')}
                    </Link>
                </li>
                <li aria-hidden="true"><Icon name="chevronRight" size={12} /></li>
                <li aria-current="page" className="font-medium text-fg">
                    {t(key)}
                </li>
            </ol>
        </nav>
    );
}

export function AppShell() {
    const { me, setSidebarCollapsed, t } = useApp();
    const [mobileOpen, setMobileOpen] = useState(false);
    const [collapsed, setCollapsed] = useState(me?.preferences.sidebar_collapsed ?? false);
    const { pathname } = useLocation();

    useEffect(() => setMobileOpen(false), [pathname]);

    return (
        <div className="flex min-h-screen">
            <a href="#main" className="sr-only focus:not-sr-only focus:fixed focus:left-2 focus:top-2 focus:z-50 focus:rounded-lg focus:bg-primary focus:px-3 focus:py-2 focus:text-white">
                {t('common.skipToContent')}
            </a>
            <Sidebar collapsed={collapsed} mobileOpen={mobileOpen} onClose={() => setMobileOpen(false)} />
            <div className="flex min-w-0 flex-1 flex-col">
                <Topbar
                    collapsed={collapsed}
                    onToggleMobile={() => setMobileOpen((o) => !o)}
                    onToggleCollapse={() => {
                        setCollapsed(!collapsed);
                        setSidebarCollapsed(!collapsed);
                    }}
                />
                <main id="main" className="mx-auto w-full max-w-[1600px] flex-1 px-4 py-6 sm:px-6 lg:px-8">
                    <Breadcrumbs />
                    <Outlet />
                </main>
            </div>
        </div>
    );
}
