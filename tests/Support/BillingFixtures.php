<?php

namespace Tests\Support;

use App\Models\Bill;
use App\Models\Printer;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * On top of ServiceFixtures: a cashier printer, a 10 % service charge, and three people:
 * a waiter (serves T1, can print bills), a cashier, and a manager who confirms card/MoMo payments.
 * The standard order is 2 Brochette (3 500) + 3 Primus (1 500) + 1 Cake (2 000) = 13 500.
 */
trait BillingFixtures
{
    use ServiceFixtures;

    protected Printer $cashierPrinter;

    protected User $waiterUser;

    protected User $cashier;

    protected User $manager;

    protected const CASHIER = ['tables.view_all', 'orders.view_all', 'bills.print', 'bills.split', 'bills.reprint', 'payments.take', 'shifts.open_own', 'shifts.close_own'];

    protected function seedBilling(): void
    {
        $this->seedService();
        $this->cashierPrinter = Printer::create(['name' => 'Till', 'ip' => '10.0.0.3', 'paper_mm' => 80, 'is_cashier' => true]);
        Setting::current()->update(['service_charge_enabled' => true, 'service_charge_percent' => 10, 'tips_enabled' => true, 'idle_timeout_minutes' => 240]);

        $this->waiterUser = $this->waiter(['bills.print'], $this->t1);
        $this->cashier = $this->userWith(self::CASHIER, 'Cashier');
        $this->manager = $this->userWith(['orders.view_all', 'payments.confirm', 'pricing.apply_discount', 'bills.reprint', 'shifts.view_all'], 'Manager');
    }

    /** Waiter sends the standard order on T1. Returns the order id. */
    protected function sentOrder(): int
    {
        $orderId = $this->openOrder($this->waiterUser, $this->t1);
        $this->addLine($orderId, $this->brochette, 2);
        $this->addLine($orderId, $this->primus, 3);
        $this->addLine($orderId, $this->cake, 1);
        $this->send($orderId)->assertCreated();

        return $orderId;
    }

    protected function billOrder(int $orderId, array $extra = []): TestResponse
    {
        return $this->postJson("/api/orders/{$orderId}/bills", ['client_uuid' => (string) Str::uuid(), ...$extra]);
    }

    protected function openShift(User $user, int $float = 10_000): int
    {
        return $this->actingAs($user)->postJson('/api/shifts', ['opening_float' => $float])->assertCreated()->json('shift.id');
    }

    protected function pay(int $billId, string $method, int $amount, array $extra = []): TestResponse
    {
        return $this->postJson("/api/bills/{$billId}/payments", [
            'client_uuid' => (string) Str::uuid(), 'method' => $method, 'amount' => $amount, ...$extra,
        ]);
    }

    protected function activeBill(int $orderId): Bill
    {
        return Bill::where('order_id', $orderId)->where('status', 'open')->latest('id')->firstOrFail();
    }
}
