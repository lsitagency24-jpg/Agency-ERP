import { DataTable } from '@/components/DataTable';
import { EmptyState, ErrorState, Skeleton } from '@/components/States';
import { Icon } from '@/components/Icons';
import { Card, KpiCard, LinkButton, PageHeader, SectionHeading, StatusBadge } from '@/components/ui';
import { formatDateTime, formatNumber, localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { en, type MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { Link } from 'react-router-dom';
import OverviewSection from './ceo/OverviewSection';

type Summary = {
    counts: { companies: number; branches: number; users: number | null };
    people: { cards: Record<'total' | 'managers' | 'employees' | 'active' | 'suspended' | 'recently_active', number>; managers: { id: string; name: string; name_bn: string | null; status: string; roles: { id: string; scope: string; company: { name: string; name_bn: string | null } | null; branch: { name: string; name_bn: string | null } | null }[]; last_activity_at: string | null }[] | null } | null;
    directory: { id: string; code: string; name: string; name_bn: string | null; business_type: { name: string; name_bn: string | null } | null; status: string; branches_count: number }[];
    recent_activity: { id: number; action: string; actor: string | null; occurred_at: string }[] | null;
    setup: { key: string; state: 'ok' | 'attention' | 'not_configured'; detail: string | null }[] | null;
    unavailable_modules: { key: string; phase: number | null }[];
};

const has = (k: string): k is MessageKey => k in en;

export default function DashboardPage({ variant }: { variant: 'ceo' | 'admin' | 'manager' | 'employee' }) {
    const { t, locale, me, can } = useApp();
    const ctx = `${me?.context.company_id ?? ''}|${me?.context.branch_id ?? ''}`;
    const { data, error, loading, reload } = useFetch<Summary>('/dashboard', [ctx]);
    const company = me?.companies.find((c) => c.id === me.context.company_id);
    const name = (r: { name: string; name_bn: string | null }) => (locale === 'bn' && r.name_bn ? r.name_bn : r.name);

    // Quick actions are navigation shortcuts only; each is shown only if the user may open that page.
    const quick = [
        { to: '/education/reports/monthly', perm: 'education.monthly_report.view', icon: 'log', label: t('dash.qa.monthlyReport'), primary: variant === 'manager' },
        { to: '/education/my-attendance', perm: 'education.staff_attendance.self', icon: 'check', label: t('dash.qa.myAtt'), primary: true },
        { to: '/education/staff', perm: 'education.staff.manage', icon: 'users', label: t('dash.qa.staff'), primary: variant === 'manager' },
        { to: '/education/staff/attendance', perm: 'education.staff_attendance.manage', icon: 'check', label: t('dash.qa.staffAtt') },
        { to: '/education/staff/salary', perm: 'education.salary.manage', icon: 'log', label: t('dash.qa.salary') },
        { to: '/education/cash', perm: 'education.cash.manage', icon: 'briefcase', label: t('dash.qa.cash') },
        { to: '/companies/new', perm: 'organization.company.create', icon: 'building', label: t('dash.qa.addCompany'), primary: true },
        { to: '/users/new', perm: 'identity.user.create', icon: 'userPlus', label: t('dash.qa.addUser'), primary: true },
        { to: '/users', perm: 'identity.user.view', icon: 'users', label: t('dash.qa.users') },
        { to: '/branches', perm: 'organization.branch.view', icon: 'branch', label: t('dash.qa.branches') },
        { to: '/roles', perm: 'access.role.view', icon: 'shield', label: t('dash.qa.roles') },
        { to: '/audit-logs', perm: 'system.audit.view', icon: 'log', label: t('dash.qa.audit') },
        { to: '/settings', perm: 'system.settings.view', icon: 'settings', label: t('dash.qa.settings') },
    ].filter((q) => can(q.perm));
    const shortcuts = quick.filter((q) => !q.primary);

    return (
        <div className={variant === 'ceo' ? 'ceo-glass' : undefined}>
            {variant === 'ceo' && (
                <p className="ceo-greet" data-testid="ceo-greeting">
                    {t(new Date().getHours() < 12 ? 'ov.greet.morning' : new Date().getHours() < 18 ? 'ov.greet.afternoon' : 'ov.greet.evening')}{me?.user.name ? `, ${me.user.name}` : ''}!
                </p>
            )}
            <PageHeader
                title={t(`dash.title.${variant}` as MessageKey)}
                description={`${t('dash.subtitle')} ${t('dash.scope', { scope: company ? localName(company, locale) : t('dash.scopeAll') })}`}
                actions={quick.filter((q) => q.primary).map((q) => (
                    <LinkButton key={q.to} to={q.to} variant={q.to === '/companies/new' ? 'secondary' : 'primary'}>
                        <Icon name={q.icon} size={16} />{q.label}
                    </LinkButton>
                ))}
            />
            {loading && !data && (
                <div role="status" className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <span className="sr-only">{t('common.loading')}</span>
                    {[0, 1, 2, 3, 4].map((i) => <Skeleton key={i} className="h-28 !rounded-xl" />)}
                </div>
            )}
            {(variant === 'ceo' || variant === 'admin') && <div className="mb-8"><OverviewSection /></div>}
            {error && <Card><ErrorState onRetry={reload} /></Card>}
            {data && (
                <div className="space-y-6">
                    <section aria-label={t('dash.overview')}>
                        <div className="grid grid-cols-2 gap-4 lg:grid-cols-5" data-testid="people-cards">
                            <KpiCard label={t('dash.kpi.companies')} value={data.counts.companies} icon="building" to={can('organization.company.view') ? '/companies' : undefined} />
                            <KpiCard label={t('dash.kpi.branches')} value={data.counts.branches} icon="branch" to={can('organization.branch.view') ? '/branches' : undefined} />
                            {data.counts.users !== null && <KpiCard label={t('dash.kpi.users')} value={data.counts.users} icon="activity" to={can('identity.user.view') ? '/users' : undefined} />}
                            {data.people && (
                                <>
                                    <KpiCard label={t('dash.people.employees')} value={data.people.cards.employees} icon="briefcase" to={can('workforce.employee.view') ? '/employees' : undefined} />
                                    <KpiCard label={t('dash.people.managers')} value={data.people.cards.managers} icon="users" to={can('workforce.manager.view') ? '/managers' : undefined} />
                                </>
                            )}
                        </div>
                        {data.people && (
                            <p className="mt-3 flex flex-wrap gap-x-5 gap-y-1 text-xs text-muted tnum">
                                <span>{t('dash.people.total')}: <strong className="font-semibold text-fg">{formatNumber(data.people.cards.total, locale)}</strong></span>
                                <span>{t('dash.people.active')}: <strong className="font-semibold text-fg">{formatNumber(data.people.cards.active, locale)}</strong></span>
                                <span>{t('dash.people.suspended')}: <strong className="font-semibold text-fg">{formatNumber(data.people.cards.suspended, locale)}</strong></span>
                                <span>{t('dash.people.recently_active')}: <strong className="font-semibold text-fg">{formatNumber(data.people.cards.recently_active, locale)}</strong></span>
                            </p>
                        )}
                    </section>

                    {shortcuts.length > 0 && (
                        <section aria-label={t('dash.quick')}>
                            <SectionHeading>{t('dash.quick')}</SectionHeading>
                            <ul className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5">
                                {shortcuts.map((q) => (
                                    <li key={q.to}>
                                        <Link to={q.to} className="flex h-full items-center gap-3 rounded-xl border border-border bg-surface px-3.5 py-3 text-sm font-medium shadow-[var(--shadow)] transition-colors hover:border-border-strong hover:bg-hover">
                                            <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-soft text-link" aria-hidden="true"><Icon name={q.icon} size={16} /></span>
                                            <span className="min-w-0 leading-tight">{q.label}</span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}

                    <div className="grid grid-cols-1 items-start gap-6 xl:grid-cols-3">
                        <Card title={t('dash.directory')} className="xl:col-span-2" flush
                            actions={can('organization.company.view') ? <Link to="/companies" className="text-sm font-medium text-link hover:underline">{t('dash.viewAll')}</Link> : undefined}>
                            <DataTable
                                caption={t('dash.directory')}
                                rows={data.directory}
                                rowKey={(r) => r.id}
                                pageSize={6}
                                empty={{ title: t('dash.directoryEmpty'), icon: 'building' }}
                                columns={[
                                    { key: 'name', header: t('org.col.name'), render: (r) => (
                                        <span className="flex items-center gap-2.5">
                                            <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary text-xs font-semibold text-primary-fg" aria-hidden="true">{Array.from(localName(r, locale))[0]?.toUpperCase()}</span>
                                            <span className="min-w-0"><span className="block truncate font-medium">{localName(r, locale)}</span><span className="block text-xs text-muted">{r.code}</span></span>
                                        </span>) },
                                    { key: 'type', header: t('org.col.type'), render: (r) => (r.business_type ? localName(r.business_type, locale) : '—') },
                                    { key: 'b', header: t('org.col.branches'), className: 'tnum', render: (r) => formatNumber(r.branches_count, locale) },
                                    { key: 's', header: t('org.col.status'), render: (r) => <StatusBadge tone={r.status === 'active' ? 'success' : 'neutral'}>{r.status === 'active' ? t('common.active') : t('common.inactive')}</StatusBadge> },
                                ]}
                            />
                        </Card>

                        {data.people?.managers && (
                            <Card title={t('dash.managersCompact')} flush
                                actions={can('workforce.manager.view') ? <Link to="/managers" className="text-sm font-medium text-link hover:underline">{t('dash.viewAll')}</Link> : undefined}>
                                {data.people.managers.length === 0 ? <EmptyState title={t('dash.noManagers')} icon="users" /> : (
                                    <ul className="divide-y divide-border">
                                        {data.people.managers.slice(0, 5).map((m) => (
                                            <li key={m.id} className="flex items-center gap-3 px-5 py-3">
                                                <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-primary-soft text-sm font-semibold text-link" aria-hidden="true">{Array.from(name(m))[0]?.toUpperCase()}</span>
                                                <span className="min-w-0 flex-1">
                                                    <span className="block truncate text-sm font-medium">{name(m)}</span>
                                                    <span className="block truncate text-xs text-muted">
                                                        {m.roles.map((x) => (x.branch ? localName(x.branch, locale) : x.company ? localName(x.company, locale) : '')).filter(Boolean).join(', ') || '—'}
                                                        {' · '}{m.last_activity_at ? formatDateTime(m.last_activity_at, locale) : t('user.never')}
                                                    </span>
                                                </span>
                                                <StatusBadge tone={m.status === 'active' ? 'success' : 'warning'}>{t(`user.status.${m.status}` as MessageKey)}</StatusBadge>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                <p className="border-t border-border px-5 py-2.5 text-xs text-muted">{t('dash.people.recentHint')}</p>
                            </Card>
                        )}
                    </div>

                    <div className="grid grid-cols-1 items-start gap-6 xl:grid-cols-3">
                        <Card title={t('dash.recent')} className={data.setup ? 'xl:col-span-2' : 'xl:col-span-3'} flush>
                            {data.recent_activity === null ? (
                                <p className="px-5 py-4 text-sm text-muted">{t('dash.recentHidden')}</p>
                            ) : data.recent_activity.length === 0 ? (
                                <EmptyState title={t('dash.recentEmpty')} icon="log" />
                            ) : (
                                <ul className="divide-y divide-border">
                                    {data.recent_activity.map((a) => (
                                        <li key={a.id} className="flex items-center justify-between gap-3 px-5 py-2.5 text-sm">
                                            <span className="min-w-0"><code className="break-all text-[13px]">{a.action}</code> <span className="text-muted">· {a.actor ?? t('audit.system')}</span></span>
                                            <time className="shrink-0 text-xs text-muted" dateTime={a.occurred_at}>{formatDateTime(a.occurred_at, locale)}</time>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Card>

                        {data.setup && (
                            <Card title={t('dash.setup')} subtitle={t('dash.setupHint')} flush>
                                <ul className="divide-y divide-border">
                                    {data.setup.map((c) => (
                                        <li key={c.key} className="flex items-center justify-between gap-3 px-5 py-2.5 text-sm">
                                            <span>{t(`dash.check.${c.key}` as MessageKey)}</span>
                                            <StatusBadge tone={c.state === 'ok' ? 'success' : c.state === 'attention' ? 'warning' : 'neutral'}>
                                                {t(`dash.state.${c.state}` as MessageKey)}
                                            </StatusBadge>
                                        </li>
                                    ))}
                                </ul>
                            </Card>
                        )}
                    </div>

                    {data.unavailable_modules.length > 0 && (
                        <details className="group rounded-xl border border-border bg-surface shadow-[var(--shadow)]">
                            <summary className="flex cursor-pointer list-none items-center justify-between gap-3 rounded-xl px-5 py-3.5">
                                <span>
                                    <span className="block text-base font-semibold">{t('dash.plannedTitle')}</span>
                                    <span className="block text-xs text-muted">{t('dash.finance.one')}</span>
                                </span>
                                <Icon name="chevronDown" size={16} className="shrink-0 text-muted transition-transform group-open:rotate-180" />
                            </summary>
                            <div className="border-t border-border px-5 py-4">
                                <p className="mb-3 text-xs text-muted">{t('dash.plannedHint')}</p>
                                <ul className="flex flex-wrap gap-2">
                                    {data.unavailable_modules.map((m) => (
                                        <li key={m.key}>
                                            <StatusBadge tone="neutral">
                                                {t('dash.finance.module', { name: has(`module.${m.key}`) ? t(`module.${m.key}` as MessageKey) : m.key, n: m.phase ?? '—' })}
                                            </StatusBadge>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        </details>
                    )}
                </div>
            )}
        </div>
    );
}
