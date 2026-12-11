<?php

namespace App\Services\Education\Certificates;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\Certificate;
use App\Models\CertificateCorrection;
use App\Models\CertificateSequence;
use App\Models\CertificateTemplate;
use App\Models\CertificateTemplateVersion;
use App\Models\Company;
use App\Models\Course;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Crm\CrmReportService;
use App\Services\Education\EducationService;
use App\Support\Access\AccessService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use setasign\Fpdi\Tcpdf\Fpdi;

/**
 * Certificates (LSIT-010F-02). Lifecycle: draft -> awaiting_approval -> issued -> (superseded | revoked).
 * Rules: the certificate number and public token are assigned only at issue, inside one transaction with the PDF;
 * the printed data is an immutable snapshot; download/reprint serves the stored PDF; a correction creates a NEW certificate
 * and supersedes the old one; revocation changes the public status at once. Fees never block a certificate.
 * Every query is scoped here (company and the branches the user holds the permission for).
 */
class CertificateService
{
    public const LIVE = ['draft', 'awaiting_approval', 'issued'];
    public const MASTER = 'resource:certificate/master-v1.pdf';
    public const DISK = 'local';
    public const DEFAULT_POLICY = ['require_approval' => false, 'allow_manual_confirmation' => true, 'require_completed_or_pass' => true];
    public const CORRECTABLE = ['name', 'father', 'mother', 'dob'];

    public function __construct(private AccessService $access, private AuditLogger $audit, private EducationService $edu, private CertificatePdf $pdf) {}

    // ------------------------------------------------------------ scope

    public function me(): User
    {
        return $this->access->user() ?? throw new RuleViolation('forbidden', 'Sign in again.', 403);
    }

    public function today(): string
    {
        return CarbonImmutable::now('Asia/Dhaka')->toDateString();
    }

    public function moduleOn(Company $c): bool
    {
        return DB::table('company_modules')->join('modules', 'modules.id', '=', 'company_modules.module_id')
            ->where('company_modules.company_id', $c->id)->where('company_modules.is_enabled', true)->where('modules.key', 'certificates')->where('modules.status', 'implemented')->exists();
    }

    public function company(string $uuid, string $permission = 'education.certificate.view'): Company
    {
        $c = Company::query()->where('uuid', $uuid)->first() ?: throw new RuleViolation('invalid_company', 'Choose a company.', 422);
        $this->edu->requireWorkspace($c);
        if (! $this->moduleOn($c)) {
            throw new RuleViolation('module_off', 'Certificates are not switched on for this company.', 403);
        }
        if (! $this->access->can($permission, $c->id) && $this->access->branchIds($permission) === []) {
            throw new RuleViolation('forbidden', 'You are not allowed to do this for this company.', 403);
        }

        return $c;
    }

