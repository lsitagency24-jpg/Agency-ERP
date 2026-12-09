import { StatusBadge } from '@/components/ui';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { minorToString, toMinor } from '@/lib/money';

export type Ref = { id: string; name: string; name_bn: string | null; code?: string };
export type Party = {
    id: string; code: string; type: string; name: string; name_bn: string | null; phone: string | null; email: string | null; address: string | null; organization: string | null; notes: string | null; status: string;
    company: Ref; branch: Ref | null; balances?: { invoiced: string; paid: string; outstanding: string; advance: string; invoice_count: number };
};
export type Inv = {
    id: string; number: string | null; status: 'draft' | 'issued' | 'cancelled'; payment_status: 'unpaid' | 'partial' | 'paid' | 'void' | null; overdue: boolean; invoice_date: string; due_date: string | null;
    reference: string | null; category: string | null; subtotal: string; discount: string; tax: string; total: string; paid: string; outstanding: string; entry_no: string | null; party: Ref | null; company: Ref; branch: Ref | null;
    cancel_reason: string | null; notes?: string | null; terms?: string | null;
    items?: { description: string; quantity: string; unit_price: string; discount: string; line_total: string }[];
    payments?: { receipt: string | null; receipt_id: string | null; date: string | null; amount: string; kind: string; method: string | null }[];
};
export type Rcpt = {
    id: string; number: string; received_on: string; amount: string; payment_method: string | null; reference: string | null; note: string | null; advance: string; advance_available: string; status: string;
    party: Ref | null; account: Ref | null; company: Ref; branch: Ref | null;
    allocations?: { invoice: string | null; invoice_id: string | null; amount: string; kind: string }[]; received_by?: { name: string } | null;
};
export type Page<T> = { data: T[]; meta: { total: number; page: number; last_page: number } };
export type BillOpts = { data: { companies: { id: string; can_manage_parties: boolean; can_invoice: boolean; can_receive: boolean }[]; methods: string[] } };

export const nm = (x: { name: string; name_bn: string | null }, locale: string) => (locale === 'bn' && x.name_bn ? x.name_bn : x.name);
export { apiFail } from '../finance/kit';

export function PayPill({ i }: { i: Inv }) {
    const { t } = useApp();
    if (i.status !== 'issued') return <StatusBadge tone={i.status === 'cancelled' ? 'danger' : 'neutral'}>{t(`bil.st.${i.status}` as MessageKey)}</StatusBadge>;
    if (i.overdue) return <StatusBadge tone="danger">{t('bil.pay.overdue')}</StatusBadge>;
    const tone = i.payment_status === 'paid' ? 'success' : i.payment_status === 'partial' ? 'warning' : i.payment_status === 'void' ? 'danger' : 'info';
    return <StatusBadge tone={tone}>{t(`bil.pay.${i.payment_status ?? 'unpaid'}` as MessageKey)}</StatusBadge>;
}

/** Hundredths of a quantity such as "2" or "1.5"; null when not a valid positive number. */
export function qty100(s: string): bigint | null {
    const m = /^(\d{1,7})(?:\.(\d{1,2}))?$/.exec(s.trim());
    if (!m) return null;
    const v = BigInt(m[1]) * 100n + BigInt((m[2] ?? '').padEnd(2, '0') || '0');
    return v > 0n ? v : null;
}

/** Preview only; the server recomputes with the same integer half-up rule. */
export function previewTotals(lines: { qty: string; unit: string; disc: string }[], discount: string) {
    let sub = 0n; let ok = true;
    const per = lines.map((l) => {
        const q = qty100(l.qty); const u = toMinor(l.unit || '0'); const d = toMinor(l.disc || '0');
        if (q === null || u === null || d === null) { ok = false; return null; }
        const line = (q * u + 50n) / 100n - d;
        if (line < 0n) { ok = false; return null; }
        sub += line; return line;
    });
    const dd = toMinor(discount || '0');
    if (dd === null || dd > sub) ok = false;
    const total = ok && dd !== null ? sub - dd : null;
    return { per: per.map((p) => (p === null ? null : minorToString(p))), subtotal: ok ? minorToString(sub) : null, total: total === null ? null : minorToString(total), ok };
}
