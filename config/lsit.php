<?php

/*
|--------------------------------------------------------------------------
| LSIT Business OS — platform catalogue
|--------------------------------------------------------------------------
| Single source of truth for the data seeded by `php artisan lsit:setup`.
| Nothing here is a company-specific code path: companies, branches, roles,
| permissions and modules are data, and the setup command is idempotent.
*/

return [
    'business_timezone' => 'Asia/Dhaka',
    'default_currency' => 'BDT',
    'locales' => ['en', 'bn'],
    'themes' => ['light', 'dark'],

    // BDT 3,000 expressed in minor units (paisa). Never a float.
    'expense_default_threshold_minor' => 300000,

    // Password recovery is only offered when a real mail transport is configured.
    'mail_configured' => ! in_array(env('MAIL_MAILER', 'log'), ['log', 'array', 'null'], true),

    'organization' => [
        'name' => 'LSIT Business Group',
        'base_currency' => 'BDT',
        'timezone' => 'Asia/Dhaka',
        'default_locale' => 'en',
    ],

    'business_types' => [
        'education' => ['name' => 'Education and Training', 'name_bn' => 'শিক্ষা ও প্রশিক্ষণ', 'template' => 'education'],
        'agency' => ['name' => 'Digital Agency', 'name_bn' => 'ডিজিটাল এজেন্সি', 'template' => 'agency'],
        'driving' => ['name' => 'Driving Training and License Services', 'name_bn' => 'ড্রাইভিং প্রশিক্ষণ ও লাইসেন্স সেবা', 'template' => 'driving'],
        'land' => ['name' => 'Land Consultancy and Services', 'name_bn' => 'ভূমি পরামর্শ ও সেবা', 'template' => 'land'],
        'other' => ['name' => 'Other Business', 'name_bn' => 'অন্যান্য ব্যবসা', 'template' => 'other'],
    ],

    // Companies and their branches. Companies without a confirmed branch get an
    // editable "primary operating unit" (no address is invented).
    'companies' => [
        [
            'code' => 'LSIT-IT', 'type' => 'education',
            'name' => 'Life Support IT Institute', 'name_bn' => 'লাইফ সাপোর্ট আইটি ইনস্টিটিউট',
            'branches' => [
                ['code' => 'RAMGANJ', 'name' => 'Ramganj IT Center', 'name_bn' => 'রামগঞ্জ আইটি সেন্টার', 'primary' => false],
                ['code' => 'CHATKHIL', 'name' => 'Chatkhil IT Center', 'name_bn' => 'চাটখিল আইটি সেন্টার', 'primary' => false],
            ],
        ],
        ['code' => 'LSIT-AGENCY', 'type' => 'agency', 'name' => 'LSIT Agency', 'name_bn' => 'এলএসআইটি এজেন্সি'],
        ['code' => 'DRIVING', 'type' => 'driving', 'name' => 'Driving Academy', 'name_bn' => 'ড্রাইভিং একাডেমি'],
        ['code' => 'MOBILE-POINT', 'type' => 'education', 'name' => 'Mobile Point', 'name_bn' => 'মোবাইল পয়েন্ট'],
        ['code' => 'LAND', 'type' => 'land', 'name' => 'Ramganj Land Consultancy', 'name_bn' => 'রামগঞ্জ ভূমি কনসালটেন্সি'],
        ['code' => 'WFA', 'type' => 'agency', 'name' => "Women's Fight Agency", 'name_bn' => 'উইমেন্স ফাইট এজেন্সি'],
    ],
    'primary_unit' => ['code' => 'MAIN', 'name' => 'Primary Operating Unit', 'name_bn' => 'প্রধান কার্যক্রম ইউনিট'],

    'modules' => [
        // key => [name, name_bn, core, status, phase, family]. Everything except the five core system
        // modules is "planned": it can be configured per company but is never presented as working.
        'dashboard' => ['Dashboard', 'ড্যাশবোর্ড', true, 'implemented', 1, 'system'],
        'organization' => ['Companies and Branches', 'কোম্পানি ও শাখা', true, 'implemented', 1, 'system'],
        'access' => ['Roles and Permissions', 'ভূমিকা ও অনুমতি', true, 'implemented', 1, 'system'],
        'audit' => ['Audit Logs', 'অডিট লগ', true, 'implemented', 1, 'system'],
        'settings' => ['Settings', 'সেটিংস', true, 'implemented', 1, 'system'],
        // Common
        'accounting' => ['Accounting', 'হিসাবরক্ষণ', false, 'implemented', 4, 'common'],
        'finance' => ['Income and Expenses', 'আয় ও ব্যয়', false, 'planned', 5, 'common'],
        'invoicing' => ['Invoices and Payments', 'ইনভয়েস ও পেমেন্ট', false, 'planned', 6, 'common'],
        'approvals' => ['Approvals and Daily Closing', 'অনুমোদন ও দৈনিক সমাপনী', false, 'planned', 7, 'common'],
        'manager_control' => ['Manager Control Center', 'ম্যানেজার কন্ট্রোল সেন্টার', false, 'planned', 9, 'common'],
        'crm' => ['CRM', 'সিআরএম', false, 'planned', 11, 'common'],
        'customers' => ['Customer Management', 'গ্রাহক ব্যবস্থাপনা', false, 'planned', 11, 'common'],
        'tasks' => ['Tasks, Assets and Inventory', 'কাজ, সম্পদ ও মজুত', false, 'planned', 15, 'common'],
        'hr' => ['HR and Payroll', 'মানবসম্পদ ও বেতন', false, 'planned', 14, 'common'],
        'payroll' => ['Payroll', 'বেতন', false, 'planned', 14, 'common'],
        'reports' => ['Reports', 'রিপোর্ট', false, 'planned', 17, 'common'],
        'manager_tracking' => ['Manager Tracking', 'ম্যানেজার ট্র্যাকিং', false, 'planned', 9, 'common'],
        'daily_closing' => ['Daily Closing', 'দৈনিক সমাপনী', false, 'planned', 7, 'common'],
        'assets' => ['Assets', 'সম্পদ', false, 'planned', 15, 'common'],
        'notifications' => ['Notifications', 'নোটিফিকেশন', false, 'planned', 12, 'common'],
        'migration' => ['Import and Export', 'ইমপোর্ট ও এক্সপোর্ট', false, 'planned', 16, 'common'],
        'devices' => ['Office Devices', 'অফিস ডিভাইস', false, 'planned', 18, 'common'],
        // Education
        'education' => ['Education Management', 'শিক্ষা ব্যবস্থাপনা', false, 'planned', 10, 'education'],
        'students' => ['Students', 'শিক্ষার্থী', false, 'planned', 10, 'education'],
        'courses' => ['Courses', 'কোর্স', false, 'planned', 10, 'education'],
        'batches' => ['Batches', 'ব্যাচ', false, 'planned', 10, 'education'],
        'admissions' => ['Admissions', 'ভর্তি', false, 'planned', 10, 'education'],
        'student_attendance' => ['Student Attendance', 'শিক্ষার্থী উপস্থিতি', false, 'planned', 10, 'education'],
        'course_fees' => ['Course Fees', 'কোর্স ফি', false, 'planned', 10, 'education'],
        'examinations' => ['Examinations', 'পরীক্ষা', false, 'planned', 10, 'education'],
        'certificates' => ['Certificates', 'সনদ', false, 'planned', 10, 'education'],
        // Agency
        'agency' => ['Agency Management', 'এজেন্সি ব্যবস্থাপনা', false, 'planned', 11, 'agency'],
        'leads' => ['Leads', 'লিড', false, 'planned', 11, 'agency'],
        'clients' => ['Clients', 'ক্লায়েন্ট', false, 'planned', 11, 'agency'],
        'agency_services' => ['Services', 'সেবা', false, 'planned', 11, 'agency'],
        'projects' => ['Projects', 'প্রকল্প', false, 'planned', 11, 'agency'],
        'quotations' => ['Quotations', 'কোটেশন', false, 'planned', 11, 'agency'],
        'agency_invoices' => ['Agency Invoices', 'এজেন্সি ইনভয়েস', false, 'planned', 11, 'agency'],
        'recurring_clients' => ['Recurring Clients', 'নিয়মিত ক্লায়েন্ট', false, 'planned', 11, 'agency'],
        'content_production' => ['Content Production', 'কনটেন্ট প্রোডাকশন', false, 'planned', 11, 'agency'],
        // Driving
        'driving' => ['Driving Academy', 'ড্রাইভিং একাডেমি', false, 'planned', 12, 'driving'],
        'driving_students' => ['Driving Students', 'ড্রাইভিং শিক্ষার্থী', false, 'planned', 12, 'driving'],
        'training_packages' => ['Training Packages', 'প্রশিক্ষণ প্যাকেজ', false, 'planned', 12, 'driving'],
        'vehicles' => ['Vehicles', 'যানবাহন', false, 'planned', 12, 'driving'],
        'instructors' => ['Instructors', 'প্রশিক্ষক', false, 'planned', 12, 'driving'],
        'training_schedules' => ['Training Schedules', 'প্রশিক্ষণ সূচি', false, 'planned', 12, 'driving'],
        'license_tracking' => ['License Tracking', 'লাইসেন্স ট্র্যাকিং', false, 'planned', 12, 'driving'],
        // Land consultancy
        'land' => ['Land Consultancy', 'ভূমি কনসালটেন্সি', false, 'planned', 13, 'land'],
        'land_clients' => ['Land Clients', 'ভূমি ক্লায়েন্ট', false, 'planned', 13, 'land'],
        'land_services' => ['Land Services', 'ভূমি সেবা', false, 'planned', 13, 'land'],
        'case_management' => ['Case Management', 'কেস ব্যবস্থাপনা', false, 'planned', 13, 'land'],
        'deed_records' => ['Deed Records', 'দলিল রেকর্ড', false, 'planned', 13, 'land'],
        'land_documents' => ['Documents', 'নথিপত্র', false, 'planned', 13, 'land'],
        'application_tracking' => ['Application Tracking', 'আবেদন ট্র্যাকিং', false, 'planned', 13, 'land'],
        'delivery_tracking' => ['Delivery Tracking', 'ডেলিভারি ট্র্যাকিং', false, 'planned', 13, 'land'],
    ],

    // Default module templates per business type (editable in the app; this only seeds empty templates).
    'module_templates' => [
        'common' => ['accounting', 'crm', 'customers', 'tasks', 'hr', 'payroll', 'reports', 'manager_tracking', 'daily_closing', 'assets', 'notifications'],
        'education' => ['education', 'students', 'courses', 'batches', 'admissions', 'student_attendance', 'course_fees', 'examinations', 'certificates'],
        'agency' => ['agency', 'leads', 'clients', 'agency_services', 'projects', 'quotations', 'agency_invoices', 'recurring_clients', 'content_production'],
        'driving' => ['driving', 'driving_students', 'training_packages', 'vehicles', 'instructors', 'training_schedules', 'license_tracking'],
        'land' => ['land', 'land_clients', 'land_services', 'case_management', 'deed_records', 'land_documents', 'application_tracking', 'delivery_tracking'],
        'other' => [],
    ],

    // Umbrella modules listed on the dashboard as "planned" (the full registry lives on the Modules page).
    'headline_modules' => ['accounting', 'finance', 'invoicing', 'approvals', 'manager_control', 'education', 'agency', 'driving', 'land', 'hr', 'tasks', 'migration', 'reports', 'devices'],

    'branch_types' => ['head_office', 'branch_office', 'training_center', 'operational_unit', 'other'],

    // key => [module, name, sensitive]
    'permissions' => [
        'dashboard.ceo.view' => ['dashboard', 'View CEO dashboard', false],
        'dashboard.admin.view' => ['dashboard', 'View Super Admin dashboard', false],
        'dashboard.manager.view' => ['dashboard', 'View Manager dashboard', false],
        'dashboard.employee.view' => ['dashboard', 'View Employee dashboard', false],
        'organization.company.view' => ['organization', 'View companies', false],
        'organization.company.manage' => ['organization', 'Manage companies', true],
        'organization.branch.view' => ['organization', 'View branches', false],
        'organization.branch.manage' => ['organization', 'Manage branches', true],
        'organization.company.create' => ['organization', 'Create companies', true],
        'organization.company.update' => ['organization', 'Edit companies', true],
        'organization.company.archive' => ['organization', 'Activate, deactivate, archive and restore companies', true],
        'organization.branch.create' => ['organization', 'Create branches', true],
        'organization.branch.update' => ['organization', 'Edit branches', true],
        'organization.branch.archive' => ['organization', 'Activate, deactivate, archive and restore branches', true],
        'organization.business_type.view' => ['organization', 'View business types', false],
        'organization.business_type.manage' => ['organization', 'Manage business types and module templates', true],
        'organization.company_module.view' => ['organization', 'View company modules', false],
        'organization.company_module.manage' => ['organization', 'Manage company modules', true],
        'organization.company_settings.view' => ['organization', 'View company settings', false],
        'organization.company_settings.manage' => ['organization', 'Manage company settings and thresholds', true],
        'organization.activity.view' => ['organization', 'View company and branch activity history', false],
        'identity.user.view' => ['access', 'View users', false],
        'identity.user.manage' => ['access', 'Manage users', true],
        'access.role.view' => ['access', 'View roles and permissions', false],
        'access.role.manage' => ['access', 'Manage roles and permissions', true],
        'system.settings.view' => ['settings', 'View system settings and status', false],
        'system.settings.manage' => ['settings', 'Manage system settings', true],
        'system.modules.view' => ['settings', 'View modules', false],
        'system.modules.manage' => ['settings', 'Manage modules', true],
        'system.audit.view' => ['audit', 'View audit logs', true],
        // Phase 03 — users, assignments, workforce
        'identity.user.create' => ['access', 'Create user accounts', true],
        'identity.user.update' => ['access', 'Edit user accounts', true],
        'identity.user.status' => ['access', 'Suspend, activate, archive and restore accounts', true],
        'identity.user.password_reset' => ['access', 'Reset account passwords', true],
        'identity.assignment.manage' => ['access', 'Manage company, branch and role assignments', true],
        'identity.session.view' => ['access', 'View sessions and login history', true],
        'identity.session.revoke' => ['access', 'Revoke sessions', true],
        'access.permission.manage' => ['access', 'Manage permission overrides', true],
        'workforce.manager.view' => ['workforce', 'View managers', false],
        'workforce.manager.manage' => ['workforce', 'Manage managers', true],
        'workforce.employee.view' => ['workforce', 'View employees', false],
        'workforce.employee.manage' => ['workforce', 'Manage employees', true],
        'workforce.department.manage' => ['workforce', 'Manage departments', false],
        'workforce.designation.manage' => ['workforce', 'Manage designations', false],
        'workforce.employment.view' => ['workforce', 'View employment information', true],
        'workforce.compensation.view' => ['workforce', 'View compensation configuration', true],
        'workforce.compensation.manage' => ['workforce', 'Manage compensation configuration', true],
        // Safe delete (Phase 03.2): physical removal of records that were never used. CEO only by default.
        'organization.business_type.delete' => ['organization', 'Delete unused business types', true],
        'organization.company.delete' => ['organization', 'Delete unused companies', true],
        'organization.branch.delete' => ['organization', 'Delete unused branches', true],
        'identity.user.delete' => ['access', 'Delete unused user accounts', true],
        'workforce.lookup.delete' => ['workforce', 'Delete unused departments and designations', true],
        // Phase 04 — central double-entry accounting (implemented). The older "accounting.*" keys below stay planned for Phase 05+.
        'accounting.chart.view' => ['accounting', 'View accounting overview, books, chart of accounts and periods', true],
        'accounting.chart.manage' => ['accounting', 'Manage the chart of accounts', true],
        'accounting.book.manage' => ['accounting', 'Initialize accounting books and chart templates', true],
        'accounting.financial_account.manage' => ['accounting', 'Manage cash, bank and mobile financial accounts', true],
        'accounting.cashbank.view' => ['accounting', 'View cash, bank and mobile balances', true],
        'accounting.opening.manage' => ['accounting', 'Prepare opening balances', true],
        'accounting.opening.authorize' => ['accounting', 'Authorize and post opening balances', true],
        'accounting.period.manage' => ['accounting', 'Create fiscal years and financial periods', true],
        'accounting.period.close' => ['accounting', 'Close and lock financial periods', true],
        'accounting.period.reopen' => ['accounting', 'Reopen closed financial periods', true],
        'accounting.journal.view' => ['accounting', 'View journal entries', true],
        'accounting.journal.draft' => ['accounting', 'Create and edit journal drafts', true],
        'accounting.journal.post' => ['accounting', 'Post journal entries', true],
        'accounting.journal.reverse' => ['accounting', 'Reverse posted journal entries', true],
        'accounting.journal.control_post' => ['accounting', 'Manually post to control accounts', true],
        'accounting.ledger.view' => ['accounting', 'View the general ledger', true],
        'accounting.trial_balance.view' => ['accounting', 'View the trial balance', true],
        'accounting.statement.view' => ['accounting', 'View profit and loss, balance sheet and balance reports', true],
        // Planned permissions: listed so the matrix is complete, but they cannot be granted until their module exists.
        'accounting.record.view' => ['accounting', 'View financial records', true, 'planned'],
        'accounting.income.record' => ['accounting', 'Record income', true, 'planned'],
        'accounting.expense.record' => ['accounting', 'Record expenses', true, 'planned'],
        'accounting.balance.view' => ['accounting', 'View account balances', true, 'planned'],
        'accounting.expense.approve' => ['accounting', 'Approve expenses', true, 'planned'],
        'accounting.invoice.manage' => ['accounting', 'Manage invoices', true, 'planned'],
        'accounting.payment.manage' => ['accounting', 'Manage payments', true, 'planned'],
        'accounting.transfer.manage' => ['accounting', 'Manage fund transfers', true, 'planned'],
        'accounting.report.view' => ['accounting', 'View financial reports', true, 'planned'],
        'operations.student.manage' => ['operations', 'Manage students', false, 'planned'],
        'operations.course.manage' => ['operations', 'Manage courses', false, 'planned'],
        'operations.client.manage' => ['operations', 'Manage clients', false, 'planned'],
        'operations.lead.manage' => ['operations', 'Manage leads', false, 'planned'],
        'operations.project.manage' => ['operations', 'Manage projects', false, 'planned'],
        'operations.task.manage' => ['operations', 'Manage tasks', false, 'planned'],
        'operations.driving.manage' => ['operations', 'Manage driving services', false, 'planned'],
        'operations.land.manage' => ['operations', 'Manage land cases', false, 'planned'],
        'reports.report.view' => ['reports', 'View reports', false, 'planned'],
        'reports.report.export' => ['reports', 'Export reports', true, 'planned'],
        'security.device.manage' => ['security', 'Manage authorized devices', true, 'planned'],
    ],

    // Default role bundles. These are data: administrators can change them later.
    'roles' => [
        'ceo' => ['CEO', 'সিইও', [
            'dashboard.ceo.view',
            'organization.company.view', 'organization.company.manage', 'organization.branch.view', 'organization.branch.manage',
            'organization.company.create', 'organization.company.update', 'organization.company.archive',
            'organization.branch.create', 'organization.branch.update', 'organization.branch.archive',
            'organization.business_type.view', 'organization.business_type.manage',
            'organization.company_module.view', 'organization.company_module.manage',
            'organization.company_settings.view', 'organization.company_settings.manage', 'organization.activity.view',

            'identity.user.create', 'identity.user.update', 'identity.user.status', 'identity.user.password_reset', 'identity.assignment.manage', 'identity.session.view', 'identity.session.revoke', 'access.permission.manage',
            'workforce.manager.view', 'workforce.manager.manage', 'workforce.employee.view', 'workforce.employee.manage', 'workforce.department.manage', 'workforce.designation.manage',
            'workforce.employment.view', 'workforce.compensation.view', 'workforce.compensation.manage',
            'identity.user.view', 'identity.user.manage', 'access.role.view', 'access.role.manage',
            'system.settings.view', 'system.modules.view', 'system.audit.view',
            'organization.business_type.delete', 'organization.company.delete', 'organization.branch.delete', 'identity.user.delete', 'workforce.lookup.delete',
            'accounting.chart.view', 'accounting.chart.manage', 'accounting.book.manage', 'accounting.financial_account.manage', 'accounting.cashbank.view', 'accounting.opening.manage', 'accounting.opening.authorize',
            'accounting.period.manage', 'accounting.period.close', 'accounting.period.reopen', 'accounting.journal.view', 'accounting.journal.draft', 'accounting.journal.post', 'accounting.journal.reverse', 'accounting.journal.control_post',
            'accounting.ledger.view', 'accounting.trial_balance.view', 'accounting.statement.view',
        ]],
        'super_admin' => ['Super Admin', 'সুপার অ্যাডমিন', [
            'dashboard.admin.view',
            'organization.company.view', 'organization.company.manage', 'organization.branch.view', 'organization.branch.manage',
            'organization.company.create', 'organization.company.update', 'organization.company.archive',
            'organization.branch.create', 'organization.branch.update', 'organization.branch.archive',
            'organization.business_type.view', 'organization.business_type.manage',
            'organization.company_module.view', 'organization.company_module.manage',
            'organization.company_settings.view', 'organization.company_settings.manage', 'organization.activity.view',

            'identity.user.create', 'identity.user.update', 'identity.user.status', 'identity.user.password_reset', 'identity.assignment.manage', 'identity.session.view', 'identity.session.revoke', 'access.permission.manage',
            'workforce.manager.view', 'workforce.manager.manage', 'workforce.employee.view', 'workforce.employee.manage', 'workforce.department.manage', 'workforce.designation.manage',
            'workforce.employment.view', 'workforce.compensation.view', 'workforce.compensation.manage',
            'identity.user.view', 'identity.user.manage', 'access.role.view', 'access.role.manage',
            'system.settings.view', 'system.settings.manage', 'system.modules.view', 'system.modules.manage', 'system.audit.view',
            'accounting.chart.view', 'accounting.chart.manage', 'accounting.book.manage', 'accounting.financial_account.manage', 'accounting.cashbank.view', 'accounting.opening.manage',
            'accounting.period.manage', 'accounting.journal.view', 'accounting.journal.draft', 'accounting.ledger.view', 'accounting.trial_balance.view', 'accounting.statement.view',
        ]],
        'company_manager' => ['Company Manager', 'কোম্পানি ম্যানেজার', [
            'dashboard.manager.view', 'organization.company.view', 'organization.branch.view', 'identity.user.view',
            'organization.company_module.view', 'organization.company_settings.view', 'organization.activity.view',
            'workforce.manager.view', 'workforce.employee.view',
        ]],
        'branch_manager' => ['Branch Manager', 'শাখা ম্যানেজার', [
            'dashboard.manager.view', 'organization.company.view', 'organization.branch.view',
        ]],
        'accountant' => ['Accountant', 'হিসাবরক্ষক', [
            'dashboard.employee.view', 'organization.company.view', 'organization.branch.view',
            'accounting.chart.view', 'accounting.cashbank.view', 'accounting.opening.manage', 'accounting.journal.view', 'accounting.journal.draft', 'accounting.journal.post',
            'accounting.ledger.view', 'accounting.trial_balance.view', 'accounting.statement.view',
        ]],
        'hr_manager' => ['HR Manager', 'এইচআর ম্যানেজার', [
            'dashboard.employee.view', 'organization.company.view', 'organization.branch.view', 'identity.user.view',
            'workforce.employee.view', 'workforce.employee.manage', 'workforce.department.manage', 'workforce.designation.manage', 'workforce.employment.view',
        ]],
        'employee' => ['Employee', 'কর্মচারী', [
            'dashboard.employee.view', 'organization.company.view', 'organization.branch.view',
        ]],
    ],

    // Dashboard routing priority: first permission the user holds wins.
    'home_routes' => [
        'dashboard.ceo.view' => '/ceo',
        'dashboard.admin.view' => '/admin',
        'dashboard.manager.view' => '/manager',
        'dashboard.employee.view' => '/employee',
    ],

    // Server-side route guards for SPA pages (direct URL access cannot bypass these).
    'page_permissions' => [
        '/ceo' => 'dashboard.ceo.view',
        '/admin' => 'dashboard.admin.view',
        '/manager' => 'dashboard.manager.view',
        '/employee' => 'dashboard.employee.view',
        '/companies' => 'organization.company.view',
        '/companies/new' => 'organization.company.create',
        '/branches' => 'organization.branch.view',
        '/branches/new' => 'organization.branch.create',
        '/business-types' => 'organization.business_type.view',
        '/modules' => 'organization.company_module.view',
        '/users' => 'identity.user.view',
        '/users/new' => 'identity.user.create',
        '/managers' => 'workforce.manager.view',
        '/employees' => 'workforce.employee.view',
        '/employees/new' => 'workforce.employee.manage',
        '/departments' => 'workforce.employee.view',
        '/designations' => 'workforce.employee.view',
        '/sessions' => 'identity.session.view',
        '/roles' => 'access.role.view',
        '/settings' => 'system.settings.view',
        '/audit-logs' => 'system.audit.view',
        '/accounting' => 'accounting.chart.view',
        '/accounting/accounts' => 'accounting.chart.view',
        '/accounting/financial-accounts' => 'accounting.cashbank.view',
        '/accounting/journals' => 'accounting.journal.view',
        '/accounting/journals/new' => 'accounting.journal.draft',
        '/accounting/ledger' => 'accounting.ledger.view',
        '/accounting/trial-balance' => 'accounting.trial_balance.view',
        '/accounting/opening-balances' => 'accounting.opening.manage',
        '/accounting/periods' => 'accounting.chart.view',
        '/accounting/reports' => 'accounting.statement.view',
    ],

    // Navigation. Items with status "planned" are never clickable.
    'navigation' => [
        ['group' => 'overview', 'items' => [
            ['key' => 'dashboard', 'path' => 'HOME', 'permission' => null, 'status' => 'implemented'],
        ]],
        ['group' => 'accounting', 'items' => [
            ['key' => 'accounting_overview', 'path' => '/accounting', 'permission' => 'accounting.chart.view', 'status' => 'implemented'],
            ['key' => 'chart_of_accounts', 'path' => '/accounting/accounts', 'permission' => 'accounting.chart.view', 'status' => 'implemented'],
            ['key' => 'cash_bank_accounts', 'path' => '/accounting/financial-accounts', 'permission' => 'accounting.cashbank.view', 'status' => 'implemented'],
            ['key' => 'journal_entries', 'path' => '/accounting/journals', 'permission' => 'accounting.journal.view', 'status' => 'implemented'],
            ['key' => 'general_ledger', 'path' => '/accounting/ledger', 'permission' => 'accounting.ledger.view', 'status' => 'implemented'],
            ['key' => 'trial_balance', 'path' => '/accounting/trial-balance', 'permission' => 'accounting.trial_balance.view', 'status' => 'implemented'],
            ['key' => 'opening_balances', 'path' => '/accounting/opening-balances', 'permission' => 'accounting.opening.manage', 'status' => 'implemented'],
            ['key' => 'financial_periods', 'path' => '/accounting/periods', 'permission' => 'accounting.chart.view', 'status' => 'implemented'],
            ['key' => 'accounting_reports', 'path' => '/accounting/reports', 'permission' => 'accounting.statement.view', 'status' => 'implemented'],
            ['key' => 'income_expenses', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 5],
            ['key' => 'invoices', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 6],
            ['key' => 'fund_transfers', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 6],
            ['key' => 'approvals', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 7],
            ['key' => 'daily_closing', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 7],
        ]],
        ['group' => 'management', 'items' => [
            ['key' => 'managers', 'path' => '/managers', 'permission' => 'workforce.manager.view', 'status' => 'implemented'],
            ['key' => 'manager_control', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 9],
        ]],
        ['group' => 'assets', 'items' => [
            ['key' => 'assets_inventory', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 15],
            ['key' => 'office_devices', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 18],
        ]],
        ['group' => 'customers', 'items' => [
            ['key' => 'customers', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 11],
            ['key' => 'crm', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 11],
        ]],
        ['group' => 'complaints', 'items' => [
            ['key' => 'complaints', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => null],
        ]],
        ['group' => 'access', 'items' => [
            ['key' => 'user_management', 'path' => '/users', 'permission' => 'identity.user.view', 'status' => 'implemented'],
            ['key' => 'roles_permissions', 'path' => '/roles', 'permission' => 'access.role.view', 'status' => 'implemented'],
            ['key' => 'active_sessions', 'path' => '/sessions', 'permission' => 'identity.session.view', 'status' => 'implemented'],
        ]],
        ['group' => 'organization', 'items' => [
            ['key' => 'companies', 'path' => '/companies', 'permission' => 'organization.company.view', 'status' => 'implemented'],
            ['key' => 'branches', 'path' => '/branches', 'permission' => 'organization.branch.view', 'status' => 'implemented'],
            ['key' => 'business_types', 'path' => '/business-types', 'permission' => 'organization.business_type.view', 'status' => 'implemented'],
        ]],
        ['group' => 'operations', 'items' => [
            ['key' => 'students_courses', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 10],
            ['key' => 'projects_tasks', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 15],
            ['key' => 'driving_academy', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 12],
            ['key' => 'land_consultancy', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 13],
        ]],
        ['group' => 'hr', 'items' => [
            ['key' => 'employees', 'path' => '/employees', 'permission' => 'workforce.employee.view', 'status' => 'implemented'],
            ['key' => 'departments', 'path' => '/departments', 'permission' => 'workforce.employee.view', 'status' => 'implemented'],
            ['key' => 'designations', 'path' => '/designations', 'permission' => 'workforce.employee.view', 'status' => 'implemented'],
            ['key' => 'attendance_leave', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 14],
            ['key' => 'payroll', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 14],
        ]],
        ['group' => 'office', 'items' => [
            ['key' => 'targets_notices', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 9],
        ]],
        ['group' => 'reporting', 'items' => [
            ['key' => 'business_reports', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 17],
            ['key' => 'financial_reports', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 17],
            ['key' => 'import_export', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 16],
        ]],
        ['group' => 'system', 'items' => [
            ['key' => 'modules', 'path' => '/modules', 'permission' => 'organization.company_module.view', 'status' => 'implemented'],
            ['key' => 'audit_logs', 'path' => '/audit-logs', 'permission' => 'system.audit.view', 'status' => 'implemented'],
            ['key' => 'settings', 'path' => '/settings', 'permission' => 'system.settings.view', 'status' => 'implemented'],
        ]],
    ],
];
