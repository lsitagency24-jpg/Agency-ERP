<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\Crm\CrmNotificationService;
use App\Services\Crm\CrmQuery;
use App\Services\Crm\CrmReportService;
use App\Services\Crm\CrmReviewService;
use App\Services\Crm\CrmService;
use App\Support\Access\AccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Phase 10B step 4: reports and CSV, in-app notifications, manager review. Route middleware gates; services re-check scope. */
class CrmInsightsController extends Controller
{
    public function __construct(private CrmReportService $reports, private CrmNotificationService $notes, private CrmReviewService $review, private CrmService $crm, private CrmQuery $q, private AccessService $access, private AuditLogger $audit) {}

    public function reportIndex(): JsonResponse
    {
        return response()->json(['data' => CrmReportService::KEYS, 'can_export' => $this->access->hasAnywhere('crm.report.export')]);
    }

    public function report(Request $r, string $key): Response|JsonResponse
    {
        $f = $r->query();
        $data = $this->reports->run($key, is_array($f) ? $f : []);
        if (($f['format'] ?? '') === 'csv') {
            if (! $this->access->hasAnywhere('crm.report.export')) {
                throw new RuleViolation('forbidden', 'You are not allowed to export reports.', 403);
            }
            $this->audit->record('crm.report.exported', ['subject_type' => 'crm_report', 'subject_id' => $key, 'new' => ['rows' => count($data['rows'])]]);

            return response($this->reports->csv($data), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="crm-'.$key.'-'.now('Asia/Dhaka')->format('Ymd').'.csv"', 'X-Content-Type-Options' => 'nosniff']);
        }

        return response()->json(['data' => $data]);
    }

    public function notifications(Request $r): JsonResponse
    {
        return response()->json(['data' => $this->notes->listFor($r->user())]);
    }

    public function notificationsRead(Request $r): JsonResponse
    {
        $ids = $r->boolean('all') ? null : array_slice(array_map('strval', (array) $r->input('ids', [])), 0, 100);

        return response()->json(['data' => ['marked' => $this->notes->markRead($r->user(), $ids)]]);
    }

    public function leadReview(Request $r, string $uuid): JsonResponse
    {
        $lead = $this->review->decide($r->user(), $this->crm->lead($uuid), (string) $r->input('decision'), $r->input('note'));

        return response()->json(['data' => ['id' => $lead->uuid, 'review_status' => $lead->review_status, 'history' => $this->review->history($lead)]]);
    }
}
