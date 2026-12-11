<?php

namespace App\Services\Printing;

use App\Models\Printer;
use Illuminate\Validation\ValidationException;

/**
 * Chooses the printer a ticket goes to (POS_REBUILD_PLAN.md §5 step 3):
 * the printer if on and not reported down, else its backup if on and not down,
 * else whichever of the two is on (the ticket waits and retries). Never a printer that is turned off.
 */
final class PrinterRouter
{
    public static function usable(?Printer $printer): ?Printer
    {
        $fallback = $printer?->fallback;

        foreach ([[$printer, true], [$fallback, true], [$printer, false], [$fallback, false]] as [$candidate, $mustBeUp]) {
            if ($candidate?->active && (! $mustBeUp || ! $candidate->isDown())) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The printer for bills and receipts: the one chosen on the till; else the receipt printer set for the device
     * the request comes from (Settings → Devices), if it is on; else the first cashier printer.
     * Returns null when the venue has no cashier printer (the bill is still valid; print it from the browser).
     */
    public static function cashier(?int $printerId = null): ?Printer
    {
        $query = fn () => Printer::query()->with(['status', 'fallback.status']);

        if ($printerId !== null) {
            $printer = $query()->find($printerId);
            if ($printer === null || ! $printer->active) {
                throw ValidationException::withMessages(['printer_id' => __('pos.printing.printer_off')]);
            }

            return self::usable($printer);
        }

        $deviceDefault = app(CurrentDevice::class)->device?->receipt_printer_id;
        if ($deviceDefault !== null && ($printer = $query()->where('active', true)->find($deviceDefault)) !== null) {
            return self::usable($printer);
        }

        return self::usable($query()->where('is_cashier', true)->where('active', true)->orderBy('id')->first());
    }
}
