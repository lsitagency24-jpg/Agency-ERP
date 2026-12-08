import { DataTable, type Column } from '@/components/DataTable';
import { Icon } from '@/components/Icons';
import { FormDialog, RowActions, firstErrors } from '@/components/org';
import { ConfirmDialog } from '@/components/ConfirmDialog';
import { ErrorState, Notice } from '@/components/States';
import { Button, Card, DateInput, Field, FilterBar, PageHeader, StatusBadge, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { BookSelect, errMsg, NoBooks, ReasonDialog, useBook } from './shared';

type P = { uuid: string; name: string; starts_on: string; ends_on: string; status: 'open' | 'closed' | 'locked'; fiscal_year: string | null; reopen_reason: string | null };
type Res = { data: { fiscal_years: { id: number; name: string; starts_on: string; ends_on: string }[]; periods: P[] } };
const tone = (s: string) => (s === 'open' ? 'success' : s === 'closed' ? 'warning' : 'neutral');

export default function PeriodsPage() {
    const { t, can, toast } = useApp();
    const { book, books, setBook, loading: bl, error: be, reload: br } = useBook();
    const res = useFetch<Res>(book ? `/accounting/financial-periods?book=${book.uuid}` : null, [book?.uuid]);
    const [yearOpen, setYearOpen] = useState(false);
    const [y, setY] = useState({ name: '', starts_on: '', ends_on: '' });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const [pending, setPending] = useState<{ p: P; action: 'close' | 'lock' | 'reopen' } | null>(null);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState<string | undefined>();
    const periods = res.data?.data.periods ?? [];

    const createYear = async () => {
        if (saving || !book) return;
        const e: Record<string, string> = {};
        if (!y.name.trim()) e.name = t('err.fieldRequired');
        if (!y.starts_on) e.starts_on = t('err.fieldRequired');
        if (!y.ends_on) e.ends_on = t('err.fieldRequired');
        if (Object.keys(e).length) { setErrors(e); return; }
        setSaving(true);
        try {
            await api('POST', '/accounting/fiscal-years', { book: book.uuid, ...y, name: y.name.trim() });
            toast('success', t('acc.per.created'));
            setYearOpen(false);
            setY({ name: '', starts_on: '', ends_on: '' });
            res.reload();
        } catch (er) {
            if (er instanceof ApiError && er.status === 422 && Object.keys(er.fieldErrors).length) setErrors(firstErrors(er.fieldErrors));
            else toast('error', errMsg(er, t('acc.err.generic')));
        } finally {
            setSaving(false);
        }
    };
    const run = async (reason?: string) => {
        if (!pending) return;
        setBusy(true);
        setErr(undefined);
        try {
            await api('POST', `/accounting/financial-periods/${pending.p.uuid}/${pending.action}`, pending.action === 'reopen' ? { reason } : {});
            toast('success', t(pending.action === 'close' ? 'acc.per.closed' : pending.action === 'lock' ? 'acc.per.locked' : 'acc.per.reopened'));
            setPending(null);
            res.reload();
        } catch (e) {
            const m = errMsg(e, t('acc.err.generic'));
            setErr(m);
            toast('error', m);
        } finally {
            setBusy(false);
        }
    };

    const cols: Column<P>[] = [
        { key: 'n', header: t('acc.per.period'), render: (p) => <span className="font-medium">{p.name}</span> },
        { key: 'f', header: t('acc.per.fiscalYear'), render: (p) => p.fiscal_year ?? '—' },
        { key: 's', header: t('acc.per.starts'), render: (p) => p.starts_on },
        { key: 'e', header: t('acc.per.ends'), render: (p) => p.ends_on },
        { key: 'st', header: t('acc.per.status'), render: (p) => <StatusBadge tone={tone(p.status)}>{t(`acc.per.status.${p.status}` as never)}</StatusBadge> },
        { key: 'a', header: '', render: (p) => {
            const items = [
                ...(p.status === 'open' && can('accounting.period.close') ? [{ key: 'c', label: t('acc.per.close'), icon: 'lock', onClick: () => { setErr(undefined); setPending({ p, action: 'close' }); } }] : []),
                ...(p.status === 'closed' && can('accounting.period.close') ? [{ key: 'l', label: t('acc.per.lock'), icon: 'shield', danger: true, onClick: () => { setErr(undefined); setPending({ p, action: 'lock' }); } }] : []),
                ...(p.status === 'closed' && can('accounting.period.reopen') ? [{ key: 'r', label: t('acc.per.reopen'), icon: 'restore', onClick: () => { setErr(undefined); setPending({ p, action: 'reopen' }); } }] : []),
            ];
            return items.length ? <RowActions label={p.name} items={items} /> : null;
        } },
    ];

    return (
        <>
            <PageHeader title={t('acc.per.title')} description={t('acc.per.desc')} actions={can('accounting.period.manage') && book && <Button onClick={() => { setErrors({}); setYearOpen(true); }}><Icon name="plus" size={16} />{t('acc.per.newYear')}</Button>} />
            {be ? <ErrorState onRetry={br} /> : !bl && books.length === 0 ? <NoBooks /> : (
                <div className="space-y-4">
                    <FilterBar><BookSelect books={books} value={book?.uuid ?? ''} onChange={setBook} /></FilterBar>
                    {res.error ? <ErrorState onRetry={res.reload} /> : (
                        <>
                            {res.data && periods.length === 0 && <Notice tone="warning">{t('acc.per.empty')}</Notice>}
                            <Card flush><DataTable caption={t('acc.per.title')} columns={cols} rows={periods} rowKey={(p) => p.uuid} pageSize={24} loading={res.loading || bl} empty={{ title: t('acc.per.empty'), icon: 'clock' }} /></Card>
                        </>
                    )}
                </div>
            )}
            <FormDialog open={yearOpen} title={t('acc.per.newYear')} onClose={() => setYearOpen(false)}
                footer={<><Button variant="secondary" onClick={() => setYearOpen(false)}>{t('common.cancel')}</Button><Button loading={saving} onClick={createYear}>{t('common.save')}</Button></>}>
                <div className="grid gap-3 sm:grid-cols-3">
                    <Field label={t('acc.per.yearName')} id="fy-name" error={errors.name}><TextInput id="fy-name" placeholder="FY2027" value={y.name} onChange={(e) => setY({ ...y, name: e.target.value })} invalid={!!errors.name} /></Field>
                    <Field label={t('acc.per.starts')} id="fy-s" error={errors.starts_on}><DateInput id="fy-s" value={y.starts_on} onChange={(e) => setY({ ...y, starts_on: e.target.value })} invalid={!!errors.starts_on} /></Field>
                    <Field label={t('acc.per.ends')} id="fy-e" error={errors.ends_on}><DateInput id="fy-e" value={y.ends_on} onChange={(e) => setY({ ...y, ends_on: e.target.value })} invalid={!!errors.ends_on} /></Field>
                </div>
            </FormDialog>
            <ConfirmDialog open={pending?.action === 'close' || pending?.action === 'lock'} title={pending ? `${pending.p.name}` : ''} body={`${pending?.action === 'lock' ? t('acc.per.lockBody') : t('acc.per.closeBody')}${err ? ` — ${err}` : ''}`} confirmLabel={pending?.action === 'lock' ? t('acc.per.lock') : t('acc.per.close')} danger={pending?.action === 'lock'} busy={busy} onConfirm={() => run()} onCancel={() => setPending(null)} />
            <ReasonDialog open={pending?.action === 'reopen'} title={t('acc.per.reopen')} body={t('acc.per.reopenBody')} confirmLabel={t('acc.per.reopen')} minLength={10} busy={busy} error={err} onClose={() => setPending(null)} onConfirm={(r) => run(r)} />
        </>
    );
}
