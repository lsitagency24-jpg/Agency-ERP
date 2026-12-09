<?php

namespace App\Services\Crm;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\ClassBatch;
use App\Models\Company;
use App\Models\Course;
use App\Models\CrmActivity;
use App\Models\CrmCampaign;
use App\Models\CrmFollowup;
use App\Models\CrmLead;
use App\Models\CrmSource;
use App\Models\CrmVisit;
use App\Models\User;
use App\Models\UserPermissionOverride;
use App\Models\UserRoleAssignment;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Phase 10B reusable CRM engine (first used by Life Support IT Institute). All writes run in transactions, check company and
 * branch scope server-side, and leave a timeline entry. Reads and metrics live in CrmQuery so every dashboard uses one definition.
 */
class CrmService
{
    public const METHODS = ['phone', 'whatsapp', 'messenger', 'facebook_instagram', 'office_visit', 'email', 'other'];
    public const CANONICAL = ['facebook_instagram', 'whatsapp', 'messenger', 'phone', 'office_visit', 'reference', 'website', 'tiktok', 'youtube', 'google', 'paid_ads', 'organic', 'unknown', 'other'];
    public const TZ = 'Asia/Dhaka';

    public function __construct(private AccessService $access, private AuditLogger $audit, private CrmQuery $query) {}

    // ---------------------------------------------------------------- gates and helpers

    public function crmEnabled(Company $c): bool
    {
        return DB::table('company_modules')->join('modules', 'modules.id', '=', 'company_modules.module_id')
            ->where('company_modules.company_id', $c->id)->where('company_modules.is_enabled', true)->where('modules.key', 'education_crm')->where('modules.status', 'implemented')->exists();
    }

    public function company(string $uuid): Company
    {
        $c = Company::query()->where('uuid', $uuid)->first();
        if (! $c) {
            throw new RuleViolation('invalid_company', 'Choose a company.', 422);
        }
        if (! $this->crmEnabled($c)) {
            throw new RuleViolation('workspace_off', 'The CRM is not switched on for this company.', 409);
        }

        return $c;
    }

    public function need(string $permission, Company $c, ?int $branchId = null): void
    {
        if (! $this->access->can($permission, $c->id, $branchId)) {
            throw new RuleViolation('forbidden', 'You are not allowed to do this here.', 403);
        }
    }

    public function branch(Company $c, ?string $uuid): Branch
    {
        $b = Branch::query()->where(['uuid' => (string) $uuid, 'company_id' => $c->id])->first();
        if (! $b || $b->status !== 'active') {
            throw new RuleViolation('invalid_branch', 'Choose an active branch of this company.', 422);
        }

        return $b;
    }

    private function log(string $action, string $type, string $uuid, int $companyId, ?int $branchId, array $new = [], array $old = []): void
    {
        $this->audit->record($action, ['company_id' => $companyId, 'branch_id' => $branchId, 'subject_type' => $type, 'subject_id' => $uuid, 'new' => $new, 'old' => $old ?: null]);
    }

    private function text(mixed $v, int $max, bool $req = false, string $label = 'This field'): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            if ($req) {
                throw new RuleViolation('invalid_input', "$label is required.", 422);
            }

