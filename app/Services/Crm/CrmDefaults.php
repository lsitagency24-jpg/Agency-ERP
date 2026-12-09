<?php

namespace App\Services\Crm;

use App\Models\Company;
use App\Models\CrmSource;

/** Editable starting lead sources, seeded only for owner-authorised companies and only while the company has none. */
class CrmDefaults
{
    public const SOURCES = [
        ['Facebook / Instagram', 'ফেসবুক / ইনস্টাগ্রাম', 'facebook_instagram', '#3b82f6'],
        ['WhatsApp', 'হোয়াটসঅ্যাপ', 'whatsapp', '#22c55e'],
        ['Messenger', 'মেসেঞ্জার', 'messenger', '#8b5cf6'],
        ['Phone Call', 'ফোন কল', 'phone', '#f59e0b'],
        ['Direct Office Visit', 'সরাসরি অফিস ভিজিট', 'office_visit', '#06b6d4'],
        ['Reference / Other', 'রেফারেন্স / অন্যান্য', 'reference', '#ec4899'],
        ['Website', 'ওয়েবসাইট', 'website', '#14b8a6'],
        ['TikTok', 'টিকটক', 'tiktok', '#ef4444'],
        ['YouTube', 'ইউটিউব', 'youtube', '#dc2626'],
        ['Google', 'গুগল', 'google', '#eab308'],
        ['Paid Advertising', 'পেইড বিজ্ঞাপন', 'paid_ads', '#a855f7'],
        ['Organic Marketing', 'অর্গানিক মার্কেটিং', 'organic', '#84cc16'],
        ['Unknown / Unassigned', 'অজানা / অনির্ধারিত', 'unknown', '#94a3b8'],
    ];

    public function seedAll(): int
    {
        $n = 0;
        foreach ((array) config('lsit.crm_authorised_companies', []) as $code) {
            $company = Company::withoutGlobalScopes()->where('code', $code)->first();
            if (! $company || CrmSource::withoutGlobalScopes()->where('company_id', $company->id)->exists()) {
                continue;
            }
            foreach (self::SOURCES as $i => [$name, $bn, $canonical, $color]) {
                CrmSource::withoutGlobalScopes()->create(['company_id' => $company->id, 'code' => strtoupper($canonical), 'name' => $name, 'name_bn' => $bn, 'canonical' => $canonical, 'color' => $color, 'sort_order' => ($i + 1) * 10]);
                $n++;
            }
        }

        return $n;
    }
}
