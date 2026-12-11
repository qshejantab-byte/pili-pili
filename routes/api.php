<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AgentApiController;
use App\Http\Controllers\Api\AgentSyncController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\CorrectionController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DayCloseController;
use App\Http\Controllers\Api\DayOrdersController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\DevicePrintController;
use App\Http\Controllers\Api\DiningTableController;
use App\Http\Controllers\Api\ElectronicPaymentController;
use App\Http\Controllers\Api\ItemController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PairController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PosController;
use App\Http\Controllers\Api\PricingController;
use App\Http\Controllers\Api\PrinterController;
use App\Http\Controllers\Api\PrintJobController;
use App\Http\Controllers\Api\PrintServiceController;
use App\Http\Controllers\Api\RecipeController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\SetupController;
use App\Http\Controllers\Api\SetupImportController;
use App\Http\Controllers\Api\ShiftController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\SyncIssueController;
use App\Http\Controllers\Api\TableAssignmentController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VoidReasonController;
use App\Http\Controllers\Api\VoidReviewController;
use App\Http\Controllers\ProviderWebhookController;
use Illuminate\Support\Facades\Route;

/*
| Every route below the auth group checks a permission on the server.
| The same keys drive what the Vue app shows (POS_REBUILD_PLAN.md §3).
*/

Route::get('/setup/status', [SetupController::class, 'status']);
Route::post('/setup', [SetupController::class, 'store'])->middleware('throttle:setup');

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:pin-login');

// The print station installer trades a pairing code for its key (Printers → Print stations).
Route::post('/pair', [PairController::class, 'pair'])->middleware('throttle:10,1');

Route::get('/venue/logo', [SettingsController::class, 'logo']);

// ── Payment providers (phase 4b): public, unauthenticated, verified by querying the provider ──
Route::match(['put', 'post'], '/providers/mtn-momo/callback/{reference}/{signature}', [ProviderWebhookController::class, 'mtnCallback'])
    ->where(['reference' => '[0-9a-fA-F-]{36}', 'signature' => '[0-9a-f]{32}'])->middleware('throttle:120,1');
Route::match(['get', 'post'], '/providers/pesapal/ipn', [ProviderWebhookController::class, 'pesapalIpn'])->middleware('throttle:120,1');

// ── Local Agent (phase 3): bearer token of a print service, never a staff session ──
Route::prefix('agent')->middleware(['auth:sanctum', 'agent', 'throttle:agent'])->group(function () {
    Route::post('/heartbeat', [AgentApiController::class, 'heartbeat']);
    Route::post('/jobs/lease', [AgentApiController::class, 'lease']);
    Route::post('/jobs/{job}/ack', [AgentApiController::class, 'ack']);
    // Phase 7: offline snapshot and replay of operations recorded during an internet outage.
    Route::get('/sync/snapshot', [AgentSyncController::class, 'snapshot']);
    Route::post('/sync/operations', [AgentSyncController::class, 'operations']);
});

