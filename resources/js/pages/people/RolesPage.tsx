import { ConfirmDialog } from '@/components/ConfirmDialog';
import { DataTable } from '@/components/DataTable';
import { Icon } from '@/components/Icons';
import { FormDialog, RowActions } from '@/components/org';
import type { PermissionRow, RoleRow } from '@/components/people';
import { EmptyState, ErrorState, Notice, TableSkeleton } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, StatusBadge, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { formatNumber, localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useMemo, useState } from 'react';
import type { MessageKey } from '@/i18n';

const GROUPS = ['organization', 'access', 'workforce', 'settings', 'audit', 'accounting', 'operations', 'reports', 'security', 'dashboard'];

export default function RolesPage() {
    const { t, locale, can, toast } = useApp();
    const list = useFetch<{ data: RoleRow[] }>('/roles');
    const perms = useFetch<{ data: PermissionRow[] }>('/permissions');
    const manage = can('access.role.manage');
    const [edit, setEdit] = useState<{ open: boolean; role: RoleRow | null; copyOf?: RoleRow }>({ open: false, role: null });
    const [pending, setPending] = useState<{ row: RoleRow; action: 'archive' | 'restore' } | null>(null);
    const [busy, setBusy] = useState(false);

    const run = async () => {
        if (!pending) return;
        setBusy(true);
        try { await api('POST', `/roles/${pending.row.id}/${pending.action}`); toast('success', t(pending.action === 'archive' ? 'bt.archived' : 'bt.restored')); setPending(null); list.reload(); }
        catch (e) { toast('error', e instanceof ApiError ? e.message : t('err.genericBody')); } finally { setBusy(false); }
    };

    return (
        <>
            <PageHeader title={t('role.title')} description={t('role.desc')} actions={manage && <Button onClick={() => setEdit({ open: true, role: null })}><Icon name="plus" size={16} />{t('role.add')}</Button>} />
            <div className="mb-4"><Notice tone="info">{t('role.note')}</Notice></div>
            <Card>
                {list.loading && !list.data ? <TableSkeleton cols={5} /> : list.error ? <ErrorState onRetry={list.reload} /> : !list.data || list.data.data.length === 0 ? <EmptyState title={t('org.empty')} icon="shield" /> : (
                    <DataTable caption={t('role.title')} rows={list.data.data} rowKey={(r) => r.id} pageSize={Number.MAX_SAFE_INTEGER} columns={[
                        { key: 'n', header: t('org.col.name'), render: (r) => (
                            <div><button type="button" className="font-medium text-primary hover:underline" onClick={() => setEdit({ open: true, role: r })}>{localName(r, locale)}</button>
                                {r.is_protected && <StatusBadge tone="warning">{t('role.protected')}</StatusBadge>} {r.is_system && !r.is_protected && <StatusBadge tone="neutral">{t('role.builtin')}</StatusBadge>}</div>) },
                        { key: 'sc', header: t('role.scopeLimit'), render: (r) => t(`user.scope.${r.scope_limit}` as MessageKey) },
                        { key: 'p', header: t('role.permissions'), className: 'tnum', render: (r) => formatNumber(r.permission_count ?? 0, locale) },
                        { key: 'u', header: t('role.users'), className: 'tnum', render: (r) => formatNumber(r.user_count ?? 0, locale) },
                        { key: 's', header: t('org.col.status'), render: (r) => <StatusBadge tone={r.status === 'active' ? 'success' : 'neutral'}>{r.status === 'active' ? t('common.active') : t('common.archived')}</StatusBadge> },
                        { key: 'a', header: t('org.col.actions'), className: 'w-16', render: (r) => manage ? (
                            <RowActions label={t('org.rowActions', { name: r.name })} items={[
                                { key: 'view', label: r.is_protected ? t('org.view') : t('org.edit'), icon: r.is_protected ? 'eye' : 'edit', onClick: () => setEdit({ open: true, role: r }) },
                                { key: 'dup', label: t('role.duplicate'), icon: 'plus', onClick: () => setEdit({ open: true, role: null, copyOf: r }) },
                                ...(!r.is_system ? [r.status === 'active' ? { key: 'arch', label: t('org.archive'), icon: 'archive', danger: true, onClick: () => setPending({ row: r, action: 'archive' }) } : { key: 'res', label: t('org.restore'), icon: 'restore', onClick: () => setPending({ row: r, action: 'restore' }) }] : []),
                            ]} />) : null },
                    ]} />
                )}
            </Card>
            <RoleEditor state={edit} perms={perms.data?.data ?? []} manage={manage} onClose={() => setEdit({ open: false, role: null })} onSaved={() => { setEdit({ open: false, role: null }); list.reload(); }} />
            <ConfirmDialog open={!!pending} busy={busy} danger={pending?.action === 'archive'} title={pending ? t(pending.action === 'archive' ? 'bt.confirm.archive.title' : 'bt.confirm.restore.title', { name: pending.row.name }) : ''}
                body={t('role.archiveBody')} confirmLabel={pending ? t(pending.action === 'archive' ? 'org.archive' : 'org.restore') : ''} onConfirm={() => void run()} onCancel={() => setPending(null)} />
        </>
    );
}

