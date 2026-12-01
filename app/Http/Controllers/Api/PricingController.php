<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ManagesRecords;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Item;
use App\Models\OrderItem;
use App\Models\PriceRule;
use App\Models\Sponsor;
use App\Models\VenueEvent;
use App\Services\Pricing\PricingService;
use App\Services\Pricing\PromotionReport;
use App\Support\BusinessDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Phase 6: sponsors (sponsors.manage), events (events.manage), price rules (prices.manage) and the sponsor report. */
class PricingController extends Controller
{
    use ManagesRecords;

    public function __construct(private readonly PricingService $pricing) {}

    // ── Sponsors ──

    public function sponsors(): JsonResponse
    {
        return response()->json(['data' => Sponsor::query()->orderBy('name')->get()]);
    }

    public function storeSponsor(Request $request): JsonResponse
    {
        return response()->json($this->createRecord(Sponsor::class, $this->sponsorData($request)), 201);
    }

    public function updateSponsor(Request $request, Sponsor $sponsor): JsonResponse
    {
        return response()->json($this->updateRecord($sponsor, $this->sponsorData($request, $sponsor)));
    }

    public function destroySponsor(Sponsor $sponsor): JsonResponse
    {
        return $this->deleteRecord($sponsor);
    }

    // ── Events ──

    public function events(): JsonResponse
    {
        $now = CarbonImmutable::now(BusinessDay::TIMEZONE);
        $events = VenueEvent::query()->withCount('rules')->orderByDesc('starts_at')->get()
            // Venue time with its offset (e.g. 2026-12-05T18:00:00+02:00), never UTC: what staff typed is what they see.
            ->map(fn (VenueEvent $e) => [...$e->toArray(), 'starts_at' => $e->starts_at->toIso8601String(), 'ends_at' => $e->ends_at->toIso8601String(),
                'status' => $e->status($now)]);

        return response()->json(['data' => $events]);
    }

    public function storeEvent(Request $request): JsonResponse
    {
        $data = $this->eventData($request);
        $data['created_by'] = $request->user()->id;

        return response()->json($this->createRecord(VenueEvent::class, $data), 201);
    }

    public function updateEvent(Request $request, VenueEvent $event): JsonResponse
    {
        return response()->json($this->updateRecord($event, $this->eventData($request, $event)));
    }

    public function destroyEvent(VenueEvent $event): JsonResponse
    {
        return $this->deleteRecord($event);
    }

    // ── Price rules ──

    public function rules(): JsonResponse
    {
        $now = CarbonImmutable::now(BusinessDay::TIMEZONE);
        $uses = OrderItem::query()->whereNotNull('price_rule_id')->selectRaw('price_rule_id, COUNT(*) AS n')->groupBy('price_rule_id')->pluck('n', 'price_rule_id');
        $rules = PriceRule::query()->with(['event', 'sponsor:id,name,active', 'item:id,name,base_price,category_id', 'category:id,name'])
            ->orderByDesc('active')->orderBy('name')->get()
            ->map(fn (PriceRule $r) => $this->present($r, $now, (int) ($uses[$r->id] ?? 0)));

        return response()->json(['data' => $rules, 'now' => $now->toIso8601String()]);
    }

