import { DataTable } from '@/components/DataTable';
import { ErrorState } from '@/components/States';
import { Card, PageHeader, TextInput } from '@/components/ui';
import { useFetch } from '@/lib/useFetch';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Taka } from '../accounts/shared';
import { nm } from './kit';

type Rec = { data: { as_of: string; total_outstanding: string; overdue: string; invoice_count: number; aging: Record<string, string>; by_customer: { party: { id: string; name: string; name_bn: string | null }; outstanding: string }[];
    invoices: { id: string; number: string; due_date: string | null; days_overdue: number; outstanding: string; party: { name: string; name_bn: string | null } }[]; note: string } };

export default function ReceivablesPage() {
    const { t, locale } = useApp();
    const [asOf, setAsOf] = useState('');
    const r = useFetch<Rec>(`/finance/receivables${asOf ? `?as_of=${asOf}` : ''}`, []);
    if (r.error && !r.data) return <Card><ErrorState onRetry={r.reload} title={t('bil.loadError')} /></Card>;
    const d = r.data?.data;
    return (
        <>
            <PageHeader title={t('bil.rec.title')} description={t('bil.rec.sub')} />
            <div className="ov-bar mb-4"><div className="ov-bar-row"><label className="ov-field ov-inline">{t('bil.rec.asOf')}<TextInput type="date" value={asOf} onChange={(e) => setAsOf(e.target.value)} /></label></div></div>
            {!d ? <p role="status" className="text-sm text-muted">{t('common.loading')}</p> : (
                <div className="space-y-4" data-testid="receivables">
                    <div className="grid gap-3 sm:grid-cols-3">
                        <div className="ov-stat"><p className="ov-stat-label">{t('bil.rec.total')}</p><p className="t-kpi tnum mt-2" data-testid="rec-total"><Taka v={d.total_outstanding} /></p></div>
                        <div className="ov-stat"><p className="ov-stat-label">{t('bil.rec.overdue')}</p><p className="t-kpi tnum mt-2"><Taka v={d.overdue} /></p></div>
                        <div className="ov-stat"><p className="ov-stat-label">{t('bil.rec.count')}</p><p className="t-kpi tnum mt-2">{d.invoice_count}</p></div>
                    </div>
                    <Card title={t('bil.rec.aging')}>
                        <div className="grid gap-2 sm:grid-cols-5">{Object.entries(d.aging).map(([k, v]) => <div key={k} className="rounded-md border border-border p-2 text-sm"><p className="text-muted">{t(`bil.rec.b.${k}` as MessageKey)}</p><p className="font-semibold" data-testid={`aging-${k}`}><Taka v={v} /></p></div>)}</div>
                        <p className="mt-2 text-xs text-muted">{d.note}</p>
                    </Card>
                    <Card title={t('bil.rec.byCustomer')} flush>
                        <DataTable caption={t('bil.rec.byCustomer')} rows={d.by_customer} rowKey={(x) => x.party.id} pageSize={10} empty={{ title: t('bil.none'), icon: 'users' }}
                            columns={[{ key: 'n', header: t('bil.col.customer'), render: (x) => nm(x.party, locale) }, { key: 'o', header: t('bil.col.outstanding'), className: 'text-right', render: (x) => <Taka v={x.outstanding} /> }]} />
                    </Card>
                    <Card title={t('bil.rec.invoices')} flush>
                        <DataTable caption={t('bil.rec.invoices')} rows={d.invoices} rowKey={(x) => x.id} pageSize={25} empty={{ title: t('bil.none'), icon: 'log' }}
                            columns={[{ key: 'n', header: t('bil.col.number'), render: (x) => x.number }, { key: 'c', header: t('bil.col.customer'), render: (x) => nm(x.party, locale) }, { key: 'u', header: t('bil.col.dueDate'), render: (x) => x.due_date ?? '—' },
                                { key: 'dd', header: t('bil.col.days'), className: 'text-right', render: (x) => x.days_overdue }, { key: 'o', header: t('bil.col.outstanding'), className: 'text-right', render: (x) => <Taka v={x.outstanding} /> }]} />
                    </Card>
                </div>
            )}
        </>
    );
}
