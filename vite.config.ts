import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

export default defineConfig({
    // Relative asset URLs: the same build works at the domain root and under a preview sub-folder.
    base: './',
    plugins: [
        laravel({ input: ['resources/css/app.css', 'resources/js/main.tsx'], refresh: false }),
        react(),
        tailwindcss(),
    ],
    resolve: { alias: { '@': fileURLToPath(new URL('./resources/js', import.meta.url)) } },
    build: {
        // The Content-Security-Policy only allows fonts from our own origin, so never inline them as data: URIs.
        assetsInlineLimit: 0,
        sourcemap: false,
    },
    test: { include: ['tests/js/**/*.test.ts'], environment: 'node' },
});
