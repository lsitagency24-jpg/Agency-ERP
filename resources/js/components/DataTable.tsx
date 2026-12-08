import { useEffect, useState, type ReactNode } from 'react';
import { EmptyState, TableSkeleton } from './States';
import { Pagination } from './ui';

export type Column<T> = { key: string; header: string; render: (row: T) => ReactNode; className?: string };

/**
 * The one table every list uses: sticky-looking header, row hover, horizontal scroll on small screens,
 * optional loading/empty states, and client-side pagination (server-paged lists pass a huge pageSize
 * and render their own Pager).
 */
export function DataTable<T>({ caption, columns, rows, rowKey, pageSize = 10, loading = false, empty }: {
    caption: string;
    columns: Column<T>[];
    rows: T[];
    rowKey: (row: T) => string;
    pageSize?: number;
    loading?: boolean;
    empty?: { title: string; body?: string; icon?: string };
}) {
    const [page, setPage] = useState(1);
    const pages = Math.max(1, Math.ceil(rows.length / pageSize));

    useEffect(() => {
        if (page > pages) setPage(pages);
    }, [page, pages]);

    if (loading) return <TableSkeleton cols={columns.length} />;
    if (rows.length === 0 && empty) return <EmptyState {...empty} />;

    const from = (page - 1) * pageSize;
    const slice = rows.slice(from, from + pageSize);

    return (
        <div>
            <div className="overflow-x-auto" tabIndex={0} role="region" aria-label={caption}>
                <table className="w-full min-w-[34rem] border-collapse text-sm">
                    <caption className="sr-only">{caption}</caption>
                    <thead>
                        <tr className="border-b border-border bg-surface-2 text-left text-xs font-semibold uppercase tracking-wide text-muted-2">
                            {columns.map((c) => (
                                <th key={c.key} scope="col" className={`whitespace-nowrap px-4 py-3 ${c.className ?? ''}`}>
                                    {c.header}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {slice.map((row) => (
                            <tr key={rowKey(row)} className="border-b border-border transition-colors last:border-0 hover:bg-hover">
                                {columns.map((c) => (
                                    <td key={c.key} className={`px-4 py-3 align-middle ${c.className ?? ''}`}>
                                        {c.render(row)}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {rows.length > pageSize && (
                <Pagination page={page} pages={pages} from={from + 1} to={Math.min(from + pageSize, rows.length)} total={rows.length} onPage={setPage} />
            )}
        </div>
    );
}
