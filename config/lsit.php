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
        'education' => ['name' => 'Education and Training', 'name_bn' => 'শিক্ষা ও প্রশিক্ষণ'],
        'agency' => ['name' => 'Digital Agency', 'name_bn' => 'ডিজিটাল এজেন্সি'],
        'driving' => ['name' => 'Driving Training and License Services', 'name_bn' => 'ড্রাইভিং প্রশিক্ষণ ও লাইসেন্স সেবা'],
        'land' => ['name' => 'Land Consultancy and Services', 'name_bn' => 'ভূমি পরামর্শ ও সেবা'],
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
        // key => [name, name_bn, core, status, phase]
        'dashboard' => ['Dashboard', 'ড্যাশবোর্ড', true, 'implemented', 1],
        'organization' => ['Companies and Branches', 'কোম্পানি ও শাখা', true, 'implemented', 1],
        'access' => ['Roles and Permissions', 'ভূমিকা ও অনুমতি', true, 'implemented', 1],
        'audit' => ['Audit Logs', 'অডিট লগ', true, 'implemented', 1],
        'settings' => ['Settings', 'সেটিংস', true, 'implemented', 1],
        'accounting' => ['Accounting', 'হিসাবরক্ষণ', false, 'planned', 4],
        'finance' => ['Income and Expenses', 'আয় ও ব্যয়', false, 'planned', 5],
        'invoicing' => ['Invoices and Payments', 'ইনভয়েস ও পেমেন্ট', false, 'planned', 6],
        'approvals' => ['Approvals and Daily Closing', 'অনুমোদন ও দৈনিক সমাপনী', false, 'planned', 7],
        'manager_control' => ['Manager Control Center', 'ম্যানেজার কন্ট্রোল সেন্টার', false, 'planned', 9],
        'education' => ['Education Management', 'শিক্ষা ব্যবস্থাপনা', false, 'planned', 10],
        'agency' => ['Agency Management', 'এজেন্সি ব্যবস্থাপনা', false, 'planned', 11],
        'driving' => ['Driving Academy', 'ড্রাইভিং একাডেমি', false, 'planned', 12],
        'land' => ['Land Consultancy', 'ভূমি কনসালটেন্সি', false, 'planned', 13],
        'hr' => ['HR and Payroll', 'মানবসম্পদ ও বেতন', false, 'planned', 14],
        'tasks' => ['Tasks, Assets and Inventory', 'কাজ, সম্পদ ও মজুত', false, 'planned', 15],
        'migration' => ['Import and Export', 'ইমপোর্ট ও এক্সপোর্ট', false, 'planned', 16],
        'reports' => ['Reports', 'রিপোর্ট', false, 'planned', 17],
        'devices' => ['Office Devices', 'অফিস ডিভাইস', false, 'planned', 18],
    ],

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
        'identity.user.view' => ['access', 'View users', false],
        'identity.user.manage' => ['access', 'Manage users', true],
        'access.role.view' => ['access', 'View roles and permissions', false],
        'access.role.manage' => ['access', 'Manage roles and permissions', true],
        'system.settings.view' => ['settings', 'View system settings and status', false],
        'system.settings.manage' => ['settings', 'Manage system settings', true],
        'system.modules.view' => ['settings', 'View modules', false],
        'system.modules.manage' => ['settings', 'Manage modules', true],
        'system.audit.view' => ['audit', 'View audit logs', true],
    ],

    // Default role bundles. These are data: administrators can change them later.
    'roles' => [
        'ceo' => ['CEO', 'সিইও', [
            'dashboard.ceo.view',
            'organization.company.view', 'organization.company.manage', 'organization.branch.view', 'organization.branch.manage',
            'identity.user.view', 'identity.user.manage', 'access.role.view', 'access.role.manage',
            'system.settings.view', 'system.modules.view', 'system.audit.view',
        ]],
        'super_admin' => ['Super Admin', 'সুপার অ্যাডমিন', [
            'dashboard.admin.view',
            'organization.company.view', 'organization.company.manage', 'organization.branch.view', 'organization.branch.manage',
            'identity.user.view', 'identity.user.manage', 'access.role.view', 'access.role.manage',
            'system.settings.view', 'system.settings.manage', 'system.modules.view', 'system.modules.manage', 'system.audit.view',
        ]],
        'company_manager' => ['Company Manager', 'কোম্পানি ম্যানেজার', [
            'dashboard.manager.view', 'organization.company.view', 'organization.branch.view', 'identity.user.view',
        ]],
        'branch_manager' => ['Branch Manager', 'শাখা ম্যানেজার', [
            'dashboard.manager.view', 'organization.company.view', 'organization.branch.view',
        ]],
        'accountant' => ['Accountant', 'হিসাবরক্ষক', [
            'dashboard.employee.view', 'organization.company.view', 'organization.branch.view',
        ]],
        'hr_manager' => ['HR Manager', 'এইচআর ম্যানেজার', [
            'dashboard.employee.view', 'organization.company.view', 'organization.branch.view', 'identity.user.view',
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
        '/branches' => 'organization.branch.view',
        '/settings' => 'system.settings.view',
        '/audit-logs' => 'system.audit.view',
    ],

    // Navigation. Items with status "planned" are never clickable.
    'navigation' => [
        ['group' => 'workspace', 'items' => [
            ['key' => 'dashboard', 'path' => 'HOME', 'permission' => null, 'status' => 'implemented'],
            ['key' => 'companies', 'path' => '/companies', 'permission' => 'organization.company.view', 'status' => 'implemented'],
            ['key' => 'branches', 'path' => '/branches', 'permission' => 'organization.branch.view', 'status' => 'implemented'],
            ['key' => 'manager_control', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 9],
        ]],
        ['group' => 'finance', 'items' => [
            ['key' => 'accounting', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 4],
            ['key' => 'income_expenses', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 5],
            ['key' => 'cash_bank', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 5],
            ['key' => 'invoices', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 6],
            ['key' => 'fund_transfers', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 6],
            ['key' => 'approvals', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 7],
            ['key' => 'daily_closing', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 7],
        ]],
        ['group' => 'operations', 'items' => [
            ['key' => 'crm', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 11],
            ['key' => 'students_courses', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 10],
            ['key' => 'projects_tasks', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 15],
            ['key' => 'driving_academy', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 12],
            ['key' => 'land_consultancy', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 13],
        ]],
        ['group' => 'hr', 'items' => [
            ['key' => 'employees', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 14],
            ['key' => 'attendance_leave', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 14],
            ['key' => 'payroll', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 14],
        ]],
        ['group' => 'office', 'items' => [
            ['key' => 'assets_inventory', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 15],
            ['key' => 'office_devices', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 18],
            ['key' => 'targets_notices', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 9],
        ]],
        ['group' => 'reporting', 'items' => [
            ['key' => 'business_reports', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 17],
            ['key' => 'financial_reports', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 17],
            ['key' => 'import_export', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 16],
        ]],
        ['group' => 'system', 'items' => [
            ['key' => 'user_management', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 3],
            ['key' => 'roles_permissions', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 3],
            ['key' => 'modules', 'path' => null, 'permission' => null, 'status' => 'planned', 'phase' => 2],
            ['key' => 'audit_logs', 'path' => '/audit-logs', 'permission' => 'system.audit.view', 'status' => 'implemented'],
            ['key' => 'settings', 'path' => '/settings', 'permission' => 'system.settings.view', 'status' => 'implemented'],
        ]],
    ],
];
