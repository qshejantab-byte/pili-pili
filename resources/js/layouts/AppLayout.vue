<script setup>
import {
    Ban, BadgeCheck, BookOpen, CalendarCheck2, ChartColumn, CircleUserRound, ClipboardList, FileUp, Grid2x2, House, KeyRound, LayoutGrid, LogOut, Menu as MenuIcon,
    Package, Printer, PrinterCheck, RefreshCw, ScrollText, Settings, Tag, TriangleAlert, UserRoundCheck, Users, Wallet, WifiOff, X,
} from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute, useRouter } from 'vue-router';
import ConnectionStatus from '../components/ConnectionStatus.vue';
import LocaleSwitch from '../components/LocaleSwitch.vue';
import OfficeSwitch from '../components/OfficeSwitch.vue';
import ConfirmHost from '../components/ui/ConfirmHost.vue';
import ToastHost from '../components/ui/ToastHost.vue';
import { api } from '../api';
import { online } from '../composables/connection';
import { toast } from '../composables/feedback';
import { devicePrinters, start as startDevicePrinting, stop as stopDevicePrinting } from '../devicePrint';
import { agent } from '../offline/agent';
import { officeOf } from '../office';
import { useAuthStore } from '../stores/auth';

const { t } = useI18n();
const auth = useAuthStore();
const router = useRouter();
const route = useRoute();
const drawer = ref(false);

// Front office (running the service) and back office (managing the business): see ../office.js.
// "My account" belongs to both, so the office stays the one the person was in.
// Remembered for this browser tab only (a reload on My account keeps the office); signing in always starts in the
// front office, because login opens a front-office screen.
const readOffice = () => { try { return sessionStorage.getItem('pos.office'); } catch { return null; } };
const lastOffice = ref(readOffice() === 'back' ? 'back' : 'front');
watch(() => route.name, (name) => {
    lastOffice.value = officeOf(name) ?? lastOffice.value;
    try { sessionStorage.setItem('pos.office', lastOffice.value); } catch { /* storage unavailable */ }
}, { immediate: true });
const office = computed(() => officeOf(route.name) ?? lastOffice.value);

const frontGroups = () => [
    {
        key: 'front',
        links: [
            { name: 'service', label: t('nav.service'), icon: LayoutGrid, perm: ['tables.view_all', 'tables.view_assigned'], also: ['order', 'bill'] },
            { name: 'orders', label: t('nav.orders'), icon: ClipboardList, perm: ['orders.create', 'orders.view_all'] },
            { name: 'shift', label: t('nav.shift'), icon: Wallet, perm: ['shifts.open_own', 'shifts.close_own', 'shifts.view_all'] },
            { name: 'pending-payments', label: t('nav.electronic'), icon: BadgeCheck, perm: ['payments.confirm', 'payments.reverse'] },
            { name: 'print-status', label: t('nav.printStatus'), icon: PrinterCheck, perm: ['printers.manage', 'printers.view_health'] },
        ],
    },
];
const backGroups = () => [
    {
        key: 'overview',
        links: [
            { name: 'home', label: t('nav.home'), icon: House },
            { name: 'day-close', label: t('nav.dayClose'), icon: CalendarCheck2, perm: ['reports.dayclose', 'dayclose.approve'] },
            { name: 'voids', label: t('nav.voids'), icon: Ban, perm: ['voids.approve'] },
            { name: 'reports', label: t('nav.reports'), icon: ChartColumn, perm: ['reports.sales', 'reports.department', 'reports.discounts', 'reports.sponsors', 'reports.voids', 'reports.payments', 'reports.print', 'reports.dayclose'] },
            { name: 'sync-issues', label: t('nav.syncIssues'), icon: RefreshCw, perm: ['dayclose.approve', 'audit.view'] },
        ],
    },
    {
        key: 'business',
        links: [
            { name: 'stock', label: t('nav.stock'), icon: Package, perm: ['stock.view', 'stock.manage', 'stock.receive', 'stock.adjust', 'stock.count', 'stock.recipes', 'reports.stock'] },
            { name: 'pricing', label: t('nav.pricing'), icon: Tag, perm: ['prices.manage', 'events.manage', 'sponsors.manage'] },
        ],
    },
    {
        key: 'setup',
        links: [
            { name: 'menu', label: t('nav.menu'), icon: BookOpen, perm: ['menu.manage', 'prices.manage'] },
            { name: 'tables', label: t('nav.tables'), icon: Grid2x2, perm: ['tables.manage'] },
            { name: 'assign', label: t('nav.assign'), icon: UserRoundCheck, perm: ['tables.assign', 'tables.transfer'] },
            { name: 'printers', label: t('nav.printers'), icon: Printer, perm: ['printers.manage'] },
            { name: 'users', label: t('nav.users'), icon: Users, perm: ['users.manage'] },
            { name: 'roles', label: t('nav.roles'), icon: KeyRound, perm: ['roles.manage'] },
            { name: 'audit', label: t('nav.audit'), icon: ScrollText, perm: ['audit.view'] },
            { name: 'import', label: t('nav.import'), icon: FileUp, perm: ['menu.manage'] },
            { name: 'settings', label: t('nav.settings'), icon: Settings, perm: ['settings.manage'] },
        ],
    },
];
const groups = computed(() => (office.value === 'back' && auth.can('backoffice.access') ? backGroups() : frontGroups())
    .map((g) => ({ ...g, links: g.links.filter((l) => !l.perm || auth.can(...l.perm)) })).filter((g) => g.links.length));

