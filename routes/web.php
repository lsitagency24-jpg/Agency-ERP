<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\BusinessTypeController;
use App\Http\Controllers\Api\V1\CompanyController;
use App\Http\Controllers\Api\V1\CompanySettingsController;
use App\Http\Controllers\Api\V1\ModuleController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\ManagerController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\SelfSecurityController;
use App\Http\Controllers\Api\V1\SystemController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\WorkforceController;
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

        // Safe delete (Phase 03.2): refuses with 409 `in_use` when anything references the record.
        Route::delete('/business-types/{businessType}', [BusinessTypeController::class, 'destroy'])->middleware(['permission:organization.business_type.delete', 'throttle:20,1']);
        Route::delete('/companies/{company}', [CompanyController::class, 'destroy'])->middleware(['permission:organization.company.delete', 'throttle:20,1']);
        Route::delete('/branches/{branch}', [BranchController::class, 'destroy'])->middleware(['permission:organization.branch.delete', 'throttle:20,1']);

        Route::get('/settings', [SystemController::class, 'settings'])->middleware('permission:system.settings.view');
        Route::get('/audit-logs', [SystemController::class, 'auditLogs'])->middleware('permission:system.audit.view');

        // ---- Phase 03: people, access, workforce ----------------------------------------------------------------
        Route::get('/me/sessions', [SelfSecurityController::class, 'sessions']);
        Route::post('/me/sessions/revoke-others', [SelfSecurityController::class, 'revokeOthers'])->middleware('throttle:10,1');
        Route::delete('/me/sessions/{ref}', [SelfSecurityController::class, 'revoke'])->middleware('throttle:20,1');
        Route::get('/me/login-history', [SelfSecurityController::class, 'history']);

        Route::middleware('permission:identity.user.view')->group(function () {
            Route::get('/users', [UserController::class, 'index']);
            Route::get('/users/summary', [UserController::class, 'summary']);
            Route::get('/users/{id}', [UserController::class, 'show']);
            Route::get('/users/{id}/overrides', [UserController::class, 'overrides']);
            Route::get('/users/{id}/activity', [UserController::class, 'activity']);
        });
        Route::middleware(['permission:identity.user.create', 'throttle:20,1'])->post('/users', [UserController::class, 'store']);
        Route::middleware(['permission:identity.user.update', 'throttle:60,1'])->patch('/users/{id}', [UserController::class, 'update']);
        Route::middleware(['permission:identity.user.status', 'throttle:30,1'])->post('/users/{id}/{action}', [UserController::class, 'status'])->whereIn('action', ['suspend', 'activate', 'archive', 'restore']);
        Route::middleware(['permission:identity.user.delete', 'throttle:20,1'])->delete('/users/{id}', [UserController::class, 'destroy']);
        Route::middleware(['permission:identity.user.password_reset', 'throttle:10,1'])->post('/users/{id}/reset-password', [UserController::class, 'resetPassword']);
        Route::middleware(['permission:identity.assignment.manage', 'throttle:30,1'])->group(function () {
            Route::post('/users/{id}/roles', [UserController::class, 'grantRole']);
            Route::delete('/users/{id}/roles/{assignment}', [UserController::class, 'revokeRole']);
        });
        Route::middleware(['permission:access.permission.manage', 'throttle:30,1'])->group(function () {
            Route::put('/users/{id}/overrides', [UserController::class, 'setOverride']);
            Route::delete('/users/{id}/overrides/{override}', [UserController::class, 'removeOverride']);
        });
        Route::middleware('permission:identity.session.view')->group(function () {
            Route::get('/users/{id}/login-history', [UserController::class, 'loginHistory']);
            Route::get('/users/{id}/sessions', [UserController::class, 'sessionsFor']);
        });
        Route::middleware(['permission:identity.session.revoke', 'throttle:30,1'])->group(function () {
            Route::delete('/users/{id}/sessions', [UserController::class, 'revokeAllSessions']);
            Route::delete('/users/{id}/sessions/{ref}', [UserController::class, 'revokeSession']);
        });

        Route::middleware('permission:workforce.manager.view')->group(function () {
            Route::get('/managers', [ManagerController::class, 'index']);
            Route::get('/managers/{id}', [ManagerController::class, 'show']);
        });
        Route::put('/managers/{id}/expense-limit', [ManagerController::class, 'setLimit'])->middleware(['permission:workforce.manager.manage', 'throttle:20,1']);

        Route::middleware('permission:workforce.employee.view')->group(function () {
            Route::get('/employees', [WorkforceController::class, 'employeesIndex']);
            Route::get('/employees/{id}', [WorkforceController::class, 'employeesShow']);
        });
        Route::middleware('permission:workforce.employee.view,identity.user.create,workforce.employee.manage')->group(function () {
            Route::get('/departments', [WorkforceController::class, 'departmentsIndex']);
            Route::get('/designations', [WorkforceController::class, 'designationsIndex']);
        });
        Route::middleware(['permission:workforce.employee.manage', 'throttle:60,1'])->group(function () {
            Route::post('/employees', [WorkforceController::class, 'employeesStore']);
            Route::patch('/employees/{id}', [WorkforceController::class, 'employeesUpdate']);
            Route::post('/employees/{id}/status', [WorkforceController::class, 'employeesStatus']);
        });
        Route::post('/employees/{id}/compensation', [WorkforceController::class, 'compensationStore'])->middleware(['permission:workforce.compensation.manage', 'throttle:30,1']);
        Route::middleware(['permission:workforce.department.manage', 'throttle:60,1'])->group(function () {
            Route::post('/departments', [WorkforceController::class, 'departmentsStore']);
            Route::patch('/departments/{id}', [WorkforceController::class, 'departmentsUpdate']);
            Route::post('/departments/{id}/archive', [WorkforceController::class, 'departmentsArchive']);
            Route::post('/departments/{id}/restore', [WorkforceController::class, 'departmentsRestore']);
            Route::delete('/departments/{id}', [WorkforceController::class, 'departmentsDestroy'])->middleware(['permission:workforce.lookup.delete', 'throttle:20,1']);
        });
        Route::middleware(['permission:workforce.designation.manage', 'throttle:60,1'])->group(function () {
            Route::post('/designations', [WorkforceController::class, 'designationsStore']);
            Route::patch('/designations/{id}', [WorkforceController::class, 'designationsUpdate']);
            Route::post('/designations/{id}/archive', [WorkforceController::class, 'designationsArchive']);
            Route::post('/designations/{id}/restore', [WorkforceController::class, 'designationsRestore']);
            Route::delete('/designations/{id}', [WorkforceController::class, 'designationsDestroy'])->middleware(['permission:workforce.lookup.delete', 'throttle:20,1']);
        });

        Route::middleware('permission:access.role.view,identity.user.create,identity.assignment.manage')->group(function () {
            Route::get('/roles', [RoleController::class, 'index']);
            Route::get('/roles/{id}', [RoleController::class, 'show']);
            Route::get('/permissions', [RoleController::class, 'permissions']);
        });
        Route::middleware(['permission:access.role.manage', 'throttle:30,1'])->group(function () {
            Route::post('/roles', [RoleController::class, 'store']);
            Route::patch('/roles/{id}', [RoleController::class, 'update']);
            Route::post('/roles/{id}/duplicate', [RoleController::class, 'duplicate']);
            Route::post('/roles/{id}/archive', [RoleController::class, 'archive']);
            Route::post('/roles/{id}/restore', [RoleController::class, 'restore']);
        });
    });
});

// Every other page is the React shell; SpaGuard enforces login/permissions on the server first.
Route::get('/{any?}', SpaController::class)
    ->where('any', '^(?!api(/|$)|up$).*')
    ->middleware('spa');
