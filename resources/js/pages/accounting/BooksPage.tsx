import { DataTable, type Column } from '@/components/DataTable';
import { ErrorState, Notice } from '@/components/States';
import { Button, Card, PageHeader, SelectInput, StatusBadge } from '@/components/ui';
import { api } from '@/lib/api';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { bookLabel, errMsg, InitBadgeText, useBook, type Book } from './shared';
import { initTone } from './OverviewPage';

export default function BooksPage() {
    const { t, locale, can, toast } = useApp();
    const { books, meta, loading, error, reload } = useBook();
    const [busy, setBusy] = useState<string | null>(null);
    const manage = can('accounting.book.manage');

    const run = async (key: string, path: string, body: unknown = {}) => {
        setBusy(key);
        try {
            const r = await api<{ skipped?: { company: string; reason: string }[] }>('POST', path, body);
            toast('success', t('acc.books.created'));
            r.skipped?.forEach((s) => toast('info', `${s.company}: ${t('acc.books.skipped')}`));
            reload();
        } catch (e) {
            toast('error', errMsg(e, t('acc.err.generic')));
        } finally {
            setBusy(null);
        }
    };
    const setLegal = async (b: Book, v: string) => {
        try {
            await api('PATCH', `/accounting/books/${b.uuid}`, { legal_entity_status: v });
            toast('success', t('acc.books.updated'));
            reload();
        } catch (e) {
            toast('error', errMsg(e, t('acc.err.generic')));
        }
    };

    const cols: Column<Book>[] = [
        { key: 'name', header: t('acc.book'), render: (b) => <span className="font-medium">{bookLabel(b, locale)}</span> },
        { key: 'kind', header: t('acc.chart.class'), render: (b) => t(`acc.books.kind.${b.kind}` as never) },
        { key: 'code', header: t('acc.chart.code'), render: (b) => <code>{b.code}</code> },
        { key: 'init', header: t('acc.initStatus'), render: (b) => <StatusBadge tone={initTone(b.initialization_status)}><InitBadgeText status={b.initialization_status} /></StatusBadge> },
        { key: 'legal', header: t('acc.books.legal'), render: (b) => b.kind === 'group_treasury' ? '—' : manage ? (
            <SelectInput aria-label={t('acc.books.legal')} value={b.legal_entity_status} onChange={(e) => setLegal(b, e.target.value)} className="min-w-44">
                {['unconfirmed', 'separate_legal_entity', 'operating_unit'].map((v) => <option key={v} value={v}>{t(`acc.books.legal.${v}` as never)}</option>)}
            </SelectInput>
        ) : t(`acc.books.legal.${b.legal_entity_status}` as never) },
        { key: 'cur', header: 'ISO', render: (b) => b.base_currency },
    ];

    return (
        <>
            <PageHeader title={t('acc.books.title')} description={t('acc.books.desc')} actions={manage && (
                <div className="flex flex-wrap gap-2">
                    {meta && meta.uninitialized_companies.length > 0 && <Button loading={busy === 'all'} onClick={() => run('all', '/accounting/books/initialize')}>{t('acc.books.initAll')}</Button>}
                    {meta && !meta.group_book_exists && <Button variant="secondary" loading={busy === 'group'} onClick={() => run('group', '/accounting/books/initialize-group')}>{t('acc.books.initGroup')}</Button>}
                </div>
            )} />
            {error ? <ErrorState onRetry={reload} /> : (
                <div className="space-y-4">
                    <Notice tone="info">{t('acc.books.legalHint')}</Notice>
                    <Card flush><DataTable caption={t('acc.books.title')} columns={cols} rows={books} rowKey={(b) => b.uuid} loading={loading} empty={{ title: t('acc.noBooksShort'), body: t('acc.noBooks'), icon: 'layers' }} /></Card>
                    {meta && meta.uninitialized_companies.length > 0 && (
                        <Card title={t('acc.books.pending')}>
                            <ul className="divide-y divide-line">
                                {meta.uninitialized_companies.map((c) => (
                                    <li key={c.uuid} className="flex items-center justify-between gap-3 py-2 text-sm">
                                        <span>{locale === 'bn' && c.name_bn ? c.name_bn : c.name}</span>
                                        {manage && <Button variant="secondary" loading={busy === c.uuid} onClick={() => run(c.uuid, '/accounting/books/initialize', { company: c.uuid })}>{t('acc.books.initOne')}</Button>}
                                    </li>
                                ))}
                            </ul>
                        </Card>
                    )}
                </div>
            )}
        </>
    );
}
