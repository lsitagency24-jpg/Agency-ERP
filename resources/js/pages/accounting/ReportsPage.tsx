import { DataTable, type Column } from '@/components/DataTable';
import { Tabs } from '@/components/org';
import { ErrorState, Notice } from '@/components/States';
import { Card, DateInput, FilterBar, LinkButton, PageHeader } from '@/components/ui';
import { localName } from '@/lib/format';
import { todayDhaka } from '@/lib/money';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { BookSelect, InitNotice, Money, NoBooks, numCell, useBook } from './shared';

type Line = { code: string; name: string; name_bn: string | null; amount: string };
type PL = { data: { sections: Record<string, Line[]>; totals: Record<string, string>; has_postings: boolean; basis: string; initialization_status: string } };
type BS = { data: { sections: Record<string, Line[]>; totals: Record<string, string>; current_earnings: string; balanced: boolean; has_postings: boolean; note: string; initialization_status: string } };
type AB = { data: { rows: { code: string; name: string; name_bn: string | null; class: string; balance: string }[]; has_postings: boolean; initialization_status: string } };
type CB = { data: { accounts: { uuid: string; name: string; type: string; provider: string | null; masked_identifier: string | null; ledger_code: string; balance: string }[]; total: string; initialization_status: string } };

function Section({ title, rows }: { title: string; rows: Line[] }) {
    const { locale } = useApp();
    if (!rows.length) return null;
    return (
        <div className="mb-4"><h3 className="mb-1 text-sm font-semibold">{title}</h3>
            <ul className="divide-y divide-line text-sm">{rows.map((r) => <li key={r.code} className="flex justify-between gap-3 py-1.5"><span><code className="mr-2 text-muted">{r.code}</code>{localName(r, locale)}</span><Money value={r.amount} /></li>)}</ul></div>
    );
}
const Total = ({ label, value, strong = false }: { label: string; value: string; strong?: boolean }) => <div className={`flex justify-between border-t border-line py-2 text-sm ${strong ? 'font-semibold' : ''}`}><span>{label}</span><Money value={value} /></div>;

