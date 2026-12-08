import { DataTable } from '@/components/DataTable';
import { EmptyState, ErrorState, Notice, Skeleton } from '@/components/States';
import { Card, PageHeader, StatusBadge } from '@/components/ui';
import { formatDateTime, formatNumber, localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { en, type MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';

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
    const { t, locale, me } = useApp();
    const ctx = `${me?.context.company_id ?? ''}|${me?.context.branch_id ?? ''}`;
    const { data, error, loading, reload } = useFetch<Summary>('/dashboard', [ctx]);
    const company = me?.companies.find((c) => c.id === me.context.company_id);

    return (
        <>
            <PageHeader
                title={t(`dash.title.${variant}` as MessageKey)}
                description={`${t('dash.subtitle')} ${t('dash.scope', { scope: company ? localName(company, locale) : t('dash.scopeAll') })}`}
            />
            {loading && !data && (
                <div role="status" className="grid gap-4 sm:grid-cols-3">
                    <span className="sr-only">{t('common.loading')}</span>
                    {[0, 1, 2].map((i) => <Skeleton key={i} className="h-24" />)}
                </div>
            )}
            {error && <Card><ErrorState onRetry={reload} /></Card>}
            {data && (
                <div className="space-y-5">
                    <div className="grid gap-4 sm:grid-cols-3">
                        {([['companies', data.counts.companies], ['branches', data.counts.branches], ['users', data.counts.users]] as const)
                            .filter(([, v]) => v !== null)
                            .map(([k, v]) => (
                                <Card key={k}>
                                    <p className="text-sm text-muted">{t(`dash.kpi.${k}` as MessageKey)}</p>
                                    <p className="tnum mt-1 text-3xl font-semibold">{formatNumber(v as number, locale)}</p>
                                </Card>
                            ))}
                    </div>

                    {data.people && (
                        <>
                            <div className="grid grid-cols-2 gap-4 lg:grid-cols-6" data-testid="people-cards">
                                {(['total', 'managers', 'employees', 'active', 'suspended', 'recently_active'] as const).map((k) => (
                                    <Card key={k}>
                                        <p className="text-xs text-muted">{t(`dash.people.${k}` as MessageKey)}</p>
                                        <p className="tnum mt-1 text-2xl font-semibold">{formatNumber(data.people!.cards[k], locale)}</p>
                                    </Card>
                                ))}
                            </div>
                            {data.people.managers && (
                                <Card title={t('dash.people.managersTitle')} subtitle={t('dash.people.recentHint')}>
                                    {data.people.managers.length === 0 ? <EmptyState title={t('mgr.empty')} icon="user" /> : (
                                        <DataTable caption={t('dash.people.managersTitle')} rows={data.people.managers} rowKey={(r) => r.id} pageSize={8} columns={[
                                            { key: 'n', header: t('org.col.name'), render: (r) => (locale === 'bn' && r.name_bn ? r.name_bn : r.name) },
                                            { key: 'c', header: t('user.company'), render: (r) => r.roles.map((x) => (x.branch ? localName(x.branch, locale) : x.company ? localName(x.company, locale) : '')).filter(Boolean).join(', ') || '—' },
                                            { key: 's', header: t('org.col.status'), render: (r) => <StatusBadge tone={r.status === 'active' ? 'success' : 'warning'}>{t(`user.status.${r.status}` as MessageKey)}</StatusBadge> },
                                            { key: 'a', header: t('dash.people.lastSeen'), render: (r) => (r.last_activity_at ? formatDateTime(r.last_activity_at, locale) : t('user.never')) },
                                        ]} />
                                    )}
                                </Card>
                            )}
                        </>
                    )}

                    <Card title={t('dash.finance.title')}>
                        <Notice tone="info">{t('dash.finance.body')}</Notice>
                        {data.unavailable_modules.length > 0 && (
                            <ul className="mt-3 flex flex-wrap gap-2">
                                {data.unavailable_modules.map((m) => (
                                    <li key={m.key}>
                                        <StatusBadge tone="neutral">
                                            {t('dash.finance.module', { name: has(`module.${m.key}`) ? t(`module.${m.key}` as MessageKey) : m.key, n: m.phase ?? '—' })}
                                        </StatusBadge>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Card>

                    <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
                        <Card title={t('dash.directory')} className="lg:col-span-2">
                            {data.directory.length === 0 ? (
                                <EmptyState title={t('dash.directoryEmpty')} icon="building" />
                            ) : (
                                <DataTable
                                    caption={t('dash.directory')}
                                    rows={data.directory}
                                    rowKey={(r) => r.id}
                                    pageSize={6}
                                    columns={[
                                        { key: 'name', header: t('org.col.name'), render: (r) => localName(r, locale) },
                                        { key: 'type', header: t('org.col.type'), render: (r) => (r.business_type ? localName(r.business_type, locale) : '—') },
                                        { key: 'b', header: t('org.col.branches'), className: 'tnum', render: (r) => formatNumber(r.branches_count, locale) },
                                        { key: 's', header: t('org.col.status'), render: (r) => <StatusBadge tone={r.status === 'active' ? 'success' : 'neutral'}>{r.status === 'active' ? t('common.active') : t('common.inactive')}</StatusBadge> },
                                    ]}
                                />
                            )}
                        </Card>

                        <Card title={t('dash.recent')}>
                            {data.recent_activity === null ? (
                                <p className="text-sm text-muted">{t('dash.recentHidden')}</p>
                            ) : data.recent_activity.length === 0 ? (
                                <EmptyState title={t('dash.recentEmpty')} icon="log" />
                            ) : (
                                <ul className="divide-y divide-border">
                                    {data.recent_activity.map((a) => (
                                        <li key={a.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                                            <span className="min-w-0"><code className="break-all">{a.action}</code> <span className="text-muted">· {a.actor ?? t('audit.system')}</span></span>
                                            <time className="shrink-0 text-xs text-muted" dateTime={a.occurred_at}>{formatDateTime(a.occurred_at, locale)}</time>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Card>

                        {data.setup && (
                            <Card title={t('dash.setup')} subtitle={t('dash.setupHint')}>
                                <ul className="divide-y divide-border">
                                    {data.setup.map((c) => (
                                        <li key={c.key} className="flex items-center justify-between gap-3 py-2 text-sm">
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
                </div>
            )}
        </>
    );
}
