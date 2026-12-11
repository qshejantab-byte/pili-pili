<?php

namespace PiliAgent\Offline;

use DateTimeImmutable;

/**
 * Print payloads made at the venue, in the same shape as the cloud's TicketBuilder and BillTicketBuilder,
 * so the existing TicketComposer lays them out. Offline documents are clearly marked:
 * the order number is local (L1, L2…) and the bill is labelled OFFLINE-xxxx until the cloud numbers it.
 */
final class LocalTickets
{
    private const PAPER = [58 => 32, 80 => 48, 112 => 64];

    public function __construct(private readonly array $snapshot) {}

    /**
     * One kitchen/bar ticket per printer, with a section per department (like the cloud).
     * A department whose printer is switched off prints on that printer's backup; with neither, no ticket.
     *
     * @return array<int, array<string, mixed>> payload by printer id
     */
    public function orderTickets(array $doc, array $lines, string $sentBy, DateTimeImmutable $at, ?string $note = null): array
    {
        $byPrinter = [];
        foreach ($lines as $line) {
            $department = $this->department($line['department_id']);
            $printer = $this->routePrinter($department['printer_id'] ?? null);
            if ($printer === null) {
                continue;
            }
            $byPrinter[$printer['id']]['printer'] = $printer;
            $byPrinter[$printer['id']]['sections'][$department['id']]['department'] = $department['name'];
            $byPrinter[$printer['id']]['sections'][$department['id']]['lines'][] = ['qty' => $line['qty'], 'name' => $line['item_name'], 'note' => $line['note']];
        }

        $settings = $this->snapshot['settings'];
        $out = [];
        foreach ($byPrinter as $printerId => $group) {
            $out[$printerId] = [
                'type' => 'order', 'copy' => 0, 'locale' => $settings['ticket_locale'], 'offline' => true,
                'paper_mm' => $group['printer']['paper_mm'], 'chars_per_line' => self::PAPER[$group['printer']['paper_mm']] ?? 48,
                'venue' => $settings['venue_name'], 'printer' => $group['printer']['name'],
                'order' => ['id' => $doc['id'], 'number' => $doc['number'], 'business_date' => $doc['business_date']],
                'table' => ['name' => $doc['table']['name'], 'area' => $doc['table']['area']],
                'waiter' => $doc['waiter']['name'], 'sent_by' => $sentBy, 'sent_at' => $at->format(DATE_ATOM),
                'batch' => ['id' => null, 'sequence' => $doc['sends']], 'note' => $note,
                'sections' => array_values($group['sections']),
            ];
        }

        return $out;
    }

    /**
     * The CANCEL ticket for voided sent units, on the department's printer (or its backup), like the cloud's.
     *
     * @return array{0: ?int, 1: array<string, mixed>}
     */
    public function voidTicket(array $doc, array $line, int $qty, string $reason, string $by, DateTimeImmutable $at): array
    {
        $department = $this->department($line['department_id']);
        $printer = $this->routePrinter($department['printer_id'] ?? null);
        if ($printer === null) {
            return [null, []];
        }

        return [$printer['id'], [
            'type' => 'void', 'copy' => 0, 'locale' => $this->snapshot['settings']['ticket_locale'], 'offline' => true,
            'paper_mm' => $printer['paper_mm'], 'chars_per_line' => self::PAPER[$printer['paper_mm']] ?? 48, 'printer' => $printer['name'],
            'department' => $department['name'], 'order' => ['id' => $doc['id'], 'number' => $doc['number']],
            'table' => ['name' => $doc['table']['name'], 'area' => $doc['table']['area']], 'waiter' => $doc['waiter']['name'],
            'voided_by' => $by, 'voided_at' => $at->format(DATE_ATOM), 'lines' => [['qty' => $qty, 'name' => $line['item_name']]], 'reason' => $reason,
        ]];
    }

    /** @return array{0: ?int, 1: array<string, mixed>} the cashier printer and the bill or receipt payload */
    public function bill(array $doc, array $bill, string $by, bool $receipt, DateTimeImmutable $at): array
    {
        $settings = $this->snapshot['settings'];
        $printer = null;
        foreach ($this->snapshot['printers'] as $p) {
            if ($p['is_cashier'] && $p['active']) {
                $printer = $p;
                break;
            }
        }
        $payload = [
            'type' => $receipt ? 'receipt' : 'bill', 'locale' => $settings['default_locale'], 'currency' => $settings['currency'], 'offline' => true,
            'venue' => ['name' => $settings['venue_name'], 'phone' => $settings['phone'], 'footer' => $settings['receipt_footer']],
            'bill' => ['id' => $bill['id'], 'number' => $bill['number'], 'version' => 1, 'label' => $bill['label'], 'business_date' => $doc['business_date'], 'split' => false],
            'order' => ['id' => $doc['id'], 'number' => $doc['number']],
            'table' => $doc['table']['name'], 'waiter' => $doc['waiter']['name'],
            'lines' => $bill['lines'],
            'subtotal' => $bill['subtotal'], 'discount' => $bill['discount'], 'discount_label' => null,
            'service_charge' => $bill['service_charge'], 'service_charge_percent' => self::percentLabel($bill['service_charge_bp']),
            'total' => $bill['total'], 'printed_at' => $at->format(DATE_ATOM),
            'paid' => $bill['paid'], 'balance' => $bill['balance'], 'cashier' => $by,
            'copy' => 0, 'paper_mm' => $printer['paper_mm'] ?? 80, 'chars_per_line' => self::PAPER[$printer['paper_mm'] ?? 80] ?? 48, 'printer' => $printer['name'] ?? null,
        ];
        if ($receipt) {
            $payments = $bill['payments'] ?? [];
            $payload += ['paid_at' => $at->format(DATE_ATOM), 'amended' => false, 'reversals' => [], 'tips' => 0,
                'payments' => array_map(fn ($p) => ['method' => 'cash', 'amount' => $p['amount'], 'tip' => 0, 'tendered' => $p['tendered'], 'change' => $p['change'], 'reference' => null], $payments),
                'change' => array_sum(array_column($payments, 'change'))];
        }

        return [$printer['id'] ?? null, $payload];
    }

    private function department(int $id): array
    {
        foreach ($this->snapshot['departments'] as $d) {
            if ($d['id'] === $id) {
                return $d;
            }
        }

        return ['id' => $id, 'name' => '?', 'printer_id' => null];
    }

    private function routePrinter(?int $id): ?array
    {
        // Turned off, or not reachable from this PC (USB/Bluetooth on another PC, or a phone/tablet printer): its backup.
        $usable = fn (?array $p) => $p !== null && $p['active'] && ($p['here'] ?? true);
        $printer = $this->printer($id);
        if ($printer !== null && ! $usable($printer)) {
            $printer = $this->printer($printer['fallback_printer_id']);
        }

        return $usable($printer) ? $printer : null;
    }

    public function printer(?int $id): ?array
    {
        foreach ($this->snapshot['printers'] as $p) {
            if ($id !== null && $p['id'] === $id) {
                return $p;
            }
        }

        return null;
    }

    private static function percentLabel(int $bp): string
    {
        return $bp % 100 === 0 ? (string) intdiv($bp, 100) : intdiv($bp, 100).'.'.rtrim(sprintf('%02d', $bp % 100), '0');
    }
}
