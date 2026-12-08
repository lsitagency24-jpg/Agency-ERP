import type { ButtonHTMLAttributes, InputHTMLAttributes, ReactNode, SelectHTMLAttributes, TextareaHTMLAttributes } from 'react';
import { Icon } from './Icons';

type Variant = 'primary' | 'secondary' | 'danger' | 'ghost';

const variants: Record<Variant, string> = {
    primary: 'bg-primary text-primary-fg hover:bg-primary-hover',
    secondary: 'bg-surface text-fg border border-border hover:bg-surface-2',
    danger: 'bg-danger-solid text-white hover:opacity-90',
    ghost: 'text-fg hover:bg-surface-2',
};

export function Button({ variant = 'primary', className = '', loading, children, ...rest }: ButtonHTMLAttributes<HTMLButtonElement> & { variant?: Variant; loading?: boolean }) {
    return (
        <button
            {...rest}
            disabled={rest.disabled || loading}
            className={`inline-flex h-9 items-center justify-center gap-2 rounded-md px-3.5 text-sm font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-60 ${variants[variant]} ${className}`}
        >
            {children}
        </button>
    );
}

export function IconButton({ label, className = '', children, ...rest }: ButtonHTMLAttributes<HTMLButtonElement> & { label: string }) {
    return (
        <button
            type="button"
            aria-label={label}
            title={label}
            {...rest}
            className={`inline-flex h-9 w-9 items-center justify-center rounded-md text-fg hover:bg-surface-2 ${className}`}
        >
            {children}
        </button>
    );
}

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

export function TextInput({ invalid, className = '', ...rest }: InputHTMLAttributes<HTMLInputElement> & { invalid?: boolean }) {
    return (
        <input
            {...rest}
            aria-invalid={invalid || undefined}
            aria-describedby={invalid && rest.id ? `${rest.id}-error` : undefined}
            className={`h-10 w-full rounded-md border bg-surface px-3 text-sm text-fg placeholder:text-muted ${invalid ? 'border-danger-solid' : 'border-border'} ${className}`}
        />
    );
}

export function SelectInput({ invalid, className = '', children, ...rest }: SelectHTMLAttributes<HTMLSelectElement> & { invalid?: boolean }) {
    return (
        <select
            {...rest}
            aria-invalid={invalid || undefined}
            aria-describedby={invalid && rest.id ? `${rest.id}-error` : undefined}
            className={`h-10 w-full rounded-md border bg-surface px-2 text-sm text-fg ${invalid ? 'border-danger-solid' : 'border-border'} ${className}`}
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
            className={`min-h-20 w-full rounded-md border bg-surface px-3 py-2 text-sm text-fg placeholder:text-muted ${invalid ? 'border-danger-solid' : 'border-border'} ${className}`}
        />
    );
}

type Tone = 'neutral' | 'success' | 'warning' | 'danger' | 'primary';
const tones: Record<Tone, string> = {
    neutral: 'bg-surface-2 text-muted',
    success: 'bg-success-soft text-success-fg',
    warning: 'bg-warning-soft text-warning-fg',
    danger: 'bg-danger-soft text-danger-fg',
    primary: 'bg-surface-2 text-link',
};
const toneIcon: Record<Tone, string> = { neutral: 'info', success: 'check', warning: 'alert', danger: 'alert', primary: 'info' };

/** Status is never colour-only: every badge carries an icon and a text label. */
export function StatusBadge({ tone, children }: { tone: Tone; children: ReactNode }) {
    return (
        <span className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium ${tones[tone]}`}>
            <Icon name={toneIcon[tone]} size={12} />
            {children}
        </span>
    );
}

export function Card({ title, subtitle, actions, children, className = '' }: { title?: string; subtitle?: string; actions?: ReactNode; children: ReactNode; className?: string }) {
    return (
        <section className={`min-w-0 rounded-lg border border-border bg-surface shadow-[var(--shadow)] ${className}`}>
            {(title || actions) && (
                <header className="flex items-start justify-between gap-3 border-b border-border px-4 py-3">
                    <div>
                        {title && <h2 className="text-sm font-semibold">{title}</h2>}
                        {subtitle && <p className="mt-0.5 text-xs text-muted">{subtitle}</p>}
                    </div>
                    {actions}
                </header>
            )}
            <div className="p-4">{children}</div>
        </section>
    );
}

export function PageHeader({ title, description, actions }: { title: string; description?: string; actions?: ReactNode }) {
    return (
        <div className="mb-5 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 className="text-xl font-semibold tracking-tight">{title}</h1>
                {description && <p className="mt-1 max-w-3xl text-sm text-muted">{description}</p>}
            </div>
            {actions}
        </div>
    );
}
