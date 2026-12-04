<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\DayClose;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderItemVoid;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\PriceRule;
use App\Models\Printer;
use App\Models\PrinterStatus;
use App\Models\PrintJob;
use App\Models\ReconciliationIncident;
use App\Models\Shift;
use App\Models\StockItem;
use App\Models\SyncOperation;
use App\Models\User;
use App\Services\Billing\DayCloseService;
use App\Services\Billing\ShiftService;
use App\Services\Reports\MoneyPeriod;
use App\Services\Reports\Reports;
use App\Services\Reports\SalesPeriod;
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

    public function __invoke(Request $request, DayCloseService $days, ShiftService $shifts, Reports $reports): JsonResponse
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

        // ── Phase 9: performance (same figures as the reports, never a second calculation) ──
        if ($user->hasPermission('reports.sales')) {
            $table = fn (string $report, string $key) => collect($reports->build($report, $today, $today)['tables'])->firstWhere('key', $key)['rows'];
            $summary = $reports->build('summary', $today, $today);
            $out['average_order'] = collect($summary['cards'])->firstWhere('key', 'average_order')['value'];
            $out['top_items'] = array_slice(array_map(fn ($r) => ['item' => $r['item'], 'sold' => $r['sold'], 'item_sales' => $r['item_sales']], $table('items', 'by_item')), 0, 5);
            $out['staff'] = array_map(fn ($r) => ['name' => $r['name'], 'orders' => $r['orders'], 'item_sales' => $r['item_sales']], $table('staff', 'waiters'));
            $out['trend'] = $this->trend($today);
        }
        if ($user->hasPermission('reports.department')) {
            $out['departments'] = array_map(fn ($r) => ['department' => $r['department'], 'item_sales' => $r['item_sales'], 'share' => $r['share']],
                collect($reports->build('departments', $today, $today)['tables'])->first()['rows']);
        }
        if ($user->hasPermission('reports.voids')) {
            $voids = OrderItemVoid::query()->where('business_date', $today);
            $out['voids_today'] = ['count' => (clone $voids)->count(), 'amount' => (int) $voids->sum('amount')];
        }
        if ($user->hasPermission('reports.payments')) {
            $out['refunds_today'] = [
                'reversed' => (int) PaymentReversal::query()->where('business_date', $today)->sum('amount'),
                'outstanding' => (int) PaymentReversal::query()->whereIn('refund_status', PaymentReversal::REFUND_OPEN)->sum('amount'),
            ];
            $out['electronic_issues'] = [
                'pending' => Payment::query()->reserving()->count(),
                'failed_today' => Payment::query()->whereIn('method', ['momo', 'card'])->whereIn('status', ['failed', 'expired'])->whereBetween('created_at', [$start, $end])->count(),
                'open_incidents' => ReconciliationIncident::query()->where('status', 'open')->count(),
            ];
        }
        if ($user->hasPermission('dayclose.approve') || $user->hasPermission('audit.view')) {
            $out['sync_conflicts'] = SyncOperation::query()->where('status', 'conflict')->count();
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

    /** The last 7 business days: net sales (by the orders' day) and money collected (by the payments' day). */
    private function trend(string $today): array
    {
        $from = CarbonImmutable::parse($today)->subDays(6)->toDateString();
        $net = SalesPeriod::between($from, $today)->netByDate();
        $money = MoneyPeriod::between($from, $today);
        $received = $money->payments->groupBy(fn ($p) => $p->business_date->toDateString())->map->sum('amount');
        $reversed = $money->reversals->groupBy(fn ($r) => $r->business_date->toDateString())->map->sum('amount');

        return collect(range(6, 0))->map(function ($ago) use ($today, $net, $received, $reversed) {
            $date = CarbonImmutable::parse($today)->subDays($ago)->toDateString();

            return ['date' => $date, 'net_sales' => (int) ($net[$date] ?? 0), 'collected' => (int) ($received[$date] ?? 0) - (int) ($reversed[$date] ?? 0)];
        })->all();
    }
}
