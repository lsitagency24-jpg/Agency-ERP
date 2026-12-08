import { Icon } from '@/components/Icons';
import { Notice } from '@/components/States';
import { Button, Field, TextInput } from '@/components/ui';
import { ApiError } from '@/lib/api';
import { useApp } from '@/state/AppContext';
import { useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { AuthLayout } from './AuthLayout';

export default function LoginPage() {
    const { t, login } = useApp();
    const [id, setId] = useState('');
    const [pw, setPw] = useState('');
    const [remember, setRemember] = useState(false);
    const [show, setShow] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [touched, setTouched] = useState(false);

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        setTouched(true);
        setError(null);
        if (!id.trim() || !pw) return;
        setBusy(true);
        try {
            await login(id.trim(), pw, remember);
        } catch (err) {
            if (err instanceof ApiError && err.status === 429) {
                setError(t('auth.throttled', { seconds: Number(err.data.retry_after ?? 60) }));
            } else if (err instanceof ApiError && err.status === 0) {
                setError(t('auth.networkError'));
            } else if (err instanceof ApiError && (err.status === 401 || err.status === 422)) {
                setError(t('auth.invalid'));
            } else {
                setError(t('err.genericBody'));
            }
            setPw('');
        } finally {
            setBusy(false);
        }
    };

    return (
        <AuthLayout title={t('auth.welcome')}>
            <form onSubmit={submit} noValidate className="space-y-4">
                {error && (
                    <div role="alert">
                        <Notice tone="danger">{error}</Notice>
                    </div>
                )}
                <Field label={t('auth.login')} id="login" error={touched && !id.trim() ? t('err.fieldRequired') : undefined}>
                    <TextInput id="login" name="login" autoComplete="username" autoFocus value={id} onChange={(e) => setId(e.target.value)} invalid={touched && !id.trim()} />
                </Field>
                <Field label={t('auth.password')} id="password" error={touched && !pw ? t('err.fieldRequired') : undefined}>
                    <div className="relative">
                        <TextInput id="password" name="password" type={show ? 'text' : 'password'} autoComplete="current-password" value={pw} onChange={(e) => setPw(e.target.value)} invalid={touched && !pw} className="pr-10" />
                        <button type="button" onClick={() => setShow((s) => !s)} aria-label={show ? t('auth.hidePassword') : t('auth.showPassword')} aria-pressed={show} className="absolute right-1 top-1 flex h-8 w-8 items-center justify-center rounded-lg text-muted hover:bg-surface-2">
                            <Icon name={show ? 'eyeOff' : 'eye'} />
                        </button>
                    </div>
                </Field>
                <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={remember} onChange={(e) => setRemember(e.target.checked)} className="h-4 w-4" />
                    {t('auth.remember')}
                </label>
                <Button type="submit" loading={busy} className="w-full">
                    {busy ? t('auth.signingIn') : t('auth.signIn')}
                </Button>
                <div className="flex items-center justify-between text-sm">
                    <Link to="/forgot-password" className="text-link underline">
                        {t('auth.forgot')}
                    </Link>
                </div>
                <p className="text-xs text-muted">{t('auth.noRegistration')}</p>
            </form>
        </AuthLayout>
    );
}
