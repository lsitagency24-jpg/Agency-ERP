import { DeleteDialog, type DeleteTarget } from '@/components/DeleteDialog';
import { ConfirmDialog } from '@/components/ConfirmDialog';
import { DataTable } from '@/components/DataTable';
import { Icon } from '@/components/Icons';
import { CompanyAvatar, EntityStatusBadge, Pager, RowActions, useDebounced, type Meta } from '@/components/org';
import { EmptyState, ErrorState, TableSkeleton } from '@/components/States';
import { Button, Card, PageHeader, SelectInput, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { formatNumber, localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import type { EntityStatus } from '@/state/types';
import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import type { MessageKey } from '@/i18n';

export type CompanyRow = {
    id: string; code: string; name: string; name_bn: string | null; status: EntityStatus;
    business_type: { code: string; name: string; name_bn: string | null } | null;
    branches_count: number | null; has_logo: boolean; logo_version: number | null;
};
type TypeRow = { code: string; name: string; name_bn: string | null; status: string };
type Action = 'activate' | 'deactivate' | 'archive' | 'restore';

export default function CompaniesPage() {
    const { t, locale, can, toast, refresh } = useApp();
    const navigate = useNavigate();
    const [q, setQ] = useState('');
    const [status, setStatus] = useState('');
    const [type, setType] = useState('');
    const [sort, setSort] = useState('name');
    const [dir, setDir] = useState<'asc' | 'desc'>('asc');
    const [page, setPage] = useState(1);
    const [del, setDel] = useState<DeleteTarget | null>(null);
    const [pending, setPending] = useState<{ row: CompanyRow; action: Action } | null>(null);
    const [busy, setBusy] = useState(false);
    const dq = useDebounced(q);

    const qs = new URLSearchParams({ page: String(page), per_page: '10', sort, dir });
    if (dq.trim()) qs.set('q', dq.trim());
    if (status) qs.set('status', status);
    if (type) qs.set('business_type', type);
    const list = useFetch<{ data: CompanyRow[]; meta: Meta; summary: Record<string, number> }>(`/companies?${qs}`);
    const types = useFetch<{ data: TypeRow[] }>(can('organization.business_type.view') || can('organization.company.create') ? '/business-types' : null);

    const filtered = !!(dq.trim() || status || type);
    const reset = (fn: () => void) => { fn(); setPage(1); };

    const run = async () => {
        if (!pending) return;
        setBusy(true);
        try {
            await api('POST', `/companies/${pending.row.id}/${pending.action}`);
            toast('success', t(`org.company.done.${pending.action}` as MessageKey));
            setPending(null);
            list.reload();
            void refresh();
        } catch (e) {
            toast('error', e instanceof ApiError ? e.message : t('err.genericBody'));
        } finally {
            setBusy(false);
        }
    };

    const summary = list.data?.summary;
    const cards: [string, number | undefined][] = [
        ['total', summary?.total], ['active', summary?.active], ['inactive', summary?.inactive], ['archived', summary?.archived],
    ];

    return (
        <>
            <PageHeader
                title={t('org.companies.title')}
                description={t('org.companies.desc')}
                actions={can('organization.company.create') && (
                    <Link to="/companies/new" className="inline-flex h-9 items-center gap-2 rounded-lg bg-primary px-3.5 text-sm font-medium text-primary-fg hover:bg-primary-hover">
                        <Icon name="plus" size={16} />{t('org.company.add')}
                    </Link>
                )}
            />
            <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
                {cards.map(([k, v]) => (
                    <Card key={k}>
                        <p className="text-sm text-muted">{t(`org.summary.${k}` as MessageKey)}</p>
                        <p className="tnum mt-1 text-2xl font-semibold">{v === undefined ? '—' : formatNumber(v, locale)}</p>
                    </Card>
                ))}
            </div>
            <Card>
                <div className="mb-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
                    <TextInput aria-label={t('org.search')} placeholder={t('org.search')} value={q} onChange={(e) => reset(() => setQ(e.target.value))} className="lg:col-span-2" />
                    <SelectInput aria-label={t('org.col.type')} value={type} onChange={(e) => reset(() => setType(e.target.value))}>
                        <option value="">{t('org.allTypes')}</option>
                        {(types.data?.data ?? []).map((x) => <option key={x.code} value={x.code}>{localName(x, locale)}</option>)}
                    </SelectInput>
                    <SelectInput aria-label={t('org.col.status')} value={status} onChange={(e) => reset(() => setStatus(e.target.value))}>
                        <option value="">{t('org.status.default')}</option>
                        <option value="active">{t('common.active')}</option>
                        <option value="inactive">{t('common.inactive')}</option>
                        <option value="archived">{t('common.archived')}</option>
                        <option value="all">{t('common.all')}</option>
                    </SelectInput>
                    <div className="flex gap-2">
                        <SelectInput aria-label={t('org.sortBy')} value={sort} onChange={(e) => reset(() => setSort(e.target.value))}>
                            {['name', 'code', 'business_type', 'status', 'created_at'].map((s) => <option key={s} value={s}>{t(`org.sort.${s}` as MessageKey)}</option>)}
                        </SelectInput>
                        <Button variant="secondary" aria-label={t('org.sortDir')} title={t('org.sortDir')} onClick={() => reset(() => setDir(dir === 'asc' ? 'desc' : 'asc'))}>{dir === 'asc' ? '↑' : '↓'}</Button>
                    </div>
                </div>
                {list.loading && !list.data ? <TableSkeleton cols={6} /> : list.error ? <ErrorState onRetry={list.reload} /> : !list.data || list.data.data.length === 0 ? (
                    <EmptyState title={filtered ? t('org.empty') : t('org.emptyScope')} icon={filtered ? 'search' : 'building'} />
                ) : (
                    <>
                        <DataTable
                            caption={t('org.companies.title')}
                            rows={list.data.data}
                            rowKey={(r) => r.id}
                            pageSize={Number.MAX_SAFE_INTEGER}
                            columns={[
                                { key: 'name', header: t('org.col.name'), render: (r) => (
                                    <Link to={`/companies/${r.id}`} className="flex items-center gap-3 font-medium text-link hover:underline">
                                        <CompanyAvatar id={r.id} name={r.name} hasLogo={r.has_logo} version={r.logo_version} />
                                        <span>{localName(r, locale)}</span>
                                    </Link>
                                ) },
                                { key: 'code', header: t('org.col.code'), render: (r) => <code>{r.code}</code> },
                                { key: 'type', header: t('org.col.type'), render: (r) => (r.business_type ? localName(r.business_type, locale) : '—') },
                                { key: 'b', header: t('org.col.branches'), className: 'tnum', render: (r) => formatNumber(r.branches_count ?? 0, locale) },
                                { key: 's', header: t('org.col.status'), render: (r) => <EntityStatusBadge status={r.status} /> },
                                { key: 'a', header: t('org.col.actions'), className: 'w-16', render: (r) => (
                                    <RowActions label={t('org.rowActions', { name: r.name })} items={[
                                        { key: 'view', label: t('org.view'), icon: 'eye', onClick: () => navigate(`/companies/${r.id}`) },
                                        ...(can('organization.company.update') && r.status !== 'archived' ? [{ key: 'edit', label: t('org.edit'), icon: 'edit', onClick: () => navigate(`/companies/${r.id}/edit`) }] : []),
                                        ...(can('organization.company.archive') ? (
                                            r.status === 'active' ? [
                                                { key: 'deactivate', label: t('org.deactivate'), icon: 'clock', onClick: () => setPending({ row: r, action: 'deactivate' as Action }) },
                                                { key: 'archive', label: t('org.archive'), icon: 'archive', danger: true, onClick: () => setPending({ row: r, action: 'archive' as Action }) },
                                            ] : r.status === 'inactive' ? [
                                                { key: 'activate', label: t('org.activate'), icon: 'check', onClick: () => setPending({ row: r, action: 'activate' as Action }) },
                                                { key: 'archive', label: t('org.archive'), icon: 'archive', danger: true, onClick: () => setPending({ row: r, action: 'archive' as Action }) },
                                            ] : [{ key: 'restore', label: t('org.restore'), icon: 'restore', onClick: () => setPending({ row: r, action: 'restore' as Action }) }]
                                        ) : []),
                                        ...(can('organization.company.delete') ? [{ key: 'delete', label: t('del.delete'), icon: 'trash', danger: true, onClick: () => setDel({ name: r.name, path: `/companies/${r.id}` }) }] : []),
                                    ]} />
                                ) },
                            ]}
                        />
                        <Pager meta={list.data.meta} onPage={setPage} />
                    </>
                )}
            </Card>
            <DeleteDialog target={del} onClose={() => setDel(null)} onDeleted={() => { list.reload(); void refresh(); }} />
            <ConfirmDialog
                open={!!pending}
                title={pending ? t(`org.company.confirm.${pending.action}.title` as MessageKey, { name: pending.row.name }) : ''}
                body={pending ? t(`org.company.confirm.${pending.action}.body` as MessageKey) : ''}
                confirmLabel={pending ? t(`org.${pending.action}` as MessageKey) : ''}
                danger={pending?.action === 'archive'}
                busy={busy}
                onConfirm={() => void run()}
                onCancel={() => setPending(null)}
            />
        </>
    );
}
