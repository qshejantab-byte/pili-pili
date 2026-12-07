<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * The stock units (POS_REBUILD_PLAN.md §6). Each unit belongs to a kind and has a factor to that kind's base unit.
 * Quantities are stored in the base unit, so converting is one exact multiplication:
 *   mass:   g (base), kg = 1 000 g
 *   volume: ml (base), L = 1 000 ml
 *   counted units (piece, bottle, can, glass, plate, crate…): each is its own kind and never converts to another
 *   (a bottle is not a piece, a crate is not always 24 bottles).
 */
final class StockUnits
{
    /** @var array<string, array{kind: string, factor: int}> */
    public const UNITS = [
        'g' => ['kind' => 'mass', 'factor' => 1],
        'kg' => ['kind' => 'mass', 'factor' => 1000],
        'ml' => ['kind' => 'volume', 'factor' => 1],
        'l' => ['kind' => 'volume', 'factor' => 1000],
        'pcs' => ['kind' => 'pcs', 'factor' => 1],
        'bottle' => ['kind' => 'bottle', 'factor' => 1],
        'can' => ['kind' => 'can', 'factor' => 1],
        'glass' => ['kind' => 'glass', 'factor' => 1],
        'cup' => ['kind' => 'cup', 'factor' => 1],
        'shot' => ['kind' => 'shot', 'factor' => 1],
        'plate' => ['kind' => 'plate', 'factor' => 1],
        'portion' => ['kind' => 'portion', 'factor' => 1],
        'slice' => ['kind' => 'slice', 'factor' => 1],
        'pack' => ['kind' => 'pack', 'factor' => 1],
        'box' => ['kind' => 'box', 'factor' => 1],
        'carton' => ['kind' => 'carton', 'factor' => 1],
        'crate' => ['kind' => 'crate', 'factor' => 1],
        'bag' => ['kind' => 'bag', 'factor' => 1],
        'sachet' => ['kind' => 'sachet', 'factor' => 1],
        'jar' => ['kind' => 'jar', 'factor' => 1],
        'tin' => ['kind' => 'tin', 'factor' => 1],
        'tray' => ['kind' => 'tray', 'factor' => 1],
        'roll' => ['kind' => 'roll', 'factor' => 1],
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys(self::UNITS);
    }

    public static function factor(string $unit): int
    {
        return self::UNITS[$unit]['factor'] ?? throw new InvalidArgumentException("Unknown unit [{$unit}].");
    }

    public static function kind(string $unit): string
    {
        return self::UNITS[$unit]['kind'] ?? throw new InvalidArgumentException("Unknown unit [{$unit}].");
    }

    /** Units a quantity of this unit can be entered in (kg ↔ g, L ↔ ml; a bottle only in bottles). */
    public static function compatible(string $unit): array
    {
        $kind = self::kind($unit);

        return array_keys(array_filter(self::UNITS, fn ($u) => $u['kind'] === $kind));
    }

    public static function canConvert(string $from, string $to): bool
    {
        return isset(self::UNITS[$from], self::UNITS[$to]) && self::kind($from) === self::kind($to);
    }
}
