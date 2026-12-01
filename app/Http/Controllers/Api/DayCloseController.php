<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DayClose;
use App\Models\OrderItemVoid;
use App\Models\PaymentReversal;
use App\Services\Billing\DayCloseService;
use App\Services\Pricing\PromotionReport;
use App\Support\BusinessDay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DayCloseController extends Controller
{
    public function __construct(private readonly DayCloseService $days) {}

    /** The live report of a business day (default: the next day to close). reports.dayclose | dayclose.approve */
    public function show(Request $request): JsonResponse
    {
        $date = $request->validate(['date' => ['sometimes', 'date_format:Y-m-d']])['date'] ?? $this->days->nextDayToClose();
        $closed = DayClose::with(['closer:id,name', 'addenda.author:id,name'])->where('business_date', $date)->first();

        return response()->json([
            'today' => BusinessDay::today(),
            'report' => $closed ? $closed->snapshot : $this->days->report($date),
            'close' => $closed ? $this->presentClose($closed) : null,
            // Documented corrections shown next to the (never rewritten) figures, e.g. the phase 4b sponsor correction.
            'corrections' => app(PromotionReport::class)->corrections($date, $date),
        ]);
    }

    /** dayclose.approve */
    public function close(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_date' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:255'],
            'client_uuid' => ['required', 'uuid'],
        ]);
        $close = $this->days->close($request->user(), $data['business_date'], $data['note'] ?? null, $data['client_uuid']);

        return response()->json($this->presentClose($close->load(['closer:id,name', 'addenda'])), 201);
    }

    /** dayclose.approve + Owner (checked in the service) */
    public function carryOver(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_date' => ['required', 'date_format:Y-m-d'],
            'order_ids' => ['required', 'array', 'min:1', 'max:100'],
            'order_ids.*' => ['integer', 'distinct'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $created = $this->days->carryOver($request->user(), $data['business_date'], $data['order_ids'], $data['reason']);

        return response()->json(['carried_over' => $created->count(), 'report' => $this->days->report($data['business_date'])]);
    }

    /** reports.dayclose | dayclose.approve */
    public function index(): JsonResponse
    {
        $closes = DayClose::with('closer:id,name')->orderByDesc('business_date')->limit(60)->get();

        return response()->json(['data' => $closes->map(fn (DayClose $c) => [
            'id' => $c->id, 'business_date' => $c->business_date->toDateString(), 'closed_at' => $c->closed_at->toIso8601String(),
            'closed_by' => $c->closer->name, 'net_sales' => $c->snapshot['sales']['net'], 'money_net' => $c->snapshot['money']['net'],
            'cash_variance' => $c->cash_variance,
        ])]);
    }

    /** dayclose.approve */
    public function addNote(Request $request, DayClose $close): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $this->days->addNote($request->user(), $close, $data['note']);

        return response()->json($this->presentClose($close->load(['closer:id,name', 'addenda.author:id,name'])), 201);
    }

    /** Voids and reversals of a business day. reports.voids | reports.dayclose | dayclose.approve */
    public function corrections(Request $request): JsonResponse
    {
        $date = $request->validate(['date' => ['sometimes', 'date_format:Y-m-d']])['date'] ?? BusinessDay::today();

        return response()->json([
            'business_date' => $date,
            'voids' => OrderItemVoid::query()->with(['voider:id,name'])->where('business_date', $date)->orderBy('id')->get()->map(fn (OrderItemVoid $v) => [
                'id' => $v->id, 'order_id' => $v->order_id, 'item_name' => $v->item_name, 'qty' => $v->qty, 'amount' => $v->amount,
                'reason' => $v->reason, 'note' => $v->note, 'disposition' => $v->disposition, 'by' => $v->voider->name,
                'amendment_id' => $v->amendment_id, 'created_at' => $v->created_at->toIso8601String(),
            ]),
            'reversals' => PaymentReversal::query()->with(['reverser:id,name'])->where('business_date', $date)->orderBy('id')->get()->map(fn (PaymentReversal $r) => [
                'id' => $r->id, 'order_id' => $r->order_id, 'payment_id' => $r->payment_id, 'method' => $r->method, 'amount' => $r->amount,
                'reason' => $r->reason, 'refund_status' => $r->refund_status, 'refund_reference' => $r->refund_reference,
                'by' => $r->reverser->name, 'created_at' => $r->created_at->toIso8601String(),
            ]),
        ]);
    }

    /** @return array<string, mixed> */
    private function presentClose(DayClose $c): array
    {
        return [
            'id' => $c->id, 'business_date' => $c->business_date->toDateString(), 'closed_at' => $c->closed_at->toIso8601String(),
            'closed_by' => $c->closer->name, 'note' => $c->note, 'cash_variance' => $c->cash_variance,
            'notes' => $c->addenda->map(fn ($a) => ['note' => $a->note, 'by' => $a->author?->name, 'at' => $a->created_at->toIso8601String()])->values(),
        ];
    }
}
