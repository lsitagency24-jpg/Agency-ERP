<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\SystemController;
use App\Http\Controllers\SpaController;
use Illuminate\Support\Facades\Route;

// REST API. It runs inside the web middleware group on purpose: secure session
// cookie + CSRF protection (no tokens stored in the browser).
Route::prefix('api/v1')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);

    Route::middleware('auth.api')->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/change-password', [AuthController::class, 'changePassword']);

        Route::get('/me', [MeController::class, 'show']);
        Route::put('/me/preferences', [MeController::class, 'updatePreferences']);
        Route::post('/me/context', [MeController::class, 'setContext']);

        Route::get('/dashboard', [DashboardController::class, 'show'])
            ->middleware('permission:dashboard.ceo.view,dashboard.admin.view,dashboard.manager.view,dashboard.employee.view');

        Route::middleware('permission:organization.company.view')->group(function () {
            Route::get('/companies', [OrganizationController::class, 'companies']);
            Route::get('/companies/{company}', [OrganizationController::class, 'showCompany']);
        });
        Route::middleware('permission:organization.branch.view')->group(function () {
            Route::get('/branches', [OrganizationController::class, 'branches']);
            Route::get('/branches/{branch}', [OrganizationController::class, 'showBranch']);
        });

        Route::get('/settings', [SystemController::class, 'settings'])->middleware('permission:system.settings.view');
        Route::get('/audit-logs', [SystemController::class, 'auditLogs'])->middleware('permission:system.audit.view');
    });
});

// Every other page is the React shell; SpaGuard enforces login/permissions on the server first.
Route::get('/{any?}', SpaController::class)
    ->where('any', '^(?!api(/|$)|up$).*')
    ->middleware('spa');
