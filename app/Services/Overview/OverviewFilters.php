<?php

namespace App\Services\Overview;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\BusinessType;
use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Validated, resolved filters for the CEO overview. Dates are Asia/Dhaka business dates.
 * Company/branch lookups go through the scoped models, so an unauthorised id is simply "not found".
 */
final class OverviewFilters
{
    public function __construct(
        public readonly string $range,
        public readonly ?string $from,      // null = from the beginning of time
        public readonly string $to,         // also the as-of date for balances
        public readonly string $today,      // selected business date for "today" metrics
        public readonly ?Company $company,
        public readonly ?Branch $branch,
        public readonly ?BusinessType $businessType,
        public readonly ?User $manager,
        public readonly ?string $category,
        public readonly ?string $source,
    ) {}

    public static function fromArray(array $in): self
    {
        $tz = 'Asia/Dhaka';
        $now = CarbonImmutable::now($tz);
        $range = $in['range'] ?? 'this_month';
        if (! in_array($range, config('overview.ranges'), true)) {
            throw new RuleViolation('invalid_range', 'Unknown date range.', 422);
        }
        $today = $now->toDateString();
        switch ($range) {
            case 'today': [$from, $to] = [$today, $today]; break;
            case 'yesterday': $y = $now->subDay()->toDateString(); [$from, $to] = [$y, $y]; break;
            case 'this_week':
                $start = $now->startOfWeek((int) config('overview.week_starts_on'));
                [$from, $to] = [$start->toDateString(), $start->addDays(6)->toDateString()];
                break;
            case 'this_month': [$from, $to] = [$now->startOfMonth()->toDateString(), $now->endOfMonth()->toDateString()]; break;
            case 'previous_month':
                $m = $now->startOfMonth()->subMonth();
                [$from, $to] = [$m->toDateString(), $m->endOfMonth()->toDateString()];
                break;
            case 'this_year': [$from, $to] = [$now->startOfYear()->toDateString(), $now->endOfYear()->toDateString()]; break;
            case 'all_time': [$from, $to] = [null, $today]; break;
            default:
                foreach (['from', 'to'] as $k) {
                    if (empty($in[$k]) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $in[$k]) || ! self::validDate((string) $in[$k])) {
                        throw new RuleViolation('invalid_range', 'A custom range needs valid from and to dates (YYYY-MM-DD).', 422);
                    }
                }
                [$from, $to] = [(string) $in['from'], (string) $in['to']];
                if ($from > $to) {
                    throw new RuleViolation('invalid_range', 'The start date must not be after the end date.', 422);
                }
                if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > (int) config('overview.max_custom_range_days')) {
                    throw new RuleViolation('invalid_range', 'The custom range is too long.', 422);
                }
        }
        // "Today" metrics follow the selected period's end when the period lies in the past, else the real today.
        $businessDate = min($to, $today);

        $branch = null;
        $company = null;
        if (! empty($in['branch'])) {
            $branch = Branch::query()->where('uuid', (string) $in['branch'])->where('status', '!=', 'archived')->first()
                ?? throw new RuleViolation('invalid_branch', 'Branch not found.', 422);
            $company = Company::query()->find($branch->company_id);
        }
        if (! empty($in['company'])) {
            $c = Company::query()->where('uuid', (string) $in['company'])->where('status', '!=', 'archived')->first()
                ?? throw new RuleViolation('invalid_company', 'Company not found.', 422);
            if ($branch && $branch->company_id !== $c->id) {
                throw new RuleViolation('invalid_branch', 'The branch does not belong to the selected company.', 422);
            }
            $company = $c;
        }
        $type = ! empty($in['business_type']) ? (BusinessType::query()->where('code', (string) $in['business_type'])->first()
            ?? throw new RuleViolation('invalid_business_type', 'Business type not found.', 422)) : null;
        if ($company && $type && $company->business_type_id !== $type->id) {
            throw new RuleViolation('invalid_business_type', 'The selected company is not of that business type.', 422);
        }
        $manager = null;
        if (! empty($in['manager'])) {
            $manager = app(\App\Services\UserAccess::class)->scopeQuery(User::query(), 'identity.user.view')->where('users.uuid', (string) $in['manager'])->first()
                ?? throw new RuleViolation('invalid_manager', 'Manager not found.', 422);
        }

        return new self($range, $from, $to, $businessDate, $company, $branch, $type, $manager,
            isset($in['category']) ? mb_substr((string) $in['category'], 0, 60) : null, isset($in['source']) ? mb_substr((string) $in['source'], 0, 60) : null);
    }

    private static function validDate(string $d): bool
    {
        [$y, $m, $day] = array_map('intval', explode('-', $d));

        return checkdate($m, $day, $y);
    }

    /** Stable description used in responses and cache keys. */
    public function toContext(): array
    {
        return [
            'range' => $this->range, 'from' => $this->from, 'to' => $this->to, 'business_date' => $this->today, 'timezone' => 'Asia/Dhaka',
            'company' => $this->company?->uuid, 'branch' => $this->branch?->uuid, 'business_type' => $this->businessType?->code, 'manager' => $this->manager?->uuid,
            'category' => $this->category, 'source' => $this->source,
            'applied' => [
                'dates' => true, 'company' => true, 'branch' => true, 'business_type' => true, 'manager' => 'managers_section_only',
                // Category and source filters are accepted but no implemented module can use them yet.
                'category' => false, 'source' => false,
            ],
        ];
    }
}
