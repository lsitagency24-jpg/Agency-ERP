import { DataTable, type Column } from '@/components/DataTable';
import { Icon } from '@/components/Icons';
import { Pager, useDebounced } from '@/components/org';
import { ErrorState } from '@/components/States';
import { Card, DateInput, FilterBar, LinkButton, PageHeader, SearchInput, SelectInput, StatusBadge } from '@/components/ui';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Link } from 'react-router-dom';
import { BookSelect, Money, NoBooks, numCell, useBook } from './shared';

type Row = { uuid: string; number: string | null; status: string; entry_date: string; reference: string | null; description: string | null; source_module: string; total: string; created_by: string | null; posted_by: string | null };
export const statusTone = (s: string) => (s === 'posted' ? 'success' : s === 'draft' ? 'warning' : s === 'reversed' ? 'info' : 'neutral');

export default function JournalsPage() {
    const { t, can } = useApp();
    const { book, books, setBook, loading: bl, error: be, reload: br } = useBook();
    const [status, setStatus] = useState('all');
    const [from, setFrom] = useState('');
    const [to, setTo] = useState('');
    const [q, setQ] = useState('');
    const [page, setPage] = useState(1);
    const dq = useDebounced(q);
    const path = book ? `/accounting/journals?book=${book.uuid}&status=${status}&page=${page}${from ? `&from=${from}` : ''}${to ? `&to=${to}` : ''}${dq ? `&q=${encodeURIComponent(dq)}` : ''}` : null;
    const res = useFetch<{ data: Row[]; meta: { total: number; page: number; per_page: number; last_page: number } }>(path, [path]);
    const rows = res.data?.data ?? [];
    const cols: Column<Row>[] = [
        { key: 'n', header: t('acc.journal.number'), render: (r) => <Link className="font-medium text-primary underline-offset-2 hover:underline" to={`/accounting/journals/${r.uuid}`}>{r.number ?? t('acc.journal.draftNo')}</Link> },
        { key: 'd', header: t('acc.journal.date'), render: (r) => r.entry_date },
        { key: 'r', header: t('acc.journal.reference'), render: (r) => r.reference ?? '—' },
        { key: 'x', header: t('acc.journal.description'), render: (r) => <span className="line-clamp-1 max-w-xs">{r.description ?? '—'}</span> },
        { key: 's', header: t('acc.journal.source'), render: (r) => t(`acc.source.${r.source_module}` as never) === `acc.source.${r.source_module}` ? r.source_module : t(`acc.source.${r.source_module}` as never) },
        { key: 'st', header: t('acc.journal.status'), render: (r) => <StatusBadge tone={statusTone(r.status)}>{t(`acc.status.${r.status}` as never)}</StatusBadge> },
        { key: 't', header: t('acc.journal.total'), className: numCell, render: (r) => <Money value={r.total} /> },
        { key: 'c', header: t('acc.journal.createdBy'), render: (r) => r.created_by ?? '—' },
    ];
    return (
        <>
            <PageHeader title={t('acc.journal.title')} description={t('acc.journal.desc')} actions={can('accounting.journal.draft') && book && <LinkButton to="/accounting/journals/new"><Icon name="plus" size={16} />{t('acc.journal.new')}</LinkButton>} />
            {be ? <ErrorState onRetry={br} /> : !bl && books.length === 0 ? <NoBooks /> : (
                <div className="space-y-4">
                    <FilterBar>
                        <BookSelect books={books} value={book?.uuid ?? ''} onChange={(u) => { setBook(u); setPage(1); }} />
                        <SearchInput aria-label={t('acc.journal.search')} placeholder={t('acc.journal.search')} value={q} onChange={(e) => { setQ(e.target.value); setPage(1); }} />
                        <SelectInput aria-label={t('acc.journal.status')} value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} className="max-w-40">
                            <option value="all">{t('acc.journal.allStatus')}</option>
                            {['draft', 'posted', 'reversed', 'cancelled'].map((s) => <option key={s} value={s}>{t(`acc.status.${s}` as never)}</option>)}
                        </SelectInput>
                        <DateInput aria-label={t('acc.journal.from')} value={from} onChange={(e) => { setFrom(e.target.value); setPage(1); }} />
                        <DateInput aria-label={t('acc.journal.to')} value={to} onChange={(e) => { setTo(e.target.value); setPage(1); }} />
                    </FilterBar>
                    {res.error ? <ErrorState onRetry={res.reload} /> : (
                        <Card flush>
                            <DataTable caption={t('acc.journal.title')} columns={cols} rows={rows} rowKey={(r) => r.uuid} pageSize={1000} loading={res.loading || bl} empty={{ title: t('acc.journal.empty'), icon: 'log' }} />
                            {res.data && res.data.meta.last_page > 1 && <Pager meta={{ current_page: res.data.meta.page, last_page: res.data.meta.last_page, per_page: res.data.meta.per_page, total: res.data.meta.total }} onPage={setPage} />}
                        </Card>
                    )}
                </div>
            )}
        </>
    );
}
