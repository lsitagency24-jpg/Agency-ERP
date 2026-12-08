import { useEffect, useRef, useState, type ReactNode } from 'react';

/** Small accessible dropdown: Escape and outside click close it. */
export function Menu({ label, trigger, children }: { label: string; trigger: ReactNode; children: (close: () => void) => ReactNode }) {
    const [open, setOpen] = useState(false);
    const root = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!open) return;
        const onDown = (e: MouseEvent) => {
            if (!root.current?.contains(e.target as Node)) setOpen(false);
        };
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') setOpen(false);
        };
        document.addEventListener('mousedown', onDown);
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('mousedown', onDown);
            document.removeEventListener('keydown', onKey);
        };
    }, [open]);

    return (
        <div ref={root} className="relative">
            <button
                type="button"
                aria-label={label}
                aria-haspopup="menu"
                aria-expanded={open}
                onClick={() => setOpen((o) => !o)}
                className="flex h-9 items-center gap-2 rounded-md px-2 hover:bg-surface-2"
            >
                {trigger}
            </button>
            {open && (
                <div role="menu" className="absolute right-0 z-40 mt-1 w-64 rounded-lg border border-border bg-surface p-1 shadow-lg">
                    {children(() => setOpen(false))}
                </div>
            )}
        </div>
    );
}

export function MenuItem({ children, onClick, danger = false }: { children: ReactNode; onClick: () => void; danger?: boolean }) {
    return (
        <button
            role="menuitem"
            type="button"
            onClick={onClick}
            className={`flex w-full items-center gap-2 rounded-md px-3 py-2 text-left text-sm hover:bg-surface-2 ${danger ? 'text-danger-fg' : ''}`}
        >
            {children}
        </button>
    );
}
