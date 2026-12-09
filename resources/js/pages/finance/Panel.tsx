import { Card, LinkButton, SectionHeading } from '@/components/ui';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { Taka } from '../accounts/shared';
import { nm, StatusPill, type FAccount, type Tx } from './kit';

type Dash = { data: { today: { billed: string; collected: string; expenses: string; held: string }; month: { billed: string; collected: string; expenses: string; held: string }; pending_requests: { count: number; total: string }; drafts: number; balances: FAccount[]; recent: Tx[] } };

/** The signed-in manager's own finance summary and quick actions (scope is applied by the server). */
export default function FinancePanel() {
    const { t, locale, can } = useApp();
    const { data } = useFetch<Dash>('/finance/dashboard', []);
    const d = data?.data;
    const block = (title: string, a: Dash['data']['today']) => (
        <div className="ov-stat" data-testid={`fin-dash-${title}`}>
            <p className="ov-stat-label">{title}</p>
            <p className="mt-1 text-sm text-muted">{t('fin.dash.earned')}: <Taka v={a.billed} /></p>
            <p className="text-sm text-muted">{t('fin.dash.received')}: <Taka v={a.collected} /></p>
            <p className="text-sm text-muted">{t('fin.dash.spent')}: <Taka v={a.expenses} /></p>
            <p className="text-sm text-muted">{t('fin.dash.held')}: <Taka v={a.held} /></p>
        </div>
    );
    return (
        <section aria-label={t('fin.dash.title')} className="space-y-3" data-testid="finance-panel">
            <SectionHeading actions={can('simple.entry.record') ? (<><LinkButton variant="secondary" to="/finance/expenses">{t('fin.addExpense')}</LinkButton><LinkButton to="/finance/income">{t('fin.addIncome')}</LinkButton></>) : undefined}>{t('fin.dash.title')}</SectionHeading>
            {d && (
                <>
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        {block(t('fin.dash.today'), d.today)}
                        {block(t('fin.dash.month'), d.month)}
                        <div className="ov-stat" data-testid="fin-pending"><p className="ov-stat-label">{t('fin.dash.pending')}</p><p className="t-kpi tnum mt-2">{d.pending_requests.count}</p><p className="text-sm text-muted"><Taka v={d.pending_requests.total} /> · {t('fin.dash.drafts')}: {d.drafts}</p></div>
                        <div className="ov-stat"><p className="ov-stat-label">{t('fin.dash.balances')}</p>
                            {d.balances.length === 0 && <p className="mt-1 text-sm text-muted">—</p>}
                            <ul className="mt-1 text-sm">{d.balances.slice(0, 5).map((a) => <li key={a.id} className="flex justify-between gap-2"><span className="truncate">{nm(a, locale)}</span><Taka v={a.balance} /></li>)}</ul></div>
                    </div>
                    {d.recent.length > 0 && (
                        <Card title={t('fin.dash.recent')}>
                            <ul className="divide-y divide-border text-sm">{d.recent.slice(0, 5).map((r) => (
                                <li key={r.id} className="flex items-center justify-between gap-3 py-1.5"><span className="truncate">{r.txn_no} · {r.category ?? '—'}</span><span className="flex items-center gap-2"><StatusPill s={r.status} /><Taka v={r.amount} /></span></li>))}</ul>
                        </Card>
                    )}
                </>
            )}
        </section>
    );
}
