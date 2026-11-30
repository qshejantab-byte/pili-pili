import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';
import { VitePWA } from 'vite-plugin-pwa';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        vue({
            template: {
                // Let laravel-vite-plugin rewrite asset URLs in templates.
                transformAssetUrls: { base: null, includeAbsolute: false },
            },
        }),
        tailwindcss(),
        VitePWA({
            // The service worker lives at the web root so its scope covers the whole app.
            outDir: 'public',
            base: '/',
            scope: '/',
            buildBase: '/',
            registerType: 'prompt',
            injectRegister: false,
            manifestFilename: 'manifest.webmanifest',
            includeAssets: [],
            manifest: {
                id: '/',
                name: 'PILI POS',
                short_name: 'PILI POS',
                description: 'Restaurant and bar point of sale',
                start_url: '/',
                scope: '/',
                display: 'standalone',
                orientation: 'any',
                background_color: '#0f172a',
                theme_color: '#0f172a',
                icons: [
                    { src: '/icons/icon-192.png', sizes: '192x192', type: 'image/png' },
                    { src: '/icons/icon-512.png', sizes: '512x512', type: 'image/png' },
                    { src: '/icons/icon-512.png', sizes: '512x512', type: 'image/png', purpose: 'maskable' },
                ],
            },
            workbox: {
                // Phase 0: precache the built app shell only. API responses are never cached;
                // offline ordering is designed separately in Phase 7.
                globDirectory: 'public',
                globPatterns: ['build/assets/**/*.{js,css,woff2}', 'icons/*.png'],
                navigateFallback: null,
                cleanupOutdatedCaches: true,
            },
        }),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
