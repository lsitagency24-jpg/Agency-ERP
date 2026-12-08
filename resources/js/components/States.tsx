import { useApp } from '@/state/AppContext';
import type { ReactNode } from 'react';
import { Icon } from './Icons';
import { Button } from './ui';

export function Skeleton({ className = '' }: { className?: string }) {
    return <div className={`skeleton ${className}`} aria-hidden="true" />;
}

export function TableSkeleton({ rows = 5, cols = 4 }: { rows?: number; cols?: number }) {
    const { t } = useApp();
    return (
        <div role="status" aria-live="polite" className="space-y-2 p-4">
            <span className="sr-only">{t('common.loading')}</span>
            {Array.from({ length: rows }).map((_, r) => (
                <div key={r} className="grid gap-3" style={{ gridTemplateColumns: `repeat(${cols}, minmax(0, 1fr))` }}>
                    {Array.from({ length: cols }).map((__, c) => (
                        <Skeleton key={c} className="h-6" />
                    ))}
                </div>
            ))}
        </div>
    );
}

export function EmptyState({ title, body, icon = 'info' }: { title: string; body?: string; icon?: string }) {
    return (
        <div className="flex flex-col items-center gap-2 px-6 py-10 text-center">
            <span className="rounded-full bg-primary-soft p-3 text-link">
                <Icon name={icon} size={22} />
            </span>
            <p className="text-sm font-medium">{title}</p>
            {body && <p className="max-w-md text-sm text-muted">{body}</p>}
        </div>
    );
}

export function ErrorState({ onRetry, title, body }: { onRetry?: () => void; title?: string; body?: string }) {
    const { t } = useApp();
    return (
        <div role="alert" className="flex flex-col items-center gap-2 px-6 py-10 text-center">
            <span className="rounded-full bg-danger-soft p-3 text-danger-fg">
                <Icon name="alert" size={22} />
            </span>
            <p className="text-sm font-medium">{title ?? t('err.generic')}</p>
            <p className="max-w-md text-sm text-muted">{body ?? t('err.genericBody')}</p>
            {onRetry && (
                <Button variant="secondary" onClick={onRetry}>
                    {t('common.retry')}
                </Button>
            )}
        </div>
    );
}

export function Notice({ tone, children }: { tone: 'info' | 'warning' | 'danger' | 'success'; children: ReactNode }) {
    const styles = {
        info: 'bg-info-soft text-info-fg',
        warning: 'bg-warning-soft text-warning-fg',
        danger: 'bg-danger-soft text-danger-fg',
        success: 'bg-success-soft text-success-fg',
    } as const;
    return (
        <div role={tone === 'danger' ? 'alert' : 'status'} className={`flex items-start gap-2 rounded-lg px-3.5 py-3 text-sm ${styles[tone]}`}>
            <Icon name={tone === 'success' ? 'check' : tone === 'info' ? 'info' : 'alert'} size={16} className="mt-0.5 shrink-0" />
            <div>{children}</div>
        </div>
    );
}
