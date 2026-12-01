<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\ReconciliationIncident;
use App\Services\Orders\TableAccess;
use App\Services\Payments\ElectronicPayments;
use App\Services\Payments\Incidents;
use App\Services\Payments\PaymentView;
use App\Services\Payments\ProviderRefunds;
use App\Services\Payments\Providers\ProviderRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phase 4b management of electronic payments: the cashier's "Check now", provider refunds, the reconciliation
 * view (pending, failed, refunds, incidents) and incident resolution. Permissions are checked by the routes.
 */
class ElectronicPaymentController extends Controller
{
    public function __construct(
        private readonly ElectronicPayments $electronic,
        private readonly ProviderRefunds $refunds,
        private readonly Incidents $incidents,
        private readonly TableAccess $access,
    ) {}

    public function check(Request $request, Payment $payment): JsonResponse
    {
        $this->access->assertView($request->user(), Order::findOrFail($payment->order_id));
        $payment = $this->electronic->check($payment)->load(['providerTransaction', 'recorder:id,name']);

        return response()->json(['id' => $payment->id, 'status' => PaymentView::status($payment), 'failure_reason' => $payment->failure_reason, 'provider' => PaymentView::provider($payment)]);
    }

    public function refund(Request $request, PaymentReversal $reversal): JsonResponse
    {
        $reversal = $this->refunds->request($request->user(), $reversal);

        return response()->json(['id' => $reversal->id, 'refund_status' => $reversal->refund_status, ...PaymentView::refund($reversal, $this->refunds)]);
    }

    public function resolve(Request $request, ReconciliationIncident $incident): JsonResponse
    {
        $data = $request->validate([
            'resolution' => ['required', Rule::in(Incidents::RESOLUTIONS)],
            'note' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        return response()->json($this->presentIncident($this->incidents->resolve($request->user(), $incident, $data['resolution'], $data['note'])->load('resolver:id,name')));
    }

    /** Everything that needs an eye: payments in flight, recent failures, refunds still owed, incidents. */
    public function index(ProviderRegistry $providers): JsonResponse
    {
        $paymentRelations = ['providerTransaction', 'recorder:id,name', 'bill:id,number,version,order_id', 'bill.order:id,number,dining_table_id', 'bill.order.table:id,name'];
        $row = fn (Payment $p) => [
            'id' => $p->id, 'method' => $p->method, 'status' => PaymentView::status($p), 'amount' => $p->amount, 'payer_phone' => $p->payer_phone,
            'failure_reason' => $p->failure_reason, 'recorded_by' => $p->recorder->name, 'created_at' => $p->created_at->toIso8601String(),
            'bill' => $p->bill->label(), 'order' => ['id' => $p->bill->order->id, 'number' => $p->bill->order->number, 'table' => $p->bill->order->table->name],
            'provider' => PaymentView::provider($p),
        ];

        $pending = Payment::query()->whereIn('method', Payment::ELECTRONIC)->whereIn('status', ['pending', 'expired'])->with($paymentRelations)->orderBy('id')->limit(100)->get();
        $failed = Payment::query()->whereIn('method', Payment::ELECTRONIC)->whereIn('status', ['failed', 'cancelled'])
            ->where('updated_at', '>=', now()->subDays(7))->with($paymentRelations)->orderByDesc('id')->limit(100)->get();
        $refunds = PaymentReversal::query()->where('method', '!=', 'cash')
            ->where(fn ($q) => $q->whereIn('refund_status', PaymentReversal::REFUND_OPEN)->orWhere('updated_at', '>=', now()->subDays(7)))
            ->with(['reverser:id,name', 'payment:id,amount,provider_reference', 'bill:id,number,version,order_id'])->orderByDesc('id')->limit(100)->get();
        $incidents = ReconciliationIncident::query()->where(fn ($q) => $q->where('status', 'open')->orWhere('resolved_at', '>=', now()->subDays(30)))
            ->with(['resolver:id,name', 'payment:id,amount,method,status,bill_id', 'payment.bill:id,number,version,order_id'])->orderByRaw("status = 'open' DESC")->orderByDesc('id')->limit(100)->get();

        return response()->json([
            'automatic' => $providers->automatic(),
            'pending' => $pending->map($row)->values(),
            'failed' => $failed->map($row)->values(),
            'refunds' => $refunds->map(fn (PaymentReversal $r) => [
                'id' => $r->id, 'payment_id' => $r->payment_id, 'method' => $r->method, 'amount' => $r->amount, 'reason' => $r->reason,
                'refund_status' => $r->refund_status, 'refund_reference' => $r->refund_reference, 'refund_source' => $r->refund_source,
                'by' => $r->reverser->name, 'created_at' => $r->created_at->toIso8601String(), 'bill' => $r->bill->label(), 'order_id' => $r->order_id,
                'payment_amount' => $r->payment->amount, ...PaymentView::refund($r, $this->refunds),
            ])->values(),
            'incidents' => $incidents->map(fn (ReconciliationIncident $i) => $this->presentIncident($i))->values(),
        ]);
    }

    /** @return array<string, mixed> */
    private function presentIncident(ReconciliationIncident $i): array
    {
        return [
            'id' => $i->id, 'provider' => $i->provider, 'kind' => $i->kind, 'reference' => $i->reference, 'evidence' => $i->evidence,
            'status' => $i->status, 'resolution' => $i->resolution, 'resolution_note' => $i->resolution_note,
            'resolved_by' => $i->resolver?->name, 'resolved_at' => $i->resolved_at?->toIso8601String(), 'created_at' => $i->created_at->toIso8601String(),
            'payment' => $i->payment ? ['id' => $i->payment->id, 'amount' => $i->payment->amount, 'method' => $i->payment->method, 'status' => $i->payment->status,
                'bill' => $i->payment->bill?->label(), 'order_id' => $i->payment->bill?->order_id] : null,
        ];
    }
}