    /** Company + branch rule for a query holding company_id and branch_id. */
    public function scoped($q, string $permission = 'education.certificate.view', ?string $table = null)
    {
        $p = $table ? $table.'.' : '';
        $b = $this->access->branchIds($permission);
        $c = $this->access->companyIds($permission);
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

    public function cert(string $uuid, string $permission = 'education.certificate.view'): Certificate
    {
        $c = $this->scoped(Certificate::query(), $permission)->where('uuid', $uuid)->first();

        return $c ?: throw new RuleViolation('not_found', 'Certificate not found.', 404);
    }

    private function allow(string $p, Certificate $c): void
    {
        if (! $this->access->can($p, $c->company_id, $c->branch_id)) {
            throw new RuleViolation('forbidden', 'You are not allowed to do this.', 403);
        }
    }

    private function log(string $action, Certificate $c, array $new = [], ?string $note = null): void
    {
        $this->audit->record('certificate.'.$action, ['company_id' => $c->company_id, 'branch_id' => $c->branch_id, 'subject_type' => 'certificate', 'subject_id' => $c->uuid, 'new' => $new]);
        DB::table('edu_certificate_events')->insert(['certificate_id' => $c->id, 'action' => $action, 'user_id' => $this->access->user()?->id, 'note' => $note ? mb_substr($note, 0, 255) : null, 'created_at' => now()]);
    }

    // ------------------------------------------------------------ settings, template, numbering

    public function policy(Company $c): array
    {
        $row = CertificateSequence::query()->where('company_id', $c->id)->first();

        return array_merge(self::DEFAULT_POLICY, $row?->policy ?? []);
    }

    private function sequence(Company $c): CertificateSequence
    {
        return CertificateSequence::query()->firstOrCreate(['company_id' => $c->id], ['prefix' => 'LSIT', 'padding' => 6, 'next_number' => 1]);
    }

    public function settings(Company $c): array
    {
        $s = $this->sequence($c);
        $v = $this->activeVersion($c);

        return ['prefix' => $s->prefix, 'padding' => (int) $s->padding, 'next_number' => (int) $s->next_number, 'policy' => $this->policy($c),
            'template' => ['version' => $v->version, 'locked' => (bool) $v->is_locked, 'source' => $v->source, 'sha256' => $v->sha256, 'fields' => $v->layout['fields'] ?? [], 'qr' => $v->layout['qr'] ?? null]];
    }

    public function saveSettings(Company $c, array $in): array
    {
        $this->requireCan('education.certificate.numbering', $c);
        $s = $this->sequence($c);
        $prefix = strtoupper(trim((string) ($in['prefix'] ?? $s->prefix)));
        if (! preg_match('/^[A-Z0-9]{1,12}$/', $prefix)) {
            throw new RuleViolation('invalid_prefix', 'The prefix may hold 1 to 12 letters or digits.', 422);
        }
        $pad = (int) ($in['padding'] ?? $s->padding);
        if ($pad < 4 || $pad > 10) {
            throw new RuleViolation('invalid_padding', 'The number length must be 4 to 10.', 422);
        }
        $policy = $this->policy($c);
        foreach (array_keys(self::DEFAULT_POLICY) as $k) {
            if (isset($in['policy'][$k])) {
                $policy[$k] = (bool) $in['policy'][$k];
            }
        }
        $s->update(['prefix' => $prefix, 'padding' => $pad, 'policy' => $policy]);
        $this->audit->record('certificate.settings', ['company_id' => $c->id, 'subject_type' => 'certificate_settings', 'subject_id' => (string) $c->uuid, 'new' => ['prefix' => $prefix, 'padding' => $pad, 'policy' => $policy]]);

        return $this->settings($c);
    }

    private function requireCan(string $p, Company $c): void
    {
        if (! $this->access->can($p, $c->id)) {
            throw new RuleViolation('forbidden', 'You are not allowed to do this.', 403);
        }
    }

    /** The company's active template version; the locked built-in master is created on first use. */
    public function activeVersion(Company $c): CertificateTemplateVersion
    {
        $t = CertificateTemplate::query()->where('company_id', $c->id)->where('status', 'active')->first();
        if (! $t) {
            $t = CertificateTemplate::query()->create(['company_id' => $c->id, 'name' => 'LSIT Master Certificate', 'status' => 'active']);
            CertificateTemplateVersion::query()->create(['template_id' => $t->id, 'version' => 1, 'source' => self::MASTER, 'sha256' => hash_file('sha256', resource_path('certificate/master-v1.pdf')),
                'layout' => CertificateLayout::default(), 'status' => 'active', 'is_locked' => true]);
        }

        return CertificateTemplateVersion::query()->where('template_id', $t->id)->where('status', 'active')->orderByDesc('version')->firstOrFail();
    }

    private function masterPath(CertificateTemplateVersion $v): string
    {
        if (str_starts_with($v->source, 'resource:')) {
            return resource_path(substr($v->source, 9));
        }

        return Storage::disk(self::DISK)->path($v->source);
    }

    /** Next number inside the caller's transaction (row lock): LSIT000001. Never count+1. */
    private function nextCode(Company $c): string
    {
        $this->sequence($c);
        $s = CertificateSequence::query()->where('company_id', $c->id)->lockForUpdate()->firstOrFail();
        $n = (int) $s->next_number;
        $s->update(['next_number' => $n + 1]);

        return $s->prefix.str_pad((string) $n, (int) $s->padding, '0', STR_PAD_LEFT);
    }

    // ------------------------------------------------------------ eligibility

    /** Evidence for one student. Fees never block. No attendance or marks threshold is invented here. */
    public function eligibility(Student $s, ?Company $c = null): array
    {
        $c ??= Company::query()->findOrFail($s->company_id);
        $policy = $this->policy($c);
        $course = $s->course_id ? Course::query()->find($s->course_id) : null;
        $missing = [];
        if (! $s->name) {
            $missing[] = 'name';
        }
        if (! $s->father_name) {
            $missing[] = 'father_name';
        }
        if (! $s->mother_name) {
            $missing[] = 'mother_name';
        }
        if (! $s->date_of_birth) {
            $missing[] = 'date_of_birth';
        }
        if (! $course) {
            $missing[] = 'course';
        } elseif (! $course->duration_value || ! $course->duration_unit) {
            $missing[] = 'course_duration';
        }
        $passed = $s->id ? DB::table('edu_exam_results')->where('student_id', $s->id)->where('outcome', 'pass')->where('is_current', true)->whereNotNull('published_at')->exists() : false;
        $completed = $s->status === 'completed';
        $evidence = array_values(array_filter([$completed ? 'student_completed' : null, $passed ? 'exam_passed' : null]));
        $existing = Certificate::query()->where('student_id', $s->id)->whereIn('status', self::LIVE)->first();
        $ready = $evidence !== [] || ! $policy['require_completed_or_pass'];
        $reason = null;
        if ($s->status === 'dropped') {
            $reason = 'dropped';
        } elseif ($existing) {
            $reason = 'already_has_certificate';
        } elseif ($missing) {
            $reason = 'missing_data';
        } elseif (! $ready) {
            $reason = 'completion_not_confirmed';
        }
        // Bangla (or other non-Latin) text cannot be printed: not a blocker, the operator types the English spelling when generating.
        $needsEnglish = [];
        foreach (['name' => $s->name, 'father' => $s->father_name, 'mother' => $s->mother_name] as $k => $v) {
            if ($v && ! CertificateFormat::isSupportedName(trim((string) $v))) {
                $needsEnglish[] = $k;
            }
        }

        return ['eligible' => $reason === null, 'reason' => $reason, 'evidence' => $evidence, 'missing' => array_values(array_unique($missing)),
            'can_confirm_manually' => (bool) $policy['allow_manual_confirmation'] && ! $ready && ! $missing && $s->status !== 'dropped' && ! $existing,
            'existing' => $existing?->uuid, 'needs_english' => $needsEnglish];
    }

    // ------------------------------------------------------------ build / draft

    private function snapshot(Student $s, Course $course, array $overrides = []): array
    {
        $dur = CertificateFormat::duration($course->duration_value ? (int) $course->duration_value : null, $course->duration_unit);
        if ($dur === null) {
            throw new RuleViolation('missing_duration', 'The course duration is missing. Set it on the course first.', 422);
        }
        $snap = ['name' => trim((string) $s->name), 'course' => trim((string) $course->name), 'duration' => $dur, 'father' => trim((string) $s->father_name), 'mother' => trim((string) $s->mother_name),
            'dob' => $s->date_of_birth?->toDateString(), 'student_code' => $s->student_code];
        foreach ($overrides as $k => $v) {
            if (in_array($k, self::CORRECTABLE, true) && is_string($v) && trim($v) !== '') {
                $snap[$k] = trim($v);
            }
        }
        foreach (['name', 'father', 'mother'] as $k) {
            if (! CertificateFormat::isSupportedName($snap[$k] ?? '')) {
                throw new RuleViolation('unsupported_text', 'Only Latin letters are supported on the certificate ('.$k.'). Fix the student profile.', 422);
            }
        }
        if (! $snap['dob'] || ! $snap['father'] || ! $snap['mother']) {
            throw new RuleViolation('missing_data', 'Father, mother and date of birth are required on the certificate. Complete the student profile first.', 422);
        }

        return $snap;
    }

    private function studentFor(string $uuid): Student
    {
        $s = Student::query()->where('uuid', $uuid)->first();
        if (! $s) {
            throw new RuleViolation('not_found', 'Student not found.', 404);
        }
        $this->edu->requireWorkspace(Company::query()->findOrFail($s->company_id));
        if (! $this->access->can('education.certificate.draft', $s->company_id, $s->branch_id)) {
            throw new RuleViolation('forbidden', 'You are not allowed to do this.', 403);
        }

        return $s;
    }

    /** Create a draft. One live certificate per student: a second call answers 409 with the existing one (idempotent client retry). */
    public function createDraft(User $u, array $in): Certificate
    {
        $s = $this->studentFor((string) ($in['student'] ?? ''));
        $co = Company::query()->findOrFail($s->company_id);
        if (! $this->moduleOn($co)) {
            throw new RuleViolation('module_off', 'Certificates are not switched on for this company.', 403);
        }
        $el = $this->eligibility($s, $co);
        if ($el['existing']) {
            throw new RuleViolation('duplicate', 'This student already has a certificate in progress or issued.', 409, ['existing' => $el['existing']]);
        }
        $manual = false;
        if (! $el['eligible']) {
            if ($el['reason'] === 'completion_not_confirmed' && $el['can_confirm_manually'] && ! empty($in['confirm_completion'])
                && $this->access->can('education.certificate.approve', $s->company_id, $s->branch_id) && trim((string) ($in['note'] ?? '')) !== '') {
                $manual = true;
            } else {
                throw new RuleViolation('not_eligible', 'This student is not eligible yet.', 422, ['reason' => $el['reason'], 'missing' => $el['missing'], 'can_confirm_manually' => $el['can_confirm_manually']]);
            }
        }
        $course = Course::query()->findOrFail($s->course_id);
        $snap = $this->snapshot($s, $course, (array) ($in['english'] ?? []));
        $v = $this->activeVersion($co);

        try {
            $c = DB::transaction(fn () => Certificate::query()->create(['company_id' => $s->company_id, 'branch_id' => $s->branch_id, 'student_id' => $s->id, 'course_id' => $course->id, 'batch_id' => $s->batch_id,
                'template_version_id' => $v->id, 'status' => 'draft', 'pdf_status' => 'pending', 'snapshot' => $snap, 'created_by' => $u->id, 'active_key' => $s->id,
                'eligibility' => ['evidence' => $el['evidence'], 'manual_confirmation' => $manual ? ['by' => $u->id, 'note' => mb_substr(trim((string) $in['note']), 0, 255), 'at' => now()->toIso8601String()] : null]]));
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw new RuleViolation('duplicate', 'This student already has a certificate in progress or issued.', 409);
        }
        $this->log('draft', $c, ['student' => $s->uuid], $manual ? 'manual completion confirmation' : null);

        return $c;
    }

    // ------------------------------------------------------------ pdf

    private function data(Certificate $c, bool $final): array
    {
        $sn = $c->snapshot;

        return ['name' => $sn['name'], 'course' => $sn['course'], 'duration' => $sn['duration'], 'father' => $sn['father'], 'mother' => $sn['mother'], 'dob' => $sn['dob'],
            'issue_date' => $c->issue_date?->toDateString() ?? $this->today(), 'code' => $final ? $c->code : null, 'qr_url' => $final ? url('/verify/certificate/'.$c->public_token) : null];
    }

    /** Preview bytes (watermarked, no QR, no number). Not stored. */
    public function preview(Certificate $c): array
    {
        $this->allow('education.certificate.draft', $c);
        if ($c->status === 'issued' || $c->status === 'superseded' || $c->status === 'revoked') {
            throw new RuleViolation('already_issued', 'Use download for an issued certificate.', 409);
        }
        $v = $c->template_version_id ? CertificateTemplateVersion::query()->find($c->template_version_id) : $this->activeVersion(Company::query()->findOrFail($c->company_id));

        return $this->pdf->render($this->masterPath($v), $v->layout, $this->data($c, false), true);
    }

    // ------------------------------------------------------------ workflow

    public function submit(Certificate $c): Certificate
    {
        $this->allow('education.certificate.draft', $c);
        if ($c->status !== 'draft') {
            throw new RuleViolation('bad_state', 'Only a draft can be submitted.', 409);
        }
        $c->update(['status' => 'awaiting_approval']);
        $this->log('submit', $c);

        return $c;
    }

    public function approve(Certificate $c, ?string $note = null): Certificate
    {
        $this->allow('education.certificate.approve', $c);
        if ($c->status !== 'awaiting_approval') {
            throw new RuleViolation('bad_state', 'Only a certificate awaiting approval can be approved.', 409);
        }
        if ((int) $c->created_by === $this->me()->id) {
            throw new RuleViolation('self_approval', 'You cannot approve a certificate you created.', 403);
        }
        $c->update(['approved_by' => $this->me()->id, 'approved_at' => now()]);
        $this->log('approve', $c, [], $note);

        return $c;
    }

    /** Issue: number + token + PDF in ONE transaction. A PDF failure rolls the number back and leaves the draft non-downloadable. */
    public function issue(Certificate $c): Certificate
    {
        $this->allow('education.certificate.issue', $c);
        $co = Company::query()->findOrFail($c->company_id);
        if ($c->status === 'issued' && $c->pdf_status === 'generated') {
            return $c; // idempotent
        }
        if (! in_array($c->status, ['draft', 'awaiting_approval'], true)) {
            throw new RuleViolation('bad_state', 'This certificate cannot be issued.', 409);
        }
        if ($this->policy($co)['require_approval'] && ! $c->approved_at) {
            throw new RuleViolation('approval_required', 'This company requires approval before issue.', 409);
        }
        try {
            DB::transaction(function () use ($c, $co) {
                $row = Certificate::query()->lockForUpdate()->findOrFail($c->id);
                if ($row->status === 'issued') {
                    return;
                }
                $v = $this->activeVersion($co);
                $row->code = $this->nextCode($co);
                $row->public_token = Str::lower(Str::random(40));
                $row->issue_date = $this->today();
                $row->template_version_id = $v->id;
                $out = $this->pdf->render($this->masterPath($v), $v->layout, $this->data($row, true));
                if ($out['warnings']) {
                    throw new RuleViolation('text_too_long', 'A name or course is too long to fit the certificate without cutting it. Shorten it on the profile or course.', 422, ['warnings' => $out['warnings']]);
                }
                $path = 'certificates/'.$co->id.'/'.$row->code.'-'.Str::lower(Str::random(10)).'.pdf';
                Storage::disk(self::DISK)->put($path, $out['pdf']);
                $row->fill(['status' => 'issued', 'pdf_status' => 'generated', 'pdf_error' => null, 'pdf_path' => $path, 'pdf_sha256' => hash('sha256', $out['pdf']), 'pdf_size' => strlen($out['pdf']), 'issued_by' => $this->me()->id, 'issued_at' => now()])->save();
            });
        } catch (RuleViolation $e) {
            $this->failed($c, $e->getMessage());
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            $this->failed($c, 'PDF could not be generated.');
            throw new RuleViolation('pdf_failed', 'The PDF could not be generated. Nothing was issued; try again.', 500);
        }
        $c->refresh();
        $this->log('issue', $c, ['code' => $c->code]);

        return $c;
    }

    private function failed(Certificate $c, string $why): void
    {
        Certificate::query()->whereKey($c->id)->where('status', '!=', 'issued')->update(['pdf_status' => 'failed', 'pdf_error' => mb_substr($why, 0, 255)]);
        DB::table('edu_certificate_events')->insert(['certificate_id' => $c->id, 'action' => 'pdf_failed', 'user_id' => $this->access->user()?->id, 'note' => mb_substr($why, 0, 255), 'created_at' => now()]);
    }

    /** The stored PDF only (same number, QR and date). Integrity-checked by hash. */
    public function download(Certificate $c, bool $print = false): string
    {
        $this->allow('education.certificate.download', $c);
        if (! in_array($c->status, ['issued', 'superseded', 'revoked'], true) || $c->pdf_status !== 'generated' || ! $c->pdf_path) {
            throw new RuleViolation('not_available', 'No PDF is available for this certificate.', 409);
        }
        $disk = Storage::disk(self::DISK);
        if (! $disk->exists($c->pdf_path)) {
            throw new RuleViolation('pdf_missing', 'The stored PDF file is missing. Contact the administrator.', 500);
        }
        $bytes = $disk->get($c->pdf_path);
        if (! hash_equals((string) $c->pdf_sha256, hash('sha256', $bytes))) {
            throw new RuleViolation('pdf_corrupt', 'The stored PDF failed its integrity check. Contact the administrator.', 500);
        }
        $this->log($print ? 'reprint' : 'download', $c);

        return $bytes;
    }

    public function filename(Certificate $c): string
    {
        return preg_replace('/[^A-Za-z0-9._-]+/', '_', 'certificate-'.($c->code ?: $c->uuid)).'.pdf';
    }

    // ------------------------------------------------------------ correction / revoke

    public function requestCorrection(User $u, Certificate $c, array $in): CertificateCorrection
    {
        $this->allow('education.certificate.correct', $c);
        if ($c->status !== 'issued') {
            throw new RuleViolation('bad_state', 'Only an issued certificate can be corrected.', 409);
        }
        $reason = trim((string) ($in['reason'] ?? ''));
        if (mb_strlen($reason) < 5) {
            throw new RuleViolation('reason_required', 'Write the reason for the correction.', 422);
        }
        $changes = array_intersect_key((array) ($in['changes'] ?? []), array_flip(self::CORRECTABLE));
        $changes = array_filter(array_map(fn ($v) => is_string($v) ? trim($v) : null, $changes));
        if (! $changes) {
            throw new RuleViolation('nothing_to_change', 'Enter at least one corrected value.', 422);
        }
        $this->snapshotCheck($c, $changes);
        if (CertificateCorrection::query()->where('certificate_id', $c->id)->where('status', 'pending')->exists()) {
            throw new RuleViolation('pending_exists', 'A correction is already waiting for this certificate.', 409);
        }
        $r = CertificateCorrection::query()->create(['company_id' => $c->company_id, 'certificate_id' => $c->id, 'reason' => mb_substr($reason, 0, 255), 'changes' => $changes, 'requested_by' => $u->id]);
        $this->log('correct_request', $c, ['fields' => array_keys($changes)], $reason);

        return $r;
    }

    private function snapshotCheck(Certificate $c, array $changes): void
    {
        $merged = array_merge($c->snapshot, $changes);
        foreach (['name', 'father', 'mother'] as $k) {
            if (! CertificateFormat::isSupportedName((string) $merged[$k])) {
                throw new RuleViolation('unsupported_text', 'Only Latin letters are supported on the certificate.', 422);
            }
        }
        if (isset($changes['dob']) && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $changes['dob'])) {
            throw new RuleViolation('invalid_date', 'Date of birth must be YYYY-MM-DD.', 422);
        }
    }

