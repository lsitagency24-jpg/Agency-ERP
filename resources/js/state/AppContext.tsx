import { api, ApiError, setUnauthenticatedHandler } from '@/lib/api';
import type { Locale } from '@/lib/format';
import { translate, type MessageKey } from '@/i18n';
import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import type { Me, Theme } from './types';

type Status = 'loading' | 'guest' | 'authed' | 'error';
type ToastKind = 'success' | 'error' | 'info';
type Toast = { id: number; kind: ToastKind; text: string };

type Ctx = {
    status: Status;
    me: Me | null;
    locale: Locale;
    theme: Theme;
    t: (key: MessageKey, params?: Record<string, string | number>) => string;
    can: (permission: string) => boolean;
    refresh: () => Promise<void>;
    login: (login: string, password: string, remember: boolean) => Promise<void>;
    logout: () => Promise<void>;
    setLocale: (l: Locale) => void;
    setTheme: (t: Theme) => void;
    setSidebarCollapsed: (v: boolean) => void;
    setContext: (companyId: string | null, branchId: string | null) => Promise<void>;
    toast: (kind: ToastKind, text: string) => void;
    toasts: Toast[];
    dismissToast: (id: number) => void;
};

const AppCtx = createContext<Ctx | null>(null);

const read = (key: string): string | null => {
    try {
        return localStorage.getItem(key);
    } catch {
        return null;
    }
};
const write = (key: string, value: string) => {
    try {
        localStorage.setItem(key, value);
    } catch {
        /* storage may be blocked; preferences then last for this tab only */
    }
};

export function AppProvider({ children }: { children: ReactNode }) {
    const [status, setStatus] = useState<Status>('loading');
    const [me, setMe] = useState<Me | null>(null);
    const [locale, setLocaleState] = useState<Locale>(() => (read('lsit.locale') === 'bn' ? 'bn' : 'en'));
    const [theme, setThemeState] = useState<Theme>(() => (read('lsit.theme') === 'dark' ? 'dark' : 'light'));
    const [toasts, setToasts] = useState<Toast[]>([]);
    const nextId = useRef(1);

    useEffect(() => {
        document.documentElement.setAttribute('data-theme', theme);
        document.documentElement.setAttribute('lang', locale);
        write('lsit.theme', theme);
        write('lsit.locale', locale);
    }, [theme, locale]);

    const adopt = useCallback((data: Me) => {
        setMe(data);
        setStatus('authed');
        setLocaleState(data.preferences.locale);
        setThemeState(data.preferences.theme);
    }, []);

    const refresh = useCallback(async () => {
        try {
            adopt(await api<Me>('GET', '/me'));
        } catch (e) {
            if (e instanceof ApiError && e.status === 401) {
                setMe(null);
                setStatus('guest');
            } else {
                setStatus('error');
            }
        }
    }, [adopt]);

    useEffect(() => {
        setUnauthenticatedHandler(() => {
            setMe(null);
            setStatus('guest');
        });
        void refresh();
    }, [refresh]);

    const toast = useCallback((kind: ToastKind, text: string) => {
        const id = nextId.current++;
        setToasts((list) => [...list, { id, kind, text }]);
        window.setTimeout(() => setToasts((list) => list.filter((x) => x.id !== id)), 5000);
    }, []);
    const dismissToast = useCallback((id: number) => setToasts((l) => l.filter((x) => x.id !== id)), []);

    const savePreference = useCallback(
        async (patch: Partial<Me['preferences']>) => {
            if (status !== 'authed') return;
            try {
                adopt(await api<Me>('PUT', '/me/preferences', patch));
            } catch {
                /* the choice still applies locally; it will sync next time */
            }
        },
        [status, adopt],
    );

    const value = useMemo<Ctx>(
        () => ({
            status,
            me,
            locale,
            theme,
            t: (key, params) => translate(locale, key, params),
            can: (permission) => !!me?.permissions.includes(permission),
            refresh,
            login: async (login, password, remember) => {
                await api('POST', '/auth/login', { login, password, remember });
                await refresh();
            },
            logout: async () => {
                try {
                    await api('POST', '/auth/logout');
                } finally {
                    setMe(null);
                    setStatus('guest');
                }
            },
            setLocale: (l) => {
                setLocaleState(l);
                void savePreference({ locale: l });
            },
            setTheme: (th) => {
                setThemeState(th);
                void savePreference({ theme: th });
            },
            setSidebarCollapsed: (v) => void savePreference({ sidebar_collapsed: v }),
            setContext: async (companyId, branchId) => {
                adopt(await api<Me>('POST', '/me/context', { company_id: companyId, branch_id: branchId }));
            },
            toast,
            toasts,
            dismissToast,
        }),
        [status, me, locale, theme, refresh, savePreference, adopt, toast, toasts, dismissToast],
    );

    return <AppCtx.Provider value={value}>{children}</AppCtx.Provider>;
}

export function useApp(): Ctx {
    const ctx = useContext(AppCtx);
    if (!ctx) throw new Error('useApp must be used inside AppProvider');
    return ctx;
}
