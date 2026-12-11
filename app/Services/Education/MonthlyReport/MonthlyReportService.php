<?php

namespace App\Services\Education\MonthlyReport;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MrReport;
use App\Models\MrTemplate;
use App\Models\MrTemplateVersion;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Education\EducationService;
use App\Support\Access\AccessService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Monthly management report (LSIT-010H-01). Lifecycle: draft -> submitted -> (under_review) -> corrected -> approved -> archived.
 * A draft belongs to managers and assigned staff. SUBMIT locks it for them for good: every manager route re-checks the status
 * on the server, and the submitted snapshot is stored once and never updated. After submit only the CEO (ceo.monthly_report.revise)
 * can correct values, always through a numbered revision with a reason; the original snapshot stays untouched.
 * The report never writes to students, invoices, payments, attendance or the ledger.
 */
class MonthlyReportService
{
    public const LOCKED = ['submitted', 'under_review', 'corrected', 'approved', 'archived'];
    public const CEO_EDITABLE = ['submitted', 'under_review', 'corrected', 'approved'];

    public function __construct(private AccessService $access, private AuditLogger $audit, private EducationService $edu, private ReportTemplates $tpl) {}

    // ------------------------------------------------------------ scope

    public function me(): User
    {
        return $this->access->user() ?? throw new RuleViolation('forbidden', 'Sign in again.', 403);
    }

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now('Asia/Dhaka');
    }

    public function company(string $uuid, string $perm = 'education.monthly_report.view'): Company
    {
        $c = Company::withoutGlobalScopes()->where('uuid', $uuid)->first() ?: throw new RuleViolation('invalid_company', 'Choose a company.', 422);
        if (! $this->access->can($perm, $c->id) && $this->access->branchIds($perm) === []) {
            throw new RuleViolation('forbidden', 'You are not allowed to do this for this company.', 403);
        }

        return $c;
    }

    public function scoped($q, string $perm, ?string $table = null)
    {
        $p = $table ? $table.'.' : '';
        $b = $this->access->branchIds($perm);
        $c = $this->access->companyIds($perm);
        if ($b === null && $c === null) {
            return $q;
        }
        if ($b !== null) {
            $q->whereIn($p.'branch_id', $b ?: [0]);
        }
        if ($c !== null) {
            $q->whereIn($p.'company_id', $c ?: [0]);
        }

        return $q;
    }

    /** Another company's or branch's report answers 404, never 403, so nothing leaks. */
    public function report(string $uuid, string $perm = 'education.monthly_report.view'): MrReport
    {
        return $this->scoped(MrReport::query(), $perm)->where('uuid', $uuid)->first() ?: throw new RuleViolation('not_found', 'Report not found.', 404);
    }

    private function allow(string $p, MrReport $r): void
    {
        if (! $this->access->can($p, $r->company_id, $r->branch_id)) {
            throw new RuleViolation('forbidden', 'You are not allowed to do this.', 403);
        }
    }

    private function log(string $action, MrReport $r, array $new = [], ?string $note = null): void
    {
        $this->audit->record('monthly_report.'.$action, ['company_id' => $r->company_id, 'branch_id' => $r->branch_id, 'subject_type' => 'monthly_report', 'subject_id' => $r->uuid, 'new' => $new]);
        DB::table('mr_report_events')->insert(['report_id' => $r->id, 'action' => $action, 'user_id' => $this->access->user()?->id, 'note' => $note ? mb_substr($note, 0, 255) : null, 'created_at' => now()]);
    }

    private function isManager(MrReport $r): bool
    {
        return $this->access->can('education.monthly_report.review', $r->company_id, $r->branch_id);
    }

    private function isAssignee(MrReport $r): bool
    {
        return DB::table('mr_report_assignees')->where(['report_id' => $r->id, 'user_id' => $this->me()->id])->exists();
    }

    /** Managers, or staff the manager assigned who still hold the edit permission. Only while the report is a draft. */
    public function canEditDraft(MrReport $r): bool
    {
        if ($r->status !== 'draft') {
            return false;
        }
        if ($this->isManager($r) && $this->access->can('education.monthly_report.edit', $r->company_id, $r->branch_id)) {
            return true;
        }

        return $this->access->can('education.monthly_report.edit', $r->company_id, $r->branch_id) && $this->isAssignee($r);
    }

    private function mustEditDraft(MrReport $r): void
    {
        if ($r->status !== 'draft') {
            throw new RuleViolation('locked', 'This report has been submitted and is locked. Only the CEO can change it.', 409);
        }
        if (! $this->canEditDraft($r)) {
            throw new RuleViolation('forbidden', 'You are not allowed to edit this draft.', 403);
        }
    }

    // ------------------------------------------------------------ template

    public function template(Company $c): MrTemplate
    {
        $t = MrTemplate::query()->where('company_id', $c->id)->first();
        if ($t) {
            return $t;
        }

        return DB::transaction(function () use ($c) {
            $t = MrTemplate::query()->firstOrCreate(['company_id' => $c->id], ['name' => 'Office Monthly Management Report']);
            if (! MrTemplateVersion::query()->where('template_id', $t->id)->exists()) {
                MrTemplateVersion::query()->create(['template_id' => $t->id, 'version' => 1, 'structure' => $this->tpl->validate($this->tpl->defaultStructure()), 'status' => 'published', 'published_by' => $this->access->user()?->id]);
            }

            return $t;
        });
    }

    public function activeVersion(Company $c): MrTemplateVersion
    {
        $t = $this->template($c);

        return MrTemplateVersion::query()->where('template_id', $t->id)->where('status', 'published')->orderByDesc('version')->firstOrFail();
    }

    public function templates(Company $c): array
    {
        $t = $this->template($c);

        return ['template' => ['id' => $t->uuid, 'name' => $t->name, 'deadline_day' => $t->deadline_day],
            'versions' => MrTemplateVersion::query()->where('template_id', $t->id)->orderByDesc('version')->get()->map(fn ($v) => ['id' => $v->uuid, 'version' => $v->version, 'status' => $v->status, 'created_at' => $v->created_at?->toIso8601String(), 'structure' => $v->structure])->all()];
    }

    /** Publishing never edits an old version: it adds the next one. Old reports keep their own version. */
    public function publish(User $u, Company $c, array $structure, ?string $note = null): MrTemplateVersion
    {
        if (! $this->access->can('ceo.monthly_report.template', $c->id)) {
            throw new RuleViolation('forbidden', 'Only the CEO can change the report template.', 403);
        }
        $clean = $this->tpl->validate($structure);
        $t = $this->template($c);

        return DB::transaction(function () use ($t, $clean, $u, $c) {
            MrTemplate::query()->whereKey($t->id)->lockForUpdate()->first();
            $n = (int) MrTemplateVersion::query()->where('template_id', $t->id)->max('version') + 1;
            $v = MrTemplateVersion::query()->create(['template_id' => $t->id, 'version' => $n, 'structure' => $clean, 'status' => 'published', 'published_by' => $u->id]);
            $this->audit->record('monthly_report.template_published', ['company_id' => $c->id, 'subject_type' => 'monthly_report_template', 'subject_id' => $t->uuid, 'new' => ['version' => $n]]);

            return $v;
        });
    }

    public function setDeadline(Company $c, ?int $day): void
    {
        if (! $this->access->can('ceo.monthly_report.template', $c->id)) {
            throw new RuleViolation('forbidden', 'Only the CEO can change the deadline.', 403);
        }
        if ($day !== null && ($day < 1 || $day > 28)) {
            throw new RuleViolation('invalid_deadline', 'The deadline day must be between 1 and 28.', 422);
        }
        $t = $this->template($c);
        $t->update(['deadline_day' => $day]);
        $this->audit->record('monthly_report.deadline', ['company_id' => $c->id, 'subject_type' => 'monthly_report_template', 'subject_id' => $t->uuid, 'new' => ['deadline_day' => $day]]);
    }

    // ------------------------------------------------------------ values

    private function structureOf(MrReport $r): array
    {
        if ($r->status !== 'draft') {
            $s = DB::table('mr_report_submissions')->where('report_id', $r->id)->value('structure');
            if ($s) {
                return json_decode($s, true);
            }
        }

        return MrTemplateVersion::query()->findOrFail($r->template_version_id)->structure;
    }

    private function path(string $sec, string $row, string $col): string
    {
        return $sec.'.'.$row.'.'.$col;
    }

    private function newRow(array $row, array $sec, array $extra = []): array
    {
        return ['key' => $row['key'], 'custom' => false, 'label_bn' => $row['label_bn'] ?? '', 'label_en' => $row['label_en'] ?? '', 'cells' => (object) [], 'ref' => $extra['ref'] ?? null, 'match' => $row['match'] ?? null, 'kind' => $row['kind'] ?? null]
            + ['cell_sources' => $row['cells'] ?? (object) []];
    }

    /** Rows of a brand new draft: the template rows plus the live lists (categories, staff). */
    private function blank(array $structure, ReportCollector $col): array
    {
        $data = [];
        foreach ($structure['sections'] as $sec) {
            $rows = [];
            foreach ($sec['rows'] as $r) {
                $rows[] = $this->newRow($r, $sec);
            }
            if (! empty($sec['rows_from'])) {
                foreach ($col->defaultRows($sec['rows_from']) as $d) {
                    $rows[] = ['key' => $d['key'], 'custom' => false, 'label_bn' => $d['label'], 'label_en' => $d['label'], 'cells' => (object) [], 'ref' => $d['ref'], 'match' => null, 'kind' => null, 'cell_sources' => (object) ($sec['row_defaults'] ?? [])];
                }
            }
            $data[$sec['key']] = ['rows' => $rows];
        }

        return $data;
    }

    /**
     * Fill system cells. $overwrite=false never touches a cell a person typed (manual or CEO). Returns [data, sources, skipped].
     * A value that cannot be known stays empty and is marked unavailable; it is never turned into zero.
     */
    private function fill(array $structure, array $data, array $sources, ReportCollector $col, bool $overwrite): array
    {
        $notes = $sources['_notes'] ?? [];
        $skipped = [];
        $exp = [];
        foreach ($data as $sk => $d) {
            foreach ($d['rows'] as $r) {
                if (! empty($r['match'])) {
                    $exp[] = ['key' => $r['key'], 'match' => $r['match']];
                }
            }
        }
        $col->setExpenseRows($exp);
        foreach ($data as $sk => $d) {
            foreach ($d['rows'] as $i => $r) {
                foreach ((array) ($r['cell_sources'] ?? []) as $c => $def) {
                    $src = $def['source'] ?? null;
                    if (! $src) {
                        continue;
                    }
                    $p = $this->path($sk, $r['key'], $c);
                    if (! $overwrite && in_array($sources[$p] ?? null, ['manual', 'ceo'], true)) {
                        $skipped[] = $p;
                        continue;
                    }
                    [$v, $note] = $col->value($src, $r);
                    $cells = (array) $data[$sk]['rows'][$i]['cells'];
                    if ($v === null) {
                        unset($cells[$c]);
                        $sources[$p] = 'unavailable';
                    } else {
                        $cells[$c] = $v;
                        $sources[$p] = 'system';
                    }
                    $data[$sk]['rows'][$i]['cells'] = (object) $cells;
                    if ($note) {
                        $notes[$p] = $note;
                    }
                }
            }
        }
        $sources['_notes'] = $notes;

        return [$data, $sources, $skipped];
    }

    private function recalc(array $structure, array $data): array
    {
        foreach ($data as $sk => $d) {
            foreach ($d['rows'] as $i => $r) {
                $data[$sk]['rows'][$i]['cells'] = (array) $r['cells'];
            }
        }

        return $this->tpl->calc($structure, $data);
    }

    private function collector(MrReport $r, ?Company $c = null): ReportCollector
    {
        $c ??= Company::withoutGlobalScopes()->findOrFail($r->company_id);

        return new ReportCollector($c, $r->branch_id, $r->period_from->toDateString(), $r->period_to->toDateString());
    }

    // ------------------------------------------------------------ create / save / refresh

    public function options(Company $c): array
    {
        $b = $this->access->branchIds('education.monthly_report.create');
        $branches = Branch::withoutGlobalScopes()->where('company_id', $c->id)->where('status', 'active')->when($b !== null, fn ($q) => $q->whereIn('id', $b ?: [0]))->orderBy('name')->get();
        $branches = $branches->filter(fn ($x) => $this->access->can('education.monthly_report.create', $c->id, $x->id))->values();
        $t = $this->template($c);
        $n = $this->today();

        return ['branches' => $branches->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'name_bn' => $x->name_bn, 'address' => $x->address])->all(),
            'year' => $n->year, 'month' => $n->month, 'deadline_day' => $t->deadline_day, 'template_version' => $this->activeVersion($c)->version,
            'company' => ['id' => $c->uuid, 'name' => $c->name, 'name_bn' => $c->name_bn]];
    }

    public function create(User $u, array $in): MrReport
    {
        $co = Company::withoutGlobalScopes()->where('uuid', (string) ($in['company'] ?? ''))->first() ?: throw new RuleViolation('invalid_company', 'Choose a company.', 422);
        $this->edu->requireWorkspace($co);
        $br = Branch::withoutGlobalScopes()->where('company_id', $co->id)->where('uuid', (string) ($in['branch'] ?? ''))->first() ?: throw new RuleViolation('invalid_branch', 'Choose a branch of this company.', 422);
        if (! $this->access->can('education.monthly_report.create', $co->id, $br->id)) {
            throw new RuleViolation('forbidden', 'You are not allowed to create this report.', 403);
        }
        $y = (int) ($in['year'] ?? 0);
        $m = (int) ($in['month'] ?? 0);
        $now = $this->today();
        if ($y < 2020 || $y > 2100 || $m < 1 || $m > 12) {
            throw new RuleViolation('invalid_period', 'Choose a valid month and year.', 422);
        }
        if ($y > $now->year || ($y === $now->year && $m > $now->month)) {
            throw new RuleViolation('future_month', 'A report cannot be made for a month that has not started.', 422);
        }
        $key = $co->id.':'.$br->id.':'.$y.':'.$m;
        if ($ex = MrReport::query()->where('active_key', $key)->first()) {
            throw new RuleViolation('duplicate', 'A report for this branch and month already exists.', 409, ['existing' => $ex->uuid]);
        }
        $v = $this->activeVersion($co);
        [$from, $to] = ReportCollector::monthRange($y, $m);
        $col = new ReportCollector($co, $br->id, $from, $to);
        $data = $this->blank($v->structure, $col);
        [$data, $sources] = $this->fill($v->structure, $data, [], $col, true);
        $data = $this->recalc($v->structure, $data);
        $ref = 'MR-'.strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $br->code)).'-'.$y.str_pad((string) $m, 2, '0', STR_PAD_LEFT);
        if (MrReport::query()->where('reference', $ref)->exists()) {
            $ref .= '-'.strtoupper(Str::random(3));
        }
        try {
            $r = DB::transaction(fn () => MrReport::query()->create(['company_id' => $co->id, 'branch_id' => $br->id, 'year' => $y, 'month' => $m, 'reference' => $ref, 'template_version_id' => $v->id, 'status' => 'draft',
                'data' => $data, 'sources' => $sources, 'period_from' => $from, 'period_to' => $to, 'refreshed_at' => now(), 'prepared_by' => $u->id, 'responsible_user_id' => $u->id, 'active_key' => $key, 'lock_version' => 1])->refresh());
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw new RuleViolation('duplicate', 'A report for this branch and month already exists.', 409);
        }
        $this->log('created', $r, ['year' => $y, 'month' => $m]);

        return $r;
    }

    private function applyOps(array $structure, array $data, array $sources, array $ops, string $actor, bool $ceo): array
    {
        $changes = [];
        $secs = collect($structure['sections'])->keyBy('key');
        foreach ($ops as $op) {
            $kind = (string) ($op['op'] ?? 'set');
            $sk = (string) ($op['section'] ?? '');
            $sec = $secs[$sk] ?? throw new RuleViolation('invalid_section', 'Unknown section.', 422);
            if ($kind === 'add_row') {
                if (empty($sec['allow_add_rows'])) {
                    throw new RuleViolation('no_rows', 'Rows cannot be added to this section.', 403);
                }
                if (count($data[$sk]['rows'] ?? []) >= 300) {
                    throw new RuleViolation('too_many_rows', 'This section has too many rows.', 422);
                }
                $row = ['key' => 'x'.strtolower(Str::random(8)), 'custom' => true, 'label_bn' => '', 'label_en' => '', 'cells' => (object) [], 'ref' => null, 'match' => null, 'kind' => null, 'cell_sources' => (object) []];
                $cells = [];
                foreach ((array) ($op['cells'] ?? []) as $c => $v) {
                    $col = collect($sec['columns'])->firstWhere('key', $c);
                    if ($col && $col['type'] !== 'calculated') {
                        $cells[$c] = $this->tpl->cell($col, $v, $sk.'/'.$c);
                        $sources[$this->path($sk, $row['key'], $c)] = $actor;
                    }
                }
                $row['cells'] = (object) array_filter($cells, fn ($v) => $v !== null);
                $data[$sk]['rows'][] = $row;
                $changes[] = ['path' => $sk.'.'.$row['key'], 'old' => null, 'new' => 'row added'];
                continue;
            }
            $rk = (string) ($op['row'] ?? '');
            $idx = collect($data[$sk]['rows'] ?? [])->search(fn ($r) => $r['key'] === $rk);
            if ($idx === false) {
                throw new RuleViolation('invalid_row', 'Unknown row.', 422);
            }
            $row = $data[$sk]['rows'][$idx];
            if ($kind === 'remove_row') {
                if (empty($sec['allow_add_rows']) || ($row['kind'] ?? null) === 'total') {
                    throw new RuleViolation('no_remove', 'This row cannot be removed.', 403);
                }
                array_splice($data[$sk]['rows'], $idx, 1);
                $changes[] = ['path' => $sk.'.'.$rk, 'old' => 'row', 'new' => 'row removed'];
                continue;
            }
            $ck = (string) ($op['col'] ?? '');
            $col = collect($sec['columns'])->firstWhere('key', $ck) ?: throw new RuleViolation('invalid_column', 'Unknown column.', 422);
            if ($col['type'] === 'calculated' || ($row['kind'] ?? null) === 'total') {
                throw new RuleViolation('calculated', 'This value is calculated and cannot be typed.', 422);
            }
            $p = $this->path($sk, $rk, $ck);
            if (in_array($sources[$p] ?? null, ['system'], true) && empty($op['override']) && ! $ceo) {
                throw new RuleViolation('system_cell', 'This value comes from the system. Choose "Enter manually" to replace it.', 422, ['field' => $p]);
            }
            $val = $this->tpl->cell($col, $op['value'] ?? null, $p);
            $cells = (array) $row['cells'];
            $old = $cells[$ck] ?? null;
            if ($old === $val) {
                continue;
            }
            if ($val === null) {
                unset($cells[$ck]);
            } else {
                $cells[$ck] = $val;
            }
            $data[$sk]['rows'][$idx]['cells'] = (object) $cells;
            $sources[$p] = $actor;
            $changes[] = ['path' => $p, 'old' => $old, 'new' => $val];
        }

        return [$data, $sources, $changes];
    }

    /** Save a draft. Ops: set / add_row / remove_row. lock_version stops two people overwriting each other. */
    public function saveDraft(User $u, MrReport $r, array $in): MrReport
    {
        return DB::transaction(function () use ($u, $r, $in) {
            $r = MrReport::query()->whereKey($r->id)->lockForUpdate()->first();
            $this->mustEditDraft($r);
            if (isset($in['lock_version']) && (int) $in['lock_version'] !== (int) $r->lock_version) {
                throw new RuleViolation('stale', 'Someone else saved this draft. Reload before saving.', 409);
            }
            $ops = (array) ($in['ops'] ?? []);
            foreach ($ops as $op) {
                if (($op['op'] ?? 'set') === 'add_row' && ! $this->access->can('education.monthly_report.rows', $r->company_id, $r->branch_id)) {
                    throw new RuleViolation('forbidden', 'You are not allowed to add rows.', 403);
                }
            }
            $st = $this->structureOf($r);
            [$data, $src, $changes] = $this->applyOps($st, $r->data, $r->sources, $ops, 'manual', false);
            $data = $this->recalc($st, $data);
            $r->update(['data' => $data, 'sources' => $src, 'lock_version' => $r->lock_version + 1]);
            $this->log('draft_saved', $r, ['changes' => count($changes)]);

            return $r->refresh();
        });
    }

    public function refresh(User $u, MrReport $r, bool $overwrite = false): array
    {
        return DB::transaction(function () use ($r, $overwrite) {
            $r = MrReport::query()->whereKey($r->id)->lockForUpdate()->first();
            $this->mustEditDraft($r);
            $this->allow('education.monthly_report.refresh', $r);
            $st = $this->structureOf($r);
            [$data, $src, $skipped] = $this->fill($st, $r->data, $r->sources, $this->collector($r), $overwrite);
            $data = $this->recalc($st, $data);
            $r->update(['data' => $data, 'sources' => $src, 'refreshed_at' => now(), 'lock_version' => $r->lock_version + 1]);
            $this->log('refreshed', $r, ['kept_manual' => count($skipped)]);

            return ['report' => $r->refresh(), 'kept' => $skipped];
        });
    }

    public function assign(MrReport $r, array $userUuids): void
    {
        $this->mustEditDraft($r);
        $this->allow('education.monthly_report.assign', $r);
        $ids = User::query()->whereIn('uuid', $userUuids)->pluck('id')->all();
        DB::transaction(function () use ($r, $ids) {
            DB::table('mr_report_assignees')->where('report_id', $r->id)->delete();
            foreach ($ids as $id) {
                DB::table('mr_report_assignees')->insert(['report_id' => $r->id, 'user_id' => $id, 'added_by' => $this->me()->id, 'created_at' => now(), 'updated_at' => now()]);
            }
        });
        $this->log('assigned', $r, ['users' => count($ids)]);
    }

    // ------------------------------------------------------------ validate / submit

    public function check(MrReport $r): array
    {
        $st = $this->structureOf($r);
        $required = [];
        $unavailable = [];
        foreach ($st['sections'] as $sec) {
            foreach ($r->data[$sec['key']]['rows'] ?? [] as $row) {
                if (($row['kind'] ?? null) === 'total') {
                    continue;
                }
                foreach ($sec['columns'] as $c) {
                    $v = ((array) $row['cells'])[$c['key']] ?? null;
                    $p = $this->path($sec['key'], $row['key'], $c['key']);
                    if (! empty($c['required']) && $c['type'] !== 'calculated' && ($v === null || $v === '')) {
                        $required[] = ['section' => $sec['key'], 'row' => $row['key'], 'col' => $c['key']];
                    }
                    if (($r->sources[$p] ?? null) === 'unavailable' && $v === null) {
                        $unavailable[] = ['section' => $sec['key'], 'row' => $row['key'], 'col' => $c['key']];
                    }
                }
            }
        }

        return ['required_missing' => $required, 'unavailable' => $unavailable, 'ready' => $required === []];
    }

    public function submit(User $u, MrReport $r, array $in): array
    {
        $key = isset($in['idempotency_key']) ? mb_substr((string) $in['idempotency_key'], 0, 80) : null;

        return DB::transaction(function () use ($u, $r, $in, $key) {
            $r = MrReport::query()->whereKey($r->id)->lockForUpdate()->first();
            if ($r->status !== 'draft') {
                $sub = DB::table('mr_report_submissions')->where('report_id', $r->id)->first();
                if ($sub && $key && $sub->idempotency_key === $key) {
                    return ['report' => $r, 'duplicate' => true];
                }
                throw new RuleViolation('locked', 'This report was already submitted and is locked.', 409);
            }
            $this->allow('education.monthly_report.submit', $r);
            if (! $this->isManager($r)) {
                throw new RuleViolation('forbidden', 'Only the responsible manager can submit the report.', 403);
            }
            if (isset($in['lock_version']) && (int) $in['lock_version'] !== (int) $r->lock_version) {
                throw new RuleViolation('stale', 'The draft changed. Reload and check the report before submitting.', 409);
            }
            $chk = $this->check($r);
            if (! $chk['ready']) {
                throw new RuleViolation('incomplete', 'Some required information is missing.', 422, ['check' => $chk]);
            }
            if ($chk['unavailable'] !== [] && empty($in['acknowledge_unavailable'])) {
                throw new RuleViolation('unavailable_unconfirmed', 'Some figures are not available from the system. Confirm to submit them empty.', 422, ['check' => $chk]);
            }
            $st = $this->structureOf($r);
            $need = array_column($st['declarations'] ?? [], 'key');
            $ticked = array_values(array_intersect($need, array_map('strval', (array) ($in['declarations'] ?? []))));
            if (count($ticked) !== count($need)) {
                throw new RuleViolation('declarations_required', 'Tick every declaration on the last page before submitting.', 422, ['missing' => array_values(array_diff($need, $ticked))]);
            }
            $snap = ['data' => $r->data, 'sources' => $r->sources];
            DB::table('mr_report_submissions')->insert(['report_id' => $r->id, 'snapshot' => json_encode($r->data), 'sources' => json_encode($r->sources), 'structure' => json_encode($st), 'declarations' => json_encode($ticked),
                'sha256' => hash('sha256', json_encode($snap)), 'submitted_by' => $u->id, 'idempotency_key' => $key, 'submitted_at' => now()]);
            $r->update(['status' => 'submitted', 'submitted_by' => $u->id, 'submitted_at' => now(), 'responsible_user_id' => $u->id, 'active_key' => $r->active_key, 'lock_version' => $r->lock_version + 1]);
            $this->log('submitted', $r, ['reference' => $r->reference]);
            $this->log('locked', $r);
            $this->notifyCeo($r, 'mr_submitted');
            $this->notifyUser($u->id, $r, 'mr_submit_confirmed', 'mrsc:'.$r->id);

            return ['report' => $r->refresh(), 'duplicate' => false];
        });
    }

    // ------------------------------------------------------------ CEO

    private function ceoAllow(string $perm, MrReport $r): void
    {
        $this->allow($perm, $r);
    }

    public function startReview(User $u, MrReport $r): MrReport
    {
        $this->ceoAllow('ceo.monthly_report.view', $r);
        if ($r->status === 'submitted') {
            $r->update(['status' => 'under_review']);
            $this->log('review_started', $r);
        }

        return $r->refresh();
    }

    /** CEO correction: new numbered revision, reason required, original snapshot untouched, nothing outside the report changes. */
    public function revise(User $u, MrReport $r, array $in): MrReport
    {
        return DB::transaction(function () use ($u, $r, $in) {
            $r = MrReport::query()->whereKey($r->id)->lockForUpdate()->first();
            $this->ceoAllow('ceo.monthly_report.revise', $r);
            if (! in_array($r->status, self::CEO_EDITABLE, true)) {
                throw new RuleViolation('bad_state', 'Only a submitted report can be corrected.', 409);
            }
            $reason = trim((string) ($in['reason'] ?? ''));
            if (mb_strlen($reason) < 5) {
                throw new RuleViolation('reason_required', 'Write the reason for the correction (at least 5 letters).', 422);
            }
            $st = $this->structureOf($r);
            [$data, $src, $changes] = $this->applyOps($st, $r->data, $r->sources, (array) ($in['ops'] ?? []), 'ceo', true);
            if ($changes === []) {
                throw new RuleViolation('nothing_to_change', 'Change at least one value.', 422);
            }
            $data = $this->recalc($st, $data);
            $rev = $r->revision + 1;
            DB::table('mr_report_revisions')->insert(['report_id' => $r->id, 'revision' => $rev, 'user_id' => $u->id, 'reason' => mb_substr($reason, 0, 255), 'changes' => json_encode($changes), 'data' => json_encode($data), 'sources' => json_encode($src), 'created_at' => now()]);
            $r->update(['data' => $data, 'sources' => $src, 'revision' => $rev, 'status' => 'corrected', 'approved_by' => null, 'approved_at' => null, 'lock_version' => $r->lock_version + 1]);
            $this->log('corrected', $r, ['revision' => $rev, 'changes' => count($changes)], $reason);
            if ($r->submitted_by) {
                $this->notifyUser($r->submitted_by, $r, 'mr_corrected', 'mrc:'.$r->id.':'.$rev);
            }

            return $r->refresh();
        });
    }

    public function approve(User $u, MrReport $r): MrReport
    {
        return DB::transaction(function () use ($u, $r) {
            $r = MrReport::query()->whereKey($r->id)->lockForUpdate()->first();
            $this->ceoAllow('ceo.monthly_report.approve', $r);
            if ($r->status === 'approved') {
                return $r;
            }
            if (! in_array($r->status, ['submitted', 'under_review', 'corrected'], true)) {
                throw new RuleViolation('bad_state', 'This report cannot be approved now.', 409);
            }
            $r->update(['status' => 'approved', 'approved_by' => $u->id, 'approved_at' => now()]);
            $this->log('approved', $r);
            if ($r->submitted_by) {
                $this->notifyUser($r->submitted_by, $r, 'mr_approved', 'mra:'.$r->id.':'.$r->revision);
            }

            return $r->refresh();
        });
    }

    public function comment(User $u, MrReport $r, string $body): void
    {
        $this->ceoAllow('ceo.monthly_report.revise', $r);
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 2000) {
            throw new RuleViolation('invalid_comment', 'Write a comment of up to 2000 letters.', 422);
        }
        DB::table('mr_report_comments')->insert(['report_id' => $r->id, 'user_id' => $u->id, 'body' => $body, 'created_at' => now()]);
        $this->log('commented', $r);
    }

    public function archive(User $u, MrReport $r): MrReport
    {
        $this->ceoAllow('ceo.monthly_report.revise', $r);
        if ($r->status === 'draft') {
            throw new RuleViolation('bad_state', 'Only a submitted report can be archived.', 409);
        }
        $r->update(['status' => 'archived']);
        $this->log('archived', $r);

        return $r->refresh();
    }

    /** Printing or downloading a report is itself recorded. */
    public function auditDocument(MrReport $r, string $by, string $path): void
    {
        $this->log('document', $r, ['by' => $by, 'kind' => str_ends_with($path, '/print') ? 'print' : 'pdf']);
    }

    // ------------------------------------------------------------ notifications

    private function push(int $userId, int $companyId, string $type, string $dedupe, array $meta): void
    {
        DB::table('crm_notifications')->insertOrIgnore(['uuid' => (string) Str::ulid(), 'user_id' => $userId, 'company_id' => $companyId, 'lead_id' => null, 'type' => $type, 'dedupe_key' => $dedupe, 'meta' => json_encode($meta), 'read_at' => null, 'created_at' => now()]);
    }

    private function meta(MrReport $r): array
    {
        return ['report' => $r->uuid, 'reference' => $r->reference, 'year' => $r->year, 'month' => $r->month];
    }

    private function notifyUser(int $userId, MrReport $r, string $type, string $dedupe): void
    {
        $this->push($userId, $r->company_id, $type, $dedupe, $this->meta($r));
    }

    /** Users holding ceo.monthly_report.view at group level or for this company (roles only; a denied override is checked when they open the report). */
    public function ceoRecipients(int $companyId): array
    {
        return DB::table('user_role_assignments as a')->join('role_permissions as rp', 'rp.role_id', '=', 'a.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('p.key', 'ceo.monthly_report.view')->where('u.is_active', true)->where(fn ($q) => $q->where('a.scope_type', 'group')->orWhere(fn ($x) => $x->where('a.scope_type', 'company')->where('a.company_id', $companyId)))
            ->pluck('a.user_id')->unique()->values()->all();
    }

    private function notifyCeo(MrReport $r, string $type): void
    {
        foreach ($this->ceoRecipients($r->company_id) as $uid) {
            $this->push($uid, $r->company_id, $type, $type.':'.$r->id, $this->meta($r));
            $this->push($uid, $r->company_id, 'mr_awaiting_review', 'mrar:'.$r->id, $this->meta($r));
        }
    }

    /** Reminders computed when a user opens the notifications: reports waiting for review, and missing reports after the CEO's deadline. */
    public function syncFor(User $u): void
    {
        foreach (MrTemplate::query()->get() as $t) {
            if (! $this->access->can('ceo.monthly_report.view', $t->company_id)) {
                continue;
            }
            foreach (MrReport::query()->where('company_id', $t->company_id)->whereIn('status', ['submitted'])->limit(50)->get() as $r) {
                $this->push($u->id, $r->company_id, 'mr_awaiting_review', 'mrar:'.$r->id, $this->meta($r));
            }
            if ($t->deadline_day) {
                $n = $this->today();
                $py = $n->subMonthNoOverflow();
                $deadline = $n->startOfMonth()->addDays($t->deadline_day - 1);
                if ($n->greaterThan($deadline)) {
                    foreach (Branch::withoutGlobalScopes()->where('company_id', $t->company_id)->where('status', 'active')->get() as $b) {
                        $have = MrReport::query()->where(['company_id' => $t->company_id, 'branch_id' => $b->id, 'year' => $py->year, 'month' => $py->month])->whereIn('status', ['submitted', 'under_review', 'corrected', 'approved', 'archived'])->exists();
                        if (! $have && $this->branchReports($t->company_id, $b->id)) {
                            $this->push($u->id, $t->company_id, 'mr_missing', 'mrm:'.$b->id.':'.$py->year.':'.$py->month, ['branch' => $b->name, 'year' => $py->year, 'month' => $py->month]);
                        }
                    }
                }
            }
        }
    }

    /** Only branches that already report (have at least one report) are chased: no invented duty for a branch that never started. */
    private function branchReports(int $companyId, int $branchId): bool
    {
        return MrReport::query()->where(['company_id' => $companyId, 'branch_id' => $branchId])->exists();
    }

    public function notifications(User $u): array
    {
        $this->syncFor($u);
        $rows = DB::table('crm_notifications')->where('user_id', $u->id)->whereRaw("substr(type, 1, 3) = 'mr_'")->orderByDesc('id')->limit(40)->get();
        $items = $rows->map(fn ($r) => ['id' => $r->uuid, 'type' => $r->type, 'meta' => json_decode($r->meta ?: '{}', true), 'read' => $r->read_at !== null, 'at' => CarbonImmutable::parse($r->created_at)->toIso8601String()])->all();

        return ['items' => $items, 'unread' => count(array_filter($items, fn ($i) => ! $i['read']))];
    }

    public function markRead(User $u): int
    {
        return DB::table('crm_notifications')->where('user_id', $u->id)->whereRaw("substr(type, 1, 3) = 'mr_'")->whereNull('read_at')->update(['read_at' => now()]);
    }
}
