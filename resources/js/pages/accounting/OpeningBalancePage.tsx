import { ConfirmDialog } from '@/components/ConfirmDialog';
import { Icon } from '@/components/Icons';
import { ErrorState, Notice, Skeleton } from '@/components/States';
import { Button, Card, DateInput, Field, FilterBar, PageHeader, SelectInput, StatusBadge, TextArea, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { localName } from '@/lib/format';
import { minorToString, toMinor, todayDhaka } from '@/lib/money';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { BookSelect, errMsg, Money, NoBooks, useBook } from './shared';

type Batch = { uuid: string; as_of_date: string; status: 'draft' | 'awaiting_verification' | 'posted'; notes: string | null; journal: string | null; balanced: boolean; difference: string; rows: { account: string; code: string; name: string; debit: string; credit: string; memo: string | null }[] };
type Acc = { uuid: string; code: string; name: string; name_bn: string | null; allow_posting: boolean; is_active: boolean };
type Item = { account: string; debit: string; credit: string; memo: string };
const blankItem = (): Item => ({ account: '', debit: '', credit: '', memo: '' });

export default function OpeningBalancePage() {
    const { t, locale, can, toast } = useApp();
    const { book, books, setBook, loading: bl, error: be, reload: br } = useBook();
    const res = useFetch<{ data: Batch | null }>(book ? `/accounting/opening-balances?book=${book.uuid}` : null, [book?.uuid]);
    const accounts = useFetch<{ data: Acc[] }>(book ? `/accounting/accounts?book=${book.uuid}` : null, [book?.uuid]);
    const batch = res.data?.data ?? null;
    const [asOf, setAsOf] = useState(todayDhaka());
    const [notes, setNotes] = useState('');
    const [items, setItems] = useState<Item[]>([blankItem()]);
    const [busy, setBusy] = useState<string | null>(null);
    const [postOpen, setPostOpen] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const editable = !batch || batch.status === 'draft';

    useEffect(() => {
        if (!res.data) return;
        const b = res.data.data;
        setAsOf(b?.as_of_date ?? todayDhaka());
        setNotes(b?.notes ?? '');
        setItems(b && b.rows.length ? b.rows.map((r) => ({ account: r.account, debit: r.debit === '0.00' ? '' : r.debit, credit: r.credit === '0.00' ? '' : r.credit, memo: r.memo ?? '' })) : [blankItem()]);
    }, [res.data]);

    const parsed = items.map((i) => ({ d: toMinor(i.debit), c: toMinor(i.credit) }));
    const invalid = parsed.some((p) => p.d === null || p.c === null);
    const sd = parsed.reduce((n, p) => n + (p.d ?? 0n), 0n);
    const sc = parsed.reduce((n, p) => n + (p.c ?? 0n), 0n);
    const set = (i: number, patch: Partial<Item>) => setItems((xs) => xs.map((x, k) => (k === i ? { ...x, ...patch } : x)));
    const postable = (accounts.data?.data ?? []).filter((a) => a.allow_posting && a.is_active);

    const call = async (key: string, fn: () => Promise<unknown>, ok: string) => {
        setBusy(key);
        setError(undefined);
        try {
            await fn();
            toast('success', t(ok as never));
            res.reload();
            br();
        } catch (e) {
            const m = e instanceof ApiError && e.status === 422 && Object.keys(e.fieldErrors).length ? Object.values(e.fieldErrors)[0][0] : errMsg(e, t('acc.err.generic'));
            setError(m);
            toast('error', m);
        } finally {
            setBusy(null);
            setPostOpen(false);
        }
    };
    const save = () => call('save', () => api('PUT', '/accounting/opening-balances', { book: book!.uuid, as_of_date: asOf, notes: notes.trim() || null,
        items: items.filter((i) => i.account).map((i) => ({ account: i.account, debit: i.debit.trim() || null, credit: i.credit.trim() || null, memo: i.memo.trim() || null })) }), 'acc.open.saved');

    return (
        <>
            <PageHeader title={t('acc.open.title')} description={t('acc.open.desc')} actions={batch && <StatusBadge tone={batch.status === 'posted' ? 'success' : 'warning'}>{t(`acc.open.status.${batch.status}` as never)}</StatusBadge>} />
            {be ? <ErrorState onRetry={br} /> : !bl && books.length === 0 ? <NoBooks /> : (
                <div className="space-y-4">
                    <FilterBar><BookSelect books={books} value={book?.uuid ?? ''} onChange={setBook} /></FilterBar>
                    {res.error ? <ErrorState onRetry={res.reload} /> : res.loading || accounts.loading ? <Skeleton className="h-64" /> : (
                        <>
                            {!editable && <Notice tone="info">{t('acc.open.readonly')}</Notice>}
                            {!batch && <Notice tone="info">{t('acc.open.empty')}</Notice>}
                            {error && <Notice tone="danger">{error}</Notice>}
                            <Card>
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <Field label={t('acc.open.asOf')} id="ob-date"><DateInput id="ob-date" value={asOf} disabled={!editable} onChange={(e) => setAsOf(e.target.value)} /></Field>
                                    <Field label={t('acc.open.notes')} id="ob-notes"><TextArea id="ob-notes" rows={1} disabled={!editable} value={notes} onChange={(e) => setNotes(e.target.value)} /></Field>
                                </div>
                            </Card>
                            <Card title={t('acc.form.lines')}>
                                <div className="space-y-3">
                                    {items.map((it, i) => (
                                        <div key={i} className="grid gap-2 md:grid-cols-[2fr_1fr_1fr_2fr_auto]">
                                            <SelectInput aria-label={`${t('acc.form.account')} ${i + 1}`} disabled={!editable} value={it.account} onChange={(e) => set(i, { account: e.target.value })}>
                                                <option value="">{t('acc.form.chooseAccount')}</option>
                                                {postable.map((a) => <option key={a.uuid} value={a.uuid}>{a.code} {localName(a, locale)}</option>)}
                                            </SelectInput>
                                            <TextInput aria-label={`${t('acc.form.debit')} ${i + 1}`} inputMode="decimal" className="text-right tabular-nums" placeholder="0.00" disabled={!editable} invalid={parsed[i].d === null} value={it.debit} onChange={(e) => set(i, { debit: e.target.value })} />
                                            <TextInput aria-label={`${t('acc.form.credit')} ${i + 1}`} inputMode="decimal" className="text-right tabular-nums" placeholder="0.00" disabled={!editable} invalid={parsed[i].c === null} value={it.credit} onChange={(e) => set(i, { credit: e.target.value })} />
                                            <TextInput aria-label={`${t('acc.open.memo')} ${i + 1}`} disabled={!editable} value={it.memo} onChange={(e) => set(i, { memo: e.target.value })} />
                                            {editable && <Button variant="ghost" aria-label={t('acc.form.removeLine')} disabled={items.length <= 1} onClick={() => setItems((xs) => xs.filter((_, k) => k !== i))}><Icon name="trash" size={16} /></Button>}
                                        </div>
                                    ))}
                                    {editable && <Button variant="secondary" onClick={() => setItems((xs) => [...xs, blankItem()])}><Icon name="plus" size={16} />{t('acc.form.addLine')}</Button>}
                                    <dl className="grid gap-2 border-t border-line pt-3 text-sm sm:grid-cols-3">
                                        <div><dt className="text-muted">{t('acc.form.totalDebit')}</dt><dd className="font-medium"><Money value={minorToString(sd)} /></dd></div>
                                        <div><dt className="text-muted">{t('acc.form.totalCredit')}</dt><dd className="font-medium"><Money value={minorToString(sc)} /></dd></div>
                                        <div><dt className="text-muted">{t('acc.form.difference')}</dt><dd className="font-medium"><Money value={minorToString(sd > sc ? sd - sc : sc - sd)} /></dd></div>
                                    </dl>
                                    <p className="text-xs text-muted">{t('acc.open.clearingNote')}</p>
                                    {batch?.journal && <p className="text-sm">{t('acc.open.journal')}: <Link className="text-primary underline" to={`/accounting/journals/${batch.journal}`}>{batch.journal.slice(-8)}</Link></p>}
                                </div>
                            </Card>
                            <div className="flex flex-wrap gap-2">
                                {editable && can('accounting.opening.manage') && <Button loading={busy === 'save'} disabled={invalid} onClick={save}>{t('acc.open.save')}</Button>}
                                {batch?.status === 'draft' && can('accounting.opening.manage') && <Button variant="secondary" loading={busy === 'submit'} disabled={!batch.balanced} onClick={() => call('submit', () => api('POST', `/accounting/opening-balances/${batch.uuid}/submit`), 'acc.open.submitted')}>{t('acc.open.submit')}</Button>}
                                {batch?.status === 'awaiting_verification' && can('accounting.opening.authorize') && <Button loading={busy === 'post'} onClick={() => setPostOpen(true)}>{t('acc.open.post')}</Button>}
                            </div>
                        </>
                    )}
                </div>
            )}
            <ConfirmDialog open={postOpen} title={t('acc.open.post')} body={t('acc.open.postBody')} confirmLabel={t('acc.open.post')} busy={busy === 'post'} onConfirm={() => batch && call('post', () => api('POST', `/accounting/opening-balances/${batch.uuid}/post`), 'acc.open.posted')} onCancel={() => setPostOpen(false)} />
        </>
    );
}
