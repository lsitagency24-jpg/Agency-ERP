import { DataTable } from '@/components/DataTable';
import { EmptyState, ErrorState, Notice, TableSkeleton } from '@/components/States';
import { Card, PageHeader, StatusBadge, TextInput } from '@/components/ui';
import { formatNumber, localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';

type Company = { id: string; code: string; name: string; name_bn: string | null; status: string; business_type: { name: string; name_bn: string | null } | null; branches_count: number | null };

export default function CompaniesPage() {
    const { t, locale } = useApp();
    const { data, error, loading, reload } = useFetch<{ data: Company[] }>('/companies');
    const [q, setQ] = useState('');
    const term = q.trim().toLowerCase();
    const rows = (data?.data ?? []).filter((c) => !term || `${c.name} ${c.name_bn ?? ''} ${c.code}`.toLowerCase().includes(term));

    return (
        <>
            <PageHeader title={t('org.companies.title')} description={t('org.companies.desc')} />
            <div className="mb-4"><Notice tone="info">{t('org.readonly')}</Notice></div>
            <Card>
                <div className="mb-3 max-w-sm">
                    <TextInput aria-label={t('org.filter')} placeholder={t('org.filter')} value={q} onChange={(e) => setQ(e.target.value)} />
                </div>
                {loading && !data ? <TableSkeleton cols={5} /> : error ? <ErrorState onRetry={reload} /> : !data || data.data.length === 0 ? (
                    <EmptyState title={t('org.emptyScope')} icon="building" />
                ) : rows.length === 0 ? (
                    <EmptyState title={t('org.empty')} icon="search" />
                ) : (
                    <DataTable
                        caption={t('org.companies.title')}
                        rows={rows}
                        rowKey={(r) => r.id}
                        columns={[
                            { key: 'code', header: t('org.col.code'), render: (r) => <code>{r.code}</code> },
                            { key: 'name', header: t('org.col.name'), render: (r) => localName(r, locale) },
                            { key: 'type', header: t('org.col.type'), render: (r) => (r.business_type ? localName(r.business_type, locale) : '—') },
                            { key: 'b', header: t('org.col.branches'), className: 'tnum', render: (r) => formatNumber(r.branches_count ?? 0, locale) },
                            { key: 's', header: t('org.col.status'), render: (r) => <StatusBadge tone={r.status === 'active' ? 'success' : 'neutral'}>{r.status === 'active' ? t('common.active') : t('common.inactive')}</StatusBadge> },
                        ]}
                    />
                )}
            </Card>
        </>
    );
}
