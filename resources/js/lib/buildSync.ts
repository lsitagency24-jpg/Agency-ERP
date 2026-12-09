import { basePath } from './api';

const current = (): string => document.querySelector('meta[name="app-build"]')?.getAttribute('content') ?? '';

async function latest(): Promise<string | null> {
    try {
        const r = await fetch(`${basePath()}/api/v1/build`, { cache: 'no-store', credentials: 'same-origin' });
        return r.ok ? ((await r.json()).build as string) : null;
    } catch {
        return null;
    }
}

/**
 * Keeps an open page in step with the server. When a newer build is deployed, the tab reloads itself (at the next
 * time the user returns to it or navigates), so stale CSS/JS never lingers. Also recovers from a missing old file.
 */
export function startBuildSync(onNewBuild: () => void): void {
    const mine = current();
    if (!mine || mine === 'dev') return;
    let stale = false;
    const check = async () => {
        if (stale) return;
        const b = await latest();
        if (b && b !== mine) { stale = true; onNewBuild(); }
    };
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') void check(); });
    window.addEventListener('focus', () => void check());
    window.setInterval(() => void check(), 5 * 60 * 1000);
    // An old tab asking for a file that no longer exists: reload once to get the new files.
    window.addEventListener('vite:preloadError', (e) => {
        e.preventDefault();
        if (sessionStorage.getItem('lsit.reloaded') !== mine) { sessionStorage.setItem('lsit.reloaded', mine); window.location.reload(); }
    });
}
