<?php

namespace App\Services\SimpleAccounts;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\SimpleAccount;
use App\Models\SimpleAttachment;
use App\Models\SimpleCategory;
use App\Models\SimpleEntry;
use App\Models\SimplePayment;
use App\Models\SimpleRecurring;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SettingsResolver;
use App\Support\Access\AccessService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Phase 05: manager-friendly income and expense records on top of the simple accounts.
 * Lifecycle (status): draft -> active (recorded) | pending_approval -> active | rejected; draft/pending -> cancelled; active -> void.
 * Only `active` rows count in totals. Expenses above the effective limit never reach `active` without an explicit approval.
 */
class FinanceService
{
    public const INCOME_NATURES = ['earned', 'customer_advance', 'client_funds', 'government_fees'];
    public const METHODS = ['cash', 'bank', 'bkash', 'nagad', 'rocket', 'other'];
    public const FREQUENCIES = ['weekly', 'monthly', 'quarterly', 'yearly'];
    public const MIME = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    public function __construct(private AccessService $access, private AuditLogger $audit, private SettingsResolver $settings) {}

    // ---------------------------------------------------------------- helpers

    private function today(): string
    {
        return CarbonImmutable::now('Asia/Dhaka')->toDateString();
    }

    private function money(string $label, ?string $value, bool $allowZero = false): int
    {
        try {
            $m = Money::parse($value);
        } catch (InvalidArgumentException) {
            throw new RuleViolation('invalid_amount', "$label is not a valid amount.", 422);
        }
        if ($m <= 0 && ! $allowZero) {
            throw new RuleViolation('invalid_amount', "$label must be more than zero.", 422);
        }

        return $m;
    }

