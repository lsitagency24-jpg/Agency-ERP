<?php

namespace App\Services\Education;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\ClassBatch;
use App\Models\Company;
use App\Models\Course;
use App\Models\CrmLead;
use App\Models\CrmSource;
use App\Models\Invoice;
use App\Models\SimpleAccount;
use App\Models\SimplePayment;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Crm\CrmService;
use App\Services\SimpleAccounts\InvoiceService;
use App\Support\Access\AccessService;
use App\Support\Money;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Admission and student profile. Money is never stored here: the course fee becomes ONE issued invoice (Phase 06) and every
 * payment is a normal receipt allocated to it, so accounts, receivables and the CEO overview stay the single source of truth.
 * The lead source reaches the CRM dashboards because the lead is marked Enrolled (or created from the chosen source).
 */
class StudentService
{
    public function __construct(private AccessService $access, private AuditLogger $audit, private InvoiceService $billing, private CrmService $crm, private EducationService $edu) {}

    private function log(string $action, Student $s, array $new = []): void
    {
        $this->audit->record($action, ['company_id' => $s->company_id, 'branch_id' => $s->branch_id, 'subject_type' => 'student', 'subject_id' => $s->uuid, 'new' => $new]);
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

    private function date(mixed $v, string $label, bool $req = false, bool $notFuture = false): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            if ($req) {
                throw new RuleViolation('invalid_date', "$label is required.", 422);
            }

            return null;
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw new RuleViolation('invalid_date', "$label is not a valid date.", 422);
        }
        if ((int) substr($v, 0, 4) < 1940 || (int) substr($v, 0, 4) > 2100) {
            throw new RuleViolation('invalid_date', "$label has an impossible year (".substr($v, 0, 4)."). Check the year.", 422);
        }
        if ($notFuture && $v > CarbonImmutable::now('Asia/Dhaka')->toDateString()) {
            throw new RuleViolation('invalid_date', "$label cannot be in the future.", 422);
        }

