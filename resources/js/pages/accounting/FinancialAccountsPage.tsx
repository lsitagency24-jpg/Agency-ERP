import { DataTable, type Column } from '@/components/DataTable';
import { Icon } from '@/components/Icons';
import { FormDialog, RowActions, firstErrors } from '@/components/org';
import { ErrorState, Notice } from '@/components/States';
import { Button, Card, Field, FilterBar, PageHeader, SelectInput, StatusBadge, TextArea, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useState } from 'react';
import { BookSelect, errMsg, Money, NoBooks, numCell, useBook } from './shared';

type FA = { uuid: string; type: string; display_name: string; provider: string | null; masked_identifier: string | null; status: string; currency: string; description: string | null; branch: string | null; ledger_account: { code: string; name: string }; balance: string };
const TYPES = ['cash_in_hand', 'office_cash_counter', 'petty_cash', 'bank', 'bkash', 'nagad', 'rocket', 'other_mfs', 'other'];
const blank = { type: 'cash_in_hand', display_name: '', provider: '', masked_identifier: '', description: '' };

export default function FinancialAccountsPage() {
    const { t, can, toast } = useApp();
    const { book, books, setBook, loading: bl, error: be, reload: br } = useBook();
    const res = useFetch<{ data: FA[] }>(book ? `/accounting/financial-accounts?book=${book.uuid}` : null, [book?.uuid]);
    const manage = can('accounting.financial_account.manage');
    const [form, setForm] = useState<{ open: boolean; fa: FA | null }>({ open: false, fa: null });
    const [f, setF] = useState(blank);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const rows = res.data?.data ?? [];

    useEffect(() => {
        if (!form.open) return;
        setErrors({});
        setSaving(false);
        const x = form.fa;
        setF(x ? { type: x.type, display_name: x.display_name, provider: x.provider ?? '', masked_identifier: x.masked_identifier ?? '', description: x.description ?? '' } : blank);
    }, [form]);

    const save = async () => {
        if (saving || !book) return;
        if (!f.display_name.trim()) { setErrors({ display_name: t('err.fieldRequired') }); return; }
        setSaving(true);
        const common = { display_name: f.display_name.trim(), provider: f.provider.trim() || null, masked_identifier: f.masked_identifier.trim() || null, description: f.description.trim() || null };
        try {
            if (form.fa) await api('PATCH', `/accounting/financial-accounts/${form.fa.uuid}`, common);
            else await api('POST', '/accounting/financial-accounts', { ...common, type: f.type, book: book.uuid });
            toast('success', t('acc.fin.saved'));
            setForm({ open: false, fa: null });
            res.reload();
        } catch (e) {
            setSaving(false);
            if (e instanceof ApiError && e.status === 422 && Object.keys(e.fieldErrors).length) setErrors(firstErrors(e.fieldErrors));
            else if (e instanceof ApiError && e.code === 'unsafe_identifier') setErrors({ masked_identifier: e.message });
            else toast('error', errMsg(e, t('acc.err.generic')));
        }
    };
    const toggle = async (fa: FA) => {
        try {
            await api('PATCH', `/accounting/financial-accounts/${fa.uuid}`, { status: fa.status === 'active' ? 'inactive' : 'active' });
            res.reload();
        } catch (e) {
            toast('error', errMsg(e, t('acc.err.generic')));
        }
    };

    const cols: Column<FA>[] = [
        { key: 'n', header: t('acc.fin.name'), render: (a) => <span className="font-medium">{a.display_name}</span> },
        { key: 't', header: t('acc.fin.type'), render: (a) => t(`acc.type.${a.type}` as never) },
        { key: 'p', header: t('acc.fin.provider'), render: (a) => a.provider ?? '—' },
        { key: 'm', header: t('acc.fin.masked'), render: (a) => a.masked_identifier ?? '—' },
        { key: 'l', header: t('acc.fin.ledger'), render: (a) => <code>{a.ledger_account.code}</code> },
        { key: 's', header: t('acc.initStatus'), render: (a) => <StatusBadge tone={a.status === 'active' ? 'success' : 'neutral'}>{t(`status.${a.status}` as never)}</StatusBadge> },
        { key: 'b', header: t('acc.fin.balance'), className: numCell, render: (a) => <Money value={a.balance} /> },
        ...(manage ? [{ key: 'a', header: '', render: (a: FA) => (
            <RowActions label={a.display_name} items={[
                { key: 'e', label: t('common.edit' as never), icon: 'edit', onClick: () => setForm({ open: true, fa: a }) },
                { key: 't', label: a.status === 'active' ? t('acc.fin.deactivate') : t('acc.fin.activate'), icon: a.status === 'active' ? 'archive' : 'restore', onClick: () => toggle(a) },
            ]} />) }] : []),
    ];

    return (
        <>
            <PageHeader title={t('acc.fin.title')} description={t('acc.fin.desc')} actions={manage && book && <Button onClick={() => setForm({ open: true, fa: null })}><Icon name="plus" size={16} />{t('acc.fin.add')}</Button>} />
            {be ? <ErrorState onRetry={br} /> : !bl && books.length === 0 ? <NoBooks /> : (
                <div className="space-y-4">
                    <FilterBar><BookSelect books={books} value={book?.uuid ?? ''} onChange={setBook} /></FilterBar>
                    {res.error ? <ErrorState onRetry={res.reload} /> : <Card flush><DataTable caption={t('acc.fin.title')} columns={cols} rows={rows} rowKey={(a) => a.uuid} loading={res.loading || bl} empty={{ title: t('acc.fin.empty'), icon: 'briefcase' }} /></Card>}
                </div>
            )}
            <FormDialog open={form.open} title={t('acc.fin.add')} onClose={() => setForm({ open: false, fa: null })}
                footer={<><Button variant="secondary" onClick={() => setForm({ open: false, fa: null })}>{t('common.cancel')}</Button><Button loading={saving} onClick={save}>{t('common.save')}</Button></>}>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field label={t('acc.fin.type')} id="fa-type" error={errors.type}>
                        <SelectInput id="fa-type" value={f.type} disabled={!!form.fa} onChange={(e) => setF({ ...f, type: e.target.value })}>{TYPES.map((x) => <option key={x} value={x}>{t(`acc.type.${x}` as never)}</option>)}</SelectInput>
                    </Field>
                    <Field label={t('acc.fin.name')} id="fa-name" error={errors.display_name}><TextInput id="fa-name" value={f.display_name} onChange={(e) => setF({ ...f, display_name: e.target.value })} invalid={!!errors.display_name} /></Field>
                    <Field label={t('acc.fin.provider')} id="fa-prov" error={errors.provider}><TextInput id="fa-prov" value={f.provider} onChange={(e) => setF({ ...f, provider: e.target.value })} /></Field>
                    <Field label={t('acc.fin.masked')} id="fa-mask" hint={t('acc.fin.maskedHint')} error={errors.masked_identifier}><TextInput id="fa-mask" autoComplete="off" value={f.masked_identifier} onChange={(e) => setF({ ...f, masked_identifier: e.target.value })} invalid={!!errors.masked_identifier} /></Field>
                    <div className="sm:col-span-2"><Field label={t('acc.chart.description')} id="fa-desc" error={errors.description}><TextArea id="fa-desc" rows={2} value={f.description} onChange={(e) => setF({ ...f, description: e.target.value })} /></Field></div>
                </div>
                <div className="mt-3"><Notice tone="info">{t('acc.fin.maskedHint')}</Notice></div>
            </FormDialog>
        </>
    );
}
