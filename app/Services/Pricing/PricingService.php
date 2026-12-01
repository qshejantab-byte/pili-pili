<?php

namespace App\Services\Pricing;

use App\Exceptions\PosConflict;
use App\Models\Item;
use App\Models\OrderItem;
use App\Models\PriceRule;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Orders\PriceResolver;
use App\Support\BusinessDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Price rule management: save with an audit trail and optimistic locking, and explain what a rule does
 * (affected items, new prices, next periods, overlaps and which rule wins) before it is saved.
 */
final class PricingService
{
    /** How far ahead overlaps are looked for, for weekly rules. */
    private const HORIZON_DAYS = 60;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PriceResolver $prices,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, array $data): PriceRule
    {
        return DB::transaction(function () use ($actor, $data) {
            $rule = PriceRule::create([...$this->normalise($data), 'version' => 1, 'created_by' => $actor->id])->refresh(); // database defaults (active, priority)
            $this->audit->record('price_rule.created', $rule, after: $this->auditView($rule));

            return $rule;
        });
    }

    /**
     * Saves an edit. `version` must be the version the editor saw: two managers editing the same rule cannot
     * silently overwrite each other (409 stale_rule).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, PriceRule $rule, array $data, int $seenVersion): PriceRule
    {
        return DB::transaction(function () use ($actor, $rule, $data, $seenVersion) {
            $rule = PriceRule::query()->lockForUpdate()->findOrFail($rule->id);
            if ($rule->version !== $seenVersion) {
                throw PosConflict::because('stale_rule');
            }
            $before = $this->auditView($rule);
            $rule->fill($this->normalise($data, $rule));
            if (! $rule->isDirty()) {
                return $rule;
            }
            $rule->version++;
            $rule->updated_by = $actor->id;
            $rule->save();
            $action = $rule->wasChanged('active') && count($rule->getChanges()) <= 4 // active, version, updated_by, updated_at
                ? ($rule->active ? 'price_rule.activated' : 'price_rule.deactivated')
                : 'price_rule.updated';
            $after = $this->auditView($rule);
            $this->audit->record($action, $rule, array_diff_assoc($before, $after) ?: $before, array_diff_assoc($after, $before));

            return $rule;
        });
    }

    /** Only a rule that never priced an order line can be deleted; otherwise it is switched off. */
    public function delete(User $actor, PriceRule $rule): void
    {
        DB::transaction(function () use ($rule) {
            $rule = PriceRule::query()->lockForUpdate()->findOrFail($rule->id);
            if (OrderItem::where('price_rule_id', $rule->id)->exists()) {
                throw PosConflict::because('rule_in_use');
            }
            $before = $this->auditView($rule);
            $rule->delete();
            $this->audit->record('price_rule.deleted', null, $before, context: ['entity' => 'price_rule', 'id' => $before['id']]);
        });
    }

    /**
     * What a rule (saved or not) would do.
     *
     * @return array<string, mixed>
     */
    public function preview(PriceRule $rule, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now(BusinessDay::TIMEZONE);
        $rule->loadMissing(['event', 'sponsor', 'item', 'category']);
        $items = $this->targetItems($rule);

        [$from, $to] = $this->horizon($rule, $now);
        $periods = $rule->occurrences($from, $to);

        // Other rules that could price the same items.
        $others = PriceRule::query()
            ->where('active', true)
            ->when($rule->exists, fn ($q) => $q->whereKeyNot($rule->id))
            ->where(fn ($q) => $q->whereIn('item_id', $items->pluck('id'))->orWhereIn('category_id', $items->pluck('category_id')->unique()))
            ->with(['event', 'sponsor:id,name,active'])
            ->get();

        $conflicts = [];
        foreach ($others as $other) {
            $shared = $items->filter(fn (Item $i) => $other->item_id === $i->id || ($other->item_id === null && $other->category_id === $i->category_id));
            if ($shared->isEmpty() || $other->sponsorInactive()) {
                continue;
            }
            $overlap = $this->firstOverlap($periods, $other->occurrences($from, $to));
            if ($overlap === null) {
                continue;
            }
            $thisWins = $this->rank($rule) <=> $other->rankKey();
            $conflicts[] = [
                'rule' => ['id' => $other->id, 'name' => $other->name, 'type' => $other->type, 'value' => $other->value, 'priority' => $other->priority,
                    'target' => $other->item_id ? 'item' : 'category', 'event' => $other->event?->name],
                'items' => $shared->pluck('name')->take(8)->values(),
                'items_count' => $shared->count(),
                'overlap_from' => $overlap[0]->toIso8601String(),
                'overlap_to' => $overlap[1]->toIso8601String(),
                'winner' => $thisWins < 0 ? 'this' : 'other',
                'reason' => $this->whyWins($rule, $other),
            ];
        }

        return [
            'status' => $rule->status($now),
            'applies_now' => $rule->appliesAt($now),
            'next' => collect($periods)->filter(fn ($p) => $p[1]->gt($now))->take(5)
                ->map(fn ($p) => ['from' => $p[0]->toIso8601String(), 'to' => $p[1]->toIso8601String()])->values(),
            'items' => $items->map(function (Item $i) use ($rule) {
                $price = $rule->priceFor($i->base_price);

                return [
                    'id' => $i->id, 'name' => $i->name, 'active' => $i->active, 'base_price' => $i->base_price, 'price' => $price,
                    // What the venue gives away per unit (the venue absorbs promotions; sponsors only lend their name).
                    'absorbed' => max(0, $i->base_price - $price),
                    'warning' => match (true) {
                        $price === $i->base_price => 'no_change',
                        $price > $i->base_price => 'higher',
                        $price === 0 => 'free',
                        default => null,
                    },
                ];
            })->values(),
            'conflicts' => $conflicts,
        ];
    }

    /** @return Collection<int, Item> */
    public function targetItems(PriceRule $rule): Collection
    {
        return Item::query()
            ->when($rule->item_id, fn ($q) => $q->whereKey($rule->item_id), fn ($q) => $q->where('category_id', $rule->category_id))
            ->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name', 'category_id', 'base_price', 'active']);
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function normalise(array $data, ?PriceRule $rule = null): array
    {
        $out = $data;
        if (array_key_exists('event_id', $data) && $data['event_id'] !== null) {
            $out = [...$out, 'days' => null, 'start_time' => null, 'end_time' => null, 'valid_from' => null, 'valid_until' => null];
        } elseif (array_key_exists('days', $data)) {
            $out['event_id'] = null;
        }
        if (array_key_exists('item_id', $data) && $data['item_id'] !== null) {
            $out['category_id'] = null;
        } elseif (array_key_exists('category_id', $data) && $data['category_id'] !== null) {
            $out['item_id'] = null;
        }
        foreach (['start_time', 'end_time'] as $k) {
            if (isset($out[$k]) && strlen($out[$k]) === 5) {
                $out[$k] .= ':00';
            }
        }

        return $out;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function horizon(PriceRule $rule, CarbonImmutable $now): array
    {
        if ($rule->event_id !== null && $rule->event) {
            return [$rule->event->starts_at, $rule->event->ends_at];
        }
        $from = $now;
        if ($rule->valid_from !== null && $rule->valid_from->toDateString() > $now->toDateString()) {
            $from = CarbonImmutable::parse($rule->valid_from->toDateString(), BusinessDay::TIMEZONE);
        }

        return [$from, $from->addDays(self::HORIZON_DAYS)];
    }

    /**
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $a
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $b
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    private function firstOverlap(array $a, array $b): ?array
    {
        $best = null;
        foreach ($a as [$a0, $a1]) {
            foreach ($b as [$b0, $b1]) {
                $start = $a0->max($b0);
                $end = $a1->min($b1);
                if ($start->lt($end) && ($best === null || $start->lt($best[0]))) {
                    $best = [$start, $end];
                }
            }
        }

        return $best;
    }

    /** An unsaved rule ranks as the newest. */
    private function rank(PriceRule $rule): array
    {
        $key = $rule->rankKey();
        $key[3] ??= PHP_INT_MAX;

        return $key;
    }

    private function whyWins(PriceRule $rule, PriceRule $other): string
    {
        $a = $this->rank($rule);
        $b = $other->rankKey();

        return match (true) {
            $a[0] !== $b[0] => 'event_beats_weekly',
            $a[1] !== $b[1] => 'item_beats_category',
            $a[2] !== $b[2] => 'priority',
            default => 'older_rule',
        };
    }

    /** @return array<string, mixed> */
    private function auditView(PriceRule $rule): array
    {
        return collect($rule->only(['name', 'item_id', 'category_id', 'event_id', 'days', 'start_time', 'end_time', 'type', 'value', 'sponsor_id', 'priority', 'active', 'version']))
            ->merge(['valid_from' => $rule->valid_from?->toDateString(), 'valid_until' => $rule->valid_until?->toDateString(), 'id' => $rule->id])
            ->all();
    }
}
