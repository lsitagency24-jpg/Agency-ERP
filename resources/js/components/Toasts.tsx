import { useApp } from '@/state/AppContext';
import { Icon } from './Icons';

export function Toasts() {
    const { toasts, dismissToast, t } = useApp();
    const tone = { success: 'bg-success-soft text-success-fg', error: 'bg-danger-soft text-danger-fg', info: 'bg-surface text-fg' } as const;
    return (
        <div className="pointer-events-none fixed bottom-4 right-4 z-50 flex w-[min(92vw,22rem)] flex-col gap-2" role="region" aria-live="polite" aria-label="Notifications">
            {toasts.map((x) => (
                <div key={x.id} className={`pointer-events-auto flex items-start gap-2 rounded-xl border border-border px-3 py-2.5 text-sm shadow-[var(--shadow-pop)] ${tone[x.kind]}`}>
                    <Icon name={x.kind === 'success' ? 'check' : x.kind === 'error' ? 'alert' : 'info'} size={16} className="mt-0.5 shrink-0" />
                    <span className="flex-1">{x.text}</span>
                    <button type="button" aria-label={t('common.close')} onClick={() => dismissToast(x.id)} className="rounded p-0.5 hover:opacity-70">
                        <Icon name="close" size={14} />
                    </button>
                </div>
            ))}
        </div>
    );
}
