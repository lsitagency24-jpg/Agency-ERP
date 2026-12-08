import { Notice } from '@/components/States';
import { Button, Card, Field, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { useApp } from '@/state/AppContext';
import { useState, type FormEvent } from 'react';

/** Shown instead of the app while the account has a temporary password. */
export default function ForcePasswordPage() {
    const { t, refresh, toast } = useApp();
    const [cur, setCur] = useState('');
    const [pw, setPw] = useState('');
    const [pw2, setPw2] = useState('');
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const submit = async (e: FormEvent) => {
        e.preventDefault();
        if (!cur || !pw) { setErr(t('err.fieldRequired')); return; }
        if (pw !== pw2) { setErr(t('err.passwordMismatch')); return; }
        setBusy(true); setErr('');
        try {
            await api('POST', '/auth/change-password', { current_password: cur, password: pw, password_confirmation: pw2 });
            toast('success', t('account.passwordChanged'));
            await refresh();
        } catch (x) {
            setErr(x instanceof ApiError ? (x.status === 422 && x.code === 'error' ? Object.values(x.fieldErrors)[0]?.[0] ?? t('auth.passwordRules') : x.message) : t('err.genericBody'));
        } finally { setBusy(false); }
    };
    return (
        <main className="mx-auto flex min-h-screen max-w-md items-center px-4">
            <Card title={t('force.title')} className="w-full">
                <form onSubmit={submit} noValidate className="space-y-4">
                    <Notice tone="warning">{t('force.body')}</Notice>
                    {err && <div role="alert"><Notice tone="danger">{err}</Notice></div>}
                    <Field label={t('force.temp')} id="fp-cur"><TextInput id="fp-cur" type="password" autoComplete="current-password" value={cur} onChange={(e) => setCur(e.target.value)} /></Field>
                    <Field label={t('auth.newPassword')} id="fp-new" hint={t('auth.passwordRules')}><TextInput id="fp-new" type="password" autoComplete="new-password" value={pw} onChange={(e) => setPw(e.target.value)} /></Field>
                    <Field label={t('auth.confirmPassword')} id="fp-new2"><TextInput id="fp-new2" type="password" autoComplete="new-password" value={pw2} onChange={(e) => setPw2(e.target.value)} /></Field>
                    <Button type="submit" loading={busy}>{t('force.cta')}</Button>
                </form>
            </Card>
        </main>
    );
}
