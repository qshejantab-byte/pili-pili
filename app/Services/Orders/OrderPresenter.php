<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintJob;
use App\Models\SendBatch;
use App\Models\StockMovement;

/** The JSON shape of an order for the waiter screen. Voided lines are left out (they stay in the audit log). */
final class OrderPresenter
{
    /** @return array<string, mixed> */
    public static function present(Order $order): array
    {
        $order->load([
            'table:id,name,area',
            'waiter:id,name',
            'lines' => fn ($q) => $q->where('status', '!=', 'void')->orderBy('id'),
            'batches' => fn ($q) => $q->orderBy('id'),
            'batches.user:id,name',
            'batches.printJobs' => fn ($q) => $q->orderBy('id'),
            'batches.printJobs.printer:id,name',
            'transfers.fromTable:id,name', 'transfers.toTable:id,name', 'transfers.user:id,name',
        ]);

        $lines = $order->lines;
        // Sent lines that took counted stock: a void of them asks "back to stock or wasted?".
        $withStock = StockMovement::query()->whereIn('order_item_id', $lines->where('status', 'sent')->modelKeys())->where('type', 'sale')
            ->distinct()->pluck('order_item_id')->flip();

        // Each sent item's latest ticket: its own reprint if any, else the ticket it was sent on,
        // followed to the backup printer when that ticket was moved there.
        $jobs = PrintJob::query()->where('order_id', $order->id)->where('kind', 'order')->with('printer:id,name')->get()->keyBy('id');
        $reprints = $jobs->whereNotNull('order_item_id')->sortBy('id')->groupBy('order_item_id');
        $ticketOf = function (OrderItem $line) use ($jobs, $reprints): ?PrintJob {
            $job = $reprints->get($line->id)?->last() ?? $jobs->get((int) $line->print_job_id);
            for ($hops = 0; $job?->rerouted_to_job_id && $jobs->has($job->rerouted_to_job_id) && $hops < 5; $hops++) {
                $job = $jobs->get($job->rerouted_to_job_id);
            }

            return $job;
        };

        return [
            'id' => $order->id,
            'number' => $order->number,
            'business_date' => $order->business_date->toDateString(),
            'status' => $order->status,
            'table' => $order->table->only(['id', 'name', 'area']),
            'waiter' => $order->waiter->only(['id', 'name']),
            'opened_at' => $order->opened_at->toIso8601String(),
            'total' => $lines->sum(fn (OrderItem $l) => $l->lineTotal()),
            'draft_count' => $lines->where('status', 'draft')->count(),
            'lines' => $lines->map(fn (OrderItem $l) => [
                'id' => $l->id,
                'item_id' => $l->item_id,
                'item_name' => $l->item_name,
                'department_id' => $l->department_id,
                'qty' => $l->qty,
                'voided_qty' => $l->voided_qty,
                'active_qty' => $l->activeQty(),
                'note' => $l->note,
                'base_price' => $l->base_price,
                'unit_price' => $l->unit_price,
                'price_overridden' => $l->price_overridden_by !== null,
                'price_rule' => $l->priceLabel(),
                'sponsor' => $l->price_overridden_by === null ? ($l->pricing['sponsor'] ?? null) : null, // attribution only
                'status' => $l->status,
                'send_batch_id' => $l->send_batch_id,
                'client_uuid' => $l->client_uuid,
                'has_stock' => $withStock->has($l->id),
                'print' => ($job = $l->status === 'sent' ? $ticketOf($l) : null) ? [
                    'job_id' => $job->id,
                    'printer' => $job->printer?->name,
                    'status' => $job->status,
                    'attempts' => $job->attempts,
                    'reprint' => $job->order_item_id !== null,
                    'error' => in_array($job->status, ['queued', 'dead'], true) ? $job->last_error : null,
                ] : null,
            ])->values(),
            // Moves to another table (who, when, why); the order keeps everything else.
            'transfers' => $order->transfers->map(fn ($m) => [
                'from' => $m->fromTable->name, 'to' => $m->toTable->name, 'by' => $m->user->name, 'reason' => $m->reason, 'at' => $m->created_at->toIso8601String(),
            ])->values(),
            'batches' => $order->batches->map(fn (SendBatch $b) => [
                'id' => $b->id,
                'sent_at' => $b->sent_at->toIso8601String(),
                'sent_by' => $b->user->only(['id', 'name']),
                'note' => $b->note,
                'print_jobs' => $b->printJobs->map(fn (PrintJob $j) => [
                    'id' => $j->id,
                    'printer' => $j->printer->name,
                    'copy_no' => $j->copy_no,
                    'status' => $j->status,
                ])->values(),
            ])->values(),
        ];
    }
}
