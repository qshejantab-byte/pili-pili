<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Billing\PaymentService;
use App\Services\Orders\TableAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly TableAccess $access,
    ) {}

    public function store(Request $request, Bill $bill): JsonResponse
    {
        $data = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'method' => ['required', Rule::in(Payment::METHODS)],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'tip' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'tendered' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000', Rule::prohibitedIf($request->input('method') !== 'cash')],
            'payer_phone' => ['sometimes', 'nullable', 'string', 'regex:/^\+?[0-9 ]{9,15}$/'],
            'provider_reference' => ['sometimes', 'nullable', 'string', 'max:100', Rule::prohibitedIf($request->input('method') === 'cash')],
            'printer_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        $this->access->assertView($request->user(), Order::findOrFail($bill->order_id));

        [$payment, $created] = $this->payments->record($request->user(), $bill, $data);

        return response()->json($this->present($payment->refresh()), $created ? 201 : 200);
    }

    public function confirm(Request $request, Payment $payment): JsonResponse
    {
        $data = $request->validate(['provider_reference' => ['required', 'string', 'max:100']]);

        return response()->json($this->present($this->payments->confirm($request->user(), $payment, $data['provider_reference'])->refresh()));
    }

    public function fail(Request $request, Payment $payment): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return response()->json($this->present($this->payments->fail($request->user(), $payment, $data['reason'])->refresh()));
    }

    public function cancel(Request $request, Payment $payment): JsonResponse
    {
        return response()->json($this->present($this->payments->cancel($request->user(), $payment)->refresh()));
    }

    /** MoMo and card payments waiting for confirmation, for the people who confirm them. */
    public function pending(): JsonResponse
    {
        $payments = Payment::query()
            ->whereIn('status', ['pending', 'expired'])
            ->whereIn('method', Payment::ELECTRONIC)
            ->whereHas('bill', fn ($q) => $q->where('status', 'open'))
            ->with(['bill:id,number,version,order_id,total,paid_total', 'bill.order:id,number,dining_table_id', 'bill.order.table:id,name', 'recorder:id,name'])
            ->orderBy('id')->limit(100)->get();

        return response()->json(['data' => $payments->map(fn (Payment $p) => [
            ...$this->present($p),
            'bill' => ['id' => $p->bill->id, 'label' => $p->bill->label(), 'total' => $p->bill->total, 'paid_total' => $p->bill->paid_total],
            'order' => ['id' => $p->bill->order->id, 'number' => $p->bill->order->number, 'table' => $p->bill->order->table->name],
        ])]);
    }

    /** @return array<string, mixed> */
    private function present(Payment $p): array
    {
        $p->loadMissing('recorder:id,name');

        return [
            'id' => $p->id, 'bill_id' => $p->bill_id, 'method' => $p->method,
            'status' => $p->status === 'pending' && $p->expires_at?->isPast() ? 'expired' : $p->status,
            'amount' => $p->amount, 'tip' => $p->tip, 'tendered' => $p->tendered, 'change' => $p->change_given,
            'payer_phone' => $p->payer_phone, 'provider_reference' => $p->provider_reference,
            'confirmation_source' => $p->confirmation_source, 'recorded_by' => $p->recorder->only(['id', 'name']),
            'created_at' => $p->created_at->toIso8601String(), 'expires_at' => $p->expires_at?->toIso8601String(),
            'failure_reason' => $p->failure_reason,
        ];
    }
}
