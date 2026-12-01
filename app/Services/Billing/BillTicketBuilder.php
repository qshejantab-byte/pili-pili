<?php

namespace App\Services\Billing;

use App\Models\Bill;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\Printer;
use App\Models\Setting;
use App\Services\Printing\LogoRaster;

/**
 * Payloads for bills and receipts, laid out by the agent (same print path as kitchen tickets).
 * The receipt content is fixed once (receipts.payload); each print job adds only printer details and the copy number.
 */
class BillTicketBuilder
{
    /** @return array<string, mixed> printer-independent content of a bill or receipt */
    public function content(Bill $bill, bool $receipt): array
    {
        $bill->loadMissing(['lines.orderItem:id,pricing,price_overridden_by', 'order.table', 'order.waiter', 'creator']);
        $settings = Setting::current();

        $content = [
            'type' => $receipt ? 'receipt' : 'bill',
            'locale' => $bill->locale,
            'currency' => $settings?->currency ?? 'RWF',
            'venue' => [
                'name' => $settings?->venue_name,
                'phone' => $settings?->phone,
                'footer' => $settings?->receipt_footer,
            ],
            'bill' => [
                'id' => $bill->id,
                'number' => $bill->number,
                'version' => $bill->version,
                'label' => $bill->label(),
                'business_date' => $bill->business_date->toDateString(),
                'split' => $bill->origin === 'split',
            ],
            'order' => ['id' => $bill->order_id, 'number' => $bill->order->number],
            'table' => $bill->order->table->name,
            'waiter' => $bill->order->waiter->name,
            'lines' => $bill->lines->map(fn ($l) => [
                'qty' => $l->qty, 'name' => $l->item_name, 'unit_price' => $l->unit_price, 'line_total' => $l->line_total,
                ...($l->priceLabel() ? ['price_label' => $l->priceLabel()] : []),
            ])->values()->all(),
            'subtotal' => $bill->subtotal,
            'discount' => $bill->discount,
            'discount_label' => $bill->discount_type === 'percent' ? $bill->discount_value.'%' : null,
            'service_charge' => $bill->service_charge,
            'service_charge_percent' => BillCalculator::percentLabel($bill->service_charge_bp),
            'total' => $bill->total,
            'printed_at' => now()->toIso8601String(),
        ];

        if (! $receipt) {
            return [...$content, 'paid' => $bill->netPaid(), 'balance' => $bill->balance(), 'cashier' => $bill->creator->name];
        }

        // Every version of this bill number: an amended bill keeps the payments taken on earlier versions.
        $lineage = Bill::query()->where('number', $bill->number)->where('version', '<=', $bill->version)->pluck('id');
        $payments = Payment::query()->whereIn('bill_id', $lineage)->where('status', 'confirmed')->with('recorder:id,name')->orderBy('id')->get();
        $reversals = PaymentReversal::query()->whereIn('bill_id', $lineage)->orderBy('id')->get();
        $previous = $bill->origin === 'amendment' || Bill::query()->where('number', $bill->number)->where('version', '<', $bill->version)->where('status', 'superseded')->whereNotNull('paid_at')->exists();

        return [
            ...$content,
            'paid' => $bill->netPaid(),
            'paid_at' => $bill->paid_at?->toIso8601String(),
            'amended' => $previous,
            'reversals' => $reversals->map(fn (PaymentReversal $r) => [
                'method' => $r->method, 'amount' => $r->amount, 'status' => $r->refund_status,
            ])->all(),
            'cashier' => $payments->last()?->recorder->name,
            'payments' => $payments->map(fn (Payment $p) => [
                'method' => $p->method,
                'amount' => $p->amount,
                'tip' => $p->tip,
                'tendered' => $p->tendered,
                'change' => $p->change_given,
                'reference' => $p->provider_reference ? '***'.substr($p->provider_reference, -4) : null, // ASCII: prints on every character table
            ])->all(),
            'tips' => (int) $payments->sum('tip'),
            'change' => (int) $payments->sum('change_given'),
        ];
    }

    /**
     * Adds printer details and the copy number to fixed content.
     *
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    public function forPrinter(array $content, Printer $printer, int $copy): array
    {
        return [
            ...$content,
            'copy' => $copy,
            'paper_mm' => $printer->paper_mm,
            'chars_per_line' => Printer::PAPER_SIZES[$printer->paper_mm] ?? 48,
            'printer' => $printer->name,
            'logo' => LogoRaster::forPaper($printer->paper_mm),
        ];
    }
}