function RoleEditor({ state, perms, manage, onClose, onSaved }: { state: { open: boolean; role: RoleRow | null; copyOf?: RoleRow }; perms: PermissionRow[]; manage: boolean; onClose: () => void; onSaved: () => void }) {
    const { t, locale, toast } = useApp();
    const source = state.role ?? state.copyOf ?? null;
    const detail = useFetch<{ data: RoleRow }>(state.open && source ? `/roles/${source.id}` : null);
    const [name, setName] = useState('');
    const [nameBn, setNameBn] = useState('');
    const [scope, setScope] = useState('company');
    const [sel, setSel] = useState<Set<string>>(new Set());
    const [search, setSearch] = useState('');
    const [confirmRisk, setConfirmRisk] = useState(false);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const readOnly = !manage || !!state.role?.is_protected;

    useEffect(() => {
        if (!state.open) return;
        setErr(''); setSearch(''); setConfirmRisk(false);
        setName(state.copyOf ? `${state.copyOf.name} (copy)` : state.role?.name ?? '');
        setNameBn(state.role?.name_bn ?? '');
        setScope(state.role?.scope_limit ?? (state.copyOf?.scope_limit === 'group' ? 'company' : state.copyOf?.scope_limit ?? 'company'));
        setSel(new Set());
    }, [state.open, state.role, state.copyOf]);
    useEffect(() => { if (detail.data) setSel(new Set(detail.data.data.permissions ?? [])); }, [detail.data]);

    const groups = useMemo(() => {
        const q = search.trim().toLowerCase();
        const by: Record<string, PermissionRow[]> = {};
        perms.filter((p) => !q || p.key.includes(q) || p.name.toLowerCase().includes(q)).forEach((p) => { (by[p.group] ??= []).push(p); });
        return Object.entries(by).sort((a, b) => GROUPS.indexOf(a[0]) - GROUPS.indexOf(b[0]));
    }, [perms, search]);
    const original = new Set(detail.data?.data.permissions ?? []);
    const addedRisky = perms.filter((p) => p.is_sensitive && sel.has(p.key) && !original.has(p.key));

    const save = async (confirmed = false) => {
        if (!name.trim()) { setErr(t('err.fieldRequired')); return; }
        if (addedRisky.length && !confirmed) { setConfirmRisk(true); return; }
        setBusy(true); setErr('');
        try {
            const body = { name: name.trim(), name_bn: nameBn.trim() || null, scope_limit: scope, permissions: [...sel] };
            if (state.role) await api('PATCH', `/roles/${state.role.id}`, body);
            else if (state.copyOf) await api('POST', `/roles/${state.copyOf.id}/duplicate`, { name: name.trim() });
            else await api('POST', '/roles', body);
            toast('success', t('role.saved'));
            onSaved();
        } catch (e) { setErr(e instanceof ApiError ? e.message : t('err.genericBody')); } finally { setBusy(false); setConfirmRisk(false); }
    };

    const toggle = (k: string, on: boolean) => setSel((s) => { const n = new Set(s); if (on) n.add(k); else n.delete(k); return n; });
    const isSystem = !!state.role?.is_system;

    return (
        <>
            <FormDialog open={state.open} wide title={state.role ? localName(state.role, locale) : state.copyOf ? t('role.duplicate') : t('role.add')} onClose={onClose}
                footer={<><Button variant="secondary" onClick={onClose}>{t('common.close')}</Button>{!readOnly && <Button loading={busy} onClick={() => void save()}>{t('common.save')}</Button>}</>}>
                {err && <div role="alert"><Notice tone="danger">{err}</Notice></div>}
                {state.role?.is_protected && <Notice tone="warning">{t('role.protectedNote')}</Notice>}
                <div className="grid gap-3 sm:grid-cols-3">
                    <Field label={`${t('org.form.name')} *`} id="r-name"><TextInput id="r-name" value={name} onChange={(e) => setName(e.target.value)} disabled={readOnly || isSystem} maxLength={80} /></Field>
                    <Field label={t('org.form.nameBn')} id="r-bn"><TextInput id="r-bn" lang="bn" value={nameBn} onChange={(e) => setNameBn(e.target.value)} disabled={readOnly || isSystem} /></Field>
                    <Field label={t('role.scopeLimit')} id="r-sc"><SelectInput id="r-sc" value={scope} onChange={(e) => setScope(e.target.value)} disabled={readOnly || isSystem}>{(['branch', 'company', 'group'] as const).map((s) => <option key={s} value={s}>{t(`user.scope.${s}` as MessageKey)}</option>)}</SelectInput></Field>
                </div>
                {state.copyOf && <Notice tone="info">{t('role.copyNote')}</Notice>}
                {!state.copyOf && (
                    <>
                        <TextInput aria-label={t('common.search')} placeholder={t('role.searchPermissions')} value={search} onChange={(e) => setSearch(e.target.value)} />
                        <div className="max-h-[46vh] space-y-4 overflow-y-auto pr-1">
                            {groups.map(([g, rows]) => (
                                <fieldset key={g}>
                                    <legend className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted">{t(`perm.group.${g}` as MessageKey)}</legend>
                                    <ul className="space-y-1">
                                        {rows.map((p) => (
                                            <li key={p.key} className="flex items-start justify-between gap-2 text-sm">
                                                <label className="flex items-start gap-2">
                                                    <input type="checkbox" className="mt-1" checked={sel.has(p.key)} disabled={readOnly || p.status === 'planned'} onChange={(e) => toggle(p.key, e.target.checked)} />
                                                    <span><span>{p.name}</span> <code className="text-xs text-muted">{p.key}</code></span>
                                                </label>
                                                <span className="shrink-0">{p.status === 'planned' ? <StatusBadge tone="neutral">{t('common.planned')}</StatusBadge> : p.is_sensitive ? <StatusBadge tone="warning">{t('role.sensitive')}</StatusBadge> : null}</span>
                                            </li>
                                        ))}
                                    </ul>
                                </fieldset>
                            ))}
                            {groups.length === 0 && <p className="text-sm text-muted">{t('common.noResults')}</p>}
                        </div>
                        <p className="text-xs text-muted">{t('role.plannedNote')}</p>
                    </>
                )}
            </FormDialog>
            <ConfirmDialog open={confirmRisk} danger title={t('role.risk.title')} body={t('role.risk.body', { n: addedRisky.length })} confirmLabel={t('role.risk.cta')} busy={busy} onCancel={() => setConfirmRisk(false)} onConfirm={() => void save(true)} />
        </>
    );
}