const allLinks = computed(() => groups.value.flatMap((g) => g.links));
const isActive = (l) => route.name === l.name || (l.also ?? []).includes(route.name);
// Phones: the first three places of the current office; the rest are one tap away in "More".
const tabs = computed(() => allLinks.value.slice(0, 3));
const inService = computed(() => ['order', 'bill'].includes(route.name));
const initials = computed(() => (auth.user?.name || '?').split(/\s+/).map((p) => p[0]).slice(0, 2).join('').toUpperCase());
const roleName = computed(() => (auth.user?.is_owner ? t('home.owner') : (auth.user?.role?.name || t('home.noRole'))));

watch(() => route.fullPath, () => { drawer.value = false; });
watch(online, (now, before) => {
    if (now && before === false) toast(t('shell.backOnline'), 'ok');
});

// Printing problems are shown on every screen to those who can act on them (plan §5 step 4).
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

// Phase 7: offline work that needs a manager's decision, or is still on its way from the venue.
const sync = ref(null);
const canSeeSync = computed(() => auth.can('backoffice.access') && auth.can('dayclose.approve', 'audit.view'));
const syncProblem = computed(() => {
    if (!sync.value) return null;
    if (sync.value.conflicts) return t('sync.alert', { n: sync.value.conflicts });
    if (sync.value.pending) return t('sync.pendingAlert', { n: sync.value.pending });
    return null;
});

// Voids waiting for a second person (owner decision, 2026-12-09): shown in the back office to those who decide.
const voidsWaiting = ref(0);
const canReviewVoids = computed(() => auth.can('backoffice.access') && auth.can('voids.approve'));

async function loadAlerts() {
    if (document.visibilityState !== 'visible') return;
    try {
        if (canSeePrinting.value) alerts.value = await api.get('/alerts');
        if (canSeeSync.value) sync.value = await api.get('/sync/summary');
        if (canReviewVoids.value) voidsWaiting.value = (await api.get('/voids/review/summary')).pending;
    } catch {
        /* keep the last known state; the next poll tries again */
    }
}
onMounted(() => {
    loadAlerts();
    alertTimer = setInterval(loadAlerts, ALERT_MS);
    // A Bluetooth/USB printer connected to this phone or tablet prints while the app is open.
    if (auth.can('printers.device')) startDevicePrinting();
});
onUnmounted(() => {
    clearInterval(alertTimer);
    stopDevicePrinting();
});

// A printer connected to this device that lost its connection: tickets wait (or go to its backup) until it is back.
const devicePrinterProblem = computed(() => Object.values(devicePrinters).find((p) => ['needs_tap', 'disconnected', 'error'].includes(p.state)) ?? null);

async function logout() {
    await auth.logout();
    router.replace({ name: 'login' });
}
</script>

