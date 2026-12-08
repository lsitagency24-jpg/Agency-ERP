import { FAMILIES, type RegistryModule } from '@/components/ModuleChecklist';
import { ErrorState, Notice, TableSkeleton } from '@/components/States';
import { Card, PageHeader, StatusBadge } from '@/components/ui';
import { formatNumber, localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import type { MessageKey } from '@/i18n';

type Row = RegistryModule & { enabled_companies_count: number };

/** The registry: what exists, whether it really works yet, and how many companies switched it on. */
export default function ModulesPage() {
    const { t, locale } = useApp();
    const reg = useFetch<{ data: Row[]; meta: { companies_count: number } }>('/modules');
    return (
        <>
            <PageHeader title={t('modules.title')} description={t('modules.desc')} />
            <div className="mb-4"><Notice tone="info">{t('modules.plannedNote')}</Notice></div>
            {reg.loading && !reg.data ? <TableSkeleton cols={4} /> : reg.error || !reg.data ? <ErrorState onRetry={reg.reload} /> : (
                <div className="space-y-5">
                    {FAMILIES.map((family) => {
                        const rows = reg.data!.data.filter((m) => m.family === family);
                        if (!rows.length) return null;
                        return (
                            <Card key={family} title={t(`family.${family}` as MessageKey)}>
                                <div className="overflow-x-auto">
                                    <table className="w-full min-w-[30rem] text-sm">
                                        <caption className="sr-only">{t(`family.${family}` as MessageKey)}</caption>
                                        <thead><tr className="border-b border-border text-left text-xs uppercase tracking-wide text-muted">
                                            <th scope="col" className="px-3 py-2 font-medium">{t('org.col.name')}</th><th scope="col" className="px-3 py-2 font-medium">{t('modules.col.state')}</th><th scope="col" className="px-3 py-2 font-medium">{t('modules.col.enabled')}</th>
                                        </tr></thead>
                                        <tbody>
                                            {rows.map((m) => (
                                                <tr key={m.key} className="border-b border-border last:border-0">
                                                    <td className="px-3 py-2">{localName(m, locale)} <code className="ml-1 text-xs text-muted">{m.key}</code></td>
                                                    <td className="px-3 py-2">{m.status === 'implemented' ? <StatusBadge tone="success">{t('modules.implemented')}</StatusBadge> : <StatusBadge tone="neutral">{t('common.planned')}{m.phase ? ` · ${t('common.phase', { n: m.phase })}` : ''}</StatusBadge>}{m.is_core && m.status === 'implemented' && <span className="ml-2 text-xs text-muted">{t('modules.essential')}</span>}</td>
                                                    <td className="tnum px-3 py-2">{t('modules.enabledOf', { n: formatNumber(m.enabled_companies_count, locale), total: formatNumber(reg.data!.meta.companies_count, locale) })}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </Card>
                        );
                    })}
                </div>
            )}
        </>
    );
}
