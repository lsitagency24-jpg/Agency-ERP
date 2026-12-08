import { DataTable, type Column } from '@/components/DataTable';
import { Pager } from '@/components/org';
import { EmptyState, ErrorState, Notice } from '@/components/States';
import { Card, DateInput, FilterBar, PageHeader, SelectInput, TextInput } from '@/components/ui';
import { localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Link } from 'react-router-dom';
import { BookSelect, InitNotice, Money, NoBooks, numCell, useBook } from './shared';

type Acc = { uuid: string; code: string; name: string; name_bn: string | null };
type Row = { journal: string; number: string; date: string; reference: string | null; description: string | null; debit: string; credit: string; running_balance: string; source: string };
type Ledger = { data: { account: { code: string; name: string; normal_balance: string }; opening_balance: string; closing_balance: string; period_debit: string; period_credit: string; rows: Row[]; total: number; page: number; per_page: number } };

export default function LedgerPage() {
    const { t, locale } = useApp();
    const { book, books, setBook, loading: bl, error: be, reload: br } = useBook();
    const accounts = useFetch<{ data: Acc[] }>(book ? `/accounting/accounts?book=${book.uuid}&status=all` : null, [book?.uuid]);
    const [account, setAccount] = useState('');
    const [from, setFrom] = useState('');
    const [to, setTo] = useState('');
    const [ref, setRef] = useState('');
    const [page, setPage] = useState(1);
    const path = book && account ? `/accounting/ledger?book=${book.uuid}&account=${account}&page=${page}&per_page=50${from ? `&from=${from}` : ''}${to ? `&to=${to}` : ''}${ref ? `&reference=${encodeURIComponent(ref)}` : ''}` : null;
    const res = useFetch<Ledger>(path, [path]);
    const d = res.data?.data;
    const cols: Column<Row>[] = [
        { key: 'd', header: t('acc.journal.date'), render: (r) => r.date },
        { key: 'n', header: t('acc.journal.number'), render: (r) => <Link className="text-primary hover:underline" to={`/accounting/journals/${r.journal}`}>{r.number}</Link> },
        { key: 'r', header: t('acc.ledger.reference'), render: (r) => r.reference ?? '—' },
        { key: 'x', header: t('acc.journal.description'), render: (r) => r.description ?? '—' },
        { key: 'dr', header: t('acc.form.debit'), className: numCell, render: (r) => <Money value={r.debit} dashZero /> },
        { key: 'cr', header: t('acc.form.credit'), className: numCell, render: (r) => <Money value={r.credit} dashZero /> },
        { key: 'b', header: t('acc.ledger.running'), className: numCell, render: (r) => <Money value={r.running_balance} /> },
    ];
    return (
        <>
            <PageHeader title={t('acc.ledger.title')} description={t('acc.ledger.desc')} />
            {be ? <ErrorState onRetry={br} /> : !bl && books.length === 0 ? <NoBooks /> : (
                <div className="space-y-4">
                    <FilterBar>
                        <BookSelect books={books} value={book?.uuid ?? ''} onChange={(u) => { setBook(u); setAccount(''); setPage(1); }} />
                        <SelectInput aria-label={t('acc.ledger.account')} value={account} onChange={(e) => { setAccount(e.target.value); setPage(1); }} className="max-w-sm">
                            <option value="">{t('acc.form.chooseAccount')}</option>
                            {(accounts.data?.data ?? []).map((a) => <option key={a.uuid} value={a.uuid}>{a.code} {localName(a, locale)}</option>)}
                        </SelectInput>
                        <DateInput aria-label={t('acc.journal.from')} value={from} onChange={(e) => { setFrom(e.target.value); setPage(1); }} />
                        <DateInput aria-label={t('acc.journal.to')} value={to} onChange={(e) => { setTo(e.target.value); setPage(1); }} />
                        <TextInput aria-label={t('acc.ledger.reference')} placeholder={t('acc.ledger.reference')} className="max-w-40" value={ref} onChange={(e) => { setRef(e.target.value); setPage(1); }} />
                    </FilterBar>
                    {book && <InitNotice status={book.initialization_status} hasPostings={d ? d.total > 0 || d.opening_balance !== '0.00' : true} />}
                    {!account ? <EmptyState title={t('acc.ledger.choose')} icon="log" /> : res.error ? <ErrorState onRetry={res.reload} /> : (
                        <>
                            {d && (
                                <div className="grid gap-3 sm:grid-cols-4">
                                    {[['acc.ledger.opening', d.opening_balance], ['acc.ledger.periodDebit', d.period_debit], ['acc.ledger.periodCredit', d.period_credit], ['acc.ledger.closing', d.closing_balance]].map(([k, v]) => (
                                        <Card key={k}><div className="text-xs text-muted">{t(k as never)}</div><div className="text-lg font-semibold"><Money value={v} /></div></Card>
                                    ))}
                                </div>
                            )}
                            <Card flush>
                                <DataTable caption={t('acc.ledger.title')} columns={cols} rows={d?.rows ?? []} rowKey={(r) => `${r.journal}-${r.debit}-${r.credit}-${r.running_balance}-${r.date}`} pageSize={1000} loading={res.loading} empty={{ title: t('acc.ledger.empty'), icon: 'log' }} />
                                {d && d.total > d.per_page && <Pager meta={{ current_page: d.page, last_page: Math.ceil(d.total / d.per_page), per_page: d.per_page, total: d.total }} onPage={setPage} />}
                            </Card>
                            <Notice tone="info">{t('acc.ledger.basis')}</Notice>
                        </>
                    )}
                </div>
            )}
        </>
    );
}