<template>
    <div class="min-h-dvh md:flex">
        <!-- ── Phone top bar ── -->
        <header class="print:hidden! surface-night sticky top-0 z-30 flex h-15 items-center gap-3 px-4 pt-[env(safe-area-inset-top)] md:hidden">
            <span class="grid size-9 shrink-0 place-items-center rounded-[0.625rem] bg-brand-600 text-sm font-bold shadow-(--shadow-ember)" aria-hidden="true">P</span>
            <span class="min-w-0 flex-1 truncate font-semibold tracking-tight">{{ auth.settings.venue_name }}</span>
            <ConnectionStatus dark />
            <OfficeSwitch :office="office" dark compact />
            <RouterLink :to="{ name: 'account' }" class="grid size-11 shrink-0 place-items-center rounded-full bg-white/10 text-xs font-semibold ring-1 ring-white/15" :aria-label="t('nav.account')">{{ initials }}</RouterLink>
        </header>

        <!-- ── Tablet rail / desktop sidebar: the login panel's night, lit by its ember glow ── -->
        <nav class="print:hidden! surface-night sticky top-0 z-30 hidden h-dvh shrink-0 flex-col text-night-300 md:flex md:w-[5.5rem] xl:w-[16.5rem]" :aria-label="t('nav.toggle')">
            <RouterLink :to="{ name: office === 'back' ? 'home' : auth.homeRoute() }" class="flex h-[4.25rem] shrink-0 items-center gap-3 px-6 xl:px-5" :title="auth.settings.venue_name">
                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-600 text-base font-bold text-white shadow-(--shadow-ember)" aria-hidden="true">P</span>
                <span class="hidden min-w-0 xl:block">
                    <span class="block truncate text-[0.9375rem] font-semibold tracking-tight text-white">{{ auth.settings.venue_name }}</span>
                    <span class="block text-xs font-medium" :class="office === 'back' ? 'text-brand-300' : 'text-night-400'" data-test="office-label">{{ t(`nav.office.${office}`) }}</span>
                </span>
            </RouterLink>
            <div class="flex-1 overflow-y-auto px-3 pb-4 [scrollbar-color:rgb(255_255_255/0.18)_transparent] [scrollbar-width:thin]">
                <div v-for="g in groups" :key="g.key" class="mt-4 first:mt-0">
                    <p class="mb-2 hidden px-3 text-[0.6875rem] font-semibold tracking-[0.14em] text-night-400 uppercase xl:block">{{ t(`nav.groups.${g.key}`) }}</p>
                    <div class="mx-4 mb-2 h-px bg-white/10 xl:hidden" />
                    <ul class="space-y-0.5">
                        <li v-for="l in g.links" :key="l.name">
                            <RouterLink
                                :to="{ name: l.name }"
                                class="group relative flex min-h-11 items-center justify-center gap-3 rounded-xl px-3 text-[0.9375rem] font-medium transition-colors duration-150 hover:bg-white/[0.06] hover:text-white xl:justify-start"
                                :class="isActive(l) && 'bg-white/[0.09] text-white ring-1 ring-white/10'"
                                :aria-current="isActive(l) ? 'page' : undefined"
                                :title="l.label"
                            >
                                <span v-if="isActive(l)" class="absolute top-3 bottom-3 -left-3 w-1 rounded-r-full bg-brand-500 shadow-[0_0_12px_rgb(226_90_44/0.8)]" aria-hidden="true" />
                                <component :is="l.icon" class="size-5 shrink-0 transition-colors" :class="isActive(l) ? 'text-brand-400' : 'text-night-500 group-hover:text-night-300'" aria-hidden="true" />
                                <span class="sr-only xl:not-sr-only xl:truncate">{{ l.label }}</span>
                            </RouterLink>
                        </li>
                    </ul>
                </div>
            </div>
            <div class="space-y-2 border-t border-white/10 p-3">
                <div class="hidden px-1 xl:block"><ConnectionStatus dark /></div>
                <RouterLink :to="{ name: 'account' }" class="flex items-center justify-center gap-3 rounded-xl p-2 transition-colors hover:bg-white/[0.06] xl:justify-start" :title="t('nav.account')">
                    <span class="grid size-10 shrink-0 place-items-center rounded-full bg-white/10 text-xs font-semibold text-white ring-1 ring-white/15">{{ initials }}</span>
                    <span class="hidden min-w-0 xl:block">
                        <span class="block truncate text-sm font-semibold text-white">{{ auth.user?.name }}</span>
                        <span class="block truncate text-xs text-night-400">{{ roleName }}</span>
                    </span>
                </RouterLink>
                <button type="button" class="flex min-h-11 w-full items-center justify-center gap-3 rounded-xl px-3 text-sm font-medium transition-colors hover:bg-white/[0.06] hover:text-white xl:justify-start" :title="t('nav.logout')" @click="logout">
                    <LogOut class="size-5 shrink-0 text-night-500" aria-hidden="true" />
                    <span class="sr-only xl:not-sr-only">{{ t('nav.logout') }}</span>
                </button>
            </div>
        </nav>

        <!-- ── Content ── -->
        <div class="min-w-0 flex-1">
            <div v-if="!online" class="print:hidden! sticky top-14 z-20 flex items-center gap-3 border-b border-amber-200 bg-amber-50 px-4 py-2.5 text-sm font-medium text-amber-900 md:top-0 md:px-8" role="alert">
                <WifiOff class="size-4 shrink-0" aria-hidden="true" />
                <span class="flex-1">{{ t('shell.offline') }}</span>
                <RouterLink v-if="agent.reachable" :to="{ name: 'offline' }" class="btn-brand btn-sm shrink-0" data-test="work-offline">{{ t('offline.work') }}</RouterLink>
            </div>
            <main class="mx-auto w-full max-w-[90rem] px-4 pt-6 pb-32 sm:px-6 md:px-8 md:pt-8 md:pb-10 xl:px-10" :class="inService && 'pb-36'">
                <div v-if="!inService" class="-mt-2 mb-4 hidden items-center justify-end gap-3 md:flex print:hidden!">
                    <span class="xl:hidden"><ConnectionStatus /></span>
                    <OfficeSwitch :office="office" />
                </div>
                <RouterLink
                    v-if="printingProblem && !['print-status', 'home'].includes(route.name)"
                    :to="{ name: 'print-status' }"
                    class="alert-bad mb-5 items-center font-medium"
                    role="alert"
                >
                    <TriangleAlert class="size-5 shrink-0 text-red-700" aria-hidden="true" />
                    <span class="flex-1">{{ printingProblem }}</span>
                    <span class="shrink-0 font-semibold underline underline-offset-2">{{ t('alerts.open') }}</span>
                </RouterLink>
                <RouterLink
                    v-if="devicePrinterProblem && route.name !== 'account'"
                    :to="{ name: 'account' }"
                    class="alert-bad mb-5 items-center font-medium"
                    role="alert"
                    data-test="device-printer-alert"
                >
                    <TriangleAlert class="size-5 shrink-0 text-red-700" aria-hidden="true" />
                    <span class="flex-1">{{ t('devicePrinter.alert', { name: devicePrinterProblem.name }) }}</span>
                    <span class="shrink-0 font-semibold underline underline-offset-2">{{ t('devicePrinter.reconnect') }}</span>
                </RouterLink>
                <RouterLink
                    v-if="syncProblem && route.name !== 'sync-issues'"
                    :to="{ name: 'sync-issues' }"
                    class="mb-5 items-center font-medium"
                    :class="sync.conflicts ? 'alert-bad' : 'alert-info'"
                    role="status"
                >
                    <RefreshCw class="size-5 shrink-0" aria-hidden="true" />
                    <span class="flex-1">{{ syncProblem }}</span>
                    <span class="shrink-0 font-semibold underline underline-offset-2">{{ t('alerts.open') }}</span>
                </RouterLink>
                <RouterLink
                    v-if="voidsWaiting && office === 'back' && route.name !== 'voids'"
                    :to="{ name: 'voids' }"
                    class="alert-info mb-5 items-center font-medium"
                    role="status"
                    data-test="voids-waiting"
                >
                    <Ban class="size-5 shrink-0" aria-hidden="true" />
                    <span class="flex-1">{{ t('voidReview.alert', { n: voidsWaiting }) }}</span>
                    <span class="shrink-0 font-semibold underline underline-offset-2">{{ t('alerts.open') }}</span>
                </RouterLink>
                <!-- Each screen rises in quickly (220 ms; none with reduced motion). The old one leaves at once. -->
                <RouterView v-slot="{ Component, route: current }">
                    <Transition enter-active-class="animate-rise" mode="out-in">
                        <component :is="Component" :key="current.path" />
                    </Transition>
                </RouterView>
            </main>
        </div>

        <!-- ── Phone tab bar (hidden on the order and bill screens, which have their own action bar) ── -->
        <nav v-if="!inService" class="print:hidden! surface-night fixed inset-x-3 bottom-[max(0.75rem,env(safe-area-inset-bottom))] z-30 grid rounded-[1.375rem] p-1.5 shadow-(--shadow-float) ring-1 ring-white/10 md:hidden" :style="{ gridTemplateColumns: `repeat(${tabs.length + 1}, minmax(0, 1fr))` }" :aria-label="t('nav.toggle')">
            <RouterLink v-for="l in tabs" :key="l.name" :to="{ name: l.name }" class="flex min-h-14 flex-col items-center justify-center gap-1 rounded-2xl text-[0.6875rem] font-semibold transition-colors" :class="isActive(l) ? 'bg-white/10 text-white' : 'text-night-400 active:bg-white/5'" :aria-current="isActive(l) ? 'page' : undefined">
                <component :is="l.icon" class="size-[1.375rem]" :class="isActive(l) && 'text-brand-400'" aria-hidden="true" />
                <span class="max-w-full truncate px-1">{{ l.label }}</span>
            </RouterLink>
            <button type="button" class="flex min-h-14 flex-col items-center justify-center gap-1 rounded-2xl text-[0.6875rem] font-semibold text-night-400 active:bg-white/5" :aria-expanded="drawer" aria-controls="more" @click="drawer = true">
                <MenuIcon class="size-[1.375rem]" aria-hidden="true" />
                <span>{{ t('nav.more') }}</span>
            </button>
        </nav>

        <!-- ── Phone "More" drawer ── -->
        <Transition enter-from-class="opacity-0" enter-active-class="transition duration-150" leave-to-class="opacity-0" leave-active-class="transition duration-150">
            <div v-if="drawer" class="fixed inset-0 z-40 bg-night-950/55 md:hidden" @click.self="drawer = false">
                <div id="more" class="absolute inset-x-0 bottom-0 max-h-[88dvh] overflow-y-auto rounded-t-[1.25rem] bg-white pb-[env(safe-area-inset-bottom)] animate-sheet" role="dialog" aria-modal="true" :aria-label="t('nav.more')">
                    <div class="sticky top-0 flex items-center justify-between border-b border-line bg-white px-5 py-3">
                        <div class="flex items-center gap-3">
                            <span class="grid size-10 place-items-center rounded-full bg-stone-900 text-sm font-semibold text-white">{{ initials }}</span>
                            <span><span class="block font-semibold">{{ auth.user?.name }}</span><span class="block text-sm text-stone-500">{{ roleName }}</span></span>
                        </div>
                        <button type="button" class="btn-ghost btn-icon" :aria-label="t('common.close')" @click="drawer = false"><X class="size-5" aria-hidden="true" /></button>
                    </div>
                    <div v-if="auth.can('backoffice.access')" class="px-5 pt-4"><OfficeSwitch :office="office" /></div>
                    <div v-for="g in groups" :key="g.key" class="px-3 pt-4">
                        <p class="eyebrow mb-1 px-3">{{ t(`nav.groups.${g.key}`) }}</p>
                        <RouterLink v-for="l in g.links" :key="l.name" :to="{ name: l.name }" class="flex min-h-12 items-center gap-3 rounded-xl px-3 font-medium" :class="isActive(l) ? 'bg-brand-50 text-brand-800' : 'text-stone-800 active:bg-stone-100'">
                            <component :is="l.icon" class="size-5" :class="isActive(l) ? 'text-brand-600' : 'text-stone-500'" aria-hidden="true" />
                            {{ l.label }}
                        </RouterLink>
                    </div>
                    <div class="mt-4 space-y-3 border-t border-line p-5">
                        <RouterLink :to="{ name: 'account' }" class="btn-secondary w-full justify-start"><CircleUserRound class="size-5" aria-hidden="true" />{{ t('nav.account') }}</RouterLink>
                        <LocaleSwitch />
                        <button type="button" class="btn-secondary w-full" @click="logout"><LogOut class="size-5" aria-hidden="true" />{{ t('nav.logout') }}</button>
                    </div>
                </div>
            </div>
        </Transition>

        <ToastHost />
        <ConfirmHost />
    </div>
</template>
