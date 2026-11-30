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
            if (($p['copy'] ?? 0) > 0) {
                $layout->text(' '.$t('copy').' '.$p['copy'].' ', Layout::DOUBLE, true, 'center', true);
            }
            if (($delivery['attempt'] ?? 1) > 1) {
                $layout->text($t('retry'), Layout::NORMAL, true, 'center', true);
            }
            if (! empty($delivery['rerouted_from'])) {
                $layout->text($t('rerouted').' '.$delivery['rerouted_from'], Layout::NORMAL, true, 'center');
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
        $layout->text($t('address').': '.$p['ip'].':'.$p['port']);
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
