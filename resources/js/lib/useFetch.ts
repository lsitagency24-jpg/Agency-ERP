import { useCallback, useEffect, useState } from 'react';
import { api, ApiError } from './api';

export function useFetch<T>(path: string | null, deps: unknown[] = []) {
    const [data, setData] = useState<T | null>(null);
    const [error, setError] = useState<ApiError | null>(null);
    const [loading, setLoading] = useState(path !== null);
    const [tick, setTick] = useState(0);

    useEffect(() => {
        if (path === null) return;
        let cancelled = false;
        setLoading(true);
        setError(null);
        api<T>('GET', path)
            .then((d) => !cancelled && setData(d))
            .catch((e) => !cancelled && setError(e instanceof ApiError ? e : new ApiError(0, 'error', 'Error')))
            .finally(() => !cancelled && setLoading(false));
        return () => {
            cancelled = true;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [path, tick, ...deps]);

    const reload = useCallback(() => setTick((n) => n + 1), []);
    return { data, error, loading, reload };
}
