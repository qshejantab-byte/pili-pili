<?php

namespace App\Support;

/**
 * The single source of truth for permission keys (POS_REBUILD_PLAN.md §3.1).
 *
 * The same key is checked by the server on every action and used by the
 * frontend to show or hide a screen element.
 */
final class PermissionCatalog
{
    /** @var array<string, list<string>> */
    public const MODULES = [
        'tables' => ['tables.view_all', 'tables.view_assigned', 'tables.assign', 'tables.transfer', 'tables.manage'],
        'orders' => ['orders.create', 'orders.edit_draft', 'orders.send', 'orders.reprint', 'orders.void_draft', 'orders.void_sent', 'orders.transfer', 'orders.view_all', 'voids.approve'],
        'pricing' => ['pricing.override', 'pricing.apply_discount'],
        'bills' => ['bills.print', 'bills.split', 'bills.reprint'],
        'payments' => ['payments.take', 'payments.confirm', 'payments.reverse', 'orders.amend_paid'],
        'shifts' => ['shifts.open_own', 'shifts.close_own', 'shifts.view_all', 'dayclose.approve'],
        'menu' => ['menu.manage', 'prices.manage', 'events.manage', 'sponsors.manage'],
        'stock' => ['stock.view', 'stock.manage', 'stock.recipes', 'stock.receive', 'stock.adjust', 'stock.count'],
        'printers' => ['printers.manage', 'printers.view_health', 'printers.device'],
        'reports' => ['reports.sales', 'reports.department', 'reports.discounts', 'reports.sponsors', 'reports.voids', 'reports.print', 'reports.dayclose', 'reports.stock', 'reports.payments'],
        'admin' => ['users.manage', 'roles.manage', 'settings.manage', 'audit.view', 'backoffice.access'],
    ];

    /**
     * Suggested starting roles created at first setup. The Owner can edit or delete them.
     *
     * @var array<string, list<string>>
     */
    public const STARTER_ROLES = [
        'Waiter' => ['tables.view_assigned', 'orders.create', 'orders.edit_draft', 'orders.send', 'orders.void_draft', 'bills.print', 'printers.device'],
        'Cashier' => ['tables.view_all', 'orders.view_all', 'bills.print', 'bills.split', 'bills.reprint', 'payments.take', 'shifts.open_own', 'shifts.close_own', 'printers.device'],
        'Bartender' => ['tables.view_all', 'orders.create', 'orders.edit_draft', 'orders.send', 'orders.void_draft', 'bills.print', 'payments.take', 'shifts.open_own', 'shifts.close_own', 'printers.device'],
        'Manager' => [
            'tables.view_all', 'tables.assign', 'tables.transfer', 'orders.create', 'orders.edit_draft', 'orders.send',
            'orders.reprint', 'orders.void_draft', 'orders.void_sent', 'orders.transfer', 'orders.view_all', 'voids.approve',
            'pricing.apply_discount', 'bills.print', 'bills.split', 'bills.reprint', 'payments.take', 'payments.confirm', 'shifts.view_all',
            'stock.view', 'printers.view_health', 'printers.device', 'reports.sales', 'reports.department', 'reports.voids', 'reports.dayclose', 'reports.payments', 'backoffice.access',
        ],
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return array_values(array_unique(array_merge(...array_values(self::MODULES))));
    }

    public static function exists(string $key): bool
    {
        return in_array($key, self::all(), true);
    }

    public static function moduleOf(string $key): string
    {
        foreach (self::MODULES as $module => $keys) {
            if (in_array($key, $keys, true)) {
                return $module;
            }
        }

        throw new \InvalidArgumentException("Unknown permission [{$key}].");
    }
}
