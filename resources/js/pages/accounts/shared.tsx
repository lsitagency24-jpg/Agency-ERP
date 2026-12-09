import { groupMoney, todayDhaka } from '@/lib/money';
import type { ReactNode } from 'react';

export type Amounts = { billed: string; collected: string; expenses: string; profit: string; dues: string };
export type Summary = {
    meta: { range: string; from: string | null; to: string };
    amounts: Amounts;
    has_records: boolean;
    by_company: { id: string; name: string; name_bn: string | null; code: string; has_records: boolean; amounts: Amounts }[];
    by_category: { category: string | null; amounts: Amounts }[];
};
export type Options = {
    companies: { id: string; name: string; name_bn: string | null; can_record: boolean; branch_required: boolean }[];
    branches: { id: string; name: string; name_bn: string | null; company: string }[];
    categories: string[];
};
export type Entry = {
    id: string; kind: 'income' | 'expense'; entry_date: string; category: string | null; party: string | null; description: string | null; status: 'active' | 'void'; void_reason: string | null;
    amount: string; paid: string; due: string;
    company: { id: string; name: string; name_bn: string | null } | null; branch: { id: string; name: string; name_bn: string | null } | null;
};

export const RANGES = ['all_time', 'today', 'yesterday', 'this_week', 'this_month', 'previous_month', 'this_year'] as const;
export const today = todayDhaka;

/** Taka amount with the currency sign; negative values are red. */
export function Taka({ v, className = '' }: { v: string | null | undefined; className?: string }) {
    if (v === null || v === undefined) return <span className="text-muted">—</span>;
    const g = groupMoney(v);
    return <span className={`tnum ${g.startsWith('-') ? 'text-danger-fg' : ''} ${className}`}>৳{g}</span>;
}

export function Dialog({ open, title, onClose, children }: { open: boolean; title: string; onClose: () => void; children: ReactNode }) {
    if (!open) return null;
    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="presentation" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
            <div role="dialog" aria-modal="true" aria-label={title} className="max-h-[92vh] w-[min(94vw,32rem)] overflow-y-auto rounded-xl border border-border bg-surface p-5 shadow-[var(--shadow-pop)]">
                <h2 className="mb-4 text-base font-semibold">{title}</h2>
                {children}
            </div>
        </div>
    );
}
