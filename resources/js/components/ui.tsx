import { formatNumber } from '@/lib/format';
import { useApp } from '@/state/AppContext';
import type { ButtonHTMLAttributes, InputHTMLAttributes, ReactNode, SelectHTMLAttributes, TextareaHTMLAttributes } from 'react';
import { Link } from 'react-router-dom';
import { Icon } from './Icons';

/* ---------- Buttons ---------- */

type Variant = 'primary' | 'secondary' | 'danger' | 'ghost';

const variants: Record<Variant, string> = {
    primary: 'bg-primary text-primary-fg hover:bg-primary-hover',
    secondary: 'bg-surface text-fg border border-border-strong hover:bg-hover',
    danger: 'bg-danger-solid text-white hover:opacity-90',
    ghost: 'text-fg hover:bg-surface-2',
};
const base = 'inline-flex h-9 items-center justify-center gap-2 whitespace-nowrap rounded-lg px-3.5 text-sm font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-60';

export function Button({ variant = 'primary', className = '', loading, children, ...rest }: ButtonHTMLAttributes<HTMLButtonElement> & { variant?: Variant; loading?: boolean }) {
    return (
        <button {...rest} disabled={rest.disabled || loading} aria-busy={loading || undefined} className={`${base} ${variants[variant]} ${className}`}>
            {children}
        </button>
    );
}

/** A real link that looks like a button (navigation is a link, not a button). */
export function LinkButton({ to, variant = 'primary', className = '', children, 'data-testid': testId }: { to: string; variant?: Variant; className?: string; children: ReactNode; 'data-testid'?: string }) {
    return (
        <Link to={to} className={`${base} ${variants[variant]} ${className}`} data-testid={testId}>
            {children}
        </Link>
    );
}

export function IconButton({ label, className = '', children, ...rest }: ButtonHTMLAttributes<HTMLButtonElement> & { label: string }) {
    return (
        <button type="button" aria-label={label} title={label} {...rest} className={`inline-flex h-9 w-9 items-center justify-center rounded-lg text-fg hover:bg-surface-2 ${className}`}>
            {children}
        </button>
    );
}

/* ---------- Form controls ---------- */

export function Field({ label, id, error, hint, children }: { label: string; id: string; error?: string; hint?: string; children: ReactNode }) {
    return (
        <div className="space-y-1.5">
            <label htmlFor={id} className="block text-sm font-medium">
                {label}
            </label>
            {children}
            {hint && !error && <p className="text-xs text-muted">{hint}</p>}
            {error && (
                <p id={`${id}-error`} role="alert" className="flex items-center gap-1 text-xs text-danger-fg">
                    <Icon name="alert" size={14} />
                    {error}
                </p>
            )}
        </div>
    );
}

const invalidCls = (invalid?: boolean) => (invalid ? '!border-danger-solid' : '');

export function TextInput({ invalid, className = '', ...rest }: InputHTMLAttributes<HTMLInputElement> & { invalid?: boolean }) {
    return (
        <input
            {...rest}
            aria-invalid={invalid || undefined}
            aria-describedby={invalid && rest.id ? `${rest.id}-error` : undefined}
            className={`ctl h-10 w-full px-3 text-sm placeholder:text-muted ${invalidCls(invalid)} ${className}`}
        />
    );
}

/** Native date input: keyboard, screen-reader and mobile friendly, and shows the user's locale format. */
export function DateInput(props: InputHTMLAttributes<HTMLInputElement> & { invalid?: boolean }) {
    return <TextInput {...props} type="date" />;
}

export function SelectInput({ invalid, className = '', children, ...rest }: SelectHTMLAttributes<HTMLSelectElement> & { invalid?: boolean }) {
    return (
        <select
            {...rest}
            aria-invalid={invalid || undefined}
            aria-describedby={invalid && rest.id ? `${rest.id}-error` : undefined}
            className={`ctl h-10 w-full px-2.5 text-sm ${invalidCls(invalid)} ${className}`}
        >
            {children}
        </select>
    );
}

export function TextArea({ invalid, className = '', ...rest }: TextareaHTMLAttributes<HTMLTextAreaElement> & { invalid?: boolean }) {
    return (
        <textarea
            {...rest}
            aria-invalid={invalid || undefined}
            aria-describedby={invalid && rest.id ? `${rest.id}-error` : undefined}
            className={`ctl min-h-20 w-full px-3 py-2 text-sm placeholder:text-muted ${invalidCls(invalid)} ${className}`}
        />
    );
}

/** Search box with a leading icon. Same control look as every other input. */
export function SearchInput({ className = '', ...rest }: InputHTMLAttributes<HTMLInputElement>) {
    return (
        <div className={`relative ${className}`}>
            <Icon name="search" size={16} className="pointer-events-none absolute left-3 top-3 text-muted" />
            <input {...rest} type="search" className="ctl h-10 w-full pl-9 pr-3 text-sm placeholder:text-muted" />
        </div>
    );
}

/** Row of search + filters above a table. Children are the individual controls. */
export function FilterBar({ children }: { children: ReactNode }) {
    return <div className="mb-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">{children}</div>;
}

