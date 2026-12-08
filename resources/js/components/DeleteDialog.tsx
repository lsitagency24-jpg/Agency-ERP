import { api, ApiError } from '@/lib/api';
import type { MessageKey } from '@/i18n';
import { en } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { useEffect, useState } from 'react';
import { FormDialog } from './org';
import { Notice } from './States';
import { Button } from './ui';

export type DeleteTarget = { name: string; path: string };
type Usage = { table: string; count: number };

/**
 * Safe delete. The server only removes a record nothing else uses; otherwise it answers 409 `in_use`
 * with what blocks it, and this dialog shows that list and points to Archive instead.
 */
export function DeleteDialog({ target, onClose, onDeleted }: { target: DeleteTarget | null; onClose: () => void; onDeleted: () => void }) {
    const { t, toast } = useApp();
    const [busy, setBusy] = useState(false);
    const [usage, setUsage] = useState<Usage[] | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        setUsage(null);
        setError(null);
        setBusy(false);
    }, [target]);

    const run = async () => {
        if (!target) return;
        setBusy(true);
        setError(null);
        try {
            await api('DELETE', target.path);
            toast('success', t('del.done', { name: target.name }));
            onDeleted();
            onClose();
        } catch (e) {
            if (e instanceof ApiError && e.code === 'in_use') setUsage((e.data.usage as Usage[]) ?? []);
            else setError(e instanceof ApiError ? e.message : t('err.genericBody'));
        } finally {
            setBusy(false);
        }
    };

    const label = (table: string) => (`del.use.${table}` in en ? t(`del.use.${table}` as MessageKey) : table.replace(/_/g, ' '));

    return (
        <FormDialog
            open={!!target}
            title={t(usage ? 'del.blockedTitle' : 'del.title', { name: target?.name ?? '' })}
            onClose={onClose}
            footer={
                usage ? (
                    <Button onClick={onClose}>{t('common.close')}</Button>
                ) : (
                    <>
                        <Button variant="secondary" onClick={onClose}>{t('common.cancel')}</Button>
                        <Button variant="danger" loading={busy} onClick={() => void run()}>{t('del.confirm')}</Button>
                    </>
                )
            }
        >
            {usage ? (
                <>
                    <Notice tone="warning">{t('del.blockedBody')}</Notice>
                    {usage.length > 0 && (
                        <ul className="divide-y divide-border rounded-lg border border-border text-sm" aria-label={t('del.blockedBy')}>
                            {usage.map((u) => (
                                <li key={u.table} className="flex items-center justify-between gap-3 px-3.5 py-2.5">
                                    <span>{label(u.table)}</span>
                                    <span className="tnum font-semibold">{u.count}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                </>
            ) : (
                <>
                    <p className="text-sm">{t('del.body')}</p>
                    <Notice tone="danger">{t('del.warn')}</Notice>
                    {error && <Notice tone="danger">{error}</Notice>}
                </>
            )}
        </FormDialog>
    );
}
