import { DataTable } from '@/components/DataTable';
import { EmptyState, ErrorState, Notice, TableSkeleton } from '@/components/States';
import { Button, Card, PageHeader, StatusBadge } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { formatDateTime } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { Link } from 'react-router-dom';
import type { MessageKey } from '@/i18n';

type S = { ref: string; ip_address: string | null; device: string; last_activity_at: string; is_current: boolean };
type E = { event: string; ip_address: string | null; user_agent: string | null; at: string };

/** Your own sessions and sign-ins. Other people's sessions are managed on their profile (permission required). */
export default function SessionsPage() {
    const { t, locale, can, toast } = useApp();
    const sessions = useFetch<{ data: S[]; supported: boolean }>('/me/sessions');
    const history = useFetch<{ data: E[] }>('/me/login-history');
    const act = async (fn: () => Promise<unknown>, done: MessageKey) => {
        try { await fn(); toast('success', t(done)); sessions.reload(); history.reload(); } catch (e) { toast('error', e instanceof ApiError ? e.message : t('err.genericBody')); }
    };
    return (
        <>
            <PageHeader title={t('sess.title')} description={t('sess.desc')} />
            <div className="space-y-5">
                <Card title={t('sess.mine')} actions={(sessions.data?.data.length ?? 0) > 1 ? <Button variant="secondary" onClick={() => void act(() => api('POST', '/me/sessions/revoke-others'), 'sess.revokedOthers')}>{t('sess.revokeOthers')}</Button> : undefined}>
                    {sessions.loading && !sessions.data ? <TableSkeleton cols={4} /> : sessions.error ? <ErrorState onRetry={sessions.reload} /> : sessions.data && !sessions.data.supported ? <Notice tone="info">{t('prof.sessionsUnsupported')}</Notice> : !sessions.data || sessions.data.data.length === 0 ? <EmptyState title={t('prof.noSessions')} icon="lock" /> : (
                        <DataTable caption={t('sess.mine')} rows={sessions.data.data} rowKey={(r) => r.ref} pageSize={Number.MAX_SAFE_INTEGER} columns={[
                            { key: 'd', header: t('prof.device'), render: (r) => <span>{r.device} {r.is_current && <StatusBadge tone="success">{t('sess.current')}</StatusBadge>}</span> },
                            { key: 'i', header: 'IP', render: (r) => r.ip_address ?? '—' },
                            { key: 'l', header: t('sess.lastActive'), render: (r) => formatDateTime(r.last_activity_at, locale) },
                            { key: 'a', header: t('org.col.actions'), render: (r) => (r.is_current ? null : <Button variant="secondary" onClick={() => void act(() => api('DELETE', `/me/sessions/${r.ref}`), 'prof.sessionRevoked')}>{t('prof.revoke')}</Button>) },
                        ]} />
                    )}
                    <p className="mt-3 text-xs text-muted">{t('sess.privacy')}</p>
                </Card>
                <Card title={t('sess.history')}>
                    {history.loading && !history.data ? <TableSkeleton cols={3} /> : history.error ? <ErrorState onRetry={history.reload} /> : !history.data || history.data.data.length === 0 ? <EmptyState title={t('prof.noLogins')} icon="log" /> : (
                        <DataTable caption={t('sess.history')} rows={history.data.data} rowKey={(r) => r.at + r.event} pageSize={10} columns={[
                            { key: 'e', header: t('prof.event'), render: (r) => <StatusBadge tone={r.event === 'failed' ? 'danger' : 'neutral'}>{t(`ev.${r.event}` as MessageKey)}</StatusBadge> },
                            { key: 'i', header: 'IP', render: (r) => r.ip_address ?? '—' },
                            { key: 't', header: t('prof.when'), render: (r) => formatDateTime(r.at, locale) },
                        ]} />
                    )}
                </Card>
                {can('identity.session.view') && <Notice tone="info">{t('sess.others')} <Link className="font-medium underline" to="/users">{t('nav.user_management')}</Link></Notice>}
            </div>
        </>
    );
}
