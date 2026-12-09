/**
 * Front office and back office (owner decision, 2026-12-07).
 * - Front office: running the service. Everyone starts here after signing in.
 * - Back office: managing the business. Only people with "Access back office" (backoffice.access; the Owner always,
 *   the Manager role by default) can switch to it, with the button at the top right.
 * Both offices work on the same live data. Each screen belongs to one office; "account" belongs to both.
 * Every action is still checked on the server by its own permission.
 */
export const FRONT_OFFICE = ['service', 'order', 'bill', 'orders', 'shift', 'pending-payments', 'print-status'];
export const BACK_OFFICE = [
    'home', 'day-close', 'voids', 'reports', 'sponsor-report', 'sync-issues', 'stock', 'pricing',
    'menu', 'tables', 'assign', 'printers', 'users', 'roles', 'audit', 'import', 'settings',
];

/** 'front', 'back', or null for screens that belong to both (my account). */
export function officeOf(routeName) {
    if (FRONT_OFFICE.includes(routeName)) return 'front';
    if (BACK_OFFICE.includes(routeName)) return 'back';
    return null;
}
