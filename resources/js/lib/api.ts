export class ApiError extends Error {
    constructor(
        public status: number,
        public code: string,
        message: string,
        public data: Record<string, unknown> = {},
    ) {
        super(message);
    }
    /** Laravel validation errors: { field: [messages] } */
    get fieldErrors(): Record<string, string[]> {
        return (this.data.errors as Record<string, string[]>) ?? {};
    }
}

export const basePath = (): string => document.querySelector('meta[name="app-base"]')?.getAttribute('content') ?? '';

function xsrf(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

let onUnauthenticated: () => void = () => {};
export const setUnauthenticatedHandler = (fn: () => void) => {
    onUnauthenticated = fn;
};

export async function api<T = unknown>(method: 'GET' | 'POST' | 'PUT', path: string, body?: unknown): Promise<T> {
    let response: Response;
    try {
        response = await fetch(`${basePath()}/api/v1${path}`, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrf(),
                ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
            },
            body: body !== undefined ? JSON.stringify(body) : undefined,
        });
    } catch {
        throw new ApiError(0, 'network', 'Network error');
    }

    const data = response.status === 204 ? {} : await response.json().catch(() => ({}));
    if (!response.ok) {
        if (response.status === 401 && path !== '/auth/login') onUnauthenticated();
        throw new ApiError(response.status, data.code ?? 'error', data.message ?? 'Request failed', data);
    }
    return data as T;
}
