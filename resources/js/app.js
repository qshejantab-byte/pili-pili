import { createApp } from 'vue';
import { createPinia } from 'pinia';
import App from './App.vue';
import { i18n } from './i18n';
import { router } from './router';
import { onUnauthorized } from './api';
import { useAuthStore } from './stores/auth';
import { startIdleWatch } from './idle';

const app = createApp(App);
const pinia = createPinia();
app.use(pinia).use(i18n);

const auth = useAuthStore();

// Any 401 means the server ended the session (idle, turned off, locked, logged out elsewhere).
onUnauthorized((error) => {
    if (!auth.isAuthenticated) return;
    auth.clear(error.body?.reason ?? 'default');
    router.replace({ name: 'login' });
});

startIdleWatch(auth, router);

auth.bootstrap()
    .catch(() => { auth.needsSetup = false; })
    .finally(() => {
        app.use(router);
        app.mount('#app');
    });

if ('serviceWorker' in navigator && import.meta.env.PROD) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {});
    });
}
