import { Notice } from '@/components/States';
import { Button, Field, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { useApp } from '@/state/AppContext';
import { useState, type FormEvent } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { AuthLayout } from './AuthLayout';

export default function ResetPasswordPage() {
    const { t } = useApp();
    const { token = '' } = useParams();
    const [params] = useSearchParams();
    const email = params.get('email') ?? '';
    const [pw, setPw] = useState('');
    const [confirm, setConfirm] = useState('');
    const [busy, setBusy] = useState(false);
    const [done, setDone] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [fieldError, setFieldError] = useState<string | null>(null);

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        setError(null);
        setFieldError(null);
        if (!pw) return setFieldError(t('err.fieldRequired'));
        if (pw !== confirm) return setFieldError(t('err.passwordMismatch'));
        setBusy(true);
        try {
            await api('POST', '/auth/reset-password', { token, email, password: pw, password_confirmation: confirm });
            setDone(true);
        } catch (err) {
            if (err instanceof ApiError && err.code === 'invalid_token') setError(t('auth.resetInvalid'));
            else if (err instanceof ApiError && err.status === 422) setFieldError(Object.values(err.fieldErrors)[0]?.[0] ?? t('auth.passwordRules'));
            else setError(t('err.genericBody'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <AuthLayout title={t('auth.resetTitle')}>
            {done ? (
                <div className="space-y-4">
                    <div role="status"><Notice tone="success">{t('auth.resetDone')}</Notice></div>
                    <Link to="/login" className="block text-center text-sm text-link underline">{t('auth.backToLogin')}</Link>
                </div>
            ) : (
                <form onSubmit={submit} noValidate className="space-y-4">
                    {error && <div role="alert"><Notice tone="danger">{error}</Notice></div>}
                    <Field label={t('auth.newPassword')} id="pw" hint={t('auth.passwordRules')} error={fieldError ?? undefined}>
                        <TextInput id="pw" type="password" autoComplete="new-password" value={pw} onChange={(e) => setPw(e.target.value)} invalid={!!fieldError} />
                    </Field>
                    <Field label={t('auth.confirmPassword')} id="pw2">
                        <TextInput id="pw2" type="password" autoComplete="new-password" value={confirm} onChange={(e) => setConfirm(e.target.value)} />
                    </Field>
                    <Button type="submit" loading={busy} className="w-full">{t('common.save')}</Button>
                    <Link to="/login" className="block text-center text-sm text-link underline">{t('auth.backToLogin')}</Link>
                </form>
            )}
        </AuthLayout>
    );
}
