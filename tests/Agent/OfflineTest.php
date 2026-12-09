<?php

namespace Tests\Agent;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use PiliAgent\Agent;
use PiliAgent\Lan\LanServer;
use PiliAgent\Lan\Network;
use PiliAgent\Logger;
use PiliAgent\Offline\LocalPrinting;
use PiliAgent\Offline\OfflineError;
use PiliAgent\Offline\OfflinePos;
use PiliAgent\Offline\OfflineStore;
use PiliAgent\Offline\Sync;
use PiliAgent\Store\LocalStore;
use PiliAgent\Transport\ParallelSender;

/**
 * Phase 7, agent side: offline POS rules, durable outbox, LAN security, local printing with crash recovery,
 * and synchronisation (oldest first, lost answers, conflicts, tickets printed once).
 */
class OfflineTest extends TestCase
{
    private string $dir;

    private OfflineStore $store;

    private FakeCloud $cloud;

    private DateTimeImmutable $now;

    /** @var list<FakePrinter> */
    private array $printers = [];

    private const DEVICE_KEY = 'devicekeydevicekeydevicekey123456';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/pili-offline-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->store = new OfflineStore($this->dir.'/offline.sqlite');
        $this->cloud = new FakeCloud;
        $this->now = new DateTimeImmutable('2026-12-01 20:00', new DateTimeZone('Africa/Kigali'));
    }

    protected function tearDown(): void
    {
        foreach ($this->printers as $p) {
            $p->stop();
        }
        unset($this->store);
        gc_collect_cycles();
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function pos(): OfflinePos
    {
        return new OfflinePos($this->store, fn () => $this->now);
    }

    /** A venue: waiter Ana (PIN 1234, serves T1), cashier Ben (PIN 5678, till open), kitchen and cashier printers. */
    private function snapshot(int $kitchenPort = 9, int $tillPort = 9, array $overrides = []): array
    {
        $at = $this->now->format(DATE_ATOM);

        return array_replace_recursive([
            'version' => 'v1', 'generated_at' => $at, 'valid_until' => $this->now->modify('+72 hours')->format(DATE_ATOM),
            'settings' => ['venue_name' => 'Chez Test', 'phone' => null, 'receipt_footer' => null, 'currency' => 'RWF', 'ticket_locale' => 'en', 'default_locale' => 'en',
                'service_charge_bp' => 1000, 'tips_enabled' => false, 'idle_timeout_minutes' => 15, 'day_starts_hour' => 5, 'timezone' => 'Africa/Kigali', 'last_closed_date' => '2026-11-30'],
            'users' => [
                ['id' => 1, 'name' => 'Ana', 'username' => 'ana', 'pin_hash' => password_hash('1234', PASSWORD_BCRYPT), 'locale' => 'en', 'is_owner' => false, 'role' => null,
                    'permissions' => ['tables.view_assigned', 'orders.create', 'orders.edit_draft', 'orders.void_draft', 'orders.send', 'bills.print'], 'locked_until' => null],
                ['id' => 2, 'name' => 'Ben', 'username' => 'ben', 'pin_hash' => password_hash('5678', PASSWORD_BCRYPT), 'locale' => 'fr', 'is_owner' => false, 'role' => null,
                    'permissions' => ['tables.view_all', 'orders.view_all', 'bills.print', 'payments.take'], 'locked_until' => null],
            ],
            'devices' => [['id' => 5, 'name' => 'Tablet', 'key_hash' => hash('sha256', self::DEVICE_KEY)]],
            'tables' => [['id' => 10, 'name' => 'T1', 'area' => 'Terrace', 'seats' => 4, 'assigned_user_id' => 1], ['id' => 11, 'name' => 'T2', 'area' => 'Terrace', 'seats' => 2, 'assigned_user_id' => null]],
            'printers' => [
                ['id' => 1, 'name' => 'Kitchen', 'ip' => '127.0.0.1', 'port' => $kitchenPort, 'paper_mm' => 80, 'codepage' => 'cp858', 'active' => true, 'is_cashier' => false, 'fallback_printer_id' => 2],
                ['id' => 2, 'name' => 'Till', 'ip' => '127.0.0.1', 'port' => $tillPort, 'paper_mm' => 80, 'codepage' => 'cp858', 'active' => true, 'is_cashier' => true, 'fallback_printer_id' => null],
            ],
            'departments' => [['id' => 1, 'name' => 'Kitchen', 'printer_id' => 1, 'active' => true]],
            'menu' => [['id' => 1, 'name' => 'Food', 'categories' => [['id' => 1, 'name' => 'Mains', 'items' => [
                ['id' => 100, 'name' => 'Brochette', 'department_id' => 1, 'base_price' => 3500, 'prices' => [
                    ['from' => $at, 'base_price' => 3500, 'unit_price' => 3500, 'price_rule_id' => null, 'sponsor_id' => null, 'pricing' => null],
                    // Happy hour from 21:00: the price the cloud computed in advance.
                    ['from' => $this->now->modify('+1 hour')->format(DATE_ATOM), 'base_price' => 3500, 'unit_price' => 3000, 'price_rule_id' => 9, 'sponsor_id' => null, 'pricing' => ['rule' => 'Happy hour']],
                ]],
            ]]]]],
            'shifts' => [['id' => 1, 'user_id' => 2, 'opening_float' => 10000]],
            'orders' => [],
        ], $overrides);
    }

    private function printer(): FakePrinter
    {
        return $this->printers[] = new FakePrinter;
    }

    private function agent(): Agent
    {
        $log = new Logger(null);
        $sender = new ParallelSender(connectTimeout: 1);
        $this->cloud->printers = [];

        return new Agent($this->cloud, new LocalStore($this->dir.'/agent.sqlite'), $sender, $log, heartbeatSeconds: 3600,
            sync: new Sync($this->cloud, $this->store, $log), localPrinting: new LocalPrinting($this->store, $sender, $log));
    }

    private function user(int $id): array
    {
        return $this->pos()->user($id);
    }

    /** Ana opens T1, adds 2 Brochette, sends. Returns the order key. */
    private function sentOrder(): string
    {
        $pos = $this->pos();
        $order = $pos->openOrder($this->user(1), 5, 10, $pos->uuid());
        $pos->addLine($this->user(1), 5, $order['key'], 100, 2, 'no onions', $pos->uuid());
        $pos->send($this->user(1), 5, $order['key'], $pos->uuid());

        return $order['key'];
    }

    private function lan(array $config = []): LanServer
    {
        return new LanServer($this->pos(), $this->store, $config + ['listen' => '127.0.0.1:0', 'tls_cert' => null, 'tls_key' => null,
            'allowed_origins' => ['https://pos.example.com'], 'allowed_networks' => Network::DEFAULT_ALLOWED], new Logger(null));
    }

    private function call(LanServer $lan, string $method, string $path, array $body = [], ?string $token = null, string $ip = '192.168.1.20', array $headers = []): array
    {
        $headers += ['x-pili-device' => '5.'.self::DEVICE_KEY, 'origin' => 'https://pos.example.com'];
        if ($token) {
            $headers['authorization'] = "Bearer {$token}";
        }
        [$status, $extra, $data] = $lan->handle($method, $path, $headers, $body ? json_encode($body) : '', $ip);

        return [$status, $data, $extra];
    }

    // ── Offline POS rules ──

    public function test_an_order_taken_offline_is_saved_with_its_outbox_operations_and_tickets_in_one_go(): void
    {
        $this->store->saveSnapshot($this->snapshot());
        $key = $this->sentOrder();

        $doc = $this->store->order($key);
        $this->assertSame(['L1', 'sent', 2, 3500, '2026-12-01'], [$doc['number'], $doc['lines'][0]['status'], $doc['lines'][0]['qty'], $doc['lines'][0]['unit_price'], $doc['business_date']]);
        $ops = array_reverse($this->store->recentOperations());
        $this->assertSame(['order.open', 'order.add_line', 'order.send'], array_column($ops, 'type'));
        $this->assertSame(['1', '1', '1'], array_map('strval', array_column($ops, 'user_id')));
        $this->assertSame('2026-12-01T20:00:00.000+02:00', $ops[0]['occurred_at']);
        $jobs = $this->store->recentJobs();
        $this->assertCount(1, $jobs);
        $this->assertSame(['order', 1, 'queued'], [$jobs[0]['kind'], (int) $jobs[0]['printer_id'], $jobs[0]['state']]);

        // After 05:00 the business day changes; before it, night sales still belong to the evening.
        $this->now = new DateTimeImmutable('2026-12-02 01:30', new DateTimeZone('Africa/Kigali'));
        $this->assertSame('2026-12-01', $this->pos()->businessDate());
        $this->now = new DateTimeImmutable('2026-12-02 05:30', new DateTimeZone('Africa/Kigali'));
        $this->assertSame('2026-12-02', $this->pos()->businessDate());
    }

    public function test_prices_come_from_the_cloud_timeline_and_permissions_and_tables_are_enforced(): void
    {
        $this->store->saveSnapshot($this->snapshot());
        $pos = $this->pos();
        $order = $pos->openOrder($this->user(1), 5, 10, $pos->uuid());

        $this->now = $this->now->modify('+70 minutes'); // happy hour
        $doc = $pos->addLine($this->user(1), 5, $order['key'], 100, 1, null, $pos->uuid());
        $this->assertSame([3000, 'Happy hour'], [$doc['lines'][0]['unit_price'], $doc['lines'][0]['price_rule']]);

        $refused = function (callable $fn, string $code) {
            try {
                $fn();
                $this->fail("Expected {$code}");
            } catch (OfflineError $e) {
                $this->assertSame($code, $e->codeName);
            }
        };
        $refused(fn () => $pos->openOrder($this->user(1), 5, 11, $pos->uuid()), 'forbidden'); // T2 is not Ana's
        $refused(fn () => $pos->openOrder($this->user(2), 5, 11, $pos->uuid()), 'forbidden'); // Ben cannot create orders
        $refused(fn () => $pos->addLine($this->user(1), 5, $order['key'], 999, 1, null, $pos->uuid()), 'item_unavailable');
        $refused(fn () => $pos->addLine($this->user(1), 5, $order['key'], 100, 0, null, $pos->uuid()), 'invalid');
        $refused(fn () => $pos->cash($this->user(1), 5, $order['key'], 'x', 100, 100, $pos->uuid()), 'forbidden');
        $refused(fn () => $pos->bill($this->user(1), 5, $order['key'], $pos->uuid()), 'unsent_items');

        // After 72 hours without the cloud, nothing more is sold on old prices.
        $this->now = $this->now->modify('+73 hours');
        $refused(fn () => $pos->addLine($this->user(1), 5, $order['key'], 100, 1, null, $pos->uuid()), 'snapshot_expired');
    }

    public function test_draft_items_can_change_sent_items_cannot_and_a_repeated_request_changes_nothing(): void
    {
        $this->store->saveSnapshot($this->snapshot());
        $pos = $this->pos();
        $order = $pos->openOrder($this->user(1), 5, 10, $pos->uuid());
        $lineUuid = $pos->uuid();
        $pos->addLine($this->user(1), 5, $order['key'], 100, 1, null, $lineUuid);
        $pos->addLine($this->user(1), 5, $order['key'], 100, 1, null, $lineUuid); // device retry: same uuid
        $this->assertCount(1, $this->store->order($order['key'])['lines']);

        $change = $pos->uuid();
        $pos->updateLine($this->user(1), 5, $order['key'], $lineUuid, ['qty' => 3], $change);
        $pos->updateLine($this->user(1), 5, $order['key'], $lineUuid, ['qty' => 5], $change); // retry: ignored
        $this->assertSame(3, $this->store->order($order['key'])['lines'][0]['qty']);

        $pos->send($this->user(1), 5, $order['key'], $pos->uuid());
        try {
            $pos->removeLine($this->user(1), 5, $order['key'], $lineUuid, $pos->uuid());
            $this->fail('A sent item cannot be removed offline.');
        } catch (OfflineError $e) {
            $this->assertSame('line_sent', $e->codeName);
        }
        $this->assertSame(['order.open', 'order.add_line', 'order.update_line', 'order.send'], array_column(array_reverse($this->store->recentOperations()), 'type'));
    }

    public function test_bill_and_cash_payment_print_locally_and_close_the_order(): void
    {
        $this->store->saveSnapshot($this->snapshot());
        $pos = $this->pos();
        $key = $this->sentOrder();
        $doc = $pos->bill($this->user(2), 5, $key, $pos->uuid());
        $bill = $doc['bills'][0];
        $this->assertSame([7000, 700, 7700, 'billed'], [$bill['subtotal'], $bill['service_charge'], $bill['total'], $doc['status']]);

        try {
            $pos->bill($this->user(2), 5, $key, $pos->uuid());
            $this->fail('Only one offline bill.');
        } catch (OfflineError $e) {
            $this->assertSame('offline_bill_exists', $e->codeName);
        }
        try {
            $pos->cash($this->user(2), 5, $key, $bill['key'], 8000, 10000, $pos->uuid());
            $this->fail('More than the balance.');
        } catch (OfflineError $e) {
            $this->assertSame('invalid', $e->codeName);
        }
        $doc = $pos->cash($this->user(2), 5, $key, $bill['key'], 7700, 10000, $pos->uuid());
        $this->assertSame(['paid', 'paid', 2300], [$doc['status'], $doc['bills'][0]['status'], $doc['bills'][0]['payments'][0]['change']]);
        $this->assertNull($this->store->activeOrderOfTable(10), 'the table is free');
        $this->assertSame(['order', 'bill', 'receipt'], array_reverse(array_column($this->store->recentJobs(), 'kind')));

        // A cashier without an open till cannot take cash offline (a shift cannot be opened without the cloud).
        $this->store->saveSnapshot($this->snapshot(overrides: ['shifts' => [['id' => 1, 'user_id' => 99, 'opening_float' => 0]]]));
        try {
            $this->pos()->cash($this->user(2), 5, $key, $bill['key'], 1, 1, $this->pos()->uuid());
            $this->fail('No open shift.');
        } catch (OfflineError $e) {
            $this->assertSame('no_open_shift', $e->codeName);
        }
    }

    // ── LAN service ──

    public function test_the_lan_service_needs_the_venue_network_a_known_device_and_a_pin_session(): void
    {
        $this->store->saveSnapshot($this->snapshot());
        $lan = $this->lan();

        $this->assertSame(403, $this->call($lan, 'GET', '/v1/health', ip: '8.8.8.8')[0]);
        $this->assertSame(403, $this->call($lan, 'GET', '/v1/health', headers: ['origin' => 'https://evil.example'])[0]);
        [$status, $body, $headers] = $this->call($lan, 'OPTIONS', '/v1/login');
        $this->assertSame([204, 'https://pos.example.com', 'true'], [$status, $headers['Access-Control-Allow-Origin'], $headers['Access-Control-Allow-Private-Network']]);
        $this->assertSame(['ok' => true, 'service' => 'pili-agent'], $this->call($lan, 'GET', '/v1/health', headers: ['x-pili-device' => ''])[1]);
        $this->assertSame('device_unknown', $this->call($lan, 'POST', '/v1/login', ['username' => 'ana', 'pin' => '1234'], headers: ['x-pili-device' => '5.wrongkeywrongkeywrongkey'])[1]['code']);
        $this->assertSame(401, $this->call($lan, 'GET', '/v1/tables')[0]);

        [$status, $login] = $this->call($lan, 'POST', '/v1/login', ['username' => 'ana', 'pin' => '1234']);
        $this->assertSame([200, 'Ana'], [$status, $login['user']['name']]);
        [$status, $tables] = $this->call($lan, 'GET', '/v1/tables', token: $login['token']);
        $this->assertSame([200, ['T1']], [$status, array_column($tables['data'], 'name')], 'a waiter sees only assigned tables');

        // The session belongs to the device it was opened on.
        $this->store->saveSnapshot($this->snapshot(overrides: ['devices' => [['id' => 6, 'name' => 'Other', 'key_hash' => hash('sha256', 'otherkeyotherkeyotherkey1')]]]));
        $this->assertSame(401, $this->call($lan, 'GET', '/v1/tables', token: $login['token'], headers: ['x-pili-device' => '6.otherkeyotherkeyotherkey1'])[0]);

        // A device switched off in the cloud is refused at the next snapshot.
        $this->assertSame('device_unknown', $this->call($lan, 'GET', '/v1/tables', token: $login['token'])[1]['code']);
    }

    public function test_five_wrong_pins_lock_the_username_for_fifteen_minutes_and_are_recorded(): void
    {
        $this->store->saveSnapshot($this->snapshot());
        $lan = $this->lan();
        for ($i = 1; $i <= 4; $i++) {
            $this->assertSame('bad_credentials', $this->call($lan, 'POST', '/v1/login', ['username' => 'ana', 'pin' => '0000'])[1]['code']);
        }
        $this->assertSame([423, 'locked'], [($r = $this->call($lan, 'POST', '/v1/login', ['username' => 'ana', 'pin' => '0000']))[0], $r[1]['code']]);
        $this->assertSame('locked', $this->call($lan, 'POST', '/v1/login', ['username' => 'ana', 'pin' => '1234'])[1]['code'], 'even the right PIN');
        $this->assertSame(200, $this->call($lan, 'POST', '/v1/login', ['username' => 'ben', 'pin' => '5678'])[0], 'other people are not affected');

        $types = array_column($this->store->recentOperations(), 'type');
        $this->assertSame(5, count(array_filter($types, fn ($t) => $t === 'auth.login_failed')));
        // Random operation ids are left out: one can contain "0000" by chance.
        $stored = array_map(fn (array $op) => array_diff_key($op, ['op_id' => true]), $this->store->recentOperations());
        $this->assertStringNotContainsString('0000', json_encode($stored), 'PINs are never stored');

        // A user switched off in the cloud is absent from the snapshot: refused.
        $this->store->saveSnapshot($this->snapshot(overrides: ['users' => [1 => ['username' => 'ben-old']]]));
        $this->assertSame('bad_credentials', $this->call($lan, 'POST', '/v1/login', ['username' => 'ben', 'pin' => '5678'])[1]['code']);
    }

    public function test_the_lan_service_runs_a_full_offline_service_and_rejects_bad_input(): void
    {
        $this->store->saveSnapshot($this->snapshot());
        $lan = $this->lan();
        $ana = $this->call($lan, 'POST', '/v1/login', ['username' => 'ana', 'pin' => '1234'])[1]['token'];
        $uuid = fn () => $this->pos()->uuid();

        [$status, $order] = $this->call($lan, 'POST', '/v1/tables/10/order', ['uuid' => $uuid()], $ana);
        $this->assertSame(201, $status);
        $this->assertSame(422, $this->call($lan, 'POST', "/v1/orders/{$order['key']}/lines", ['uuid' => $uuid(), 'item_id' => '100', 'qty' => 1], $ana)[0]);
        $this->assertSame(422, $this->call($lan, 'POST', "/v1/orders/{$order['key']}/lines", ['uuid' => 'nope', 'item_id' => 100, 'qty' => 1], $ana)[0]);
        $this->assertSame(422, $lan->handle('POST', '/v1/login', ['x-pili-device' => '5.'.self::DEVICE_KEY], '{bad', '127.0.0.1')[0]);
        [, $order] = $this->call($lan, 'POST', "/v1/orders/{$order['key']}/lines", ['uuid' => $uuid(), 'item_id' => 100, 'qty' => 2, 'note' => ' well done '], $ana);
        $this->assertSame('well done', $order['lines'][0]['note']);
        [$status] = $this->call($lan, 'POST', "/v1/orders/{$order['key']}/send", ['uuid' => $uuid()], $ana);
        $this->assertSame(201, $status);
        $this->assertSame('not_available_offline', $this->call($lan, 'POST', "/v1/orders/{$order['key']}/void", [], $ana)[1]['code']);

        $ben = $this->call($lan, 'POST', '/v1/login', ['username' => 'ben', 'pin' => '5678'])[1]['token'];
        [, $order] = $this->call($lan, 'POST', "/v1/orders/{$order['key']}/bill", ['uuid' => $uuid()], $ben);
        [$status, $order] = $this->call($lan, 'POST', "/v1/orders/{$order['key']}/bills/{$order['bills'][0]['key']}/cash", ['uuid' => $uuid(), 'amount' => 7700, 'tendered' => 10000], $ben);
        $this->assertSame([201, 'paid'], [$status, $order['status']]);
        $this->assertSame(1, $this->call($lan, 'GET', '/v1/health')[1]['pending'] >= 1 ? 1 : 0);
        $this->assertSame(200, $this->call($lan, 'POST', '/v1/logout', [], $ben)[0]);
        $this->assertSame(401, $this->call($lan, 'GET', '/v1/me', [], $ben)[0]);
    }

    // ── Printing and synchronisation ──

    public function test_tickets_print_without_the_cloud_and_sync_sends_operations_in_order_with_the_printed_printers(): void
    {
        $kitchen = $this->printer();
        $till = $this->printer();
        $this->store->saveSnapshot($this->snapshot($kitchen->port, $till->port));
        $this->cloud->offline = true;
        $agent = $this->agent();
        $agent->start();
        $key = $this->sentOrder();

        $agent->tick();
        $tickets = $kitchen->received();
        $this->assertCount(1, $tickets);
        $this->assertStringContainsString('OFFLINE', $tickets[0]);
        $this->assertStringContainsString('2 x Brochette', $tickets[0]);
        $this->assertStringContainsString('#L1', $tickets[0]);
        $this->assertSame(3, $this->store->pendingCount(), 'nothing lost while the internet is down');
        $this->assertSame([], $this->cloud->pushed);

        // Internet back.
        $this->cloud->offline = false;
        $this->cloud->snapshotData = $this->snapshot($kitchen->port, $till->port);
        $agent = $this->agent(); // restarted, or 10 s later: the next snapshot pull succeeds
        $agent->tick();
        $this->assertSame(['order.open', 'order.add_line', 'order.send'], array_column($this->cloud->pushed[0], 'type'));
        $this->assertSame([1, 2, 3], array_column($this->cloud->pushed[0], 'sequence'));
        $this->assertSame([1], $this->cloud->pushed[0][2]['payload']['printed_printer_ids']);
        $this->assertSame(1, $this->cloud->pushed[0][0]['user_id']);
        $this->assertSame(0, $this->store->pendingCount());
        $this->assertCount(1, $kitchen->received(), 'printed once');
    }

    public function test_a_lost_answer_is_resent_and_a_send_waits_for_its_tickets(): void
    {
        $this->store->saveSnapshot($this->snapshot(9, 9)); // port 9: nothing listens, printing fails
        $this->sentOrder();
        $sync = new Sync($this->cloud, $this->store, new Logger(null));

        // The cloud processed only the first operation before the connection dropped.
        $this->cloud->answer = fn ($op) => $op['sequence'] === 1 ? ['op_id' => $op['op_id'], 'status' => 'applied'] : ['op_id' => $op['op_id'], 'status' => 'lost'];
        $sync->push();
        $this->assertSame(2, $this->store->pendingCount());
        $this->assertSame(['order.open', 'order.add_line'], array_column($this->cloud->pushed[0], 'type'), 'the send waits until its ticket was tried');

        // The ticket was tried and failed: the cloud now gets the send, with no printed printer, and prints it itself.
        $job = $this->store->recentJobs()[0];
        $this->store->setJob((int) $job['id'], ['state' => 'failed', 'attempts' => 1]);
        $this->cloud->answer = null;
        $sync->push();
        $last = end($this->cloud->pushed);
        $this->assertSame(['order.add_line', 'order.send'], array_column($last, 'type'));
        $this->assertSame([], $last[1]['payload']['printed_printer_ids']);
        $this->assertSame('handed_over', $this->store->recentJobs()[0]['state'], 'not printed twice: the cloud owns it now');
        $this->assertSame(0, $this->store->pendingCount());
    }

    public function test_conflicts_are_final_here_and_venue_orders_are_kept_until_everything_is_sent(): void
    {
        $this->store->saveSnapshot($this->snapshot());
        $key = $this->sentOrder();
        $this->store->setJob((int) $this->store->recentJobs()[0]['id'], ['state' => 'printed']);

        // The cloud snapshot does not know the offline order yet: the venue copy is kept.
        $this->assertFalse($this->store->saveSnapshot($this->snapshot()));
        $this->assertNotNull($this->store->order($key));

        $this->cloud->answer = fn ($op) => ['op_id' => $op['op_id'], 'status' => $op['type'] === 'order.open' ? 'conflict' : 'applied', 'conflict' => 'table_busy'];
        (new Sync($this->cloud, $this->store, new Logger(null)))->push();
        $this->assertSame(0, $this->store->pendingCount());
        $this->assertSame(1, $this->store->failedCount());
        $this->assertTrue($this->store->saveSnapshot($this->snapshot()), 'now the cloud copy replaces the venue copy');
        $this->assertNull($this->store->order($key));
    }

    public function test_the_whole_queue_backs_off_when_the_cloud_is_unreachable_and_the_heartbeat_reports_it(): void
    {
        $this->store->saveSnapshot($this->snapshot());
        $pos = $this->pos();
        $pos->openOrder($this->user(1), 5, 10, $pos->uuid());
        $this->cloud->offline = true;
        $sync = new Sync($this->cloud, $this->store, new Logger(null));
        $sync->push();
        $sync->push(); // backing off: not even tried
        $this->assertSame([], $this->cloud->pushed);
        $this->assertSame(1, (int) $this->store->recentOperations()[0]['retries']);
        $this->assertSame(['offline_pending' => 1, 'offline_failed' => 0, 'offline_oldest_date' => '2026-12-01'], $sync->report());
    }

    public function test_after_a_crash_while_printing_the_ticket_is_printed_again_with_a_duplicate_warning(): void
    {
        $kitchen = $this->printer();
        $this->store->saveSnapshot($this->snapshot($kitchen->port, $kitchen->port));
        $this->sentOrder();
        $job = $this->store->recentJobs()[0];
        $this->store->setJob((int) $job['id'], ['state' => 'printing', 'attempts' => 1]); // the agent died here

        $this->cloud->offline = true;
        $agent = $this->agent();
        $agent->start();
        $agent->tick();
        $text = $kitchen->received()[0];
        $this->assertStringContainsString('CHECK FOR A DUPLICATE', $text);
        $this->assertSame('printed', $this->store->recentJobs()[0]['state']);
    }

    public function test_a_failing_printer_hands_its_tickets_to_the_backup_printer(): void
    {
        $till = $this->printer();
        $this->store->saveSnapshot($this->snapshot(9, $till->port)); // kitchen unreachable, backup = till
        $this->sentOrder();
        $this->cloud->offline = true;
        $printing = new LocalPrinting($this->store, new ParallelSender(connectTimeout: 0.5), new Logger(null));
        for ($i = 0; $i < 4; $i++) {
            $printing->tick();
            $id = (int) $this->store->recentJobs()[0]['id'];
            if ($this->store->recentJobs()[0]['state'] !== 'printed') {
                $this->store->setJob($id, ['next_try_at' => 0]);
            }
        }
        $text = $till->received()[0];
        $this->assertStringContainsString('PRINTED HERE INSTEAD OF Kitchen', $text);
        $this->assertSame('printed', $this->store->recentJobs()[0]['state']);
    }

    // ── Provisional stock (phase 8) ──

    /** Beef: 10 kg in the cloud at 20:00 (alert at 9.7 kg); Brochette uses 200 g (recipe version 3). Ben may see stock. */
    private function stockSnapshot(): array
    {
        return $this->snapshot(9, 9, [
            'users' => [1 => ['permissions' => ['tables.view_all', 'orders.view_all', 'orders.create', 'orders.send', 'bills.print', 'payments.take', 'stock.view']]],
            'stock' => ['as_of' => $this->now->format(DATE_ATOM),
                'items' => [
                    ['id' => 7, 'name' => 'Beef', 'unit' => 'kg', 'factor' => 1000, 'balance' => 10_000_000, 'min_level' => 9_700_000, 'status' => 'ok'],
                    ['id' => 8, 'name' => 'Salt', 'unit' => 'g', 'factor' => 1, 'balance' => 0, 'min_level' => null, 'status' => 'unknown'],
                ],
                'recipes' => [100 => ['version_id' => 3, 'lines' => [['stock_item_id' => 7, 'quantity' => 200_000]]]],
            ],
        ]);
    }

    public function test_an_offline_send_records_provisional_stock_with_its_recipe_and_keeps_it_through_a_restart(): void
    {
        $this->store->saveSnapshot($this->stockSnapshot());
        $key = $this->sentOrder(); // 2 Brochette = 400 g
        $send = $this->store->db->query("SELECT payload FROM outbox WHERE type = 'order.send'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame([3], array_values(json_decode($send['payload'], true)['recipes']), 'the cloud is told which recipe was used');

        // A repeated Send request changes nothing; Ben's order on T2 (3 Brochette = 600 g) adds its own use.
        $pos = $this->pos();
        $pos->send($this->user(1), 5, $key, json_decode($send['payload'], true)['send_uuid']);
        $t2 = $pos->openOrder($this->user(2), 5, 11, $pos->uuid());
        $pos->addLine($this->user(2), 5, $t2['key'], 100, 3, null, $pos->uuid());
        $pos->send($this->user(2), 5, $t2['key'], $pos->uuid());

        try {
            $pos->stock($this->user(1));
            $this->fail('Ana has no stock.view');
        } catch (OfflineError $e) {
            $this->assertSame(403, $e->status);
        }

        unset($this->store);
        $this->store = new OfflineStore($this->dir.'/offline.sqlite'); // the agent restarts
        $beef = fn () => $this->pos()->stock($this->user(2))['items'][0];
        $this->assertSame($this->now->format(DATE_ATOM), $this->pos()->stock($this->user(2))['as_of'], 'the age of the levels is always shown');
        $this->assertSame(['10', '1', '9', true], [$beef()['last_known'], $beef()['used_offline'], $beef()['estimate'], $beef()['low']]);
        $this->assertNull($this->pos()->stock($this->user(2))['items'][1]['estimate'], 'an item never counted has no estimate, not zero');

        // Synced: still subtracted until a snapshot taken after the sync brings the cloud's own level.
        foreach ($this->store->recentJobs() as $job) {
            $this->store->setJob((int) $job['id'], ['state' => 'printed']);
        }
        (new Sync($this->cloud, $this->store, new Logger(null)))->push();
        $this->assertSame(0, $this->store->pendingCount());
        $this->assertSame('1', $beef()['used_offline']);
        usleep(10_000);
        $this->store->saveSnapshot(array_replace_recursive($this->stockSnapshot(), ['stock' => ['items' => [0 => ['balance' => 9_000_000]]]]));
        $this->assertSame(['9', '0', '9'], [$beef()['last_known'], $beef()['used_offline'], $beef()['estimate']]);
    }

    public function test_a_send_without_stock_data_still_works_and_uses_nothing(): void
    {
        $this->store->saveSnapshot($this->snapshot()); // a cloud without phase 8
        $this->sentOrder();
        $send = $this->store->db->query("SELECT payload FROM outbox WHERE type = 'order.send'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame([null], array_values(json_decode($send['payload'], true)['recipes']));
        $this->assertSame([], $this->store->stockUsedSinceSnapshot());
    }

    // ── 2026-12-07: Send note, voids of sent items and table moves offline ──

    /** @return list<array<string, mixed>> local print payloads, oldest first */
    private function jobPayloads(): array
    {
        return array_map(fn ($p) => json_decode($p, true), $this->store->db->query('SELECT payload FROM local_jobs ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function lastOperation(): array
    {
        $op = $this->store->db->query('SELECT type, payload FROM outbox ORDER BY seq DESC LIMIT 1')->fetch(\PDO::FETCH_ASSOC);

        return [$op['type'], json_decode($op['payload'], true)];
    }

    /** Ana may also void sent items and move orders; the venue has two void reasons. */
    private function correctionsSnapshot(bool $stock = false): array
    {
        $ana = ['tables.view_all', 'orders.create', 'orders.edit_draft', 'orders.void_draft', 'orders.send', 'orders.void_sent', 'orders.transfer', 'bills.print', 'stock.view'];
        $snapshot = $stock ? $this->stockSnapshot() : $this->snapshot();
        $snapshot['users'][0]['permissions'] = $ana;
        $snapshot['void_reasons'] = [['id' => 1, 'name' => 'Spilled'], ['id' => 2, 'name' => 'Customer changed mind']];

        return $snapshot;
    }

    public function test_the_note_for_the_whole_send_prints_on_every_ticket_offline(): void
    {
        $this->store->saveSnapshot($this->snapshot());
        $pos = $this->pos();
        $order = $pos->openOrder($this->user(1), 5, 10, $pos->uuid());
        $pos->addLine($this->user(1), 5, $order['key'], 100, 1, null, $pos->uuid());
        $pos->send($this->user(1), 5, $order['key'], $pos->uuid(), '  Serve together ');

        $this->assertSame('Serve together', $this->jobPayloads()[0]['note']);
        $this->assertSame(['order.send', 'Serve together'], [$this->lastOperation()[0], $this->lastOperation()[1]['note']]);
    }

    public function test_sent_items_are_voided_offline_with_a_reason_a_cancel_ticket_and_the_stock_choice_only_for_counted_stock(): void
    {
        $this->store->saveSnapshot($this->correctionsSnapshot(stock: true)); // Brochette uses 200 g of beef
        $key = $this->sentOrder(); // 2 Brochette sent
        $pos = $this->pos();
        $line = $this->store->order($key)['lines'][0];
        $this->assertTrue($line['has_stock']);
        $refused = function (array $in, string $field) use ($pos, $key, $line) {
            try {
                $pos->voidSent($this->user(1), 5, $key, $line['key'], $in, $pos->uuid());
                $this->fail("Accepted without a valid {$field}.");
            } catch (OfflineError $e) {
                $this->assertSame([422, $field], [$e->status, $e->field]);
            }
        };
        $refused(['qty' => 1, 'void_reason_id' => 1], 'disposition');
        $refused(['qty' => 1, 'reason_text' => 'no', 'disposition' => 'waste'], 'void_reason_id');
        $refused(['qty' => 1, 'void_reason_id' => 99, 'disposition' => 'waste'], 'void_reason_id');
        $refused(['qty' => 3, 'void_reason_id' => 1, 'disposition' => 'waste'], 'qty');

        $uuid = $pos->uuid();
        $doc = $pos->voidSent($this->user(1), 5, $key, $line['key'], ['qty' => 1, 'void_reason_id' => 1, 'disposition' => 'return_to_stock', 'note' => 'Table 1 asked'], $uuid);
        $pos->voidSent($this->user(1), 5, $key, $line['key'], ['qty' => 1, 'void_reason_id' => 1, 'disposition' => 'return_to_stock'], $uuid); // device retry
        $this->assertSame([1, 3500], [$doc['lines'][0]['qty'], $doc['total']]);
        [$type, $payload] = $this->lastOperation();
        $this->assertSame(['order.void_sent', 1, 1, null, 'return_to_stock', 'Table 1 asked'], [$type, $payload['qty'], $payload['void_reason_id'], $payload['reason_text'], $payload['disposition'], $payload['note']]);
        $cancel = $this->jobPayloads()[1];
        $this->assertSame(['void', [['qty' => 1, 'name' => 'Brochette']], 'Spilled', 'Ana'], [$cancel['type'], $cancel['lines'], $cancel['reason'], $cancel['voided_by']]);
        $this->assertSame('0.2', $pos->stock($this->user(1))['items'][0]['used_offline'], '400 g used, 200 g back to stock');

        // The last one, with a typed reason; then the line is gone.
        $doc = $pos->voidSent($this->user(1), 5, $key, $line['key'], ['qty' => 1, 'reason_text' => 'Dropped by the guest', 'disposition' => 'waste'], $pos->uuid());
        $this->assertSame([[], 'void'], [$doc['lines'], $doc['status']], 'nothing left: the order closes, like in the cloud');
        $this->assertSame('free', array_column($pos->tables($this->user(1)), 'status', 'name')['T1']);
        try {
            $pos->addLine($this->user(1), 5, $key, 100, 1, null, $pos->uuid());
            $this->fail('The cloud would refuse items on a closed order.');
        } catch (OfflineError $e) {
            $this->assertSame('order_closed', $e->codeName);
        }
        $this->assertSame([null, 'Dropped by the guest'], [$this->lastOperation()[1]['void_reason_id'], $this->lastOperation()[1]['reason_text']]);
        $this->assertSame('0.2', $pos->stock($this->user(1))['items'][0]['used_offline'], 'waste: the stock already left');
    }

    public function test_a_cancel_ticket_printed_offline_is_reported_to_the_cloud_so_it_never_prints_twice(): void
    {
        $kitchen = $this->printer();
        $snapshot = $this->correctionsSnapshot();
        $snapshot['printers'] = $this->snapshot($kitchen->port)['printers'];
        $this->store->saveSnapshot($snapshot);
        $this->cloud->offline = true;
        $agent = $this->agent();
        $agent->start();
        $key = $this->sentOrder();
        $pos = $this->pos();
        $line = $pos->order($this->user(1), $key)['lines'][0]['key'];
        $pos->voidSent($this->user(1), 5, $key, $line, ['qty' => 1, 'void_reason_id' => 1], $pos->uuid());
        $sync = new Sync($this->cloud, $this->store, new Logger(null));

        $this->cloud->offline = false;
        $sync->push();
        $this->assertNotContains('order.void_sent', array_column(array_merge(...$this->cloud->pushed), 'type'), 'the void waits until its ticket was tried');

        $this->cloud->offline = true;
        for ($i = 0; $i < 3; $i++) {
            $agent->tick();
        }
        $this->assertCount(2, $kitchen->received(), 'the order ticket and the CANCEL ticket');
        $this->cloud->offline = false;
        $this->store->db->exec('UPDATE outbox SET next_try_at = 0');
        $sync->push();
        $void = array_values(array_filter(array_merge(...$this->cloud->pushed), fn ($op) => $op['type'] === 'order.void_sent'));
        $this->assertSame([1], $void[0]['payload']['printed_printer_ids']);
    }

    public function test_a_void_offline_needs_the_permission_a_sent_line_and_no_bill(): void
    {
        $this->store->saveSnapshot($this->correctionsSnapshot());
        $key = $this->sentOrder();
        $pos = $this->pos();
        $line = $this->store->order($key)['lines'][0];
        $this->assertFalse($line['has_stock'], 'no stock data: nothing to choose');
        $attempt = function (array $user, string $code) use ($pos, $key, $line) {
            try {
                $pos->voidSent($user, 5, $key, $line['key'], ['qty' => 1, 'void_reason_id' => 2], $pos->uuid());
                $this->fail("Expected {$code}");
            } catch (OfflineError $e) {
                $this->assertSame($code, $e->codeName);
            }
        };
        $attempt($this->user(2), 'forbidden'); // Ben may not void

        $pos->bill($this->user(1), 5, $key, $pos->uuid());
        $attempt($this->user(1), 'void_needs_internet');
        $this->assertNotContains('order.void_sent', array_column($this->store->recentOperations(), 'type'));
    }

    public function test_an_order_moves_to_a_free_table_offline_and_is_never_merged(): void
    {
        $this->store->saveSnapshot($this->correctionsSnapshot());
        $key = $this->sentOrder(); // on T1
        $pos = $this->pos();
        try {
            $pos->transfer($this->user(1), 5, $key, 11, 'no', $pos->uuid());
            $this->fail('A reason is needed.');
        } catch (OfflineError $e) {
            $this->assertSame('reason', $e->field);
        }

        $doc = $pos->transfer($this->user(1), 5, $key, 11, 'Guests moved inside', $pos->uuid());
        $this->assertSame('T2', $doc['table']['name']);
        $status = array_column($pos->tables($this->user(1)), 'status', 'name');
        $this->assertSame(['T1' => 'free', 'T2' => 'open'], $status);
        [$type, $payload] = $this->lastOperation();
        $this->assertSame(['order.transfer', 11, 10, 'Guests moved inside'], [$type, $payload['table_id'], $payload['from_table_id'], $payload['reason']]);
        $this->assertSame([], array_filter($this->jobPayloads(), fn ($p) => $p['type'] !== 'order'), 'no ticket prints for a move');

        $other = $pos->openOrder($this->user(1), 5, 10, $pos->uuid());
        try {
            $pos->transfer($this->user(1), 5, $key, 10, 'Back outside', $pos->uuid());
            $this->fail('T1 has an order now.');
        } catch (OfflineError $e) {
            $this->assertSame('transfer_table_busy', $e->codeName);
        }
        $this->assertSame(10, $this->store->order($other['key'])['table']['id']);
    }

    public function test_the_lan_service_offers_the_send_note_voids_reasons_and_moves(): void
    {
        $this->store->saveSnapshot($this->correctionsSnapshot());
        $lan = $this->lan();
        $token = $this->call($lan, 'POST', '/v1/login', ['username' => 'ana', 'pin' => '1234'])[1]['token'];
        $uuid = fn () => $this->pos()->uuid();
        $this->assertSame(['Spilled', 'Customer changed mind'], array_column($this->call($lan, 'GET', '/v1/void-reasons', [], $token)[1]['data'], 'name'));

        $order = $this->call($lan, 'POST', '/v1/tables/10/order', ['uuid' => $uuid()], $token)[1];
        $this->call($lan, 'POST', "/v1/orders/{$order['key']}/lines", ['item_id' => 100, 'qty' => 2, 'uuid' => $uuid()], $token);
        $this->assertSame(422, $this->call($lan, 'POST', "/v1/orders/{$order['key']}/send", ['note' => str_repeat('x', 201), 'uuid' => $uuid()], $token)[0]);
        [$status, $sent] = $this->call($lan, 'POST', "/v1/orders/{$order['key']}/send", ['note' => 'Serve together', 'uuid' => $uuid()], $token);
        $this->assertSame(201, $status);

        [$status, $doc] = $this->call($lan, 'POST', "/v1/orders/{$order['key']}/lines/{$sent['lines'][0]['key']}/void", ['qty' => 1, 'reason_text' => 'Too slow', 'uuid' => $uuid()], $token);
        $this->assertSame([201, 1], [$status, $doc['lines'][0]['qty']]);
        [$status, $doc] = $this->call($lan, 'POST', "/v1/orders/{$order['key']}/transfer", ['table_id' => 11, 'reason' => 'Moved inside', 'uuid' => $uuid()], $token);
        $this->assertSame([200, 'T2'], [$status, $doc['table']['name']]);
    }

    public function test_networks_are_matched_by_cidr(): void
    {
        $this->assertTrue(Network::allowed('192.168.1.40', Network::DEFAULT_ALLOWED));
        $this->assertTrue(Network::allowed('::ffff:10.1.2.3', Network::DEFAULT_ALLOWED));
        $this->assertTrue(Network::allowed('172.31.255.1', Network::DEFAULT_ALLOWED));
        $this->assertFalse(Network::allowed('172.32.0.1', Network::DEFAULT_ALLOWED));
        $this->assertFalse(Network::allowed('41.186.1.1', Network::DEFAULT_ALLOWED));
        $this->assertFalse(Network::allowed('not-an-ip', Network::DEFAULT_ALLOWED));
        $this->assertTrue(Network::allowed('192.168.5.9', ['192.168.5.0/24']));
        $this->assertFalse(Network::allowed('192.168.6.9', ['192.168.5.0/24']));
    }
}
