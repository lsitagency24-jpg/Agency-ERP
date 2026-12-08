import { useApp } from '@/state/AppContext';
import { useEffect, useRef } from 'react';
import { Button } from './ui';

/** Native <dialog>: focus is trapped, Escape closes it, and focus returns to the trigger. */
export function ConfirmDialog({ open, title, body, confirmLabel, danger = false, busy = false, onConfirm, onCancel }: {
    open: boolean;
    title: string;
    body: string;
    confirmLabel: string;
    danger?: boolean;
    busy?: boolean;
    onConfirm: () => void;
    onCancel: () => void;
}) {
    const { t } = useApp();
    const ref = useRef<HTMLDialogElement>(null);

    useEffect(() => {
        const dialog = ref.current;
        if (!dialog) return;
        if (open && !dialog.open) dialog.showModal();
        if (!open && dialog.open) dialog.close();
    }, [open]);

    return (
        <dialog
            ref={ref}
            aria-labelledby="confirm-title"
            aria-describedby="confirm-body"
            onCancel={(e) => {
                e.preventDefault();
                onCancel();
            }}
            className="m-auto w-[min(92vw,26rem)] rounded-xl border border-border bg-surface p-0 text-fg shadow-[var(--shadow-pop)]"
        >
            <div className="space-y-2 p-5">
                <h2 id="confirm-title" className="text-base font-semibold">
                    {title}
                </h2>
                <p id="confirm-body" className="text-sm text-muted">
                    {body}
                </p>
            </div>
            <div className="flex justify-end gap-2 border-t border-border px-5 py-3">
                <Button variant="secondary" onClick={onCancel}>
                    {t('common.cancel')}
                </Button>
                <Button variant={danger ? 'danger' : 'primary'} loading={busy} onClick={onConfirm}>
                    {confirmLabel}
                </Button>
            </div>
        </dialog>
    );
}
