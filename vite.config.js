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
                // The built app (all screens, including the offline service) is precached. API responses are never
                // cached: during an outage the venue agent answers instead (Phase 7, docs/OFFLINE_OPERATION.md).
                globDirectory: 'public',
                globPatterns: ['build/assets/**/*.{js,css,woff2}', 'icons/*.png'],
                // The HTML page is the same for every screen. It is fetched again at each install (new revision per
                // build), so it always matches the precached scripts.
                additionalManifestEntries: [{ url: '/offline', revision: String(Date.now()) }],
                navigateFallback: null,
                runtimeCaching: [{
                    // Opening the app: the network first; with no internet, the last copy, else the precached page.
                    urlPattern: ({ request, url }) => request.mode === 'navigate' && !/^\/(api|sanctum|payments|up|downloads)(\/|$)/.test(url.pathname),
                    handler: 'NetworkFirst',
                    options: {
                        cacheName: 'pili-pages',
                        networkTimeoutSeconds: 4,
                        expiration: { maxEntries: 20 },
                        precacheFallback: { fallbackURL: '/offline' },
                    },
                }],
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
