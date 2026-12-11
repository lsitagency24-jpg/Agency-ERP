<?php

namespace App\Services\Education;

use App\Exceptions\RuleViolation;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Branch;
use App\Models\ClassBatch;
use App\Models\Company;
use App\Models\Course;
use App\Models\Employee;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Student attendance for the education workspace. Rules:
 * - A session is one batch on one date in one slot. Present, Absent, Late and Leave are the only statuses.
 * - Instructors work on their own batches; managers (education.attendance.manage) on every batch they are scoped to.
 *   Every query goes through ownBatches()/visibleBranches() because the attendance tables carry no global scope.
 * - Draft and returned sessions can be edited; submitted and reviewed ones are frozen and changed only through a correction
 *   that a manager approves. Draft sessions never count in any report.
 * - Percentage = (present + late) / (present + late + absent). Approved leave is not counted against the student.
 */
class AttendanceService
{
    public const STATUSES = ['present', 'absent', 'late', 'leave'];
    public const SLOTS = ['main', 's2', 's3'];
    private const COUNTED = ['submitted', 'reviewed'];

    public function __construct(private AccessService $access, private AuditLogger $audit, private EducationService $edu) {}

    // ------------------------------------------------------------ scope helpers

    private function log(string $action, AttendanceSession $s, array $new = []): void
    {
        $this->audit->record($action, ['company_id' => $s->company_id, 'branch_id' => $s->branch_id, 'subject_type' => 'attendance_session', 'subject_id' => $s->uuid, 'new' => $new]);
    }

    private function me(): User
    {
        return $this->access->user() ?? throw new RuleViolation('forbidden', 'Sign in again.', 403);
    }

    /** Batches where the signed-in user is the assigned instructor. */
    public function ownBatchIds(): array
    {
        $emp = Employee::withoutGlobalScopes()->where('user_id', $this->me()->id)->pluck('id');
        if ($emp->isEmpty()) {
            return [];
        }

        return ClassBatch::withoutGlobalScopes()->whereIn('instructor_employee_id', $emp)->pluck('id')->all();
    }

    /** null = every branch the user is allowed at all; array = only these (manager scope). */
    private function manageBranches(): ?array
    {
        return $this->access->branchIds('education.attendance.manage');
    }

    public function mayManage(int $companyId, int $branchId): bool
    {
        return $this->access->can('education.attendance.manage', $companyId, $branchId);
    }

    /** Applies company + manager-branch + own-batch rules to a query that has company_id, branch_id and batch_id columns. */
    private function scoped(Builder $q, ?string $table = null): Builder
    {
        $p = $table ? $table.'.' : '';
        $branches = $this->manageBranches();
        $own = $this->ownBatchIds();
        if ($branches === null && $this->access->companyIds('education.attendance.manage') === null) {
            return $q;
        }
        $companies = $this->access->companyIds('education.attendance.manage');

        return $q->where(function ($w) use ($p, $branches, $own, $companies) {
            $w->where(function ($m) use ($p, $branches, $companies) {
                if ($branches !== null) {
                    $m->whereIn($p.'branch_id', $branches ?: [0]);
                }
                if ($companies !== null) {
                    $m->whereIn($p.'company_id', $companies ?: [0]);
                }
            })->orWhereIn($p.'batch_id', $own ?: [0]);
        });
    }

    private function batchesQ(): Builder
    {
        $q = ClassBatch::withoutGlobalScopes();
        $branches = $this->manageBranches();
        $own = $this->ownBatchIds();
        if ($branches === null) {
            return $q;
        }

        return $q->where(fn ($w) => $w->whereIn('branch_id', $branches ?: [0])->orWhereIn('id', $own ?: [0]));
    }

    public function company(string $uuid, string $permission = 'education.attendance.view'): Company
    {
        $c = Company::query()->where('uuid', $uuid)->first() ?: throw new RuleViolation('invalid_company', 'Choose a company.', 422);
        $this->edu->requireWorkspace($c);
        if (! $this->moduleOn($c)) {
            throw new RuleViolation('module_off', 'Student attendance is not switched on for this company.', 403);
        }
        if (! $this->access->can($permission, $c->id) && $this->access->branchIds($permission) === []) {
            throw new RuleViolation('forbidden', 'You are not allowed to do this for this company.', 403);
        }

        return $c;
    }

    /** Module registry says implemented AND the company has it enabled. */
    public function moduleOn(Company $c): bool
    {
        return DB::table('company_modules')->join('modules', 'modules.id', '=', 'company_modules.module_id')
            ->where('company_modules.company_id', $c->id)->where('company_modules.is_enabled', true)->where('modules.key', 'student_attendance')->where('modules.status', 'implemented')->exists();
    }

    private function batch(string $uuid): ClassBatch
    {
        $b = $this->batchesQ()->where('uuid', $uuid)->first();
        if (! $b) {
            throw new RuleViolation('not_found', 'Batch not found.', 404);
        }
        $this->edu->requireWorkspace(Company::query()->findOrFail($b->company_id));

        return $b;
    }

