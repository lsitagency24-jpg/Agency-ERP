import { Notice } from '@/components/States';
import { Button, Field, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { useApp } from '@/state/AppContext';
import { useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { AuthLayout } from './AuthLayout';

export default function ForgotPasswordPage() {
    const { t } = useApp();
    const [email, setEmail] = useState('');
    const [busy, setBusy] = useState(false);
    const [state, setState] = useState<'idle' | 'sent' | 'no_mail' | 'error'>('idle');
    const [touched, setTouched] = useState(false);

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        setTouched(true);
        if (!email.trim()) return;
        setBusy(true);
        try {
            await api('POST', '/auth/forgot-password', { email: email.trim() });
            setState('sent');
        } catch (err) {
            setState(err instanceof ApiError && err.code === 'mail_not_configured' ? 'no_mail' : 'error');
        } finally {
            setBusy(false);
        }
    };

    return (
        <AuthLayout title={t('auth.forgotTitle')}>
            <form onSubmit={submit} noValidate className="space-y-4">
                <p className="text-sm text-muted">{t('auth.forgotBody')}</p>
                {state === 'sent' && <div role="status"><Notice tone="success">{t('auth.linkSent')}</Notice></div>}
                {state === 'no_mail' && <div role="alert"><Notice tone="warning">{t('auth.mailNotConfigured')}</Notice></div>}
                {state === 'error' && <div role="alert"><Notice tone="danger">{t('err.genericBody')}</Notice></div>}
                <Field label="Email" id="email" error={touched && !email.trim() ? t('err.fieldRequired') : undefined}>
                    <TextInput id="email" type="email" autoComplete="email" value={email} onChange={(e) => setEmail(e.target.value)} invalid={touched && !email.trim()} />
                </Field>
                <Button type="submit" loading={busy} className="w-full">{t('auth.sendLink')}</Button>
                <Link to="/login" className="block text-center text-sm text-link underline">{t('auth.backToLogin')}</Link>
            </form>
        </AuthLayout>
    );
}
