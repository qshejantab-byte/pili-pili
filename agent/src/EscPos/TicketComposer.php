<?php

namespace PiliAgent\EscPos;

use DateTimeImmutable;

/**
 * Turns a print-job payload (built by the cloud's TicketBuilder) into a Layout.
 * Order tickets: one slip per department section, each with the full header, so Kitchen and Pastry
 * sharing one printer still get separate slips. Prices are never printed on kitchen/bar tickets.
 */
final class TicketComposer
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array{attempt?: int, rerouted_from?: ?string}  $delivery  facts about this delivery, not part of the immutable payload
     */
    public function compose(array $payload, array $delivery = []): Layout
    {
        return match ($payload['type'] ?? null) {
            'order' => $this->order($payload, $delivery),
            'test' => $this->test($payload),
            'bill' => $this->money($payload, false),
            'receipt' => $this->money($payload, true),
            'void' => $this->voidTicket($payload),
            default => throw new UnsupportedJob('Unsupported ticket type: '.($payload['type'] ?? 'none')),
        };
    }

    /** @param array<string, mixed> $p */
    private function order(array $p, array $delivery): Layout
    {
        $width = (int) ($p['chars_per_line'] ?? 48);
        $locale = (string) ($p['locale'] ?? 'en');
        $t = fn (string $key) => Labels::get($locale, $key);
        $layout = new Layout($width);

        $sections = $p['sections'] ?? [];
        if ($sections === []) {
            throw new UnsupportedJob('Order ticket without sections.');
        }

        foreach ($sections as $section) {
            $layout->text(mb_strtoupper((string) $section['department']), Layout::DOUBLE, true, 'center');
            if (! empty($p['reprint'])) {
                // One item printed again on its own (the waiter tapped Reprint next to it).
                $layout->text('*** '.$t('reprint').' ***', Layout::DOUBLE, true, 'center', true);
            } elseif (($p['copy'] ?? 0) > 0) {
                $layout->text(' '.$t('copy').' '.$p['copy'].' ', Layout::DOUBLE, true, 'center', true);
            }
            if (($delivery['attempt'] ?? 1) > 1) {
                $layout->text($t('retry'), Layout::NORMAL, true, 'center', true);
            }
            if (! empty($delivery['rerouted_from'])) {
                $layout->text($t('rerouted').' '.$delivery['rerouted_from'], Layout::NORMAL, true, 'center');
            }
            if (! empty($p['offline'])) {
                $layout->text($t('offline'), Layout::NORMAL, true, 'center', true);
            }
            $layout->rule('=');

            $table = trim($t('table').' '.$p['table']['name']);
            $layout->columns($table, '#'.$p['order']['number'], Layout::DOUBLE, true);
            if (! empty($p['table']['area'])) {
                $layout->text((string) $p['table']['area']);
            }
            $layout->text($t('waiter').': '.$p['waiter']);
            $sequence = (int) ($p['batch']['sequence'] ?? 1);
            $layout->columns($t('sent').' '.self::time((string) $p['sent_at']), $sequence > 1 ? $t('send_no').' '.$sequence : '');
            if (! empty($p['note'])) {
                $layout->rule('-');
                $layout->text($t('note').': '.$p['note'], Layout::NORMAL, true, 'left', false, 2);
            }
            $layout->rule('-');

            $count = 0;
            foreach ($section['lines'] as $line) {
                $count += (int) $line['qty'];
                $prefix = $line['qty'].' x ';
                $layout->text($prefix.$line['name'], Layout::TALL, true, 'left', false, mb_strlen($prefix));
                if (! empty($line['note'])) {
                    $layout->text('  > '.$line['note'], Layout::NORMAL, true, 'left', false, 4);
                }
            }

            $layout->rule('-');
            $layout->columns($t('items').': '.$count, $t('order').' #'.$p['order']['number']);
            $layout->feed(2)->cut();
        }

        return $layout;
    }

    /**
     * Customer bill (before payment) or receipt (after). Amounts are integers; nothing is recalculated here.
     *
     * @param  array<string, mixed>  $p
     */
    private function money(array $p, bool $receipt): Layout
    {
        foreach (['bill', 'order', 'table', 'waiter', 'lines', 'subtotal', 'total', 'printed_at'] as $key) {
            if (! isset($p[$key])) {
                throw new UnsupportedJob("Incomplete bill/receipt: {$key} missing.");
            }
        }
        if (! is_array($p['lines']) || $p['lines'] === [] || ($receipt && ! is_array($p['payments'] ?? null))) {
            throw new UnsupportedJob('Incomplete bill/receipt: no lines or payments.');
        }
        $width = (int) ($p['chars_per_line'] ?? 48);
        $locale = (string) ($p['locale'] ?? 'en');
        $t = fn (string $key) => Labels::get($locale, $key);
        $m = fn (int $amount) => number_format($amount, 0, '.', $locale === 'fr' ? ' ' : ',').' '.($p['currency'] ?? 'RWF');
        $layout = new Layout($width);

        if (! empty($p['logo']['data'])) {
            $layout->image((int) $p['logo']['width_bytes'], (int) $p['logo']['height'], (string) $p['logo']['data']);
        }
        if (! empty($p['venue']['name'])) {
            $layout->text((string) $p['venue']['name'], Layout::DOUBLE, true, 'center');
        }
        if (! empty($p['venue']['phone'])) {
            $layout->text((string) $p['venue']['phone'], Layout::NORMAL, false, 'center');
        }
        $layout->feed();
        if (($p['copy'] ?? 0) > 0) {
            $layout->text($t('copy').' '.$p['copy'], Layout::DOUBLE, true, 'center', true);
        }
        $layout->text($t($receipt ? 'receipt_title' : 'bill_title'), Layout::TALL, true, 'center');
        if (! empty($p['bill']['split'])) {
            $layout->text($t('split'), Layout::NORMAL, false, 'center');
        }
        if ($receipt && ! empty($p['amended'])) {
            $layout->text($t('amended'), Layout::NORMAL, true, 'center', true);
        }
        if (! empty($p['offline'])) {
            $layout->text($t('offline'), Layout::NORMAL, true, 'center', true);
        }
        $layout->rule('=');
        $layout->columns($t('bill_no').' '.$p['bill']['label'], self::time((string) ($receipt ? ($p['paid_at'] ?? $p['printed_at']) : $p['printed_at'])));
        $layout->columns(trim($t('table').' '.$p['table']), $t('order').' #'.$p['order']['number']);
        $layout->text($t('waiter').': '.$p['waiter']);
        $layout->rule('-');

        foreach ($p['lines'] as $line) {
            $amount = $m((int) $line['line_total']);
            $label = $line['qty'].' x '.$line['name'];
            if (mb_strlen($label) + mb_strlen($amount) + 1 <= $width) {
                $layout->columns($label, $amount);
            } else {
                $layout->text($label, Layout::NORMAL, false, 'left', false, mb_strlen($line['qty'].' x '));
                $layout->text($amount, Layout::NORMAL, false, 'right');
            }
            if ($line['qty'] > 1) {
                $layout->text('    @ '.$m((int) $line['unit_price']));
            }
            // Optional (server 1.3+): the price rule that set this price, e.g. "Happy hour".
            if (! empty($line['price_label'])) {
                $layout->text('    * '.$line['price_label'], Layout::NORMAL, false, 'left', false, 6);
            }
        }

        $layout->rule('-');
        $layout->columns($t('subtotal'), $m((int) $p['subtotal']));
        if (($p['discount'] ?? 0) > 0) {
            $layout->columns($t('discount').(! empty($p['discount_label']) ? ' '.$p['discount_label'] : ''), '-'.$m((int) $p['discount']));
        }
        if (($p['service_charge'] ?? 0) > 0) {
            $layout->columns($t('service').' '.$p['service_charge_percent'].'%', $m((int) $p['service_charge']));
        }
        $layout->columns($t('total'), $m((int) $p['total']), Layout::TALL, true);

        if ($receipt) {
            $layout->rule('-');
            foreach ($p['payments'] ?? [] as $payment) {
                $layout->columns($t($payment['method']).(! empty($payment['reference']) ? ' '.$payment['reference'] : ''), $m((int) $payment['amount']));
                if (! empty($payment['tip'])) {
                    $layout->columns('  '.$t('tip'), $m((int) $payment['tip']));
                }
                if ($payment['method'] === 'cash' && ! empty($payment['tendered'])) {
                    $layout->columns('  '.$t('received'), $m((int) $payment['tendered']));
                }
            }
            foreach ($p['reversals'] ?? [] as $reversal) {
                $label = $t('refund').' '.$t($reversal['method']).(($reversal['status'] ?? '') === 'refund_due' ? ' ('.$t('refund_due').')' : '');
                $layout->columns($label, '-'.$m((int) $reversal['amount']));
            }
            if (($p['change'] ?? 0) > 0) {
                $layout->columns($t('change'), $m((int) $p['change']), Layout::TALL, true);
            }
            if (! empty($p['cashier'])) {
                $layout->text($t('cashier').': '.$p['cashier']);
            }
        } else {
            if (($p['paid'] ?? 0) > 0) {
                $layout->columns($t('paid'), '-'.$m((int) $p['paid']));
            }
            $layout->columns($t('balance'), $m((int) ($p['balance'] ?? $p['total'])), Layout::TALL, true);
            $layout->text($t('not_receipt'), Layout::NORMAL, false, 'center');
        }

        $layout->rule('-');
        if (! empty($p['venue']['footer'])) {
            $layout->text((string) $p['venue']['footer'], Layout::NORMAL, false, 'center');
        }
        $layout->text($t('thanks'), Layout::NORMAL, true, 'center');
        $layout->feed(2)->cut();

        return $layout;
    }

    /**
     * Kitchen/bar CANCEL ticket for sent units that were voided (phase 5).
     *
     * @param  array<string, mixed>  $p
     */
    private function voidTicket(array $p): Layout
    {
        foreach (['department', 'order', 'table', 'lines', 'voided_at'] as $key) {
            if (! isset($p[$key])) {
                throw new UnsupportedJob("Incomplete cancel ticket: {$key} missing.");
            }
        }
        $width = (int) ($p['chars_per_line'] ?? 48);
        $locale = (string) ($p['locale'] ?? 'en');
        $t = fn (string $key) => Labels::get($locale, $key);
        $layout = new Layout($width);

        $layout->text(mb_strtoupper((string) $p['department']), Layout::DOUBLE, true, 'center');
        $layout->text($t('void_title'), Layout::TALL, true, 'center', true);
        $layout->rule('=');
        $layout->columns(trim($t('table').' '.$p['table']['name']), '#'.$p['order']['number'], Layout::DOUBLE, true);
        $layout->text($t('waiter').': '.($p['waiter'] ?? ''));
        $layout->rule('-');
        foreach ($p['lines'] as $line) {
            $prefix = '- '.$line['qty'].' x ';
            $layout->text($prefix.$line['name'], Layout::TALL, true, 'left', false, mb_strlen($prefix));
        }
        $layout->rule('-');
        if (! empty($p['reason'])) {
            $layout->text($t('reason').': '.$p['reason']);
        }
        $layout->columns($t('by').': '.($p['voided_by'] ?? ''), self::time((string) $p['voided_at']));
        $layout->feed(2)->cut();

        return $layout;
    }

    /** @param array<string, mixed> $p */
    private function test(array $p): Layout
    {
        $width = (int) ($p['chars_per_line'] ?? 48);
        $locale = (string) ($p['locale'] ?? 'en');
        $t = fn (string $key) => Labels::get($locale, $key);
        $layout = new Layout($width);

        $layout->text($t('test'), Layout::DOUBLE, true, 'center');
        if (! empty($p['venue'])) {
            $layout->text((string) $p['venue'], Layout::NORMAL, true, 'center');
        }
        $layout->rule('=');
        $layout->text($t('printer').': '.$p['printer']);
        $layout->text($t('address').': '.($p['location'] ?? $p['ip'].':'.$p['port']));
        $layout->text($t('paper').': '.$p['paper_mm'].' mm');
        $layout->text($t('chars').': '.$width);
        $layout->text($t('charset').': '.($p['codepage'] ?? 'cp858'));
        $layout->text($t('accents').': é è ê à â ç ô û ù ï ë €');
        if (! empty($p['requested_by'])) {
            $layout->text($t('requested').': '.$p['requested_by'].' · '.self::time((string) ($p['requested_at'] ?? 'now')));
        }
        $layout->rule('-');
        $layout->text($t('fit'));
        $layout->text(self::ruler($width));
        $layout->text('BIG / GRAND', Layout::DOUBLE, true, 'center');
        $layout->text($t('ok'), Layout::NORMAL, false, 'center');
        $layout->feed(2)->cut();

        return $layout;
    }

    /** "1234567890" repeated to exactly $width characters, so a wrong paper setting is obvious. */
    public static function ruler(int $width): string
    {
        return substr(str_repeat('1234567890', intdiv($width, 10) + 1), 0, $width);
    }

    /** Venue local time as sent by the cloud (the ISO string carries the venue's offset). */
    private static function time(string $iso): string
    {
        try {
            return (new DateTimeImmutable($iso))->format('d/m H:i');
        } catch (\Exception) {
            return $iso;
        }
    }
}
