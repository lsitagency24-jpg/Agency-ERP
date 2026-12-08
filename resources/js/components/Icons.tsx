import type { ReactNode } from 'react';

const paths: Record<string, ReactNode> = {
    menu: <path d="M4 6h16M4 12h16M4 18h16" />,
    close: <path d="M6 6l12 12M18 6L6 18" />,
    chevronDown: <path d="M6 9l6 6 6-6" />,
    chevronsLeft: <path d="M11 17l-5-5 5-5M18 17l-5-5 5-5" />,
    chevronsRight: <path d="M13 17l5-5-5-5M6 17l5-5-5-5" />,
    sun: <path d="M12 3v2M12 19v2M5 12H3M21 12h-2M6 6l1.4 1.4M16.6 16.6L18 18M18 6l-1.4 1.4M7.4 16.6L6 18M12 8a4 4 0 100 8 4 4 0 000-8z" />,
    moon: <path d="M20 14.5A8 8 0 019.5 4 8 8 0 1020 14.5z" />,
    globe: <path d="M12 3a9 9 0 100 18 9 9 0 000-18zM3 12h18M12 3c3 3 3 15 0 18M12 3c-3 3-3 15 0 18" />,
    search: <path d="M11 4a7 7 0 100 14 7 7 0 000-14zM20 20l-4-4" />,
    dashboard: <path d="M4 4h7v7H4zM13 4h7v4h-7zM13 10h7v10h-7zM4 13h7v7H4z" />,
    building: <path d="M5 21V4h9v17M14 9h5v12M9 8h1M9 12h1M9 16h1M3 21h18" />,
    branch: <path d="M6 4v10a3 3 0 003 3h6M6 4a2 2 0 100 .01M18 17a2 2 0 100 .01M6 9h6a3 3 0 013 3v2" />,
    shield: <path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z" />,
    settings: <path d="M12 9a3 3 0 100 6 3 3 0 000-6zM19 12a7 7 0 00-.1-1.2l2-1.5-2-3.4-2.3.9a7 7 0 00-2-1.2L14.2 3h-4l-.4 2.6a7 7 0 00-2 1.2l-2.3-.9-2 3.4 2 1.5A7 7 0 005 12c0 .4 0 .8.1 1.2l-2 1.5 2 3.4 2.3-.9a7 7 0 002 1.2l.4 2.6h4l.4-2.6a7 7 0 002-1.2l2.3.9 2-3.4-2-1.5c.1-.4.1-.8.1-1.2z" />,
    log: <path d="M6 3h9l4 4v14H6zM14 3v5h5M9 12h7M9 16h7" />,
    lock: <path d="M7 11V8a5 5 0 0110 0v3M5 11h14v10H5z" />,
    user: <path d="M12 12a4 4 0 100-8 4 4 0 000 8zM4 21a8 8 0 0116 0" />,
    logout: <path d="M10 4H5v16h5M15 8l4 4-4 4M19 12H9" />,
    check: <path d="M5 12l5 5 9-10" />,
    alert: <path d="M12 4l9 16H3zM12 10v4M12 17v.01" />,
    info: <path d="M12 3a9 9 0 100 18 9 9 0 000-18zM12 11v5M12 8v.01" />,
    eye: <path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12zM12 9a3 3 0 100 6 3 3 0 000-6z" />,
    eyeOff: <path d="M3 3l18 18M10.6 6.2A9.6 9.6 0 0112 6c6 0 10 6 10 6a17 17 0 01-3.2 3.8M6.5 7.5A17 17 0 002 12s4 7 10 7a9.6 9.6 0 004.2-1M9.9 9.9a3 3 0 004.2 4.2" />,
    more: <path d="M5 12h.01M12 12h.01M19 12h.01" />,
    plus: <path d="M12 5v14M5 12h14" />,
    edit: <path d="M4 20h4L19 9l-4-4L4 16zM13 7l4 4" />,
    archive: <path d="M3 4h18v4H3zM5 8v12h14V8M10 12h4" />,
    restore: <path d="M4 12a8 8 0 108-8M4 4v5h5" />,
    layers: <path d="M12 3l9 5-9 5-9-5zM3 13l9 5 9-5M3 17l9 5 9-5" />,
    upload: <path d="M12 16V4M7 9l5-5 5 5M4 20h16" />,
    users: <path d="M16 20v-1a4 4 0 00-4-4H7a4 4 0 00-4 4v1M9.5 11a4 4 0 100-8 4 4 0 000 8zM21 20v-1a4 4 0 00-3-3.9M16 3.1a4 4 0 010 7.8" />,
    userPlus: <path d="M15 20v-1a4 4 0 00-4-4H6a4 4 0 00-4 4v1M8.5 11a4 4 0 100-8 4 4 0 000 8zM19 8v6M22 11h-6" />,
    briefcase: <path d="M3 8h18v12H3zM8 8V5a1 1 0 011-1h6a1 1 0 011 1v3M3 13h18" />,
    chevronRight: <path d="M9 6l6 6-6 6" />,
    chevronLeft: <path d="M15 6l-6 6 6 6" />,
    chevronUp: <path d="M6 15l6-6 6 6" />,
    arrowRight: <path d="M5 12h14M13 6l6 6-6 6" />,
    map: <path d="M9 4L3 6v14l6-2 6 2 6-2V4l-6 2zM9 4v14M15 6v14" />,
    activity: <path d="M3 12h4l3-8 4 16 3-8h4" />,
    trash: <path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v6M14 11v6" />,
    clock: <path d="M12 3a9 9 0 100 18 9 9 0 000-18zM12 7v5l3 2" />,
};

export function Icon({ name, size = 18, className = '' }: { name: keyof typeof paths | string; size?: number; className?: string }) {
    return (
        <svg
            width={size}
            height={size}
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="1.8"
            strokeLinecap="round"
            strokeLinejoin="round"
            aria-hidden="true"
            focusable="false"
            className={className}
        >
            {paths[name] ?? paths.info}
        </svg>
    );
}
