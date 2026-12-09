import { ErrorState } from '@/components/States';
import { Button, Card } from '@/components/ui';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useParams } from 'react-router-dom';
import { Taka } from '../accounts/shared';
import type { MessageKey } from '@/i18n';
import { nm, type Inv, type Rcpt } from './kit';

type InvDoc = { data: Inv & { issuer: { company: string; company_bn: string | null; branch: string | null; address: string | null; phone: string | null }; customer: { name: string; name_bn: string | null; phone: string | null; email: string | null; address: string | null; organization: string | null }; issued_by: string | null } };

/** Printable invoice. Drafts and cancelled invoices carry a banner and never read as a payment request. */
export function InvoicePrintPage() {
    const { id } = useParams(); const { t, locale } = useApp();
    const { data, error, reload } = useFetch<InvDoc>(`/finance/invoices/${id}/document`, [id]);
    if (error) return <Card><ErrorState onRetry={reload} title={t('bil.loadError')} /></Card>;
    if (!data) return <p role="status" className="text-sm text-muted">{t('common.loading')}</p>;
    const d = data.data;
    return (
        <div className="mx-auto max-w-3xl space-y-4" data-testid="invoice-doc">
            <div className="flex justify-end print:hidden"><Button onClick={() => window.print()}>{t('bil.inv.print')}</Button></div>
            <article className="rounded-xl border border-border bg-surface p-6 print:border-0 print:p-0">
                <header className="mb-4 flex justify-between gap-4 border-b border-border pb-3">
                    <div><h1 className="text-lg font-semibold">{locale === 'bn' && d.issuer.company_bn ? d.issuer.company_bn : d.issuer.company}</h1><p className="text-sm text-muted">{[d.issuer.branch, d.issuer.address, d.issuer.phone].filter(Boolean).join(' · ')}</p></div>
                    <div className="text-right"><p className="text-xl font-semibold">{t('bil.doc.invoice')}</p><p>{d.number ?? '—'}</p></div>
                </header>
                {d.status === 'draft' && <p role="alert" className="mb-3 rounded-md border border-danger-fg p-2 text-center font-semibold text-danger-fg" data-testid="doc-banner">{t('bil.inv.draftNote')}</p>}
                {d.status === 'cancelled' && <p role="alert" className="mb-3 rounded-md border border-danger-fg p-2 text-center font-semibold text-danger-fg" data-testid="doc-banner">{t('bil.inv.cancelledNote')}</p>}
                <div className="mb-4 grid gap-4 text-sm sm:grid-cols-2">
                    <div><p className="text-muted">{t('bil.doc.billTo')}</p><p className="font-medium">{locale === 'bn' && d.customer.name_bn ? d.customer.name_bn : d.customer.name}</p><p>{[d.customer.organization, d.customer.address, d.customer.phone, d.customer.email].filter(Boolean).join(' · ')}</p></div>
                    <dl className="grid grid-cols-[8rem_1fr] gap-x-2"><dt className="text-muted">{t('bil.inv.date')}</dt><dd>{d.invoice_date}</dd><dt className="text-muted">{t('bil.inv.due')}</dt><dd>{d.due_date ?? '—'}</dd>{d.reference && <><dt className="text-muted">{t('bil.inv.reference')}</dt><dd>{d.reference}</dd></>}</dl>
                </div>
                <table className="w-full text-sm"><thead><tr className="border-b border-border text-left text-muted"><th>{t('bil.inv.desc')}</th><th className="text-right">{t('bil.inv.qty')}</th><th className="text-right">{t('bil.inv.unit')}</th><th className="text-right">{t('bil.inv.lineDiscount')}</th><th className="text-right">{t('bil.inv.lineTotal')}</th></tr></thead>
                    <tbody>{(d.items ?? []).map((x, i) => <tr key={i}><td>{x.description}</td><td className="text-right">{x.quantity}</td><td className="text-right"><Taka v={x.unit_price} /></td><td className="text-right"><Taka v={x.discount} /></td><td className="text-right"><Taka v={x.line_total} /></td></tr>)}</tbody></table>
                <div className="mt-3 text-right text-sm"><p>{t('bil.inv.subtotal')}: <Taka v={d.subtotal} /></p>{d.discount !== '0.00' && <p>{t('bil.inv.discount')}: <Taka v={d.discount} /></p>}<p>{t('bil.inv.tax')}: <Taka v={d.tax} /></p><p className="text-base font-semibold">{t('bil.inv.total')}: <Taka v={d.total} /></p>
                    {d.status === 'issued' && <><p>{t('bil.inv.paid')}: <Taka v={d.paid} /></p><p className="font-semibold">{t('bil.inv.outstanding')}: <Taka v={d.outstanding} /></p></>}</div>
                {d.terms && <p className="mt-4 whitespace-pre-line text-xs text-muted">{d.terms}</p>}
                <footer className="mt-6 text-center text-xs text-muted">{d.issued_by && `${t('bil.doc.issuedBy')}: ${d.issued_by} · `}{t('bil.doc.thanks')}</footer>
            </article>
        </div>
    );
}

