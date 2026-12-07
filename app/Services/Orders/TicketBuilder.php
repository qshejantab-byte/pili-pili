<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\Printer;
use App\Models\SendBatch;
use App\Models\Setting;
use Illuminate\Support\Collection;

/**
 * Builds the self-contained payload of a kitchen/bar ticket. Prices are not printed on tickets.
 * The Local Agent (phase 3) lays it out for the printer's paper width, in the venue's ticket language.
 */
final class TicketBuilder
{
    /**
     * @param  Collection<int, array{department_id: int, department_name: string, qty: int, name: string, note: ?string}>  $lines  lines of this batch routed to $printer
     * @return array<string, mixed>
     */
    public function orderTicket(Order $order, SendBatch $batch, Printer $printer, Collection $lines, int $sequence): array
    {
        $settings = Setting::current();

        $sections = $lines
            ->groupBy('department_id')
            ->map(fn (Collection $group) => [
                'department' => $group->first()['department_name'],
                'lines' => $group->map(fn (array $line) => [
                    'qty' => $line['qty'],
                    'name' => $line['name'],
                    'note' => $line['note'],
                ])->values()->all(),
            ])
            ->values()
            ->all();

        return [
            'type' => 'order',
            'copy' => 0,
            'locale' => $settings?->ticket_locale ?? 'en',
            'paper_mm' => $printer->paper_mm,
            'chars_per_line' => Printer::PAPER_SIZES[$printer->paper_mm] ?? 48,
            'venue' => $settings?->venue_name,
            'printer' => $printer->name,
            'order' => ['id' => $order->id, 'number' => $order->number, 'business_date' => $order->business_date->toDateString()],
            'table' => ['name' => $order->table->name, 'area' => $order->table->area],
            'waiter' => $order->waiter->name,
            'sent_by' => $batch->user->name,
            'sent_at' => $batch->sent_at->toIso8601String(),
            'batch' => ['id' => $batch->id, 'sequence' => $sequence],
            'note' => $batch->note, // the optional note for the whole send
            'sections' => $sections,
        ];
    }
}