    private function checkDate(string $d): void
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new RuleViolation('invalid_date', 'Date must be YYYY-MM-DD.', 422);
        }
        if ($d > $this->today()) {
            throw new RuleViolation('future_date', 'The date cannot be in the future.', 422);
        }
    }

    private function company(string $uuid): Company
    {
        $c = Company::query()->where('uuid', $uuid)->where('status', '!=', 'archived')->first();
        if (! $c) {
            throw new RuleViolation('invalid_company', 'Company not found.', 422);
        }

        return $c;
    }

    private function branch(Company $c, ?string $uuid): ?Branch
    {
        if (! $uuid) {
            return null;
        }
        $b = Branch::query()->where('uuid', $uuid)->where('company_id', $c->id)->where('status', '!=', 'archived')->first();
        if (! $b) {
            throw new RuleViolation('invalid_branch', 'Branch not found for this company.', 422);
        }

        return $b;
    }

    private function history(SimpleEntry $e, ?string $from, string $to, ?User $actor, ?string $note = null): void
    {
        DB::table('simple_status_history')->insert(['simple_entry_id' => $e->id, 'from_status' => $from, 'to_status' => $to, 'note' => $note, 'actor_id' => $actor?->id, 'created_at' => now()]);
    }

    private function audit(string $action, SimpleEntry $e, array $new = [], array $old = []): void
    {
        $this->audit->record($action, ['company_id' => $e->company_id, 'branch_id' => $e->branch_id, 'subject_type' => 'simple_entry', 'subject_id' => $e->uuid, 'new' => $new + ['txn_no' => $e->txn_no], 'old' => $old ?: null]);
    }

    private function nextNo(int $companyId, string $kind): string
    {
        $prefix = $kind === 'income' ? 'INC' : 'EXP';
        $year = (int) CarbonImmutable::now('Asia/Dhaka')->format('Y');
        DB::table('simple_sequences')->insertOrIgnore(['company_id' => $companyId, 'prefix' => $prefix, 'year' => $year, 'last_no' => 0]);
        $row = DB::table('simple_sequences')->where(['company_id' => $companyId, 'prefix' => $prefix, 'year' => $year])->lockForUpdate()->first();
        $n = $row->last_no + 1;
        DB::table('simple_sequences')->where('id', $row->id)->update(['last_no' => $n]);

        return sprintf('%s-%s-%06d', $prefix, substr((string) $year, 2), $n);
    }

    // ------------------------------------------------------------ categories

    public function saveCategory(User $actor, array $in, ?SimpleCategory $cat = null): SimpleCategory
    {
        $company = $cat ? Company::query()->findOrFail($cat->company_id) : $this->company($in['company']);
        if (! $this->access->can('simple.category.manage', $company->id)) {
            throw new RuleViolation('forbidden', 'You cannot manage categories for this company.', 403);
        }
        $kind = $cat?->kind ?? ($in['kind'] ?? '');
        if (! in_array($kind, ['income', 'expense'], true)) {
            throw new RuleViolation('invalid_kind', 'Kind must be income or expense.', 422);
        }
        $name = trim((string) ($in['name'] ?? $cat?->name ?? ''));
        if ($name === '') {
            throw new RuleViolation('name_required', 'Name is required.', 422);
        }
        $parentId = $cat?->parent_id;
        if (array_key_exists('parent', $in)) {
            $parentId = null;
            if ($in['parent']) {
                $p = SimpleCategory::query()->where('uuid', $in['parent'])->where('company_id', $company->id)->where('kind', $kind)->first();
                if (! $p) {
                    throw new RuleViolation('invalid_parent', 'Parent category not found.', 422);
                }
                if ($cat && ($p->id === $cat->id || SimpleCategory::query()->where('parent_id', $cat->id)->exists())) {
                    throw new RuleViolation('category_cycle', 'A category cannot be placed under itself or its own sub-category.', 422);
                }
                if ($p->parent_id !== null) {
                    throw new RuleViolation('category_depth', 'Only one level of sub-categories is supported.', 422);
                }
                $parentId = $p->id;
            }
        }
        $branchId = $cat?->branch_id;
        if (array_key_exists('branch', $in)) {
            $branchId = $this->branch($company, $in['branch'] ?: null)?->id;
        }
        $dup = SimpleCategory::query()->where(['company_id' => $company->id, 'kind' => $kind, 'parent_id' => $parentId, 'name' => $name])->when($cat, fn ($q) => $q->where('id', '!=', $cat->id))->exists();
        if ($dup) {
            throw new RuleViolation('category_exists', 'A category with this name already exists.', 422);
        }
        $status = $in['status'] ?? $cat?->status ?? 'active';
        if (! in_array($status, ['active', 'archived'], true)) {
            throw new RuleViolation('invalid_status', 'Status must be active or archived.', 422);
        }
        $data = ['company_id' => $company->id, 'branch_id' => $branchId, 'kind' => $kind, 'parent_id' => $parentId, 'name' => $name,
            'name_bn' => array_key_exists('name_bn', $in) ? ($in['name_bn'] ?: null) : $cat?->name_bn,
            'description' => array_key_exists('description', $in) ? ($in['description'] ?: null) : $cat?->description,
            'reporting_group' => array_key_exists('reporting_group', $in) ? ($in['reporting_group'] ?: null) : $cat?->reporting_group,
            'source_module' => array_key_exists('source_module', $in) ? ($in['source_module'] ?: null) : $cat?->source_module,
            'sort_order' => (int) ($in['sort_order'] ?? $cat?->sort_order ?? 0), 'status' => $status];

        return DB::transaction(function () use ($actor, $cat, $data, $company) {
            if ($cat) {
                $old = $cat->only(['name', 'name_bn', 'status', 'parent_id']);
                $cat->forceFill($data)->save();
                $this->audit->record('finance.category.updated', ['company_id' => $company->id, 'subject_type' => 'simple_category', 'subject_id' => $cat->uuid, 'old' => $old, 'new' => $cat->only(['name', 'name_bn', 'status', 'parent_id'])]);

                return $cat;
            }
            $c = SimpleCategory::query()->create($data + ['created_by' => $actor->id]);
            $this->audit->record('finance.category.created', ['company_id' => $company->id, 'subject_type' => 'simple_category', 'subject_id' => $c->uuid, 'new' => ['name' => $c->name, 'kind' => $c->kind]]);

            return $c;
        });
    }

    // -------------------------------------------------------------- accounts

    public function saveAccount(User $actor, array $in, ?SimpleAccount $acc = null): SimpleAccount
    {
        $company = $acc ? Company::query()->findOrFail($acc->company_id) : $this->company($in['company']);
        if (! $this->access->can('simple.account.manage', $company->id)) {
            throw new RuleViolation('forbidden', 'You cannot manage accounts for this company.', 403);
        }
        $type = $in['type'] ?? $acc?->type;
        if (! in_array($type, SimpleAccount::TYPES, true)) {
            throw new RuleViolation('invalid_type', 'Unsupported account type.', 422);
        }
        $name = trim((string) ($in['name'] ?? $acc?->name ?? ''));
        if ($name === '') {
            throw new RuleViolation('name_required', 'Name is required.', 422);
        }
        if (SimpleAccount::query()->where(['company_id' => $company->id, 'name' => $name])->when($acc, fn ($q) => $q->where('id', '!=', $acc->id))->exists()) {
            throw new RuleViolation('account_exists', 'An account with this name already exists.', 422);
        }
        $branchId = $acc?->branch_id;
        if (array_key_exists('branch', $in)) {
            $branchId = $this->branch($company, $in['branch'] ?: null)?->id;
        }
        $opening = $acc?->opening_minor ?? 0;
        if (array_key_exists('opening', $in) && $in['opening'] !== null && $in['opening'] !== '') {
            $new = $this->money('Opening balance', $in['opening'], true);
            if ($acc && $new !== $opening && $this->used($acc)) {
                throw new RuleViolation('opening_locked', 'The opening balance cannot change after the account has been used.', 409);
            }
            $opening = $new;
        }
        $status = $in['status'] ?? $acc?->status ?? 'active';
        if (! in_array($status, ['active', 'archived'], true)) {
            throw new RuleViolation('invalid_status', 'Status must be active or archived.', 422);
        }
        $data = ['company_id' => $company->id, 'branch_id' => $branchId, 'name' => $name, 'name_bn' => array_key_exists('name_bn', $in) ? ($in['name_bn'] ?: null) : $acc?->name_bn, 'type' => $type, 'opening_minor' => $opening, 'status' => $status, 'currency' => $company->functional_currency ?: 'BDT'];

        return DB::transaction(function () use ($actor, $acc, $data, $company) {
            if ($acc) {
                $acc->forceFill($data)->save();
                $this->audit->record('finance.account.updated', ['company_id' => $company->id, 'subject_type' => 'simple_account', 'subject_id' => $acc->uuid, 'new' => ['name' => $acc->name, 'status' => $acc->status]]);

                return $acc;
            }
            $a = SimpleAccount::query()->create($data + ['created_by' => $actor->id]);
            $this->audit->record('finance.account.created', ['company_id' => $company->id, 'subject_type' => 'simple_account', 'subject_id' => $a->uuid, 'new' => ['name' => $a->name, 'type' => $a->type]]);

            return $a;
        });
    }

    private function used(SimpleAccount $a): bool
    {
        return SimpleEntry::query()->where('account_id', $a->id)->exists() || SimplePayment::query()->where('account_id', $a->id)->exists();
    }

    /** An account the user may post to for this company/branch. */
    private function usableAccount(?string $uuid, Company $c, ?Branch $b): SimpleAccount
    {
        $a = $uuid ? SimpleAccount::query()->where('uuid', $uuid)->where('company_id', $c->id)->first() : null;
        if (! $a || $a->status !== 'active' || ($a->branch_id !== null && $a->branch_id !== $b?->id) || $a->currency !== ($c->functional_currency ?: 'BDT')) {
            throw new RuleViolation('invalid_account', 'Choose a valid payment account for this company and branch.', 422);
        }

        return $a;
    }

    private function usableCategory(?string $uuid, Company $c, ?Branch $b, string $kind, bool $required): ?SimpleCategory
    {
        if (! $uuid) {
            if ($required) {
                throw new RuleViolation('category_required', 'Choose a category.', 422);
            }

            return null;
        }
        $cat = SimpleCategory::query()->where('uuid', $uuid)->where('company_id', $c->id)->where('kind', $kind)->first();
        if (! $cat || $cat->status !== 'active' || ($cat->branch_id !== null && $cat->branch_id !== $b?->id)) {
            throw new RuleViolation('invalid_category', 'This category is not available.', 422);
        }

        return $cat;
    }

    // --------------------------------------------------------------- entries

    /** Effective manager limit (global -> company -> branch -> manager). */
    public function limitFor(User $actor, Company $c, ?Branch $b): array
    {
        return $this->settings->managerLimit($actor, $c, $b);
    }

    /**
     * Create an income or expense record. `action` = draft | submit (default submit).
     * Returns the entry; `$duplicate` is set when the idempotency key already produced one.
     */
    public function record(User $actor, array $in, ?bool &$duplicate = null): SimpleEntry
    {
        $duplicate = false;
        $company = $this->company($in['company']);
        $branch = $this->branch($company, $in['branch'] ?? null);
        if (! $branch && ! $this->access->can('simple.entry.record', $company->id)) {
            throw new RuleViolation('branch_required', 'Choose one of your branches.', 422);
        }
        if (! $this->access->can('simple.entry.record', $company->id, $branch?->id)) {
            throw new RuleViolation('forbidden', 'You cannot record entries for this company.', 403);
        }
        $key = ($in['idempotency_key'] ?? null) ?: null;
        if ($key) {
            $existing = SimpleEntry::query()->where(['company_id' => $company->id, 'idempotency_key' => $key])->first();
            if ($existing) {
                $duplicate = true;

                return $existing->load(['company', 'branch']);
            }
        }
        $kind = $in['kind'] ?? '';
        if (! in_array($kind, ['income', 'expense'], true)) {
            throw new RuleViolation('invalid_kind', 'Kind must be income or expense.', 422);
        }
        $this->checkDate($in['entry_date']);
        $amount = $this->money('Amount', $in['amount']);
        $nature = $in['nature'] ?? ($kind === 'income' ? 'earned' : 'expense');
        if ($kind === 'income' && ! in_array($nature, self::INCOME_NATURES, true)) {
            throw new RuleViolation('unsupported_nature', 'This receipt type is not supported here.', 422);
        }
        if ($kind === 'expense' && $nature !== 'expense') {
            throw new RuleViolation('unsupported_nature', 'Only ordinary expenses can be recorded here. Asset purchases, advances, withdrawals and transfers have their own workflows.', 422);
        }
        $legacy = ! isset($in['category_id']) && ! isset($in['account_id']);
        $category = $this->usableCategory($in['category_id'] ?? null, $company, $branch, $kind, ! $legacy);
        $sub = $this->usableCategory($in['subcategory_id'] ?? null, $company, $branch, $kind, false);
        if ($sub && (! $category || $sub->parent_id !== $category->id)) {
            throw new RuleViolation('invalid_category', 'The sub-category does not belong to the chosen category.', 422);
        }
        $account = ($in['account_id'] ?? null) || ! $legacy ? $this->usableAccount($in['account_id'] ?? null, $company, $branch) : null;
        $method = $in['payment_method'] ?? null;
        if ($method !== null && ! in_array($method, self::METHODS, true)) {
            throw new RuleViolation('invalid_method', 'Unsupported payment method.', 422);
        }
        $received = 0;
        if ($kind === 'income') {
            $received = $nature !== 'earned' ? $amount : (array_key_exists('received', $in) && $in['received'] !== null && $in['received'] !== '' ? $this->money('Received', $in['received'], true) : $amount);
            if ($received > $amount) {
                throw new RuleViolation('over_received', 'Received cannot be more than the amount.', 422);
            }
            if ($received > 0 && ! $account && ! $legacy) {
                throw new RuleViolation('invalid_account', 'Choose the account that received the money.', 422);
            }
        }
        $action = ($in['action'] ?? 'submit') === 'draft' ? 'draft' : 'submit';

        try {
            return DB::transaction(function () use ($actor, $company, $branch, $in, $kind, $amount, $nature, $category, $sub, $account, $method, $received, $action, $key) {
                $entry = SimpleEntry::query()->create([
                    'company_id' => $company->id, 'branch_id' => $branch?->id, 'kind' => $kind, 'entry_date' => $in['entry_date'],
                    'category' => $sub?->name ?? $category?->name ?? (($in['category'] ?? null) ?: null), 'category_id' => $category?->id, 'subcategory_id' => $sub?->id,
                    'party' => ($in['party'] ?? null) ?: null, 'description' => ($in['description'] ?? null) ?: null, 'reference' => ($in['reference'] ?? null) ?: null,
                    'amount_minor' => $amount, 'nature' => $nature, 'account_id' => $account?->id, 'payment_method' => $method,
                    'idempotency_key' => $key, 'corrects_id' => $in['corrects_id'] ?? null, 'recurring_id' => $in['recurring_id'] ?? null, 'recurring_due' => $in['recurring_due'] ?? null,
                    'status' => 'draft', 'txn_no' => $this->nextNo($company->id, $kind), 'created_by' => $actor->id,
                ]);
                $this->history($entry, null, 'draft', $actor);
                $this->audit($kind === 'income' ? 'finance.income.draft_created' : 'finance.expense.draft_created', $entry, ['amount' => Money::format($amount)]);
                if ($action === 'submit') {
                    $this->submitLocked($actor, $entry, $received);
                } elseif ($received > 0) {
                    DB::table('simple_entries')->where('id', $entry->id)->update(['policy_snapshot' => json_encode(['received_minor' => $received])]);
                }

                return $entry->refresh()->load(['company', 'branch']);
            });
        } catch (QueryException $e) {
            if ($key && SimpleEntry::query()->where(['company_id' => $company->id, 'idempotency_key' => $key])->exists()) {
                $duplicate = true;

                return SimpleEntry::query()->where(['company_id' => $company->id, 'idempotency_key' => $key])->first()->load(['company', 'branch']);
            }
            throw $e;
        }
    }

    /** Edit a draft. Posted, pending and rejected records are never edited in place. */
    public function updateDraft(User $actor, SimpleEntry $e, array $in): SimpleEntry
    {
        if (! $this->access->can('simple.entry.record', $e->company_id, $e->branch_id)) {
            throw new RuleViolation('forbidden', 'You cannot change this entry.', 403);
        }
        if ($e->status !== 'draft') {
            throw new RuleViolation('not_draft', 'Only drafts can be edited. Use cancel or correct for recorded entries.', 409);
        }
        $keep = ['company' => $e->company->uuid, 'branch' => $e->branch?->uuid, 'kind' => $e->kind, 'entry_date' => $e->entry_date->toDateString(), 'amount' => Money::format((int) $e->amount_minor),
            'category_id' => $e->category_id ? SimpleCategory::query()->find($e->category_id)?->uuid : null, 'subcategory_id' => $e->subcategory_id ? SimpleCategory::query()->find($e->subcategory_id)?->uuid : null,
            'account_id' => $e->account_id ? SimpleAccount::query()->find($e->account_id)?->uuid : null, 'nature' => $e->nature, 'payment_method' => $e->payment_method, 'party' => $e->party, 'description' => $e->description, 'reference' => $e->reference,
            'received' => isset($e->policy_snapshot['received_minor']) && ! array_key_exists('amount', $in) ? Money::format((int) $e->policy_snapshot['received_minor']) : null];
        $merged = array_merge($keep, array_intersect_key($in, array_flip(['entry_date', 'amount', 'category_id', 'subcategory_id', 'account_id', 'nature', 'payment_method', 'party', 'description', 'reference', 'received', 'branch'])));
        // Validate the merged data through the same rules by building a throw-away record in a rolled-back transaction.
        return DB::transaction(function () use ($actor, $e, $merged) {
            $company = $this->company($merged['company']);
            $branch = $this->branch($company, $merged['branch'] ?? null);
            if ($branch?->id !== $e->branch_id && ! $this->access->can('simple.entry.record', $company->id, $branch?->id)) {
                throw new RuleViolation('forbidden', 'You cannot record entries for this branch.', 403);
            }
            $this->checkDate($merged['entry_date']);
            $amount = $this->money('Amount', $merged['amount']);
            $kind = $e->kind;
            $nature = $merged['nature'] ?? ($kind === 'income' ? 'earned' : 'expense');
            if (($kind === 'income' && ! in_array($nature, self::INCOME_NATURES, true)) || ($kind === 'expense' && $nature !== 'expense')) {
                throw new RuleViolation('unsupported_nature', 'This type is not supported here.', 422);
            }
            $category = $this->usableCategory($merged['category_id'] ?? null, $company, $branch, $kind, true);
            $sub = $this->usableCategory($merged['subcategory_id'] ?? null, $company, $branch, $kind, false);
            if ($sub && $sub->parent_id !== $category->id) {
                throw new RuleViolation('invalid_category', 'The sub-category does not belong to the chosen category.', 422);
            }
            $account = $this->usableAccount($merged['account_id'] ?? null, $company, $branch);
            $received = 0;
            if ($kind === 'income') {
                $received = $nature !== 'earned' ? $amount : (($merged['received'] ?? '') !== '' && $merged['received'] !== null ? $this->money('Received', $merged['received'], true) : $amount);
                if ($received > $amount) {
                    throw new RuleViolation('over_received', 'Received cannot be more than the amount.', 422);
                }
            }
            $e->forceFill(['branch_id' => $branch?->id, 'entry_date' => $merged['entry_date'], 'amount_minor' => $amount, 'nature' => $nature, 'category_id' => $category->id, 'subcategory_id' => $sub?->id,
                'category' => $sub?->name ?? $category->name, 'account_id' => $account->id, 'payment_method' => $merged['payment_method'] ?: null, 'party' => $merged['party'] ?: null,
                'description' => $merged['description'] ?: null, 'reference' => $merged['reference'] ?: null, 'policy_snapshot' => $kind === 'income' ? ['received_minor' => $received] : null])->save();
            $this->audit('finance.entry.draft_updated', $e, ['amount' => Money::format($amount)]);

            return $e->refresh()->load(['company', 'branch']);
        });
    }

    public function submit(User $actor, SimpleEntry $e): SimpleEntry
    {
        if (! $this->access->can('simple.entry.record', $e->company_id, $e->branch_id)) {
            throw new RuleViolation('forbidden', 'You cannot submit this entry.', 403);
        }

        return DB::transaction(function () use ($actor, $e) {
            $locked = SimpleEntry::query()->lockForUpdate()->findOrFail($e->id);
            if ($locked->status !== 'draft') {
                throw new RuleViolation('not_draft', 'Only drafts can be submitted.', 409);
            }
            $this->submitLocked($actor, $locked, (int) ($locked->policy_snapshot['received_minor'] ?? 0));

            return $locked->refresh()->load(['company', 'branch']);
        });
    }

    /** Moves a locked draft to active, or to pending_approval when the expense gate says so. */
    private function submitLocked(User $actor, SimpleEntry $e, int $received): void
    {
        $company = Company::query()->findOrFail($e->company_id);
        $branch = $e->branch_id ? Branch::query()->find($e->branch_id) : null;
        if ($e->kind === 'expense') {
            $gate = $this->gate($actor, $e, $company, $branch);
            if ($gate['needs_approval']) {
                $e->forceFill(['status' => 'pending_approval', 'approval' => 'pending', 'split_flag' => $gate['split'], 'policy_snapshot' => $gate['snapshot']])->save();
                $this->history($e, 'draft', 'pending_approval', $actor, $gate['split'] ? 'split_suspected' : 'over_limit');
                $this->audit('finance.expense.approval_required', $e, ['amount' => Money::format((int) $e->amount_minor), 'limit' => Money::format($gate['snapshot']['limit_minor']), 'split' => $gate['split']]);

                return;
            }
            $e->forceFill(['policy_snapshot' => $gate['snapshot']]);
        }
        $this->post($actor, $e, $received);
    }

    private function gate(User $actor, SimpleEntry $e, Company $c, ?Branch $b): array
    {
        $lim = $this->settings->managerLimit($actor, $c, $b);
        $limit = (int) $lim['amount_minor'];
        $sameDay = (int) SimpleEntry::query()->where(['company_id' => $c->id, 'kind' => 'expense', 'created_by' => $e->created_by, 'entry_date' => $e->entry_date->toDateString()])
            ->where('category_id', $e->category_id)->whereIn('status', ['active', 'pending_approval'])->where('id', '!=', $e->id)->sum('amount_minor');
        $total = $sameDay + (int) $e->amount_minor;
        $over = (int) $e->amount_minor > $limit;
        $split = ! $over && $total > $limit;
        $agg = $this->settings->aggregateLimit($c, $b);
        $aggOver = false;
        if ($agg !== null) {
            $day = (int) SimpleEntry::query()->where(['company_id' => $c->id, 'kind' => 'expense', 'created_by' => $e->created_by, 'entry_date' => $e->entry_date->toDateString()])->whereIn('status', ['active', 'pending_approval'])->where('id', '!=', $e->id)->sum('amount_minor') + (int) $e->amount_minor;
            $aggOver = $day > $agg;
        }

        return ['needs_approval' => $over || $split || $aggOver, 'split' => $split || $aggOver,
            'snapshot' => ['limit_minor' => $limit, 'limit_source' => $lim['source'], 'amount_minor' => (int) $e->amount_minor, 'same_day_same_category_minor' => $sameDay, 'aggregate_limit_minor' => $agg, 'evaluated_at' => now()->utc()->toIso8601String()]];
    }

    /** Final step: the entry becomes a recorded (active) record and its money movement is stored once. */
    private function post(User $actor, SimpleEntry $e, int $received): void
    {
        $from = $e->status;
        $e->forceFill(['status' => 'active'])->save();
        if ($e->kind === 'income' && $received > 0) {
            SimplePayment::query()->create(['simple_entry_id' => $e->id, 'company_id' => $e->company_id, 'account_id' => $e->account_id, 'payment_method' => $e->payment_method,
                'amount_minor' => $received, 'paid_on' => $e->entry_date->toDateString(), 'created_by' => $e->created_by]);
        }
        $this->history($e, $from, 'active', $actor);
        $this->audit($e->kind === 'income' ? 'finance.income.posted' : 'finance.expense.posted', $e, ['amount' => Money::format((int) $e->amount_minor), 'received' => Money::format($received)]);
    }

    public function decide(User $actor, SimpleEntry $e, bool $approve, ?string $note): SimpleEntry
    {
        if (! $this->access->can('simple.entry.approve', $e->company_id, $e->branch_id)) {
            throw new RuleViolation('forbidden', 'You cannot approve or reject expense requests.', 403);
        }
        if (! $approve && mb_strlen(trim((string) $note)) < 5) {
            throw new RuleViolation('reason_required', 'Give a reason (at least 5 characters).', 422);
        }

        return DB::transaction(function () use ($actor, $e, $approve, $note) {
            $locked = SimpleEntry::query()->lockForUpdate()->findOrFail($e->id);
            if ($locked->status !== 'pending_approval') {
                throw new RuleViolation('not_pending', 'This request is not waiting for approval.', 409);
            }
            $locked->forceFill(['decided_by' => $actor->id, 'decided_at' => now(), 'approval_note' => $note ? trim($note) : null]);
            if (! $approve) {
                $locked->forceFill(['status' => 'rejected', 'approval' => 'rejected'])->save();
                $this->history($locked, 'pending_approval', 'rejected', $actor, $note);
                $this->audit('finance.expense.rejected', $locked, ['reason' => $note]);

                return $locked->load(['company', 'branch']);
            }
            // Re-check that the account and category are still usable at approval time.
            $c = Company::query()->findOrFail($locked->company_id);
            $b = $locked->branch_id ? Branch::query()->find($locked->branch_id) : null;
            $acc = SimpleAccount::query()->find($locked->account_id);
            $cat = SimpleCategory::query()->find($locked->category_id);
            if (! $acc || $acc->status !== 'active' || ($cat && $cat->status !== 'active')) {
                throw new RuleViolation('invalid_account', 'The account or category is no longer active. Reject or ask for a new request.', 422);
            }
            $locked->forceFill(['approval' => 'approved']);
            $this->audit('finance.expense.approved', $locked, ['by' => $actor->uuid]);
            $this->post($actor, $locked, 0);

            return $locked->load(['company', 'branch']);
        });
    }

    public function cancel(User $actor, SimpleEntry $e, string $reason): SimpleEntry
    {
        if (! $this->access->can('simple.entry.record', $e->company_id, $e->branch_id)) {
            throw new RuleViolation('forbidden', 'You cannot cancel this entry.', 403);
        }
        if (mb_strlen(trim($reason)) < 5) {
            throw new RuleViolation('reason_required', 'Give a reason (at least 5 characters).', 422);
        }

        return DB::transaction(function () use ($actor, $e, $reason) {
            $locked = SimpleEntry::query()->lockForUpdate()->findOrFail($e->id);
            if (! in_array($locked->status, ['draft', 'pending_approval', 'rejected'], true)) {
                throw new RuleViolation('not_cancellable', 'Only drafts and unapproved requests can be cancelled. Recorded entries are reversed instead.', 409);
            }
            $from = $locked->status;
            $locked->forceFill(['status' => 'cancelled', 'void_reason' => trim($reason), 'voided_by' => $actor->id, 'voided_at' => now()])->save();
            $this->history($locked, $from, 'cancelled', $actor, $reason);
            $this->audit('finance.entry.cancelled', $locked, ['reason' => trim($reason)]);

            return $locked->load(['company', 'branch']);
        });
    }

    /** Reverse the recorded entry and record the corrected one in the same transaction. */
    public function correct(User $actor, SimpleEntry $e, string $reason, array $in, SimpleAccountsService $simple): SimpleEntry
    {
        if (! $this->access->can('simple.entry.void', $e->company_id, $e->branch_id)) {
            throw new RuleViolation('forbidden', 'You cannot correct entries for this company.', 403);
        }

        return DB::transaction(function () use ($actor, $e, $reason, $in, $simple) {
            $simple->void($actor, $e, $reason);
            $new = $this->record($actor, $in + ['company' => $e->company->uuid, 'branch' => $e->branch?->uuid, 'kind' => $e->kind, 'corrects_id' => $e->id, 'action' => 'submit']);
            if ($new->status !== 'active') {
                throw new RuleViolation('correction_needs_approval', 'The corrected amount needs approval first, so the original was left unchanged.', 422);
            }
            $this->audit('finance.entry.corrected', $new, ['corrects' => $e->txn_no ?: $e->uuid]);

            return $new;
        });
    }

    // ----------------------------------------------------------- attachments

    public function attach(User $actor, SimpleEntry $e, UploadedFile $file): SimpleAttachment
    {
        if (! $this->access->can('simple.entry.record', $e->company_id, $e->branch_id)) {
            throw new RuleViolation('forbidden', 'You cannot add files to this entry.', 403);
        }
        if (in_array($e->status, ['void', 'cancelled'], true)) {
            throw new RuleViolation('entry_void', 'This entry is cancelled.', 409);
        }
        if (SimpleAttachment::query()->where('simple_entry_id', $e->id)->whereNull('removed_at')->count() >= 5) {
            throw new RuleViolation('too_many_files', 'At most 5 files per entry.', 422);
        }
        $path = $file->getRealPath();
        if (! $file->isValid() || ! $path || $file->getSize() > 5 * 1024 * 1024 || $file->getSize() < 1) {
            throw new RuleViolation('invalid_file', 'The file is empty or larger than 5 MB.', 422);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (! isset(self::MIME[$mime])) {
            throw new RuleViolation('invalid_file_type', 'Only JPG, PNG, WebP and PDF files are allowed.', 422);
        }
        $head = (string) file_get_contents($path, false, null, 0, 8);
        if ($mime === 'application/pdf' ? ! str_starts_with($head, '%PDF-') : @getimagesize($path) === false) {
            throw new RuleViolation('invalid_file_type', 'The file content does not match its type.', 422);
        }
        $name = Str::lower(Str::ulid()).'.'.self::MIME[$mime];
        $stored = 'finance/'.$e->company_id.'/'.CarbonImmutable::now('Asia/Dhaka')->format('Y').'/'.$name;
        Storage::disk('local')->put($stored, file_get_contents($path));

        return DB::transaction(function () use ($actor, $e, $file, $mime, $stored, $path) {
            $a = SimpleAttachment::query()->create(['simple_entry_id' => $e->id, 'company_id' => $e->company_id,
                'original_name' => Str::limit(preg_replace('/[^\w.\- ]+/u', '_', $file->getClientOriginalName()) ?: 'file', 100, ''), 'stored_path' => $stored, 'mime' => $mime,
                'size_bytes' => (int) $file->getSize(), 'sha256' => hash_file('sha256', $path), 'uploaded_by' => $actor->id]);
            $this->audit('finance.attachment.added', $e, ['file' => $a->uuid, 'mime' => $mime]);

            return $a;
        });
    }

    public function removeAttachment(User $actor, SimpleEntry $e, SimpleAttachment $a): void
    {
        if (! $this->access->can('simple.entry.record', $e->company_id, $e->branch_id)) {
            throw new RuleViolation('forbidden', 'You cannot remove files from this entry.', 403);
        }
        if ($e->status === 'active') {
            throw new RuleViolation('entry_posted', 'Files on a recorded entry are kept as evidence.', 409);
        }
        $a->forceFill(['removed_at' => now()])->save();
        $this->audit('finance.attachment.removed', $e, ['file' => $a->uuid]);
    }

    // ------------------------------------------------------------- recurring

    public function saveRecurring(User $actor, array $in, ?SimpleRecurring $r = null): SimpleRecurring
    {
        $company = $r ? Company::query()->findOrFail($r->company_id) : $this->company($in['company']);
        $branch = $this->branch($company, array_key_exists('branch', $in) ? ($in['branch'] ?: null) : ($r?->branch_id ? Branch::query()->find($r->branch_id)?->uuid : null));
        if (! $this->access->can('simple.recurring.manage', $company->id, $branch?->id)) {
            throw new RuleViolation('forbidden', 'You cannot manage recurring expenses for this company.', 403);
        }
        $freq = $in['frequency'] ?? $r?->frequency;
        if (! in_array($freq, self::FREQUENCIES, true)) {
            throw new RuleViolation('invalid_frequency', 'Unsupported frequency.', 422);
        }
        $amount = array_key_exists('amount', $in) ? $this->money('Amount', $in['amount']) : (int) $r?->amount_minor;
        $due = $in['next_due'] ?? $r?->next_due?->toDateString();
        if (! $due || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) {
            throw new RuleViolation('invalid_date', 'Next due date must be YYYY-MM-DD.', 422);
        }
        $catUuid = $in['category_id'] ?? ($r?->category_id ? SimpleCategory::query()->find($r->category_id)?->uuid : null);
        $cat = $this->usableCategory($catUuid, $company, $branch, 'expense', true);
        $accUuid = $in['account_id'] ?? ($r?->account_id ? SimpleAccount::query()->find($r->account_id)?->uuid : null);
        $acc = $accUuid ? $this->usableAccount($accUuid, $company, $branch) : null;
        $status = $in['status'] ?? $r?->status ?? 'active';
        if (! in_array($status, ['active', 'paused'], true)) {
            throw new RuleViolation('invalid_status', 'Status must be active or paused.', 422);
        }
        $title = trim((string) ($in['title'] ?? $r?->title ?? ''));
        if ($title === '') {
            throw new RuleViolation('name_required', 'Title is required.', 422);
        }
        $data = ['company_id' => $company->id, 'branch_id' => $branch?->id, 'category_id' => $cat->id, 'account_id' => $acc?->id, 'title' => $title,
            'payee' => array_key_exists('payee', $in) ? ($in['payee'] ?: null) : $r?->payee, 'amount_minor' => $amount, 'frequency' => $freq, 'next_due' => $due,
            'responsible_id' => $r?->responsible_id ?? $actor->id, 'status' => $status];

        return DB::transaction(function () use ($actor, $r, $data, $company) {
            if ($r) {
                $r->forceFill($data)->save();
                $this->audit->record('finance.recurring.updated', ['company_id' => $company->id, 'subject_type' => 'simple_recurring', 'subject_id' => $r->uuid, 'new' => ['status' => $r->status, 'next_due' => $r->next_due->toDateString()]]);

                return $r;
            }
            $n = SimpleRecurring::query()->create($data + ['created_by' => $actor->id]);
            $this->audit->record('finance.recurring.created', ['company_id' => $company->id, 'subject_type' => 'simple_recurring', 'subject_id' => $n->uuid, 'new' => ['title' => $n->title]]);

            return $n;
        });
    }

    /** Creates draft expenses (never paid or posted) for templates that are due. Safe to run repeatedly. */
    public function generateDue(User $actor): int
    {
        $made = 0;
        $q = SimpleRecurring::query()->where('status', 'active')->where('next_due', '<=', $this->today())->orderBy('next_due');
        foreach ($q->get() as $r) {
            if (! $this->access->can('simple.recurring.manage', $r->company_id, $r->branch_id)) {
                continue;
            }
            DB::transaction(function () use ($actor, $r, &$made) {
                $locked = SimpleRecurring::query()->lockForUpdate()->findOrFail($r->id);
                for ($i = 0; $i < 12; $i++) {
                    $due = $locked->next_due->toDateString();
                    if ($due > $this->today()) {
                        break;
                    }
                    if (! SimpleEntry::query()->where(['recurring_id' => $locked->id, 'recurring_due' => $due])->exists()) {
                        $company = Company::query()->findOrFail($locked->company_id);
                        $e = SimpleEntry::query()->create(['company_id' => $locked->company_id, 'branch_id' => $locked->branch_id, 'kind' => 'expense', 'entry_date' => $due,
                            'category' => SimpleCategory::query()->find($locked->category_id)?->name, 'category_id' => $locked->category_id, 'nature' => 'expense', 'account_id' => $locked->account_id,
                            'party' => $locked->payee, 'description' => $locked->title, 'amount_minor' => $locked->amount_minor, 'status' => 'draft', 'recurring_id' => $locked->id, 'recurring_due' => $due,
                            'txn_no' => $this->nextNo($company->id, 'expense'), 'created_by' => $actor->id]);
                        $this->history($e, null, 'draft', $actor, 'recurring');
                        $this->audit('finance.recurring.draft_generated', $e, ['template' => $locked->uuid]);
                        $made++;
                    }
                    $next = CarbonImmutable::parse($due);
                    $next = match ($locked->frequency) { 'weekly' => $next->addWeek(), 'quarterly' => $next->addMonthsNoOverflow(3), 'yearly' => $next->addYearNoOverflow(), default => $next->addMonthNoOverflow() };
                    $locked->forceFill(['next_due' => $next->toDateString()])->save();
                }
            });
        }

        return $made;
    }
}
