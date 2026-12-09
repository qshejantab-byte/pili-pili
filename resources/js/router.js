import { createRouter, createWebHistory } from 'vue-router';
import { officeOf } from './office';
import { useAuthStore } from './stores/auth';

const routes = [
    { path: '/setup', name: 'setup', component: () => import('./views/SetupView.vue'), meta: { public: true } },
    { path: '/login', name: 'login', component: () => import('./views/LoginView.vue'), meta: { public: true } },
    // Phase 7: served by the venue agent while the internet is down; no cloud session involved.
    { path: '/offline', name: 'offline', component: () => import('./views/OfflineView.vue'), meta: { offline: true } },
    {
        path: '/',
        component: () => import('./layouts/AppLayout.vue'),
        children: [
            { path: '', name: 'home', component: () => import('./views/HomeView.vue') },
            { path: 'service', name: 'service', component: () => import('./views/ServiceView.vue'), meta: { permission: ['tables.view_all', 'tables.view_assigned'] } },
            { path: 'service/orders/:id(\\d+)', name: 'order', component: () => import('./views/OrderView.vue'), meta: { permission: ['orders.create', 'orders.view_all', 'tables.view_all', 'tables.view_assigned'] } },
            { path: 'service/orders/:id(\\d+)/bill', name: 'bill', component: () => import('./views/BillView.vue'), meta: { permission: ['bills.print', 'bills.reprint', 'payments.take', 'payments.confirm', 'orders.view_all'] } },
            { path: 'orders', name: 'orders', component: () => import('./views/OrdersView.vue'), meta: { permission: ['orders.create', 'orders.view_all'] } },
            { path: 'shift', name: 'shift', component: () => import('./views/ShiftView.vue'), meta: { permission: ['shifts.open_own', 'shifts.close_own', 'shifts.view_all'] } },
            { path: 'day-close', name: 'day-close', component: () => import('./views/DayCloseView.vue'), meta: { permission: ['reports.dayclose', 'dayclose.approve'] } },
            { path: 'stock', name: 'stock', component: () => import('./views/StockView.vue'), meta: { permission: ['stock.view', 'stock.manage', 'stock.receive', 'stock.adjust', 'stock.count', 'stock.recipes', 'reports.stock'] } },
            { path: 'pricing', name: 'pricing', component: () => import('./views/PricingView.vue'), meta: { permission: ['prices.manage', 'events.manage', 'sponsors.manage'] } },
            { path: 'reports', name: 'reports', component: () => import('./views/ReportsView.vue'), meta: { permission: ['reports.sales', 'reports.department', 'reports.discounts', 'reports.sponsors', 'reports.voids', 'reports.payments', 'reports.print', 'reports.dayclose'] } },
            { path: 'import', name: 'import', component: () => import('./views/ImportView.vue'), meta: { permission: ['menu.manage'] } },
            { path: 'reports/sponsors', name: 'sponsor-report', component: () => import('./views/SponsorReportView.vue'), meta: { permission: ['reports.sponsors'] } },
            { path: 'payments/pending', name: 'pending-payments', component: () => import('./views/PendingPaymentsView.vue'), meta: { permission: ['payments.confirm', 'payments.reverse'] } },
            { path: 'assign', name: 'assign', component: () => import('./views/AssignTablesView.vue'), meta: { permission: ['tables.assign', 'tables.transfer'] } },
            { path: 'tables', name: 'tables', component: () => import('./views/TablesView.vue'), meta: { permission: ['tables.manage'] } },
            { path: 'menu', name: 'menu', component: () => import('./views/MenuView.vue'), meta: { permission: ['menu.manage', 'prices.manage'] } },
            { path: 'print-status', name: 'print-status', component: () => import('./views/PrintStatusView.vue'), meta: { permission: ['printers.manage', 'printers.view_health'] } },
            { path: 'printers', name: 'printers', component: () => import('./views/PrintersView.vue'), meta: { permission: ['printers.manage'] } },
            { path: 'users', name: 'users', component: () => import('./views/UsersView.vue'), meta: { permission: ['users.manage'] } },
            { path: 'roles', name: 'roles', component: () => import('./views/RolesView.vue'), meta: { permission: ['roles.manage'] } },
            { path: 'voids', name: 'voids', component: () => import('./views/VoidsView.vue'), meta: { permission: ['voids.approve'] } },
            { path: 'sync-issues', name: 'sync-issues', component: () => import('./views/SyncIssuesView.vue'), meta: { permission: ['dayclose.approve', 'audit.view'] } },
            { path: 'audit', name: 'audit', component: () => import('./views/AuditView.vue'), meta: { permission: ['audit.view'] } },
            { path: 'settings', name: 'settings', component: () => import('./views/SettingsView.vue'), meta: { permission: ['settings.manage'] } },
            { path: 'account', name: 'account', component: () => import('./views/AccountView.vue') },
        ],
    },
    { path: '/:pathMatch(.*)*', redirect: '/' },
];

export const router = createRouter({ history: createWebHistory(), routes });

router.beforeEach((to) => {
    const auth = useAuthStore();

    if (to.meta.offline) return true;
    if (auth.needsSetup) return to.name === 'setup' ? true : { name: 'setup' };
    if (to.name === 'setup') return { name: auth.isAuthenticated ? auth.homeRoute() : 'login' };
    if (to.meta.public) return auth.isAuthenticated ? { name: auth.homeRoute() } : true;
    if (!auth.isAuthenticated) return { name: 'login' };
    // The back office only with "Access back office"; everyone else stays in the front office.
    if (officeOf(to.name) === 'back' && !auth.can('backoffice.access')) return { name: auth.homeRoute() };
    if (to.meta.permission && !auth.can(...to.meta.permission)) return { name: auth.homeRoute() };

    return true;
});
