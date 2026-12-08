import { Icon } from '@/components/Icons';
import { ConfirmDialog } from '@/components/ConfirmDialog';
import { Menu, MenuItem } from '@/components/Menu';
import { IconButton } from '@/components/ui';
import { localName } from '@/lib/format';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import type { NavGroup } from '@/state/types';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';

const navIcon: Record<string, string> = {
    dashboard: 'dashboard', companies: 'building', branches: 'branch', business_types: 'layers', modules: 'layers', audit_logs: 'log', settings: 'settings',
    managers: 'user', employees: 'user', departments: 'building', designations: 'layers', user_management: 'user', roles_permissions: 'shield', active_sessions: 'lock',
};

const crumbKey = (path: string): MessageKey | null => {
    const map: Record<string, MessageKey> = {
        '/ceo': 'nav.dashboard', '/admin': 'nav.dashboard', '/manager': 'nav.dashboard', '/employee': 'nav.dashboard',
        '/companies': 'nav.companies', '/branches': 'nav.branches', '/settings': 'nav.settings',
        '/audit-logs': 'nav.audit_logs', '/account': 'top.account',
        '/users': 'nav.user_management', '/managers': 'nav.managers', '/employees': 'nav.employees', '/departments': 'nav.departments',
        '/designations': 'nav.designations', '/roles': 'nav.roles_permissions', '/sessions': 'nav.active_sessions',
    };
    return map[path] ?? null;
};

