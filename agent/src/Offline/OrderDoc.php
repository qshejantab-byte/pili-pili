<?php

namespace PiliAgent\Offline;

/**
 * The venue's copy of one order, as a plain array:
 *   key, id (cloud id or null), uuid (offline orders), number, business_date, status open|billed|paid|void,
 *   table {id, name, area}, waiter {id, name}, opened_at, sends (number of sends so far),
 *   lines [{key, id, uuid, client_uuid (cloud lines), item_id, item_name, department_id, qty, note, base_price, unit_price, price_rule_id, sponsor_id, pricing, status draft|sent, has_stock}],
 *   bills [{key, id, uuid, number, label, status open|paid, subtotal, service_charge, service_charge_bp, total, paid, balance, has_pending, offline, lines}]
 *
 * A record made at the venue is referred to by its uuid, a cloud record by its id; ref() gives what the cloud
 * needs to find it (see OfflineReplay on the cloud side).
 */
final class OrderDoc
{
    /** @param array<string, mixed> $o an order from the cloud snapshot (OrderPresenter + bills) */
    public static function fromCloud(array $o): array
    {
        return [
            'key' => 'c'.$o['id'], 'id' => $o['id'], 'uuid' => null, 'number' => (string) $o['number'], 'business_date' => $o['business_date'],
            'status' => $o['status'], 'table' => $o['table'], 'waiter' => $o['waiter'], 'opened_at' => $o['opened_at'],
            'sends' => count($o['batches'] ?? []),
            'lines' => array_map(fn (array $l) => [
                'key' => 'c'.$l['id'], 'id' => $l['id'], 'uuid' => null, 'client_uuid' => $l['client_uuid'] ?? null, 'item_id' => $l['item_id'], 'item_name' => $l['item_name'],
                'department_id' => $l['department_id'], 'qty' => (int) $l['active_qty'], 'note' => $l['note'], 'base_price' => $l['base_price'],
                'unit_price' => $l['unit_price'], 'price_rule' => $l['price_rule'] ?? null, 'status' => $l['status'], 'has_stock' => (bool) ($l['has_stock'] ?? false),
            ], array_values(array_filter($o['lines'], fn ($l) => (int) $l['active_qty'] > 0))),
            'bills' => array_map(fn (array $b) => [
                'key' => 'c'.$b['id'], 'id' => $b['id'], 'uuid' => null, 'number' => $b['number'], 'label' => $b['label'], 'status' => $b['status'],
                'subtotal' => $b['subtotal'], 'discount' => $b['discount'], 'service_charge' => $b['service_charge'], 'service_charge_bp' => $b['service_charge_bp'],
                'total' => $b['total'], 'paid' => $b['net_paid'], 'balance' => $b['balance'], 'has_pending' => $b['has_pending'], 'offline' => false,
                'lines' => $b['lines'],
            ], $o['bills'] ?? []),
        ];
    }

    /** @return array{id: int}|array{uuid: string} */
    public static function ref(array $record): array
    {
        return $record['id'] !== null ? ['id' => $record['id']] : ['uuid' => $record['uuid']];
    }

    /** Index of a line or bill by key, or null. */
    public static function find(array $list, string $key): ?int
    {
        foreach ($list as $i => $row) {
            if ($row['key'] === $key) {
                return $i;
            }
        }

        return null;
    }

    /** The order's total and draft count, for the screen. */
    public static function present(array $doc): array
    {
        $total = 0;
        $drafts = 0;
        foreach ($doc['lines'] as $line) {
            $total += $line['qty'] * $line['unit_price'];
            $drafts += $line['status'] === 'draft' ? 1 : 0;
        }

        return [...$doc, 'total' => $total, 'draft_count' => $drafts];
    }
}
