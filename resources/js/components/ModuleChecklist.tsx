import { localName } from '@/lib/format';
import { useApp } from '@/state/AppContext';
import type { MessageKey } from '@/i18n';
import { StatusBadge } from './ui';

export type RegistryModule = { key: string; name: string; name_bn: string | null; family: string | null; status: 'implemented' | 'planned'; is_core: boolean; phase?: number | null };

export const FAMILIES = ['system', 'common', 'education', 'agency', 'driving', 'land'] as const;

/** Checklist grouped by family. Core implemented modules are always on; planned ones are labelled "Planned". */
export function ModuleChecklist({ modules, selected, onToggle, disabled = false, idPrefix = 'mod' }: {
    modules: RegistryModule[];
    selected: Set<string>;
    onToggle: (key: string, on: boolean) => void;
    disabled?: boolean;
    idPrefix?: string;
}) {
    const { t, locale } = useApp();
    return (
        <div className="space-y-2">
            {FAMILIES.map((family) => {
                const rows = modules.filter((m) => m.family === family);
                if (rows.length === 0) return null;
                const on = rows.filter((m) => selected.has(m.key) || (m.is_core && m.status === 'implemented')).length;
                return (
                    <details key={family} open={family !== 'system'} className="rounded-md border border-border">
                        <summary className="flex cursor-pointer items-center justify-between gap-2 px-3 py-2 text-sm font-medium">
                            <span>{t(`family.${family}` as MessageKey)}</span>
                            <span className="tnum text-xs text-muted">{on}/{rows.length}</span>
                        </summary>
                        <ul className="grid gap-1 border-t border-border p-2 sm:grid-cols-2">
                            {rows.map((m) => {
                                const locked = m.is_core && m.status === 'implemented';
                                const id = `${idPrefix}-${m.key}`;
                                return (
                                    <li key={m.key} className="flex items-center gap-2 rounded px-2 py-1.5 hover:bg-surface-2">
                                        <input
                                            id={id}
                                            type="checkbox"
                                            checked={locked || selected.has(m.key)}
                                            disabled={disabled || locked}
                                            onChange={(e) => onToggle(m.key, e.target.checked)}
                                            className="h-4 w-4"
                                        />
                                        <label htmlFor={id} className="min-w-0 flex-1 truncate text-sm">{localName(m, locale)}</label>
                                        {locked ? (
                                            <StatusBadge tone="primary">{t('modules.essential')}</StatusBadge>
                                        ) : m.status === 'planned' ? (
                                            <StatusBadge tone="neutral">{t('common.planned')}</StatusBadge>
                                        ) : (
                                            <StatusBadge tone="success">{t('modules.implemented')}</StatusBadge>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    </details>
                );
            })}
        </div>
    );
}
