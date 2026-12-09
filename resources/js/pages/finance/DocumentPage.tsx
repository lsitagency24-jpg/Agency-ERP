import { ErrorState } from '@/components/States';
import { Button, Card } from '@/components/ui';
import { useFetch } from '@/lib/useFetch';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { useParams } from 'react-router-dom';
import { Taka } from '../accounts/shared';
import { nm, type Tx } from './kit';

type Doc = { data: { type: string; is_proof_of_payment: boolean; status_note: string | null; number: string; company: { name: string; name_bn: string | null }; entry: Tx; responsible: { name: string } | null } };

/** Printable receipt / voucher. Unrecorded records carry a clear banner and never read as proof of payment. */
export default function DocumentPage() {
    const { id } = useParams();
    const { t, locale } = useApp();
    const { data, error, reload } = useFetch<Doc>(`/finance/transactions/${id}/document`, [id]);
    if (error) return <Card><ErrorState onRetry={reload} title={t('fin.loadError')} /></Card>;
    if (!data) return <p role="status" className="text-sm text-muted">{t('common.loading')}</p>;
    const d = data.data; const e = d.entry;
    const title = d.type === 'money_receipt' ? t('fin.doc.moneyReceipt') : d.type === 'acknowledgement' ? t('fin.doc.acknowledgement') : t('fin.doc.voucher');
    const rows: [string, string][] = [
        [t('fin.doc.no'), d.number ?? '—'], [t('fin.col.date'), e.entry_date], [t('fin.f.branch'), e.branch ? nm(e.branch, locale) : '—'],
        [t(e.kind === 'income' ? 'fin.f.payer' : 'fin.f.payee'), e.party ?? '—'], [t('fin.col.category'), e.category ?? '—'],
        [t('fin.f.method'), e.payment_method ? t(`fin.method.${e.payment_method}` as MessageKey) : '—'], [t('fin.col.account'), e.account ? nm(e.account, locale) : '—'],
        [t('fin.f.reference'), e.reference ?? '—'], [t('fin.f.description'), e.description ?? '—'],
    ];
    return (
        <div className="mx-auto max-w-2xl space-y-4" data-testid="document">
            <div className="flex justify-end print:hidden"><Button onClick={() => window.print()}>{t('fin.doc.print')}</Button></div>
            <article className="rounded-xl border border-border bg-surface p-6 print:border-0 print:p-0">
                <header className="mb-4 border-b border-border pb-3 text-center">
                    <h1 className="text-lg font-semibold">{nm(d.company, locale)}</h1>
                    <p className="text-base">{title}</p>
                </header>
                {d.status_note && <p role="alert" className="mb-4 rounded-md border border-danger-fg p-2 text-center font-semibold text-danger-fg" data-testid="doc-banner">{t(`fin.doc.${d.status_note}` as MessageKey)}</p>}
                <dl className="grid grid-cols-[10rem_1fr] gap-x-3 gap-y-1.5 text-sm">
                    {rows.map(([k, v]) => <div key={k} className="contents"><dt className="text-muted">{k}</dt><dd>{v}</dd></div>)}
                    <dt className="text-muted">{t('fin.col.amount')}</dt><dd className="text-base font-semibold"><Taka v={e.amount} /></dd>
                    <dt className="text-muted">{t('fin.doc.status')}</dt><dd>{t(`fin.st.${e.status}` as MessageKey)}</dd>
                    <dt className="text-muted">{t('fin.doc.responsible')}</dt><dd>{d.responsible?.name ?? '—'}</dd>
                </dl>
                {e.kind === 'income' && e.nature !== 'earned' && <p className="mt-4 text-xs text-muted">{t('fin.doc.heldNote')}</p>}
            </article>
        </div>
    );
}
