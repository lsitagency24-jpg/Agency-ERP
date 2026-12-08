import { Notice } from '@/components/States';
import { SelectInput } from '@/components/ui';
import { groupMoney } from '@/lib/money';
import { useFetch } from '@/lib/useFetch';
import { localName } from '@/lib/format';
import { useApp } from '@/state/AppContext';
import type { ReactNode } from 'react';
import { useEffect, useState } from 'react';

export type Book = {
    uuid: string; code: string; name: string; name_bn: string | null; kind: 'company' | 'group_treasury'; base_currency: string;
    legal_entity_status: string; initialization_status: string; opening_date: string | null; status: string;
    company: { uuid: string; name: string; name_bn: string | null; code: string } | null;
};
export type BooksResponse = { data: Book[]; uninitialized_companies: { uuid: string; name: string; name_bn: string | null; code: string }[]; group_book_exists: boolean };

const KEY = 'lsit.acc.book';

/** The accounting book the user is working in (remembered per browser). */
export function useBook() {
    const list = useFetch<BooksResponse>('/accounting/books');
    const [uuid, setUuid] = useState<string>(() => localStorage.getItem(KEY) ?? '');
    const books = list.data?.data ?? [];
    useEffect(() => {
        if (books.length && !books.some((b) => b.uuid === uuid)) setUuid(books[0].uuid);
    }, [books, uuid]);
    const set = (u: string) => {
        setUuid(u);
        localStorage.setItem(KEY, u);
    };
    const book = books.find((b) => b.uuid === uuid) ?? null;
    return { book, books, setBook: set, loading: list.loading, error: list.error, reload: list.reload, meta: list.data };
}

export function bookLabel(b: Book, locale: 'en' | 'bn'): string {
    return b.company ? localName(b.company, locale) : localName(b, locale);
}

export function BookSelect({ books, value, onChange }: { books: Book[]; value: string; onChange: (u: string) => void }) {
    const { t, locale } = useApp();
    return (
        <SelectInput aria-label={t('acc.book')} value={value} onChange={(e) => onChange(e.target.value)} className="max-w-xs">
            {books.map((b) => <option key={b.uuid} value={b.uuid}>{bookLabel(b, locale)}</option>)}
        </SelectInput>
    );
}

/** Right-aligned, tabular amount. Empty string renders nothing; zero renders as a dash only when `dashZero`. */
export function Money({ value, dashZero = false, className = '' }: { value: string | null | undefined; dashZero?: boolean; className?: string }) {
    const text = groupMoney(value);
    const zero = text === '0.00';
    return <span className={`tabular-nums ${text.startsWith('-') ? 'text-danger-fg' : ''} ${className}`}>{dashZero && zero ? '—' : text}</span>;
}

export const numCell = 'text-right tabular-nums';

export function InitBadgeText({ status }: { status: string }) {
    const { t } = useApp();
    return <>{t(`acc.init.${status}` as never)}</>;
}

/** Shown on every report: an uninitialized book is not proof of zero revenue, assets or profit. */
export function InitNotice({ status, hasPostings }: { status: string; hasPostings: boolean }) {
    const { t } = useApp();
    if (status === 'initialized' && hasPostings) return null;
    return <Notice tone="info">{!hasPostings ? t('acc.noPostings') : t('acc.notInitializedNote')}</Notice>;
}

export function NoBooks({ children }: { children?: ReactNode }) {
    const { t } = useApp();
    return <Notice tone="info">{t('acc.noBooks')}{children}</Notice>;
}

import { FormDialog } from '@/components/org';
import { Button, Field, TextArea } from '@/components/ui';
import { ApiError } from '@/lib/api';

export const errMsg = (e: unknown, fallback: string): string => (e instanceof ApiError ? e.message : fallback);

/** A dialog that asks for a required reason and runs an action; the server re-validates everything. */
export function ReasonDialog({ open, title, body, confirmLabel, minLength, busy, error, onConfirm, onClose, danger = false, children }: {
    open: boolean; title: string; body: string; confirmLabel: string; minLength: number; busy: boolean; error?: string;
    onConfirm: (reason: string) => void; onClose: () => void; danger?: boolean; children?: ReactNode;
}) {
    const { t } = useApp();
    const [reason, setReason] = useState('');
    useEffect(() => { if (open) setReason(''); }, [open]);
    return (
        <FormDialog open={open} title={title} onClose={onClose}
            footer={<><Button variant="secondary" onClick={onClose}>{t('common.cancel')}</Button>
                <Button variant={danger ? 'danger' : 'primary'} loading={busy} disabled={reason.trim().length < minLength} onClick={() => onConfirm(reason.trim())}>{confirmLabel}</Button></>}>
            <p className="mb-3 text-sm text-muted">{body}</p>
            {children}
            <Field label={t('acc.detail.reason')} id="acc-reason" hint={t('acc.detail.reasonHint')} error={error}>
                <TextArea id="acc-reason" rows={3} value={reason} onChange={(e) => setReason(e.target.value)} invalid={!!error} />
            </Field>
        </FormDialog>
    );
}
