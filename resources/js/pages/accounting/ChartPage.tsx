import { DataTable, type Column } from '@/components/DataTable';
import { Icon } from '@/components/Icons';
import { ConfirmDialog } from '@/components/ConfirmDialog';
import { FormDialog, RowActions, firstErrors, useDebounced } from '@/components/org';
import { ErrorState } from '@/components/States';
import { Button, Card, Field, FilterBar, PageHeader, SearchInput, SelectInput, StatusBadge, TextArea, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useState } from 'react';
import { BookSelect, errMsg, InitNotice, Money, NoBooks, numCell, useBook } from './shared';

type Acc = { uuid: string; code: string; name: string; name_bn: string | null; account_class: string; subtype: string | null; normal_balance: string; allow_posting: boolean; is_control: boolean; is_system: boolean; is_active: boolean; description: string | null; parent: string | null; balance?: string };
const CLASSES = ['asset', 'liability', 'equity', 'revenue', 'direct_cost', 'operating_expense', 'other'];
const blank = { code: '', name: '', name_bn: '', account_class: 'asset', normal_balance: 'debit', parent: '', allow_posting: true, description: '' };

export default function ChartPage() {
    const { t, locale, can, toast } = useApp();
    const { book, books, setBook, loading: bl, error: be, reload: br } = useBook();
    const [cls, setCls] = useState('');
    const [q, setQ] = useState('');
    const [archived, setArchived] = useState(false);
    const dq = useDebounced(q);
    const path = book ? `/accounting/accounts?book=${book.uuid}&status=${archived ? 'all' : 'active'}${cls ? `&class=${cls}` : ''}${dq ? `&q=${encodeURIComponent(dq)}` : ''}` : null;
    const res = useFetch<{ data: Acc[] }>(path, [path]);
    const manage = can('accounting.chart.manage');
    const [form, setForm] = useState<{ open: boolean; acc: Acc | null }>({ open: false, acc: null });
    const [f, setF] = useState(blank);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const [pending, setPending] = useState<{ acc: Acc; action: 'archive' | 'restore' } | null>(null);
    const [busy, setBusy] = useState(false);
    const rows = res.data?.data ?? [];
    const byUuid = new Map(rows.map((a) => [a.uuid, a]));

    useEffect(() => {
        if (!form.open) return;
        setErrors({});
        setSaving(false);
        const a = form.acc;
        setF(a ? { code: a.code, name: a.name, name_bn: a.name_bn ?? '', account_class: a.account_class, normal_balance: a.normal_balance, parent: a.parent ?? '', allow_posting: a.allow_posting, description: a.description ?? '' } : blank);
    }, [form]);

    const save = async () => {
        if (saving || !book) return;
        const e: Record<string, string> = {};
        if (!/^\d{4,8}$/.test(f.code)) e.code = t('acc.chart.codeHint');
        if (!f.name.trim()) e.name = t('err.fieldRequired');
        if (Object.keys(e).length) { setErrors(e); return; }
        setSaving(true);
        const body = { code: f.code, name: f.name.trim(), name_bn: f.name_bn.trim() || null, account_class: f.account_class, normal_balance: f.normal_balance, parent: f.parent || null, allow_posting: f.allow_posting, description: f.description.trim() || null };
        try {
            if (form.acc) await api('PATCH', `/accounting/accounts/${form.acc.uuid}`, body);
            else await api('POST', '/accounting/accounts', { ...body, book: book.uuid });
            toast('success', t('acc.chart.saved'));
            setForm({ open: false, acc: null });
            res.reload();
        } catch (er) {
            setSaving(false);
            if (er instanceof ApiError && er.status === 422 && Object.keys(er.fieldErrors).length) setErrors(firstErrors(er.fieldErrors));
            else toast('error', errMsg(er, t('acc.err.generic')));
        }
    };
    const confirm = async () => {
        if (!pending) return;
        setBusy(true);
        try {
            await api('POST', `/accounting/accounts/${pending.acc.uuid}/${pending.action}`);
            toast('success', t(pending.action === 'archive' ? 'acc.chart.archived' : 'acc.chart.restored'));
            setPending(null);
            res.reload();
        } catch (er) {
            toast('error', errMsg(er, t('acc.err.generic')));
        } finally {
            setBusy(false);
        }
    };

    const cols: Column<Acc>[] = [
        { key: 'code', header: t('acc.chart.code'), render: (a) => <code>{a.code}</code> },
        { key: 'name', header: t('acc.chart.name'), render: (a) => <span className={a.allow_posting ? '' : 'font-semibold'}>{localName(a, locale)}{!a.is_active && <span className="ml-2 text-xs text-muted">({t('status.archived' as never)})</span>}</span> },
        { key: 'cls', header: t('acc.chart.class'), render: (a) => t(`acc.class.${a.account_class}` as never) },
        { key: 'nb', header: t('acc.chart.normal'), render: (a) => t(`acc.normal.${a.normal_balance}` as never) },
        { key: 'post', header: t('acc.chart.posting'), render: (a) => (
            <span className="flex flex-wrap gap-1">
                {!a.allow_posting && <StatusBadge tone="neutral">{t('acc.chart.summary')}</StatusBadge>}
                {a.is_control && <StatusBadge tone="warning">{t('acc.chart.control')}</StatusBadge>}
                {a.is_system && <StatusBadge tone="info">{t('acc.chart.system')}</StatusBadge>}
            </span>) },
        { key: 'par', header: t('acc.chart.parent'), render: (a) => (a.parent && byUuid.get(a.parent) ? byUuid.get(a.parent)!.code : '—') },
        ...(rows.some((a) => a.balance !== undefined) ? [{ key: 'bal', header: t('acc.chart.balance'), className: numCell, render: (a: Acc) => <Money value={a.balance} dashZero /> }] : []),
        ...(manage ? [{ key: 'act', header: '', render: (a: Acc) => (
            <RowActions label={a.code} items={[
                { key: 'edit', label: t('common.edit' as never), icon: 'edit', onClick: () => setForm({ open: true, acc: a }) },
                a.is_active ? { key: 'arch', label: t('acc.chart.archive'), icon: 'archive', onClick: () => setPending({ acc: a, action: 'archive' }), danger: true }
                    : { key: 'rest', label: t('acc.chart.restore'), icon: 'restore', onClick: () => setPending({ acc: a, action: 'restore' }) },
            ]} />) }] : []),
    ];

    return (
        <>
            <PageHeader title={t('acc.chart.title')} description={t('acc.chart.desc')} actions={manage && book && <Button onClick={() => setForm({ open: true, acc: null })}><Icon name="plus" size={16} />{t('acc.chart.add')}</Button>} />
            {be ? <ErrorState onRetry={br} /> : !bl && books.length === 0 ? <NoBooks /> : (
                <div className="space-y-4">
                    <FilterBar>
                        <BookSelect books={books} value={book?.uuid ?? ''} onChange={setBook} />
                        <SearchInput aria-label={t('acc.chart.search')} placeholder={t('acc.chart.search')} value={q} onChange={(e) => setQ(e.target.value)} />
                        <SelectInput aria-label={t('acc.chart.class')} value={cls} onChange={(e) => setCls(e.target.value)} className="max-w-44">
                            <option value="">{t('acc.chart.allClasses')}</option>
                            {CLASSES.map((c) => <option key={c} value={c}>{t(`acc.class.${c}` as never)}</option>)}
                        </SelectInput>
                        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={archived} onChange={(e) => setArchived(e.target.checked)} />{t('acc.chart.showArchived')}</label>
                    </FilterBar>
                    {book && <InitNotice status={book.initialization_status} hasPostings />}
                    {res.error ? <ErrorState onRetry={res.reload} /> : (
                        <Card flush><DataTable caption={t('acc.chart.title')} columns={cols} rows={rows} rowKey={(a) => a.uuid} pageSize={25} loading={res.loading || bl} empty={{ title: t('acc.chart.empty'), icon: 'layers' }} /></Card>
                    )}
                </div>
            )}
            <FormDialog open={form.open} title={form.acc ? t('acc.chart.edit') : t('acc.chart.add')} onClose={() => setForm({ open: false, acc: null })}
                footer={<><Button variant="secondary" onClick={() => setForm({ open: false, acc: null })}>{t('common.cancel')}</Button><Button loading={saving} onClick={save}>{t('common.save')}</Button></>}>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field label={t('acc.chart.code')} id="ac-code" hint={t('acc.chart.codeHint')} error={errors.code}><TextInput id="ac-code" inputMode="numeric" value={f.code} onChange={(e) => setF({ ...f, code: e.target.value })} invalid={!!errors.code} /></Field>
                    <Field label={t('acc.chart.class')} id="ac-class" error={errors.account_class}>
                        <SelectInput id="ac-class" value={f.account_class} onChange={(e) => setF({ ...f, account_class: e.target.value })}>{CLASSES.map((c) => <option key={c} value={c}>{t(`acc.class.${c}` as never)}</option>)}</SelectInput>
                    </Field>
                    <Field label={t('acc.chart.name')} id="ac-name" error={errors.name}><TextInput id="ac-name" value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} invalid={!!errors.name} /></Field>
                    <Field label={t('acc.chart.nameBn')} id="ac-namebn" error={errors.name_bn}><TextInput id="ac-namebn" value={f.name_bn} onChange={(e) => setF({ ...f, name_bn: e.target.value })} /></Field>
                    <Field label={t('acc.chart.normal')} id="ac-nb" error={errors.normal_balance}>
                        <SelectInput id="ac-nb" value={f.normal_balance} onChange={(e) => setF({ ...f, normal_balance: e.target.value })}>{['debit', 'credit'].map((c) => <option key={c} value={c}>{t(`acc.normal.${c}` as never)}</option>)}</SelectInput>
                    </Field>
                    <Field label={t('acc.chart.parent')} id="ac-par" error={errors.parent}>
                        <SelectInput id="ac-par" value={f.parent} onChange={(e) => setF({ ...f, parent: e.target.value })}>
                            <option value="">{t('acc.chart.noParent')}</option>
                            {rows.filter((a) => a.uuid !== form.acc?.uuid && a.is_active).map((a) => <option key={a.uuid} value={a.uuid}>{a.code} {localName(a, locale)}</option>)}
                        </SelectInput>
                    </Field>
                    <div className="sm:col-span-2"><label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.allow_posting} onChange={(e) => setF({ ...f, allow_posting: e.target.checked })} />{t('acc.chart.allowPosting')}</label></div>
                    <div className="sm:col-span-2"><Field label={t('acc.chart.description')} id="ac-desc" error={errors.description}><TextArea id="ac-desc" rows={2} value={f.description} onChange={(e) => setF({ ...f, description: e.target.value })} /></Field></div>
                </div>
            </FormDialog>
            <ConfirmDialog open={!!pending} title={pending ? `${pending.acc.code} ${pending.acc.name}` : ''} body={pending?.action === 'archive' ? t('acc.chart.archiveBody') : ''} confirmLabel={pending?.action === 'archive' ? t('acc.chart.archive') : t('acc.chart.restore')} danger={pending?.action === 'archive'} busy={busy} onConfirm={confirm} onCancel={() => setPending(null)} />
        </>
    );
}
