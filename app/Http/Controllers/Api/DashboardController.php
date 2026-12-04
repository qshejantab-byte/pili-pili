<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\DayClose;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PriceRule;
use App\Models\Printer;
use App\Models\PrinterStatus;
use App\Models\PrintJob;
use App\Models\Shift;
use App\Models\StockItem;
use App\Models\User;
use App\Services\Billing\DayCloseService;
use App\Services\Billing\ShiftService;
use App\Support\BusinessDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The home overview. Every block is computed from the same sources as its own screen and is only included
 * when the user holds the permission for that screen, so the dashboard never shows more than the user may see.
 */
class DashboardController extends Controller
{
    private const STUCK_SECONDS = 120;

    public function __invoke(Request $request, DayCloseService $days, ShiftService $shifts): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $today = BusinessDay::today();
        [$start, $end] = BusinessDay::window($today);
        $out = [
            'business_date' => $today,
            'window' => ['from' => $start->toIso8601String(), 'to' => $end->toIso8601String()],
            'previous_day_open' => $user->hasPermission('dayclose.approve') || $user->hasPermission('reports.dayclose')
                ? $days->nextDayToClose() < $today ? $days->nextDayToClose() : null
                : null,
        ];

        if ($user->hasPermission('reports.dayclose') || $user->hasPermission('dayclose.approve') || $user->hasPermission('reports.sales')) {
            $report = $days->report($today);
            $out['sales'] = [
                'net' => $report['sales']['net'], 'orders' => $report['sales']['orders'], 'paid' => $report['sales']['paid'],
                'outstanding' => $report['sales']['outstanding'], 'voided' => $report['sales']['voided'], 'discounts' => $report['sales']['discounts'],
                'by_method' => collect($report['money']['by_method'])->map(fn ($m) => $m['net'])->all(),
                'money_net' => $report['money']['net'], 'refunds_due' => $report['money']['refunds_due'],
                'promotions_absorbed' => $report['promotions']['total_absorbed'],
                'reconciled' => $report['reconciliation']['ok'],
                'closed' => DayClose::where('business_date', $today)->exists(),
            ];
            $out['by_hour'] = Payment::query()->where('business_date', $today)->where('status', 'confirmed')
                ->get(['amount', 'confirmed_at', 'created_at'])
                ->groupBy(fn (Payment $p) => CarbonImmutable::instance($p->confirmed_at ?? $p->created_at)->setTimezone(BusinessDay::TIMEZONE)->format('H'))
                ->map(fn ($g) => (int) $g->sum('amount'))->sortKeys()->all();
        }

        if ($user->hasPermission('tables.view_all')) {
            $out['tables'] = DiningTable::query()->where('active', true)->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')
                ->map(fn ($n) => (int) $n)->all();
            $out['open_orders'] = Order::query()->whereIn('status', ['open', 'billed', 'amending'])->count();
        }

        if ($user->hasPermission('shifts.view_all')) {
            $out['shifts'] = Shift::query()->where('status', 'open')->with('user:id,name')->orderBy('opened_at')->get()
                ->map(fn (Shift $s) => ['id' => $s->id, 'user' => $s->user->name, 'opened_at' => $s->opened_at->toIso8601String(), 'expected_cash' => $shifts->expectedCash($s)]);
        }

        if ($user->hasPermission('payments.confirm')) {
            $out['pending_payments'] = Payment::query()->reserving()->count();
        }

        if ($user->hasPermission('printers.view_health') || $user->hasPermission('printers.manage')) {
            $hasPrinters = Printer::query()->where('active', true)->exists();
            $out['printing'] = [
                'printers' => Printer::query()->where('active', true)->count(),
                'down' => Printer::query()->where('active', true)->whereHas('status', fn ($q) => $q->whereIn('state', ['offline', 'paper_out'])
                    ->where('checked_at', '>', now()->subSeconds(PrinterStatus::FRESH_SECONDS)))->count(),
                'failed' => PrintJob::query()->where('status', 'dead')->whereNull('rerouted_to_job_id')->count(),
                'stuck' => PrintJob::query()->where('status', 'queued')->where('created_at', '<', now()->subSeconds(self::STUCK_SECONDS))->count(),
                'agent_online' => ! $hasPrinters || Agent::query()->whereNull('revoked_at')->get()->contains(fn (Agent $a) => $a->isOnline()),
            ];
        }

        if ($user->hasPermission('stock.view')) { // phase 8: stock items low or out (never-counted ones are not alerts)
            $out['stock_attention'] = StockItem::query()->where('active', true)->get()->filter(fn (StockItem $s) => in_array($s->status(), ['low', 'out'], true))->count();
        }

        if ($user->hasPermission('prices.manage')) {
            $now = CarbonImmutable::now(BusinessDay::TIMEZONE);
            $out['active_rules'] = PriceRule::query()->where('active', true)->with(['event', 'sponsor:id,name,active'])->get()
                ->filter(fn (PriceRule $r) => $r->appliesAt($now))->map(fn (PriceRule $r) => ['id' => $r->id, 'name' => $r->name])->values();
        }

        return response()->json($out);
    }
}