    private function canTake(ClassBatch $b): bool
    {
        if ($this->mayManage($b->company_id, $b->branch_id)) {
            return true;
        }

        return $this->access->can('education.attendance.take', $b->company_id, $b->branch_id) && in_array($b->id, $this->ownBatchIds(), true);
    }

    private function today(): string
    {
        return CarbonImmutable::now('Asia/Dhaka')->toDateString();
    }

    private function date(mixed $v, string $label = 'Date'): string
    {
        $v = trim((string) $v);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw new RuleViolation('invalid_date', "$label is not a valid date.", 422);
        }

        return $v;
    }

    private function slot(mixed $v): string
    {
        $v = $v ?: 'main';
        if (! in_array($v, self::SLOTS, true)) {
            throw new RuleViolation('invalid_slot', 'Choose a valid class session.', 422);
        }

        return $v;
    }

    public static function dayKey(string $date): string
    {
        return strtolower(substr(CarbonImmutable::parse($date, 'Asia/Dhaka')->format('D'), 0, 3));
    }

    private function meetsOn(ClassBatch $b, string $date): bool
    {
        $days = array_filter(explode(',', (string) $b->class_days));

        return in_array(self::dayKey($date), $days, true) && $b->start_date->toDateString() <= $date && (! $b->expected_end_date || $b->expected_end_date->toDateString() >= $date);
    }

    // ------------------------------------------------------------ options and routine

    public function options(Company $c): array
    {
        $manage = $this->access->can('education.attendance.manage', $c->id) || $this->manageBranches() !== [];
        $batches = $this->batchesQ()->where('company_id', $c->id)->whereIn('status', ['planned', 'running', 'completed'])->orderBy('name')->get();
        $own = $this->ownBatchIds();
        $instr = Employee::withoutGlobalScopes()->whereIn('id', $batches->pluck('instructor_employee_id')->filter())->get()->keyBy('id');

        return [
            'can' => ['manage' => $manage, 'take' => $manage || $own !== []],
            'branches' => Branch::query()->where('company_id', $c->id)->where('status', 'active')->whereIn('id', $batches->pluck('branch_id')->unique()->all() ?: [0])->orderBy('name')->get()->map(fn ($b) => ['id' => $b->uuid, 'name' => $b->name, 'name_bn' => $b->name_bn])->values(),
            'courses' => Course::withoutGlobalScopes()->whereIn('id', $batches->pluck('course_id')->unique()->all() ?: [0])->orderBy('name')->get()->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'name_bn' => $x->name_bn])->values(),
            'batches' => $batches->map(fn ($b) => $this->presentBatch($b, $instr, $own))->values(),
            'slots' => self::SLOTS,
        ];
    }

    private function presentBatch(ClassBatch $b, $instr, array $own): array
    {
        $i = $b->instructor_employee_id ? ($instr[$b->instructor_employee_id] ?? null) : null;

        return ['id' => $b->uuid, 'name' => $b->name, 'name_bn' => $b->name_bn ?? null, 'code' => $b->code, 'status' => $b->status, 'mine' => in_array($b->id, $own, true),
            'branch_id' => Branch::query()->whereKey($b->branch_id)->value('uuid'), 'course_id' => Course::withoutGlobalScopes()->whereKey($b->course_id)->value('uuid'),
            'class_days' => array_values(array_filter(explode(',', (string) $b->class_days))), 'time_start' => $b->class_time_start, 'time_end' => $b->class_time_end,
            'instructor' => $i ? ['id' => $i->uuid, 'name' => $i->name, 'name_bn' => $i->name_bn] : null];
    }

    /** Classes scheduled for a date from each running batch's class days and time, with what has been recorded so far. */
    public function routine(Company $c, string $date, ?string $branchUuid = null): array
    {
        $q = $this->batchesQ()->where('company_id', $c->id)->where('status', 'running');
        if ($branchUuid) {
            $q->where('branch_id', Branch::query()->where(['uuid' => $branchUuid, 'company_id' => $c->id])->value('id') ?: 0);
        }
        $out = [];
        $own = $this->ownBatchIds();
        foreach ($q->orderBy('class_time_start')->orderBy('name')->get() as $b) {
            if (! $this->meetsOn($b, $date)) {
                continue;
            }
            $sess = AttendanceSession::query()->where(['batch_id' => $b->id, 'session_date' => $date, 'slot' => 'main'])->first();
            $count = Student::withoutGlobalScopes()->where(['company_id' => $c->id, 'batch_id' => $b->id, 'status' => 'active'])->count();
            $out[] = ['batch' => ['id' => $b->uuid, 'name' => $b->name, 'code' => $b->code], 'time_start' => $b->class_time_start, 'time_end' => $b->class_time_end, 'students' => $count,
                'branch_id' => Branch::query()->whereKey($b->branch_id)->value('uuid'), 'mine' => in_array($b->id, $own, true),
                'state' => $sess?->status ?? 'not_taken', 'session' => $sess?->uuid];
        }

        return $out;
    }

    // ------------------------------------------------------------ roster and saving

    private function rosterStudents(ClassBatch $b)
    {
        return Student::withoutGlobalScopes()->where(['company_id' => $b->company_id, 'batch_id' => $b->id, 'status' => 'active'])->orderBy('student_code')->get();
    }

    private function checkTakeable(ClassBatch $b, string $date): void
    {
        if ($date > $this->today()) {
            throw new RuleViolation('future_date', 'Attendance cannot be taken for a future date.', 422);
        }
        if ($b->start_date->toDateString() > $date) {
            throw new RuleViolation('before_start', 'This batch had not started on that date.', 422);
        }
        if (! in_array($b->status, ['running', 'completed'], true)) {
            throw new RuleViolation('batch_not_running', 'Attendance can be taken only for a running batch.', 422);
        }
    }

    private function findSession(ClassBatch $b, string $date, string $slot): ?AttendanceSession
    {
        return AttendanceSession::query()->where(['batch_id' => $b->id, 'session_date' => $date, 'slot' => $slot])->first();
    }

    /** Roster for the take-attendance screen: the enrolled students, with what was already saved. */
    public function roster(string $batchUuid, string $dateIn, ?string $slotIn): array
    {
        $b = $this->batch($batchUuid);
        $date = $this->date($dateIn);
        $slot = $this->slot($slotIn);
        $s = $this->findSession($b, $date, $slot);
        $recs = $s ? AttendanceRecord::query()->where('session_id', $s->id)->get()->keyBy('student_id') : collect();
        $frozen = $s && in_array($s->status, self::COUNTED, true);
        $students = $frozen
            ? Student::withoutGlobalScopes()->whereIn('id', $recs->keys()->all() ?: [0])->orderBy('student_code')->get()
            : $this->rosterStudents($b);

        return ['batch' => ['id' => $b->uuid, 'name' => $b->name, 'code' => $b->code, 'time_start' => $b->class_time_start, 'time_end' => $b->class_time_end],
            'date' => $date, 'slot' => $slot, 'scheduled' => $this->meetsOn($b, $date), 'can_take' => $this->canTake($b) && (! $frozen), 'can_manage' => $this->mayManage($b->company_id, $b->branch_id),
            'session' => $s ? $this->presentSession($s) : null,
            'students' => $students->map(fn ($st) => ['id' => $st->uuid, 'student_code' => $st->student_code, 'name' => $st->name, 'name_bn' => $st->name_bn, 'has_photo' => (bool) $st->photo_path,
                'status' => $recs[$st->id]->status ?? null, 'note' => $recs[$st->id]->note ?? null])->values()];
    }

    /** Saves a draft, or saves and submits. One session per batch, date and slot: a second save updates the same session. */
    public function save(User $actor, array $in, bool $submit): AttendanceSession
    {
        $b = $this->batch((string) ($in['batch'] ?? ''));
        if (! $this->canTake($b)) {
            throw new RuleViolation('forbidden', 'You can take attendance only for the batches assigned to you.', 403);
        }
        $date = $this->date($in['date'] ?? '');
        $slot = $this->slot($in['slot'] ?? 'main');
        $this->checkTakeable($b, $date);
        $roster = $this->rosterStudents($b)->keyBy('uuid');
        $given = [];
        foreach ((array) ($in['records'] ?? []) as $r) {
            $uuid = (string) ($r['student'] ?? '');
            $status = $r['status'] ?? null;
            if (! isset($roster[$uuid])) {
                throw new RuleViolation('invalid_student', 'A listed student is not enrolled in this batch.', 422);
            }
            if ($status === null || $status === '') {
                continue;
            }
            if (! in_array($status, self::STATUSES, true)) {
                throw new RuleViolation('invalid_status', 'Attendance must be present, absent, late or leave.', 422);
            }
            $note = isset($r['note']) ? mb_substr(trim((string) $r['note']), 0, 255) : null;
            $given[$roster[$uuid]->id] = [$status, $note ?: null];
        }
        if ($roster->isEmpty()) {
            throw new RuleViolation('no_students', 'No active students are enrolled in this batch.', 422);
        }
        if ($submit && count($given) < $roster->count()) {
            throw new RuleViolation('incomplete', 'Mark every student before submitting ('.($roster->count() - count($given)).' left).', 422);
        }

        return DB::transaction(function () use ($actor, $b, $date, $slot, $given, $submit, $in) {
            $s = AttendanceSession::query()->where(['batch_id' => $b->id, 'session_date' => $date, 'slot' => $slot])->lockForUpdate()->first();
            if ($s && in_array($s->status, self::COUNTED, true)) {
                throw new RuleViolation('already_submitted', 'Attendance for this class is already submitted. Ask for a correction instead.', 409);
            }
            if (! $s) {
                try {
                    $s = AttendanceSession::query()->create(['company_id' => $b->company_id, 'branch_id' => $b->branch_id, 'course_id' => $b->course_id, 'batch_id' => $b->id, 'session_date' => $date, 'slot' => $slot,
                        'status' => 'draft', 'instructor_employee_id' => $b->instructor_employee_id, 'taken_by' => $actor->id]);
                } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                    throw new RuleViolation('duplicate', 'Attendance for this class was just started by someone else. Reload and continue.', 409);
                }
            }
            AttendanceRecord::query()->where('session_id', $s->id)->delete();
            foreach ($given as $studentId => [$status, $note]) {
                AttendanceRecord::query()->create(['session_id' => $s->id, 'student_id' => $studentId, 'status' => $status, 'note' => $note]);
            }
            $s->fill(['note' => isset($in['note']) ? mb_substr(trim((string) $in['note']), 0, 255) ?: null : $s->note, 'taken_by' => $s->taken_by ?? $actor->id]);
            if ($submit) {
                $s->fill(['status' => 'submitted', 'submitted_at' => now(), 'review_note' => null]);
            } else {
                $s->status = 'draft';
            }
            $s->save();
            $this->log($submit ? 'education.attendance.submitted' : 'education.attendance.draft_saved', $s, ['records' => count($given)]);

            return $s;
        });
    }

    public function submitDraft(User $actor, string $uuid): AttendanceSession
    {
        $s = $this->session($uuid);
        $b = ClassBatch::withoutGlobalScopes()->findOrFail($s->batch_id);
        if (! $this->canTake($b)) {
            throw new RuleViolation('forbidden', 'You cannot submit this attendance.', 403);
        }
        if (! in_array($s->status, ['draft', 'returned'], true)) {
            throw new RuleViolation('already_submitted', 'Attendance for this class is already submitted.', 409);
        }
        $records = AttendanceRecord::query()->where('session_id', $s->id)->get()->keyBy('student_id');
        $roster = $this->rosterStudents($b);
        if ($roster->isEmpty() || $roster->contains(fn ($st) => ! isset($records[$st->id]))) {
            throw new RuleViolation('incomplete', 'Mark every student before submitting.', 422);
        }
        $s->update(['status' => 'submitted', 'submitted_at' => now(), 'review_note' => null]);
        $this->log('education.attendance.submitted', $s, ['records' => $records->count()]);

        return $s;
    }

    public function review(User $actor, string $uuid, string $decision, ?string $note): AttendanceSession
    {
        $s = $this->session($uuid);
        if (! $this->mayManage($s->company_id, $s->branch_id)) {
            throw new RuleViolation('forbidden', 'Only a manager can review attendance.', 403);
        }
        if ($s->status !== 'submitted') {
            throw new RuleViolation('not_submitted', 'Only a submitted attendance can be reviewed.', 409);
        }
        $note = $note !== null ? mb_substr(trim($note), 0, 255) : null;
        if ($decision === 'return') {
            if (! $note) {
                throw new RuleViolation('note_required', 'Write why the attendance is returned.', 422);
            }
            $s->update(['status' => 'returned', 'review_note' => $note, 'reviewed_by' => $actor->id, 'reviewed_at' => now()]);
        } elseif ($decision === 'approve') {
            $s->update(['status' => 'reviewed', 'review_note' => $note ?: null, 'reviewed_by' => $actor->id, 'reviewed_at' => now()]);
        } else {
            throw new RuleViolation('invalid_decision', 'Choose approve or return.', 422);
        }
        $this->log('education.attendance.'.($decision === 'return' ? 'returned' : 'reviewed'), $s, ['note' => $note]);

        return $s;
    }

    // ------------------------------------------------------------ corrections

    public function requestCorrection(User $actor, string $uuid, string $reason, array $changes): AttendanceCorrection
    {
        $s = $this->session($uuid);
        $b = ClassBatch::withoutGlobalScopes()->findOrFail($s->batch_id);
        if (! $this->canTake($b)) {
            throw new RuleViolation('forbidden', 'You cannot request a correction for this batch.', 403);
        }
        if (! in_array($s->status, self::COUNTED, true)) {
            throw new RuleViolation('not_submitted', 'Only a submitted attendance needs a correction. Edit the draft instead.', 409);
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new RuleViolation('reason_required', 'Write the reason (up to 255 characters).', 422);
        }
        $records = AttendanceRecord::query()->where('session_id', $s->id)->get()->keyBy('student_id');
        $students = Student::withoutGlobalScopes()->whereIn('id', $records->keys()->all() ?: [0])->get()->keyBy('uuid');
        $out = [];
        foreach ($changes as $c) {
            $st = $students[(string) ($c['student'] ?? '')] ?? null;
            $to = $c['status'] ?? null;
            if (! $st || ! in_array($to, self::STATUSES, true)) {
                throw new RuleViolation('invalid_change', 'Each change needs a student of this class and a valid status.', 422);
            }
            $from = $records[$st->id]->status;
            if ($from !== $to) {
                $out[$st->id] = ['student_id' => $st->id, 'student_code' => $st->student_code, 'name' => $st->name, 'from' => $from, 'to' => $to];
            }
        }
        if (! $out) {
            throw new RuleViolation('no_change', 'Nothing is different from the saved attendance.', 422);
        }
        if (AttendanceCorrection::query()->where(['session_id' => $s->id, 'status' => 'pending'])->exists()) {
            throw new RuleViolation('pending_exists', 'A correction for this class is already waiting for review.', 409);
        }
        $c = AttendanceCorrection::query()->create(['company_id' => $s->company_id, 'branch_id' => $s->branch_id, 'session_id' => $s->id, 'requested_by' => $actor->id, 'reason' => $reason, 'changes' => array_values($out), 'status' => 'pending']);
        $this->log('education.attendance.correction_requested', $s, ['changes' => count($out)]);

        return $c;
    }

    public function decideCorrection(User $actor, string $uuid, string $decision, ?string $note): AttendanceCorrection
    {
        $c = $this->correction($uuid);
        if (! $this->mayManage($c->company_id, $c->branch_id)) {
            throw new RuleViolation('forbidden', 'Only a manager can decide a correction.', 403);
        }
        if ($c->status !== 'pending') {
            throw new RuleViolation('decided', 'This correction was already decided.', 409);
        }
        if (! in_array($decision, ['approve', 'reject'], true)) {
            throw new RuleViolation('invalid_decision', 'Choose approve or reject.', 422);
        }
        $note = $note !== null ? mb_substr(trim($note), 0, 255) : null;
        if ($decision === 'reject' && ! $note) {
            throw new RuleViolation('note_required', 'Write why the correction is rejected.', 422);
        }

        return DB::transaction(function () use ($actor, $c, $decision, $note) {
            $s = AttendanceSession::query()->lockForUpdate()->findOrFail($c->session_id);
            if ($decision === 'approve') {
                foreach ((array) $c->changes as $ch) {
                    AttendanceRecord::query()->where(['session_id' => $s->id, 'student_id' => $ch['student_id']])->update(['status' => $ch['to'], 'updated_at' => now()]);
                }
            }
            $c->update(['status' => $decision === 'approve' ? 'approved' : 'rejected', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note]);
            $this->log('education.attendance.correction_'.($decision === 'approve' ? 'approved' : 'rejected'), $s, ['changes' => count((array) $c->changes)]);

            return $c;
        });
    }

    private function correction(string $uuid): AttendanceCorrection
    {
        $c = $this->scoped(AttendanceCorrection::query())->where('uuid', $uuid)->first();
        if ($c) {
            $s = AttendanceSession::query()->find($c->session_id);
            if (! $s || ! $this->scoped(AttendanceSession::query()->whereKey($s->id))->exists()) {
                $c = null;
            }
        }

        return $c ?? throw new RuleViolation('not_found', 'Correction not found.', 404);
    }

    public function corrections(Company $c, ?string $status): array
    {
        $q = AttendanceCorrection::query()->where('company_id', $c->id)->orderByDesc('id')->limit(200);
        if ($status) {
            $q->where('status', $status);
        }
        $rows = $q->get();
        $sessions = AttendanceSession::query()->whereIn('id', $rows->pluck('session_id'))->get()->keyBy('id');
        $users = User::withoutGlobalScopes()->whereIn('id', $rows->pluck('requested_by'))->get()->keyBy('id');

        return $rows->filter(fn ($r) => $this->scoped(AttendanceSession::query()->whereKey($r->session_id))->exists())->map(function ($r) use ($sessions, $users) {
            $s = $sessions[$r->session_id];
            $b = ClassBatch::withoutGlobalScopes()->find($s->batch_id);

            return ['id' => $r->uuid, 'session' => $s->uuid, 'batch' => $b ? ['id' => $b->uuid, 'name' => $b->name, 'code' => $b->code] : null, 'date' => $s->session_date->toDateString(), 'reason' => $r->reason, 'status' => $r->status,
                'requested_by' => $users[$r->requested_by]->name ?? null, 'changes' => $r->changes, 'decision_note' => $r->decision_note, 'created_at' => $r->created_at?->toIso8601String(),
                'can_decide' => $r->status === 'pending' && $this->mayManage($r->company_id, $r->branch_id)];
        })->values()->all();
    }

    // ------------------------------------------------------------ reading sessions

    private function session(string $uuid): AttendanceSession
    {
        $s = $this->scoped(AttendanceSession::query())->where('uuid', $uuid)->first();

        return $s ?? throw new RuleViolation('not_found', 'Attendance not found.', 404);
    }

    public function show(string $uuid): array
    {
        $s = $this->session($uuid);
        $b = ClassBatch::withoutGlobalScopes()->findOrFail($s->batch_id);
        $recs = AttendanceRecord::query()->where('session_id', $s->id)->get();
        $students = Student::withoutGlobalScopes()->whereIn('id', $recs->pluck('student_id'))->orderBy('student_code')->get()->keyBy('id');
        $counts = $recs->countBy('status');

        return $this->presentSession($s) + ['batch' => ['id' => $b->uuid, 'name' => $b->name, 'code' => $b->code], 'can_manage' => $this->mayManage($s->company_id, $s->branch_id), 'can_correct' => $this->canTake($b) && in_array($s->status, self::COUNTED, true),
            'counts' => $this->counts($counts), 'records' => $recs->sortBy(fn ($r) => $students[$r->student_id]->student_code ?? '')->map(fn ($r) => ['student' => $students[$r->student_id]->uuid ?? null, 'student_code' => $students[$r->student_id]->student_code ?? '',
                'name' => $students[$r->student_id]->name ?? '', 'status' => $r->status, 'note' => $r->note])->values()];
    }

    private function counts($countBy): array
    {
        $o = ['present' => (int) ($countBy['present'] ?? 0), 'absent' => (int) ($countBy['absent'] ?? 0), 'late' => (int) ($countBy['late'] ?? 0), 'leave' => (int) ($countBy['leave'] ?? 0)];
        $o['total'] = array_sum($o);
        $o['rate'] = $this->rate($o['present'], $o['late'], $o['absent']);

        return $o;
    }

    public static function rate(int $present, int $late, int $absent): ?float
    {
        $counted = $present + $late + $absent;

        return $counted > 0 ? round(($present + $late) / $counted * 100, 1) : null;
    }

    public function presentSession(AttendanceSession $s): array
    {
        return ['id' => $s->uuid, 'date' => $s->session_date->toDateString(), 'slot' => $s->slot, 'status' => $s->status, 'note' => $s->note, 'review_note' => $s->review_note,
            'submitted_at' => $s->submitted_at?->toIso8601String(), 'reviewed_at' => $s->reviewed_at?->toIso8601String()];
    }

    public function history(Company $c, array $f): array
    {
        $q = $this->scoped(AttendanceSession::query()->where('company_id', $c->id))->orderByDesc('session_date')->orderByDesc('id');
        $this->applyFilters($q, $c, $f, 'edu_attendance_sessions');
        if (! empty($f['status'])) {
            $q->where('status', (string) $f['status']);
        }
        $rows = $q->limit(300)->get();
        $counts = AttendanceRecord::query()->whereIn('session_id', $rows->pluck('id'))->selectRaw('session_id, status, count(*) c')->groupBy('session_id', 'status')->get()->groupBy('session_id');
        $batches = ClassBatch::withoutGlobalScopes()->whereIn('id', $rows->pluck('batch_id'))->get()->keyBy('id');
        $branches = Branch::query()->whereIn('id', $rows->pluck('branch_id'))->get()->keyBy('id');
        $inst = Employee::withoutGlobalScopes()->whereIn('id', $rows->pluck('instructor_employee_id')->filter())->get()->keyBy('id');

        return $rows->map(fn ($s) => $this->presentSession($s) + ['batch' => ['id' => $batches[$s->batch_id]->uuid, 'name' => $batches[$s->batch_id]->name, 'code' => $batches[$s->batch_id]->code], 'branch' => $branches[$s->branch_id]->name ?? null,
            'instructor' => $s->instructor_employee_id ? ($inst[$s->instructor_employee_id]->name ?? null) : null,
            'counts' => $this->counts(($counts[$s->id] ?? collect())->pluck('c', 'status'))])->values()->all();
    }

    /** branch / course / batch / date range filters shared by every list and report. */
    private function applyFilters(Builder $q, Company $c, array $f, string $t): void
    {
        foreach (['branch' => [Branch::class, 'branch_id'], 'course' => [Course::class, 'course_id']] as $k => [$m, $col]) {
            if (! empty($f[$k])) {
                $q->where($t.'.'.$col, $m::withoutGlobalScopes()->where(['uuid' => (string) $f[$k], 'company_id' => $c->id])->value('id') ?: 0);
            }
        }
        if (! empty($f['batch'])) {
            $q->where($t.'.batch_id', ClassBatch::withoutGlobalScopes()->where(['uuid' => (string) $f['batch'], 'company_id' => $c->id])->value('id') ?: 0);
        }
        if (! empty($f['from'])) {
            $q->where($t.'.session_date', '>=', $this->date($f['from'], 'From date'));
        }
        if (! empty($f['to'])) {
            $q->where($t.'.session_date', '<=', $this->date($f['to'], 'To date'));
        }
    }

    // ------------------------------------------------------------ reports

    /** Counted records (submitted or reviewed sessions only) with the standard filters. */
    private function counted(Company $c, array $f): Builder
    {
        $q = AttendanceRecord::query()->join('edu_attendance_sessions as s', 's.id', '=', 'edu_attendance_records.session_id')
            ->where('s.company_id', $c->id)->whereIn('s.status', self::COUNTED);
        $this->scoped($q, 's');
        $this->applyFilters($q, $c, $f, 's');

        return $q;
    }

    private function tally($rows): array
    {
        $by = collect($rows);

        return $this->counts($by->pluck('c', 'status'));
    }

    public function report(Company $c, string $type, array $f): array
    {
        return match ($type) {
            'daily' => $this->daily($c, $f),
            'monthly' => $this->monthly($c, $f),
            'students' => $this->studentWise($c, $f),
            'batches' => $this->grouped($c, $f, 'batch'),
            'courses' => $this->grouped($c, $f, 'course'),
            'instructors' => $this->instructors($c, $f),
            default => throw new RuleViolation('invalid_report', 'Unknown report.', 422),
        };
    }

    private function daily(Company $c, array $f): array
    {
        $date = $this->date($f['date'] ?? $this->today());
        $rows = $this->history($c, ['from' => $date, 'to' => $date] + $f);
        $tot = ['present' => 0, 'absent' => 0, 'late' => 0, 'leave' => 0];
        foreach ($rows as $r) {
            if (in_array($r['status'], self::COUNTED, true)) {
                foreach ($tot as $k => $_) {
                    $tot[$k] += $r['counts'][$k];
                }
            }
        }
        $tot['total'] = array_sum($tot);
        $tot['rate'] = self::rate($tot['present'], $tot['late'], $tot['absent']);

        return ['date' => $date, 'sessions' => $rows, 'totals' => $tot];
    }

    private function monthly(Company $c, array $f): array
    {
        if (empty($f['batch'])) {
            throw new RuleViolation('batch_required', 'Choose a batch for the monthly register.', 422);
        }
        $month = (string) ($f['month'] ?? substr($this->today(), 0, 7));
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new RuleViolation('invalid_date', 'Month must look like 2026-12.', 422);
        }
        $from = $month.'-01';
        $to = CarbonImmutable::parse($from)->endOfMonth()->toDateString();
        $b = $this->batch((string) $f['batch']);
        $sessions = AttendanceSession::query()->where('batch_id', $b->id)->whereBetween('session_date', [$from, $to])->whereIn('status', self::COUNTED)->orderBy('session_date')->orderBy('slot')->get();
        $recs = AttendanceRecord::query()->whereIn('session_id', $sessions->pluck('id'))->get()->groupBy('student_id');
        $students = Student::withoutGlobalScopes()->whereIn('id', $recs->keys()->all())->orderBy('student_code')->get();
        $code = ['present' => 'P', 'absent' => 'A', 'late' => 'L', 'leave' => 'V'];
        $cols = $sessions->map(fn ($s) => ['key' => $s->uuid, 'date' => $s->session_date->toDateString(), 'slot' => $s->slot])->values();
        $rows = $students->map(function ($st) use ($recs, $sessions, $code) {
            $by = $recs[$st->id]->keyBy('session_id');
            $cells = [];
            $n = ['present' => 0, 'absent' => 0, 'late' => 0, 'leave' => 0];
            foreach ($sessions as $s) {
                $r = $by[$s->id] ?? null;
                $cells[$s->uuid] = $r ? $code[$r->status] : '';
                if ($r) {
                    $n[$r->status]++;
                }
            }

            return ['student' => $st->uuid, 'student_code' => $st->student_code, 'name' => $st->name, 'cells' => $cells] + $n + ['rate' => self::rate($n['present'], $n['late'], $n['absent'])];
        })->values();

        return ['month' => $month, 'batch' => ['id' => $b->uuid, 'name' => $b->name], 'columns' => $cols, 'rows' => $rows];
    }

    private function studentWise(Company $c, array $f): array
    {
        $rows = $this->counted($c, $f)->selectRaw('edu_attendance_records.student_id, edu_attendance_records.status, count(*) c')->groupBy('edu_attendance_records.student_id', 'edu_attendance_records.status')->get()->groupBy('student_id');
        $students = Student::withoutGlobalScopes()->whereIn('id', $rows->keys()->all())->get()->keyBy('id');
        $batches = ClassBatch::withoutGlobalScopes()->whereIn('id', $students->pluck('batch_id')->filter())->get()->keyBy('id');

        return $rows->map(fn ($g, $id) => ['student' => $students[$id]->uuid, 'student_code' => $students[$id]->student_code, 'name' => $students[$id]->name, 'batch' => $batches[$students[$id]->batch_id]->name ?? null] + $this->tally($g))
            ->sortBy('student_code')->values()->all();
    }

    private function grouped(Company $c, array $f, string $by): array
    {
        $col = $by === 'batch' ? 's.batch_id' : 's.course_id';
        $rows = $this->counted($c, $f)->selectRaw("$col as gid, edu_attendance_records.status, count(*) c, count(distinct edu_attendance_records.student_id) u")->groupBy('gid', 'edu_attendance_records.status')->get()->groupBy('gid');
        $names = $by === 'batch' ? ClassBatch::withoutGlobalScopes()->whereIn('id', $rows->keys()->all())->get()->keyBy('id') : Course::withoutGlobalScopes()->whereIn('id', $rows->keys()->all())->get()->keyBy('id');

        return $rows->map(fn ($g, $id) => ['id' => $names[$id]->uuid, 'name' => $names[$id]->name, 'code' => $names[$id]->code ?? null, 'students' => (int) $g->max('u')] + $this->tally($g))->sortBy('name')->values()->all();
    }

    /** Per instructor: classes that should have been taken in the period, how many were submitted, and how many are missing. */
    private function instructors(Company $c, array $f): array
    {
        $from = $this->date($f['from'] ?? CarbonImmutable::now('Asia/Dhaka')->startOfMonth()->toDateString(), 'From date');
        $to = min($this->date($f['to'] ?? $this->today(), 'To date'), $this->today());
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 93) {
            throw new RuleViolation('range_too_long', 'Choose a period of up to three months.', 422);
        }
        $q = $this->batchesQ()->where('company_id', $c->id)->whereIn('status', ['running', 'completed']);
        if (! empty($f['branch'])) {
            $q->where('branch_id', Branch::query()->where(['uuid' => (string) $f['branch'], 'company_id' => $c->id])->value('id') ?: 0);
        }
        $batches = $q->get();
        $sess = AttendanceSession::query()->whereIn('batch_id', $batches->pluck('id'))->whereBetween('session_date', [$from, $to])->where('slot', 'main')->get()->groupBy('batch_id');
        $emps = Employee::withoutGlobalScopes()->whereIn('id', $batches->pluck('instructor_employee_id')->filter())->get()->keyBy('id');
        $out = [];
        foreach ($batches as $b) {
            $key = $b->instructor_employee_id ?: 0;
            $out[$key] ??= ['instructor' => $key ? ($emps[$key]->name ?? '—') : null, 'scheduled' => 0, 'submitted' => 0, 'draft' => 0, 'missing' => 0];
            $got = ($sess[$b->id] ?? collect())->keyBy(fn ($s) => $s->session_date->toDateString());
            for ($d = CarbonImmutable::parse($from); $d->toDateString() <= $to; $d = $d->addDay()) {
                $ds = $d->toDateString();
                if (! $this->meetsOn($b, $ds)) {
                    continue;
                }
                $out[$key]['scheduled']++;
                $s = $got[$ds] ?? null;
                if ($s && in_array($s->status, self::COUNTED, true)) {
                    $out[$key]['submitted']++;
                } elseif ($s) {
                    $out[$key]['draft']++;
                } else {
                    $out[$key]['missing']++;
                }
            }
        }

        return array_values(array_filter($out, fn ($r) => $r['scheduled'] > 0));
    }

    // ------------------------------------------------------------ dashboard

    /** Real attendance figures for a company (and optionally one branch) on a date. Reused by the Education dashboard. */
    public function dashboard(Company $c, ?Branch $branch, ?string $dateIn = null): array
    {
        $date = $dateIn ? $this->date($dateIn) : $this->today();
        $f = ['from' => $date, 'to' => $date] + ($branch ? ['branch' => $branch->uuid] : []);
        $routine = $this->routine($c, $date, $branch?->uuid);
        $rows = $this->counted($c, $f)->selectRaw('edu_attendance_records.status, count(*) c, count(distinct edu_attendance_records.student_id) u')->groupBy('edu_attendance_records.status')->get();
        $records = $this->counts($rows->pluck('c', 'status'));
        $students = ['present' => (int) ($rows->firstWhere('status', 'present')->u ?? 0), 'absent' => (int) ($rows->firstWhere('status', 'absent')->u ?? 0), 'late' => (int) ($rows->firstWhere('status', 'late')->u ?? 0), 'leave' => (int) ($rows->firstWhere('status', 'leave')->u ?? 0)];
        $month = ['from' => substr($date, 0, 7).'-01', 'to' => $date] + ($branch ? ['branch' => $branch->uuid] : []);
        $wise = fn (string $by) => $this->grouped($c, $month, $by);
        $branchRows = $this->counted($c, $month)->selectRaw('s.branch_id as bid, edu_attendance_records.status, count(*) c')->groupBy('bid', 'edu_attendance_records.status')->get()->groupBy('bid');
        $branchNames = Branch::query()->whereIn('id', $branchRows->keys()->all())->get()->keyBy('id');

        return ['date' => $date, 'classes_today' => count($routine), 'pending' => count(array_filter($routine, fn ($r) => ! in_array($r['state'], self::COUNTED, true))),
            'records' => $records, 'students' => $students, 'rate' => $records['rate'], 'routine' => $routine,
            'batch_wise' => $wise('batch'), 'branch_wise' => $branchRows->map(fn ($g, $id) => ['id' => $branchNames[$id]->uuid ?? null, 'name' => $branchNames[$id]->name ?? '—', 'name_bn' => $branchNames[$id]->name_bn ?? null] + $this->tally($g))->values()->all(),
            'pending_corrections' => AttendanceCorrection::query()->where(['company_id' => $c->id, 'status' => 'pending'])->whereIn('session_id', $this->scoped(AttendanceSession::query()->where('company_id', $c->id))->pluck('id'))->count(),
            'awaiting_review' => $this->scoped(AttendanceSession::query()->where(['company_id' => $c->id, 'status' => 'submitted']))->count()];
    }

    /** Is the user allowed to see attendance for this company at all? Used by the Education dashboard. */
    public function visibleTo(Company $c): bool
    {
        return $this->moduleOn($c) && ($this->access->can('education.attendance.view', $c->id) || $this->access->branchIds('education.attendance.view') !== [] || $this->access->can('education.attendance.take', $c->id) || $this->access->branchIds('education.attendance.take') !== []);
    }
}
