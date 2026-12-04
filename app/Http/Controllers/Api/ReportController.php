<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AccessGuard;
use App\Services\Reports\Reports;
use App\Support\BusinessDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Reports (Phase 9, docs/REPORTS.md): one endpoint, one permission per report, checked here. */
class ReportController extends Controller
{
    /** Which permission each report needs. */
    public const PERMISSIONS = [
        'summary' => 'reports.sales', 'hours' => 'reports.sales', 'items' => 'reports.sales', 'staff' => 'reports.sales',
        'departments' => 'reports.department', 'discounts' => 'reports.discounts', 'promotions' => 'reports.sponsors',
        'voids' => 'reports.voids', 'payments' => 'reports.payments', 'refunds' => 'reports.payments', 'electronic' => 'reports.payments',
        'print' => 'reports.print', 'shifts' => 'reports.dayclose',
    ];

    private const MAX_DAYS = 366;

    public function __construct(private readonly Reports $reports, private readonly AccessGuard $guard) {}

    public function show(Request $request, string $report): JsonResponse
    {
        abort_unless(isset(self::PERMISSIONS[$report]), 404);
        $this->guard->assertPermission($request->user(), self::PERMISSIONS[$report]);
        $today = BusinessDay::today();
        $range = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = $range['from'] ?? $today;
        $to = $range['to'] ?? $from;
        abort_if(CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) >= self::MAX_DAYS, 422, __('pos.reports.range_too_long', ['days' => self::MAX_DAYS]));

        return response()->json($this->reports->build($report, $from, $to));
    }
}
