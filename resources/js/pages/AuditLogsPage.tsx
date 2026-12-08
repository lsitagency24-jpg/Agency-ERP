import { DataTable } from '@/components/DataTable';
import { EmptyState, ErrorState, TableSkeleton } from '@/components/States';
import { Button, Card, PageHeader, TextInput } from '@/components/ui';
import { formatDateTime } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useState } from 'react';

type Row = { id: number; occurred_at: string; action: string; actor: string | null; ip_address: string | null };
type Resp = { data: Row[]; meta: { current_page: number; last_page: number; total: number } };

export default function AuditLogsPage() {
    const { t, locale } = useApp();
    const [action, setAction] = useState('');
    const [debounced, setDebounced] = useState('');
    const [page, setPage] = useState(1);
    useEffect(() => {
        const id = window.setTimeout(() => { setDebounced(action.trim()); setPage(1); }, 300);
        return () => window.clearTimeout(id);
    }, [action]);
    const qs = new URLSearchParams({ page: String(page), ...(debounced ? { action: debounced } : {}) });
    const { data, error, loading, reload } = useFetch<Resp>(`/audit-logs?${qs}`);

    return (
        <>
            <PageHeader title={t('audit.title')} description={t('audit.desc')} />
            <Card>
                <div className="mb-3 max-w-sm">
                    <TextInput aria-label={t('audit.filter')} placeholder={t('audit.filter')} value={action} onChange={(e) => setAction(e.target.value)} />
                </div>
                {loading && !data ? <TableSkeleton cols={4} rows={8} /> : error ? <ErrorState onRetry={reload} /> : !data || data.data.length === 0 ? (
                    <EmptyState title={t('dash.recentEmpty')} icon="log" />
                ) : (
                    <>
                        <DataTable
                            caption={t('audit.title')}
                            rows={data.data}
                            rowKey={(r) => String(r.id)}
                            pageSize={25}
                            columns={[
                                { key: 'time', header: t('audit.col.time'), className: 'whitespace-nowrap', render: (r) => formatDateTime(r.occurred_at, locale) },
                                { key: 'action', header: t('audit.col.action'), render: (r) => <code>{r.action}</code> },
                                { key: 'actor', header: t('audit.col.actor'), render: (r) => r.actor ?? t('audit.system') },
                                { key: 'ip', header: t('audit.col.ip'), render: (r) => r.ip_address ?? '—' },
                            ]}
                        />
                        <div className="mt-3 flex items-center justify-between text-sm">
                            <Button variant="secondary" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>{t('common.previous')}</Button>
                            <span>{t('common.pageOf', { page: data.meta.current_page, total: data.meta.last_page })}</span>
                            <Button variant="secondary" disabled={page >= data.meta.last_page} onClick={() => setPage((p) => p + 1)}>{t('common.next')}</Button>
                        </div>
                    </>
                )}
            </Card>
        </>
    );
}