    /** Approve: a NEW certificate (new number, version+1) is issued and the old one superseded. Reject: nothing changes. */
    public function decideCorrection(string $id, bool $approve, ?string $note): array
    {
        $r = CertificateCorrection::query()->where('uuid', $id)->first() ?: throw new RuleViolation('not_found', 'Correction not found.', 404);
        $old = $this->cert((string) Certificate::query()->whereKey($r->certificate_id)->value('uuid'));
        $this->allow('education.certificate.correct_approve', $old);
        if ($r->status !== 'pending') {
            throw new RuleViolation('bad_state', 'This correction was already decided.', 409);
        }
        if ((int) $r->requested_by === $this->me()->id) {
            throw new RuleViolation('self_approval', 'You cannot approve your own correction request.', 403);
        }
        if (! $approve) {
            $r->update(['status' => 'rejected', 'decided_by' => $this->me()->id, 'decided_at' => now(), 'decision_note' => $note ? mb_substr($note, 0, 255) : null]);
            $this->log('correct_reject', $old, [], $note);

            return ['correction' => $r, 'certificate' => $old];
        }
        if ($old->status !== 'issued') {
            throw new RuleViolation('bad_state', 'The certificate is no longer issued.', 409);
        }
        $new = null;
        DB::transaction(function () use ($old, $r, $note, &$new) {
            $old->forceFill(['status' => 'superseded', 'active_key' => null])->save();
            $new = Certificate::query()->create(['company_id' => $old->company_id, 'branch_id' => $old->branch_id, 'student_id' => $old->student_id, 'course_id' => $old->course_id, 'batch_id' => $old->batch_id,
                'status' => 'draft', 'pdf_status' => 'pending', 'snapshot' => array_merge($old->snapshot, $r->changes), 'eligibility' => $old->eligibility, 'created_by' => $r->requested_by,
                'approved_by' => $this->me()->id, 'approved_at' => now(), 'version' => $old->version + 1, 'supersedes_id' => $old->id, 'active_key' => $old->student_id]);
            $r->update(['status' => 'approved', 'decided_by' => $this->me()->id, 'decided_at' => now(), 'decision_note' => $note ? mb_substr($note, 0, 255) : null, 'new_certificate_id' => $new->id]);
        });
        try {
            $new = $this->issue($new);
        } catch (\Throwable $e) {
            // Roll the swap back so the original stays valid and nothing is lost.
            DB::transaction(function () use ($old, $new, $r) {
                $new->forceFill(['status' => 'revoked', 'active_key' => null, 'revoke_reason' => 'correction failed'])->save();
                $old->forceFill(['status' => 'issued', 'active_key' => $old->student_id])->save();
                $r->update(['status' => 'pending', 'new_certificate_id' => null, 'decided_by' => null, 'decided_at' => null]);
            });
            throw $e;
        }
        $this->log('supersede', $old, ['by' => $new->code], $r->reason);

        return ['correction' => $r, 'certificate' => $new];
    }

