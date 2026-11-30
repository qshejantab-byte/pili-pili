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
    public static function receipt(int $chars = 48, string $locale = 'en', bool $receipt = true): array
    {
        return [
            'type' => $receipt ? 'receipt' : 'bill', 'locale' => $locale, 'currency' => 'RWF', 'copy' => 0,
            'paper_mm' => [32 => 58, 48 => 80, 64 => 112][$chars], 'chars_per_line' => $chars,
            'venue' => ['name' => 'Pili Pili', 'phone' => '+250 788 000 000', 'footer' => 'Murakoze! Come back soon.'],
            'bill' => ['id' => 3, 'number' => 'B261130-0012', 'version' => 2, 'label' => 'B261130-0012 v2', 'business_date' => '2026-11-30', 'split' => false],
            'order' => ['id' => 9, 'number' => 12], 'table' => 'T4', 'waiter' => 'Alice',
            'lines' => [
                ['qty' => 2, 'name' => 'Brochette de chèvre', 'unit_price' => 3500, 'line_total' => 7000],
                ['qty' => 1, 'name' => 'Tilapia grillé entier avec frites, salade verte et sauce maison du chef', 'unit_price' => 12000, 'line_total' => 12000],
            ],
            'subtotal' => 19000, 'discount' => 1900, 'discount_label' => '10%', 'service_charge' => 1710, 'service_charge_percent' => '10',
            'total' => 18810, 'paid' => $receipt ? 18810 : 5000, 'balance' => $receipt ? 0 : 13810,
            'printed_at' => '2026-11-30T21:05:00+02:00', 'paid_at' => '2026-11-30T21:10:00+02:00', 'cashier' => 'Bob',
            'payments' => [
                ['method' => 'momo', 'amount' => 10000, 'tip' => 0, 'tendered' => null, 'change' => null, 'reference' => '***4821'],
                ['method' => 'cash', 'amount' => 8810, 'tip' => 500, 'tendered' => 10000, 'change' => 690, 'reference' => null],
            ],
            'tips' => 500, 'change' => 690,
            'logo' => ['width_bytes' => 2, 'height' => 3, 'data' => base64_encode("\xFF\x00\x0F\xF0\x00\xFF")],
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
