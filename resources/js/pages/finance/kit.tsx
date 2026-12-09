import { StatusBadge } from '@/components/ui';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';

export type Named = { id: string; name: string; name_bn: string | null };
export type FCompany = Named & { can_record: boolean; branch_required: boolean; can_manage_categories: boolean; can_manage_accounts: boolean; can_manage_recurring: boolean; can_approve: boolean; expense_limit: string; limit_source: string };
export type FBranch = Named & { company: string };
export type FCategory = { id: string; company: string | null; branch: string | null; kind: 'income' | 'expense'; parent: string | null; name: string; name_bn: string | null; description: string | null; reporting_group: string | null; sort_order: number; status: 'active' | 'archived' };
export type FAccount = { id: string; name: string; name_bn: string | null; type: string; status: string; currency: string; company: Named; branch: Named | null; opening: string; balance: string };
export type FOptions = { companies: FCompany[]; branches: FBranch[]; categories: FCategory[]; accounts: FAccount[]; methods: string[]; income_natures: string[]; account_types: string[]; frequencies: string[] };
export type Tx = {
    id: string; txn_no: string | null; kind: 'income' | 'expense'; nature: string; entry_date: string; category: string | null; category_ref: Named | null; subcategory_ref: Named | null;
    party: string | null; description: string | null; reference: string | null; payment_method: string | null; status: string; approval: string; split_flag: boolean;
    posting_status: string; payment_status: 'paid' | 'partial' | 'unpaid'; void_reason: string | null; approval_note: string | null; amount: string; paid: string; due: string;
    company: Named | null; branch: Named | null; account: (Named & { type: string }) | null; created_by: { id: string; name: string } | null; created_at: string | null; corrects: string | null;
};
export type Detail = {
    data: Tx; history: { from: string | null; to: string; note: string | null; at: string; by: string | null }[]; attachments: { id: string; name: string; mime: string; size: number }[];
    payments: { amount: string; paid_on: string; note: string | null }[]; policy: { limit: string | null; limit_source: string | null } | null; journal_note: string;
};

export const tone = (s: string): 'success' | 'warning' | 'danger' | 'neutral' | 'info' => ({ active: 'success', pending_approval: 'warning', draft: 'neutral', rejected: 'danger', cancelled: 'neutral', void: 'danger' } as const)[s as 'active'] ?? 'neutral';

export function StatusPill({ s }: { s: string }) {
    const { t } = useApp();
    return <StatusBadge tone={tone(s)}>{t(`fin.st.${s}` as MessageKey)}</StatusBadge>;
}

export const nm = (x: { name: string; name_bn: string | null }, locale: string) => (locale === 'bn' && x.name_bn ? x.name_bn : x.name);
export const apiFail = (e: unknown, fallback: string): string => (e && typeof e === 'object' && 'message' in e && typeof (e as { message: unknown }).message === 'string' && (e as { message: string }).message ? (e as { message: string }).message : fallback);
