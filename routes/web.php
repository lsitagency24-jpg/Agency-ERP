<?php

use App\Http\Controllers\Api\V1\Accounting;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\BusinessTypeController;
use App\Http\Controllers\Api\V1\CeoOverviewController;
use App\Http\Controllers\Api\V1\MonthlyReportController;
use App\Http\Controllers\Api\V1\OfficeController;
use App\Http\Controllers\Api\V1\StaffController;
use App\Http\Controllers\Api\V1\BillingController;
use App\Http\Controllers\Api\V1\CampaignController;
use App\Http\Controllers\Api\V1\CrmController;
use App\Http\Controllers\Api\V1\CrmInsightsController;
use App\Http\Controllers\Api\V1\EducationController;
use App\Http\Controllers\Api\V1\StudentController;
use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\CertificateController;
use App\Http\Controllers\Api\V1\ExamController;
use App\Http\Controllers\Api\V1\FinanceController;
use App\Http\Controllers\Api\V1\SimpleAccountsController;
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
    // Public and cheap: lets an open page notice that a newer build was deployed.
    Route::get('/build', fn () => response()->json(['build' => \App\Support\BuildId::get()]));
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);

    Route::middleware('auth.api')->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/change-password', [AuthController::class, 'changePassword']);

        Route::get('/me', [MeController::class, 'show']);
        Route::put('/me/preferences', [MeController::class, 'updatePreferences']);
        Route::post('/me/context', [MeController::class, 'setContext']);

        // CEO / Super Admin business overview (read-only aggregation of authorised data).
        Route::prefix('ceo/overview')->middleware('permission:dashboard.ceo.view,dashboard.admin.view')->group(function () {
            Route::get('/', [CeoOverviewController::class, 'show'])->middleware('throttle:60,1');
            Route::get('/filters', [CeoOverviewController::class, 'filters']);
            Route::get('/preferences', [CeoOverviewController::class, 'preferences']);
            Route::put('/preferences', [CeoOverviewController::class, 'savePreferences'])->middleware('throttle:30,1');
            Route::delete('/preferences', [CeoOverviewController::class, 'resetPreferences'])->middleware('throttle:30,1');
        });
        // LSIT-010H-01 CEO monthly report center and template builder. Each route re-checks the ceo.monthly_report.* permission in the service.
        Route::prefix('ceo')->group(function () {
            $v = 'permission:ceo.monthly_report.view';
            Route::get('/monthly-reports/overview', [MonthlyReportController::class, 'ceoOverview'])->middleware($v);
            Route::get('/monthly-reports/notifications', [MonthlyReportController::class, 'notifications'])->middleware($v);
            Route::post('/monthly-reports/notifications/read', [MonthlyReportController::class, 'notificationsRead'])->middleware($v);
            Route::get('/monthly-reports', [MonthlyReportController::class, 'ceoIndex'])->middleware($v);
            Route::get('/monthly-reports/{id}', [MonthlyReportController::class, 'ceoShow'])->middleware($v);
            Route::get('/monthly-reports/{id}/pdf', [MonthlyReportController::class, 'ceoDocument'])->middleware([$v, 'throttle:30,1']);
            Route::get('/monthly-reports/{id}/print', [MonthlyReportController::class, 'ceoDocument'])->middleware([$v, 'throttle:30,1']);
            Route::post('/monthly-reports/{id}/review', [MonthlyReportController::class, 'review'])->middleware([$v, 'throttle:30,1']);
            Route::post('/monthly-reports/{id}/revise', [MonthlyReportController::class, 'revise'])->middleware(['permission:ceo.monthly_report.revise', 'throttle:30,1']);
            Route::post('/monthly-reports/{id}/approve', [MonthlyReportController::class, 'approve'])->middleware(['permission:ceo.monthly_report.approve', 'throttle:30,1']);
            Route::post('/monthly-reports/{id}/comment', [MonthlyReportController::class, 'comment'])->middleware(['permission:ceo.monthly_report.revise', 'throttle:30,1']);
            Route::post('/monthly-reports/{id}/archive', [MonthlyReportController::class, 'archive'])->middleware(['permission:ceo.monthly_report.revise', 'throttle:30,1']);
            Route::get('/report-templates', [MonthlyReportController::class, 'templates'])->middleware('permission:ceo.monthly_report.template');
            Route::get('/report-templates/default', [MonthlyReportController::class, 'templateDefault'])->middleware('permission:ceo.monthly_report.template');
            Route::post('/report-templates/preview', [MonthlyReportController::class, 'templatePreview'])->middleware(['permission:ceo.monthly_report.template', 'throttle:30,1']);
            Route::post('/report-templates', [MonthlyReportController::class, 'templatePublish'])->middleware(['permission:ceo.monthly_report.template', 'throttle:20,1']);
            Route::put('/report-templates/deadline', [MonthlyReportController::class, 'deadline'])->middleware(['permission:ceo.monthly_report.template', 'throttle:20,1']);
        });
        // Simple income / expense accounts (company-scoped by the models; writes re-check the exact company).
        Route::prefix('simple-accounts')->middleware('permission:simple.entry.view')->group(function () {
            Route::get('/summary', [SimpleAccountsController::class, 'summary'])->middleware('throttle:60,1');
            Route::get('/options', [SimpleAccountsController::class, 'options']);
            Route::get('/entries', [SimpleAccountsController::class, 'entries'])->middleware('throttle:60,1');
            Route::post('/entries', [SimpleAccountsController::class, 'store'])->middleware('throttle:60,1');
            Route::post('/entries/{uuid}/payments', [SimpleAccountsController::class, 'pay'])->middleware('throttle:60,1');
            Route::post('/entries/{uuid}/void', [SimpleAccountsController::class, 'void'])->middleware('throttle:30,1');
        });
        // Phase 10B CRM (company module `education_crm` must be on; CrmService re-checks company, branch and own-record scope).
        Route::prefix('crm')->middleware('permission:crm.lead.view_assigned')->group(function () {
            Route::get('/options', [CrmController::class, 'options']);
            // Step 4: reports and CSV, notifications, manager review
            Route::get('/reports', [CrmInsightsController::class, 'reportIndex'])->middleware('permission:crm.report.view');
            Route::get('/reports/{key}', [CrmInsightsController::class, 'report'])->middleware(['permission:crm.report.view', 'throttle:30,1']);
            Route::get('/notifications', [CrmInsightsController::class, 'notifications'])->middleware('throttle:60,1');
            Route::post('/notifications/read', [CrmInsightsController::class, 'notificationsRead'])->middleware('throttle:60,1');
            Route::post('/leads/{uuid}/review', [CrmInsightsController::class, 'leadReview'])->middleware('throttle:60,1');
            // Marketing campaigns (step 3)
            Route::prefix('campaigns')->middleware('permission:crm.campaign.view')->group(function () {
                Route::get('/', [CampaignController::class, 'index']);
                Route::get('/analytics', [CampaignController::class, 'analytics']);
                Route::get('/options', [CampaignController::class, 'options']);
                Route::get('/marketing', [CampaignController::class, 'marketing']);
                Route::get('/messages', [CampaignController::class, 'messages']);
                Route::post('/messages', [CampaignController::class, 'messageStore'])->middleware(['permission:crm.campaign.manage', 'throttle:30,1']);
                Route::delete('/messages/{uuid}', [CampaignController::class, 'messageDelete'])->middleware(['permission:crm.campaign.manage', 'throttle:30,1']);
                Route::post('/', [CampaignController::class, 'store'])->middleware(['permission:crm.campaign.manage', 'throttle:30,1']);
                Route::get('/{uuid}', [CampaignController::class, 'show']);
                Route::match(['put', 'patch'], '/{uuid}', [CampaignController::class, 'update'])->middleware(['permission:crm.campaign.manage', 'throttle:30,1']);
                Route::post('/{uuid}/status', [CampaignController::class, 'status'])->middleware(['permission:crm.campaign.manage', 'throttle:30,1']);
                Route::post('/{uuid}/expenses', [CampaignController::class, 'expenseStore'])->middleware(['permission:crm.campaign.manage', 'throttle:30,1']);
                Route::post('/{uuid}/expenses/link', [CampaignController::class, 'expenseLink'])->middleware(['permission:crm.campaign.manage', 'throttle:30,1']);
                Route::delete('/{uuid}/expenses/{entry}', [CampaignController::class, 'expenseUnlink'])->middleware(['permission:crm.campaign.manage', 'throttle:30,1']);
            });
            Route::get('/overview', [CrmController::class, 'overview'])->middleware('permission:crm.dashboard.view');
            Route::get('/leads', [CrmController::class, 'leads']);
            Route::post('/leads', [CrmController::class, 'leadStore'])->middleware(['permission:crm.lead.create', 'throttle:60,1']);
            Route::post('/leads/bulk-assign', [CrmController::class, 'leadBulkAssign'])->middleware(['permission:crm.lead.assign', 'throttle:20,1']);
            Route::get('/leads/{uuid}', [CrmController::class, 'leadShow']);
            Route::match(['put', 'patch'], '/leads/{uuid}', [CrmController::class, 'leadUpdate'])->middleware(['permission:crm.lead.edit', 'throttle:60,1']);
            Route::post('/leads/{uuid}/assign', [CrmController::class, 'leadAssign'])->middleware(['permission:crm.lead.assign', 'throttle:60,1']);
            Route::post('/leads/{uuid}/status', [CrmController::class, 'leadStatus'])->middleware(['permission:crm.lead.edit', 'throttle:60,1']);
            Route::post('/leads/{uuid}/activities', [CrmController::class, 'activityStore'])->middleware(['permission:crm.lead.edit', 'throttle:60,1']);
            // One route (a second route on the same URI would replace it); the service checks edit or archive rights per action.
            Route::post('/leads/{uuid}/{to}', [CrmController::class, 'leadAction'])->where('to', 'reopen|lost|ready|archive|restore')->middleware('throttle:60,1');
            Route::get('/visitors', [CrmController::class, 'visitors']);
            Route::post('/visitors', [CrmController::class, 'visitorStore'])->middleware(['permission:crm.lead.create', 'throttle:60,1']);
            Route::get('/sources', [CrmController::class, 'sources']);
            Route::post('/sources', [CrmController::class, 'sourceStore'])->middleware(['permission:crm.source.manage', 'throttle:30,1']);
            Route::put('/sources/{uuid}', [CrmController::class, 'sourceUpdate'])->middleware(['permission:crm.source.manage', 'throttle:30,1']);
            Route::post('/sources/{uuid}/{to}', [CrmController::class, 'sourceStatus'])->where('to', 'archive|restore')->middleware(['permission:crm.source.manage', 'throttle:30,1']);
            Route::get('/followups', [CrmController::class, 'followups']);
            Route::post('/followups', [CrmController::class, 'followupStore'])->middleware(['permission:crm.followup.manage', 'throttle:60,1']);
            Route::post('/followups/{uuid}/{to}', [CrmController::class, 'followupAction'])->where('to', 'complete|reschedule|cancel')->middleware(['permission:crm.followup.manage', 'throttle:60,1']);
        });

        // Phase 10A education workspace (company module `education` must be on; services re-check per company/branch).
        Route::prefix('education')->middleware('permission:education.dashboard.view')->group(function () {
            Route::get('/options', [EducationController::class, 'options']);
            Route::get('/dashboard', [EducationController::class, 'dashboard'])->middleware('throttle:60,1');
            Route::get('/categories', [EducationController::class, 'categories'])->middleware('permission:education.category.view');
            Route::post('/categories', [EducationController::class, 'categoryStore'])->middleware(['permission:education.category.manage', 'throttle:30,1']);
            Route::put('/categories/{uuid}', [EducationController::class, 'categoryUpdate'])->middleware(['permission:education.category.manage', 'throttle:30,1']);
            Route::post('/categories/{uuid}/{to}', [EducationController::class, 'categoryStatus'])->where('to', 'archive|restore')->middleware(['permission:education.category.manage', 'throttle:30,1']);
            Route::get('/courses', [EducationController::class, 'courses'])->middleware('permission:education.course.view');
            Route::get('/courses/{uuid}', [EducationController::class, 'courseShow'])->middleware('permission:education.course.view');
            Route::post('/courses', [EducationController::class, 'courseStore'])->middleware(['permission:education.course.manage', 'throttle:30,1']);
            Route::put('/courses/{uuid}', [EducationController::class, 'courseUpdate'])->middleware(['permission:education.course.manage', 'throttle:30,1']);
            Route::post('/courses/{uuid}/{to}', [EducationController::class, 'courseStatus'])->where('to', 'archive|restore')->middleware(['permission:education.course.manage', 'throttle:30,1']);
            // LSIT-010I centre staff, staff attendance, salary and daily cash (services re-check company and branch scope)
            Route::get('/staff', [StaffController::class, 'index'])->middleware('permission:education.staff.manage');
            Route::post('/staff', [StaffController::class, 'hire'])->middleware(['permission:education.staff.manage', 'throttle:20,1']);
            Route::put('/staff/{id}', [StaffController::class, 'update'])->middleware(['permission:education.staff.manage', 'throttle:30,1']);
            Route::post('/staff/{id}/reset-password', [StaffController::class, 'resetPassword'])->middleware(['permission:education.staff.manage', 'throttle:10,1']);
            Route::post('/staff/{id}/{to}', [StaffController::class, 'status'])->where('to', 'stop|restart')->middleware(['permission:education.staff.manage', 'throttle:20,1']);
            Route::get('/my-attendance', [StaffController::class, 'mine'])->middleware('permission:education.staff_attendance.self');
            Route::post('/my-attendance/check-in', [StaffController::class, 'checkIn'])->middleware(['permission:education.staff_attendance.self', 'throttle:20,1']);
            Route::post('/my-attendance/check-out', [StaffController::class, 'checkOut'])->middleware(['permission:education.staff_attendance.self', 'throttle:20,1']);
            Route::get('/staff-attendance/day', [StaffController::class, 'day'])->middleware('permission:education.staff_attendance.manage');
            Route::get('/staff-attendance/month', [StaffController::class, 'month'])->middleware('permission:education.staff_attendance.manage');
            Route::post('/staff-attendance/mark', [StaffController::class, 'mark'])->middleware(['permission:education.staff_attendance.manage', 'throttle:60,1']);
            Route::get('/salary', [StaffController::class, 'salarySheet'])->middleware('permission:education.salary.manage');
            Route::post('/salary/pay', [StaffController::class, 'salaryPay'])->middleware(['permission:education.salary.manage', 'throttle:20,1']);
            Route::get('/cash', [StaffController::class, 'cashDay'])->middleware('permission:education.cash.manage');
            Route::post('/cash/close', [StaffController::class, 'cashClose'])->middleware(['permission:education.cash.manage', 'throttle:20,1']);
            Route::post('/cash/handouts', [StaffController::class, 'handoutGive'])->middleware(['permission:education.cash.manage', 'throttle:30,1']);
            Route::post('/cash/handouts/{id}/settle', [StaffController::class, 'handoutSettle'])->middleware(['permission:education.cash.manage', 'throttle:30,1']);
            // LSIT-010I-2 office desk: assignments, complaints, assets, budget plan (managers) + my work and daily report (staff)
            Route::get('/tracking', [OfficeController::class, 'tracking'])->middleware('permission:education.tracking.view');
            Route::get('/office-reports', [OfficeController::class, 'reports'])->middleware('permission:education.office.manage');
            Route::get('/my-work', [OfficeController::class, 'myWork'])->middleware('permission:education.office.self');
            Route::post('/my-work/report', [OfficeController::class, 'writeReport'])->middleware(['permission:education.office.self', 'throttle:30,1']);
            Route::post('/my-work/assignments/{id}/done', [OfficeController::class, 'markMine'])->middleware(['permission:education.office.self', 'throttle:30,1']);
            Route::get('/office/{kind}', [OfficeController::class, 'index'])->where('kind', 'assignment|complaint|asset|budget')->middleware('permission:education.office.manage');
            Route::post('/office/{kind}', [OfficeController::class, 'store'])->where('kind', 'assignment|complaint|asset|budget')->middleware(['permission:education.office.manage', 'throttle:60,1']);
            Route::put('/office/{kind}/{id}', [OfficeController::class, 'update'])->where('kind', 'assignment|complaint|asset|budget')->middleware(['permission:education.office.manage', 'throttle:60,1']);
            Route::delete('/office/{kind}/{id}', [OfficeController::class, 'destroy'])->where('kind', 'assignment|complaint|asset|budget')->middleware(['permission:education.office.manage', 'throttle:30,1']);
            // LSIT-010H-01 monthly management report (managers and assigned staff)
            Route::prefix('monthly-reports')->group(function () {
                $v = 'permission:education.monthly_report.view';
                Route::get('/options', [MonthlyReportController::class, 'options'])->middleware($v);
                Route::get('/', [MonthlyReportController::class, 'index'])->middleware($v);
                Route::post('/', [MonthlyReportController::class, 'store'])->middleware(['permission:education.monthly_report.create', 'throttle:20,1']);
                Route::get('/{id}', [MonthlyReportController::class, 'show'])->middleware($v);
                Route::patch('/{id}/draft', [MonthlyReportController::class, 'saveDraft'])->middleware(['permission:education.monthly_report.edit', 'throttle:120,1']);
                Route::post('/{id}/refresh', [MonthlyReportController::class, 'refresh'])->middleware(['permission:education.monthly_report.refresh', 'throttle:20,1']);
                Route::post('/{id}/assign', [MonthlyReportController::class, 'assign'])->middleware(['permission:education.monthly_report.assign', 'throttle:20,1']);
                Route::post('/{id}/submit', [MonthlyReportController::class, 'submit'])->middleware(['permission:education.monthly_report.submit', 'throttle:10,1']);
                Route::get('/{id}/pdf', [MonthlyReportController::class, 'document'])->middleware(['permission:education.monthly_report.download', 'throttle:30,1']);
                Route::get('/{id}/print', [MonthlyReportController::class, 'document'])->middleware(['permission:education.monthly_report.download', 'throttle:30,1']);
            });
            // LSIT-010F-02 certificates
            Route::prefix('certificates')->group(function () {
                $v = 'permission:education.certificate.view';
                Route::get('/options', [CertificateController::class, 'options'])->middleware($v);
                Route::get('/overview', [CertificateController::class, 'overview'])->middleware($v);
                Route::get('/students', [CertificateController::class, 'students'])->middleware('permission:education.certificate.draft');
                Route::get('/verify', [CertificateController::class, 'verify'])->middleware([$v, 'throttle:60,1']);
                Route::get('/report/{type}', [CertificateController::class, 'report'])->middleware(['permission:education.certificate.reports', 'throttle:60,1']);
                Route::get('/settings', [CertificateController::class, 'settings'])->middleware('permission:education.certificate.template');
                Route::put('/settings', [CertificateController::class, 'settingsSave'])->middleware(['permission:education.certificate.numbering', 'throttle:20,1']);
                Route::get('/student/{id}', [CertificateController::class, 'forStudent'])->middleware($v);
                Route::post('/bulk', [CertificateController::class, 'bulk'])->middleware(['permission:education.certificate.bulk', 'throttle:6,1']);
                Route::post('/bulk/download', [CertificateController::class, 'bulkDownload'])->middleware(['permission:education.certificate.bulk', 'throttle:12,1']);
                Route::post('/corrections/{id}/decide', [CertificateController::class, 'correctionDecide'])->middleware(['permission:education.certificate.correct_approve', 'throttle:30,1']);
                Route::get('/', [CertificateController::class, 'index'])->middleware($v);
                Route::post('/', [CertificateController::class, 'draft'])->middleware(['permission:education.certificate.draft', 'throttle:30,1']);
                Route::get('/{id}', [CertificateController::class, 'show'])->middleware($v);
                Route::get('/{id}/preview', [CertificateController::class, 'preview'])->middleware(['permission:education.certificate.draft', 'throttle:30,1']);
                Route::get('/{id}/download', [CertificateController::class, 'download'])->middleware(['permission:education.certificate.download', 'throttle:60,1']);
                Route::post('/{id}/submit', [CertificateController::class, 'submit'])->middleware(['permission:education.certificate.draft', 'throttle:30,1']);
                Route::post('/{id}/approve', [CertificateController::class, 'approve'])->middleware(['permission:education.certificate.approve', 'throttle:30,1']);
                Route::post('/{id}/issue', [CertificateController::class, 'issue'])->middleware(['permission:education.certificate.issue', 'throttle:20,1']);
                Route::post('/{id}/discard', [CertificateController::class, 'discard'])->middleware(['permission:education.certificate.draft', 'throttle:30,1']);
                Route::post('/{id}/revoke', [CertificateController::class, 'revoke'])->middleware(['permission:education.certificate.revoke', 'throttle:20,1']);
                Route::post('/{id}/corrections', [CertificateController::class, 'correctionStore'])->middleware(['permission:education.certificate.correct', 'throttle:20,1']);
            });
            // LSIT-010F-01 exams and results
            Route::prefix('exams')->group(function () {
                $v = 'permission:education.exam.view';
                Route::get('/options', [ExamController::class, 'options'])->middleware($v);
                Route::get('/overview', [ExamController::class, 'overview'])->middleware($v);
                Route::get('/notifications', [ExamController::class, 'notifications'])->middleware($v);
                Route::post('/notifications/read', [ExamController::class, 'notificationsRead'])->middleware($v);
                Route::get('/report/{type}', [ExamController::class, 'report'])->middleware([$v, 'throttle:60,1']);
                Route::get('/categories', [ExamController::class, 'categories'])->middleware($v);
                Route::post('/categories', [ExamController::class, 'categorySave'])->middleware(['permission:education.exam.settings', 'throttle:30,1']);
                Route::put('/categories/{id}', [ExamController::class, 'categorySave'])->middleware(['permission:education.exam.settings', 'throttle:30,1']);
                Route::post('/categories/{id}/{mode}', [ExamController::class, 'categoryArchive'])->where('mode', 'archive|restore')->middleware(['permission:education.exam.settings', 'throttle:30,1']);
                Route::get('/grading-policies', [ExamController::class, 'policies'])->middleware($v);
                Route::post('/grading-policies', [ExamController::class, 'policySave'])->middleware(['permission:education.exam.settings', 'throttle:30,1']);
                Route::put('/grading-policies/{id}', [ExamController::class, 'policySave'])->middleware(['permission:education.exam.settings', 'throttle:30,1']);
                Route::post('/grading-policies/{id}/{mode}', [ExamController::class, 'policyArchive'])->where('mode', 'archive|restore')->middleware(['permission:education.exam.settings', 'throttle:30,1']);
                Route::get('/corrections', [ExamController::class, 'correctionList'])->middleware($v);
                Route::post('/corrections/{id}/decide', [ExamController::class, 'correctionDecide'])->middleware(['permission:education.exam.correct_approve', 'throttle:30,1']);
                Route::get('/', [ExamController::class, 'index'])->middleware($v);
                Route::post('/', [ExamController::class, 'store'])->middleware(['permission:education.exam.manage', 'throttle:30,1']);
                Route::get('/{id}', [ExamController::class, 'show'])->middleware($v);
                Route::patch('/{id}', [ExamController::class, 'update'])->middleware(['permission:education.exam.manage', 'throttle:30,1']);
                Route::get('/{id}/roster', [ExamController::class, 'roster'])->middleware($v);
                Route::post('/{id}/roster', [ExamController::class, 'rosterChange'])->middleware(['permission:education.exam.manage', 'throttle:30,1']);
                Route::post('/{id}/schedule', [ExamController::class, 'schedule'])->middleware(['permission:education.exam.manage', 'throttle:30,1']);
                Route::post('/{id}/reschedule', [ExamController::class, 'reschedule'])->middleware(['permission:education.exam.manage', 'throttle:30,1']);
                Route::post('/{id}/cancel', [ExamController::class, 'cancel'])->middleware(['permission:education.exam.manage', 'throttle:30,1']);
                Route::post('/{id}/start', [ExamController::class, 'start'])->middleware(['permission:education.exam.manage', 'throttle:30,1']);
                Route::get('/{id}/marks', [ExamController::class, 'sheet'])->middleware($v);
                Route::patch('/{id}/marks', [ExamController::class, 'saveMarks'])->middleware(['permission:education.exam.marks', 'throttle:120,1']);
                Route::post('/{id}/submit', [ExamController::class, 'submit'])->middleware(['permission:education.exam.marks', 'throttle:30,1']);
                Route::post('/{id}/{action}', [ExamController::class, 'workflow'])->where('action', 'review|return|approve|publish')->middleware([$v, 'throttle:30,1']);
                Route::get('/{id}/results', [ExamController::class, 'results'])->middleware($v);
                Route::get('/{id}/merit', [ExamController::class, 'merit'])->middleware($v);
                Route::get('/{id}/marksheet/{student}', [ExamController::class, 'marksheet'])->middleware($v);
                Route::post('/{id}/retake', [ExamController::class, 'retake'])->middleware(['permission:education.exam.manage', 'throttle:30,1']);
                Route::post('/{id}/corrections', [ExamController::class, 'correctionStore'])->middleware(['permission:education.exam.correct', 'throttle:30,1']);
            });
            Route::get('/students/{uuid}/results', [ExamController::class, 'studentResults'])->middleware('permission:education.exam.view');
            Route::get('/students/{uuid}/certificate-data', [ExamController::class, 'certificateContract'])->middleware('permission:education.exam.view');
            // LSIT-010E student attendance
            Route::prefix('attendance')->group(function () {
                Route::get('/options', [AttendanceController::class, 'options'])->middleware('permission:education.attendance.view');
                Route::get('/routine', [AttendanceController::class, 'routine'])->middleware('permission:education.attendance.view');
                Route::get('/dashboard', [AttendanceController::class, 'dashboard'])->middleware('permission:education.attendance.view');
                Route::get('/roster', [AttendanceController::class, 'roster'])->middleware('permission:education.attendance.view');
                Route::get('/sessions', [AttendanceController::class, 'history'])->middleware('permission:education.attendance.view');
                Route::get('/sessions/{uuid}', [AttendanceController::class, 'show'])->middleware('permission:education.attendance.view');
                Route::post('/sessions', [AttendanceController::class, 'save'])->middleware(['permission:education.attendance.take', 'throttle:120,1']);
                Route::post('/sessions/{uuid}/submit', [AttendanceController::class, 'submit'])->middleware(['permission:education.attendance.take', 'throttle:60,1']);
                Route::post('/sessions/{uuid}/review', [AttendanceController::class, 'review'])->middleware(['permission:education.attendance.manage', 'throttle:60,1']);
                Route::post('/sessions/{uuid}/corrections', [AttendanceController::class, 'correctionStore'])->middleware(['permission:education.attendance.take', 'throttle:30,1']);
                Route::get('/corrections', [AttendanceController::class, 'corrections'])->middleware('permission:education.attendance.view');
                Route::post('/corrections/{uuid}/decide', [AttendanceController::class, 'correctionDecide'])->middleware(['permission:education.attendance.manage', 'throttle:60,1']);
                Route::get('/report/{type}', [AttendanceController::class, 'report'])->where('type', 'daily|monthly|students|batches|courses|instructors')->middleware(['permission:education.attendance.view', 'throttle:60,1']);
            });
            Route::get('/students/options', [StudentController::class, 'options'])->middleware('permission:education.student.view');
            Route::get('/students', [StudentController::class, 'index'])->middleware('permission:education.student.view');
            Route::post('/students', [StudentController::class, 'store'])->middleware(['permission:education.student.manage', 'throttle:30,1']);
            Route::get('/students/{uuid}', [StudentController::class, 'show'])->middleware('permission:education.student.view');
            Route::get('/students/{uuid}/photo', [StudentController::class, 'photo'])->middleware('permission:education.student.view');
            Route::post('/students/{uuid}', [StudentController::class, 'update'])->middleware(['permission:education.student.manage', 'throttle:30,1']);
            Route::post('/students/{uuid}/payments', [StudentController::class, 'pay'])->middleware(['permission:education.student.manage', 'throttle:30,1']);
            Route::get('/batches', [EducationController::class, 'batches'])->middleware('permission:education.batch.view');
            Route::get('/batches/{uuid}', [EducationController::class, 'batchShow'])->middleware('permission:education.batch.view');
            Route::post('/batches', [EducationController::class, 'batchStore'])->middleware(['permission:education.batch.manage', 'throttle:30,1']);
            Route::put('/batches/{uuid}', [EducationController::class, 'batchUpdate'])->middleware(['permission:education.batch.manage', 'throttle:30,1']);
            Route::post('/batches/{uuid}/{to}', [EducationController::class, 'batchStatus'])->where('to', 'archive|restore')->middleware(['permission:education.batch.manage', 'throttle:30,1']);
        });
        // Phase 05 income / expense management.
        Route::prefix('finance')->middleware('permission:simple.entry.view')->group(function () {
            Route::get('/options', [FinanceController::class, 'options']);
            Route::get('/dashboard', [FinanceController::class, 'dashboard'])->middleware('throttle:60,1');
            Route::get('/reports', [FinanceController::class, 'report'])->middleware('throttle:60,1');
            Route::get('/transactions', [FinanceController::class, 'index'])->middleware('throttle:60,1');
            Route::get('/transactions/{uuid}', [FinanceController::class, 'show']);
            Route::get('/transactions/{uuid}/document', [FinanceController::class, 'document']);
            Route::get('/transactions/{uuid}/attachments/{file}', [FinanceController::class, 'download'])->middleware('throttle:60,1');
            Route::post('/transactions/{uuid}/attachments', [FinanceController::class, 'upload'])->middleware('throttle:30,1');
            Route::delete('/transactions/{uuid}/attachments/{file}', [FinanceController::class, 'removeFile'])->middleware('throttle:30,1');
            Route::put('/transactions/{uuid}', [FinanceController::class, 'update'])->middleware('throttle:60,1');
            Route::post('/transactions/{uuid}/submit', [FinanceController::class, 'submit'])->middleware('throttle:60,1');
            Route::post('/transactions/{uuid}/approve', [FinanceController::class, 'approve'])->middleware('throttle:30,1');
            Route::post('/transactions/{uuid}/reject', [FinanceController::class, 'reject'])->middleware('throttle:30,1');
            Route::post('/transactions/{uuid}/cancel', [FinanceController::class, 'cancel'])->middleware('throttle:30,1');
            Route::post('/transactions/{uuid}/reverse', [FinanceController::class, 'reverse'])->middleware('throttle:30,1');
            Route::post('/transactions/{uuid}/correct', [FinanceController::class, 'correct'])->middleware('throttle:30,1');
            Route::post('/transactions/{uuid}/payments', [FinanceController::class, 'pay'])->middleware('throttle:60,1');
            Route::post('/income', [FinanceController::class, 'store'])->defaults('kind', 'income')->middleware('throttle:60,1');
            Route::post('/expenses', [FinanceController::class, 'store'])->defaults('kind', 'expense')->middleware('throttle:60,1');
            Route::post('/categories', [FinanceController::class, 'categoryStore'])->middleware('throttle:30,1');
            Route::put('/categories/{uuid}', [FinanceController::class, 'categoryUpdate'])->middleware('throttle:30,1');
            Route::post('/accounts', [FinanceController::class, 'accountStore'])->middleware('throttle:30,1');
            Route::put('/accounts/{uuid}', [FinanceController::class, 'accountUpdate'])->middleware('throttle:30,1');
            // Phase 06 step 1: customers, invoices, customer payments, receivables.
            Route::get('/billing/options', [BillingController::class, 'options']);
            Route::get('/parties', [BillingController::class, 'parties'])->middleware('throttle:60,1');
            Route::post('/parties', [BillingController::class, 'partyStore'])->middleware('throttle:30,1');
            Route::get('/parties/{uuid}', [BillingController::class, 'partyShow']);
            Route::put('/parties/{uuid}', [BillingController::class, 'partyUpdate'])->middleware('throttle:30,1');
            Route::post('/parties/{uuid}/{to}', [BillingController::class, 'partyStatus'])->where('to', 'archive|restore')->middleware('throttle:30,1');
            Route::get('/parties/{uuid}/statement', [BillingController::class, 'partyStatement'])->middleware('throttle:60,1');
            Route::get('/invoices', [BillingController::class, 'invoices'])->middleware('throttle:60,1');
            Route::post('/invoices', [BillingController::class, 'invoiceStore'])->middleware('throttle:60,1');
            Route::get('/invoices/{uuid}', [BillingController::class, 'invoiceShow']);
            Route::put('/invoices/{uuid}', [BillingController::class, 'invoiceUpdate'])->middleware('throttle:60,1');
            Route::post('/invoices/{uuid}/issue', [BillingController::class, 'invoiceIssue'])->middleware('throttle:30,1');
            Route::post('/invoices/{uuid}/cancel', [BillingController::class, 'invoiceCancel'])->middleware('throttle:30,1');
            Route::get('/invoices/{uuid}/document', [BillingController::class, 'invoiceDocument']);
            Route::get('/payments', [BillingController::class, 'payments'])->middleware('throttle:60,1');
            Route::post('/payments', [BillingController::class, 'paymentStore'])->middleware('throttle:60,1');
            Route::get('/payments/{uuid}', [BillingController::class, 'paymentShow']);
            Route::post('/payments/{uuid}/apply-advance', [BillingController::class, 'paymentApplyAdvance'])->middleware('throttle:30,1');
            Route::get('/receivables', [BillingController::class, 'receivables'])->middleware('throttle:60,1');
            Route::get('/recurring-expenses', [FinanceController::class, 'recurringIndex']);
            Route::post('/recurring-expenses', [FinanceController::class, 'recurringStore'])->middleware('throttle:30,1');
            Route::post('/recurring-expenses/generate', [FinanceController::class, 'recurringGenerate'])->middleware('throttle:10,1');
            Route::put('/recurring-expenses/{uuid}', [FinanceController::class, 'recurringUpdate'])->middleware('throttle:30,1');
        });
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

        // Accounting (Phase 04). Every handler resolves the accounting book through BookAccess (404 outside scope);
        // route middleware is only the first gate. Posted records have no update/delete route by design.
        Route::prefix('accounting')->group(function () {
            Route::get('/overview', [Accounting\BookController::class, 'overview'])->middleware('permission:accounting.chart.view');
            Route::get('/books', [Accounting\BookController::class, 'index'])->middleware('permission:accounting.chart.view');
            Route::middleware(['permission:accounting.book.manage', 'throttle:20,1'])->group(function () {
                Route::post('/books/initialize', [Accounting\BookController::class, 'initialize']);
                Route::post('/books/initialize-group', [Accounting\BookController::class, 'initializeGroup']);
                Route::patch('/books/{uuid}', [Accounting\BookController::class, 'update']);
            });
            Route::get('/accounts', [Accounting\ChartController::class, 'accounts'])->middleware('permission:accounting.chart.view');
            Route::middleware(['permission:accounting.chart.manage', 'throttle:60,1'])->group(function () {
                Route::post('/accounts', [Accounting\ChartController::class, 'storeAccount']);
                Route::patch('/accounts/{uuid}', [Accounting\ChartController::class, 'updateAccount']);
                Route::post('/accounts/{uuid}/archive', [Accounting\ChartController::class, 'archiveAccount']);
                Route::post('/accounts/{uuid}/restore', [Accounting\ChartController::class, 'restoreAccount']);
            });
            Route::get('/financial-accounts', [Accounting\ChartController::class, 'financialAccounts'])->middleware('permission:accounting.cashbank.view');
            Route::middleware(['permission:accounting.financial_account.manage', 'throttle:30,1'])->group(function () {
                Route::post('/financial-accounts', [Accounting\ChartController::class, 'storeFinancialAccount']);
                Route::patch('/financial-accounts/{uuid}', [Accounting\ChartController::class, 'updateFinancialAccount']);
            });

            Route::get('/journals', [Accounting\JournalController::class, 'index'])->middleware('permission:accounting.journal.view');
            Route::get('/journals/{uuid}', [Accounting\JournalController::class, 'show'])->middleware('permission:accounting.journal.view');
            Route::middleware(['permission:accounting.journal.draft', 'throttle:60,1'])->group(function () {
                Route::post('/journals', [Accounting\JournalController::class, 'store']);
                Route::put('/journals/{uuid}', [Accounting\JournalController::class, 'update']);
                Route::post('/journals/{uuid}/cancel', [Accounting\JournalController::class, 'cancel']);
            });
            Route::post('/journals/{uuid}/post', [Accounting\JournalController::class, 'post'])->middleware(['permission:accounting.journal.post', 'throttle:60,1']);
            Route::post('/journals/{uuid}/reverse', [Accounting\JournalController::class, 'reverse'])->middleware(['permission:accounting.journal.reverse', 'throttle:30,1']);

            Route::get('/financial-periods', [Accounting\PeriodController::class, 'index'])->middleware('permission:accounting.chart.view');
            Route::post('/fiscal-years', [Accounting\PeriodController::class, 'storeFiscalYear'])->middleware(['permission:accounting.period.manage', 'throttle:20,1']);
            Route::middleware(['permission:accounting.period.close', 'throttle:20,1'])->group(function () {
                Route::post('/financial-periods/{uuid}/close', [Accounting\PeriodController::class, 'close']);
                Route::post('/financial-periods/{uuid}/lock', [Accounting\PeriodController::class, 'lock']);
            });
            Route::post('/financial-periods/{uuid}/reopen', [Accounting\PeriodController::class, 'reopen'])->middleware(['permission:accounting.period.reopen', 'throttle:20,1']);

            Route::middleware('permission:accounting.opening.manage')->group(function () {
                Route::get('/opening-balances', [Accounting\OpeningBalanceController::class, 'show']);
                Route::put('/opening-balances', [Accounting\OpeningBalanceController::class, 'save'])->middleware('throttle:30,1');
                Route::post('/opening-balances/{uuid}/submit', [Accounting\OpeningBalanceController::class, 'submit'])->middleware('throttle:20,1');
            });
            Route::post('/opening-balances/{uuid}/post', [Accounting\OpeningBalanceController::class, 'post'])->middleware(['permission:accounting.opening.authorize', 'throttle:10,1']);

            Route::get('/ledger', [Accounting\ReportController::class, 'ledger'])->middleware('permission:accounting.ledger.view');
            Route::get('/trial-balance', [Accounting\ReportController::class, 'trialBalance'])->middleware('permission:accounting.trial_balance.view');
            Route::middleware('permission:accounting.statement.view')->prefix('reports')->group(function () {
                Route::get('/profit-loss', [Accounting\ReportController::class, 'profitLoss']);
                Route::get('/balance-sheet', [Accounting\ReportController::class, 'balanceSheet']);
                Route::get('/account-balances', [Accounting\ReportController::class, 'accountBalances']);
            });
            Route::get('/reports/cash-bank', [Accounting\ReportController::class, 'cashBank'])->middleware('permission:accounting.cashbank.view');
        });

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

// Public certificate verification (no login; throttled; noindex). Must stay above the SPA fallback.
Route::get('/verify/certificate/{token}', [\App\Http\Controllers\CertificateVerifyController::class, 'show'])->where('token', '[A-Za-z0-9_-]{1,80}')->middleware('throttle:30,1');

// Every other page is the React shell; SpaGuard enforces login/permissions on the server first.
Route::get('/{any?}', SpaController::class)
    ->where('any', '^(?!api(/|$)|up$).*')
    ->middleware('spa');
