import { Icon } from '@/components/Icons';
import { useApp } from '@/state/AppContext';
import type { ReactNode } from 'react';

export function AuthLayout({ title, children }: { title: string; children: ReactNode }) {
    const { t, locale, setLocale, theme, setTheme } = useApp();
    return (
        <div className="flex min-h-screen flex-col items-center justify-center bg-bg px-4 py-10">
            <div className="absolute right-4 top-4 flex gap-1">
                <button type="button" onClick={() => setTheme(theme === 'dark' ? 'light' : 'dark')} className="flex h-9 w-9 items-center justify-center rounded-lg hover:bg-surface-2" aria-label={theme === 'dark' ? t('top.themeLight') : t('top.themeDark')} title={theme === 'dark' ? t('top.themeLight') : t('top.themeDark')}>
                    <Icon name={theme === 'dark' ? 'sun' : 'moon'} />
                </button>
                <button type="button" onClick={() => setLocale(locale === 'en' ? 'bn' : 'en')} className="flex h-9 items-center gap-1.5 rounded-lg px-2 text-sm font-medium hover:bg-surface-2" aria-label={t('top.language')}>
                    <Icon name="globe" />
                    {locale === 'en' ? 'বাংলা' : 'English'}
                </button>
            </div>
            <main id="main" className="w-full max-w-md">
                <div className="mb-6 text-center">
                    <span className="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-lg bg-primary text-xl font-bold text-white" aria-hidden="true">L</span>
                    <p className="text-lg font-semibold">{t('app.name')}</p>
                    <p className="text-sm text-muted">{t('app.subtitle')}</p>
                </div>
                <div className="rounded-xl border border-border bg-surface p-6 shadow-[var(--shadow)]">
                    <h1 className="mb-4 text-lg font-semibold">{title}</h1>
                    {children}
                </div>
                <p className="mt-4 text-center text-xs text-muted">{t('auth.secureNotice')}</p>
            </main>
        </div>
    );
}
