import { DeleteDialog, type DeleteTarget } from '@/components/DeleteDialog';
import { ConfirmDialog } from '@/components/ConfirmDialog';
import { DataTable } from '@/components/DataTable';
import { Icon } from '@/components/Icons';
import { Pager, RowActions, useDebounced, type Meta } from '@/components/org';
import { PasswordRevealDialog, RoleChips, UserStatusBadge, type PersonRow, type RoleRow } from '@/components/people';
import { EmptyState, ErrorState, TableSkeleton } from '@/components/States';
import { Card, PageHeader, SelectInput, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { formatDateTime, formatNumber, localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import type { MessageKey } from '@/i18n';

type Summary = { total: number; active: number; suspended: number; archived: number; managers: number; employees: number; recently_active: number };
type Action = 'suspend' | 'activate' | 'archive' | 'restore' | 'reset';

export default function UsersPage() {
    const { t, locale, can, toast, me } = useApp();
    const [q, setQ] = useState('');
    const [status, setStatus] = useState('');
    const [role, setRole] = useState('');
    const [company, setCompany] = useState('');
    const [sort, setSort] = useState('name');
    const [dir, setDir] = useState<'asc' | 'desc'>('asc');
    const [page, setPage] = useState(1);
    const [pending, setPending] = useState<{ row: PersonRow; action: Action } | null>(null);
    const [busy, setBusy] = useState(false);
    const [del, setDel] = useState<DeleteTarget | null>(null);
    const [secret, setSecret] = useState<{ password: string; username: string } | null>(null);
    const navigate = useNavigate();
    const dq = useDebounced(q);

    const qs = new URLSearchParams({ page: String(page), per_page: '10', sort, dir });
    if (dq.trim()) qs.set('search', dq.trim());
    if (status) qs.set('status', status);
    if (role) qs.set('role', role);
    if (company) qs.set('company', company);
    const list = useFetch<{ data: PersonRow[]; meta: Meta }>(`/users?${qs}`);
    const summary = useFetch<{ data: Summary }>('/users/summary', [list.data]);
    const roles = useFetch<{ data: RoleRow[] }>(can('access.role.view') ? '/roles' : null);
    const filtered = !!(dq.trim() || status || role || company);
    const reset = (fn: () => void) => { fn(); setPage(1); };

    const run = async () => {
        if (!pending) return;
        setBusy(true);
        try {
            if (pending.action === 'reset') {
                const res = await api<{ initial_password: string }>('POST', `/users/${pending.row.id}/reset-password`);
                setSecret({ password: res.initial_password, username: pending.row.username });
            } else {
                await api('POST', `/users/${pending.row.id}/${pending.action}`, {});
                toast('success', t(`user.done.${pending.action}` as MessageKey));
            }
            setPending(null);
            list.reload();
        } catch (e) {
            toast('error', e instanceof ApiError ? e.message : t('err.genericBody'));
        } finally {
            setBusy(false);
        }
    };

    const s = summary.data?.data;
    const cards: [string, number | undefined][] = [
        ['total', s?.total], ['active', s?.active], ['suspended', s?.suspended], ['managers', s?.managers], ['employees', s?.employees], ['recent', s?.recently_active],
    ];
    const sortBy = (k: string) => { if (sort === k) setDir(dir === 'asc' ? 'desc' : 'asc'); else { setSort(k); setDir('asc'); } setPage(1); };

    return (
        <>
            <PageHeader title={t('user.title')} description={t('user.desc')}
                actions={can('identity.user.create') && (
                    <Link to="/users/new" className="inline-flex h-9 items-center gap-2 rounded-lg bg-primary px-3.5 text-sm font-medium text-primary-fg hover:bg-primary-hover">
                        <Icon name="plus" size={16} />{t('user.add')}
                    </Link>
                )} />
            <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-6">
                {cards.map(([k, v]) => (
                    <Card key={k}>
                        <p className="text-xs text-muted">{t(`user.card.${k}` as MessageKey)}</p>
                        <p className="tnum mt-1 text-2xl font-semibold" data-testid={`card-${k}`}>{v === undefined ? '…' : formatNumber(v, locale)}</p>
                    </Card>
                ))}
            </div>
            <Card>
                <div className="mb-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <TextInput aria-label={t('common.search')} placeholder={t('user.searchPlaceholder')} value={q} onChange={(e) => reset(() => setQ(e.target.value))} />
                    <SelectInput aria-label={t('common.status')} value={status} onChange={(e) => reset(() => setStatus(e.target.value))}>
                        <option value="">{t('user.filter.anyStatus')}</option>
                        {(['active', 'suspended', 'archived'] as const).map((x) => <option key={x} value={x}>{t(`user.status.${x}` as MessageKey)}</option>)}
                    </SelectInput>
                    <SelectInput aria-label={t('user.role')} value={role} onChange={(e) => reset(() => setRole(e.target.value))}>
                        <option value="">{t('user.filter.anyRole')}</option>
                        {(roles.data?.data ?? []).filter((r) => r.status === 'active').map((r) => <option key={r.key} value={r.key}>{localName(r, locale)}</option>)}
                    </SelectInput>
                    <SelectInput aria-label={t('user.company')} value={company} onChange={(e) => reset(() => setCompany(e.target.value))}>
                        <option value="">{t('user.filter.anyCompany')}</option>
                        {(me?.companies ?? []).map((c) => <option key={c.id} value={c.id}>{localName(c, locale)}</option>)}
                    </SelectInput>
                </div>
                {list.loading && !list.data ? <TableSkeleton cols={6} /> : list.error ? <ErrorState onRetry={list.reload} /> : !list.data || list.data.data.length === 0 ? (
                    <EmptyState title={filtered ? t('org.emptyFiltered') : t('user.empty')} icon="user" />
                ) : (
                    <>
                        <DataTable caption={t('user.title')} rows={list.data.data} rowKey={(r) => r.id} pageSize={Number.MAX_SAFE_INTEGER}
                            columns={[
                                { key: 'n', header: t('org.col.name'), render: (r) => (
                                    <div><Link className="font-medium text-primary hover:underline" to={`/users/${r.id}`}>{locale === 'bn' && r.name_bn ? r.name_bn : r.name}</Link>
                                        <p className="text-xs text-muted">@{r.username}{r.phone ? ` · ${r.phone}` : ''}</p></div>) },
                                { key: 'r', header: t('user.roles'), render: (r) => <RoleChips roles={r.roles} /> },
                                { key: 's', header: t('org.col.status'), render: (r) => <UserStatusBadge status={r.status} /> },
                                { key: 'l', header: t('user.lastLogin'), render: (r) => (r.last_login_at ? formatDateTime(r.last_login_at, locale) : t('user.never')) },
                                { key: 'a', header: t('org.col.actions'), className: 'w-16', render: (r) => {
                                    const items = [{ key: 'view', label: t('org.view'), icon: 'eye', onClick: () => navigate(`/users/${r.id}`) }];
                                    if (can('identity.user.status') && r.id !== me?.user.id) {
                                        if (r.status === 'active') items.push({ key: 'suspend', label: t('user.suspend'), icon: 'lock', danger: true, onClick: () => setPending({ row: r, action: 'suspend' }) } as never);
                                        if (r.status === 'suspended') items.push({ key: 'activate', label: t('user.activate'), icon: 'check', onClick: () => setPending({ row: r, action: 'activate' }) } as never);
                                        if (r.status !== 'archived') items.push({ key: 'archive', label: t('org.archive'), icon: 'archive', danger: true, onClick: () => setPending({ row: r, action: 'archive' }) } as never);
                                        else items.push({ key: 'restore', label: t('org.restore'), icon: 'restore', onClick: () => setPending({ row: r, action: 'restore' }) } as never);
                                    }
                                    if (can('identity.user.password_reset') && r.id !== me?.user.id && r.status !== 'archived') items.push({ key: 'reset', label: t('user.resetPassword'), icon: 'lock', onClick: () => setPending({ row: r, action: 'reset' }) } as never);
                                    if (can('identity.user.delete') && r.id !== me?.user.id) items.push({ key: 'delete', label: t('del.delete'), icon: 'trash', danger: true, onClick: () => setDel({ name: r.name, path: `/users/${r.id}` }) } as never);
                                    return <RowActions label={t('org.rowActions', { name: r.name })} items={items} />;
                                } },
                            ]} />
                        <div className="flex gap-2 px-4 pb-2 pt-1 text-xs text-muted">
                            <span>{t('user.sortBy')}:</span>
                            {(['name', 'created_at', 'last_login_at', 'status'] as const).map((k) => (
                                <button key={k} type="button" className={`underline-offset-2 hover:underline ${sort === k ? 'font-semibold text-fg' : ''}`} onClick={() => sortBy(k)}>{t(`user.sort.${k}` as MessageKey)}{sort === k ? (dir === 'asc' ? ' ↑' : ' ↓') : ''}</button>
                            ))}
                        </div>
                        <Pager meta={list.data.meta} onPage={setPage} />
                    </>
                )}
            </Card>
            <DeleteDialog target={del} onClose={() => setDel(null)} onDeleted={() => list.reload()} />
            <ConfirmDialog open={!!pending} busy={busy} danger={pending?.action === 'suspend' || pending?.action === 'archive'}
                title={pending ? t(`user.confirm.${pending.action}.title` as MessageKey, { name: pending.row.name }) : ''}
                body={pending ? t(`user.confirm.${pending.action}.body` as MessageKey) : ''}
                confirmLabel={pending ? t(`user.confirm.${pending.action}.cta` as MessageKey) : ''}
                onConfirm={() => void run()} onCancel={() => setPending(null)} />
            <PasswordRevealDialog password={secret?.password ?? null} username={secret?.username} onClose={() => setSecret(null)} />
        </>
    );
}
