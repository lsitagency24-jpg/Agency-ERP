import { Notice } from '@/components/States';
import { Button, Card, Field, PageHeader, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { useApp } from '@/state/AppContext';
import { useState, type FormEvent } from 'react';

export default function AccountPage() {
    const { t, me, locale, theme, setLocale, setTheme, toast } = useApp();
    const [cur, setCur] = useState('');
    const [pw, setPw] = useState('');
    const [pw2, setPw2] = useState('');
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState<{ cur?: string; pw?: string; general?: string }>({});

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        const next: typeof err = {};
        if (!cur) next.cur = t('err.fieldRequired');
        if (!pw) next.pw = t('err.fieldRequired');
        else if (pw !== pw2) next.pw = t('err.passwordMismatch');
        setErr(next);
        if (Object.keys(next).length) return;
        setBusy(true);
        try {
            await api('POST', '/auth/change-password', { current_password: cur, password: pw, password_confirmation: pw2 });
            toast('success', t('account.passwordChanged'));
            setCur(''); setPw(''); setPw2('');
        } catch (e2) {
            if (e2 instanceof ApiError && e2.code === 'invalid_credentials') setErr({ cur: e2.message });
            else if (e2 instanceof ApiError && e2.status === 422) setErr({ pw: Object.values(e2.fieldErrors)[0]?.[0] ?? t('auth.passwordRules') });
            else setErr({ general: t('err.genericBody') });
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <PageHeader title={t('account.title')} />
            <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
                <Card title={t('account.profile')}>
                    <dl className="space-y-2 text-sm">
                        <div className="flex justify-between gap-2"><dt className="text-muted">Name</dt><dd className="font-medium">{me?.user.name}</dd></div>
                        <div className="flex justify-between gap-2"><dt className="text-muted">Email</dt><dd className="font-medium">{me?.user.email}</dd></div>
                        <div className="flex justify-between gap-2"><dt className="text-muted">{t('account.roles')}</dt><dd className="font-medium">{me?.roles.map((r) => (locale === 'bn' && r.name_bn ? r.name_bn : r.name)).join(', ')}</dd></div>
                    </dl>
                </Card>
                <Card title={t('account.preferences')}>
                    <div className="space-y-4 text-sm">
                        <fieldset>
                            <legend className="mb-1 font-medium">{t('account.theme')}</legend>
                            <div className="flex gap-2">
                                <Button variant={theme === 'light' ? 'primary' : 'secondary'} aria-pressed={theme === 'light'} onClick={() => setTheme('light')}>{t('account.themeLight')}</Button>
                                <Button variant={theme === 'dark' ? 'primary' : 'secondary'} aria-pressed={theme === 'dark'} onClick={() => setTheme('dark')}>{t('account.themeDark')}</Button>
                            </div>
                        </fieldset>
                        <fieldset>
                            <legend className="mb-1 font-medium">{t('account.language')}</legend>
                            <div className="flex gap-2">
                                <Button variant={locale === 'en' ? 'primary' : 'secondary'} aria-pressed={locale === 'en'} onClick={() => setLocale('en')}>English</Button>
                                <Button variant={locale === 'bn' ? 'primary' : 'secondary'} aria-pressed={locale === 'bn'} onClick={() => setLocale('bn')}>বাংলা</Button>
                            </div>
                        </fieldset>
                    </div>
                </Card>
                <Card title={t('account.password')} className="lg:col-span-2">
                    <form onSubmit={submit} noValidate className="max-w-md space-y-4">
                        {err.general && <div role="alert"><Notice tone="danger">{err.general}</Notice></div>}
                        <Field label={t('account.currentPassword')} id="cur" error={err.cur}>
                            <TextInput id="cur" type="password" autoComplete="current-password" value={cur} onChange={(e) => setCur(e.target.value)} invalid={!!err.cur} />
                        </Field>
                        <Field label={t('auth.newPassword')} id="npw" hint={t('auth.passwordRules')} error={err.pw}>
                            <TextInput id="npw" type="password" autoComplete="new-password" value={pw} onChange={(e) => setPw(e.target.value)} invalid={!!err.pw} />
                        </Field>
                        <Field label={t('auth.confirmPassword')} id="npw2">
                            <TextInput id="npw2" type="password" autoComplete="new-password" value={pw2} onChange={(e) => setPw2(e.target.value)} />
                        </Field>
                        <Button type="submit" loading={busy}>{t('account.password')}</Button>
                    </form>
                </Card>
            </div>
        </>
    );
}