function Sidebar({ collapsed, mobileOpen, onClose }: { collapsed: boolean; mobileOpen: boolean; onClose: () => void }) {
    const { me, t } = useApp();
    const [plannedOpen, setPlannedOpen] = useState(false);
    const groups: NavGroup[] = me?.navigation ?? [];

    const planned = groups
        .map((g) => ({ group: g.group, items: g.items.filter((i) => i.status === 'planned') }))
        .filter((g) => g.items.length);

    const labelHidden = collapsed ? 'lg:hidden' : '';

    return (
        <>
            {mobileOpen && <div className="fixed inset-0 z-30 bg-black/50 lg:hidden" onClick={onClose} aria-hidden="true" />}
            <aside
                id="sidebar"
                className={`fixed inset-y-0 left-0 z-40 flex w-64 flex-col bg-navy text-sidebar-fg transition-transform lg:static lg:translate-x-0 ${
                    mobileOpen ? 'translate-x-0' : '-translate-x-full'
                } ${collapsed ? 'lg:w-[4.5rem]' : 'lg:w-64'}`}
            >
                <div className="flex h-14 shrink-0 items-center gap-2 border-b border-white/10 px-4">
                    <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-primary text-sm font-bold text-white" aria-hidden="true">
                        L
                    </span>
                    <span className={`truncate text-sm font-semibold text-white ${labelHidden}`}>{t('app.name')}</span>
                </div>

                <nav aria-label={t('nav.primary')} className="flex-1 overflow-y-auto px-2 py-3">
                    {groups.map((g) => {
                        const active = g.items.filter((i) => i.status === 'implemented' && i.path);
                        if (!active.length) return null;
                        return (
                            <div key={g.group} className="mb-4">
                                <p className={`px-3 pb-1 text-[11px] font-semibold uppercase tracking-wider text-sidebar-muted ${labelHidden}`}>
                                    {t(`nav.group.${g.group}` as MessageKey)}
                                </p>
                                <ul className="space-y-0.5">
                                    {active.map((item) => (
                                        <li key={item.key}>
                                            <NavLink
                                                to={item.path as string}
                                                onClick={onClose}
                                                title={collapsed ? t(`nav.${item.key}` as MessageKey) : undefined}
                                                className={({ isActive }) =>
                                                    `flex h-9 items-center gap-3 rounded-md px-3 text-sm ${
                                                        isActive ? 'bg-primary font-medium text-white' : 'hover:bg-white/10'
                                                    } ${collapsed ? 'lg:justify-center lg:px-0' : ''}`
                                                }
                                            >
                                                <Icon name={navIcon[item.key] ?? 'info'} />
                                                <span className={`truncate ${labelHidden}`}>{t(`nav.${item.key}` as MessageKey)}</span>
                                            </NavLink>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        );
                    })}

                    {planned.length > 0 && (
                        <div className={`border-t border-white/10 pt-3 ${collapsed ? 'lg:hidden' : ''}`}>
                            <button
                                type="button"
                                aria-expanded={plannedOpen}
                                aria-controls="planned-modules"
                                onClick={() => setPlannedOpen((o) => !o)}
                                className="flex w-full items-center justify-between rounded-md px-3 py-1.5 text-xs font-semibold uppercase tracking-wider text-sidebar-muted hover:bg-white/10"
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
                                                    {i.phase && <span className="ml-2 shrink-0 rounded bg-white/10 px-1.5 py-0.5">{t('common.phase', { n: i.phase })}</span>}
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
        <div ref={root} className="relative hidden w-full max-w-sm md:block" role="search">
            <Icon name="search" size={16} className="pointer-events-none absolute left-3 top-2.5 text-muted" />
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
                className="h-9 w-full rounded-md border border-border bg-surface pl-9 pr-3 text-sm placeholder:text-muted"
            />
            {term && (
                <ul className="absolute z-40 mt-1 w-full rounded-lg border border-border bg-surface p-1 shadow-lg">
                    {results.length === 0 && <li className="px-3 py-2 text-sm text-muted">{t('common.noResults')}</li>}
                    {results.map((r) => (
                        <li key={r.id}>
                            <button type="button" onClick={() => go(r.to)} className="flex w-full items-center justify-between gap-2 rounded-md px-3 py-2 text-left text-sm hover:bg-surface-2">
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
    const sel = 'h-9 max-w-[11rem] rounded-md border border-border bg-surface px-2 text-sm';

    return (
        <div className="hidden items-center gap-2 sm:flex">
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
        <header className="sticky top-0 z-20 flex h-14 items-center gap-2 border-b border-border bg-surface px-3 sm:px-4">
            <IconButton label={t('top.toggleSidebar')} className="lg:!hidden" onClick={onToggleMobile} aria-controls="sidebar">
                <Icon name="menu" />
            </IconButton>
            <IconButton label={collapsed ? t('top.expand') : t('top.collapse')} className="max-lg:!hidden" onClick={onToggleCollapse}>
                <Icon name={collapsed ? 'chevronsRight' : 'chevronsLeft'} />
            </IconButton>
            <GlobalSearch />
            <div className="ml-auto flex items-center gap-1.5">
                <Switchers />
                <IconButton label={theme === 'dark' ? t('top.themeLight') : t('top.themeDark')} onClick={() => setTheme(theme === 'dark' ? 'light' : 'dark')}>
                    <Icon name={theme === 'dark' ? 'sun' : 'moon'} />
                </IconButton>
                <button
                    type="button"
                    onClick={() => setLocale(locale === 'en' ? 'bn' : 'en')}
                    aria-label={t('top.language')}
                    title={t('top.language')}
                    className="flex h-9 items-center gap-1.5 rounded-md px-2 text-sm font-medium hover:bg-surface-2"
                >
                    <Icon name="globe" />
                    {locale === 'en' ? 'বাংলা' : 'English'}
                </button>
                <Menu
                    label={t('top.profileMenu')}
                    trigger={
                        <>
                            <span className="flex h-7 w-7 items-center justify-center rounded-full bg-primary text-xs font-semibold text-white" aria-hidden="true">
                                {me?.user.name.slice(0, 1).toUpperCase()}
                            </span>
                            <Icon name="chevronDown" size={14} />
                        </>
                    }
                >
                    {(close) => (
                        <>
                            <div className="border-b border-border px-3 py-2">
                                <p className="truncate text-sm font-medium">{me?.user.name}</p>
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
        <nav aria-label="Breadcrumb" className="mb-3 text-xs text-muted">
            <ol className="flex items-center gap-1.5">
                <li>
                    <Link to={me?.home_path ?? '/'} className="hover:text-fg hover:underline">
                        {t('crumb.home')}
                    </Link>
                </li>
                <li aria-hidden="true">/</li>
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
            <a href="#main" className="sr-only focus:not-sr-only focus:fixed focus:left-2 focus:top-2 focus:z-50 focus:rounded-md focus:bg-primary focus:px-3 focus:py-2 focus:text-white">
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
                <main id="main" className="flex-1 px-4 py-5 sm:px-6">
                    <Breadcrumbs />
                    <Outlet />
                </main>
            </div>
        </div>
    );
}
