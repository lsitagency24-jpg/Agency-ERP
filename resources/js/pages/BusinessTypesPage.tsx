import { DeleteDialog, type DeleteTarget } from '@/components/DeleteDialog';
import { ConfirmDialog } from '@/components/ConfirmDialog';
import { DataTable } from '@/components/DataTable';
import { Icon } from '@/components/Icons';
import { ModuleChecklist, type RegistryModule } from '@/components/ModuleChecklist';
import { EntityStatusBadge, FormDialog, RowActions, firstErrors } from '@/components/org';
import { EmptyState, ErrorState, Notice, TableSkeleton } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, TextArea, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { formatNumber, localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useRef, useState } from 'react';

type BType = { code: string; name: string; name_bn: string | null; description: string | null; description_bn: string | null; default_modules: string[]; status: 'active' | 'archived'; companies_count: number };
const blank = { name: '', name_bn: '', description: '', description_bn: '' };

export default function BusinessTypesPage() {
    const { t, locale, can, toast } = useApp();
    const [status, setStatus] = useState('all');
    const [del, setDel] = useState<DeleteTarget | null>(null);
    const list = useFetch<{ data: BType[] }>(`/business-types?status=${status}`);
    const registry = useFetch<{ data: RegistryModule[] }>('/modules');
    const manage = can('organization.business_type.manage');
    const [form, setForm] = useState<{ open: boolean; type: BType | null }>({ open: false, type: null });
    const [f, setF] = useState(blank);
    const [mods, setMods] = useState<Set<string>>(new Set());
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const [pending, setPending] = useState<{ row: BType; action: 'archive' | 'restore' } | null>(null);
    const [busy, setBusy] = useState(false);
    const lock = useRef(false);

    useEffect(() => {
        if (!form.open) return;
        lock.current = false;
        setSaving(false);
        setErrors({});
        const x = form.type;
        setF(x ? { name: x.name, name_bn: x.name_bn ?? '', description: x.description ?? '', description_bn: x.description_bn ?? '' } : blank);
        setMods(new Set(x?.default_modules ?? []));
    }, [form]);

    const save = async () => {
        if (lock.current) return;
        if (!f.name.trim()) { setErrors({ name: t('err.fieldRequired') }); return; }
        lock.current = true;
        setSaving(true);
        const text = (v: string) => (v.trim() === '' ? null : v.trim());
        const body = { name: f.name.trim(), name_bn: text(f.name_bn), description: text(f.description), description_bn: text(f.description_bn), default_modules: [...mods] };
        try {
            if (form.type) await api('PATCH', `/business-types/${form.type.code}`, body);
            else await api('POST', '/business-types', body);
            toast('success', t('bt.saved'));
            setForm({ open: false, type: null });
            list.reload();
        } catch (e) {
            lock.current = false;
            setSaving(false);
            if (e instanceof ApiError && e.status === 422) setErrors(firstErrors(e.fieldErrors));
            else toast('error', e instanceof ApiError ? e.message : t('err.genericBody'));
        }
    };

    const run = async () => {
        if (!pending) return;
        setBusy(true);
        try {
            await api('POST', `/business-types/${pending.row.code}/${pending.action}`);
            toast('success', t(pending.action === 'archive' ? 'bt.archived' : 'bt.restored'));
            setPending(null);
            list.reload();
        } catch (e) { toast('error', e instanceof ApiError ? e.message : t('err.genericBody')); } finally { setBusy(false); }
    };

    const err = (k: string) => errors[k] || undefined;
    return (
        <>
            <PageHeader title={t('bt.title')} description={t('bt.desc')}
                actions={manage && <Button onClick={() => setForm({ open: true, type: null })}><Icon name="plus" size={16} />{t('bt.add')}</Button>} />
            <div className="mb-4"><Notice tone="info">{t('bt.note')}</Notice></div>
            <Card>
                <div className="mb-3 max-w-xs">
                    <SelectInput aria-label={t('org.col.status')} value={status} onChange={(e) => setStatus(e.target.value)}>
                        <option value="all">{t('common.all')}</option><option value="active">{t('common.active')}</option><option value="archived">{t('common.archived')}</option>
                    </SelectInput>
                </div>
                {list.loading && !list.data ? <TableSkeleton cols={5} /> : list.error ? <ErrorState onRetry={list.reload} /> : !list.data || list.data.data.length === 0 ? <EmptyState title={t('org.empty')} icon="layers" /> : (
                    <DataTable
                        caption={t('bt.title')} rows={list.data.data} rowKey={(r) => r.code} pageSize={Number.MAX_SAFE_INTEGER}
                        columns={[
                            { key: 'n', header: t('org.col.name'), render: (r) => <div><span className="font-medium">{localName(r, locale)}</span>{(locale === 'bn' ? r.description_bn || r.description : r.description) && <p className="max-w-md truncate text-xs text-muted">{locale === 'bn' ? r.description_bn || r.description : r.description}</p>}</div> },
                            { key: 'c', header: t('org.col.code'), render: (r) => <code>{r.code}</code> },
                            { key: 'm', header: t('bt.col.modules'), className: 'tnum', render: (r) => formatNumber(r.default_modules.length, locale) },
                            { key: 'k', header: t('bt.col.companies'), className: 'tnum', render: (r) => formatNumber(r.companies_count, locale) },
                            { key: 's', header: t('org.col.status'), render: (r) => <EntityStatusBadge status={r.status} /> },
                            { key: 'a', header: t('org.col.actions'), className: 'w-16', render: (r) => manage ? (
                                <RowActions label={t('org.rowActions', { name: r.name })} items={[
                                    { key: 'edit', label: t('org.edit'), icon: 'edit', onClick: () => setForm({ open: true, type: r }) },
                                    r.status === 'active' ? { key: 'archive', label: t('org.archive'), icon: 'archive', danger: true, onClick: () => setPending({ row: r, action: 'archive' }) } : { key: 'restore', label: t('org.restore'), icon: 'restore', onClick: () => setPending({ row: r, action: 'restore' }) },
                                    ...(can('organization.business_type.delete') ? [{ key: 'delete', label: t('del.delete'), icon: 'trash', danger: true, onClick: () => setDel({ name: r.name, path: `/business-types/${r.code}` }) }] : []),
                                ]} />
                            ) : null },
                        ]}
                    />
                )}
            </Card>
            <FormDialog open={form.open} wide title={t(form.type ? 'bt.edit' : 'bt.add')} onClose={() => setForm({ open: false, type: null })}
                footer={<><Button variant="secondary" onClick={() => setForm({ open: false, type: null })}>{t('common.cancel')}</Button><Button loading={saving} onClick={() => void save()}>{t('common.save')}</Button></>}>
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label={`${t('org.form.name')} *`} id="bt-name" error={err('name')}><TextInput id="bt-name" value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} invalid={!!err('name')} maxLength={150} /></Field>
                    <Field label={t('org.form.nameBn')} id="bt-name_bn" hint={t('org.form.optional')}><TextInput id="bt-name_bn" lang="bn" value={f.name_bn} onChange={(e) => setF({ ...f, name_bn: e.target.value })} maxLength={150} /></Field>
                    <Field label={t('org.form.description')} id="bt-desc" hint={t('org.form.optional')}><TextArea id="bt-desc" value={f.description} onChange={(e) => setF({ ...f, description: e.target.value })} maxLength={1000} /></Field>
                    <Field label={t('bt.descBn')} id="bt-desc-bn" hint={t('org.form.optional')}><TextArea id="bt-desc-bn" lang="bn" value={f.description_bn} onChange={(e) => setF({ ...f, description_bn: e.target.value })} maxLength={1000} /></Field>
                </div>
                <div>
                    <p className="mb-1 text-sm font-medium">{t('bt.template')}</p>
                    <p className="mb-2 text-xs text-muted">{t('bt.templateHint')}</p>
                    <ModuleChecklist modules={registry.data?.data ?? []} selected={mods} idPrefix="bt-mod"
                        onToggle={(k, on) => setMods((s) => { const n = new Set(s); if (on) n.add(k); else n.delete(k); return n; })} />
                </div>
            </FormDialog>
            <DeleteDialog target={del} onClose={() => setDel(null)} onDeleted={() => list.reload()} />
            <ConfirmDialog open={!!pending} title={pending ? t(pending.action === 'archive' ? 'bt.confirm.archive.title' : 'bt.confirm.restore.title', { name: pending.row.name }) : ''}
                body={pending ? t(pending.action === 'archive' ? 'bt.confirm.archive.body' : 'bt.confirm.restore.body') : ''}
                confirmLabel={pending ? t(pending.action === 'archive' ? 'org.archive' : 'org.restore') : ''} danger={pending?.action === 'archive'} busy={busy}
                onConfirm={() => void run()} onCancel={() => setPending(null)} />
        </>
    );
}
