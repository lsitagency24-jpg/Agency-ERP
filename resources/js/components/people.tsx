import { Notice } from '@/components/States';
import { Button, StatusBadge } from '@/components/ui';
import { FormDialog } from '@/components/org';
import { localName } from '@/lib/format';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import type { MessageKey } from '@/i18n';

export type Ref = { id: string; code?: string; name: string; name_bn: string | null };
export type RoleAssignment = {
    id: string;
    role: { key: string; name: string; name_bn: string | null; is_protected: boolean };
    scope: 'group' | 'company' | 'branch';
    company: Ref | null;
    branch: Ref | null;
    granted_at: string | null;
};
export type PersonRow = {
    id: string; name: string; name_bn: string | null; username: string; email: string | null; phone: string | null;
    status: 'active' | 'suspended' | 'archived'; must_change_password: boolean;
    home_company: Ref | null; roles: RoleAssignment[]; last_login_at: string | null; last_activity_at: string | null; created_at: string | null;
    address?: string | null; status_reason?: string | null; suspended_at?: string | null; password_changed_at?: string | null;
};
export type RoleRow = {
    id: string; key: string; name: string; name_bn: string | null; description: string | null; is_system: boolean; is_protected: boolean;
    status: 'active' | 'archived'; scope_limit: 'branch' | 'company' | 'group'; permission_count: number | null; user_count: number | null; permissions?: string[];
};
export type PermissionRow = { key: string; group: string; name: string; is_sensitive: boolean; status: 'implemented' | 'planned' };

export function UserStatusBadge({ status }: { status: string }) {
    const { t } = useApp();
    const tone = status === 'active' ? 'success' : status === 'suspended' ? 'warning' : 'neutral';
    return <StatusBadge tone={tone}>{t(`user.status.${status}` as MessageKey)}</StatusBadge>;
}

/** "Role · Scope" chips. Only names; never ids. */
export function RoleChips({ roles }: { roles: RoleAssignment[] }) {
    const { locale, t } = useApp();
    if (!roles.length) return <span className="text-muted">—</span>;
    return (
        <ul className="flex flex-wrap gap-1">
            {roles.map((r) => (
                <li key={r.id}>
                    <StatusBadge tone="neutral">
                        {localName(r.role, locale)}
                        <span className="ml-1 text-muted">· {r.branch ? localName(r.branch, locale) : r.company ? localName(r.company, locale) : t('user.scope.group')}</span>
                    </StatusBadge>
                </li>
            ))}
        </ul>
    );
}

/** The new password is shown exactly once; it is not stored in the browser beyond this dialog. */
export function PasswordRevealDialog({ password, username, onClose }: { password: string | null; username?: string; onClose: () => void }) {
    const { t, toast } = useApp();
    const [shown, setShown] = useState(false);
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(password ?? '');
            toast('success', t('user.pw.copied'));
        } catch {
            toast('error', t('err.genericBody'));
        }
    };
    return (
        <FormDialog open={password !== null} title={t('user.pw.title')} onClose={() => { setShown(false); onClose(); }}
            footer={<Button onClick={() => { setShown(false); onClose(); }}>{t('user.pw.done')}</Button>}>
            <Notice tone="warning">{t('user.pw.once')}</Notice>
            {username && <p className="text-sm"><span className="text-muted">{t('user.username')}: </span><code>{username}</code></p>}
            <div className="flex items-center gap-2">
                <code data-testid="initial-password" className="flex-1 break-all rounded-md border border-border bg-surface-2 px-3 py-2 text-base tracking-wide">{shown ? password : '••••••••••••••••'}</code>
                <Button variant="secondary" onClick={() => setShown((s) => !s)}>{shown ? t('auth.hidePassword') : t('auth.showPassword')}</Button>
                <Button variant="secondary" onClick={() => void copy()}>{t('user.pw.copy')}</Button>
            </div>
            <p className="text-xs text-muted">{t('user.pw.noEmail')}</p>
        </FormDialog>
    );
}
