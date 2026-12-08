import { api, ApiError } from '@/lib/api';
import { localName } from '@/lib/format';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { BranchFormDialog, type BranchRow } from './BranchForm';
import { ConfirmDialog } from './ConfirmDialog';
import { DeleteDialog, type DeleteTarget } from './DeleteDialog';
import { DataTable } from './DataTable';
import { EntityStatusBadge, RowActions } from './org';

type Action = 'activate' | 'deactivate' | 'archive' | 'restore';

/** Branch rows with edit/status actions. Used by the Branches page and the company profile tab. */
export function BranchTable({ rows, showCompany, onChanged }: { rows: BranchRow[]; showCompany: boolean; onChanged: () => void }) {
    const { t, locale, can, toast, refresh } = useApp();
    const [edit, setEdit] = useState<BranchRow | null>(null);
    const [pending, setPending] = useState<{ row: BranchRow; action: Action } | null>(null);
    const [busy, setBusy] = useState(false);
    const [del, setDel] = useState<DeleteTarget | null>(null);

    const run = async () => {
        if (!pending) return;
        setBusy(true);
        try {
            await api('POST', `/branches/${pending.row.id}/${pending.action}`);
            toast('success', t(`org.branch.done.${pending.action}` as MessageKey));
            setPending(null);
            onChanged();
            void refresh();
        } catch (e) {
            toast('error', e instanceof ApiError ? e.message : t('err.genericBody'));
            setPending(null);
        } finally {
            setBusy(false);
        }
    };

    const ask = (row: BranchRow, action: Action) => setPending({ row, action });

    return (
        <>
            <DataTable
                caption={t('org.branches.title')}
                rows={rows}
                rowKey={(r) => r.id}
                pageSize={Number.MAX_SAFE_INTEGER}
                columns={[
                    { key: 'name', header: t('org.col.name'), render: (r) => <span className="font-medium">{localName(r, locale)}</span> },
                    { key: 'code', header: t('org.col.code'), render: (r) => <code>{r.code}</code> },
                    ...(showCompany ? [{ key: 'company', header: t('org.col.company'), render: (r: BranchRow) => (r.company ? localName(r.company, locale) : '—') }] : []),
                    { key: 'type', header: t('org.col.type'), render: (r) => t(`branchType.${r.branch_type}` as MessageKey) },
                    { key: 'unit', header: t('org.col.unit'), render: (r) => (r.is_primary_unit ? t('common.primaryUnit') : '—') },
                    { key: 's', header: t('org.col.status'), render: (r) => <EntityStatusBadge status={r.status} /> },
                    { key: 'a', header: t('org.col.actions'), className: 'w-16', render: (r) => (
                        <RowActions label={t('org.rowActions', { name: r.name })} items={[
                            ...(can('organization.branch.update') && r.status !== 'archived' ? [{ key: 'edit', label: t('org.edit'), icon: 'edit', onClick: () => setEdit(r) }] : []),
                            ...(can('organization.branch.archive') ? (
                                r.status === 'active' ? [
                                    { key: 'deactivate', label: t('org.deactivate'), icon: 'clock', onClick: () => ask(r, 'deactivate') },
                                    { key: 'archive', label: t('org.archive'), icon: 'archive', danger: true, onClick: () => ask(r, 'archive') },
                                ] : r.status === 'inactive' ? [
                                    { key: 'activate', label: t('org.activate'), icon: 'check', onClick: () => ask(r, 'activate') },
                                    { key: 'archive', label: t('org.archive'), icon: 'archive', danger: true, onClick: () => ask(r, 'archive') },
                                ] : [{ key: 'restore', label: t('org.restore'), icon: 'restore', onClick: () => ask(r, 'restore') }]
                            ) : []),
                            ...(can('organization.branch.delete') ? [{ key: 'delete', label: t('del.delete'), icon: 'trash', danger: true, onClick: () => setDel({ name: r.name, path: `/branches/${r.id}` }) }] : []),
                        ]} />
                    ) },
                ]}
            />
            <BranchFormDialog open={!!edit} branch={edit} onClose={() => setEdit(null)} onSaved={() => { setEdit(null); onChanged(); }} />
            <DeleteDialog target={del} onClose={() => setDel(null)} onDeleted={() => { onChanged(); void refresh(); }} />
            <ConfirmDialog
                open={!!pending}
                title={pending ? t(`org.branch.confirm.${pending.action}.title` as MessageKey, { name: pending.row.name }) : ''}
                body={pending ? t(`org.branch.confirm.${pending.action}.body` as MessageKey) : ''}
                confirmLabel={pending ? t(`org.${pending.action}` as MessageKey) : ''}
                danger={pending?.action === 'archive'}
                busy={busy}
                onConfirm={() => void run()}
                onCancel={() => setPending(null)}
            />
        </>
    );
}
