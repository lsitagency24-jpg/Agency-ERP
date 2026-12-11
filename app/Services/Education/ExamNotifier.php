<?php

namespace App\Services\Education;

use App\Models\Employee;
use App\Models\Exam;
use App\Models\ExamCorrection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * In-app exam notifications, stored in the shared notification table (crm_notifications, lead_id empty, type "exam_*").
 * Each event is stored once per user (unique dedupe key). No SMS, WhatsApp or email is sent.
 * Reviewer and approver reminders are computed when a user opens their notifications (ExamInsights::syncFor), because the
 * Hostinger scheduler is not verified; nothing here depends on a cron.
 */
class ExamNotifier
{
    public function push(int $userId, int $companyId, string $type, string $dedupe, array $meta = []): void
    {
        DB::table('crm_notifications')->insertOrIgnore(['uuid' => (string) Str::ulid(), 'user_id' => $userId, 'company_id' => $companyId, 'lead_id' => null, 'type' => $type, 'dedupe_key' => $dedupe, 'meta' => json_encode($meta), 'created_at' => now()]);
    }

    private function meta(Exam $e): array
    {
        return ['exam' => $e->uuid, 'name' => $e->name, 'code' => $e->code];
    }

    /** User ids tied to the exam as examiner or batch instructor. */
    private function people(Exam $e): array
    {
        $emp = array_filter([$e->examiner_employee_id, \App\Models\ClassBatch::withoutGlobalScopes()->whereKey($e->batch_id)->value('instructor_employee_id')]);

        return Employee::withoutGlobalScopes()->whereIn('id', $emp)->whereNotNull('user_id')->pluck('user_id')->unique()->all();
    }

    public function assigned(Exam $e): void
    {
        foreach ($this->people($e) as $u) {
            $this->push($u, $e->company_id, 'exam_assigned', 'ea:'.$e->id.':'.$u, $this->meta($e));
        }
    }

    public function changed(Exam $e, string $type): void
    {
        foreach ($this->people($e) as $u) {
            $this->push($u, $e->company_id, $type, $type.':'.$e->id.':'.$e->version.':'.$u, $this->meta($e));
        }
    }

    public function submitted(Exam $e): void
    {
        // reviewers are told when they open their notifications (scope-aware), see ExamInsights::syncFor
    }

    public function workflow(Exam $e, string $action): void
    {
        $map = ['return' => 'exam_returned', 'approve' => 'exam_approved', 'publish' => 'exam_published'];
        if (! isset($map[$action]) || ! $e->submitted_by) {
            return;
        }
        $this->push($e->submitted_by, $e->company_id, $map[$action], $map[$action].':'.$e->id.':'.$e->version, $this->meta($e));
    }

    public function correction(Exam $e, string $type): void
    {
        // approvers are told when they open their notifications
    }

    public function correctionDecided(Exam $e, ExamCorrection $c): void
    {
        if ($c->requested_by) {
            $this->push($c->requested_by, $e->company_id, 'exam_correction_resolved', 'ecr:'.$c->id, $this->meta($e) + ['status' => $c->status]);
        }
    }
}
