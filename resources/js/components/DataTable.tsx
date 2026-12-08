import { formatNumber } from '@/lib/format';
import { useApp } from '@/state/AppContext';
import { useEffect, useState, type ReactNode } from 'react';
import { Button } from './ui';

export type Column<T> = { key: string; header: string; render: (row: T) => ReactNode; className?: string };

/** Compact accessible table with client-side pagination. */
export function DataTable<T>({ caption, columns, rows, rowKey, pageSize = 10 }: {
    caption: string;
    columns: Column<T>[];
    rows: T[];
    rowKey: (row: T) => string;
    pageSize?: number;
}) {
    const { t, locale } = useApp();
    const [page, setPage] = useState(1);
    const pages = Math.max(1, Math.ceil(rows.length / pageSize));

    useEffect(() => {
        if (page > pages) setPage(pages);
    }, [page, pages]);

    const from = (page - 1) * pageSize;
    const slice = rows.slice(from, from + pageSize);

    return (
        <div>
            <div className="overflow-x-auto">
                <table className="w-full min-w-[34rem] border-collapse text-sm">
                    <caption className="sr-only">{caption}</caption>
                    <thead>
                        <tr className="border-b border-border text-left text-xs uppercase tracking-wide text-muted">
                            {columns.map((c) => (
                                <th key={c.key} scope="col" className={`px-4 py-2.5 font-medium ${c.className ?? ''}`}>
                                    {c.header}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {slice.map((row) => (
                            <tr key={rowKey(row)} className="border-b border-border last:border-0 hover:bg-surface-2">
                                {columns.map((c) => (
                                    <td key={c.key} className={`px-4 py-2.5 ${c.className ?? ''}`}>
                                        {c.render(row)}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {rows.length > pageSize && (
                <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border px-4 py-2.5 text-xs text-muted">
                    <span className="tnum">
                        {t('common.showing', {
                            from: formatNumber(from + 1, locale),
                            to: formatNumber(Math.min(from + pageSize, rows.length), locale),
                            total: formatNumber(rows.length, locale),
                        })}
                    </span>
                    <div className="flex items-center gap-2">
                        <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>
                            {t('common.previous')}
                        </Button>
                        <span className="tnum">{t('common.pageOf', { page: formatNumber(page, locale), total: formatNumber(pages, locale) })}</span>
                        <Button variant="secondary" disabled={page >= pages} onClick={() => setPage(page + 1)}>
                            {t('common.next')}
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}
