<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\SetupController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

/*
| Every route below the auth group checks a permission on the server.
| The same keys drive what the Vue app shows (POS_REBUILD_PLAN.md §3).
*/

Route::get('/setup/status', [SetupController::class, 'status']);
Route::post('/setup', [SetupController::class, 'store'])->middleware('throttle:setup');

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:pin-login');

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

    Route::get('/settings', [AdminController::class, 'showSettings'])->middleware('permission:settings.manage');
    Route::patch('/settings', [AdminController::class, 'updateSettings'])->middleware('permission:settings.manage');
});
