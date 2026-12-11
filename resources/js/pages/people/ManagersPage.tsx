import { DataTable } from '@/components/DataTable';
import { Pager, useDebounced, type Meta } from '@/components/org';
import { RoleChips, UserStatusBadge, type PersonRow } from '@/components/people';
import { EmptyState, ErrorState, Notice, TableSkeleton } from '@/components/States';
import { Card, LinkButton, PageHeader, SelectInput, TextInput } from '@/components/ui';
import { localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Link } from 'react-router-dom';

export default function ManagersPage() {
    const { t, locale, me, can } = useApp();
    const [q, setQ] = useState('');
    const [company, setCompany] = useState('');
    const [page, setPage] = useState(1);
    const dq = useDebounced(q);
    const qs = new URLSearchParams({ page: String(page), per_page: '10' });
    if (dq.trim()) qs.set('search', dq.trim());
    if (company) qs.set('company', company);
    const list = useFetch<{ data: PersonRow[]; meta: Meta }>(`/managers?${qs}`);
    return (
        <>
            <PageHeader title={t('mgr.title')} description={t('mgr.desc')} actions={can('identity.user.create') ? <LinkButton to="/managers/new" data-testid="mgr-add">+ {t('mgr.new.add')}</LinkButton> : undefined} />
            <div className="mb-4"><Notice tone="info">{t('mgr.note')}</Notice></div>
            <Card>
                <div className="mb-3 grid gap-3 sm:grid-cols-2">
                    <TextInput aria-label={t('common.search')} placeholder={t('user.searchPlaceholder')} value={q} onChange={(e) => { setQ(e.target.value); setPage(1); }} />
                    <SelectInput aria-label={t('user.company')} value={company} onChange={(e) => { setCompany(e.target.value); setPage(1); }}>
                        <option value="">{t('user.filter.anyCompany')}</option>
                        {(me?.companies ?? []).map((c) => <option key={c.id} value={c.id}>{localName(c, locale)}</option>)}
                    </SelectInput>
                </div>
                {list.loading && !list.data ? <TableSkeleton cols={4} /> : list.error ? <ErrorState onRetry={list.reload} /> : !list.data || list.data.data.length === 0 ? <EmptyState title={t('mgr.empty')} icon="user" /> : (
                    <>
                        <DataTable caption={t('mgr.title')} rows={list.data.data} rowKey={(r) => r.id} pageSize={Number.MAX_SAFE_INTEGER} columns={[
                            { key: 'n', header: t('org.col.name'), render: (r) => <Link className="font-medium text-primary hover:underline" to={`/managers/${r.id}`}>{locale === 'bn' && r.name_bn ? r.name_bn : r.name}</Link> },
                            { key: 'r', header: t('user.roles'), render: (r) => <RoleChips roles={r.roles} /> },
                            { key: 's', header: t('org.col.status'), render: (r) => <UserStatusBadge status={r.status} /> },
                        ]} />
                        <Pager meta={list.data.meta} onPage={setPage} />
                    </>
                )}
            </Card>
        </>
    );
}