        return $v;
    }

    private function money(mixed $v, string $label): int
    {
        try {
            return Money::parse(is_numeric($v) ? (string) $v : ($v === null ? null : (string) $v));
        } catch (\InvalidArgumentException) {
            throw new RuleViolation('invalid_amount', "$label must be an amount with up to 2 decimals.", 422);
        }
    }

    private function phone(mixed $v, bool $req, string $label): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            if ($req) {
                throw new RuleViolation('invalid_phone', "$label is required.", 422);
            }

            return null;
        }
        if (! Phone::normalize($v)) {
            throw new RuleViolation('invalid_phone', "$label is not a valid phone number.", 422);
        }

        return Phone::display(Phone::normalize($v));
    }

    private function nextCode(Company $c): string
    {
        $prefix = (string) (config('lsit.student_prefix')[$c->code] ?? 'STD');
        $max = 0;
        foreach (Student::withoutGlobalScopes()->where('company_id', $c->id)->where('student_code', 'like', $prefix.'-%')->pluck('student_code') as $code) {
            $n = substr((string) $code, strlen($prefix) + 1);
            if (ctype_digit($n)) {
                $max = max($max, (int) $n);
            }
        }
        do {
            $code = $prefix.'-'.str_pad((string) ++$max, 4, '0', STR_PAD_LEFT);
        } while (Student::withoutGlobalScopes()->where('company_id', $c->id)->where('student_code', $code)->exists());

        return $code;
    }

    private function course(Company $c, Branch $b, string $uuid): Course
    {
        $course = Course::query()->where(['uuid' => $uuid, 'company_id' => $c->id])->first();
        if (! $course || $course->status !== 'active') {
            throw new RuleViolation('invalid_course', 'Choose an active course of this company.', 422);
        }
        if (! $course->all_branches && ! DB::table('course_branches')->where(['course_id' => $course->id, 'branch_id' => $b->id])->exists()) {
            throw new RuleViolation('invalid_course', 'This course is not taught at the chosen branch.', 422);
        }

        return $course;
    }

    private function batch(Company $c, Branch $b, Course $course, ?string $uuid): ?ClassBatch
    {
        if (! $uuid) {
            return null;
        }
        $batch = ClassBatch::query()->where(['uuid' => $uuid, 'company_id' => $c->id])->first();
        if (! $batch || $batch->branch_id !== $b->id || $batch->course_id !== $course->id || ! in_array($batch->status, ['planned', 'running'], true)) {
            throw new RuleViolation('invalid_batch', 'Choose a planned or running batch of this course at this branch.', 422);
        }

        return $batch;
    }

    private function personal(array $in): array
    {
        $gender = $in['gender'] ?? null;
        if ($gender !== null && $gender !== '' && ! in_array($gender, ['male', 'female', 'other'], true)) {
            throw new RuleViolation('invalid_gender', 'Gender must be male, female or other.', 422);
        }
        $email = $this->text($in['email'] ?? '', 160, false, 'Email');
        if ($email !== null && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuleViolation('invalid_email', 'Email is not valid.', 422);
        }

        return ['name' => $this->text($in['name'] ?? '', 160, true, 'Student name'), 'name_bn' => $this->text($in['name_bn'] ?? '', 160), 'father_name' => $this->text($in['father_name'] ?? '', 160),
            'mother_name' => $this->text($in['mother_name'] ?? '', 160), 'address' => $this->text($in['address'] ?? '', 255), 'date_of_birth' => $this->date($in['date_of_birth'] ?? '', 'Date of birth', false, true),
            'gender' => $gender ?: null, 'religion' => $this->text($in['religion'] ?? '', 30), 'mobile' => $this->phone($in['mobile'] ?? '', true, 'Mobile number'),
            'guardian_mobile' => $this->phone($in['guardian_mobile'] ?? '', false, 'Guardian mobile'), 'email' => $email, 'education' => $this->text($in['education'] ?? '', 160), 'st_batch' => $this->text($in['st_batch'] ?? '', 60)];
    }

    private function storePhoto(Student $s, ?UploadedFile $photo): void
    {
        if (! $photo) {
            return;
        }
        if (! $photo->isValid() || ! in_array($photo->getMimeType(), ['image/jpeg', 'image/png', 'image/webp'], true) || $photo->getSize() > 3 * 1024 * 1024) {
            throw new RuleViolation('invalid_photo', 'The photo must be a JPG, PNG or WEBP image up to 3 MB.', 422);
        }
        $old = $s->photo_path;
        $path = $photo->storeAs('students/'.$s->company_id, $s->uuid.'-'.bin2hex(random_bytes(4)).'.'.($photo->getMimeType() === 'image/png' ? 'png' : ($photo->getMimeType() === 'image/webp' ? 'webp' : 'jpg')), 'local');
        $s->forceFill(['photo_path' => $path])->save();
        if ($old) {
            Storage::disk('local')->delete($old);
        }
    }

    /** Company gate that also accepts branch-only grants; the branch itself is checked again where it matters. */
    public function companyFor(string $uuid, string $permission): Company
    {
        $c = Company::query()->where('uuid', $uuid)->first() ?: throw new RuleViolation('invalid_company', 'Choose a company.', 422);
        $this->edu->requireWorkspace($c);
        if (! $this->access->can($permission, $c->id) && $this->access->branchIds($permission) === []) {
            throw new RuleViolation('forbidden', 'You are not allowed to do this for this company.', 403);
        }

        return $c;
    }

    public function admit(User $actor, array $in, ?UploadedFile $photo = null): Student
    {
        $c = $this->companyFor((string) ($in['company'] ?? ''), 'education.student.manage');
        $b = Branch::query()->where(['uuid' => (string) ($in['branch'] ?? ''), 'company_id' => $c->id])->first();
        if (! $b || $b->status !== 'active') {
            throw new RuleViolation('invalid_branch', 'Choose an active branch of this company.', 422);
        }
        if (! $this->access->can('education.student.manage', $c->id, $b->id)) {
            throw new RuleViolation('forbidden', 'You are not allowed to admit students at this branch.', 403);
        }
        $p = $this->personal($in);
        $course = $this->course($c, $b, (string) ($in['course'] ?? ''));
        $batch = $this->batch($c, $b, $course, ($in['batch'] ?? null) ?: null);
        $date = $this->date($in['admission_date'] ?? '', 'Admission date', true, true);
        $fee = (($in['fee'] ?? '') === '' || ($in['fee'] ?? null) === null) ? (int) $course->fee_minor : $this->money($in['fee'], 'Course fee');
        $paid = $this->money($in['paid'] ?? '0', 'Advance / paid');
        if ($paid > $fee) {
            throw new RuleViolation('overpaid', 'The advance cannot be more than the course fee.', 422);
        }
        $next = $this->date($in['next_payment_date'] ?? '', 'Next payment date');
        if ($next !== null && $next < $date) {
            throw new RuleViolation('invalid_date', 'The next payment date cannot be before the admission date.', 422);
        }
        if ($paid > 0 && (empty($in['account_id']) || empty($in['payment_method']))) {
            throw new RuleViolation('account_required', 'Choose the account and the payment method that received the advance.', 422);
        }
        $source = null;
        if (! empty($in['source'])) {
            $source = CrmSource::query()->where(['uuid' => (string) $in['source'], 'company_id' => $c->id])->first();
            if (! $source || $source->status !== 'active') {
                throw new RuleViolation('invalid_source', 'Choose an active lead source.', 422);
            }
        }
        if (empty($in['confirm_duplicate']) && Student::query()->where(['company_id' => $c->id, 'course_id' => $course->id, 'mobile' => $p['mobile']])->where('status', 'active')->exists()) {
            throw new RuleViolation('duplicate_student', 'A student with this mobile number is already admitted to this course.', 409);
        }
        $given = $this->text($in['student_code'] ?? '', 40);
        if ($given !== null) {
            $given = strtoupper($given);
            if (! preg_match('/^[A-Z0-9][A-Z0-9._-]{0,39}$/', $given)) {
                throw new RuleViolation('invalid_code', 'Student ID may contain letters, numbers, dot, dash and underscore only.', 422);
            }
            if (Student::withoutGlobalScopes()->where(['company_id' => $c->id, 'student_code' => $given])->exists()) {
                throw new RuleViolation('duplicate', 'This student ID is already used.', 409);
            }
        }

        $student = DB::transaction(function () use ($actor, $c, $b, $in, $p, $course, $batch, $date, $fee, $paid, $next, $source, $given) {
            $code = $given ?? $this->nextCode($c);
            $partyId = null;
            $invoiceId = null;
            if ($fee > 0) {
                $party = $this->billing->saveParty($actor, ['company' => $c->uuid, 'branch' => $b->uuid, 'type' => 'customer', 'name' => $p['name'].' ('.$code.')', 'phone' => $p['mobile'], 'address' => $p['address']], null, true);
                $inv = $this->billing->saveInvoice($actor, ['company' => $c->uuid, 'branch' => $b->uuid, 'party' => $party->uuid, 'invoice_date' => $date, 'due_date' => $next,
                    'reference' => $code, 'items' => [['description' => $course->name.' - course fee ('.$p['name'].')', 'quantity' => '1', 'unit_price' => Money::format($fee)]], 'idempotency_key' => 'admission:'.bin2hex(random_bytes(8))]);
                $inv = $this->billing->issue($actor, $inv);
                $partyId = $party->id;
                $invoiceId = $inv->id;
                if ($paid > 0) {
                    $this->billing->receive($actor, ['company' => $c->uuid, 'branch' => $b->uuid, 'party' => $party->uuid, 'received_on' => $date, 'amount' => Money::format($paid), 'account_id' => $in['account_id'],
                        'payment_method' => $in['payment_method'], 'reference' => $code, 'note' => 'Admission advance', 'allocations' => [['invoice' => $inv->uuid, 'amount' => Money::format($paid)]], 'idempotency_key' => 'admission-pay:'.$inv->uuid]);
                }
            }
            $student = Student::query()->create($p + ['company_id' => $c->id, 'branch_id' => $b->id, 'student_code' => $code, 'course_id' => $course->id, 'batch_id' => $batch?->id, 'admission_date' => $date,
                'source_id' => $source?->id, 'party_id' => $partyId, 'invoice_id' => $invoiceId, 'fee_minor' => $fee, 'next_payment_date' => $next, 'status' => 'active', 'created_by' => $actor->id]);
            $lead = $this->crm->enrollFromAdmission($actor, $c, $b, ['lead' => $in['lead'] ?? null, 'source' => $source?->uuid, 'name' => $p['name'], 'phone' => $p['mobile'], 'area' => $p['address'], 'course' => $course->uuid, 'ref' => $student->uuid, 'code' => $code]);
            if ($lead) {
                $student->forceFill(['lead_id' => $lead->id, 'source_id' => $source?->id ?? $lead->source_id])->save();
            }
            $this->log('education.student.admitted', $student, ['code' => $code, 'course' => $course->code, 'fee' => Money::format($fee), 'advance' => Money::format($paid)]);

            return $student;
        });
        $this->storePhoto($student, $photo);

        return $student->refresh();
    }

    public function find(string $uuid): Student
    {
        return Student::query()->where('uuid', $uuid)->first() ?: throw new RuleViolation('not_found', 'Student not found.', 404);
    }

    public function update(User $actor, Student $s, array $in, ?UploadedFile $photo = null): Student
    {
        if (! $this->access->can('education.student.manage', $s->company_id, $s->branch_id)) {
            throw new RuleViolation('forbidden', 'You are not allowed to change this student.', 403);
        }
        $base = $s->only(['name', 'name_bn', 'father_name', 'mother_name', 'address', 'gender', 'religion', 'mobile', 'guardian_mobile', 'email', 'education', 'st_batch']);
        $base['date_of_birth'] = $s->date_of_birth?->toDateString();
        // A status-only, batch-only or payment-date-only change must not fail because an OLD stored value no longer passes today's rules.
        $data = array_intersect_key($in, $base) === [] ? [] : $this->personal(array_merge($base, array_map(fn ($v) => $v ?? '', array_intersect_key($in, $base))));
        if (array_key_exists('batch', $in)) {
            $course = Course::query()->findOrFail($s->course_id);
            $data['batch_id'] = $this->batch(Company::query()->findOrFail($s->company_id), Branch::query()->findOrFail($s->branch_id), $course, $in['batch'] ?: null)?->id;
        }
        if (array_key_exists('next_payment_date', $in)) {
            $data['next_payment_date'] = $this->date($in['next_payment_date'], 'Next payment date');
        }
        if (! empty($in['status'])) {
            if (! in_array($in['status'], ['active', 'completed', 'dropped'], true)) {
                throw new RuleViolation('invalid_status', 'Status must be active, completed or dropped.', 422);
            }
            $data['status'] = $in['status'];
        }
        DB::transaction(function () use ($s, $data) {
            $s->update($data);
            $this->log('education.student.updated', $s);
        });
        $this->storePhoto($s, $photo);

        return $s->refresh();
    }

    /** Collects a later fee instalment against the student's invoice (a normal receipt; cannot exceed the due). */
    public function collect(User $actor, Student $s, array $in): Student
    {
        if (! $this->access->can('education.student.manage', $s->company_id, $s->branch_id)) {
            throw new RuleViolation('forbidden', 'You are not allowed to record payments for this student.', 403);
        }
        $inv = $s->invoice_id ? Invoice::query()->find($s->invoice_id) : null;
        if (! $inv) {
            throw new RuleViolation('no_fee', 'This student has no fee invoice.', 409);
        }
        $amount = $this->money($in['amount'] ?? null, 'Amount');
        $due = (int) $inv->total_minor - $this->billing->paidOn($inv);
        if ($amount <= 0) {
            throw new RuleViolation('invalid_amount', 'Enter an amount.', 422);
        }
        if ($amount > $due) {
            throw new RuleViolation('over_due', 'The amount is more than the remaining due ('.Money::format($due).').', 422);
        }
        if (empty($in['account_id']) || empty($in['payment_method'])) {
            throw new RuleViolation('account_required', 'Choose the account and the payment method that received the money.', 422);
        }
        $c = Company::query()->findOrFail($s->company_id);
        $b = Branch::query()->findOrFail($s->branch_id);
        $party = \App\Models\FinancialParty::query()->findOrFail($s->party_id);
        DB::transaction(function () use ($actor, $s, $in, $amount, $c, $b, $party, $inv) {
            $this->billing->receive($actor, ['company' => $c->uuid, 'branch' => $b->uuid, 'party' => $party->uuid, 'received_on' => $this->date($in['received_on'] ?? CarbonImmutable::now('Asia/Dhaka')->toDateString(), 'Payment date', true, true),
                'amount' => Money::format($amount), 'account_id' => $in['account_id'], 'payment_method' => $in['payment_method'], 'reference' => $s->student_code, 'note' => $this->text($in['note'] ?? '', 200),
                'allocations' => [['invoice' => $inv->uuid, 'amount' => Money::format($amount)]], 'idempotency_key' => ($in['idempotency_key'] ?? null) ?: null]);
            $this->log('education.student.payment', $s, ['amount' => Money::format($amount)]);
        });

        return $s->refresh();
    }

    // ------------------------------------------------------------ reading

    private function money3(Student $s): array
    {
        $inv = $s->invoice_id ? Invoice::query()->find($s->invoice_id) : null;
        $paid = $inv ? $this->billing->paidOn($inv) : 0;
        $total = $inv ? (int) $inv->total_minor : (int) $s->fee_minor;

        return [$total, $paid, max(0, $total - $paid), $inv];
    }

    public function present(Student $s, bool $detail = false): array
    {
        [$fee, $paid, $due, $inv] = $this->money3($s);
        $course = Course::query()->find($s->course_id);
        $batch = $s->batch_id ? ClassBatch::query()->find($s->batch_id) : null;
        $source = $s->source_id ? CrmSource::query()->find($s->source_id) : null;
        $out = ['id' => $s->uuid, 'student_code' => $s->student_code, 'name' => $s->name, 'name_bn' => $s->name_bn, 'mobile' => $s->mobile, 'status' => $s->status, 'admission_date' => $s->admission_date->toDateString(),
            'course' => $course ? ['id' => $course->uuid, 'name' => $course->name, 'name_bn' => $course->name_bn, 'code' => $course->code] : null,
            'batch' => $batch ? ['id' => $batch->uuid, 'name' => $batch->name, 'name_bn' => $batch->name_bn] : null,
            'source' => $source ? ['id' => $source->uuid, 'name' => $source->name, 'name_bn' => $source->name_bn] : null,
            'fee' => Money::format($fee), 'paid' => Money::format($paid), 'due' => Money::format($due), 'next_payment_date' => $s->next_payment_date?->toDateString(), 'has_photo' => (bool) $s->photo_path];
        if (! $detail) {
            return $out;
        }
        $branch = Branch::query()->find($s->branch_id);
        $lead = $s->lead_id ? CrmLead::withoutGlobalScopes()->find($s->lead_id) : null;
        $pays = $inv && $inv->entry_id ? SimplePayment::query()->where('simple_entry_id', $inv->entry_id)->orderBy('paid_on')->orderBy('id')->get()
            ->map(fn ($p) => ['id' => $p->uuid, 'paid_on' => $p->paid_on->toDateString(), 'amount' => Money::format((int) $p->amount_minor), 'method' => $p->payment_method, 'note' => $p->note])->values() : [];

        return $out + ['company' => Company::query()->whereKey($s->company_id)->value('uuid'), 'branch' => $branch ? ['id' => $branch->uuid, 'name' => $branch->name, 'name_bn' => $branch->name_bn] : null, 'father_name' => $s->father_name, 'mother_name' => $s->mother_name, 'address' => $s->address,
            'date_of_birth' => $s->date_of_birth?->toDateString(), 'gender' => $s->gender, 'religion' => $s->religion, 'guardian_mobile' => $s->guardian_mobile, 'email' => $s->email, 'education' => $s->education, 'st_batch' => $s->st_batch,
            'lead' => $lead ? ['id' => $lead->uuid, 'lead_no' => $lead->lead_no] : null, 'invoice' => $inv ? ['id' => $inv->uuid, 'number' => $inv->number] : null, 'payments' => $pays];
    }

    public function accountsFor(Company $c): array
    {
        if (! $this->access->can('education.student.manage', $c->id) && $this->access->branchIds('education.student.manage') === []) {
            return [];
        }

        return SimpleAccount::query()->where('company_id', $c->id)->where('status', 'active')->where('currency', $c->functional_currency ?: 'BDT')->orderBy('name')->get()
            ->map(fn ($a) => ['id' => $a->uuid, 'name' => $a->name, 'name_bn' => $a->name_bn, 'type' => $a->type, 'branch_id' => $a->branch_id ? Branch::query()->whereKey($a->branch_id)->value('uuid') : null])->values()->all();
    }
}
