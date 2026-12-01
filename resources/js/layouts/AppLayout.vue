<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute, useRouter } from 'vue-router';
import LocaleSwitch from '../components/LocaleSwitch.vue';
import { api } from '../api';
import { useAuthStore } from '../stores/auth';

const { t } = useI18n();
const auth = useAuthStore();
const router = useRouter();
const route = useRoute();
const open = ref(false);

const links = computed(() => [
    { name: 'home', label: t('nav.home') },
    { name: 'service', label: t('nav.service'), perm: ['tables.view_all', 'tables.view_assigned'] },
    { name: 'shift', label: t('nav.shift'), perm: ['shifts.open_own', 'shifts.close_own', 'shifts.view_all'] },
    { name: 'pending-payments', label: t('nav.pendingPayments'), perm: ['payments.confirm'] },
    { name: 'day-close', label: t('nav.dayClose'), perm: ['reports.dayclose', 'dayclose.approve'] },
    { name: 'assign', label: t('nav.assign'), perm: ['tables.assign', 'tables.transfer'] },
    { name: 'tables', label: t('nav.tables'), perm: ['tables.manage'] },
    { name: 'menu', label: t('nav.menu'), perm: ['menu.manage', 'prices.manage'] },
    { name: 'printers', label: t('nav.printers'), perm: ['printers.manage'] },
    { name: 'print-status', label: t('nav.printStatus'), perm: ['printers.manage', 'printers.view_health'] },
    { name: 'users', label: t('nav.users'), perm: 'users.manage' },
    { name: 'roles', label: t('nav.roles'), perm: 'roles.manage' },
    { name: 'audit', label: t('nav.audit'), perm: 'audit.view' },
    { name: 'settings', label: t('nav.settings'), perm: 'settings.manage' },
    { name: 'account', label: t('nav.account') },
].filter((l) => !l.perm || auth.can(...[l.perm].flat())));

watch(() => route.fullPath, () => { open.value = false; });

// Printing problems are shown on every screen to those who can act on them (plan §5 step 4: alert the Owner/manager).
const ALERT_MS = 30000;
const alerts = ref(null);
let alertTimer = null;
const canSeePrinting = computed(() => auth.can('printers.manage', 'printers.view_health'));
const printingProblem = computed(() => {
    const a = alerts.value;
    if (!a) return null;
    if (a.agent_offline) return t('alerts.agentOffline');
    if (a.dead_jobs) return t('alerts.deadJobs', a.dead_jobs);
    if (a.printers_down) return t('alerts.printersDown', a.printers_down);
    if (a.stuck_jobs) return t('alerts.stuckJobs', a.stuck_jobs);
    return null;
});

async function loadAlerts() {
    if (!canSeePrinting.value || document.visibilityState !== 'visible') return;
    try {
        alerts.value = await api.get('/alerts');
    } catch {
        /* keep the last known state; the next poll tries again */
    }
}
onMounted(() => {
    loadAlerts();
    alertTimer = setInterval(loadAlerts, ALERT_MS);
});
onUnmounted(() => clearInterval(alertTimer));

async function logout() {
    await auth.logout();
    router.replace({ name: 'login' });
}
</script>

<template>
    <div class="min-h-dvh lg:flex">
        <header class="sticky top-0 z-20 flex items-center justify-between bg-slate-900 px-4 py-2 text-white lg:hidden">
            <span class="font-bold">{{ auth.settings.venue_name }}</span>
            <button type="button" class="btn min-h-11 text-white" :aria-expanded="open" aria-controls="nav" @click="open = !open">☰ {{ t('nav.toggle') }}</button>
        </header>

        <nav
            id="nav"
            class="bg-slate-900 text-slate-100 lg:sticky lg:top-0 lg:flex lg:h-dvh lg:w-60 lg:flex-col"
            :class="open ? 'block' : 'hidden lg:flex'"
        >
            <div class="hidden px-4 py-5 text-lg font-bold lg:block">{{ auth.settings.venue_name }}</div>
            <ul class="space-y-1 p-2">
                <li v-for="l in links" :key="l.name">
                    <RouterLink
                        :to="{ name: l.name }"
                        class="flex min-h-12 items-center rounded-lg px-3 font-medium hover:bg-slate-800"
                        :class="l.name === 'service' && ['order', 'bill'].includes(route.name) && 'bg-slate-700 text-white'"
                        :active-class="l.name === 'home' ? '' : 'bg-slate-800 text-white'"
                        exact-active-class="bg-slate-700"
                    >
                        {{ l.label }}
                    </RouterLink>
                </li>
            </ul>
            <div class="mt-auto space-y-3 border-t border-slate-800 p-4">
                <div class="text-sm">
                    <div class="font-semibold">{{ auth.user?.name }}</div>
                    <div class="text-slate-400">{{ auth.user?.is_owner ? t('home.owner') : (auth.user?.role?.name || t('home.noRole')) }}</div>
                </div>
                <LocaleSwitch />
                <button type="button" class="btn w-full bg-slate-800 text-white hover:bg-slate-700" @click="logout">{{ t('nav.logout') }}</button>
            </div>
        </nav>

        <main class="mx-auto w-full max-w-6xl flex-1 p-4 sm:p-6">
            <RouterLink
                v-if="printingProblem && route.name !== 'print-status'"
                :to="{ name: 'print-status' }"
                class="mb-4 flex min-h-12 items-center justify-between gap-3 rounded-lg bg-red-700 px-4 py-2 font-semibold text-white"
                role="alert"
            >
                <span>🖨 {{ printingProblem }}</span>
                <span class="shrink-0 underline">{{ t('alerts.open') }}</span>
            </RouterLink>
            <RouterView />
        </main>
    </div>
</template>
