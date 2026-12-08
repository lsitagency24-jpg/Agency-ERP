import { DataTable } from '@/components/DataTable';
import { EmptyState, ErrorState, Notice, TableSkeleton } from '@/components/States';
import { Card, PageHeader, StatusBadge, TextInput } from '@/components/ui';
import { localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';

type Branch = { id: string; code: string; name: string; name_bn: string | null; is_primary_unit: boolean; status: string; company: { name: string; name_bn: string | null } | null };

export default function BranchesPage() {
    const { t, locale } = useApp();
    const { data, error, loading, reload } = useFetch<{ data: Branch[] }>('/branches');
    const [q, setQ] = useState('');
    const term = q.trim().toLowerCase();
    const rows = (data?.data ?? []).filter((b) => !term || `${b.name} ${b.name_bn ?? ''} ${b.code} ${b.company?.name ?? ''}`.toLowerCase().includes(term));

    return (
        <>
            <PageHeader title={t('org.branches.title')} description={t('org.branches.desc')} />
            <div className="mb-4"><Notice tone="info">{t('org.readonly')}</Notice></div>
            <Card>
                <div className="mb-3 max-w-sm">
                    <TextInput aria-label={t('org.filter')} placeholder={t('org.filter')} value={q} onChange={(e) => setQ(e.target.value)} />
                </div>
                {loading && !data ? <TableSkeleton cols={5} /> : error ? <ErrorState onRetry={reload} /> : !data || data.data.length === 0 ? (
                    <EmptyState title={t('org.emptyScope')} icon="branch" />
                ) : rows.length === 0 ? (
                    <EmptyState title={t('org.empty')} icon="search" />
                ) : (
                    <DataTable
                        caption={t('org.branches.title')}
                        rows={rows}
                        rowKey={(r) => r.id}
                        columns={[
                            { key: 'code', header: t('org.col.code'), render: (r) => <code>{r.code}</code> },
                            { key: 'name', header: t('org.col.name'), render: (r) => localName(r, locale) },
                            { key: 'company', header: t('org.col.company'), render: (r) => (r.company ? localName(r.company, locale) : '—') },
                            { key: 'unit', header: t('org.col.unit'), render: (r) => (r.is_primary_unit ? t('common.primaryUnit') : '—') },
                            { key: 's', header: t('org.col.status'), render: (r) => <StatusBadge tone={r.status === 'active' ? 'success' : 'neutral'}>{r.status === 'active' ? t('common.active') : t('common.inactive')}</StatusBadge> },
                        ]}
                    />
                )}
            </Card>
        </>
    );
}
