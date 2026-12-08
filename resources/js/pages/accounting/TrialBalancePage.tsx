import { DataTable, type Column } from '@/components/DataTable';
import { ErrorState, Notice } from '@/components/States';
import { Card, DateInput, FilterBar, PageHeader } from '@/components/ui';
import { localName } from '@/lib/format';
import { todayDhaka } from '@/lib/money';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { BookSelect, InitNotice, Money, NoBooks, numCell, useBook } from './shared';

type R = { account: string; code: string; name: string; name_bn: string | null; open_dr: string; open_cr: string; per_dr: string; per_cr: string; close_dr: string; close_cr: string };
type TB = { data: { rows: R[]; totals: Omit<R, 'account' | 'code' | 'name' | 'name_bn'>; balanced: boolean; balance_applies: boolean; has_postings: boolean; note: string; initialization_status: string } };

export default function TrialBalancePage() {
    const { t, locale } = useApp();
    const { book, books, setBook, loading: bl, error: be, reload: br } = useBook();
    const [from, setFrom] = useState('');
    const [to, setTo] = useState(todayDhaka());
    const res = useFetch<TB>(book && to ? `/accounting/trial-balance?book=${book.uuid}&to=${to}${from ? `&from=${from}` : ''}` : null, [book?.uuid, from, to]);
    const d = res.data?.data;
    const m = (k: keyof R) => ({ className: numCell, render: (r: R) => <Money value={r[k] as string} dashZero /> });
    const cols: Column<R>[] = [
        { key: 'c', header: t('acc.chart.code'), render: (r) => <code>{r.code}</code> },
        { key: 'n', header: t('acc.chart.name'), render: (r) => localName(r, locale) },
        { key: 'od', header: `${t('acc.tb.opening')} ${t('acc.form.debit')}`, ...m('open_dr') }, { key: 'oc', header: `${t('acc.tb.opening')} ${t('acc.form.credit')}`, ...m('open_cr') },
        { key: 'pd', header: `${t('acc.tb.period')} ${t('acc.form.debit')}`, ...m('per_dr') }, { key: 'pc', header: `${t('acc.tb.period')} ${t('acc.form.credit')}`, ...m('per_cr') },
        { key: 'cd', header: `${t('acc.tb.closing')} ${t('acc.form.debit')}`, ...m('close_dr') }, { key: 'cc', header: `${t('acc.tb.closing')} ${t('acc.form.credit')}`, ...m('close_cr') },
    ];
    return (
        <>
            <PageHeader title={t('acc.tb.title')} description={t('acc.tb.desc')} />
            {be ? <ErrorState onRetry={br} /> : !bl && books.length === 0 ? <NoBooks /> : (
                <div className="space-y-4">
                    <FilterBar>
                        <BookSelect books={books} value={book?.uuid ?? ''} onChange={setBook} />
                        <DateInput aria-label={t('acc.journal.from')} value={from} onChange={(e) => setFrom(e.target.value)} />
                        <DateInput aria-label={t('acc.tb.asOf')} value={to} onChange={(e) => setTo(e.target.value)} />
                    </FilterBar>
                    {d && <InitNotice status={d.initialization_status} hasPostings={d.has_postings} />}
                    {res.error ? <ErrorState onRetry={res.reload} /> : (
                        <>
                            <Card flush><DataTable caption={t('acc.tb.title')} columns={cols} rows={d?.rows ?? []} rowKey={(r) => r.account} pageSize={500} loading={res.loading || bl} empty={{ title: t('acc.tb.empty'), icon: 'log' }} /></Card>
                            {d && d.has_postings && (
                                <>
                                    <Card><div className="grid grid-cols-2 gap-2 text-sm font-medium sm:grid-cols-6">
                                        {(['open_dr', 'open_cr', 'per_dr', 'per_cr', 'close_dr', 'close_cr'] as const).map((k) => <div key={k}><div className="text-xs text-muted">{t('acc.tb.total')}</div><Money value={d.totals[k]} /></div>)}
                                    </div></Card>
                                    {d.balance_applies && <Notice tone={d.balanced ? 'success' : 'danger'}>{d.balanced ? t('acc.tb.balanced') : t('acc.tb.unbalanced')}</Notice>}
                                    <p className="text-xs text-muted">{t('acc.tb.note')}</p>
                                </>
                            )}
                        </>
                    )}
                </div>
            )}
        </>
    );
}
