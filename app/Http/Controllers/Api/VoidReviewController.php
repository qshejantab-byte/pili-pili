<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrderItemVoid;
use App\Services\Orders\VoidReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Back office "Voids": approve or reject voids made by others (voids.approve). */
class VoidReviewController extends Controller
{
    public function __construct(private readonly VoidReview $review) {}

    /** Waiting voids (oldest first) and the last 100 decisions. */
    public function index(Request $request): JsonResponse
    {
        $with = ['order:id,number,status,business_date,dining_table_id', 'order.table:id,name', 'voider:id,name', 'reviewer:id,name'];
        $pending = OrderItemVoid::query()->with($with)->where('review_status', 'pending')->orderBy('id')->get();
        $decided = OrderItemVoid::query()->with($with)->where('review_status', '!=', 'pending')->orderByDesc('reviewed_at')->orderByDesc('id')->limit(100)->get();
        $me = $request->user()->id;

        return response()->json([
            'pending' => $pending->map(fn (OrderItemVoid $v) => $this->present($v, $me))->values(),
            'decided' => $decided->map(fn (OrderItemVoid $v) => $this->present($v, $me))->values(),
        ]);
    }

    /** How many voids wait for a decision (the banner for reviewers). */
    public function summary(): JsonResponse
    {
        return response()->json(['pending' => OrderItemVoid::query()->where('review_status', 'pending')->count()]);
    }

    public function approve(Request $request, OrderItemVoid $void): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);

        return response()->json($this->present($this->review->approve($request->user(), $void, $data['note'] ?? null)->refresh(), $request->user()->id));
    }

    public function reject(Request $request, OrderItemVoid $void): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);

        return response()->json($this->present($this->review->reject($request->user(), $void, $data['reason'])->refresh(), $request->user()->id));
    }

    /** @return array<string, mixed> */
    private function present(OrderItemVoid $v, int $me): array
    {
        $v->loadMissing(['order:id,number,status,business_date,dining_table_id', 'order.table:id,name', 'voider:id,name', 'reviewer:id,name']);

        return [
            'id' => $v->id,
            'created_at' => $v->created_at->toIso8601String(),
            'business_date' => $v->business_date->toDateString(),
            'order' => ['id' => $v->order->id, 'number' => $v->order->number, 'table' => $v->order->table?->name, 'status' => $v->order->status],
            'item_name' => $v->item_name,
            'qty' => $v->qty,
            'amount' => $v->amount,
            'reason' => $v->reason,
            'note' => $v->note,
            'disposition' => $v->disposition ?? 'no_stock',
            'voided_by' => $v->voider->name,
            'own' => $v->voided_by === $me,
            'review_status' => $v->review_status,
            'reviewed_by' => $v->reviewer?->name,
            'reviewed_at' => $v->reviewed_at?->toIso8601String(),
            'review_note' => $v->review_note,
            'automatic' => $v->review_status === 'approved' && $v->reviewed_by !== null && $v->reviewed_by === $v->voided_by,
            'reinstated' => $v->reinstated_item_id !== null,
            'recoverable' => VoidReview::recoverable($v->order),
        ];
    }
}
