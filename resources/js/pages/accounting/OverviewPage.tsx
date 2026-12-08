import { DataTable, type Column } from '@/components/DataTable';
import { Icon } from '@/components/Icons';
import { ErrorState, Notice } from '@/components/States';
import { Card, KpiCard, LinkButton, PageHeader, StatusBadge } from '@/components/ui';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { Link } from 'react-router-dom';
import { bookLabel, InitBadgeText, Money, numCell, type Book } from './shared';

type OverviewBook = Book & { open_periods: number; accounts: number; posted_journals?: number; draft_journals?: number; cash_bank?: { total: string; accounts: { type: string; name: string; balance: string }[] } };
type Overview = { data: { books: OverviewBook[]; configured: number; initialized: number; consolidated_reporting: { available: boolean; reason: string } } };

export const initTone = (s: string) => (s === 'initialized' ? 'success' : s === 'not_configured' ? 'neutral' : 'warning');

export default function AccountingOverviewPage() {
    const { t, locale, can } = useApp();
    const res = useFetch<Overview>('/accounting/overview');
    const rows = res.data?.data.books ?? [];
    const sum = (f: (b: OverviewBook) => number | undefined) => rows.reduce((n, b) => n + (f(b) ?? 0), 0);
    const cols: Column<OverviewBook>[] = [
        { key: 'book', header: t('acc.book'), render: (b) => <span className="font-medium">{bookLabel(b, locale)}</span> },
        { key: 'init', header: t('acc.initStatus'), render: (b) => <StatusBadge tone={initTone(b.initialization_status)}><InitBadgeText status={b.initialization_status} /></StatusBadge> },
        { key: 'posted', header: t('acc.postedJournals'), className: numCell, render: (b) => b.posted_journals ?? '—' },
        { key: 'draft', header: t('acc.draftJournals'), className: numCell, render: (b) => b.draft_journals ?? '—' },
        { key: 'periods', header: t('acc.openPeriods'), className: numCell, render: (b) => b.open_periods },
        { key: 'cash', header: t('acc.cashBankTotal'), className: numCell, render: (b) => (b.cash_bank ? <Money value={b.cash_bank.total} /> : '—') },
    ];
    const links = [
        { to: '/accounting/accounts', label: t('nav.chart_of_accounts'), perm: 'accounting.chart.view' },
        { to: '/accounting/journals', label: t('nav.journal_entries'), perm: 'accounting.journal.view' },
        { to: '/accounting/ledger', label: t('nav.general_ledger'), perm: 'accounting.ledger.view' },
        { to: '/accounting/trial-balance', label: t('nav.trial_balance'), perm: 'accounting.trial_balance.view' },
        { to: '/accounting/books', label: t('acc.books.title'), perm: 'accounting.chart.view' },
    ].filter((l) => can(l.perm));

    return (
        <>
            <PageHeader title={t('acc.overview.title')} description={t('acc.overview.desc')} actions={can('accounting.journal.draft') && <LinkButton to="/accounting/journals/new"><Icon name="plus" size={16} />{t('acc.journal.new')}</LinkButton>} />
            {res.error ? <ErrorState onRetry={res.reload} /> : (
                <>
                    <div className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <KpiCard label={t('acc.kpi.books')} value={res.data?.data.configured} icon="layers" />
                        <KpiCard label={t('acc.kpi.initialized')} value={res.data?.data.initialized} icon="check" />
                        <KpiCard label={t('acc.postedJournals')} value={res.loading ? undefined : sum((b) => b.posted_journals)} icon="log" />
                        <KpiCard label={t('acc.draftJournals')} value={res.loading ? undefined : sum((b) => b.draft_journals)} icon="log" />
                    </div>
                    {res.data && rows.length === 0 && <Notice tone="info">{t('acc.noBooks')} <Link className="underline" to="/accounting/books">{t('acc.books.title')}</Link></Notice>}
                    <Card title={t('acc.overview.booksTitle')} flush>
                        <DataTable caption={t('acc.overview.booksTitle')} columns={cols} rows={rows} rowKey={(b) => b.uuid} loading={res.loading} empty={{ title: t('acc.noBooksShort'), icon: 'layers' }} />
                    </Card>
                    <div className="mt-4 grid gap-4 lg:grid-cols-2">
                        <Card title={t('acc.overview.cashTitle')}>
                            {rows.filter((b) => b.cash_bank).length === 0 ? <p className="text-sm text-muted">{t('acc.overview.cashNone')}</p> : (
                                <div className="space-y-3 text-sm">
                                    {rows.filter((b) => b.cash_bank).map((b) => (
                                        <div key={b.uuid}>
                                            <div className="mb-1 font-medium">{bookLabel(b, locale)}</div>
                                            <ul className="space-y-1">
                                                {(b.cash_bank?.accounts ?? []).map((a, i) => <li key={i} className="flex justify-between gap-3"><span className="text-muted">{t(`acc.type.${a.type}` as never)}</span><Money value={a.balance} /></li>)}
                                                {(b.cash_bank?.accounts ?? []).length === 0 && <li className="text-muted">{t('acc.fin.empty')}</li>}
                                            </ul>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </Card>
                        <Card title={t('acc.overview.quick')}>
                            <div className="flex flex-wrap gap-2">{links.map((l) => <LinkButton key={l.to} to={l.to} variant="secondary">{l.label}</LinkButton>)}</div>
                            <div className="mt-3"><Notice tone="warning">{res.data?.data.consolidated_reporting.available ? '' : t('acc.consolidatedUnavailable')}</Notice></div>
                        </Card>
                    </div>
                </>
            )}
        </>
    );
}
