<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Shift;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/** Phase 4: cash drawer shifts (opening float, expected cash, counted cash, variance). */
class ShiftTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBilling();
    }

    public function test_a_shift_closes_with_the_expected_cash_and_a_variance(): void
    {
        $shiftId = $this->openShift($this->cashier, 20_000);
        $this->postJson('/api/shifts', ['opening_float' => 0])->assertStatus(409)->assertJsonPath('code', 'shift_already_open');

        $orderId = $this->sentOrder();
        $billId = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0.id');
        $this->actingAs($this->cashier);
        $this->pay($billId, 'cash', 10_000, ['tip' => 500, 'tendered' => 11_000]); // drawer +10 500 (change 500 went back)
        $this->pay($billId, 'momo', 4_850); // electronic: never in the drawer

        $this->getJson('/api/shifts/current')->assertOk()
            ->assertJsonPath('shift.expected_cash', 30_500)
            ->assertJsonPath('shift.totals.cash.amount', 10_000)
            ->assertJsonPath('shift.totals.cash.tip', 500)
            ->assertJsonPath('shift.pending', 1);

        $this->postJson("/api/shifts/{$shiftId}/close", ['counted_cash' => 30_000])->assertJsonValidationErrors('note');
        $this->postJson("/api/shifts/{$shiftId}/close", ['counted_cash' => 30_000, 'note' => 'Gave 500 change from tips'])->assertOk()
            ->assertJsonPath('shift.status', 'closed')->assertJsonPath('shift.variance', -500)->assertJsonPath('shift.counted_cash', 30_000);

        $log = AuditLog::where('action', 'shift.closed')->sole();
        $this->assertSame(30_500, $log->after['expected_cash']);
        $this->postJson("/api/shifts/{$shiftId}/close", ['counted_cash' => 1])->assertStatus(409)->assertJsonPath('code', 'shift_closed');

        $this->expectException(LogicException::class);
        Shift::find($shiftId)->update(['counted_cash' => 30_500]);
    }

    public function test_an_exact_drawer_needs_no_note(): void
    {
        $shiftId = $this->openShift($this->cashier, 5_000);
        $this->postJson("/api/shifts/{$shiftId}/close", ['counted_cash' => 5_000])->assertOk()->assertJsonPath('shift.variance', 0);
    }

    public function test_people_close_only_their_own_shift_and_see_others_only_with_permission(): void
    {
        $shiftId = $this->openShift($this->cashier);
        $other = $this->userWith(self::CASHIER, 'Cashier 2');

        $this->actingAs($other)->postJson("/api/shifts/{$shiftId}/close", ['counted_cash' => 10_000])->assertForbidden();
        $this->getJson("/api/shifts/{$shiftId}")->assertForbidden();
        $this->getJson('/api/shifts')->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($this->manager)->getJson("/api/shifts/{$shiftId}")->assertOk();
        $this->getJson('/api/shifts')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/shifts', ['opening_float' => 0])->assertForbidden();
    }

    public function test_opening_float_is_validated(): void
    {
        $this->actingAs($this->cashier);
        $this->postJson('/api/shifts', ['opening_float' => -1])->assertJsonValidationErrors('opening_float');
        $this->postJson('/api/shifts', ['opening_float' => 10.5])->assertJsonValidationErrors('opening_float');
        $this->postJson('/api/shifts', [])->assertJsonValidationErrors('opening_float');
        $this->assertSame(0, Shift::count());
    }
}
