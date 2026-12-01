import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { api, ApiError } from '../api';
import { setLocale } from '../i18n';
import { ensureDevice } from '../offline/agent';

export const useAuthStore = defineStore('auth', () => {
    const user = ref(null);
    const permissions = ref([]);
    const settings = ref({ venue_name: null, idle_timeout_minutes: 15 });
    const needsSetup = ref(null);
    const endedReason = ref(null);

    const isAuthenticated = computed(() => user.value !== null);

    function apply(profile) {
        user.value = profile.user;
        permissions.value = profile.permissions;
        settings.value = profile.settings;
        endedReason.value = null;
        setLocale(profile.user.locale);
        // Phase 7: this device registers with the venue agent while online, so it can be used during an outage.
        ensureDevice(profile.settings).catch(() => {});
    }

    function clear(reason = null) {
        user.value = null;
        permissions.value = [];
        endedReason.value = reason;
    }

    /** UI hint only. The server refuses anything not allowed. */
    function can(...keys) {
        return keys.some((key) => permissions.value.includes(key));
    }

    async function bootstrap() {
        const status = await api.get('/setup/status');
        needsSetup.value = status.needs_setup;
        if (needsSetup.value) return;

        try {
            apply(await api.get('/auth/me'));
        } catch (error) {
            if (!(error instanceof ApiError && error.status === 401)) throw error;
            clear();
        }
    }

    async function setup(payload) {
        apply(await api.post('/setup', payload));
        needsSetup.value = false;
    }

    async function login(username, pin) {
        apply(await api.post('/auth/login', { username, pin }));
        try {
            localStorage.setItem('pos.last_username', username);
        } catch {
            /* storage unavailable: not required */
        }
    }

    async function logout(reason = null) {
        try {
            await api.post('/auth/logout');
        } catch {
            /* already logged out on the server */
        }
        clear(reason);
    }

    async function changeLocale(locale) {
        apply(await api.put('/auth/locale', { locale }));
    }

    /** Where to land after login: waiters go straight to their tables. */
    function homeRoute() {
        return can('tables.view_all', 'tables.view_assigned') ? 'service' : 'home';
    }

    async function refresh() {
        apply(await api.get('/auth/me'));
    }

    return {
        user, permissions, settings, needsSetup, endedReason, isAuthenticated,
        can, homeRoute, bootstrap, setup, login, logout, clear, changeLocale, refresh,
    };
});