Route::middleware(['auth:sanctum', 'pos.session'])->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::put('/auth/pin', [AuthController::class, 'changePin'])->middleware('throttle:pin-login');
    Route::put('/auth/locale', [AuthController::class, 'updateLocale']);

    Route::get('/permissions', [AdminController::class, 'permissions'])->middleware('permission:roles.manage|users.manage');

    Route::middleware('permission:users.manage')->group(function () {
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::patch('/users/{user}', [UserController::class, 'update']);
        Route::put('/users/{user}/permissions', [UserController::class, 'setPermissions']);
        Route::put('/users/{user}/pin', [UserController::class, 'resetPin']);
        Route::post('/users/{user}/unlock', [UserController::class, 'unlock']);
    });

    Route::get('/roles', [RoleController::class, 'index'])->middleware('permission:roles.manage|users.manage');
    Route::middleware('permission:roles.manage')->group(function () {
        Route::post('/roles', [RoleController::class, 'store']);
        Route::patch('/roles/{role}', [RoleController::class, 'update']);
        Route::delete('/roles/{role}', [RoleController::class, 'destroy']);
    });

    Route::get('/audit', [AdminController::class, 'audit'])->middleware('permission:audit.view');

    // ── Offline operation (phase 7): devices allowed at the venue agent, and sync issues ──
    Route::post('/devices', [DeviceController::class, 'register'])->middleware('throttle:10,1');
    Route::get('/devices/me', [DeviceController::class, 'me']);
    Route::get('/devices', [DeviceController::class, 'index'])->middleware('permission:settings.manage');
    Route::patch('/devices/{device}', [DeviceController::class, 'update'])->middleware('permission:settings.manage');
    Route::post('/devices/{device}/revoke', [DeviceController::class, 'revoke'])->middleware('permission:settings.manage');
    Route::get('/sync/summary', [SyncIssueController::class, 'summary'])->middleware('permission:dayclose.approve|audit.view');
    Route::get('/sync/operations', [SyncIssueController::class, 'index'])->middleware('permission:dayclose.approve|audit.view');
    Route::post('/sync/operations/{operation}/resolve', [SyncIssueController::class, 'resolve'])->middleware('permission:dayclose.approve');
    Route::post('/sync/operations/{operation}/dismiss', [SyncIssueController::class, 'dismiss'])->middleware('permission:dayclose.approve');

    // ── First set-up from the PILI products template (families, items, prices, stock) ──
    Route::post('/setup-import/menu', [SetupImportController::class, 'store'])->middleware(['permission:menu.manage', 'throttle:30,1']);

    // ── Venue settings and void reasons ──
    Route::middleware('permission:settings.manage')->group(function () {
        Route::get('/settings', [SettingsController::class, 'show']);
        Route::patch('/settings', [SettingsController::class, 'update']);
        Route::post('/settings/logo', [SettingsController::class, 'uploadLogo']);
        Route::delete('/settings/logo', [SettingsController::class, 'deleteLogo']);

        Route::get('/void-reasons', [VoidReasonController::class, 'index']);
        Route::post('/void-reasons', [VoidReasonController::class, 'store']);
        Route::put('/void-reasons/order', [VoidReasonController::class, 'reorder']);
        Route::patch('/void-reasons/{voidReason}', [VoidReasonController::class, 'update']);
        Route::delete('/void-reasons/{voidReason}', [VoidReasonController::class, 'destroy']);
    });

    // ── Floor plan ──
    Route::middleware('permission:tables.manage')->group(function () {
        Route::get('/tables', [DiningTableController::class, 'index']);
        Route::post('/tables', [DiningTableController::class, 'store']);
        Route::post('/tables/bulk', [DiningTableController::class, 'bulkStore']);
        Route::patch('/tables/{table}', [DiningTableController::class, 'update']);
        Route::delete('/tables/{table}', [DiningTableController::class, 'destroy']);
    });

    // ── Printers (department routing to a printer is checked inside DepartmentController) ──
    Route::get('/printers', [PrinterController::class, 'index'])->middleware('permission:printers.manage|menu.manage');
    Route::middleware('permission:printers.manage')->group(function () {
        Route::post('/printers', [PrinterController::class, 'store']);
        Route::patch('/printers/{printer}', [PrinterController::class, 'update']);
        Route::delete('/printers/{printer}', [PrinterController::class, 'destroy']);
    });

    // ── Menu: read with menu.manage or prices.manage; prices need prices.manage (checked in ItemController) ──
    Route::middleware('permission:menu.manage|prices.manage')->group(function () {
        Route::get('/menu', [MenuController::class, 'tree']);
        Route::patch('/items/{item}', [ItemController::class, 'update']);
    });
    // Departments: name/on-off need menu.manage, the printer choice needs printers.manage (both checked in the controller).
    Route::get('/departments', [DepartmentController::class, 'index'])->middleware('permission:menu.manage|prices.manage|printers.manage');
    Route::patch('/departments/{department}', [DepartmentController::class, 'update'])->middleware('permission:menu.manage|printers.manage');
    Route::middleware('permission:menu.manage')->group(function () {
        Route::post('/departments', [DepartmentController::class, 'store']);
        Route::put('/departments/order', [DepartmentController::class, 'reorder']);
        Route::delete('/departments/{department}', [DepartmentController::class, 'destroy']);

        Route::post('/menus', [MenuController::class, 'store']);
        Route::put('/menus/order', [MenuController::class, 'reorder']);
        Route::patch('/menus/{menu}', [MenuController::class, 'update']);
        Route::delete('/menus/{menu}', [MenuController::class, 'destroy']);

        Route::post('/categories', [MenuController::class, 'storeCategory']);
        Route::put('/menus/{menu}/categories/order', [MenuController::class, 'reorderCategories']);
        Route::patch('/categories/{category}', [MenuController::class, 'updateCategory']);
        Route::delete('/categories/{category}', [MenuController::class, 'destroyCategory']);

        Route::post('/items', [ItemController::class, 'store']);
        Route::put('/categories/{category}/items/order', [ItemController::class, 'reorder']);
        Route::delete('/items/{item}', [ItemController::class, 'destroy']);
    });

    // ── Home overview: each block is filtered by the user's permissions inside the controller ──
    Route::get('/dashboard', DashboardController::class);

    // ── Pricing (phase 6): sponsors, events, price rules, sponsor report ──
    Route::get('/sponsors', [PricingController::class, 'sponsors'])->middleware('permission:sponsors.manage|prices.manage');
    Route::middleware('permission:sponsors.manage')->group(function () {
        Route::post('/sponsors', [PricingController::class, 'storeSponsor']);
        Route::patch('/sponsors/{sponsor}', [PricingController::class, 'updateSponsor']);
        Route::delete('/sponsors/{sponsor}', [PricingController::class, 'destroySponsor']);
    });
    Route::get('/events', [PricingController::class, 'events'])->middleware('permission:events.manage|prices.manage');
    Route::middleware('permission:events.manage')->group(function () {
        Route::post('/events', [PricingController::class, 'storeEvent']);
        Route::patch('/events/{event}', [PricingController::class, 'updateEvent']);
        Route::delete('/events/{event}', [PricingController::class, 'destroyEvent']);
    });
    Route::middleware('permission:prices.manage')->group(function () {
        Route::get('/price-rules', [PricingController::class, 'rules']);
        Route::get('/price-rules/targets', [PricingController::class, 'targets']);
        Route::post('/price-rules/preview', [PricingController::class, 'preview']);
        Route::get('/price-rules/{rule}', [PricingController::class, 'rule'])->whereNumber('rule');
        Route::post('/price-rules', [PricingController::class, 'storeRule']);
        Route::patch('/price-rules/{rule}', [PricingController::class, 'updateRule']);
        Route::delete('/price-rules/{rule}', [PricingController::class, 'destroyRule']);
    });
    // Phase 9: every report through one endpoint; the permission of each report is checked in ReportController.
    Route::get('/reports/{report}', [ReportController::class, 'show'])->whereIn('report', array_keys(ReportController::PERMISSIONS))
        ->middleware('permission:reports.sales|reports.department|reports.discounts|reports.sponsors|reports.voids|reports.payments|reports.print|reports.dayclose');
    Route::get('/reports/sponsors', [PricingController::class, 'sponsorReport'])->middleware('permission:reports.sponsors');

    // ── Service (phase 2): table assignment, waiter screens, orders ──
    Route::get('/table-assignments', [TableAssignmentController::class, 'index'])->middleware('permission:tables.assign|tables.transfer');
    Route::post('/table-assignments', [TableAssignmentController::class, 'assign'])->middleware('permission:tables.assign|tables.transfer');
    Route::post('/table-assignments/release', [TableAssignmentController::class, 'release'])->middleware('permission:tables.assign');

    Route::get('/pos/tables', [PosController::class, 'tables'])->middleware('permission:tables.view_all|tables.view_assigned');
    Route::get('/pos/menu', [PosController::class, 'menu'])->middleware('permission:orders.create|orders.amend_paid');
    Route::get('/pos/void-reasons', [PosController::class, 'voidReasons'])->middleware('permission:orders.void_sent|orders.amend_paid');
    // Front office "Orders": one business day, everyone's with orders.view_all, otherwise the person's own.
    Route::get('/pos/orders', [DayOrdersController::class, 'index'])->middleware('permission:orders.create|orders.view_all');

    // Table access (assigned waiter or tables.view_all) is checked in OrderController.
    Route::post('/tables/{table}/order', [OrderController::class, 'open'])->middleware('permission:orders.create');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->middleware('permission:orders.create|orders.view_all|tables.view_all|tables.view_assigned');
    Route::post('/orders/{order}/items', [OrderController::class, 'addLine'])->middleware('permission:orders.create');
    Route::patch('/orders/{order}/items/{line}', [OrderController::class, 'updateLine'])->middleware('permission:orders.edit_draft');
    Route::delete('/orders/{order}/items/{line}', [OrderController::class, 'voidLine'])->middleware('permission:orders.void_draft');
    Route::post('/orders/{order}/send', [OrderController::class, 'send'])->middleware('permission:orders.send');
    Route::post('/orders/{order}/batches/{batch}/reprint', [OrderController::class, 'reprint'])->middleware('permission:orders.reprint');
    Route::post('/orders/{order}/items/{line}/reprint', [OrderController::class, 'reprintLine'])->middleware('permission:orders.reprint');
    Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])->middleware('permission:orders.void_draft');
    Route::post('/orders/{order}/transfer', [OrderController::class, 'transfer'])->middleware(['permission:orders.transfer', 'throttle:30,1']);

    Route::get('/print-jobs', [PrintJobController::class, 'index'])->middleware('permission:printers.manage|printers.view_health');

    // ── Printing (phase 3): print services, health, alerts, problem jobs, test print ──
    Route::middleware('permission:printers.manage')->group(function () {
        Route::get('/agents', [PrintServiceController::class, 'agents']);
        Route::post('/agents', [PrintServiceController::class, 'createAgent']);
        Route::post('/agents/{agent}/revoke', [PrintServiceController::class, 'revokeAgent']);
        Route::post('/agents/{agent}/pairing-code', [PrintServiceController::class, 'pairingCode'])->middleware('throttle:30,1');
        Route::post('/agents/{agent}/find-devices', [PrintServiceController::class, 'findDevices'])->middleware('throttle:30,1');
        Route::post('/printers/{printer}/test-print', [PrintServiceController::class, 'testPrint']);
        Route::post('/print-jobs/{job}/cancel', [PrintServiceController::class, 'cancel']);
    });
    Route::get('/printers/health', [PrintServiceController::class, 'health'])->middleware('permission:printers.manage|printers.view_health');
    // ── Printers connected to a staff phone or tablet (Bluetooth / USB), printed from the app ──
    Route::middleware(['permission:printers.device', 'throttle:device-print'])->group(function () {
        Route::get('/device-printers', [DevicePrintController::class, 'index']);
        Route::post('/device-printers/{printer}/lease', [DevicePrintController::class, 'lease']);
        Route::post('/device-printers/{printer}/jobs/{job}/ack', [DevicePrintController::class, 'ack']);
    });
    // ── Void review (2026-12-09): a second person approves or rejects each void ──
    Route::middleware('permission:voids.approve')->group(function () {
        Route::get('/voids/review', [VoidReviewController::class, 'index']);
        Route::get('/voids/review/summary', [VoidReviewController::class, 'summary']);
        Route::post('/voids/{void}/approve', [VoidReviewController::class, 'approve']);
        Route::post('/voids/{void}/reject', [VoidReviewController::class, 'reject']);
    });
    Route::get('/alerts', [PrintServiceController::class, 'alerts'])->middleware('permission:printers.manage|printers.view_health');
    Route::post('/print-jobs/{job}/retry', [PrintServiceController::class, 'retry'])->middleware('permission:printers.manage|orders.reprint');
    Route::get('/print-jobs/{job}/preview', [PrintServiceController::class, 'preview'])->middleware('permission:printers.manage|printers.view_health|orders.reprint');

    // ── Billing and payments (phase 4). Order/table access is checked in the controllers too. ──
    Route::get('/orders/{order}/billing', [BillingController::class, 'show'])->middleware('permission:bills.print|bills.reprint|payments.take|payments.confirm|orders.view_all');
    Route::post('/orders/{order}/bills', [BillingController::class, 'create'])->middleware('permission:bills.print');
    Route::post('/bills/{bill}/discount', [BillingController::class, 'discount'])->middleware('permission:pricing.apply_discount');
    Route::post('/bills/{bill}/service-charge', [BillingController::class, 'serviceCharge'])->middleware('permission:bills.print');
    Route::post('/bills/{bill}/split', [BillingController::class, 'split'])->middleware('permission:bills.split');
    Route::post('/bills/{bill}/print', [BillingController::class, 'print'])->middleware('permission:bills.print|bills.reprint');
    Route::post('/bills/{bill}/receipt/print', [BillingController::class, 'printReceipt'])->middleware('permission:bills.print|bills.reprint');
    Route::get('/bills/{bill}/preview', [BillingController::class, 'preview'])->middleware('permission:bills.print|bills.reprint|payments.take|payments.confirm|orders.view_all');

    Route::post('/bills/{bill}/payments', [PaymentController::class, 'store'])->middleware('permission:payments.take');
    Route::get('/payments/pending', [PaymentController::class, 'pending'])->middleware('permission:payments.confirm');
    Route::post('/payments/{payment}/confirm', [PaymentController::class, 'confirm'])->middleware('permission:payments.confirm');
    Route::post('/payments/{payment}/fail', [PaymentController::class, 'fail'])->middleware('permission:payments.confirm');
    Route::post('/payments/{payment}/cancel', [PaymentController::class, 'cancel'])->middleware('permission:payments.take|payments.confirm');
    Route::post('/payments/{payment}/check', [ElectronicPaymentController::class, 'check'])->middleware('permission:payments.take|payments.confirm');
    Route::get('/payments/electronic', [ElectronicPaymentController::class, 'index'])->middleware('permission:payments.confirm|payments.reverse');
    Route::post('/reversals/{reversal}/provider-refund', [ElectronicPaymentController::class, 'refund'])->middleware('permission:payments.reverse');
    Route::post('/incidents/{incident}/resolve', [ElectronicPaymentController::class, 'resolve'])->middleware('permission:payments.confirm');

    // ── Financial controls (phase 5): voids, reversals, amendments, day close ──
    Route::post('/orders/{order}/items/{line}/void', [CorrectionController::class, 'voidSent'])->middleware('permission:orders.void_sent');
    Route::post('/payments/{payment}/reverse', [CorrectionController::class, 'reverse'])->middleware('permission:payments.reverse');
    Route::post('/reversals/{reversal}/refunded', [CorrectionController::class, 'refunded'])->middleware('permission:payments.reverse');
    Route::middleware('permission:orders.amend_paid')->group(function () {
        Route::post('/bills/{bill}/amend', [CorrectionController::class, 'startAmendment']);
        Route::get('/amendments/{amendment}', [CorrectionController::class, 'showAmendment']);
        Route::post('/amendments/{amendment}/items', [CorrectionController::class, 'addItem']);
        Route::post('/amendments/{amendment}/items/{line}/remove', [CorrectionController::class, 'removeUnits']);
        Route::post('/amendments/{amendment}/finish', [CorrectionController::class, 'finishAmendment']);
    });

    Route::get('/day-close', [DayCloseController::class, 'show'])->middleware('permission:reports.dayclose|dayclose.approve');
    Route::get('/day-closes', [DayCloseController::class, 'index'])->middleware('permission:reports.dayclose|dayclose.approve');
    Route::get('/corrections', [DayCloseController::class, 'corrections'])->middleware('permission:reports.voids|reports.dayclose|dayclose.approve');
    Route::middleware('permission:dayclose.approve')->group(function () {
        Route::post('/day-close', [DayCloseController::class, 'close']);
        Route::post('/day-close/carry-over', [DayCloseController::class, 'carryOver']);
        Route::post('/day-closes/{close}/notes', [DayCloseController::class, 'addNote']);
    });

    // ── Stock (phase 8): levels, items, movements (permission per type, checked in the controller), recipes, report ──
    Route::get('/stock', [StockController::class, 'index'])->middleware('permission:stock.view|stock.manage|stock.receive|stock.adjust|stock.count|stock.recipes|reports.stock');
    Route::get('/stock/movements', [StockController::class, 'movements'])->middleware('permission:stock.view|reports.stock');
    Route::get('/stock/report', [StockController::class, 'report'])->middleware('permission:reports.stock');
    Route::post('/stock/items', [StockController::class, 'store'])->middleware('permission:stock.manage');
    Route::patch('/stock/items/{stockItem}', [StockController::class, 'update'])->middleware('permission:stock.manage');
    Route::post('/stock/items/{stockItem}/movements', [StockController::class, 'move'])->middleware('permission:stock.receive|stock.adjust|stock.count');
    Route::get('/recipes', [RecipeController::class, 'index'])->middleware('permission:stock.recipes|stock.view');
    Route::get('/recipes/{item}/versions', [RecipeController::class, 'versions'])->middleware('permission:stock.recipes|stock.view');
    Route::put('/recipes/{item}', [RecipeController::class, 'save'])->middleware('permission:stock.recipes');

    Route::get('/shifts/current', [ShiftController::class, 'current'])->middleware('permission:shifts.open_own|shifts.close_own|payments.take');
    Route::get('/shifts', [ShiftController::class, 'index'])->middleware('permission:shifts.open_own|shifts.close_own|shifts.view_all');
    Route::get('/shifts/{shift}', [ShiftController::class, 'show'])->middleware('permission:shifts.open_own|shifts.close_own|shifts.view_all');
    Route::post('/shifts', [ShiftController::class, 'open'])->middleware('permission:shifts.open_own');
    Route::post('/shifts/{shift}/close', [ShiftController::class, 'close'])->middleware('permission:shifts.close_own');
});
