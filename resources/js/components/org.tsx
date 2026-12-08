import { basePath } from '@/lib/api';
import { formatNumber } from '@/lib/format';
import { useApp } from '@/state/AppContext';
import type { EntityStatus } from '@/state/types';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Icon } from './Icons';
import { Menu, MenuItem } from './Menu';
import { Button, StatusBadge } from './ui';

export type Meta = { current_page: number; last_page: number; per_page: number; total: number };

/** Active / Inactive / Archived. Always an icon and a word, never colour alone. */
export function EntityStatusBadge({ status }: { status: EntityStatus | string }) {
    const { t } = useApp();
    if (status === 'active') return <StatusBadge tone="success">{t('common.active')}</StatusBadge>;
    if (status === 'inactive') return <StatusBadge tone="warning">{t('common.inactive')}</StatusBadge>;
    return <StatusBadge tone="neutral">{t('common.archived')}</StatusBadge>;
}

const initials = (name: string) =>
    name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => Array.from(w)[0]?.toUpperCase() ?? '').join('') || '?';

/** Company logo from the authorised endpoint, or initials when there is none (or it fails to load). */
export function CompanyAvatar({ id, name, hasLogo, version, size = 36 }: { id: string; name: string; hasLogo: boolean; version?: number | null; size?: number }) {
    const [failed, setFailed] = useState(false);
    useEffect(() => setFailed(false), [id, version, hasLogo]);
    const box = { width: size, height: size, fontSize: Math.round(size / 2.6) };
    if (hasLogo && !failed) {
        return (
            <img
                src={`${basePath()}/api/v1/companies/${id}/logo?v=${version ?? 0}`}
                alt=""
                style={box}
                className="shrink-0 rounded-md border border-border bg-surface object-contain"
                onError={() => setFailed(true)}
            />
        );
    }
    return (
        <span aria-hidden="true" style={box} className="inline-flex shrink-0 items-center justify-center rounded-md bg-primary font-semibold text-primary-fg">
            {initials(name)}
        </span>
    );
}

export function Pager({ meta, onPage }: { meta: Meta; onPage: (p: number) => void }) {
    const { t, locale } = useApp();
    if (meta.last_page <= 1 && meta.total <= meta.per_page) return null;
    const from = (meta.current_page - 1) * meta.per_page + 1;
    const to = Math.min(meta.current_page * meta.per_page, meta.total);
    return (
        <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border px-4 py-2.5 text-xs text-muted">
            <span className="tnum">{t('common.showing', { from: formatNumber(from, locale), to: formatNumber(to, locale), total: formatNumber(meta.total, locale) })}</span>
            <div className="flex items-center gap-2">
                <Button variant="secondary" disabled={meta.current_page <= 1} onClick={() => onPage(meta.current_page - 1)}>{t('common.previous')}</Button>
                <span className="tnum">{t('common.pageOf', { page: formatNumber(meta.current_page, locale), total: formatNumber(meta.last_page, locale) })}</span>
                <Button variant="secondary" disabled={meta.current_page >= meta.last_page} onClick={() => onPage(meta.current_page + 1)}>{t('common.next')}</Button>
            </div>
        </div>
    );
}

export function useDebounced<T>(value: T, ms = 350): T {
    const [v, setV] = useState(value);
    useEffect(() => {
        const id = window.setTimeout(() => setV(value), ms);
        return () => window.clearTimeout(id);
    }, [value, ms]);
    return v;
}

/** Row action menu. Each item either runs a handler or is hidden by the caller. */
export function RowActions({ label, items }: { label: string; items: { key: string; label: string; icon: string; onClick: () => void; danger?: boolean }[] }) {
    if (items.length === 0) return null;
    return (
        <Menu label={label} trigger={<Icon name="more" />}>
            {(close) => items.map((i) => (
                <MenuItem key={i.key} danger={i.danger} onClick={() => { close(); i.onClick(); }}>
                    <Icon name={i.icon} size={16} />
                    {i.label}
                </MenuItem>
            ))}
        </Menu>
    );
}

/** Modal form shell on a native <dialog> (focus trap, Escape, focus return). */
export function FormDialog({ open, title, onClose, children, footer, wide = false }: { open: boolean; title: string; onClose: () => void; children: ReactNode; footer: ReactNode; wide?: boolean }) {
    const ref = useRef<HTMLDialogElement>(null);
    useEffect(() => {
        const d = ref.current;
        if (!d) return;
        if (open && !d.open) d.showModal();
        if (!open && d.open) d.close();
    }, [open]);
    return (
        <dialog
            ref={ref}
            aria-labelledby="form-dialog-title"
            onCancel={(e) => { e.preventDefault(); onClose(); }}
            className={`m-auto max-h-[92vh] overflow-y-auto rounded-lg border border-border bg-surface p-0 text-fg shadow-xl`}
            style={{ width: `min(94vw, ${wide ? '44rem' : '34rem'})` }}
        >
            {open && (
                <>
                    <div className="flex items-start justify-between gap-3 border-b border-border px-5 py-3">
                        <h2 id="form-dialog-title" className="text-base font-semibold">{title}</h2>
                    </div>
                    <div className="space-y-4 p-5">{children}</div>
                    <div className="sticky bottom-0 flex justify-end gap-2 border-t border-border bg-surface px-5 py-3">{footer}</div>
                </>
            )}
        </dialog>
    );
}

export function Tabs({ tabs, active, onChange, label }: { tabs: { key: string; label: string }[]; active: string; onChange: (k: string) => void; label: string }) {
    return (
        <div role="tablist" aria-label={label} className="mb-4 flex gap-1 overflow-x-auto border-b border-border">
            {tabs.map((tab) => (
                <button
                    key={tab.key}
                    role="tab"
                    id={`tab-${tab.key}`}
                    aria-selected={active === tab.key}
                    aria-controls={`panel-${tab.key}`}
                    type="button"
                    onClick={() => onChange(tab.key)}
                    className={`-mb-px whitespace-nowrap border-b-2 px-3.5 py-2 text-sm font-medium ${active === tab.key ? 'border-primary text-fg' : 'border-transparent text-muted hover:text-fg'}`}
                >
                    {tab.label}
                </button>
            ))}
        </div>
    );
}

/** Maps a server validation error object onto a flat {field: first message}. */
export function firstErrors(errors: Record<string, string[]>): Record<string, string> {
    const out: Record<string, string> = {};
    for (const [k, v] of Object.entries(errors)) out[k] = v[0] ?? '';
    return out;
}