export default function ReportsPage() {
    const { t, locale } = useApp();
    const { book, books, setBook, loading: bl, error: be, reload: br } = useBook();
    const [tab, setTab] = useState('pl');
    const [from, setFrom] = useState(`${todayDhaka().slice(0, 4)}-01-01`);
    const [to, setTo] = useState(todayDhaka());
    const b = book?.uuid;
    const pl = useFetch<PL>(b && tab === 'pl' ? `/accounting/reports/profit-loss?book=${b}&from=${from}&to=${to}` : null, [b, tab, from, to]);
    const bs = useFetch<BS>(b && tab === 'bs' ? `/accounting/reports/balance-sheet?book=${b}&as_of=${to}` : null, [b, tab, to]);
    const ab = useFetch<AB>(b && tab === 'bal' ? `/accounting/reports/account-balances?book=${b}&as_of=${to}` : null, [b, tab, to]);
    const cb = useFetch<CB>(b && tab === 'cash' ? `/accounting/reports/cash-bank?book=${b}&as_of=${to}` : null, [b, tab, to]);
    const cur = { pl, bs, bal: ab, cash: cb }[tab] as { loading: boolean; error: unknown; reload: () => void };
    const abCols: Column<AB['data']['rows'][number]>[] = [
        { key: 'c', header: t('acc.chart.code'), render: (r) => <code>{r.code}</code> }, { key: 'n', header: t('acc.rep.name'), render: (r) => localName(r, locale) },
        { key: 'k', header: t('acc.chart.class'), render: (r) => t(`acc.class.${r.class}` as never) }, { key: 'b', header: t('acc.chart.balance'), className: numCell, render: (r) => <Money value={r.balance} /> },
    ];
    const cbCols: Column<CB['data']['accounts'][number]>[] = [
        { key: 'n', header: t('acc.fin.name'), render: (r) => r.name }, { key: 't', header: t('acc.fin.type'), render: (r) => t(`acc.type.${r.type}` as never) },
        { key: 'm', header: t('acc.fin.masked'), render: (r) => r.masked_identifier ?? '—' }, { key: 'b', header: t('acc.fin.balance'), className: numCell, render: (r) => <Money value={r.balance} /> },
    ];
    const initStatus = (pl.data ?? bs.data ?? ab.data ?? cb.data)?.data.initialization_status;
    const hasPostings = tab === 'pl' ? pl.data?.data.has_postings : tab === 'bs' ? bs.data?.data.has_postings : tab === 'bal' ? ab.data?.data.has_postings : true;

    return (
        <>
            <PageHeader title={t('acc.rep.title')} description={t('acc.rep.desc')} actions={<LinkButton to="/accounting/journals" variant="secondary">{t('nav.journal_entries')}</LinkButton>} />
            {be ? <ErrorState onRetry={br} /> : !bl && books.length === 0 ? <NoBooks /> : (
                <div className="space-y-4">
                    <Tabs label={t('acc.rep.title')} active={tab} onChange={setTab} tabs={[{ key: 'pl', label: t('acc.rep.pl') }, { key: 'bs', label: t('acc.rep.bs') }, { key: 'bal', label: t('acc.rep.bal') }, { key: 'cash', label: t('acc.rep.cash') }]} />
                    <FilterBar>
                        <BookSelect books={books} value={book?.uuid ?? ''} onChange={setBook} />
                        {tab === 'pl' && <DateInput aria-label={t('acc.rep.from')} value={from} onChange={(e) => setFrom(e.target.value)} />}
                        <DateInput aria-label={tab === 'pl' ? t('acc.rep.to') : t('acc.rep.asOf')} value={to} onChange={(e) => setTo(e.target.value)} />
                    </FilterBar>
                    {initStatus && hasPostings !== undefined && <InitNotice status={initStatus} hasPostings={hasPostings} />}
                    {cur.error ? <ErrorState onRetry={cur.reload} /> : (
                        <Card>
                            {cur.loading ? <div className="h-32 animate-pulse rounded bg-surface-2" aria-busy="true" /> : tab === 'pl' && pl.data ? (
                                <>
                                    {!pl.data.data.has_postings && <p className="text-sm text-muted">{t('acc.rep.noData')}</p>}
                                    {['revenue', 'direct_cost', 'operating_expense', 'other_income', 'other_expense'].map((k) => <Section key={k} title={t(`acc.rep.${k}` as never)} rows={pl.data!.data.sections[k] ?? []} />)}
                                    <Total label={t('acc.rep.gross')} value={pl.data.data.totals.gross_profit} />
                                    <Total label={t('acc.rep.net')} value={pl.data.data.totals.net_profit} strong />
                                    <p className="mt-2 text-xs text-muted">{t('acc.rep.accrual')}</p>
                                </>
                            ) : tab === 'bs' && bs.data ? (
                                <>
                                    {!bs.data.data.has_postings && <p className="text-sm text-muted">{t('acc.rep.noData')}</p>}
                                    <Section title={t('acc.rep.assets')} rows={bs.data.data.sections.asset ?? []} />
                                    <Total label={t('acc.rep.totalAssets')} value={bs.data.data.totals.asset} strong />
                                    <div className="mt-4" />
                                    <Section title={t('acc.rep.liabilities')} rows={bs.data.data.sections.liability ?? []} />
                                    <Section title={t('acc.rep.equity')} rows={bs.data.data.sections.equity ?? []} />
                                    <Total label={t('acc.rep.earnings')} value={bs.data.data.current_earnings} />
                                    <Total label={t('acc.rep.totalLE')} value={bs.data.data.totals.liability_and_equity} strong />
                                    {bs.data.data.has_postings && <div className="mt-3"><Notice tone={bs.data.data.balanced ? 'success' : 'danger'}>{bs.data.data.balanced ? t('acc.rep.bsBalanced') : t('acc.rep.bsUnbalanced')}</Notice></div>}
                                </>
                            ) : tab === 'bal' && ab.data ? (
                                <DataTable caption={t('acc.rep.bal')} columns={abCols} rows={ab.data.data.rows} rowKey={(r) => r.code} pageSize={50} empty={{ title: t('acc.rep.noData'), icon: 'log' }} />
                            ) : tab === 'cash' && cb.data ? (
                                <>
                                    <DataTable caption={t('acc.rep.cash')} columns={cbCols} rows={cb.data.data.accounts} rowKey={(r) => r.uuid} pageSize={50} empty={{ title: t('acc.fin.empty'), icon: 'briefcase' }} />
                                    <Total label={t('acc.rep.total')} value={cb.data.data.total} strong />
                                </>
                            ) : null}
                        </Card>
                    )}
                </div>
            )}
        </>
    );
}
