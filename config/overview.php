<?php

/*
| CEO overview configuration (data, not code).
| Sector providers declare which metrics they will supply once their module is implemented. Until then the
| dashboard shows "not implemented" for them; no value is ever invented.
| Metric kinds: period (uses the selected dates), balance (as of the end date), backlog (current open work).
*/
return [
    'cache_seconds' => 30,
    'refresh_seconds' => 60,
    'week_starts_on' => 6, // Saturday (Carbon: 0 = Sunday ... 6 = Saturday). Proposed; see DECISION_LOG.
    'max_custom_range_days' => 1830,

    'ranges' => ['today', 'yesterday', 'this_week', 'this_month', 'previous_month', 'this_year', 'all_time', 'custom'],
    'sections' => ['leads', 'lead_sources', 'financials', 'companies', 'categories', 'branches', 'managers', 'alerts', 'activity', 'details'],

    'lead_metrics' => [
        'total' => ['period', 'Distinct leads created in the period.'],
        'new' => ['period', 'Leads created in the period that are still in the first stage.'],
        'today' => ['period', 'Leads created on the selected business date (Asia/Dhaka).'],
        'followups_today' => ['backlog', 'Open follow-ups due on the selected business date.'],
        'followups_overdue' => ['backlog', 'Unresolved follow-ups whose deadline has passed.'],
        'converted' => ['period', 'Distinct leads converted to a customer or student in the period.'],
        'lost' => ['period', 'Distinct leads marked lost in the period.'],
        'active' => ['backlog', 'Open leads that are neither converted nor lost.'],
        'conversion_rate' => ['period', 'Converted leads divided by total leads of the same cohort.'],
        'unassigned' => ['backlog', 'Open leads without an owner.'],
        'awaiting_first_contact' => ['backlog', 'Open leads with no recorded contact.'],
    ],

    // Proposed defaults for the future CRM source registry (a lead has ONE primary source). Not data.
    'lead_source_defaults' => ['facebook_instagram', 'whatsapp', 'messenger', 'phone_call', 'office_visit', 'referral_other', 'unknown'],

    // Sector providers: module that must be enabled for a company, and the metrics each will supply.
    'sectors' => [
        'education' => ['module' => 'education', 'metrics' => [
            'students_total' => ['balance', 'Students enrolled.'], 'admissions_new' => ['period', 'New admissions in the period.'], 'students_active' => ['backlog', 'Students currently active.'],
            'students_completed' => ['period', 'Students who completed a course in the period.'], 'courses_active' => ['backlog', 'Active courses.'], 'batches_active' => ['backlog', 'Active batches.'],
            'batches_upcoming' => ['backlog', 'Batches starting in the future.'], 'fees_collected' => ['period', 'Course fees actually collected.'], 'fees_outstanding' => ['balance', 'Course fees still owed.'],
            'attendance_rate' => ['period', 'Attendance percentage.'], 'completion_rate' => ['period', 'Course completion percentage.'], 'certificates' => ['period', 'Certificates issued.'],
        ]],
        'agency' => ['module' => 'agency', 'metrics' => [
            'clients_total' => ['balance', 'Clients.'], 'clients_new' => ['period', 'New clients in the period.'], 'leads_active' => ['backlog', 'Active leads.'], 'projects_running' => ['backlog', 'Running projects.'],
            'projects_pending' => ['backlog', 'Pending projects.'], 'projects_review' => ['backlog', 'Projects under review.'], 'projects_ready' => ['backlog', 'Projects ready for delivery.'],
            'projects_completed' => ['period', 'Completed projects in the period.'], 'projects_overdue' => ['backlog', 'Overdue projects.'], 'recurring' => ['backlog', 'Recurring subscriptions.'],
            'project_income' => ['period', 'Earned project income.'], 'project_expenses' => ['period', 'Project expenses.'], 'client_outstanding' => ['balance', 'Client balances owed.'],
        ]],
        'driving' => ['module' => 'driving', 'metrics' => [
            'trainees_total' => ['balance', 'Trainees.'], 'admissions_new' => ['period', 'New admissions in the period.'], 'trainees_active' => ['backlog', 'Active trainees.'], 'trainees_completed' => ['period', 'Completed trainees.'],
            'sessions_upcoming' => ['backlog', 'Upcoming training sessions.'], 'vehicles_available' => ['backlog', 'Available training vehicles.'], 'instructors_active' => ['backlog', 'Active instructors.'],
            'license_pending' => ['backlog', 'Pending license service cases.'], 'license_completed' => ['period', 'Completed license service cases.'], 'fees_collected' => ['period', 'Training fees collected.'],
            'fees_outstanding' => ['balance', 'Training fees owed.'], 'fuel_expenses' => ['period', 'Fuel expenses.'], 'maintenance_expenses' => ['period', 'Vehicle maintenance expenses.'],
        ]],
        'land' => ['module' => 'land', 'metrics' => [
            'cases_total' => ['period', 'Cases opened.'], 'cases_running' => ['backlog', 'Running cases.'], 'cases_pending' => ['backlog', 'Pending cases.'], 'applications_submitted' => ['period', 'Applications submitted.'],
            'cases_processing' => ['backlog', 'Cases under processing.'], 'cases_ready' => ['backlog', 'Cases ready for delivery.'], 'cases_delivered' => ['period', 'Delivered cases.'],
            'service_revenue' => ['period', 'Earned service revenue (government fees excluded).'], 'govt_fees' => ['period', 'Government fees collected or payable (not revenue).'],
        ]],
    ],

    // Alerts the dashboard understands. Only those with a real source are produced; the rest are declared "not implemented".
    'alert_catalog' => [
        'draft_journals' => 'accounting', 'books_not_initialized' => 'accounting', 'no_open_period' => 'accounting',
        'expense_approval' => 'approvals', 'followups_overdue' => 'crm', 'projects_overdue' => 'projects', 'payments_outstanding' => 'invoicing',
        'daily_closing_missing' => 'daily_closing', 'cash_discrepancy' => 'daily_closing', 'pending_delivery' => 'case_management', 'correction_requests' => 'accounting',
    ],
];
