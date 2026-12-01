<?php

namespace App\Models;

use App\Support\BusinessDay;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A price rule (POS_REBUILD_PLAN.md §4): one item or one category, during an event or a weekly window,
 * of type percent (basis points off), fixed (RWF off) or price (a set price), optionally paid for by a sponsor.
 *
 * Rules are configuration: they can be edited, and every edit is audited and bumps `version`. Order lines
 * keep a frozen copy of the rule that priced them, so an edit never changes an order, bill or receipt.
 */
#[Fillable(['name', 'item_id', 'category_id', 'event_id', 'days', 'start_time', 'end_time', 'valid_from', 'valid_until',
    'type', 'value', 'sponsor_id', 'priority', 'active', 'version', 'created_by', 'updated_by'])]
class PriceRule extends Model
{
    public const TYPES = ['percent', 'fixed', 'price'];

    /** ISO weekday (1 = Monday … 7 = Sunday) → bit. */
    public const ALL_DAYS = 127;

    protected $hidden = ['created_at'];

    protected function casts(): array
    {
        return [
            'days' => 'integer', 'value' => 'integer', 'priority' => 'integer', 'version' => 'integer', 'active' => 'boolean',
            'valid_from' => 'date:Y-m-d', 'valid_until' => 'date:Y-m-d',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(VenueEvent::class, 'event_id');
    }

    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(Sponsor::class);
    }

    public static function dayBit(CarbonInterface $date): int
    {
        return 1 << ($date->isoWeekday() - 1);
    }

    /** The unit price this rule gives for a base price. Integer RWF, never negative. */
    public function priceFor(int $base): int
    {
        return match ($this->type) {
            'percent' => $base - Money::percentOf($base, $this->value),
            'fixed' => max(0, $base - $this->value),
            'price' => $this->value,
        };
    }

    /** Does the rule's schedule cover this moment? (Activity and the event's own switch included.) */
    public function appliesAt(CarbonInterface $at): bool
    {
        if (! $this->active || $this->sponsorInactive()) {
            return false;
        }
        $local = CarbonImmutable::instance($at)->setTimezone(BusinessDay::TIMEZONE);
        if ($this->event_id !== null) {
            return $this->event !== null && $this->event->covers($local);
        }

        $time = $local->format('H:i:s');
        $start = $this->startTime();
        $end = $this->endTime();
        if ($start < $end) {
            $windowDate = ($time >= $start && $time < $end) ? $local : null;
        } elseif ($time >= $start) {
            $windowDate = $local; // tonight's window, started today
        } elseif ($time < $end) {
            $windowDate = $local->subDay(); // last night's window, still running after midnight
        } else {
            $windowDate = null;
        }

        return $windowDate !== null && $this->windowOpensOn($windowDate);
    }

    /** A window belongs to the date it opens on: that date's weekday and the valid_from / valid_until range. */
    private function windowOpensOn(CarbonInterface $date): bool
    {
        $day = $date->toDateString();

        return ($this->days & self::dayBit($date)) !== 0
            && ($this->valid_from === null || $day >= $this->valid_from->toDateString())
            && ($this->valid_until === null || $day <= $this->valid_until->toDateString());
    }

    /**
     * Periods (venue time, half-open) when the schedule is in force between $from and $to.
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function occurrences(CarbonInterface $from, CarbonInterface $to): array
    {
        $from = CarbonImmutable::instance($from)->setTimezone(BusinessDay::TIMEZONE);
        $to = CarbonImmutable::instance($to)->setTimezone(BusinessDay::TIMEZONE);
        if ($this->event_id !== null) {
            $event = $this->event;
            if ($event === null || ! $event->active || $event->ends_at->lte($from) || $event->starts_at->gte($to)) {
                return [];
            }

            return [[$event->starts_at->max($from), $event->ends_at->min($to)]];
        }

        $periods = [];
        [$sh, $sm] = array_map('intval', explode(':', $this->startTime()));
        [$eh, $em] = array_map('intval', explode(':', $this->endTime()));
        for ($day = $from->subDay()->startOfDay(); $day->lt($to); $day = $day->addDay()) {
            if (! $this->windowOpensOn($day)) {
                continue;
            }
            $open = $day->setTime($sh, $sm);
            $close = $day->setTime($eh, $em);
            if ($close->lte($open)) {
                $close = $close->addDay();
            }
            if ($close->gt($from) && $open->lt($to)) {
                $periods[] = [$open->max($from), $close->min($to)];
            }
        }

        return $periods;
    }

    /** disabled | expired | upcoming | active (in force now) | scheduled (valid, but not at this moment). */
    public function status(CarbonInterface $now): string
    {
        $local = CarbonImmutable::instance($now)->setTimezone(BusinessDay::TIMEZONE);
        if (! $this->active || $this->sponsorInactive() || ($this->event_id !== null && $this->event && ! $this->event->active)) {
            return 'disabled';
        }
        if ($this->event_id !== null) {
            return match (true) {
                $this->event === null => 'expired',
                $local->gte($this->event->ends_at) => 'expired',
                $local->lt($this->event->starts_at) => 'upcoming',
                default => 'active',
            };
        }
        if ($this->valid_until !== null && $local->toDateString() > $this->valid_until->toDateString()
            && ! $this->appliesAt($local)) {
            return 'expired';
        }
        if ($this->appliesAt($local)) {
            return 'active';
        }
        if ($this->valid_from !== null && $local->toDateString() < $this->valid_from->toDateString()) {
            return 'upcoming';
        }

        return 'scheduled';
    }

    /** A rule whose sponsor was switched off (the sponsorship ended) stops applying. Sponsors are attribution only. */
    public function sponsorInactive(): bool
    {
        return $this->sponsor_id !== null && $this->sponsor !== null && ! $this->sponsor->active;
    }

    /** Most specific first: event before weekly window, item before category, then priority, then the older rule. */
    public function rankKey(): array
    {
        return [$this->event_id !== null ? 0 : 1, $this->item_id !== null ? 0 : 1, -$this->priority, $this->id];
    }

    public function startTime(): string
    {
        return strlen((string) $this->start_time) === 5 ? $this->start_time.':00' : (string) $this->start_time;
    }

    public function endTime(): string
    {
        return strlen((string) $this->end_time) === 5 ? $this->end_time.':00' : (string) $this->end_time;
    }

    /** The frozen copy stored on an order line. */
    public function snapshot(int $basePrice, int $unitPrice): array
    {
        return [
            'rule_id' => $this->id, 'rule_name' => $this->name, 'rule_version' => $this->version,
            'type' => $this->type, 'value' => $this->value, 'base_price' => $basePrice, 'unit_price' => $unitPrice,
            'event' => $this->event?->name, 'sponsor' => $this->sponsor?->name,
        ];
    }
}
