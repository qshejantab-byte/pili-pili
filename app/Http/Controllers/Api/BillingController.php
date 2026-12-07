<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\PosConflict;
use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\Order;
use App\Models\OrderAmendment;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\VoidReason;
use App\Services\AccessGuard;
use App\Services\Billing\BillCalculator;
use App\Services\Billing\BillingService;
use App\Services\Billing\BillTicketBuilder;
use App\Services\Billing\PaymentService;
use App\Services\Billing\ShiftService;
use App\Services\Orders\TableAccess;
use App\Services\Payments\PaymentView;
use App\Services\Payments\ProviderRefunds;
use App\Services\Payments\Providers\ProviderRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use PiliAgent\EscPos\TextPreview;
use PiliAgent\EscPos\TicketComposer;

/** Bills of an order: view, create, discount, service charge, split, print. Payments are in PaymentController. */
class BillingController extends Controller
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly PaymentService $payments,
        private readonly TableAccess $access,
        private readonly AccessGuard $guard,
    ) {}

    public function show(Request $request, Order $order): JsonResponse
    {
        $this->access->assertView($request->user(), $order);

        return response()->json($this->present($request, $order));
    }

    public function create(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'client_uuid' => ['sometimes', 'nullable', 'uuid'],
            'locale' => ['sometimes', 'nullable', Rule::in(['en', 'fr'])],
            'print' => ['sometimes', 'boolean'],
            'printer_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        $this->access->assertWork($request->user(), $order);

        [, $created] = $this->billing->bill($request->user(), $order, $data);

        return response()->json($this->present($request, $order->refresh()), $created === [] ? 200 : 201);
    }

    public function discount(Request $request, Bill $bill): JsonResponse
    {
        $data = $request->validate([
            'type' => ['present', 'nullable', Rule::in(['amount', 'percent'])],
            'value' => ['required_with:type', 'nullable', 'integer', 'min:1', ...($request->input('type') === 'percent' ? ['max:100'] : [])],
            'reason' => ['required_with:type', 'nullable', 'string', 'max:120'],
            'print' => ['sometimes', 'boolean'],
            'printer_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        $order = $this->orderOf($request, $bill);

        $this->billing->discount($request->user(), $bill, $data['type'], $data['value'] ?? null, $data['reason'] ?? null, $data['print'] ?? true, $data['printer_id'] ?? null);

        return response()->json($this->present($request, $order));
    }

    public function serviceCharge(Request $request, Bill $bill): JsonResponse
    {
        $data = $request->validate([
            'waived' => ['required', 'boolean'],
            'print' => ['sometimes', 'boolean'],
            'printer_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        $order = $this->orderOf($request, $bill);

        $this->billing->serviceCharge($request->user(), $bill, $data['waived'], $data['print'] ?? true, $data['printer_id'] ?? null);

        return response()->json($this->present($request, $order));
    }

    public function split(Request $request, Bill $bill): JsonResponse
    {
        $data = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'parts' => ['required', 'array', 'min:2', 'max:20'],
            'parts.*' => ['required', 'array', 'min:1', 'max:200'],
            'parts.*.*.line_id' => ['required', 'integer'],
            'parts.*.*.qty' => ['required', 'integer', 'min:1', 'max:999'],
            'print' => ['sometimes', 'boolean'],
            'printer_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        $order = $this->orderOf($request, $bill);

        $this->billing->split($request->user(), $bill, $data['parts'], $data['client_uuid'], $data['print'] ?? true, $data['printer_id'] ?? null);

        return response()->json($this->present($request, $order), 201);
    }

    /** Prints the bill; a second print is a COPY and needs bills.reprint. */
    public function print(Request $request, Bill $bill): JsonResponse
    {
        $data = $request->validate(['printer_id' => ['sometimes', 'nullable', 'integer']]);
        $order = $this->orderOf($request, $bill);
        if ($bill->status !== 'open') {
            throw PosConflict::because($bill->status === 'paid' ? 'bill_paid' : 'bill_superseded');
        }
        $this->guard->assertPermission($request->user(), PrintJob::where('bill_id', $bill->id)->where('kind', 'bill')->exists() ? 'bills.reprint' : 'bills.print');

        $job = $this->billing->queueBillPrint($request->user(), $bill, $data['printer_id'] ?? null)
            ?? throw PosConflict::because('no_cashier_printer');

        return response()->json(['print_job_id' => $job->id, 'copy' => $job->copy_no, 'order' => $this->present($request, $order)], 201);
    }

    /** Prints the receipt of a paid bill again (COPY n), or for the first time if no printer was available. */
    public function printReceipt(Request $request, Bill $bill): JsonResponse
    {
        $data = $request->validate(['printer_id' => ['sometimes', 'nullable', 'integer']]);
        $order = $this->orderOf($request, $bill);
        $bill->load('receipt');
        if ($bill->receipt === null) {
            throw PosConflict::because('no_receipt');
        }
        $this->guard->assertPermission($request->user(), PrintJob::where('receipt_id', $bill->receipt->id)->exists() ? 'bills.reprint' : 'bills.print');

        $job = $this->billing->queueReceiptPrint($request->user(), $bill, $data['printer_id'] ?? null)
            ?? throw PosConflict::because('no_cashier_printer');

        return response()->json(['print_job_id' => $job->id, 'copy' => $job->copy_no, 'order' => $this->present($request, $order)], 201);
    }

    /** What the bill or receipt looks like on an 80 mm printer, from the same layout code as the agent. */
    public function preview(Request $request, Bill $bill, BillTicketBuilder $tickets): JsonResponse
    {
        $this->orderOf($request, $bill);
        $type = $request->validate(['type' => ['sometimes', Rule::in(['bill', 'receipt'])]])['type'] ?? 'bill';
        $bill->load('receipt');
        $content = $type === 'receipt'
            ? ($bill->receipt?->payload ?? throw PosConflict::because('no_receipt'))
            : $tickets->content($bill, false);

        $lines = (new TextPreview)->render((new TicketComposer)->compose([...$content, 'copy' => 0, 'chars_per_line' => 48, 'logo' => null]));

        return response()->json(['lines' => $lines]);
    }

    private function orderOf(Request $request, Bill $bill): Order
    {
        $order = Order::findOrFail($bill->order_id);
        $this->access->assertView($request->user(), $order);

        return $order;
    }

    /** @return array<string, mixed> */
    private function present(Request $request, Order $order): array
    {
        $user = $request->user();
        $order->load(['table:id,name,area', 'waiter:id,name']);
        $bills = Bill::query()->where('order_id', $order->id)->with(['lines.orderItem:id,pricing,price_overridden_by', 'receipt:id,bill_id', 'payments.recorder:id,name', 'payments.providerTransaction'])->orderBy('id')->get();
        $refunds = app(ProviderRefunds::class);
        $sent = $order->lines()->where('status', 'sent')->orderBy('id')->get();
        $active = $bills->whereIn('status', ['open', 'paid']);
        $settings = Setting::current();
        $shift = app(ShiftService::class)->current($user);
        $amendment = OrderAmendment::query()->where('order_id', $order->id)->where('status', 'open')->first();
        $reversals = PaymentReversal::query()->whereIn('bill_id', $bills->modelKeys())->with('reverser:id,name')->orderBy('id')->get();
        $printCounts = PrintJob::query()->whereIn('bill_id', $bills->modelKeys())->selectRaw('bill_id, kind, COUNT(*) AS n')->groupBy('bill_id', 'kind')->get();

        return [
            'order' => [
                'id' => $order->id, 'number' => $order->number, 'status' => $order->status,
                'table' => $order->table->only(['id', 'name', 'area']), 'waiter' => $order->waiter->only(['id', 'name']),
                'draft_count' => $order->lines()->where('status', 'draft')->count(),
                'sent_total' => (int) $sent->sum(fn ($l) => $l->qty * $l->unit_price),
            ],
            'unbilled' => $this->billing->unbilled($sent, $active),
            'sent_lines' => $sent->map(fn ($l) => [
                'id' => $l->id, 'item_name' => $l->item_name, 'qty' => $l->qty, 'voided_qty' => $l->voided_qty,
                'active_qty' => $l->activeQty(), 'unit_price' => $l->unit_price,
            ])->values(),
            'bills' => $bills->map(function (Bill $b) use ($printCounts, $bills, $reversals, $refunds) {
                $pending = (int) $b->payments->filter(fn (Payment $p) => PaymentView::reserves($p))->sum('amount');
                $netPaid = $b->netPaid();
                $lineage = $bills->where('number', $b->number)->where('version', '<=', $b->version);

                return [
                    'id' => $b->id, 'number' => $b->number, 'version' => $b->version, 'label' => $b->label(),
                    'status' => $b->status, 'origin' => $b->origin, 'origin_bill_id' => $b->origin_bill_id, 'locale' => $b->locale,
                    'lines' => $b->lines->map(fn ($l) => [...$l->only(['id', 'order_item_id', 'item_name', 'note', 'qty', 'unit_price', 'line_total']), 'price_rule' => $l->priceLabel()])->values(),
                    'subtotal' => $b->subtotal, 'discount' => $b->discount, 'discount_type' => $b->discount_type,
                    'discount_value' => $b->discount_value, 'discount_reason' => $b->discount_reason,
                    'service_charge' => $b->service_charge, 'service_charge_percent' => BillCalculator::percentLabel($b->service_charge_bp),
                    'service_charge_waived' => $b->service_charge_waived, 'total' => $b->total, 'paid_total' => $b->paid_total,
                    'reversed_total' => $b->reversed_total, 'net_paid' => $netPaid,
                    'credit' => $netPaid - ($b->paid_total - $b->reversed_total), // paid on earlier versions of this bill
                    'refund_due' => max(0, $netPaid - $b->total),
                    'pending_total' => $pending, 'available' => $b->status === 'open' ? max(0, $b->total - $netPaid - $pending) : 0,
                    'balance' => $b->balance(), 'has_receipt' => $b->receipt !== null,
                    // Confirmed payments of this bill and its earlier versions: what a reversal can take from.
                    'reversible_payments' => $lineage->flatMap(fn (Bill $v) => $v->payments)->where('status', 'confirmed')->sortBy('id')
                        ->map(fn (Payment $p) => [
                            'id' => $p->id, 'method' => $p->method, 'amount' => $p->amount, 'reversed_total' => $p->reversed_total,
                            'reversible' => $p->reversible(), 'provider_reference' => $p->provider_reference, 'created_at' => $p->created_at->toIso8601String(),
                        ])->values(),
                    'reversals' => $reversals->whereIn('bill_id', $lineage->modelKeys())->map(fn (PaymentReversal $r) => [
                        'id' => $r->id, 'payment_id' => $r->payment_id, 'method' => $r->method, 'amount' => $r->amount, 'reason' => $r->reason,
                        'refund_status' => $r->refund_status, 'refund_reference' => $r->refund_reference, 'by' => $r->reverser->name,
                        'created_at' => $r->created_at->toIso8601String(), ...PaymentView::refund($r, $refunds),
                    ])->values(),
                    'bill_prints' => (int) ($printCounts->first(fn ($c) => $c->bill_id === $b->id && $c->kind === 'bill')->n ?? 0),
                    'receipt_prints' => (int) ($printCounts->first(fn ($c) => $c->bill_id === $b->id && $c->kind === 'receipt')->n ?? 0),
                    'payments' => $b->payments->sortBy('id')->map(fn (Payment $p) => [
                        'id' => $p->id, 'method' => $p->method,
                        'status' => PaymentView::status($p), 'provider' => PaymentView::provider($p),
                        'amount' => $p->amount, 'tip' => $p->tip, 'tendered' => $p->tendered, 'change' => $p->change_given,
                        'payer_phone' => $p->payer_phone, 'provider_reference' => $p->provider_reference, 'reversed_total' => $p->reversed_total,
                        'recorded_by' => $p->recorder->only(['id', 'name']), 'created_at' => $p->created_at->toIso8601String(),
                        'expires_at' => $p->expires_at?->toIso8601String(), 'failure_reason' => $p->failure_reason,
                    ])->values(),
                    'created_at' => $b->created_at->toIso8601String(),
                ];
            })->values(),
            'settings' => [
                'currency' => $settings?->currency ?? 'RWF',
                'tips_enabled' => (bool) $settings?->tips_enabled,
                'service_charge_optional' => (bool) $settings?->service_charge_optional,
                'default_locale' => $settings?->default_locale ?? 'en',
            ],
            'amendment' => $amendment ? [
                'id' => $amendment->id, 'reason' => $amendment->reason, 'original_total' => $amendment->original_total,
                'original_bill_id' => $amendment->original_bill_id,
            ] : null,
            // Sent lines that took counted stock: removing their units asks "back to stock or wasted?".
            'stock_line_ids' => StockMovement::query()->where('order_id', $order->id)->where('type', 'sale')->distinct()->pluck('order_item_id'),
            'void_reasons' => VoidReason::query()->where('active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'cashier_printers' => Printer::query()->where('is_cashier', true)->where('active', true)->orderBy('name')->get(['id', 'name']),
            'shift' => $shift ? ['id' => $shift->id, 'opened_at' => $shift->opened_at->toIso8601String()] : null,
            // Which electronic methods go through a provider right now (otherwise: confirmed by hand, as before).
            'automatic' => app(ProviderRegistry::class)->automatic(),
        ];
    }
}