            return null;
        }
        if (mb_strlen($v) > $max) {
            throw new RuleViolation('invalid_input', "$label is too long.", 422);
        }

        return $v;
    }

    private function oneOf(mixed $v, array $allowed, string $code, string $label, ?string $default = null): ?string
    {
        $v = ($v === null || $v === '') ? $default : (string) $v;
        if ($v !== null && ! in_array($v, $allowed, true)) {
            throw new RuleViolation($code, "$label is not valid.", 422);
        }

        return $v;
    }

    private function phone(mixed $v, bool $req, string $label): ?string
    {
        $raw = trim((string) $v);
        if ($raw === '') {
            if ($req) {
                throw new RuleViolation('invalid_phone', "$label is required.", 422);
            }

            return null;
        }
        $n = Phone::normalize($raw);
        if (! $n) {
            throw new RuleViolation('invalid_phone', "$label is not a valid phone number.", 422);
        }

        return $n;
    }

    /** Business date-time entered in Asia/Dhaka (Y-m-d H:i) to UTC. */
    public function toUtc(mixed $v, string $label): CarbonImmutable
    {
        try {
            $d = CarbonImmutable::parse((string) $v, self::TZ);
        } catch (\Throwable) {
            throw new RuleViolation('invalid_datetime', "$label is not a valid date and time.", 422);
        }

        return $d->utc();
    }

    private function act(CrmLead $lead, string $type, ?User $actor, ?string $desc = null, bool $comm = false, array $meta = [], ?CarbonImmutable $at = null): CrmActivity
    {
        $at ??= CarbonImmutable::now();
        $a = CrmActivity::query()->create(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'branch_id' => $lead->branch_id, 'type' => $type, 'is_communication' => $comm,
            'actor_user_id' => $actor?->id, 'description' => $desc, 'meta' => $meta ?: null, 'occurred_at' => $at, 'created_at' => CarbonImmutable::now()]);
        if (! $lead->last_activity_at || $at->greaterThan($lead->last_activity_at)) {
            $lead->forceFill(['last_activity_at' => $at])->save();
        }

        return $a;
    }

    /** The lead as the current user may see it (company/branch scope + own-record rule), or 404. */
    public function lead(string $uuid): CrmLead
    {
        $l = $this->query->leads()->where('crm_leads.uuid', $uuid)->first();
        if (! $l) {
            throw new RuleViolation('not_found', 'Lead not found.', 404);
        }

        return $l;
    }

    // ---------------------------------------------------------------- sources

    public function saveSource(User $actor, array $in, ?CrmSource $src = null): CrmSource
    {
        $company = $src ? Company::query()->findOrFail($src->company_id) : $this->company((string) ($in['company'] ?? ''));
        $this->need('crm.source.manage', $company);
        $name = $this->text($in['name'] ?? $src?->name, 120, true, 'Source name');
        $canonical = $this->oneOf($in['canonical'] ?? $src?->canonical, self::CANONICAL, 'invalid_canonical', 'Group source mapping', 'other');
        $data = ['name' => $name, 'name_bn' => $this->text($in['name_bn'] ?? $src?->name_bn, 120), 'description' => $this->text($in['description'] ?? $src?->description, 255),
            'color' => $this->text($in['color'] ?? $src?->color, 9), 'canonical' => $canonical, 'sort_order' => (int) ($in['sort_order'] ?? $src?->sort_order ?? 0)];
        if ($data['color'] !== null && ! preg_match('/^#[0-9A-Fa-f]{6}$/', $data['color'])) {
            throw new RuleViolation('invalid_color', 'Colour must look like #3b82f6.', 422);
        }
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '-', trim((string) ($in['code'] ?? $src?->code ?? $name)), -1));
        $code = trim($code, '-') ?: 'SRC';

        return DB::transaction(function () use ($actor, $company, $src, $data, $code, $name) {
            $dup = CrmSource::query()->where('company_id', $company->id)->when($src, fn ($q) => $q->where('id', '!=', $src->id))->where(fn ($q) => $q->where('code', $code)->orWhere('name', $name))->exists();
            if ($dup) {
                throw new RuleViolation('duplicate', 'A source with this name or code already exists.', 409);
            }
            if ($src) {
                $old = $src->only(['name', 'name_bn', 'canonical', 'color', 'status']);
                // The code is the stable key behind historical reports; renaming never changes it.
                $src->fill($data)->save();
                $this->log('crm.source.updated', 'crm_source', $src->uuid, $company->id, null, $src->only(array_keys($old)), $old);

                return $src;
            }
            $src = CrmSource::query()->create($data + ['company_id' => $company->id, 'code' => $code, 'created_by' => $actor->id]);
            $this->log('crm.source.created', 'crm_source', $src->uuid, $company->id, null, ['name' => $src->name]);

            return $src;
        });
    }

    public function setSourceStatus(CrmSource $src, string $status): CrmSource
    {
        $company = Company::query()->findOrFail($src->company_id);
        $this->need('crm.source.manage', $company);
        $src->forceFill(['status' => $status])->save(); // referenced sources are archived, never deleted: history keeps pointing at them
        $this->log('crm.source.'.($status === 'archived' ? 'archived' : 'restored'), 'crm_source', $src->uuid, $company->id, null, ['status' => $status]);

        return $src;
    }

    /** Campaign attribution for a lead: same company, not cancelled. */
    private function campaignId(Company $c, ?string $uuid): ?int
    {
        if (! $uuid) {
            return null;
        }
        $camp = CrmCampaign::query()->withoutGlobalScopes()->where(['uuid' => $uuid, 'company_id' => $c->id])->first();
        if (! $camp || $camp->status === 'cancelled') {
            throw new RuleViolation('invalid_campaign', 'Choose a valid campaign.', 422);
        }

        return $camp->id;
    }

    private function activeSource(Company $c, ?string $uuid): CrmSource
    {
        $s = CrmSource::query()->where(['uuid' => (string) $uuid, 'company_id' => $c->id])->first();
        if (! $s || $s->status !== 'active') {
            throw new RuleViolation('invalid_source', 'Choose an active lead source.', 422);
        }

        return $s;
    }

    private function sourceByCanonical(Company $c, string $canonical): CrmSource
    {
        $s = CrmSource::query()->where('company_id', $c->id)->where('status', 'active')->where('canonical', $canonical)->orderBy('sort_order')->first()
            ?? CrmSource::query()->where('company_id', $c->id)->where('status', 'active')->where('canonical', 'unknown')->orderBy('sort_order')->first();
        if (! $s) {
            throw new RuleViolation('invalid_source', 'Choose an active lead source.', 422);
        }

        return $s;
    }

    // ---------------------------------------------------------------- duplicates

    /** @return array{matches: array<int, array<string,mixed>>, hidden: int} visible matches (details) and how many more exist outside the user's scope (count only) */
    public function duplicates(Company $c, array $norms, ?int $excludeId = null): array
    {
        $norms = array_values(array_filter(array_unique($norms)));
        if (! $norms) {
            return ['matches' => [], 'hidden' => 0];
        }
        $match = fn ($q) => $q->where('crm_leads.company_id', $c->id)->when($excludeId, fn ($x) => $x->where('crm_leads.id', '!=', $excludeId))
            ->where(fn ($x) => $x->whereIn('crm_leads.phone_norm', $norms)->orWhereIn('crm_leads.alt_phone_norm', $norms));
        $visible = $match($this->query->leads())->with(['source', 'branch'])->limit(10)->get();
        $total = $match(CrmLead::withoutGlobalScopes())->count();

        return ['matches' => $visible->map(fn ($l) => ['id' => $l->uuid, 'lead_no' => $l->lead_no, 'name' => $l->name, 'branch' => $l->branch?->name, 'status' => $l->status, 'source' => $l->source?->name])->all(),
            'hidden' => max(0, $total - $visible->count())];
    }

    // ---------------------------------------------------------------- leads

    private function course(Company $c, Branch $b, ?string $uuid): ?Course
    {
        if (! $uuid) {
            return null;
        }
        $course = Course::query()->where(['uuid' => $uuid, 'company_id' => $c->id])->first();
        if (! $course || $course->status !== 'active') {
            throw new RuleViolation('invalid_course', 'Choose an active course of this company.', 422);
        }
        if (! $course->all_branches && ! DB::table('course_branches')->where(['course_id' => $course->id, 'branch_id' => $b->id])->exists()) {
            throw new RuleViolation('course_not_offered', 'This course is not offered at this branch.', 422);
        }

        return $course;
    }

    private function applyInterest(CrmLead $lead, Company $c, Branch $b, array $in, ?CrmLead $existing = null): array
    {
        $changes = [];
        $course = array_key_exists('course', $in) ? $this->course($c, $b, $in['course'] ?: null) : ($existing?->course_id ? Course::query()->find($existing->course_id) : null);
        if (array_key_exists('course', $in)) {
            $changes['course_id'] = $course?->id;
            $changes['category_id'] = $course?->category_id;
        }
        if (! $course && ! empty($in['category'])) {
            $cat = \App\Models\CourseCategory::query()->where(['uuid' => $in['category'], 'company_id' => $c->id])->first();
            if (! $cat || $cat->status !== 'active') {
                throw new RuleViolation('invalid_category', 'Choose an active course category of this company.', 422);
            }
            $changes['category_id'] = $cat->id;
        } elseif (! $course && array_key_exists('category', $in)) {
            $changes['category_id'] = null;
        }
        if (array_key_exists('preferred_batch', $in)) {
            if (empty($in['preferred_batch'])) {
                $changes['preferred_batch_id'] = null;
            } else {
                $batch = ClassBatch::query()->where(['uuid' => $in['preferred_batch'], 'company_id' => $c->id, 'branch_id' => $b->id])->first();
                if (! $batch || in_array($batch->status, ['cancelled', 'archived'], true)) {
                    throw new RuleViolation('invalid_batch', 'Choose a batch of this branch.', 422);
                }
                if ($course && $batch->course_id !== $course->id) {
                    throw new RuleViolation('invalid_batch', 'The batch belongs to a different course.', 422);
                }
                $changes['preferred_batch_id'] = $batch->id;
            }
        }

        return $changes;
    }

    private function extraCourses(CrmLead $lead, Company $c, Branch $b, array $uuids): void
    {
        $ids = [];
        foreach ($uuids as $u) {
            $ids[] = $this->course($c, $b, (string) $u)->id;
        }
        DB::table('crm_lead_courses')->where('lead_id', $lead->id)->delete();
        foreach (array_unique($ids) as $id) {
            DB::table('crm_lead_courses')->insert(['lead_id' => $lead->id, 'course_id' => $id]);
        }
    }

    private function nextNo(Company $c): string
    {
        $max = (int) CrmLead::withoutGlobalScopes()->where('company_id', $c->id)->lockForUpdate()->max('id');

        return 'LD-'.str_pad((string) ($max + 1), 6, '0', STR_PAD_LEFT);
    }

    private function assignee(Company $c, Branch $b, ?string $uuid): ?User
    {
        if (! $uuid) {
            return null;
        }
        $u = User::query()->where('uuid', $uuid)->first();
        if (! $u || ! $this->eligible($u, $c, $b)) {
            throw new RuleViolation('invalid_assignee', 'This person cannot be given leads of this branch.', 422);
        }

        return $u;
    }

    /** Active login with a company- or branch-scoped CRM role covering this branch (group-wide accounts are not staff). */
    public function eligible(User $u, Company $c, Branch $b): bool
    {
        if (! $u->is_active || ($u->status ?? 'active') !== 'active') {
            return false;
        }
        $denied = UserPermissionOverride::query()->where('user_id', $u->id)->where('effect', 'deny')->whereHas('permission', fn ($q) => $q->where('key', 'crm.lead.view_assigned'))->get();
        foreach ($denied as $d) {
            if ($d->scope_type === AccessService::GROUP || ($d->scope_type === AccessService::COMPANY && (int) $d->company_id === $c->id) || ($d->scope_type === AccessService::BRANCH && (int) $d->branch_id === $b->id)) {
                return false;
            }
        }
        $covers = fn ($a) => ($a->scope_type === AccessService::COMPANY && (int) $a->company_id === $c->id) || ($a->scope_type === AccessService::BRANCH && (int) $a->branch_id === $b->id);
        foreach (UserRoleAssignment::query()->where('user_id', $u->id)->with('role.permissions:id,key')->get() as $a) {
            if (($a->role->status ?? 'active') === 'active' && $covers($a) && $a->role->permissions->contains('key', 'crm.lead.view_assigned')) {
                return true;
            }
        }
        foreach (UserPermissionOverride::query()->where('user_id', $u->id)->where('effect', 'allow')->whereHas('permission', fn ($q) => $q->where('key', 'crm.lead.view_assigned'))->get() as $o) {
            if ($covers($o)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Create a lead. Matching phone numbers inside the caller's scope (or hidden ones, as a count only) stop the request with 409
     * `possible_duplicate` unless `confirm_duplicate` is sent; `link_to` records the inquiry on that existing lead instead.
     */
    public function createLead(User $actor, array $in): array
    {
        $c = $this->company((string) ($in['company'] ?? ''));
        $b = $this->branch($c, $in['branch'] ?? null);
        $this->need('crm.lead.create', $c, $b->id);
        $name = $this->text($in['name'] ?? '', 160, true, 'Name');
        $phone = $this->phone($in['phone'] ?? '', true, 'Mobile number');
        $alt = $this->phone($in['alt_phone'] ?? '', false, 'Alternative phone number');
        $wa = $this->phone($in['whatsapp'] ?? '', false, 'WhatsApp number');
        $email = $this->text($in['email'] ?? '', 160);
        if ($email !== null && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuleViolation('invalid_email', 'Email is not valid.', 422);
        }
        $source = ! empty($in['source']) ? $this->activeSource($c, $in['source']) : $this->sourceByCanonical($c, 'unknown');
        $channel = $this->oneOf($in['channel'] ?? null, self::METHODS, 'invalid_channel', 'Contact channel');
        $priority = $this->oneOf($in['priority'] ?? null, CrmLead::PRIORITIES, 'invalid_priority', 'Priority', 'warm');
        $assignee = $this->assignee($c, $b, $in['assigned_to'] ?? null);
        if ($assignee) {
            $this->need('crm.lead.assign', $c, $b->id);
        }

        if (! empty($in['link_to'])) {
            $existing = $this->lead((string) $in['link_to']);
            if ($existing->company_id !== $c->id) {
                throw new RuleViolation('not_found', 'Lead not found.', 404);
            }
            $this->need('crm.lead.create', $c, $existing->branch_id);
            $this->assertOpen($existing);
            DB::transaction(function () use ($actor, $existing, $in) {
                $this->act($existing, 'duplicate_linked', $actor, $this->text($in['notes'] ?? '', 4000) ?: 'New inquiry linked to this lead.', false);
                $this->log('crm.lead.duplicate_linked', 'crm_lead', $existing->uuid, $existing->company_id, $existing->branch_id);
            });

            return ['lead' => $existing->refresh(), 'created' => false];
        }
        $dups = $this->duplicates($c, [$phone, $alt]);
        if (($dups['matches'] || $dups['hidden']) && empty($in['confirm_duplicate'])) {
            throw new RuleViolation('possible_duplicate', 'A lead with this phone number may already exist.', 409, ['matches' => $dups['matches'], 'hidden_matches' => $dups['hidden']]);
        }

        $lead = DB::transaction(function () use ($actor, $c, $b, $in, $name, $phone, $alt, $wa, $email, $source, $channel, $priority, $assignee, $dups) {
            $lead = new CrmLead(['company_id' => $c->id, 'branch_id' => $b->id, 'lead_no' => $this->nextNo($c), 'name' => $name, 'name_bn' => $this->text($in['name_bn'] ?? '', 160),
                'phone' => Phone::display($phone), 'phone_norm' => $phone, 'alt_phone' => $alt ? Phone::display($alt) : null, 'alt_phone_norm' => $alt, 'email' => $email,
                'whatsapp' => $wa ? Phone::display($wa) : null, 'area' => $this->text($in['area'] ?? '', 160), 'source_id' => $source->id, 'campaign_id' => $this->campaignId($c, $in['campaign'] ?? null), 'channel' => $channel, 'priority' => $priority,
                'status' => 'new', 'assigned_user_id' => $assignee?->id, 'responsible_user_id' => $assignee ? $actor->id : null, 'created_by' => $actor->id,
                'notes' => $this->text($in['notes'] ?? '', 4000), 'last_activity_at' => now()]);
            $lead->forceFill($this->applyInterest($lead, $c, $b, $in))->save();
            if (! empty($in['courses'])) {
                $this->extraCourses($lead, $c, $b, (array) $in['courses']);
            }
            $this->act($lead, 'created', $actor, 'Lead created.', false, ['source' => $source->name]);
            if ($assignee) {
                DB::table('crm_assignments')->insert(['lead_id' => $lead->id, 'company_id' => $c->id, 'from_user_id' => null, 'to_user_id' => $assignee->id, 'assigned_by' => $actor->id, 'note' => null, 'created_at' => now()]);
                $this->act($lead, 'assigned', $actor, 'Assigned to '.$assignee->name.'.', false, ['to' => $assignee->uuid]);
                if ($assignee->id !== $actor->id) {
                    app(CrmNotificationService::class)->push($assignee->id, $c->id, $lead->id, 'assigned', 'as:'.$lead->id.':'.now()->timestamp, ['lead' => $lead->uuid, 'lead_no' => $lead->lead_no, 'name' => $lead->name, 'by' => $actor->name]);
                }
            }
            DB::table('crm_status_history')->insert(['lead_id' => $lead->id, 'company_id' => $c->id, 'from_status' => null, 'to_status' => 'new', 'reason' => null, 'actor_user_id' => $actor->id, 'created_at' => now()]);
            if ($dups['matches'] || $dups['hidden']) {
                $this->act($lead, 'duplicate_resolved', $actor, 'Created as a separate lead after a duplicate warning.', false, ['visible' => count($dups['matches']), 'hidden' => $dups['hidden']]);
                $this->log('crm.lead.duplicate_confirmed', 'crm_lead', $lead->uuid, $c->id, $b->id, ['visible' => count($dups['matches']), 'hidden' => $dups['hidden']]);
            }
            $this->log('crm.lead.created', 'crm_lead', $lead->uuid, $c->id, $b->id, ['lead_no' => $lead->lead_no, 'source' => $source->code]);

            return $lead;
        });

        if (! empty($in['next_followup']) && is_array($in['next_followup'])) {
            $this->createFollowup($actor, $lead, $in['next_followup']);
        }

        return ['lead' => $lead->refresh(), 'created' => true];
    }

    /** Office visitor: a returning visitor is attached to the existing lead (source kept); a new one becomes a lead with a visit. */
    public function recordVisitor(User $actor, array $in): array
    {
        $c = $this->company((string) ($in['company'] ?? ''));
        $b = $this->branch($c, $in['branch'] ?? null);
        $this->need('crm.lead.create', $c, $b->id);
        $phone = $this->phone($in['phone'] ?? '', true, 'Mobile number');
        $at = ! empty($in['visited_at']) ? $this->toUtc($in['visited_at'], 'Visit time') : CarbonImmutable::now();
        if ($at->greaterThan(CarbonImmutable::now()->addMinutes(5))) {
            throw new RuleViolation('invalid_datetime', 'A visit cannot be in the future.', 422);
        }

        $lead = null;
        if (! empty($in['lead'])) {
            $lead = $this->lead((string) $in['lead']);
        } elseif (empty($in['new_lead'])) {
            $found = $this->duplicates($c, [$phone]);
            if (count($found['matches']) > 1) {
                throw new RuleViolation('choose_lead', 'More than one lead has this number. Choose the right one.', 409, ['matches' => $found['matches']]);
            }
            if (count($found['matches']) === 1) {
                $lead = $this->lead($found['matches'][0]['id']);
            }
        }

        $created = false;
        if (! $lead) {
            if (empty($in['source'])) {
                $in['source'] = $this->sourceByCanonical($c, 'office_visit')->uuid;
            }
            $r = $this->createLead($actor, array_merge($in, ['channel' => 'office_visit', 'confirm_duplicate' => true]));
            $lead = $r['lead'];
            $created = true;
        } elseif ($lead->company_id !== $c->id) {
            throw new RuleViolation('not_found', 'Lead not found.', 404);
        }
        $this->need('crm.lead.create', $c, $lead->branch_id);

        $visit = DB::transaction(function () use ($actor, $lead, $in, $at) {
            $visit = CrmVisit::query()->create(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'branch_id' => $lead->branch_id, 'visited_at' => $at,
                'purpose' => $this->text($in['purpose'] ?? '', 160), 'contact_person' => $this->text($in['contact_person'] ?? '', 120), 'notes' => $this->text($in['notes'] ?? '', 4000), 'recorded_by' => $actor->id]);
            $this->act($lead, 'visit', $actor, $visit->purpose ?: 'Office visit.', true, ['visit' => $visit->uuid, 'contact_person' => $visit->contact_person], $at);
            $this->log('crm.visit.recorded', 'crm_visit', $visit->uuid, $lead->company_id, $lead->branch_id, ['lead' => $lead->uuid]);

            return $visit;
        });

        return ['lead' => $lead->refresh(), 'visit' => $visit, 'created' => $created];
    }

    public function updateLead(User $actor, CrmLead $lead, array $in): CrmLead
    {
        $c = Company::query()->findOrFail($lead->company_id);
        $b = Branch::query()->findOrFail($lead->branch_id);
        $this->need('crm.lead.edit', $c, $b->id);
        $this->assertOpen($lead);
        $old = $lead->only(['name', 'phone', 'priority', 'source_id', 'course_id', 'channel']);
        $data = [];
        if (array_key_exists('name', $in)) {
            $data['name'] = $this->text($in['name'], 160, true, 'Name');
        }
        foreach (['name_bn' => 160, 'area' => 160, 'notes' => 4000] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $data[$k] = $this->text($in[$k], $max);
            }
        }
        if (array_key_exists('email', $in)) {
            $e = $this->text($in['email'], 160);
            if ($e !== null && ! filter_var($e, FILTER_VALIDATE_EMAIL)) {
                throw new RuleViolation('invalid_email', 'Email is not valid.', 422);
            }
            $data['email'] = $e;
        }
        if (array_key_exists('phone', $in)) {
            $n = $this->phone($in['phone'], true, 'Mobile number');
            $data += ['phone' => Phone::display($n), 'phone_norm' => $n];
        }
        foreach (['alt_phone' => 'alt_phone', 'whatsapp' => 'whatsapp'] as $k => $col) {
            if (array_key_exists($k, $in)) {
                $n = $this->phone($in[$k], false, ucfirst(str_replace('_', ' ', $k)));
                $data[$col] = $n ? Phone::display($n) : null;
                if ($k === 'alt_phone') {
                    $data['alt_phone_norm'] = $n;
                }
            }
        }
        if (array_key_exists('channel', $in)) {
            $data['channel'] = $this->oneOf($in['channel'], self::METHODS, 'invalid_channel', 'Contact channel');
        }
        if (array_key_exists('campaign', $in)) {
            $data['campaign_id'] = $this->campaignId($c, $in['campaign'] ?: null);
        }
        if (! empty($in['source']) && $in['source'] !== CrmSource::query()->whereKey($lead->source_id)->value('uuid')) {
            $data['source_id'] = $this->activeSource($c, $in['source'])->id;
        }
        if (array_key_exists('priority', $in) && $in['priority'] !== $lead->priority) {
            $data['priority'] = $this->oneOf($in['priority'], CrmLead::PRIORITIES, 'invalid_priority', 'Priority');
        }
        $interest = $this->applyInterest($lead, $c, $b, $in, $lead);

        return DB::transaction(function () use ($actor, $lead, $data, $interest, $old, $in, $c, $b) {
            $lead->forceFill($data + $interest)->save();
            if (array_key_exists('courses', $in)) {
                $this->extraCourses($lead, $c, $b, (array) $in['courses']);
            }
            if (isset($data['priority']) && $data['priority'] !== $old['priority']) {
                $this->act($lead, 'priority_changed', $actor, 'Priority '.$old['priority'].' to '.$data['priority'].'.', false, ['from' => $old['priority'], 'to' => $data['priority']]);
            }
            if (array_key_exists('course_id', $interest) && $interest['course_id'] !== $old['course_id']) {
                $this->act($lead, 'interest_changed', $actor, 'Course interest changed.');
            }
            $this->act($lead, 'edited', $actor, 'Lead details updated.');
            $this->log('crm.lead.updated', 'crm_lead', $lead->uuid, $lead->company_id, $lead->branch_id, ['changed' => array_keys($data + $interest)], $old);
            if (isset($data['source_id']) && $data['source_id'] !== $old['source_id']) {
                $this->log('crm.lead.source_changed', 'crm_lead', $lead->uuid, $lead->company_id, $lead->branch_id, ['source_id' => $data['source_id']], ['source_id' => $old['source_id']]);
            }

            return $lead->refresh();
        });
    }

    private function assertOpen(CrmLead $lead): void
    {
        if (in_array($lead->status, ['archived', 'enrolled'], true)) {
            throw new RuleViolation('lead_closed', 'This lead is '.$lead->status.' and cannot be changed.', 409);
        }
    }

    /**
     * Called by the admission form so the lead source reaches the CRM dashboards by itself. An existing lead (chosen, or found by the
     * same phone) is marked Enrolled; otherwise a lead is created from the chosen source and enrolled. Returns null when the CRM is off.
     */
    public function enrollFromAdmission(User $actor, Company $c, Branch $b, array $s): ?CrmLead
    {
        if (! $this->crmEnabled($c)) {
            return null;
        }
        $lead = null;
        if (! empty($s['lead'])) {
            $lead = $this->lead((string) $s['lead']);
            if ($lead->company_id !== $c->id) {
                throw new RuleViolation('not_found', 'Lead not found.', 404);
            }
        } else {
            $norm = Phone::normalize($s['phone'] ?? null);
            if ($norm) {
                $lead = $this->query->leads()->where('crm_leads.company_id', $c->id)->where(fn ($x) => $x->where('crm_leads.phone_norm', $norm)->orWhere('crm_leads.alt_phone_norm', $norm))
                    ->whereNotIn('crm_leads.status', ['archived', 'enrolled', 'lost'])->orderBy('crm_leads.id')->first();
            }
        }
        if (! $lead) {
            $made = $this->createLead($actor, ['company' => $c->uuid, 'branch' => $b->uuid, 'name' => $s['name'], 'phone' => $s['phone'], 'source' => $s['source'] ?? null, 'area' => $s['area'] ?? null,
                'course' => $s['course'] ?? null, 'confirm_duplicate' => true, 'notes' => 'Created from an admission.']);
            $lead = $made['lead'];
        }
        $this->need('crm.lead.edit', $c, $lead->branch_id);
        $this->assertOpen($lead);

        return DB::transaction(function () use ($actor, $lead, $s) {
            $from = $lead->status;
            $lead->forceFill(['status' => 'enrolled', 'conversion_ref' => $s['ref'], 'converted_at' => now()])->save();
            DB::table('crm_status_history')->insert(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'from_status' => $from, 'to_status' => 'enrolled', 'reason' => 'Admission', 'actor_user_id' => $actor->id, 'created_at' => now()]);
            $this->act($lead, 'enrolled', $actor, 'Admitted as a student ('.$s['code'].').', false, ['from' => $from, 'to' => 'enrolled']);
            $this->log('crm.lead.enrolled', 'crm_lead', $lead->uuid, $lead->company_id, $lead->branch_id, ['student' => $s['code']]);

            return $lead->refresh();
        });
    }

    /** Pipeline status (separate from priority). Enrolled needs a valid admission and is never set by hand. */
    public function setStatus(User $actor, CrmLead $lead, string $to, ?string $reason = null): CrmLead
    {
        $c = Company::query()->findOrFail($lead->company_id);
        $this->need('crm.lead.edit', $c, $lead->branch_id);
        $this->assertOpen($lead);
        if ($to === 'enrolled') {
            throw new RuleViolation('admission_required', 'A lead becomes Enrolled only through a valid admission (a later phase). Use Ready for Admission.', 422);
        }
        if (! in_array($to, CrmLead::MANUAL, true)) {
            throw new RuleViolation('invalid_status', 'This status cannot be set here.', 422);
        }
        if ($lead->status === 'lost') {
            throw new RuleViolation('lead_lost', 'Reopen a lost lead first.', 409);
        }
        if ($to === $lead->status) {
            return $lead;
        }
        if ($to === 'lost') {
            $reason = $this->text($reason, 255, true, 'Lost reason');
        }
        if ($to === 'admission_pending' && ! $lead->course_id) {
            throw new RuleViolation('course_required', 'Choose the course the lead wants before preparing admission.', 422);
        }

        return DB::transaction(function () use ($actor, $lead, $to, $reason) {
            $from = $lead->status;
            $lead->forceFill(['status' => $to, 'lost_reason' => $to === 'lost' ? $reason : $lead->lost_reason])->save();
            DB::table('crm_status_history')->insert(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'from_status' => $from, 'to_status' => $to, 'reason' => $reason, 'actor_user_id' => $actor->id, 'created_at' => now()]);
            $type = $to === 'lost' ? 'lost' : ($to === 'admission_pending' ? 'ready_for_admission' : 'status_changed');
            $this->act($lead, $type, $actor, $from.' to '.$to.($reason ? ': '.$reason : '.'), false, ['from' => $from, 'to' => $to]);
            if ($to === 'lost') {
                CrmFollowup::query()->where('lead_id', $lead->id)->where('status', 'scheduled')->update(['status' => 'cancelled', 'cancel_reason' => 'Lead marked lost', 'updated_at' => now()]);
            }
            $this->log('crm.lead.status_changed', 'crm_lead', $lead->uuid, $lead->company_id, $lead->branch_id, ['from' => $from, 'to' => $to]);

            return $lead->refresh();
        });
    }

    public function reopen(User $actor, CrmLead $lead, string $reason): CrmLead
    {
        $c = Company::query()->findOrFail($lead->company_id);
        $this->need('crm.lead.edit', $c, $lead->branch_id);
        if ($lead->status !== 'lost') {
            throw new RuleViolation('not_lost', 'Only a lost lead can be reopened.', 409);
        }
        $reason = $this->text($reason, 255, true, 'Reopen reason');

        return DB::transaction(function () use ($actor, $lead, $reason) {
            $lead->forceFill(['status' => 'contacted', 'lost_reason' => null])->save();
            DB::table('crm_status_history')->insert(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'from_status' => 'lost', 'to_status' => 'contacted', 'reason' => $reason, 'actor_user_id' => $actor->id, 'created_at' => now()]);
            $this->act($lead, 'reopened', $actor, $reason, false, ['from' => 'lost', 'to' => 'contacted']);
            $this->log('crm.lead.reopened', 'crm_lead', $lead->uuid, $lead->company_id, $lead->branch_id, ['reason' => $reason]);

            return $lead->refresh();
        });
    }

    public function archive(User $actor, CrmLead $lead): CrmLead
    {
        $c = Company::query()->findOrFail($lead->company_id);
        $this->need('crm.lead.archive', $c, $lead->branch_id);
        if ($lead->status === 'archived') {
            return $lead;
        }
        if ($lead->status === 'enrolled') {
            throw new RuleViolation('lead_closed', 'An enrolled lead is kept as it is.', 409);
        }

        return DB::transaction(function () use ($actor, $lead) {
            $lead->forceFill(['archived_from' => $lead->status, 'status' => 'archived'])->save();
            CrmFollowup::query()->where('lead_id', $lead->id)->where('status', 'scheduled')->update(['status' => 'cancelled', 'cancel_reason' => 'Lead archived', 'updated_at' => now()]);
            DB::table('crm_status_history')->insert(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'from_status' => $lead->archived_from, 'to_status' => 'archived', 'reason' => null, 'actor_user_id' => $actor->id, 'created_at' => now()]);
            $this->act($lead, 'archived', $actor, 'Lead archived.');
            $this->log('crm.lead.archived', 'crm_lead', $lead->uuid, $lead->company_id, $lead->branch_id);

            return $lead->refresh();
        });
    }

    public function restore(User $actor, CrmLead $lead): CrmLead
    {
        $c = Company::query()->findOrFail($lead->company_id);
        $this->need('crm.lead.archive', $c, $lead->branch_id);
        if ($lead->status !== 'archived') {
            return $lead;
        }

        return DB::transaction(function () use ($actor, $lead) {
            $to = $lead->archived_from && $lead->archived_from !== 'archived' ? $lead->archived_from : 'new';
            $lead->forceFill(['status' => $to, 'archived_from' => null])->save();
            DB::table('crm_status_history')->insert(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'from_status' => 'archived', 'to_status' => $to, 'reason' => null, 'actor_user_id' => $actor->id, 'created_at' => now()]);
            $this->act($lead, 'restored', $actor, 'Lead restored.');
            $this->log('crm.lead.restored', 'crm_lead', $lead->uuid, $lead->company_id, $lead->branch_id);

            return $lead->refresh();
        });
    }

    // ---------------------------------------------------------------- assignment

    public function assign(User $actor, CrmLead $lead, ?string $userUuid, ?string $note = null): CrmLead
    {
        $c = Company::query()->findOrFail($lead->company_id);
        $b = Branch::query()->findOrFail($lead->branch_id);
        $this->need('crm.lead.assign', $c, $b->id);
        $this->assertOpen($lead);
        $to = $this->assignee($c, $b, $userUuid);
        if (! $to) {
            throw new RuleViolation('invalid_assignee', 'Choose the staff member.', 422);
        }
        if ($lead->assigned_user_id === $to->id) {
            return $lead;
        }

        return DB::transaction(function () use ($actor, $lead, $to, $note, $c) {
            $from = $lead->assigned_user_id;
            $lead->forceFill(['assigned_user_id' => $to->id, 'responsible_user_id' => $actor->id])->save();
            DB::table('crm_assignments')->insert(['lead_id' => $lead->id, 'company_id' => $c->id, 'from_user_id' => $from, 'to_user_id' => $to->id, 'assigned_by' => $actor->id, 'note' => $this->text($note, 255), 'created_at' => now()]);
            $this->act($lead, $from ? 'reassigned' : 'assigned', $actor, ($from ? 'Reassigned' : 'Assigned').' to '.$to->name.'.', false, ['from' => $from ? User::query()->whereKey($from)->value('uuid') : null, 'to' => $to->uuid]);
            // Open follow-ups follow the new owner; completed ones and history stay with whoever did them.
            CrmFollowup::query()->where('lead_id', $lead->id)->where('status', 'scheduled')->update(['assigned_user_id' => $to->id, 'updated_at' => now()]);
            $this->log('crm.lead.'.($from ? 'reassigned' : 'assigned'), 'crm_lead', $lead->uuid, $lead->company_id, $lead->branch_id, ['to' => $to->uuid], $from ? ['from' => $from] : []);
            if ($to->id !== $actor->id) {
                app(CrmNotificationService::class)->push($to->id, $c->id, $lead->id, 'assigned', 'as:'.$lead->id.':'.now()->timestamp, ['lead' => $lead->uuid, 'lead_no' => $lead->lead_no, 'name' => $lead->name, 'by' => $actor->name]);
            }

            return $lead->refresh();
        });
    }

    // ---------------------------------------------------------------- timeline

    /** A staff-recorded note or communication. A recorded call is a record of what the staff member reports, not proof of delivery. */
    public function recordActivity(User $actor, CrmLead $lead, array $in): CrmActivity
    {
        $c = Company::query()->findOrFail($lead->company_id);
        $this->need('crm.lead.edit', $c, $lead->branch_id);
        $this->assertOpen($lead);
        $type = $this->oneOf($in['type'] ?? 'note', ['note', 'call', 'whatsapp', 'messenger'], 'invalid_type', 'Activity type');
        $text = $this->text($in['text'] ?? '', 4000, true, 'The note');
        $kind = $in['kind'] ?? $type;
        $at = ! empty($in['occurred_at']) ? $this->toUtc($in['occurred_at'], 'Time') : CarbonImmutable::now();
        if ($at->greaterThan(CarbonImmutable::now()->addMinutes(5))) {
            throw new RuleViolation('invalid_datetime', 'The time cannot be in the future.', 422);
        }

        return DB::transaction(function () use ($actor, $lead, $type, $text, $kind, $at) {
            $comm = $type !== 'note';
            $a = $this->act($lead, $kind === 'duplicate_linked' ? 'duplicate_linked' : $type, $actor, $text, $comm, [], $at);
            if ($comm && $lead->status === 'new') {
                $lead->forceFill(['status' => 'contacted'])->save();
                DB::table('crm_status_history')->insert(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'from_status' => 'new', 'to_status' => 'contacted', 'reason' => 'First contact recorded', 'actor_user_id' => $actor->id, 'created_at' => now()]);
            }
            $this->log('crm.lead.activity_recorded', 'crm_lead', $lead->uuid, $lead->company_id, $lead->branch_id, ['type' => $type]);

            return $a;
        });
    }

    // ---------------------------------------------------------------- follow-ups

    public function createFollowup(User $actor, CrmLead $lead, array $in, ?CrmFollowup $from = null): CrmFollowup
    {
        $c = Company::query()->findOrFail($lead->company_id);
        $this->need('crm.followup.manage', $c, $lead->branch_id);
        $this->assertOpen($lead);
        if ($lead->status === 'lost') {
            throw new RuleViolation('lead_lost', 'Reopen the lead before scheduling a follow-up.', 409);
        }
        $due = $this->toUtc($in['due'] ?? '', 'Follow-up time');
        if ($due->lessThan(CarbonImmutable::now()->subMinute())) {
            throw new RuleViolation('invalid_due', 'A follow-up must be scheduled in the future.', 422);
        }
        $method = $this->oneOf($in['method'] ?? null, self::METHODS, 'invalid_method', 'Contact method', 'phone');
        $priority = $this->oneOf($in['priority'] ?? null, CrmLead::PRIORITIES, 'invalid_priority', 'Priority', $lead->priority);
        $b = Branch::query()->findOrFail($lead->branch_id);
        $assignee = ! empty($in['assigned_to']) ? $this->assignee($c, $b, $in['assigned_to']) : null;
        $assigneeId = $assignee?->id ?? $from?->assigned_user_id ?? $lead->assigned_user_id ?? $actor->id;

        return DB::transaction(function () use ($actor, $lead, $in, $due, $method, $priority, $assigneeId, $from) {
            $f = CrmFollowup::query()->create(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'branch_id' => $lead->branch_id, 'assigned_user_id' => $assigneeId, 'due_at' => $due,
                'method' => $method, 'purpose' => $this->text($in['purpose'] ?? '', 160), 'priority' => $priority, 'notes' => $this->text($in['notes'] ?? '', 2000),
                'expected_next_action' => $this->text($in['expected_next_action'] ?? '', 255), 'status' => 'scheduled', 'rescheduled_from_id' => $from?->id, 'created_by' => $actor->id]);
            $this->act($lead, $from ? 'followup_rescheduled' : 'followup_scheduled', $actor, ($from ? 'Rescheduled to ' : 'Scheduled for ').$due->setTimezone(self::TZ)->format('Y-m-d H:i').' via '.$method.'.', false, ['followup' => $f->uuid]);
            $this->log('crm.followup.'.($from ? 'rescheduled' : 'scheduled'), 'crm_followup', $f->uuid, $lead->company_id, $lead->branch_id, ['lead' => $lead->uuid, 'due' => $due->toIso8601String()]);

            return $f;
        });
    }

    public function followup(string $uuid): CrmFollowup
    {
        $f = CrmFollowup::query()->where('uuid', $uuid)->first();
        if (! $f) {
            throw new RuleViolation('not_found', 'Follow-up not found.', 404);
        }
        $this->lead($this->query->leadUuid($f->lead_id)); // own-record rule applies through the lead

        return $f;
    }

    public function completeFollowup(User $actor, CrmFollowup $f, array $in): CrmFollowup
    {
        $c = Company::query()->findOrFail($f->company_id);
        $this->need('crm.followup.manage', $c, $f->branch_id);
        if ($f->status !== 'scheduled') {
            throw new RuleViolation('followup_closed', 'This follow-up is already '.$f->status.'.', 409);
        }
        $lead = CrmLead::query()->findOrFail($f->lead_id);
        $outcome = $this->text($in['outcome'] ?? '', 2000);

        return DB::transaction(function () use ($actor, $f, $lead, $outcome, $in) {
            $f->forceFill(['status' => 'completed', 'completed_at' => now(), 'completed_by' => $actor->id, 'outcome' => $outcome])->save();
            $this->act($lead, 'followup_completed', $actor, $outcome ?: 'Follow-up completed.', true, ['followup' => $f->uuid, 'method' => $f->method]);
            if ($lead->status === 'new') {
                $lead->forceFill(['status' => 'contacted'])->save();
                DB::table('crm_status_history')->insert(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'from_status' => 'new', 'to_status' => 'contacted', 'reason' => 'Follow-up completed', 'actor_user_id' => $actor->id, 'created_at' => now()]);
            }
            $this->log('crm.followup.completed', 'crm_followup', $f->uuid, $f->company_id, $f->branch_id, ['lead' => $lead->uuid]);
            if (! empty($in['next']) && is_array($in['next'])) {
                $this->createFollowup($actor, $lead->refresh(), $in['next']);
            }

            return $f->refresh();
        });
    }

    /** History is preserved: the old row becomes `rescheduled` and a new linked row is created. */
    public function rescheduleFollowup(User $actor, CrmFollowup $f, array $in): CrmFollowup
    {
        $c = Company::query()->findOrFail($f->company_id);
        $this->need('crm.followup.manage', $c, $f->branch_id);
        if ($f->status !== 'scheduled') {
            throw new RuleViolation('followup_closed', 'This follow-up is already '.$f->status.'.', 409);
        }
        $lead = CrmLead::query()->findOrFail($f->lead_id);

        return DB::transaction(function () use ($actor, $f, $lead, $in) {
            $new = $this->createFollowup($actor, $lead, $in + ['method' => $f->method, 'purpose' => $f->purpose, 'priority' => $f->priority, 'notes' => $f->notes], $f);
            $f->forceFill(['status' => 'rescheduled', 'cancel_reason' => $this->text($in['reason'] ?? '', 255)])->save();

            return $new;
        });
    }

    public function cancelFollowup(User $actor, CrmFollowup $f, string $reason): CrmFollowup
    {
        $c = Company::query()->findOrFail($f->company_id);
        $this->need('crm.followup.manage', $c, $f->branch_id);
        if ($f->status !== 'scheduled') {
            throw new RuleViolation('followup_closed', 'This follow-up is already '.$f->status.'.', 409);
        }
        $reason = $this->text($reason, 255, true, 'Cancel reason');
        $lead = CrmLead::query()->findOrFail($f->lead_id);

        return DB::transaction(function () use ($actor, $f, $lead, $reason) {
            $f->forceFill(['status' => 'cancelled', 'cancel_reason' => $reason])->save();
            $this->act($lead, 'followup_cancelled', $actor, $reason, false, ['followup' => $f->uuid]);
            $this->log('crm.followup.cancelled', 'crm_followup', $f->uuid, $f->company_id, $f->branch_id, ['reason' => $reason]);

            return $f->refresh();
        });
    }
}
