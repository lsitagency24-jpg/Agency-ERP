import { EmptyState } from '@/components/States';
import { Card } from '@/components/ui';
import { useApp } from '@/state/AppContext';
import { Link } from 'react-router-dom';

export function NotFoundPage() {
    const { t, me } = useApp();
    return (
        <Card>
            <EmptyState title={t('err.notFound')} body={t('err.notFoundBody')} icon="alert" />
            {me?.home_path && <p className="pb-4 text-center text-sm"><Link className="text-link underline" to={me.home_path}>{t('err.goHome')}</Link></p>}
        </Card>
    );
}

export function NoAccessPage() {
    const { t } = useApp();
    return (
        <Card>
            <EmptyState title={t('err.noAccess')} body={t('err.noAccessBody')} icon="lock" />
        </Card>
    );
}
