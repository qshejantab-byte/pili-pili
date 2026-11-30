<?php

namespace Tests\Agent;

/** Payloads shaped exactly like the cloud's TicketBuilder output. */
final class Payloads
{
    /** @return array<string, mixed> */
    public static function order(int $chars = 48, int $copy = 0, string $locale = 'en'): array
    {
        return [
            'type' => 'order', 'copy' => $copy, 'locale' => $locale,
            'paper_mm' => [32 => 58, 48 => 80, 64 => 112][$chars], 'chars_per_line' => $chars,
            'venue' => 'Pili Pili', 'printer' => 'Kitchen printer',
            'order' => ['id' => 9, 'number' => 12, 'business_date' => '2026-11-30'],
            'table' => ['name' => 'T4', 'area' => 'Terrasse'],
            'waiter' => 'Alice', 'sent_by' => 'Alice', 'sent_at' => '2026-11-30T19:42:00+02:00',
            'batch' => ['id' => 5, 'sequence' => 2],
            'sections' => [
                ['department' => 'Kitchen', 'lines' => [
                    ['qty' => 2, 'name' => 'Brochette de chèvre', 'note' => 'sans piment'],
                    ['qty' => 1, 'name' => 'Tilapia grillé entier avec frites, salade verte et sauce maison du chef', 'note' => null],
                ]],
                ['department' => 'Pastry', 'lines' => [['qty' => 1, 'name' => 'Gâteau chocolat', 'note' => null]]],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function test(int $chars = 48): array
    {
        return [
            'type' => 'test', 'printer' => 'Bar', 'ip' => '10.0.0.2', 'port' => 9100,
            'paper_mm' => [32 => 58, 48 => 80, 64 => 112][$chars], 'chars_per_line' => $chars,
            'codepage' => 'cp858', 'locale' => 'en', 'venue' => 'Pili Pili',
        ];
    }
}
