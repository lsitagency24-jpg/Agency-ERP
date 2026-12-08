import { ErrorState, TableSkeleton } from '@/components/States';
import { Card, PageHeader, StatusBadge } from '@/components/ui';
import { formatMoneyMinor } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { en, type MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';

type Resp = {
    settings: { key: string; value: Record<string, unknown> }[];
    modules: { key: string; name: string; name_bn: string | null; is_core: boolean; status: 'implemented' | 'planned'; phase: number | null }[];
    environment: { app_env: string; debug: boolean; timezone_business: string; timezone_storage: string; mail_configured: boolean; session_driver: string; two_factor: string };
};

const has = (k: string): k is MessageKey => k in en;

export default function SettingsPage() {
    const { t, locale } = useApp();
    const { data, error, loading, reload } = useFetch<Resp>('/settings');

    const show = (v: Record<string, unknown>): string => {
        if ('amount_minor' in v) {
            return v.amount_minor === null || v.amount_minor === undefined ? t('settings.notSet') : formatMoneyMinor(Number(v.amount_minor), String(v.currency ?? 'BDT'), locale);
        }
        if (Array.isArray(v.codes)) return (v.codes as string[]).join(', ');
        if (typeof v.code === 'string') return v.code;
        if (typeof v.name === 'string') return v.name;
        return t('settings.notSet');
    };

    return (
        <>
            <PageHeader title={t('settings.title')} description={t('settings.desc')} />
            {loading && !data ? <Card><TableSkeleton cols={2} /></Card> : error || !data ? <Card><ErrorState onRetry={reload} /></Card> : (
                <div className="space-y-5">
                    <Card title={t('settings.values')}>
                        <dl className="divide-y divide-border">
                            {data.settings.map((s) => (
                                <div key={s.key} className="flex flex-wrap justify-between gap-2 py-2 text-sm">
                                    <dt>{has(`settings.key.${s.key}`) ? t(`settings.key.${s.key}` as MessageKey) : s.key}</dt>
                                    <dd className="tnum font-medium">{show(s.value)}</dd>
                                </div>
                            ))}
                        </dl>
                    </Card>
                    <Card title={t('settings.environment')}>
                        <dl className="divide-y divide-border text-sm">
                            {[
                                ['app_env', data.environment.app_env],
                                ['debug', data.environment.debug ? t('common.yes') : t('common.no')],
                                ['timezone_business', data.environment.timezone_business],
                                ['timezone_storage', data.environment.timezone_storage],
                                ['mail_configured', data.environment.mail_configured ? t('common.yes') : t('common.notConfigured')],
                                ['session_driver', data.environment.session_driver],
                                ['two_factor', t('common.notConfigured')],
                            ].map(([k, v]) => (
                                <div key={k} className="flex flex-wrap justify-between gap-2 py-2">
                                    <dt>{t(`settings.env.${k}` as MessageKey)}</dt>
                                    <dd className="font-medium">{v}</dd>
                                </div>
                            ))}
                        </dl>
                    </Card>
                    <Card title={t('settings.modules')}>
                        <ul className="divide-y divide-border">
                            {data.modules.map((m) => (
                                <li key={m.key} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                                    <span>{has(`module.${m.key}`) ? t(`module.${m.key}` as MessageKey) : locale === 'bn' && m.name_bn ? m.name_bn : m.name}</span>
                                    <span className="flex items-center gap-2">
                                        {m.is_core && <StatusBadge tone="primary">{t('settings.core')}</StatusBadge>}
                                        {m.status === 'implemented' ? <StatusBadge tone="success">{t('settings.implemented')}</StatusBadge> : <StatusBadge tone="neutral">{t('common.planned')}{m.phase ? ` · ${t('common.phase', { n: m.phase })}` : ''}</StatusBadge>}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </Card>
                </div>
            )}
        </>
    );
}
