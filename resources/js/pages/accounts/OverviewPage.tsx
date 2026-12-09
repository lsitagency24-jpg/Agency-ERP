import { DataTable } from '@/components/DataTable';
import { ErrorState, Skeleton } from '@/components/States';
import { Button, Card, LinkButton, PageHeader, SelectInput } from '@/components/ui';
import { localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import FinancePanel from '../finance/Panel';
import { RANGES, Taka, type Amounts, type Summary } from './shared';

const KEY = 'lsit.sa.filters';
function load(): { range: string; company: string } {
    try {
        return { range: 'all_time', company: '', ...(JSON.parse(localStorage.getItem(KEY) ?? '{}') as object) };
    } catch {
        return { range: 'all_time', company: '' };
    }
}

export default function AccountsOverviewPage() {
    const { t, locale, can } = useApp();
    const [f, setF] = useState(load);
    const set = (patch: Partial<typeof f>) => {
        const next = { ...f, ...patch };
        setF(next);
        localStorage.setItem(KEY, JSON.stringify(next));
    };
    const qs = new URLSearchParams({ range: f.range, ...(f.company ? { company: f.company } : {}) }).toString();
    const { data, error, loading, reload } = useFetch<Summary>(`/simple-accounts/summary?${qs}`, []);
    const sectors = data?.by_company ?? [];
    const nm = (x: { name: string; name_bn: string | null }) => localName(x, locale);
    const current = sectors.find((s) => s.id === f.company);

    const cards: { label: string; value: string; tone: string; id: string }[] = data ? [
        { id: 'income', label: t('sa.income'), value: data.amounts.collected, tone: '#15803d' },
        { id: 'expense', label: t('sa.expense'), value: data.amounts.expenses, tone: '#92400e' },
        { id: 'profit', label: t('sa.profit'), value: data.amounts.profit, tone: '#166534' },
        { id: 'dues', label: t('sa.dues'), value: data.amounts.dues, tone: '#dc2626' },
    ] : [];

    const cols = (first: string, row: (r: any) => React.ReactNode) => [
        { key: 'n', header: first, render: row },
        { key: 'c', header: t('sa.income'), className: 'text-right', render: (r: { amounts: Amounts }) => <Taka v={r.amounts.collected} /> },
        { key: 'e', header: t('sa.expense'), className: 'text-right', render: (r: { amounts: Amounts }) => <Taka v={r.amounts.expenses} /> },
        { key: 'p', header: t('sa.profit'), className: 'text-right', render: (r: { amounts: Amounts }) => <Taka v={r.amounts.profit} className="font-semibold" /> },
        { key: 'd', header: t('sa.dues'), className: 'text-right', render: (r: { amounts: Amounts }) => <Taka v={r.amounts.dues} /> },
    ];

    return (
        <>
            <PageHeader
                title={t('sa.title')}
                description={t('sa.sub')}
                actions={can('simple.entry.record') ? (
                    <>
                        <LinkButton to="/accounts/entries?new=expense" variant="secondary">{t('sa.addExpense')}</LinkButton>
                        <LinkButton to="/accounts/entries?new=income">{t('sa.addIncome')}</LinkButton>
                    </>
                ) : undefined}
            />
            <div className="space-y-5" data-testid="accounts-overview">
                <div className="ov-bar" role="search">
                    <div className="mb-3 flex flex-wrap gap-2" role="group" aria-label={t('sa.sector')} data-testid="sector-chips">
                        <button type="button" aria-pressed={f.company === ''} onClick={() => set({ company: '' })} className={`sa-chip ${f.company === '' ? 'is-on' : ''}`}>{t('sa.allSectors')}</button>
                        {(data?.by_company ?? []).map((c) => (
                            <button key={c.id} type="button" aria-pressed={f.company === c.id} onClick={() => set({ company: c.id })} className={`sa-chip ${f.company === c.id ? 'is-on' : ''}`}>{nm(c)}</button>
                        ))}
                    </div>
                    <div className="ov-bar-row">
                        <label className="ov-field ov-inline">{t('sa.period')}
                            <SelectInput value={f.range} onChange={(e) => set({ range: e.target.value })} data-testid="sa-range">
                                {RANGES.map((r) => <option key={r} value={r}>{t(`ov.range.${r}` as MessageKey)}</option>)}
                            </SelectInput>
                        </label>
                        <span className="ov-bar-spacer" />
                        <Button variant="secondary" loading={loading} onClick={reload}>{t('ov.refresh')}</Button>
                    </div>
                </div>

                <FinancePanel />

                {error && !data && <Card><ErrorState onRetry={reload} title={t('sa.loadError')} /></Card>}
                {loading && !data && <div role="status" className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5"><span className="sr-only">{t('common.loading')}</span>{[0, 1, 2, 3, 4].map((i) => <Skeleton key={i} className="h-24 !rounded-xl" />)}</div>}

                {data && (
                    <>
                        <section aria-label={t('sa.byWork')}>
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
                                <div className="ov-combined !mb-0 flex flex-col justify-center">
                                    <p className="ov-combined-title">{current ? nm(current) : t('sa.allWork')}</p>
                                    <p className="ov-combined-sub">{t(`ov.range.${f.range}` as MessageKey)}</p>
                                </div>
                                {cards.map((c) => (
                                    <div key={c.id} className="ov-stat" style={{ ['--accent' as string]: c.tone }} data-testid={`sa-${c.id}`}>
                                        <p className="ov-stat-label">{c.label}</p>
                                        <p className="t-kpi tnum mt-2 break-words"><Taka v={c.value} /></p>
                                    </div>
                                ))}
                            </div>
                            <p className="mt-2 text-xs text-muted">{t('sa.basis')}</p>
                        </section>

                        {!data.has_records && (
                            <Card><div className="px-2 py-6 text-center"><p className="font-medium">{t('sa.empty')}</p><p className="mt-1 text-sm text-muted">{t('sa.emptyHint')}</p></div></Card>
                        )}

                        {data.has_records && (
                            <section aria-label={t('sa.byWork')}>
                                <h3 className="ov-h">{t('sa.byWork')}</h3>
                                <Card flush>
                                    <DataTable caption={t('sa.byWork')} rows={data.by_category} rowKey={(r) => r.category ?? '__none'} pageSize={12}
                                        columns={cols(t('sa.e.work'), (r) => <span className="font-medium">{r.category ?? t('sa.uncategorized')}</span>)} />
                                </Card>
                            </section>
                        )}

                        {!f.company && sectors.length > 0 && (
                            <section aria-label={t('sa.bySector')}>
                                <h3 className="ov-h">{t('sa.bySector')}</h3>
                                <Card flush>
                                    <DataTable caption={t('sa.bySector')} rows={sectors} rowKey={(r) => r.id} pageSize={12}
                                        columns={cols(t('sa.sector'), (r) => <button type="button" className="font-medium text-link hover:underline" onClick={() => set({ company: r.id })}>{nm(r)}</button>)} />
                                </Card>
                            </section>
                        )}
                    </>
                )}
            </div>
        </>
    );
}
