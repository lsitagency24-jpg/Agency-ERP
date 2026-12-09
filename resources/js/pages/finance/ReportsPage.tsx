import { DataTable } from '@/components/DataTable';
import { ErrorState } from '@/components/States';
import { Card, PageHeader, SelectInput } from '@/components/ui';
import { minorToString, sumMinor } from '@/lib/money';
import { useFetch } from '@/lib/useFetch';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { RANGES, Taka } from '../accounts/shared';
import { nm, type FOptions } from './kit';

type Line = { key: { id: string | null; name: string | null; name_bn: string | null }; earned_income: string; receipts: string; held_funds: string; expenses: string; pending_expenses: string; draft_income: string; draft_expenses: string; net_cash_movement: string };
type Rep = { rows: Line[]; totals: Omit<Line, 'key'>; notes: string[] };
const GROUPS = ['category', 'branch', 'manager', 'account', 'company'] as const;

export default function ReportsPage() {
    const { t, locale } = useApp();
    const [f, setF] = useState({ group: 'category', range: 'this_month', company: '' });
    const opt = useFetch<{ data: FOptions }>('/finance/options', []);
    const rep = useFetch<Rep>(`/finance/reports?group=${f.group}&range=${f.range}${f.company ? `&company=${f.company}` : ''}`, []);
    const r = rep.data;
    const cols = (label: string) => [
        { key: 'k', header: label, render: (x: Line) => <span className="font-medium">{x.key.name ? nm({ name: x.key.name, name_bn: x.key.name_bn }, locale) : t('fin.rep.noName')}</span> },
        { key: 'e', header: t('fin.rep.earned'), className: 'text-right', render: (x: Line) => <Taka v={x.earned_income} /> },
        { key: 'r', header: t('fin.rep.receipts'), className: 'text-right', render: (x: Line) => <Taka v={x.receipts} /> },
        { key: 'h', header: t('fin.rep.held'), className: 'text-right', render: (x: Line) => <Taka v={x.held_funds} /> },
        { key: 'x', header: t('fin.rep.expenses'), className: 'text-right', render: (x: Line) => <Taka v={x.expenses} /> },
        { key: 'n', header: t('fin.rep.net'), className: 'text-right', render: (x: Line) => <Taka v={x.net_cash_movement} /> },
        { key: 'p', header: t('fin.rep.pending'), className: 'text-right', render: (x: Line) => <Taka v={x.pending_expenses} /> },
        { key: 'd', header: t('fin.rep.drafts'), className: 'text-right', render: (x: Line) => <Taka v={minorToString(sumMinor([x.draft_income, x.draft_expenses]) ?? 0n)} /> },
    ];
    return (
        <>
            <PageHeader title={t('fin.rep.title')} description={t('fin.rep.sub')} />
            <div className="ov-bar mb-4" role="search"><div className="ov-bar-row">
                <label className="ov-field ov-inline">{t('fin.rep.group')}<SelectInput value={f.group} onChange={(e) => setF({ ...f, group: e.target.value })} data-testid="rep-group">{GROUPS.map((g) => <option key={g} value={g}>{t(`fin.rep.g.${g}` as MessageKey)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline">{t('fin.f.sector')}<SelectInput value={f.company} onChange={(e) => setF({ ...f, company: e.target.value })}><option value="">{t('sa.allSectors')}</option>{(opt.data?.data.companies ?? []).map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline">{t('sa.period')}<SelectInput value={f.range} onChange={(e) => setF({ ...f, range: e.target.value })}>{RANGES.map((x) => <option key={x} value={x}>{t(`ov.range.${x}` as MessageKey)}</option>)}</SelectInput></label>
            </div></div>
            {rep.error && !r && <Card><ErrorState onRetry={rep.reload} title={t('fin.loadError')} /></Card>}
            <Card flush>
                <DataTable caption={t('fin.rep.title')} loading={rep.loading && !r} rows={r?.rows ?? []} rowKey={(x) => x.key.id ?? x.key.name ?? '__none'} pageSize={100} empty={{ title: t('fin.rep.none'), icon: 'log' }} columns={cols(t(`fin.rep.g.${f.group}` as MessageKey))} />
            </Card>
            {r && r.rows.length > 0 && (
                <p className="mt-3 text-sm" data-testid="rep-total">{t('fin.rep.total')}: {t('fin.rep.earned')} <Taka v={r.totals.earned_income} /> · {t('fin.rep.receipts')} <Taka v={r.totals.receipts} /> · {t('fin.rep.expenses')} <Taka v={r.totals.expenses} /> · {t('fin.rep.net')} <Taka v={r.totals.net_cash_movement} /></p>
            )}
            {r && <ul className="mt-2 list-disc pl-5 text-xs text-muted">{r.notes.map((n) => <li key={n}>{n}</li>)}</ul>}
        </>
    );
}