type RcDoc = { data: Rcpt };

/** Printable money receipt; only recorded receipts exist, so no draft state. */
export function ReceiptPrintPage() {
    const { id } = useParams(); const { t, locale } = useApp();
    const { data, error, reload } = useFetch<RcDoc>(`/finance/payments/${id}`, [id]);
    if (error) return <Card><ErrorState onRetry={reload} title={t('bil.loadError')} /></Card>;
    if (!data) return <p role="status" className="text-sm text-muted">{t('common.loading')}</p>;
    const d = data.data;
    return (
        <div className="mx-auto max-w-2xl space-y-4" data-testid="receipt-doc">
            <div className="flex justify-end print:hidden"><Button onClick={() => window.print()}>{t('bil.inv.print')}</Button></div>
            <article className="rounded-xl border border-border bg-surface p-6 print:border-0 print:p-0">
                <header className="mb-4 border-b border-border pb-3 text-center"><h1 className="text-lg font-semibold">{nm(d.company, locale)}</h1><p>{t('bil.pay.receiptDoc')}</p></header>
                <dl className="grid grid-cols-[10rem_1fr] gap-x-3 gap-y-1.5 text-sm">
                    <dt className="text-muted">{t('bil.pay.number')}</dt><dd>{d.number}</dd><dt className="text-muted">{t('bil.col.date')}</dt><dd>{d.received_on}</dd>
                    <dt className="text-muted">{t('bil.doc.receivedFrom')}</dt><dd>{d.party ? nm(d.party, locale) : '—'}</dd>
                    <dt className="text-muted">{t('bil.col.method')}</dt><dd>{d.payment_method ? t(`fin.method.${d.payment_method}` as MessageKey) : '—'}</dd>
                    <dt className="text-muted">{t('bil.col.account')}</dt><dd>{d.account ? nm(d.account, locale) : '—'}</dd>
                    {d.reference && <><dt className="text-muted">{t('bil.pay.reference')}</dt><dd>{d.reference}</dd></>}
                    <dt className="text-muted">{t('bil.col.amount')}</dt><dd className="text-base font-semibold"><Taka v={d.amount} /></dd>
                </dl>
                <p className="mt-4 text-sm font-medium">{t('bil.pay.allocations')}</p>
                <ul className="text-sm">{(d.allocations ?? []).map((a, i) => <li key={i} className="flex justify-between"><span>{a.invoice}</span><Taka v={a.amount} /></li>)}{Number(d.advance) > 0 && <li className="flex justify-between"><span>{t('bil.col.advance')}</span><Taka v={d.advance} /></li>}</ul>
                {Number(d.advance) > 0 && <p className="mt-3 text-xs text-muted">{t('bil.doc.advanceNote')}</p>}
                <footer className="mt-6 text-center text-xs text-muted">{d.received_by?.name && `${d.received_by.name} · `}{t('bil.doc.thanks')}</footer>
            </article>
        </div>
    );
}