    public function rule(PriceRule $rule): JsonResponse
    {
        $now = CarbonImmutable::now(BusinessDay::TIMEZONE);
        $rule->load(['event', 'sponsor:id,name,active', 'item:id,name,base_price,category_id', 'category:id,name']);
        $history = AuditLog::query()->with('user:id,name')
            ->where(fn ($q) => $q->where('entity_type', 'price_rule')->where('entity_id', $rule->id))
            ->orWhere(fn ($q) => $q->where('action', 'price_rule.deleted')->where('context->id', $rule->id))
            ->latest('id')->limit(50)->get(['id', 'user_id', 'action', 'before', 'after', 'created_at']);

        return response()->json([
            'rule' => $this->present($rule, $now, OrderItem::where('price_rule_id', $rule->id)->count()),
            'preview' => $this->pricing->preview($rule, $now),
            'history' => $history,
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $existing = $request->filled('id') ? PriceRule::find($request->integer('id')) : null;
        $data = $this->ruleData($request, $existing);
        $rule = $existing ? (clone $existing) : new PriceRule(['priority' => 0, 'active' => true]);
        $rule->fill($data);
        $rule->setRelations([]);

        return response()->json($this->pricing->preview($rule));
    }

    public function storeRule(Request $request): JsonResponse
    {
        $rule = $this->pricing->create($request->user(), $this->ruleData($request));

        return response()->json($this->present($rule->load(['event', 'sponsor', 'item', 'category']), CarbonImmutable::now(BusinessDay::TIMEZONE), 0), 201);
    }

    public function updateRule(Request $request, PriceRule $rule): JsonResponse
    {
        $seen = (int) $request->validate(['version' => ['required', 'integer', 'min:1']])['version'];
        $rule = $this->pricing->update($request->user(), $rule, $this->ruleData($request, $rule), $seen);

        return response()->json($this->present($rule->load(['event', 'sponsor', 'item', 'category']), CarbonImmutable::now(BusinessDay::TIMEZONE),
            OrderItem::where('price_rule_id', $rule->id)->count()));
    }

    public function destroyRule(Request $request, PriceRule $rule): JsonResponse
    {
        $this->pricing->delete($request->user(), $rule);

        return response()->json(status: 204);
    }

    /** Items and categories to aim a rule at (read-only, for prices.manage). */
    public function targets(): JsonResponse
    {
        return response()->json([
            'categories' => Category::query()->with('menu:id,name')->withCount('items')->orderBy('name')->get(['id', 'menu_id', 'name', 'active']),
            'items' => Item::query()->orderBy('name')->get(['id', 'category_id', 'name', 'base_price', 'active']),
        ]);
    }

    // ── Report ──

    /** Promotions and what they cost the venue (sponsors as attribution only). Kept under reports.sponsors. */
    public function sponsorReport(Request $request, PromotionReport $report): JsonResponse
    {
        $today = BusinessDay::today();
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return response()->json($report->between($data['from'] ?? $today, $data['to'] ?? $today));
    }

    // ── Validation ──

    /** @return array<string, mixed> */
    private function sponsorData(Request $request, ?Sponsor $sponsor = null): array
    {
        return $request->validate([
            'name' => [$sponsor ? 'sometimes' : 'required', 'string', 'max:80', Rule::unique('sponsors', 'name')->ignore($sponsor?->id)],
            'contact' => ['sometimes', 'nullable', 'string', 'max:120'],
            'active' => ['sometimes', 'boolean'],
        ]);
    }

    /** @return array<string, mixed> */
    private function eventData(Request $request, ?VenueEvent $event = null): array
    {
        $need = $event ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => [$need, 'string', 'max:80'],
            'starts_at' => [$need, 'date_format:Y-m-d\TH:i'],
            'ends_at' => [$need, 'date_format:Y-m-d\TH:i'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $start = CarbonImmutable::parse($data['starts_at'] ?? $event?->starts_at, BusinessDay::TIMEZONE);
        $end = CarbonImmutable::parse($data['ends_at'] ?? $event?->ends_at, BusinessDay::TIMEZONE);
        if ($end->lte($start)) {
            abort(response()->json(['message' => __('pos.pricing.end_after_start'), 'errors' => ['ends_at' => [__('pos.pricing.end_after_start')]]], 422));
        }
        foreach (['starts_at' => $start, 'ends_at' => $end] as $k => $v) {
            if (isset($data[$k])) {
                $data[$k] = $v->format('Y-m-d H:i:s');
            }
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function ruleData(Request $request, ?PriceRule $rule = null): array
    {
        $need = $rule ? 'sometimes' : 'required';
        // A new rule needs a target and a schedule; an edit only needs them when it changes them.
        $target = $rule === null || $request->hasAny(['item_id', 'category_id']) ? 'required_without:category_id' : 'nullable';
        $window = $rule === null || $request->hasAny(['event_id', 'days', 'start_time', 'end_time']) ? 'required_without:event_id' : 'nullable';
        $validator = validator($request->all(), [
            'name' => [$need, 'string', 'max:80'],
            'item_id' => ['nullable', $target, 'prohibits:category_id', Rule::exists('items', 'id')],
            'category_id' => ['nullable', Rule::exists('categories', 'id')],
            'event_id' => ['nullable', 'prohibits:days,start_time,end_time,valid_from,valid_until', Rule::exists('events', 'id')],
            'days' => ['nullable', $window, 'integer', 'between:1,127'],
            'start_time' => ['nullable', $window, 'date_format:H:i'],
            'end_time' => ['nullable', $window, 'date_format:H:i', 'different:start_time'],
            'valid_from' => ['nullable', 'date_format:Y-m-d'],
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
            'type' => [$need, Rule::in(PriceRule::TYPES)],
            'value' => [$need, 'integer', 'min:0', 'max:'.Item::MAX_PRICE],
            'sponsor_id' => ['nullable', Rule::exists('sponsors', 'id')->where('active', true)],
            'priority' => ['sometimes', 'integer', 'between:-100,100'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $validator->after(function (Validator $v) use ($request, $rule) {
            $type = $request->input('type', $rule?->type);
            $value = (int) $request->input('value', $rule?->value);
            if ($type === 'percent' && ($value < 1 || $value > 10_000)) {
                $v->errors()->add('value', __('pos.pricing.percent_range'));
            }
            if ($type === 'fixed' && $value < 1) {
                $v->errors()->add('value', __('pos.pricing.fixed_positive'));
            }
        });
        $data = $validator->validate();
        // A complete target and schedule are always sent together, so a partial edit cannot mix them.
        if ($rule === null || $request->hasAny(['item_id', 'category_id'])) {
            $data['item_id'] = $request->input('item_id');
            $data['category_id'] = $request->input('item_id') ? null : $request->input('category_id');
        }
        if ($rule === null || $request->hasAny(['event_id', 'days', 'start_time', 'end_time'])) {
            foreach (['event_id', 'days', 'start_time', 'end_time', 'valid_from', 'valid_until'] as $k) {
                $data[$k] = $request->input($k);
            }
        }
        unset($data['version']);

        return $data;
    }

    /** @return array<string, mixed> */
    private function present(PriceRule $rule, CarbonImmutable $now, int $uses): array
    {
        $from = $now;
        $next = $rule->event_id === null ? collect($rule->occurrences($from, $from->addDays(14)))->first() : null;

        return [
            ...$rule->only(['id', 'name', 'item_id', 'category_id', 'event_id', 'days', 'type', 'value', 'sponsor_id', 'priority', 'active', 'version']),
            'start_time' => $rule->start_time ? substr($rule->startTime(), 0, 5) : null,
            'end_time' => $rule->end_time ? substr($rule->endTime(), 0, 5) : null,
            'valid_from' => $rule->valid_from?->toDateString(),
            'valid_until' => $rule->valid_until?->toDateString(),
            'target' => $rule->item_id ? ['type' => 'item', 'name' => $rule->item?->name, 'base_price' => $rule->item?->base_price]
                : ['type' => 'category', 'name' => $rule->category?->name],
            'event' => $rule->event ? ['id' => $rule->event->id, 'name' => $rule->event->name, 'starts_at' => $rule->event->starts_at->toIso8601String(),
                'ends_at' => $rule->event->ends_at->toIso8601String(), 'active' => $rule->event->active] : null,
            'sponsor' => $rule->sponsor ? ['id' => $rule->sponsor->id, 'name' => $rule->sponsor->name, 'active' => $rule->sponsor->active] : null,
            'status' => $rule->status($now),
            'next' => $next ? ['from' => $next[0]->toIso8601String(), 'to' => $next[1]->toIso8601String()] : null,
            'uses' => $uses,
        ];
    }
}
