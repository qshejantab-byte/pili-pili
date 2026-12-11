<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SendBatch;
use App\Services\Orders\OrderPresenter;
use App\Services\Orders\OrderService;
use App\Services\Orders\TableAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Waiter actions on an order. Each route has its permission middleware; table access is checked here. */
class OrderController extends Controller
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly TableAccess $access,
    ) {}

    /** Opens the table (or returns its current order). */
    public function open(Request $request, DiningTable $table): JsonResponse
    {
        $data = $request->validate(['client_uuid' => ['sometimes', 'nullable', 'uuid']]);
        $this->access->assertServe($request->user(), $table);

        [$order, $created] = $this->orders->open($request->user(), $table, $data['client_uuid'] ?? null);
        $this->access->assertView($request->user(), $order);

        return response()->json(OrderPresenter::present($order), $created ? 201 : 200);
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        $this->access->assertView($request->user(), $order);

        return response()->json(OrderPresenter::present($order));
    }

    public function addLine(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'item_id' => ['required', 'integer'],
            'qty' => ['required', 'integer', 'between:1,'.OrderItem::MAX_QTY],
            'note' => ['sometimes', 'nullable', 'string', 'max:120'],
            'unit_price' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.Item::MAX_PRICE],
            'client_uuid' => ['required', 'uuid'],
        ]);
        $this->access->assertWork($request->user(), $order);

        $this->orders->addLine($request->user(), $order, $data);

        return response()->json(OrderPresenter::present($order->refresh()));
    }

    public function updateLine(Request $request, Order $order, OrderItem $line): JsonResponse
    {
        $data = $request->validate([
            'qty' => ['sometimes', 'integer', 'between:1,'.OrderItem::MAX_QTY],
            'note' => ['sometimes', 'nullable', 'string', 'max:120'],
            'unit_price' => ['sometimes', 'integer', 'min:0', 'max:'.Item::MAX_PRICE],
        ]);
        abort_if($line->order_id !== $order->id, 404);
        $this->access->assertWork($request->user(), $order);

        $this->orders->updateLine($request->user(), $order, $line, $data);

        return response()->json(OrderPresenter::present($order->refresh()));
    }

    public function voidLine(Request $request, Order $order, OrderItem $line): JsonResponse
    {
        abort_if($line->order_id !== $order->id, 404);
        $this->access->assertWork($request->user(), $order);

        $this->orders->voidDraftLine($request->user(), $order, $line);

        return response()->json(OrderPresenter::present($order->refresh()));
    }

    public function send(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'note' => ['nullable', 'string', 'max:200'],
            // "Send this item now": only these draft items; left out, every draft item is sent.
            'line_ids' => ['sometimes', 'nullable', 'array', 'min:1', 'max:200'],
            'line_ids.*' => ['integer', 'distinct'],
        ]);
        $this->access->assertWork($request->user(), $order);

        [$batch, $created] = $this->orders->send($request->user(), $order, $data['client_uuid'], note: $data['note'] ?? null, lineIds: $data['line_ids'] ?? null);

        return response()->json([
            'batch_id' => $batch->id,
            'replayed' => ! $created,
            'order' => OrderPresenter::present($order->refresh()),
        ], $created ? 201 : 200);
    }

    public function reprint(Request $request, Order $order, SendBatch $batch): JsonResponse
    {
        $this->access->assertWork($request->user(), $order);
        $jobs = $this->orders->reprint($request->user(), $order, $batch);

        return response()->json([
            'print_job_ids' => $jobs->modelKeys(),
            'order' => OrderPresenter::present($order->refresh()),
        ], 201);
    }

    /** Prints one sent item again, alone, headed "REPRINT". */
    public function reprintLine(Request $request, Order $order, OrderItem $line): JsonResponse
    {
        $data = $request->validate(['request_id' => ['required', 'uuid']]);
        $this->access->assertWork($request->user(), $order);
        $job = $this->orders->reprintLine($request->user(), $order, $line, $data['request_id']);

        return response()->json([
            'print_job_id' => $job->id,
            'order' => OrderPresenter::present($order->refresh()),
        ], 201);
    }

    /** Moves the order to a free table (orders.transfer). An occupied table is refused; orders are never merged. */
    public function transfer(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'table_id' => ['required', 'integer', 'exists:dining_tables,id'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'client_uuid' => ['required', 'uuid'],
        ]);
        $to = DiningTable::findOrFail($data['table_id']);
        $this->access->assertWork($request->user(), $order);
        $this->access->assertServe($request->user(), $to);
        $this->orders->transfer($request->user(), $order, $to, trim($data['reason']), $data['client_uuid']);

        return response()->json(OrderPresenter::present($order->refresh()));
    }

    public function cancel(Request $request, Order $order): JsonResponse
    {
        $this->access->assertWork($request->user(), $order);
        $this->orders->cancelEmpty($request->user(), $order);

        return response()->json(OrderPresenter::present($order->refresh()));
    }
}
