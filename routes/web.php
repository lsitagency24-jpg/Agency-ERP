<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\BusinessTypeController;
use App\Http\Controllers\Api\V1\CompanyController;
use App\Http\Controllers\Api\V1\CompanySettingsController;
use App\Http\Controllers\Api\V1\ModuleController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\MeController;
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

        // Companies. Every handler re-checks the exact company; route middleware is only the first gate.
        Route::middleware('permission:organization.company.view')->group(function () {
            Route::get('/companies', [CompanyController::class, 'index']);
            Route::get('/companies/{company}', [CompanyController::class, 'show']);
            Route::get('/companies/{company}/logo', [CompanyController::class, 'logo']);
        });
        Route::middleware('permission:organization.company.create')->post('/companies', [CompanyController::class, 'store']);
        Route::middleware('permission:organization.company.update')->group(function () {
            Route::patch('/companies/{company}', [CompanyController::class, 'update']);
            Route::post('/companies/{company}/logo', [CompanyController::class, 'uploadLogo']);
            Route::delete('/companies/{company}/logo', [CompanyController::class, 'removeLogo']);
        });
        Route::middleware('permission:organization.company.archive')->group(function () {
            Route::post('/companies/{company}/activate', [CompanyController::class, 'activate']);
            Route::post('/companies/{company}/deactivate', [CompanyController::class, 'deactivate']);
            Route::post('/companies/{company}/archive', [CompanyController::class, 'archive']);
            Route::post('/companies/{company}/restore', [CompanyController::class, 'restore']);
        });
        Route::get('/companies/{company}/activity', [CompanyController::class, 'activity'])->middleware('permission:organization.activity.view');
        Route::get('/companies/{company}/settings', [CompanySettingsController::class, 'show'])->middleware('permission:organization.company_settings.view');
        Route::put('/companies/{company}/settings', [CompanySettingsController::class, 'update'])->middleware('permission:organization.company_settings.manage');
        Route::get('/companies/{company}/modules', [ModuleController::class, 'forCompany'])->middleware('permission:organization.company_module.view');
        Route::middleware('permission:organization.company_module.manage')->group(function () {
            Route::put('/companies/{company}/modules', [ModuleController::class, 'update']);
            Route::post('/companies/{company}/modules/apply-template', [ModuleController::class, 'applyTemplate']);
        });
        Route::get('/modules', [ModuleController::class, 'registry'])->middleware('permission:organization.company_module.view');

        // Branches
        Route::middleware('permission:organization.branch.view')->group(function () {
            Route::get('/branches', [BranchController::class, 'index']);
            Route::get('/branches/{branch}', [BranchController::class, 'show']);
        });
        Route::post('/branches', [BranchController::class, 'store'])->middleware('permission:organization.branch.create');
        Route::patch('/branches/{branch}', [BranchController::class, 'update'])->middleware('permission:organization.branch.update');
        Route::middleware('permission:organization.branch.archive')->group(function () {
            Route::post('/branches/{branch}/activate', [BranchController::class, 'activate']);
            Route::post('/branches/{branch}/deactivate', [BranchController::class, 'deactivate']);
            Route::post('/branches/{branch}/archive', [BranchController::class, 'archive']);
            Route::post('/branches/{branch}/restore', [BranchController::class, 'restore']);
        });

        // Business types (read is also needed by the company form)
        Route::middleware('permission:organization.business_type.view,organization.company.create,organization.company.update')->group(function () {
            Route::get('/business-types', [BusinessTypeController::class, 'index']);
            Route::get('/business-types/{businessType}', [BusinessTypeController::class, 'show']);
        });
        Route::middleware('permission:organization.business_type.manage')->group(function () {
            Route::post('/business-types', [BusinessTypeController::class, 'store']);
            Route::patch('/business-types/{businessType}', [BusinessTypeController::class, 'update']);
            Route::post('/business-types/{businessType}/archive', [BusinessTypeController::class, 'archive']);
            Route::post('/business-types/{businessType}/restore', [BusinessTypeController::class, 'restore']);
        });

        Route::get('/settings', [SystemController::class, 'settings'])->middleware('permission:system.settings.view');
        Route::get('/audit-logs', [SystemController::class, 'auditLogs'])->middleware('permission:system.audit.view');
    });
});

// Every other page is the React shell; SpaGuard enforces login/permissions on the server first.
Route::get('/{any?}', SpaController::class)
    ->where('any', '^(?!api(/|$)|up$).*')
    ->middleware('spa');
