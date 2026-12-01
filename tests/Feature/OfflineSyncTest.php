<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\DayClose;
use App\Models\Device;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PrintJob;
use App\Models\SyncOperation;
use App\Models\User;
use App\Services\Offline\OfflineReplay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/**
 * Phase 7, cloud side: snapshot for the venue agent, exactly-once replay of offline operations with their
 * original time and person, conflicts kept for a manager (never last-write-wins), and the close guards.
 */
class OfflineSyncTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    private string $token;

    private Agent $agent;

    private User $ownerUser;

    private Device $device;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // 20:00 in Kigali: the evening service of business day 2026-12-01.
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-01 20:00', 'Africa/Kigali'));
        $this->seedBilling();
        $this->seedControls();
        $this->ownerUser = $this->owner();
        $created = $this->actingAs($this->ownerUser)->postJson('/api/agents', ['name' => 'Bar PC'])->assertCreated();
        $this->token = $created->json('token');
        $this->agent = Agent::findOrFail($created->json('agent.id'));
        $key = $this->actingAs($this->waiterUser)->postJson('/api/devices', ['name' => 'Tablet 1'])->assertCreated();
        $this->device = Device::findOrFail($key->json('id'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function agentCall(string $method, string $uri, array $body = [], ?string $token = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $response = $this->flushHeaders()->withHeaders(['Accept' => 'application/json'])
            ->withToken($token ?? $this->token)->json($method, "/api/agent{$uri}", $body);
        $this->app['auth']->forgetGuards();
        $this->app['session.store']->flush();
        $this->flushHeaders()->withHeaders(['Referer' => 'http://localhost', 'Accept' => 'application/json']);

        return $response;
    }

    /** One operation as the agent records it (minutes after 20:00 on 2026-12-01). */
    private function op(string $type, User $user, array $payload, int $minute = 5, ?string $date = '2026-12-01'): array
    {
        return [
            'op_id' => (string) Str::uuid(), 'sequence' => ++$this->seq, 'type' => $type, 'user_id' => $user->id, 'device_id' => $this->device->id,
            'occurred_at' => CarbonImmutable::parse('2026-12-01 20:00', 'Africa/Kigali')->addMinutes($minute)->toIso8601String(),
            'business_date' => $date, 'payload' => $payload,
        ];
    }

    private function push(array $ops, array $extra = []): TestResponse
    {
        return $this->agentCall('POST', '/sync/operations', ['operations' => $ops, ...$extra]);
    }

    private function line(string $orderUuid, $item, int $qty, ?int $unit = null): array
    {
        return ['order' => ['uuid' => $orderUuid], 'line_uuid' => (string) Str::uuid(), 'item_id' => $item->id, 'department_id' => $item->department_id,
            'item_name' => $item->name, 'qty' => $qty, 'note' => null, 'base_price' => $item->base_price, 'unit_price' => $unit ?? $item->base_price];
    }

    /** The standard order taken offline on T1: open, 2 Brochette + 3 Primus + 1 Cake, sent. */
    private function offlineOrder(string $uuid): array
    {
        return [
            $this->op('order.open', $this->waiterUser, ['table_id' => $this->t1->id, 'order_uuid' => $uuid], 1),
            $this->op('order.add_line', $this->waiterUser, $this->line($uuid, $this->brochette, 2), 2),
            $this->op('order.add_line', $this->waiterUser, $this->line($uuid, $this->primus, 3), 2),
            $this->op('order.add_line', $this->waiterUser, $this->line($uuid, $this->cake, 1), 3),
            $this->op('order.send', $this->waiterUser, ['order' => ['uuid' => $uuid], 'send_uuid' => (string) Str::uuid(),
                'printed_printer_ids' => [$this->kitchenPrinter->id, $this->barPrinter->id]], 4),
        ];
    }

    // ── Snapshot and authentication ──

    public function test_the_snapshot_needs_the_agent_token_and_carries_pin_hashes_never_plain_pins(): void
    {
        $this->agentCall('GET', '/sync/snapshot', token: 'nope')->assertUnauthorized();
        $this->actingAs($this->ownerUser)->getJson('/api/agent/sync/snapshot')->assertForbidden();

        $snap = $this->agentCall('GET', '/sync/snapshot')->assertOk();
        $waiter = collect($snap->json('users'))->firstWhere('id', $this->waiterUser->id);
        $this->assertStringStartsWith('$2y$', $waiter['pin_hash']);
        $this->assertContains('orders.create', $waiter['permissions']);
        $this->assertSame($this->device->key_hash, collect($snap->json('devices'))->firstWhere('id', $this->device->id)['key_hash']);
        $this->assertSame($this->waiterUser->id, collect($snap->json('tables'))->firstWhere('id', $this->t1->id)['assigned_user_id']);
        $this->assertSame(1000, $snap->json('settings.service_charge_bp'));
        $brochette = collect($snap->json('menu'))->flatMap(fn ($m) => $m['categories'])->flatMap(fn ($c) => $c['items'])->firstWhere('id', $this->brochette->id);
        $this->assertSame(3500, $brochette['prices'][0]['unit_price']);
        $this->assertNotEmpty($snap->json('version'));

        // A switched-off person is not in the snapshot: the agent will refuse their PIN.
        $this->waiterUser->forceFill(['active' => false])->save();
        $this->assertNull(collect($this->agentCall('GET', '/sync/snapshot')->json('users'))->firstWhere('id', $this->waiterUser->id));
    }

    public function test_device_registration_returns_the_key_once_and_a_manager_can_switch_it_off(): void
    {
        $this->assertNull(AuditLog::where('action', 'device.registered')->first()?->after['key'] ?? null);
        $this->actingAs($this->waiterUser)->getJson('/api/devices')->assertForbidden();
        $list = $this->actingAs($this->ownerUser)->getJson('/api/devices')->assertOk();
        $this->assertStringNotContainsString($this->device->key_hash, $list->getContent());

        $this->postJson("/api/devices/{$this->device->id}/revoke")->assertOk();
        $this->assertFalse($this->device->fresh()->active);
        $this->assertSame([], $this->agentCall('GET', '/sync/snapshot')->json('devices'));
        $this->assertNotNull(AuditLog::where('action', 'device.revoked')->first());
    }

    // ── Replay ──

    public function test_an_offline_order_is_replayed_with_its_original_time_person_and_printed_tickets(): void
    {
        $uuid = (string) Str::uuid();
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-01 21:30', 'Africa/Kigali')); // internet back later

        $res = $this->push($this->offlineOrder($uuid), ['pending' => 0])->assertOk();
        $this->assertSame(['applied'], array_values(array_unique(array_column($res->json('results'), 'status'))));

        $order = Order::where('client_uuid', $uuid)->sole();
        $this->assertSame($this->waiterUser->id, $order->opened_by);
        $this->assertSame('2026-12-01 20:01', $order->created_at->setTimezone('Africa/Kigali')->format('Y-m-d H:i'));
        $this->assertSame(['sent', 'sent', 'sent'], OrderItem::where('order_id', $order->id)->pluck('status')->all());

        // Tickets were already printed by the venue agent: recorded, never printed a second time.
        $jobs = PrintJob::where('kind', 'order')->get();
        $this->assertCount(2, $jobs);
        $this->assertSame(['printed'], $jobs->pluck('status')->unique()->values()->all());

        $sent = AuditLog::where('action', 'order.sent')->sole();
        $this->assertSame($this->waiterUser->id, $sent->user_id, 'the waiter, not the agent, is the actor');
        $this->assertSame($res->json('results.4.op_id'), $sent->context['offline_op']);
        $this->assertSame($this->agent->id, $sent->context['agent_id']);
        $this->assertNotNull($this->agent->fresh()->last_sync_at);
    }

    public function test_bill_and_cash_payment_replay_and_the_bill_total_must_match_what_was_printed(): void
    {
        $uuid = (string) Str::uuid();
        $this->openShift($this->cashier);
        $this->push($this->offlineOrder($uuid))->assertOk();
        $billUuid = (string) Str::uuid();
        $payUuid = (string) Str::uuid();

        $res = $this->push([
            $this->op('bill.create', $this->waiterUser, ['order' => ['uuid' => $uuid], 'bill_uuid' => $billUuid, 'total' => 14_850,
                'printed_printer_ids' => [$this->cashierPrinter->id]], 10),
            $this->op('payment.cash', $this->cashier, ['bill' => ['uuid' => $billUuid], 'payment_uuid' => $payUuid, 'amount' => 14_850, 'tendered' => 20_000,
                'printed_printer_ids' => [$this->cashierPrinter->id]], 12),
        ])->assertOk();
        $this->assertSame(['applied', 'applied'], array_column($res->json('results'), 'status'));

        $bill = Bill::where('client_uuid', $billUuid)->sole();
        $this->assertSame(['paid', 14_850], [$bill->status, $bill->paid_total]);
        $payment = Payment::where('client_uuid', $payUuid)->sole();
        $this->assertSame([$this->cashier->id, 5_150], [$payment->recorded_by, $payment->change_given]);
        $this->assertSame('paid', Order::where('client_uuid', $uuid)->value('status'));
        $this->assertSame(0, PrintJob::where('status', '!=', 'printed')->count(), 'bill and receipt were printed at the venue');

        // A bill printed offline for a different amount is never silently accepted.
        $other = (string) Str::uuid();
        $ops = [
            $this->op('order.open', $this->waiterUser, ['table_id' => $this->t1->id, 'order_uuid' => $other], 20),
            $this->op('order.add_line', $this->waiterUser, $this->line($other, $this->primus, 1), 21),
            $this->op('order.send', $this->waiterUser, ['order' => ['uuid' => $other], 'send_uuid' => (string) Str::uuid()], 21),
            $this->op('bill.create', $this->waiterUser, ['order' => ['uuid' => $other], 'bill_uuid' => (string) Str::uuid(), 'total' => 1_500], 22),
        ];
        $res = $this->push($ops)->assertOk();
        $this->assertSame(['conflict', 'bill_differs'], [$res->json('results.3.status'), $res->json('results.3.conflict')]);
        $this->assertSame(0, Bill::where('client_uuid', $ops[3]['payload']['bill_uuid'])->count(), 'rolled back');
    }

    public function test_a_resent_operation_after_a_lost_answer_is_applied_only_once(): void
    {
        $uuid = (string) Str::uuid();
        $ops = $this->offlineOrder($uuid);
        $first = $this->push($ops)->assertOk()->json('results');
        $again = $this->push($ops)->assertOk()->json('results'); // the agent never got the first answer

        $this->assertEquals(array_column($first, 'result'), array_column($again, 'result'));
        $this->assertSame(1, Order::where('client_uuid', $uuid)->count());
        $this->assertSame(3, OrderItem::count());
        $this->assertSame(2, PrintJob::count());
        $this->assertSame(5, SyncOperation::count());
        $this->assertSame(1, AuditLog::where('action', 'order.sent')->count());

        // A quantity change replayed twice is applied once.
        $lineUuid = $ops[1]['payload']['line_uuid'];
        $other = (string) Str::uuid();
        $draft = [$this->op('order.add_line', $this->waiterUser, ['line_uuid' => $other] + $this->line($uuid, $this->isombe, 1), 30)];
        $draft[0]['payload']['line_uuid'] = $other;
        $update = $this->op('order.update_line', $this->waiterUser, ['line' => ['uuid' => $other], 'qty' => 4], 31);
        $this->push([...$draft, $update, $update])->assertOk();
        $this->assertSame(4, OrderItem::where('client_uuid', $other)->value('qty'));
        $this->assertNotNull(OrderItem::where('client_uuid', $lineUuid)->first());
    }

    public function test_conflicts_are_kept_with_their_payload_and_nothing_is_overwritten(): void
    {
        // Someone opened T1 in the cloud during the outage.
        $cloudOrder = $this->openOrder($this->waiterUser, $this->t1);
        $uuid = (string) Str::uuid();
        $res = $this->push($this->offlineOrder($uuid))->assertOk()->json('results');

        $this->assertSame(['conflict', 'table_busy'], [$res[0]['status'], $res[0]['conflict']]);
        // Its lines wait for the order; nothing was attached to the cloud order behind anyone's back.
        $this->assertSame(['missing_reference'], array_values(array_unique(array_column(array_slice($res, 1), 'conflict'))));
        $this->assertSame(0, OrderItem::where('order_id', $cloudOrder)->count());
        $this->assertSame(5, SyncOperation::where('status', 'conflict')->count());

        // The day cannot be closed while they are open.
        $this->actingAs($this->supervisor)->getJson('/api/day-close?date=2026-12-01')->assertOk()
            ->assertJsonFragment(['sync_conflicts']);
    }

    public function test_a_manager_applies_a_forceable_conflict_and_the_waiting_operations_follow(): void
    {
        $cloudOrder = $this->openOrder($this->waiterUser, $this->t1);
        $uuid = (string) Str::uuid();
        $this->push($this->offlineOrder($uuid))->assertOk();
        $open = SyncOperation::where('type', 'order.open')->sole();

        $this->actingAs($this->waiterUser)->getJson('/api/sync/operations')->assertForbidden();
        $this->actingAs($this->supervisor)->getJson('/api/sync/operations')->assertOk()
            ->assertJsonPath('operations.0.conflict', 'table_busy')->assertJsonPath('operations.0.forceable', true);
        $this->postJson("/api/sync/operations/{$open->id}/resolve", ['force' => true])->assertJsonValidationErrors('note');
        $this->postJson("/api/sync/operations/{$open->id}/resolve", ['force' => true, 'note' => 'Same guests, merge'])->assertOk()
            ->assertJsonPath('status', 'applied');

        $this->assertSame(0, SyncOperation::where('status', 'conflict')->count());
        $this->assertSame(3, OrderItem::where('order_id', $cloudOrder)->count(), 'offline items joined the open order');
        $log = AuditLog::where('action', 'sync.conflict_applied')->sole();
        $this->assertSame([$this->supervisor->id, 'Same guests, merge'], [$log->user_id, $log->context['note']]);
        $this->postJson("/api/sync/operations/{$open->id}/resolve")->assertStatus(409)->assertJsonPath('code', 'sync_not_conflict');
    }

    public function test_a_revoked_person_a_missing_permission_and_an_unavailable_item_become_conflicts(): void
    {
        $uuid = (string) Str::uuid();
        $ops = $this->offlineOrder($uuid);
        $this->push([$ops[0]])->assertOk();

        $this->cake->forceFill(['active' => false])->save();
        $this->assertSame('item_unavailable', $this->push([$ops[3]])->json('results.0.conflict'));

        $this->waiterUser->forceFill(['active' => false])->save();
        $this->assertSame('actor_revoked', $this->push([$ops[1]])->json('results.0.conflict'));

        $stranger = $this->op('order.add_line', $this->waiterUser, $this->line($uuid, $this->primus, 1));
        $stranger['user_id'] = 999_999;
        $this->assertSame('unknown_user', $this->push([$stranger])->json('results.0.conflict'));

        $this->waiterUser->forceFill(['active' => true])->save();
        $noPay = $this->op('payment.cash', $this->waiterUser, ['bill' => ['uuid' => (string) Str::uuid()], 'payment_uuid' => (string) Str::uuid(), 'amount' => 1, 'tendered' => 1]);
        $this->assertSame('permission', $this->push([$noPay])->json('results.0.conflict'));

        $this->device->forceFill(['active' => false])->save();
        $this->assertSame('device_revoked', $this->push([$ops[2]])->json('results.0.conflict'));

        // Dismissing needs a reason and is final.
        $op = SyncOperation::where('conflict', 'unknown_user')->sole();
        $this->actingAs($this->supervisor)->postJson("/api/sync/operations/{$op->id}/dismiss")->assertJsonValidationErrors('note');
        $this->postJson("/api/sync/operations/{$op->id}/dismiss", ['note' => 'Test entry'])->assertOk()->assertJsonPath('status', 'dismissed');
        $this->postJson("/api/sync/operations/{$op->id}/resolve")->assertStatus(409);
        $this->assertNotNull(AuditLog::where('action', 'sync.conflict_dismissed')->first());
    }

    public function test_work_by_a_person_switched_off_during_the_outage_can_be_applied_by_a_manager(): void
    {
        $uuid = (string) Str::uuid();
        $this->waiterUser->forceFill(['active' => false])->save();
        $results = $this->push($this->offlineOrder($uuid))->json('results');
        $this->assertSame(['actor_revoked'], array_values(array_unique(array_column($results, 'conflict'))));

        $this->actingAs($this->supervisor);
        foreach (SyncOperation::orderBy('sequence')->get() as $op) {
            $this->postJson("/api/sync/operations/{$op->id}/resolve", ['force' => true, 'note' => 'Served before being switched off'])
                ->assertOk()->assertJsonPath('status', 'applied');
        }
        $order = Order::where('client_uuid', $uuid)->sole();
        $this->assertSame($this->waiterUser->id, $order->opened_by);
        $this->assertSame(3, OrderItem::where('order_id', $order->id)->where('status', 'sent')->count());
        $this->assertSame(['printed'], PrintJob::pluck('status')->unique()->values()->all());
        $this->assertFalse($this->waiterUser->fresh()->active, 'the person stays switched off');
    }

    public function test_a_closed_business_day_is_never_written_to_and_the_price_charged_offline_is_kept(): void
    {
        DayClose::forceCreate(['business_date' => '2026-12-01', 'closed_by' => $this->ownerUser->id, 'closed_at' => now(), 'snapshot' => [], 'cash_variance' => 0, 'client_uuid' => (string) Str::uuid()]);
        $uuid = (string) Str::uuid();
        $res = $this->push([$this->op('order.open', $this->waiterUser, ['table_id' => $this->t1->id, 'order_uuid' => $uuid])])->json('results.0');
        $this->assertSame(['conflict', 'business_date'], [$res['status'], $res['conflict']]);
        $this->assertSame(0, Order::count());
        $this->assertFalse(in_array('business_date', OfflineReplay::FORCEABLE, true));
    }

    public function test_after_midnight_the_original_business_day_is_kept_and_a_different_price_is_noted_not_changed(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-02 06:30', 'Africa/Kigali')); // next business day already
        $uuid = (string) Str::uuid();
        $at = fn (string $t) => CarbonImmutable::parse("2026-12-02 {$t}", 'Africa/Kigali')->toIso8601String();
        $open = $this->op('order.open', $this->waiterUser, ['table_id' => $this->t1->id, 'order_uuid' => $uuid]);
        $open['occurred_at'] = $at('01:30');
        $line = $this->op('order.add_line', $this->waiterUser, $this->line($uuid, $this->primus, 2, 1_200));
        $line['occurred_at'] = $at('01:31');

        $res = $this->push([$open, $line])->assertOk()->json('results');
        $this->assertSame(['applied', 'applied'], array_column($res, 'status'));
        $order = Order::where('client_uuid', $uuid)->sole();
        $this->assertSame('2026-12-01', $order->business_date->toDateString());
        $this->assertSame(1_200, OrderItem::where('order_id', $order->id)->value('unit_price'));
        $this->assertStringContainsString('1200', $res[1]['notes'][0]);
    }

    public function test_malformed_operations_are_rejected_without_side_effects(): void
    {
        $this->push([])->assertJsonValidationErrors('operations');
        $this->push(array_fill(0, 101, []))->assertJsonValidationErrors('operations');
        $res = $this->push([['op_id' => 'x'], $this->op('order.explode', $this->waiterUser, [])])->assertOk()->json('results');
        $this->assertSame(['rejected', 'rejected'], array_column($res, 'status'));
        $this->assertSame(1, SyncOperation::where('status', 'rejected')->count(), 'stored when it can be identified');
        $this->assertSame(0, Order::count());
    }

    public function test_shift_and_day_close_wait_for_offline_work_still_at_the_venue(): void
    {
        $shift = $this->openShift($this->cashier);
        $this->agentCall('POST', '/heartbeat', ['agent_version' => '1.0', 'offline_pending' => 3, 'offline_oldest_date' => '2026-12-01'])->assertOk();
        $this->assertSame(3, $this->agent->fresh()->offline_pending);

        $this->actingAs($this->cashier)->postJson("/api/shifts/{$shift}/close", ['counted_cash' => 10_000, 'client_uuid' => (string) Str::uuid()])
            ->assertStatus(409)->assertJsonPath('code', 'offline_sync_pending');
        $this->actingAs($this->supervisor)->getJson('/api/day-close?date=2026-12-01')->assertOk()->assertJsonFragment(['offline_unsynced']);

        $this->push([], ['pending' => 0]); // validation fails on empty list, so use a real (harmless) operation
        $this->push([$this->op('auth.login', $this->waiterUser, ['username' => $this->waiterUser->username])], ['pending' => 0])->assertOk();
        $this->assertSame(0, $this->agent->fresh()->offline_pending);
        $this->assertNotNull(AuditLog::where('action', 'auth.offline_login')->where('user_id', $this->waiterUser->id)->first());
    }
}
