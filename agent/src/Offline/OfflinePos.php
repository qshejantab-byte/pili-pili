<?php

namespace PiliAgent\Offline;

use DateTimeImmutable;
use DateTimeZone;

/**
 * What staff can do at the venue while the cloud cannot be reached (and only this):
 * PIN login, view tables/menu/orders, open an order, add/change/remove unsent items, send with an optional note
 * (tickets print here), void sent items of an order that has no bill yet (CANCEL ticket prints here), move an
 * order to a free table, print a bill for an order that has none, and take cash.
 *
 * Every action is checked with the permissions and table assignments of the last cloud snapshot, and is saved
 * in ONE SQLite transaction with its outbox operation and its print jobs before the device gets an answer.
 * Prices come from the snapshot's price timeline (computed by the cloud); nothing is priced here by guesswork.
 * Not available offline: MoMo/card, voids of items already on a bill, discounts, splits, reversals, amendments,
 * shift and day close, back office (products, stock entries, settings, reports). Those need the cloud.
 */
final class OfflinePos
{
    public const MAX_PIN_ATTEMPTS = 5;

    public const LOCK_MINUTES = 15;

    private const MAX_QTY = 99;

    /** @var \Closure(): DateTimeImmutable */
    private \Closure $clock;

    public function __construct(private readonly OfflineStore $store, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? fn () => new DateTimeImmutable('now', new DateTimeZone('Africa/Kigali'));
    }

    // ── Snapshot facts ──

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        $snap = $this->store->snapshot() ?? throw new OfflineError('no_snapshot', 'The agent has not received the venue data from the cloud yet.', 503);
        if (new DateTimeImmutable($snap['valid_until']) < $this->now()) {
            throw new OfflineError('snapshot_expired', 'The venue data is older than 72 hours. Reconnect to the internet to continue.', 503);
        }