    public function revoke(Certificate $c, string $reason): Certificate
    {
        $this->allow('education.certificate.revoke', $c);
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new RuleViolation('reason_required', 'Write the reason for revoking.', 422);
        }
        if ($c->status !== 'issued') {
            throw new RuleViolation('bad_state', 'Only an issued certificate can be revoked.', 409);
        }
        $c->forceFill(['status' => 'revoked', 'revoked_by' => $this->me()->id, 'revoked_at' => now(), 'revoke_reason' => mb_substr($reason, 0, 255), 'active_key' => null])->save();
        $this->log('revoke', $c, [], $reason);

        return $c;
    }

    public function discardDraft(Certificate $c): void
    {
        $this->allow('education.certificate.draft', $c);
        if (! in_array($c->status, ['draft', 'awaiting_approval'], true)) {
            throw new RuleViolation('bad_state', 'Only a draft can be discarded.', 409);
        }
        $this->log('discard', $c);
        $c->forceFill(['status' => 'revoked', 'active_key' => null, 'revoke_reason' => 'draft discarded'])->save();
    }

    // ------------------------------------------------------------ bulk

    /** Issue many students (idempotent). Returns one row per student; failures never stop the batch. */
    public function bulk(User $u, Company $co, array $studentUuids): array
    {
        $this->requireCan('education.certificate.bulk', $co);
        $studentUuids = array_values(array_unique(array_slice($studentUuids, 0, 100)));
        $rows = [];
        foreach ($studentUuids as $su) {
            try {
                $s = Student::query()->where('uuid', $su)->where('company_id', $co->id)->first() ?: throw new RuleViolation('not_found', 'Student not found.', 404);
                $c = Certificate::query()->where('student_id', $s->id)->whereIn('status', self::LIVE)->first();
                if ($c && $c->status === 'issued') {
                    $rows[] = ['student' => $su, 'result' => 'already_issued', 'certificate' => $c->uuid, 'code' => $c->code];
                    continue;
                }
                $c ??= $this->createDraft($u, ['student' => $su]);
                $c = $this->issue($c);
                $rows[] = ['student' => $su, 'result' => 'issued', 'certificate' => $c->uuid, 'code' => $c->code];
            } catch (RuleViolation $e) {
                $rows[] = ['student' => $su, 'result' => 'failed', 'error' => $e->getMessage(), 'code_error' => $e->errorCode ?? null];
            }
        }

        return $rows;
    }

    /** ZIP of stored PDFs for the given certificates the user may download. Returns [path, name]. */
    public function zip(array $uuids): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'cz');
        $z = new \ZipArchive;
        $z->open($tmp, \ZipArchive::OVERWRITE);
        $n = 0;
        foreach (array_slice(array_unique($uuids), 0, 100) as $u) {
            $c = $this->cert($u, 'education.certificate.download');
            $z->addFromString($this->filename($c), $this->download($c));
            $n++;
        }
        $z->close();
        if (! $n) {
            throw new RuleViolation('empty', 'Choose at least one certificate.', 422);
        }

        return [$tmp, 'certificates-'.$this->today().'.zip'];
    }

    /** One combined PDF of stored certificates (one page each). */
    public function combined(array $uuids): string
    {
        $pdf = new Fpdi('L', 'pt', [841.9, 595.3]);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $n = 0;
        foreach (array_slice(array_unique($uuids), 0, 100) as $u) {
            $c = $this->cert($u, 'education.certificate.download');
            $bytes = $this->download($c, true);
            $pdf->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($bytes));
            $pdf->AddPage('L', [841.9, 595.3]);
            $pdf->useTemplate($pdf->importPage(1));
            $n++;
        }
        if (! $n) {
            throw new RuleViolation('empty', 'Choose at least one certificate.', 422);
        }

        return $pdf->Output('', 'S');
    }

    // ------------------------------------------------------------ public verification

    public function publicLookup(string $token): array
    {
        $c = preg_match('/^[a-z0-9]{40}$/', $token) ? Certificate::query()->where('public_token', $token)->whereIn('status', ['issued', 'superseded', 'revoked'])->first() : null;
        if (! $c) {
            return ['status' => 'not_found'];
        }
        $co = Company::query()->find($c->company_id);

        return ['status' => $c->status === 'issued' ? 'valid' : $c->status, 'institute' => $co?->name, 'logo' => $co?->logo_path ? true : false, 'code' => $c->code, 'name' => $c->snapshot['name'],
            'course' => $c->snapshot['course'], 'duration' => $c->snapshot['duration'], 'issue_date' => CertificateFormat::issueDate($c->issue_date->toDateString())];
    }

    /** Internal verify by code or token (staff). */
    public function verifyInternal(string $q): array
    {
        $q = trim($q);
        if (preg_match('#/verify/certificate/([a-z0-9]{40})#i', $q, $m)) {
            $q = strtolower($m[1]);
        }
        $c = $this->scoped(Certificate::query())->where(fn ($w) => $w->where('code', strtoupper($q))->orWhere('public_token', $q))->first();
        if (! $c) {
            return ['found' => false];
        }

        return ['found' => true, 'certificate' => $this->present($c)];
    }

    // ------------------------------------------------------------ lists, present, overview, reports

    public function present(Certificate $c, bool $detail = false): array
    {
        $s = Student::query()->find($c->student_id);
        $out = ['id' => $c->uuid, 'code' => $c->code, 'status' => $c->status, 'pdf_status' => $c->pdf_status, 'version' => $c->version, 'issue_date' => $c->issue_date?->toDateString(),
            'student' => $s ? ['id' => $s->uuid, 'name' => $s->name, 'code' => $s->student_code] : null, 'name' => $c->snapshot['name'] ?? null, 'course' => $c->snapshot['course'] ?? null, 'duration' => $c->snapshot['duration'] ?? null,
            'branch' => Branch::query()->whereKey($c->branch_id)->value('name'), 'issued_at' => $c->issued_at?->toIso8601String(), 'downloadable' => $c->pdf_status === 'generated' && in_array($c->status, ['issued', 'superseded', 'revoked'], true),
            'verify_url' => $c->public_token ? url('/verify/certificate/'.$c->public_token) : null];
        if ($detail) {
            $out['snapshot'] = $c->snapshot;
            $out['eligibility'] = $c->eligibility;
            $out['revoke_reason'] = $this->access->can('education.certificate.revoke', $c->company_id, $c->branch_id) ? $c->revoke_reason : null;
            $out['history'] = DB::table('edu_certificate_events')->leftJoin('users', 'users.id', '=', 'edu_certificate_events.user_id')->where('certificate_id', $c->id)->orderBy('edu_certificate_events.id')
                ->get(['edu_certificate_events.action', 'users.name as by', 'edu_certificate_events.note', 'edu_certificate_events.created_at'])->all();
            $out['corrections'] = CertificateCorrection::query()->where('certificate_id', $c->id)->latest('id')->get()->map(fn ($r) => ['id' => $r->uuid, 'reason' => $r->reason, 'status' => $r->status, 'changes' => $r->changes])->all();
        }

        return $out;
    }

    public function list(Company $co, array $f): array
    {
        $q = $this->scoped(Certificate::query())->where('company_id', $co->id);
        foreach (['status', 'pdf_status'] as $k) {
            if (! empty($f[$k])) {
                $q->where($k, $f[$k]);
            }
        }
        if (! empty($f['branch'])) {
            $q->where('branch_id', Branch::query()->where('uuid', $f['branch'])->value('id') ?: 0);
        }
        if (! empty($f['q'])) {
            $term = '%'.addcslashes(trim((string) $f['q']), '%_\\').'%';
            $q->where(fn ($w) => $w->where('code', 'like', $term)->orWhere('snapshot', 'like', $term));
        }
        $per = min(max((int) ($f['per_page'] ?? 20), 1), 100);
        $p = $q->orderByDesc('id')->paginate($per);

        return ['data' => collect($p->items())->map(fn ($c) => $this->present($c))->all(), 'meta' => ['page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total(), 'last_page' => $p->lastPage()]];
    }

    /** Students for the Generate / Bulk tabs, with eligibility evidence. Server-side search and paging. */
    public function students(Company $co, array $f): array
    {
        $q = Student::query()->where('company_id', $co->id)->whereNotNull('course_id');
        $b = $this->access->branchIds('education.certificate.draft');
        if ($b !== null) {
            $q->whereIn('branch_id', $b ?: [0]);
        }
        if (! empty($f['branch'])) {
            $q->where('branch_id', Branch::query()->where('uuid', $f['branch'])->value('id') ?: 0);
        }
        if (! empty($f['course'])) {
            $q->where('course_id', Course::query()->where('uuid', $f['course'])->value('id') ?: 0);
        }
        if (! empty($f['q'])) {
            $term = '%'.addcslashes(trim((string) $f['q']), '%_\\').'%';
            $q->where(fn ($w) => $w->where('name', 'like', $term)->orWhere('student_code', 'like', $term)->orWhere('mobile', 'like', $term));
        }
        $q->where('status', '!=', 'dropped');
        $p = $q->orderBy('name')->paginate(min(max((int) ($f['per_page'] ?? 20), 1), 100));
        $rows = collect($p->items())->map(function (Student $s) use ($co) {
            $e = $this->eligibility($s, $co);
            $course = Course::query()->find($s->course_id);

            return ['id' => $s->uuid, 'code' => $s->student_code, 'name' => $s->name, 'status' => $s->status, 'course' => $course?->name, 'eligibility' => $e];
        });
        if (! empty($f['only_eligible'])) {
            $rows = $rows->filter(fn ($r) => $r['eligibility']['eligible']);
        }

        return ['data' => $rows->values()->all(), 'meta' => ['page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total(), 'last_page' => $p->lastPage()]];
    }

    public function overview(Company $co): array
    {
        $base = fn () => $this->scoped(Certificate::query())->where('company_id', $co->id);
        $today = $this->today();
        $monthStart = CarbonImmutable::parse($today)->startOfMonth()->toDateString();
        $eligible = 0;
        $sq = Student::query()->where('company_id', $co->id)->whereNotNull('course_id')->where('status', '!=', 'dropped');
        $b = $this->access->branchIds('education.certificate.view');
        if ($b !== null) {
            $sq->whereIn('branch_id', $b ?: [0]);
        }
        $sq->whereNotIn('id', Certificate::query()->whereIn('status', self::LIVE)->select('student_id'))->orderBy('id')->limit(2000)->get()->each(function (Student $s) use (&$eligible, $co) {
            if ($this->eligibility($s, $co)['eligible']) {
                $eligible++;
            }
        });

        return ['eligible_students' => $eligible, 'pending' => $base()->where('status', 'awaiting_approval')->count(), 'draft' => $base()->where('status', 'draft')->count(),
            'issued' => $base()->where('status', 'issued')->count(), 'issued_today' => $base()->where('status', 'issued')->whereDate('issue_date', $today)->count(),
            'issued_month' => $base()->whereIn('status', ['issued', 'superseded', 'revoked'])->whereNotNull('code')->whereBetween('issue_date', [$monthStart, $today])->count(),
            'reissued' => $base()->where('version', '>', 1)->count(), 'revoked' => $base()->where('status', 'revoked')->whereNotNull('code')->count()];
    }

    /** Reusable provider contract for a future CEO integration (not wired into /ceo). */
    public function dashboardBlock(Company $co): array
    {
        $o = $this->overview($co);

        return ['key' => 'certificates', 'eligible_awaiting' => $o['eligible_students'], 'issued_today' => $o['issued_today'], 'issued_month' => $o['issued_month'], 'pending_approvals' => $o['pending']];
    }

    public const REPORTS = ['daily', 'monthly', 'branch', 'course', 'batch', 'pending', 'reissued', 'revoked'];

    public function report(Company $co, string $type, array $f): array
    {
        if (! in_array($type, self::REPORTS, true)) {
            throw new RuleViolation('invalid_report', 'Unknown report.', 422);
        }
        $q = $this->scoped(Certificate::query(), 'education.certificate.reports')->where('company_id', $co->id);
        $from = $f['from'] ?? null;
        $to = $f['to'] ?? null;
        if ($from && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || $to && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            throw new RuleViolation('invalid_date', 'Use YYYY-MM-DD dates.', 422);
        }
        if (! empty($f['branch'])) {
            $q->where('branch_id', Branch::query()->where('uuid', $f['branch'])->value('id') ?: 0);
        }
        $issued = fn ($x) => $x->whereNotNull('code')->when($from, fn ($y) => $y->whereDate('issue_date', '>=', $from))->when($to, fn ($y) => $y->whereDate('issue_date', '<=', $to));
        $cols = ['Group', 'Count'];
        $rows = [];
        switch ($type) {
            case 'daily':
                $rows = $issued($q)->selectRaw('issue_date as k, count(*) as n')->groupBy('issue_date')->orderByDesc('k')->get()->map(fn ($r) => [(string) $r->k, (int) $r->n])->all();
                break;
            case 'monthly':
                $exp = DB::connection()->getDriverName() === 'sqlite' ? "strftime('%Y-%m', issue_date)" : "DATE_FORMAT(issue_date, '%Y-%m')";
                $rows = $issued($q)->selectRaw("$exp as k, count(*) as n")->groupBy(DB::raw($exp))->orderByDesc('k')->get()->map(fn ($r) => [(string) $r->k, (int) $r->n])->all();
                break;
            case 'branch':
                $rows = $issued($q)->selectRaw('branch_id as k, count(*) as n')->groupBy('branch_id')->get()->map(fn ($r) => [Branch::query()->whereKey($r->k)->value('name'), (int) $r->n])->all();
                break;
            case 'course':
                $rows = $issued($q)->selectRaw('course_id as k, count(*) as n')->groupBy('course_id')->get()->map(fn ($r) => [Course::query()->whereKey($r->k)->value('name'), (int) $r->n])->all();
                break;
            case 'batch':
                $rows = $issued($q)->selectRaw('batch_id as k, count(*) as n')->groupBy('batch_id')->get()->map(fn ($r) => [$r->k ? DB::table('class_batches')->where('id', $r->k)->value('name') : '-', (int) $r->n])->all();
                break;
            default:
                $cols = ['Number', 'Student', 'Course', 'Status', 'Issue date', 'Version'];
                $q2 = match ($type) {
                    'pending' => $q->whereIn('status', ['draft', 'awaiting_approval']),
                    'reissued' => $issued($q->where('version', '>', 1)),
                    'revoked' => $issued($q->where('status', 'revoked')),
                };
                $rows = $q2->orderByDesc('id')->limit(1000)->get()->map(fn ($c) => [$c->code ?? '-', $c->snapshot['name'] ?? '', $c->snapshot['course'] ?? '', $c->status, $c->issue_date?->toDateString() ?? '', $c->version])->all();
        }

        return ['type' => $type, 'columns' => $cols, 'rows' => $rows];
    }

    public function reportCsv(array $report): string
    {
        $h = fopen('php://temp', 'w+');
        fputcsv($h, array_map([CrmReportService::class, 'safeCell'], $report['columns']));
        foreach ($report['rows'] as $row) {
            fputcsv($h, array_map([CrmReportService::class, 'safeCell'], $row));
        }
        rewind($h);
        $out = stream_get_contents($h);
        fclose($h);

        return $out;
    }

    public function options(Company $co): array
    {
        $caps = [];
        foreach (['view', 'draft', 'approve', 'issue', 'download', 'bulk', 'correct', 'correct_approve', 'revoke', 'template', 'numbering', 'reports'] as $p) {
            $caps[$p] = $this->access->can('education.certificate.'.$p, $co->id) || $this->access->branchIds('education.certificate.'.$p) !== [];
        }
        $b = $this->access->branchIds('education.certificate.view');

        return ['permissions' => $caps, 'branches' => Branch::query()->where('company_id', $co->id)->when($b !== null, fn ($x) => $x->whereIn('id', $b ?: [0]))->orderBy('name')->get(['uuid', 'name'])->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name])->all(),
            'courses' => Course::query()->where('company_id', $co->id)->where('status', 'active')->orderBy('name')->get(['uuid', 'name'])->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name])->all(), 'reports' => self::REPORTS];
    }

    /** Certificates of one student (profile tab). */
    public function forStudent(Student $s): array
    {
        $co = Company::query()->findOrFail($s->company_id);

        return ['eligibility' => $this->eligibility($s, $co), 'certificates' => $this->scoped(Certificate::query())->where('student_id', $s->id)->orderByDesc('id')->get()->map(fn ($c) => $this->present($c))->all()];
    }
}