/* ---------- Status ---------- */

type Tone = 'neutral' | 'success' | 'warning' | 'danger' | 'primary' | 'info';
const tones: Record<Tone, string> = {
    neutral: 'bg-surface-2 text-muted-2',
    success: 'bg-success-soft text-success-fg',
    warning: 'bg-warning-soft text-warning-fg',
    danger: 'bg-danger-soft text-danger-fg',
    primary: 'bg-primary-soft text-link',
    info: 'bg-info-soft text-info-fg',
};
const toneIcon: Record<Tone, string> = { neutral: 'info', success: 'check', warning: 'alert', danger: 'alert', primary: 'info', info: 'info' };

/** Status is never colour-only: every badge carries an icon and a text label. */
export function StatusBadge({ tone, children }: { tone: Tone; children: ReactNode }) {
    return (
        <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium ${tones[tone]}`}>
            <Icon name={toneIcon[tone]} size={12} />
            {children}
        </span>
    );
}

/* ---------- Surfaces ---------- */

export function Card({ title, subtitle, actions, children, className = '', flush = false }: { title?: string; subtitle?: string; actions?: ReactNode; children: ReactNode; className?: string; flush?: boolean }) {
    return (
        <section className={`min-w-0 rounded-xl border border-border bg-surface shadow-[var(--shadow)] ${className}`}>
            {(title || actions) && (
                <header className="flex flex-wrap items-start justify-between gap-3 border-b border-border px-5 py-3.5">
                    <div className="min-w-0">
                        {title && <h2 className="text-base font-semibold">{title}</h2>}
                        {subtitle && <p className="mt-0.5 text-xs text-muted">{subtitle}</p>}
                    </div>
                    {actions}
                </header>
            )}
            <div className={flush ? '' : 'p-5'}>{children}</div>
        </section>
    );
}

export function PageHeader({ title, description, actions }: { title: string; description?: string; actions?: ReactNode }) {
    return (
        <div className="mb-6 flex flex-wrap items-start justify-between gap-3">
            <div className="min-w-0">
                <h1 className="t-page">{title}</h1>
                {description && <p className="mt-1.5 max-w-3xl text-sm text-muted">{description}</p>}
            </div>
            {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
        </div>
    );
}

/** A section heading inside a page (18px). */
export function SectionHeading({ children, actions }: { children: ReactNode; actions?: ReactNode }) {
    return (
        <div className="mb-3 flex items-center justify-between gap-3">
            <h2 className="t-section">{children}</h2>
            {actions}
        </div>
    );
}

/** Real number from the database, an icon, a label. Never a made-up trend. */
export function KpiCard({ label, value, icon, to, hint, testId }: { label: string; value: number | null | undefined; icon: string; to?: string; hint?: string; testId?: string }) {
    const { locale } = useApp();
    const body = (
        <>
            <div className="flex items-center justify-between gap-2">
                <p className="text-sm font-medium text-muted">{label}</p>
                <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-soft text-link" aria-hidden="true">
                    <Icon name={icon} size={16} />
                </span>
            </div>
            <p className="t-kpi tnum mt-2" data-testid={testId}>
                {value === null || value === undefined ? '…' : formatNumber(value, locale)}
            </p>
            {hint && <p className="mt-1 text-xs text-muted">{hint}</p>}
        </>
    );
    const cls = 'block min-w-0 rounded-xl border border-border bg-surface p-4 shadow-[var(--shadow)]';
    return to ? (
        <Link to={to} className={`${cls} transition-colors hover:border-border-strong`}>
            {body}
        </Link>
    ) : (
        <div className={cls}>{body}</div>
    );
}

/* ---------- Pagination (shared by every table) ---------- */

export function Pagination({ page, pages, from, to, total, onPage }: { page: number; pages: number; from: number; to: number; total: number; onPage: (p: number) => void }) {
    const { t, locale } = useApp();
    const n = (v: number) => formatNumber(v, locale);
    return (
        <nav aria-label={t('common.pagination')} className="flex flex-wrap items-center justify-between gap-2 border-t border-border px-4 py-3 text-xs text-muted">
            <span className="tnum">{t('common.showing', { from: n(from), to: n(to), total: n(total) })}</span>
            <div className="flex items-center gap-2">
                <Button variant="secondary" className="!h-8 !px-2.5" disabled={page <= 1} onClick={() => onPage(page - 1)} aria-label={t('common.previous')}>
                    <Icon name="chevronLeft" size={14} />
                    <span className="max-sm:sr-only">{t('common.previous')}</span>
                </Button>
                <span className="tnum" aria-current="page">{t('common.pageOf', { page: n(page), total: n(pages) })}</span>
                <Button variant="secondary" className="!h-8 !px-2.5" disabled={page >= pages} onClick={() => onPage(page + 1)} aria-label={t('common.next')}>
                    <span className="max-sm:sr-only">{t('common.next')}</span>
                    <Icon name="chevronRight" size={14} />
                </Button>
            </div>
        </nav>
    );
}