        return $snap;
    }

    public function now(): DateTimeImmutable
    {
        return ($this->clock)()->setTimezone(new DateTimeZone('Africa/Kigali'));
    }

    /** Same rule as the cloud's BusinessDay::today(): the day starts at day_starts_hour, and never on a closed day. */
    public function businessDate(): string
    {
        $settings = $this->snapshot()['settings'];
        $date = $this->now()->modify('-'.(int) $settings['day_starts_hour'].' hours')->format('Y-m-d');
        $closed = $settings['last_closed_date'] ?? null;

        return $closed !== null && $date <= $closed ? (new DateTimeImmutable($closed))->modify('+1 day')->format('Y-m-d') : $date;
    }

    /** @return array<string, mixed> */
    public function user(int $id): array
    {
        foreach ($this->snapshot()['users'] as $user) {
            if ($user['id'] === $id) {
                return $user;
            }
        }
        throw new OfflineError('unauthenticated', 'Please sign in again.', 401);
    }

    private function can(array $user, string $permission): bool
    {
        return $user['is_owner'] || in_array($permission, $user['permissions'], true);
    }

    private function require(array $user, string $permission): void
    {
        if (! $this->can($user, $permission)) {
            throw new OfflineError('forbidden', 'You are not allowed to do this.', 403);
        }
    }

    /** @return array<string, mixed> */
    private function table(int $id): array
    {
        foreach ($this->snapshot()['tables'] as $table) {
            if ($table['id'] === $id) {
                return $table;
            }
        }
        throw new OfflineError('not_found', 'Unknown table.', 404);
    }

    public function canServe(array $user, array $table): bool
    {
        return $this->can($user, 'tables.view_all') || ($this->can($user, 'tables.view_assigned') && $table['assigned_user_id'] === $user['id']);
    }

    private function assertWork(array $user, array $doc): void
    {
        if ($doc['waiter']['id'] !== $user['id'] && ! $this->canServe($user, $this->table($doc['table']['id']))) {
            throw new OfflineError('forbidden', 'This table is not assigned to you.', 403);
        }
    }

    /** @return array<string, mixed> an item with its current price (from the cloud's timeline), or an error */
    public function priced(int $itemId): array
    {
        $now = $this->now();
        foreach ($this->snapshot()['menu'] as $menu) {
            foreach ($menu['categories'] as $category) {
                foreach ($category['items'] as $item) {
                    if ($item['id'] !== $itemId) {
                        continue;
                    }
                    $price = null;
                    foreach ($item['prices'] as $segment) {
                        if (new DateTimeImmutable($segment['from']) <= $now) {
                            $price = $segment;
                        }
                    }

                    return $price === null ? throw new OfflineError('item_unavailable', 'This item cannot be sold right now.', 409) : [...$item, 'price' => $price];
                }
            }
        }
        throw new OfflineError('item_unavailable', 'This item is not on the menu.', 409);
    }

    // ── Sign-in ──

    /** @return array{token: string, user: array<string, mixed>} */
    public function login(string $username, string $pin, int $deviceId): array
    {
        $now = microtime(true);
        $user = null;
        foreach ($this->snapshot()['users'] as $u) {
            if (mb_strtolower((string) $u['username']) === mb_strtolower($username)) {
                $user = $u;
            }
        }

        if ($this->store->lockedUntil($username) > $now || ($user['locked_until'] ?? null) !== null && new DateTimeImmutable($user['locked_until']) > $this->now()) {
            throw new OfflineError('locked', 'Too many wrong PINs. Try again in 15 minutes or ask a manager.', 423);
        }
        if ($user === null || ! $user['pin_hash'] || ! password_verify($pin, $user['pin_hash'])) {
            $locked = $this->store->write(function () use ($username, $user, $deviceId) {
                $locked = $this->store->loginFailed($username, self::MAX_PIN_ATTEMPTS, self::LOCK_MINUTES);
                $this->record('auth.login_failed', $user['id'] ?? null, $deviceId, [], ['username' => mb_substr($username, 0, 60), 'locked' => $locked], $this->uuid());

                return $locked;
            });
            throw $locked
                ? new OfflineError('locked', 'Too many wrong PINs. Try again in 15 minutes or ask a manager.', 423)
                : new OfflineError('bad_credentials', 'Wrong username or PIN.', 422);
        }

        $token = bin2hex(random_bytes(32));
        $this->store->write(function () use ($username, $user, $deviceId, $token) {
            $this->store->loginSucceeded($username);
            $this->store->addSession($token, $user['id'], $deviceId, (int) $this->snapshot()['settings']['idle_timeout_minutes']);
            $this->record('auth.login', $user['id'], $deviceId, [], ['username' => mb_substr($username, 0, 60)], $this->uuid());
        });

        return ['token' => $token, 'user' => $this->publicUser($user)];
    }

    public function publicUser(array $user): array
    {
        return ['id' => $user['id'], 'name' => $user['name'], 'locale' => $user['locale'], 'is_owner' => $user['is_owner'], 'permissions' => $user['permissions'],
            'has_open_shift' => $this->openShift($user['id']) !== null];
    }

    private function openShift(int $userId): ?array
    {
        foreach ($this->snapshot()['shifts'] as $shift) {
            if ($shift['user_id'] === $userId) {
                return $shift;
            }
        }

        return null;
    }

    // ── What the screen shows ──

    /** Tables the user may work on, with the state of their order at the venue. */
    public function tables(array $user): array
    {
        $out = [];
        foreach ($this->snapshot()['tables'] as $table) {
            $order = $this->store->activeOrderOfTable($table['id']);
            $mine = $this->canServe($user, $table) || ($order && $order['waiter']['id'] === $user['id']);
            if (! $mine && ! $this->can($user, 'orders.view_all')) {
                continue;
            }
            $out[] = [...$table, 'can_serve' => $this->canServe($user, $table), 'status' => $order['status'] ?? 'free',
                'order' => $order ? ['key' => $order['key'], 'number' => $order['number'], 'total' => OrderDoc::present($order)['total']] : null];
        }

        return $out;
    }

    /** The menu with the price of each item at this moment. */
    public function menu(): array
    {
        $now = $this->now();

        return array_map(fn ($menu) => [...$menu, 'categories' => array_map(fn ($c) => [...$c, 'items' => array_values(array_filter(array_map(function ($item) use ($now) {
            $price = null;
            foreach ($item['prices'] as $segment) {
                if (new DateTimeImmutable($segment['from']) <= $now) {
                    $price = $segment;
                }
            }

            return $price === null ? null : ['id' => $item['id'], 'name' => $item['name'], 'department_id' => $item['department_id'],
                'base_price' => $price['base_price'], 'unit_price' => $price['unit_price'], 'price_rule' => $price['pricing']['rule'] ?? null];
        }, $c['items'])))], $menu['categories'])], $this->snapshot()['menu']);
    }

    public function order(array $user, string $key): array
    {
        $doc = $this->store->order($key) ?? throw new OfflineError('not_found', 'Order not found at the venue.', 404);
        if (! $this->can($user, 'orders.view_all')) {
            $this->assertWork($user, $doc);
        }

        return OrderDoc::present($doc);
    }

    // ── Changes (each: checks, then one transaction: document + outbox operation + print jobs) ──

    public function openOrder(array $user, int $deviceId, int $tableId, string $uuid): array
    {
        $this->require($user, 'orders.create');
        $table = $this->table($tableId);
        if (! $this->canServe($user, $table)) {
            throw new OfflineError('forbidden', 'This table is not assigned to you.', 403);
        }

        return $this->store->write(function () use ($user, $deviceId, $table, $uuid) {
            if ($existing = $this->store->activeOrderOfTable($table['id'])) {
                return OrderDoc::present($existing); // same as the cloud: one active order per table
            }
            $date = $this->businessDate();
            $doc = [
                'key' => $uuid, 'id' => null, 'uuid' => $uuid, 'number' => $this->store->nextLocalNumber($date), 'business_date' => $date, 'status' => 'open',
                'table' => ['id' => $table['id'], 'name' => $table['name'], 'area' => $table['area']], 'waiter' => ['id' => $user['id'], 'name' => $user['name']],
                'opened_at' => $this->now()->format(DATE_ATOM), 'sends' => 0, 'lines' => [], 'bills' => [], 'offline' => true,
            ];
            $this->record('order.open', $user['id'], $deviceId, [], ['table_id' => $table['id'], 'order_uuid' => $uuid], "order.open:{$uuid}");
            $this->store->saveOrder($doc, true);

            return OrderDoc::present($doc);
        });
    }

    public function addLine(array $user, int $deviceId, string $orderKey, int $itemId, int $qty, ?string $note, string $uuid): array
    {
        $this->require($user, 'orders.create');
        $this->checkQty($qty);
        $item = $this->priced($itemId);

        return $this->change($user, $orderKey, "order.add_line:{$uuid}", function (array $doc) use ($user, $deviceId, $item, $qty, $note, $uuid) {
            if ($doc['status'] !== 'open' && $doc['status'] !== 'billed') {
                throw new OfflineError('order_closed', 'This order is closed.', 409);
            }
            $p = $item['price'];
            $line = ['key' => $uuid, 'id' => null, 'uuid' => $uuid, 'item_id' => $item['id'], 'item_name' => $item['name'], 'department_id' => $item['department_id'],
                'qty' => $qty, 'note' => $note, 'base_price' => $p['base_price'], 'unit_price' => $p['unit_price'], 'price_rule' => $p['pricing']['rule'] ?? null, 'status' => 'draft'];
            $doc['lines'][] = $line;
            $this->record('order.add_line', $user['id'], $deviceId, ['order' => $doc['key']], [
                'order' => OrderDoc::ref($doc), 'line_uuid' => $uuid, 'item_id' => $item['id'], 'department_id' => $item['department_id'], 'item_name' => $item['name'],
                'qty' => $qty, 'note' => $note, 'base_price' => $p['base_price'], 'unit_price' => $p['unit_price'], 'price_rule_id' => $p['price_rule_id'] ?? null,
                'sponsor_id' => $p['sponsor_id'] ?? null, 'pricing' => $p['pricing'] ?? null,
            ], "order.add_line:{$uuid}");

            return $doc;
        });
    }

    public function updateLine(array $user, int $deviceId, string $orderKey, string $lineKey, array $changes, string $uuid): array
    {
        $this->require($user, 'orders.edit_draft');
        if (array_key_exists('qty', $changes)) {
            $this->checkQty((int) $changes['qty']);
        }

        return $this->change($user, $orderKey, "order.update_line:{$uuid}", function (array $doc) use ($user, $deviceId, $lineKey, $changes, $uuid) {
            $i = $this->draftLine($doc, $lineKey);
            $payload = ['line' => OrderDoc::ref($doc['lines'][$i])];
            foreach (['qty', 'note'] as $field) {
                if (array_key_exists($field, $changes)) {
                    $doc['lines'][$i][$field] = $payload[$field] = $field === 'qty' ? (int) $changes['qty'] : ($changes['note'] === '' ? null : $changes['note']);
                }
            }
            $this->record('order.update_line', $user['id'], $deviceId, ['order' => $doc['key']], $payload, "order.update_line:{$uuid}");

            return $doc;
        });
    }

    public function removeLine(array $user, int $deviceId, string $orderKey, string $lineKey, string $uuid): array
    {
        $this->require($user, 'orders.void_draft');

        return $this->change($user, $orderKey, "order.remove_line:{$uuid}", function (array $doc) use ($user, $deviceId, $lineKey, $uuid) {
            $i = $this->draftLine($doc, $lineKey);
            $this->record('order.remove_line', $user['id'], $deviceId, ['order' => $doc['key']], ['line' => OrderDoc::ref($doc['lines'][$i])], "order.remove_line:{$uuid}");
            array_splice($doc['lines'], $i, 1);

            return $doc;
        });
    }

    /**
     * Sends the unsent items: tickets are queued for the venue printers in the same transaction.
     * The optional note for the whole send prints at the top of every ticket (like online).
     */
    public function send(array $user, int $deviceId, string $orderKey, string $uuid, ?string $note = null): array
    {
        $this->require($user, 'orders.send');
        $note = $note === null || trim($note) === '' ? null : trim($note);

        return $this->change($user, $orderKey, "order.send:{$uuid}", function (array $doc) use ($user, $deviceId, $uuid, $note) {
            $drafts = array_keys(array_filter($doc['lines'], fn ($l) => $l['status'] === 'draft'));
            if ($drafts === []) {
                throw new OfflineError('nothing_to_send', 'There is nothing new to send.', 409);
            }
            $doc['sends']++;
            $routes = (new LocalTickets($this->snapshot()))->orderTickets($doc, array_map(fn ($i) => $doc['lines'][$i], $drafts), $user['name'], $this->now(), $note);
            [$recipes, $used] = $this->stockOf(array_map(fn ($i) => $doc['lines'][$i], $drafts));
            $stockRecipes = $this->snapshot()['stock']['recipes'] ?? [];
            foreach ($drafts as $i) {
                $doc['lines'][$i]['status'] = 'sent';
                // A void of this line asks "back to stock or wasted?" only if it takes counted stock.
                $doc['lines'][$i]['has_stock'] = ! empty($stockRecipes[$doc['lines'][$i]['item_id']]['lines'] ?? []);
            }
            $seq = $this->record('order.send', $user['id'], $deviceId, ['order' => $doc['key']], [
                'order' => OrderDoc::ref($doc), 'send_uuid' => $uuid, 'printer_ids' => array_keys($routes), 'recipes' => $recipes, 'note' => $note,
            ], "order.send:{$uuid}");
            foreach ($routes as $printerId => $payload) {
                $this->store->addJob($seq, 'order', $printerId, $payload);
            }
            $this->store->addStockUse($seq, $used);

            return $doc;
        });
    }

    /**
     * Voids sent units of an order that has no bill yet (with a bill, the bill changes: that needs the internet).
     * Same rules as online: a reason from the list or typed (3 to 80 characters); "back to stock" or "wasted" only
     * for a line that took counted stock. A CANCEL ticket prints on the department's printer.
     *
     * @param  array{qty?: mixed, void_reason_id?: mixed, reason_text?: mixed, note?: mixed, disposition?: mixed}  $in
     */
    public function voidSent(array $user, int $deviceId, string $orderKey, string $lineKey, array $in, string $uuid): array
    {
        $this->require($user, 'orders.void_sent');
        $reason = $this->voidReason($in);
        $note = is_string($in['note'] ?? null) && trim($in['note']) !== '' ? mb_substr(trim($in['note']), 0, 255) : null;

        return $this->change($user, $orderKey, "order.void_sent:{$uuid}", function (array $doc) use ($user, $deviceId, $lineKey, $in, $reason, $note, $uuid) {
            if ($doc['status'] !== 'open' || $doc['bills'] !== []) {
                throw new OfflineError('void_needs_internet', 'This order has a bill. Voiding items on a bill needs the internet.', 409);
            }
            $i = OrderDoc::find($doc['lines'], $lineKey) ?? throw new OfflineError('not_found', 'Item line not found.', 404);
            $line = $doc['lines'][$i];
            if ($line['status'] !== 'sent') {
                throw new OfflineError('line_not_sent', 'This item was not sent yet: remove it instead.', 409);
            }
            $qty = (int) ($in['qty'] ?? 0);
            if ($qty < 1 || $qty > $line['qty']) {
                throw new OfflineError('invalid', "At most {$line['qty']} can be voided.", 422, 'qty');
            }
            $hasStock = ! empty($line['has_stock']);
            $disposition = in_array($in['disposition'] ?? null, ['return_to_stock', 'waste'], true) ? $in['disposition'] : null;
            if ($hasStock && $disposition === null) {
                throw new OfflineError('invalid', 'This item has counted stock: choose Back to stock or Wasted.', 422, 'disposition');
            }
            $disposition = $hasStock ? $disposition : null;

            if ($line['qty'] === $qty) {
                array_splice($doc['lines'], $i, 1);
            } else {
                $doc['lines'][$i]['qty'] -= $qty;
            }
            if ($doc['lines'] === []) {
                $doc['status'] = 'void'; // like the cloud: nothing is left, the order closes and the table is free
            }
            $seq = $this->record('order.void_sent', $user['id'], $deviceId, ['order' => $doc['key']], [
                'order' => OrderDoc::ref($doc), 'line' => OrderDoc::ref($line), 'item_name' => $line['item_name'], 'void_uuid' => $uuid, 'qty' => $qty,
                'void_reason_id' => $reason['id'], 'reason_text' => $reason['id'] === null ? $reason['name'] : null, 'note' => $note, 'disposition' => $disposition,
            ], "order.void_sent:{$uuid}");
            [$printerId, $payload] = (new LocalTickets($this->snapshot()))->voidTicket($doc, $line, $qty, $reason['name'], $user['name'], $this->now());
            if ($printerId !== null) {
                $this->store->addJob($seq, 'order', $printerId, $payload);
            }
            if ($disposition === 'return_to_stock') {
                [, $used] = $this->stockOf([['item_id' => $line['item_id'], 'qty' => $qty]]);
                $this->store->addStockReturn($seq, $used); // the estimate gets it back
            }

            return $doc;
        });
    }

    /**
     * Moves an order to a free table, like online: never merged with another order, no ticket printed.
     * Another device of the venue cannot have taken the table: every device works through this agent.
     */
    public function transfer(array $user, int $deviceId, string $orderKey, int $tableId, string $reason, string $uuid): array
    {
        $this->require($user, 'orders.transfer');
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 255) {
            throw new OfflineError('invalid', 'Say why the order moves (3 to 255 characters).', 422, 'reason');
        }
        $to = $this->table($tableId);
        if (! $this->canServe($user, $to)) {
            throw new OfflineError('forbidden', 'This table is not assigned to you.', 403);
        }

        return $this->change($user, $orderKey, "order.transfer:{$uuid}", function (array $doc) use ($user, $deviceId, $to, $reason, $uuid) {
            if (! in_array($doc['status'], ['open', 'billed'], true)) {
                throw new OfflineError('order_closed', 'This order is closed.', 409);
            }
            if ($doc['table']['id'] === $to['id']) {
                throw new OfflineError('transfer_same_table', 'The order is already on this table.', 409);
            }
            if ($this->store->activeOrderOfTable($to['id']) !== null) {
                throw new OfflineError('transfer_table_busy', "{$to['name']} already has an order. Orders are never merged.", 409);
            }
            $from = $doc['table'];
            $doc['table'] = ['id' => $to['id'], 'name' => $to['name'], 'area' => $to['area']];
            $this->record('order.transfer', $user['id'], $deviceId, ['order' => $doc['key']], [
                'order' => OrderDoc::ref($doc), 'table_id' => $to['id'], 'table_name' => $to['name'], 'from_table_id' => $from['id'], 'reason' => $reason, 'transfer_uuid' => $uuid,
            ], "order.transfer:{$uuid}");

            return $doc;
        });
    }

    /** The void reasons from the cloud (for the offline screen). */
    public function voidReasons(): array
    {
        return $this->snapshot()['void_reasons'] ?? [];
    }

    /** @return array{id: ?int, name: string} a listed reason, or the one typed (3 to 80 characters) */
    private function voidReason(array $in): array
    {
        if (! empty($in['void_reason_id'])) {
            foreach ($this->voidReasons() as $reason) {
                if ($reason['id'] === (int) $in['void_reason_id']) {
                    return ['id' => $reason['id'], 'name' => $reason['name']];
                }
            }
            throw new OfflineError('invalid', 'Choose a reason, or type one.', 422, 'void_reason_id');
        }
        $typed = is_string($in['reason_text'] ?? null) ? trim($in['reason_text']) : '';
        if (mb_strlen($typed) < 3 || mb_strlen($typed) > 80) {
            throw new OfflineError('invalid', 'Choose a reason, or type one (3 to 80 characters).', 422, 'void_reason_id');
        }

        return ['id' => null, 'name' => $typed];
    }

    /** Prints a bill for everything sent, only for an order that has no bill yet (other cases need the cloud). */
    public function bill(array $user, int $deviceId, string $orderKey, string $uuid): array
    {
        $this->require($user, 'bills.print');

        return $this->change($user, $orderKey, "bill.create:{$uuid}", function (array $doc) use ($user, $deviceId, $uuid) {
            if (array_filter($doc['bills'], fn ($b) => in_array($b['status'], ['open', 'paid'], true)) !== []) {
                throw new OfflineError('offline_bill_exists', 'This order already has a bill. Changing a bill needs the internet.', 409);
            }
            if (array_filter($doc['lines'], fn ($l) => $l['status'] === 'draft') !== []) {
                throw new OfflineError('unsent_items', 'Send or remove the unsent items first.', 409);
            }
            if ($doc['lines'] === []) {
                throw new OfflineError('nothing_to_bill', 'There is nothing to bill.', 409);
            }
            $bp = (int) $this->snapshot()['settings']['service_charge_bp'];
            $subtotal = array_sum(array_map(fn ($l) => $l['qty'] * $l['unit_price'], $doc['lines']));
            $service = intdiv($subtotal * $bp + 5_000, 10_000); // Money::percentOf, rounded half up
            $bill = [
                'key' => $uuid, 'id' => null, 'uuid' => $uuid, 'number' => null, 'label' => 'OFFLINE-'.strtoupper(substr($uuid, 0, 4)), 'status' => 'open',
                'subtotal' => $subtotal, 'discount' => 0, 'service_charge' => $service, 'service_charge_bp' => $bp, 'total' => $subtotal + $service,
                'paid' => 0, 'balance' => $subtotal + $service, 'has_pending' => false, 'offline' => true, 'payments' => [],
                'lines' => array_map(fn ($l) => ['item_name' => $l['item_name'], 'qty' => $l['qty'], 'unit_price' => $l['unit_price'], 'line_total' => $l['qty'] * $l['unit_price']], $doc['lines']),
            ];
            $doc['bills'][] = $bill;
            $doc['status'] = 'billed';
            [$printerId, $payload] = (new LocalTickets($this->snapshot()))->bill($doc, $bill, $user['name'], false, $this->now());
            $seq = $this->record('bill.create', $user['id'], $deviceId, ['order' => $doc['key']], [
                'order' => OrderDoc::ref($doc), 'bill_uuid' => $uuid, 'total' => $bill['total'], 'locale' => $payload['locale'] ?? null,
            ], "bill.create:{$uuid}");
            if ($printerId !== null) {
                $this->store->addJob($seq, 'bill', $printerId, $payload);
            }

            return $doc;
        });
    }

    /** Cash only. Needs the cashier's till shift to be open in the cloud snapshot (a shift cannot be opened offline). */
    public function cash(array $user, int $deviceId, string $orderKey, string $billKey, int $amount, int $tendered, string $uuid): array
    {
        $this->require($user, 'payments.take');
        if ($this->openShift($user['id']) === null) {
            throw new OfflineError('no_open_shift', 'Your till shift is not open. Shifts can only be opened online.', 409);
        }

        return $this->change($user, $orderKey, "payment.cash:{$uuid}", function (array $doc) use ($user, $deviceId, $billKey, $amount, $tendered, $uuid) {
            $i = OrderDoc::find($doc['bills'], $billKey) ?? throw new OfflineError('not_found', 'Bill not found.', 404);
            $bill = $doc['bills'][$i];
            if ($bill['status'] !== 'open') {
                throw new OfflineError('bill_paid', 'This bill is already paid.', 409);
            }
            if ($bill['has_pending']) {
                throw new OfflineError('payment_pending', 'A MoMo or card payment on this bill is still waiting. That needs the internet.', 409);
            }
            if ($amount < 1 || $amount > $bill['balance']) {
                throw new OfflineError('invalid', "The amount must be between 1 and {$bill['balance']}.", 422, 'amount');
            }
            if ($tendered < $amount) {
                throw new OfflineError('invalid', 'The cash received is less than the amount.', 422, 'tendered');
            }
            $bill['paid'] += $amount;
            $bill['balance'] -= $amount;
            $bill['payments'][] = ['uuid' => $uuid, 'method' => 'cash', 'amount' => $amount, 'tip' => 0, 'tendered' => $tendered, 'change' => $tendered - $amount, 'by' => $user['name']];
            if ($bill['balance'] === 0) {
                $bill['status'] = 'paid';
            }
            $doc['bills'][$i] = $bill;
            $seq = $this->record('payment.cash', $user['id'], $deviceId, ['order' => $doc['key']], [
                'bill' => OrderDoc::ref($bill), 'payment_uuid' => $uuid, 'amount' => $amount, 'tendered' => $tendered,
            ], "payment.cash:{$uuid}");

            if ($bill['status'] === 'paid') {
                [$printerId, $payload] = (new LocalTickets($this->snapshot()))->bill($doc, $bill, $user['name'], true, $this->now());
                if ($printerId !== null) {
                    $this->store->addJob($seq, 'receipt', $printerId, $payload);
                }
                $open = array_filter($doc['bills'], fn ($b) => $b['status'] === 'open');
                $doc['status'] = $open === [] ? 'paid' : $doc['status'];
            }

            return $doc;
        });
    }

    // ── Stock (phase 8) ──

    /**
     * The stock picture while offline: each item's level as last received from the cloud (with that time), what
     * was used here since (Sends not yet in that level) and the estimate that follows. It is never presented as
     * the current level: counts, deliveries and sales recorded in the cloud during the outage are not known here.
     *
     * @return array{as_of: ?string, items: list<array<string, mixed>>}
     */
    public function stock(array $user): array
    {
        if (! $this->can($user, 'stock.view')) {
            throw new OfflineError('forbidden', 'You are not allowed to see stock.', 403);
        }
        $stock = $this->snapshot()['stock'] ?? ['as_of' => null, 'items' => []];
        $used = $this->store->stockUsedSinceSnapshot();

        return ['as_of' => $stock['as_of'], 'items' => array_map(function (array $item) use ($used) {
            $usedHere = $used[$item['id']] ?? 0;

            return [
                'id' => $item['id'], 'name' => $item['name'], 'unit' => $item['unit'], 'status_then' => $item['status'],
                'last_known' => $this->qty($item['balance'], $item['factor']), 'used_offline' => $this->qty($usedHere, $item['factor']),
                'estimate' => $item['status'] === 'unknown' ? null : $this->qty($item['balance'] - $usedHere, $item['factor']),
                'low' => $item['status'] !== 'unknown' && $item['min_level'] !== null && $item['min_level'] >= $item['balance'] - $usedHere,
            ];
        }, $stock['items'])];
    }

    /**
     * For the lines being sent: which recipe version each used (the cloud deducts with exactly that version) and
     * the total used per stock item. A line without a recipe uses nothing.
     *
     * @return array{0: array<string, ?int>, 1: array<int, int>}
     */
    private function stockOf(array $lines): array
    {
        $recipes = $this->snapshot()['stock']['recipes'] ?? [];
        [$versions, $used] = [[], []];
        foreach ($lines as $line) {
            $recipe = $recipes[$line['item_id']] ?? null;
            $key = $line['uuid'] ?? $line['client_uuid'] ?? null;
            if ($key !== null) {
                $versions[$key] = $recipe['version_id'] ?? null;
            }
            foreach ($recipe['lines'] ?? [] as $ingredient) {
                $used[$ingredient['stock_item_id']] = ($used[$ingredient['stock_item_id']] ?? 0) + $ingredient['quantity'] * $line['qty'];
            }
        }

        return [$versions, $used];
    }

    /** Thousandths of the base unit → text in the item's unit (exact, like App\Support\Qty::format). */
    private function qty(int $milli, int $factor): string
    {
        $per = 1000 * $factor;
        $text = ($milli < 0 ? '-' : '').intdiv(abs($milli), $per).'.'.str_pad((string) (abs($milli) % $per), strlen((string) $per) - 1, '0', STR_PAD_LEFT);

        return rtrim(rtrim($text, '0'), '.');
    }

    // ── Helpers ──

    /**
     * Loads the order, checks access and applies $fn in one transaction, unless this request was already
     * done (a device that did not get the answer sends the same uuid again): then nothing changes.
     */
    private function change(array $user, string $orderKey, string $idempotencyKey, callable $fn): array
    {
        return $this->store->write(function () use ($user, $orderKey, $idempotencyKey, $fn) {
            $doc = $this->store->order($orderKey) ?? throw new OfflineError('not_found', 'Order not found at the venue.', 404);
            if ($this->store->operationByKey($idempotencyKey) !== null) {
                return OrderDoc::present($doc);
            }
            $this->assertWork($user, $doc);
            $doc = $fn($doc);
            $this->store->saveOrder($doc, true);

            return OrderDoc::present($doc);
        });
    }

    private function draftLine(array $doc, string $lineKey): int
    {
        $i = OrderDoc::find($doc['lines'], $lineKey) ?? throw new OfflineError('not_found', 'Item line not found.', 404);
        if ($doc['lines'][$i]['status'] !== 'draft') {
            throw new OfflineError('line_sent', 'This item was already sent: use Void.', 409);
        }

        return $i;
    }

    private function checkQty(int $qty): void
    {
        if ($qty < 1 || $qty > self::MAX_QTY) {
            throw new OfflineError('invalid', 'The quantity must be between 1 and '.self::MAX_QTY.'.', 422, 'qty');
        }
    }

    /** Appends to the outbox (inside the caller's transaction). Returns the operation's sequence number. */
    private function record(string $type, ?int $userId, int $deviceId, array $refs, array $payload, string $idempotencyKey): int
    {
        return $this->store->addOperation([
            'op_id' => $this->uuid(), 'idempotency_key' => $idempotencyKey, 'type' => $type, 'user_id' => $userId, 'device_id' => $deviceId,
            'occurred_at' => $this->now()->format('Y-m-d\TH:i:s.vP'), 'business_date' => $this->businessDate(), 'refs' => $refs, 'payload' => $payload,
        ]);
    }

    public function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr(ord($b[6]) & 0x0F | 0x40);
        $b[8] = chr(ord($b[8]) & 0x3F | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
