<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\Order;
use App\Models\OrderAmendment;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Services\Billing\AmendmentService;
use App\Services\Billing\PaymentService;
use App\Services\Orders\TableAccess;
use App\Services\Orders\VoidService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Voids of sent items, payment reversals and paid-bill amendments (phase 5). */
class CorrectionController extends Controller
{
    public function __construct(
        private readonly VoidService $voids,
        private readonly PaymentService $payments,
        private readonly AmendmentService $amendments,
        private readonly TableAccess $access,
    ) {}

    /** orders.void_sent */
    public function voidSent(Request $request, Order $order, OrderItem $line): JsonResponse
    {
        $data = $this->voidRules($request);
        abort_if($line->order_id !== $order->id, 404);
        $this->access->assertWork($request->user(), $order);

        [$void, $created] = $this->voids->voidSent($request->user(), $order, $line, $data);

        return response()->json(['void_id' => $void->id, 'replayed' => ! $created], $created ? 201 : 200);
    }

    /** payments.reverse */
    public function reverse(Request $request, Payment $payment): JsonResponse
    {
        $data = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $this->access->assertView($request->user(), Order::findOrFail($payment->order_id));

        [$reversal, $created] = $this->payments->reverse($request->user(), $payment, $data['amount'], $data['reason'], $data['client_uuid']);

        return response()->json($this->presentReversal($reversal), $created ? 201 : 200);
    }

    /** payments.reverse: the MoMo/card refund was actually made through the provider. */
    public function refunded(Request $request, PaymentReversal $reversal): JsonResponse
    {
        $data = $request->validate(['refund_reference' => ['required', 'string', 'max:100']]);

        return response()->json($this->presentReversal($this->payments->markRefunded($request->user(), $reversal, $data['refund_reference'])));
    }

    /** orders.amend_paid */
    public function startAmendment(Request $request, Bill $bill): JsonResponse
    {
        $data = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $this->access->assertView($request->user(), Order::findOrFail($bill->order_id));

        [$amendment] = $this->amendments->start($request->user(), $bill, $data['reason'], $data['client_uuid']);

        return response()->json($this->presentAmendment($amendment), 201);
    }

    public function addItem(Request $request, OrderAmendment $amendment): JsonResponse
    {
        $data = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'item_id' => ['required', 'integer'],
            'qty' => ['required', 'integer', 'between:1,999'],
            'unit_price' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'note' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);
        $this->access->assertView($request->user(), Order::findOrFail($amendment->order_id));
        $this->amendments->addItem($request->user(), $amendment, $data);

        return response()->json($this->presentAmendment($amendment->refresh()));
    }

    public function removeUnits(Request $request, OrderAmendment $amendment, OrderItem $line): JsonResponse
    {
        $data = $this->voidRules($request);
        abort_if($line->order_id !== $amendment->order_id, 404);
        $this->access->assertView($request->user(), Order::findOrFail($amendment->order_id));
        $this->amendments->removeUnits($request->user(), $amendment, $line, $data);

        return response()->json($this->presentAmendment($amendment->refresh()));
    }

    public function finishAmendment(Request $request, OrderAmendment $amendment): JsonResponse
    {
        $data = $request->validate(['printer_id' => ['sometimes', 'nullable', 'integer']]);
        $this->access->assertView($request->user(), Order::findOrFail($amendment->order_id));
        $this->amendments->finish($request->user(), $amendment, $data['printer_id'] ?? null);

        return response()->json($this->presentAmendment($amendment->refresh()));
    }

    public function showAmendment(Request $request, OrderAmendment $amendment): JsonResponse
    {
        $this->access->assertView($request->user(), Order::findOrFail($amendment->order_id));

        return response()->json($this->presentAmendment($amendment));
    }

    /** @return array<string, mixed> */
    private function voidRules(Request $request): array
    {
        return $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'qty' => ['required', 'integer', 'min:1', 'max:999'],
            'void_reason_id' => ['nullable', 'integer', 'required_without:reason_text'],
            'reason_text' => ['nullable', 'string', 'min:3', 'max:80'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
            // Required only for an item with counted stock: VoidService checks it.
            'disposition' => ['nullable', Rule::in(['return_to_stock', 'waste'])],
        ]);
    }

    /** @return array<string, mixed> */
    private function presentReversal(PaymentReversal $r): array
    {
        return [
            'id' => $r->id, 'payment_id' => $r->payment_id, 'method' => $r->method, 'amount' => $r->amount, 'reason' => $r->reason,
            'refund_status' => $r->refund_status, 'refund_reference' => $r->refund_reference, 'business_date' => $r->business_date->toDateString(),
            'created_at' => $r->created_at->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function presentAmendment(OrderAmendment $a): array
    {
        $bill = $this->amendments->currentBill($a);

        return [
            'id' => $a->id, 'order_id' => $a->order_id, 'status' => $a->status, 'reason' => $a->reason,
            'original_bill_id' => $a->original_bill_id, 'original_total' => $a->original_total,
            'current_bill_id' => $bill->id, 'current_total' => $bill->total, 'net_paid' => $bill->netPaid(),
            'difference' => $bill->total - $bill->netPaid(), 'final_total' => $a->final_total,
        ];
    }
}
