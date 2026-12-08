<?php

/*
| Account templates (data, not code). Each row: code, name, name_bn, class, normal balance, subtype, flags.
| flags: s = summary (no posting), c = control account, y = system account (cannot be edited unsafely).
| Applied idempotently by AccountTemplateService; existing accounts are never overwritten.
| No amounts are created: templates contain structure only.
*/
return [
    'classes' => ['asset', 'liability', 'equity', 'revenue', 'direct_cost', 'operating_expense', 'other'],
    'ranges' => ['asset' => [1000, 1999], 'liability' => [2000, 2999], 'equity' => [3000, 3999], 'revenue' => [4000, 4999], 'direct_cost' => [5000, 5999], 'operating_expense' => [6000, 6999], 'other' => [7000, 7999]],
    'default_normal' => ['asset' => 'debit', 'liability' => 'credit', 'equity' => 'credit', 'revenue' => 'credit', 'direct_cost' => 'debit', 'operating_expense' => 'debit', 'other' => 'debit'],

    'financial_account_types' => [
        // type => [parent ledger code, subtype]
        'cash_in_hand' => ['1110', 'cash'], 'office_cash_counter' => ['1110', 'cash'], 'petty_cash' => ['1110', 'cash'],
        'bank' => ['1120', 'bank'],
        'bkash' => ['1130', 'mfs'], 'nagad' => ['1130', 'mfs'], 'rocket' => ['1130', 'mfs'], 'other_mfs' => ['1130', 'mfs'],
        'other' => ['1100', 'other_financial'],
    ],

    'templates' => [
        'common' => [
            ['1000', 'Assets', 'সম্পদ', 'asset', 'debit', null, 's', null],
            ['1100', 'Cash and Bank', 'নগদ ও ব্যাংক', 'asset', 'debit', null, 's', '1000'],
            ['1110', 'Cash in Hand', 'হাতে নগদ', 'asset', 'debit', 'cash', 'y', '1100'],
            ['1120', 'Bank Accounts', 'ব্যাংক হিসাব', 'asset', 'debit', 'bank', 'sy', '1100'],
            ['1130', 'Mobile Financial Services', 'মোবাইল ফিন্যান্সিয়াল সার্ভিস', 'asset', 'debit', 'mfs', 'sy', '1100'],
            ['1200', 'Accounts Receivable', 'প্রাপ্য হিসাব', 'asset', 'debit', 'receivable', 'cy', '1000'],
            ['1210', 'Staff Advances', 'কর্মী অগ্রিম', 'asset', 'debit', 'staff_advance', '', '1000'],
            ['1220', 'Prepaid Expenses', 'অগ্রিম প্রদত্ত ব্যয়', 'asset', 'debit', 'prepaid', '', '1000'],
            ['1300', 'Fixed Assets', 'স্থায়ী সম্পদ', 'asset', 'debit', null, 's', '1000'],
            ['1310', 'Equipment', 'যন্ত্রপাতি', 'asset', 'debit', 'fixed_asset', '', '1300'],
            ['1320', 'Furniture', 'আসবাবপত্র', 'asset', 'debit', 'fixed_asset', '', '1300'],
            ['1330', 'Computers', 'কম্পিউটার', 'asset', 'debit', 'fixed_asset', '', '1300'],
            ['1340', 'Vehicles', 'যানবাহন', 'asset', 'debit', 'fixed_asset', '', '1300'],
            ['1390', 'Accumulated Depreciation', 'সঞ্চিত অবচয়', 'asset', 'credit', 'contra_asset', '', '1300'],
            ['2000', 'Liabilities', 'দায়', 'liability', 'credit', null, 's', null],
            ['2100', 'Accounts Payable', 'প্রদেয় হিসাব', 'liability', 'credit', 'payable', 'cy', '2000'],
            ['2110', 'Salary Payable', 'প্রদেয় বেতন', 'liability', 'credit', 'salary_payable', '', '2000'],
            ['2120', 'Rent Payable', 'প্রদেয় ভাড়া', 'liability', 'credit', 'rent_payable', '', '2000'],
            ['2130', 'Customer Advances', 'গ্রাহক অগ্রিম', 'liability', 'credit', 'customer_advance', 'y', '2000'],
            ['2140', 'Unearned Revenue', 'অনুপার্জিত আয়', 'liability', 'credit', 'unearned_revenue', '', '2000'],
            ['2150', 'Loans Payable', 'প্রদেয় ঋণ', 'liability', 'credit', 'loan', '', '2000'],
            ['2160', 'Government Fees Payable', 'সরকারি ফি প্রদেয়', 'liability', 'credit', 'government_fees', 'y', '2000'],
            ['2170', 'Client Funds Held', 'ক্লায়েন্টের জমা তহবিল', 'liability', 'credit', 'client_funds', 'y', '2000'],
            ['2190', 'Other Liabilities', 'অন্যান্য দায়', 'liability', 'credit', 'other_liability', '', '2000'],
            ['3000', 'Equity', 'মালিকানা স্বত্ব', 'equity', 'credit', null, 's', null],
            ['3100', 'Owner Capital', 'মালিকের মূলধন', 'equity', 'credit', 'owner_capital', 'y', '3000'],
            ['3110', 'Additional Capital', 'অতিরিক্ত মূলধন', 'equity', 'credit', 'owner_capital', '', '3000'],
            ['3200', 'Owner Drawings', 'মালিকের উত্তোলন', 'equity', 'debit', 'owner_drawings', 'y', '3000'],
            ['3300', 'Retained Earnings', 'সঞ্চিত মুনাফা', 'equity', 'credit', 'retained_earnings', 'y', '3000'],
            ['3900', 'Opening Balance Clearing', 'প্রারম্ভিক জের ক্লিয়ারিং', 'equity', 'credit', 'opening_clearing', 'y', '3000'],
            ['4000', 'Revenue', 'আয়', 'revenue', 'credit', null, 's', null],
            ['5000', 'Direct Costs', 'সরাসরি ব্যয়', 'direct_cost', 'debit', null, 's', null],
            ['5100', 'Direct Service Costs', 'সরাসরি সেবা ব্যয়', 'direct_cost', 'debit', 'direct_cost', '', '5000'],
            ['6000', 'Operating Expenses', 'পরিচালন ব্যয়', 'operating_expense', 'debit', null, 's', null],
            ['6100', 'Salary Expense', 'বেতন ব্যয়', 'operating_expense', 'debit', 'salary_expense', '', '6000'],
            ['6200', 'Office Rent', 'অফিস ভাড়া', 'operating_expense', 'debit', 'rent_expense', '', '6000'],
            ['6210', 'Electricity Expense', 'বিদ্যুৎ ব্যয়', 'operating_expense', 'debit', null, '', '6000'],
            ['6220', 'Internet Expense', 'ইন্টারনেট ব্যয়', 'operating_expense', 'debit', null, '', '6000'],
            ['6300', 'Marketing Expense', 'মার্কেটিং ব্যয়', 'operating_expense', 'debit', null, '', '6000'],
            ['6310', 'Office Supplies', 'অফিস সামগ্রী', 'operating_expense', 'debit', null, '', '6000'],
            ['6320', 'Equipment Maintenance', 'যন্ত্রপাতি রক্ষণাবেক্ষণ', 'operating_expense', 'debit', null, '', '6000'],
            ['6330', 'Transportation', 'যাতায়াত ব্যয়', 'operating_expense', 'debit', null, '', '6000'],
            ['6340', 'Bank Charges', 'ব্যাংক চার্জ', 'operating_expense', 'debit', null, '', '6000'],
            ['6350', 'Software Subscription Expense', 'সফটওয়্যার সাবস্ক্রিপশন ব্যয়', 'operating_expense', 'debit', null, '', '6000'],
            ['6900', 'Other Operating Expenses', 'অন্যান্য পরিচালন ব্যয়', 'operating_expense', 'debit', null, '', '6000'],
            ['7000', 'Other Income and Expenses', 'অন্যান্য আয় ও ব্যয়', 'other', 'credit', null, 's', null],
            ['7100', 'Other Income', 'অন্যান্য আয়', 'other', 'credit', 'other_income', '', '7000'],
            ['7200', 'Other Expenses', 'অন্যান্য ব্যয়', 'other', 'debit', 'other_expense', '', '7000'],
        ],
        'education' => [
            ['4100', 'Admission Fees', 'ভর্তি ফি', 'revenue', 'credit', 'service_revenue', '', '4000'],
            ['4110', 'Earned Course Fee Revenue', 'অর্জিত কোর্স ফি আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
            ['4120', 'Examination Fees', 'পরীক্ষা ফি', 'revenue', 'credit', 'service_revenue', '', '4000'],
            ['4190', 'Other Education Revenue', 'অন্যান্য শিক্ষা আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
        ],
        'agency' => [
            ['4100', 'Website Development Revenue', 'ওয়েবসাইট ডেভেলপমেন্ট আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
            ['4110', 'Graphic Design Revenue', 'গ্রাফিক ডিজাইন আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
            ['4120', 'Video Production Revenue', 'ভিডিও প্রোডাকশন আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
            ['4130', 'Digital Marketing Revenue', 'ডিজিটাল মার্কেটিং আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
            ['4140', 'Social Media Management Revenue', 'সোশ্যাল মিডিয়া ম্যানেজমেন্ট আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
            ['4150', 'Earned Recurring Service Revenue', 'অর্জিত নিয়মিত সেবা আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
            ['4190', 'Other Agency Revenue', 'অন্যান্য এজেন্সি আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
        ],
        'driving' => [
            ['4100', 'Driving Training Revenue', 'ড্রাইভিং প্রশিক্ষণ আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
            ['4110', 'License Service Revenue', 'লাইসেন্স সেবা আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
            ['4190', 'Other Training Revenue', 'অন্যান্য প্রশিক্ষণ আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
        ],
        'land' => [
            ['4100', 'Namjari Service Revenue', 'নামজারি সেবা আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
            ['4110', 'Deed Service Revenue', 'দলিল সেবা আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
            ['4120', 'Khatian Service Revenue', 'খতিয়ান সেবা আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
            ['4130', 'Document Search Service Revenue', 'নথি অনুসন্ধান সেবা আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
            ['4190', 'Other Consultancy Revenue', 'অন্যান্য পরামর্শ আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
        ],
        'other' => [
            ['4100', 'Service Revenue', 'সেবা আয়', 'revenue', 'credit', 'service_revenue', '', '4000'],
        ],
    ],
];
