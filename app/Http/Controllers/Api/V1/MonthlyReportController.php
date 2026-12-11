<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Services\Education\MonthlyReport\MonthlyReportService;
use App\Services\Education\MonthlyReport\ReportDocument;
use App\Services\Education\MonthlyReport\ReportPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** LSIT-010H-01 monthly management report: manager side (/education/monthly-reports) and CEO side (/ceo/...). Thin: rules live in MonthlyReportService. */
class MonthlyReportController extends Controller
{
    public function __construct(private MonthlyReportService $svc, private ReportPresenter $view, private ReportDocument $doc) {}

    private function ok($d, int $s = 200): JsonResponse
    {
        return response()->json(['data' => $d], $s);
    }

    // ------------------------------------------------------------ manager side

    public function options(Request $r): JsonResponse
    {
        return $this->ok($this->svc->options($this->svc->company((string) $r->query('company', ''), 'education.monthly_report.view')));
    }

    public function index(Request $r): JsonResponse
    {
        return response()->json($this->view->list('education.monthly_report.view', $r->query()));
    }

    public function store(Request $r): JsonResponse
    {
        $in = $r->validate(['company' => ['required', 'string', 'size:26'], 'branch' => ['required', 'string', 'size:26'], 'year' => ['required', 'integer'], 'month' => ['required', 'integer']]);

        return $this->ok($this->view->detail($this->svc->create($r->user(), $in)), 201);
    }

    public function show(string $id): JsonResponse
    {
        return $this->ok($this->view->detail($this->svc->report($id)));
    }

    public function saveDraft(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['lock_version' => ['nullable', 'integer'], 'ops' => ['required', 'array', 'max:400'], 'ops.*.op' => ['nullable', 'string', 'in:set,add_row,remove_row'], 'ops.*.section' => ['required', 'string', 'max:40'],
            'ops.*.row' => ['nullable', 'string', 'max:40'], 'ops.*.col' => ['nullable', 'string', 'max:40'], 'ops.*.override' => ['nullable', 'boolean'], 'ops.*.cells' => ['nullable', 'array']]);
        $in['ops'] = $r->input('ops');

        return $this->ok($this->view->detail($this->svc->saveDraft($r->user(), $this->svc->report($id), $in)));
    }

    public function refresh(Request $r, string $id): JsonResponse
    {
        $res = $this->svc->refresh($r->user(), $this->svc->report($id), (bool) $r->boolean('overwrite'));

        return $this->ok($this->view->detail($res['report']) + ['kept_manual' => $res['kept']]);
    }

    public function assign(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['users' => ['present', 'array', 'max:30'], 'users.*' => ['string', 'size:26']]);
        $rep = $this->svc->report($id);
        $this->svc->assign($rep, $in['users']);

        return $this->ok($this->view->detail($rep->refresh()));
    }

    public function submit(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['idempotency_key' => ['nullable', 'string', 'max:80'], 'lock_version' => ['nullable', 'integer'], 'acknowledge_unavailable' => ['nullable', 'boolean'], 'declarations' => ['nullable', 'array', 'max:30'], 'declarations.*' => ['string', 'max:40']]);
        $in['declarations'] = $r->input('declarations', []);
        $res = $this->svc->submit($r->user(), $this->svc->report($id), $in);

        return $this->ok($this->view->detail($res['report']) + ['duplicate' => $res['duplicate']]);
    }

    private function docFor(Request $r, string $id, string $perm): Response
    {
        $rep = $this->svc->report($id, $perm);
        $ceo = $perm === 'ceo.monthly_report.view';
        $version = $r->query('version') === 'original' ? 'original' : 'current';
        if ($version === 'original' && $rep->status === 'draft') {
            throw new RuleViolation('not_found', 'There is no submitted version yet.', 404);
        }
        $lang = $r->query('lang') === 'en' ? 'en' : 'bn';
        $p = $this->doc->payload($rep, $version);
        $headers = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];
        $this->svc->auditDocument($rep, $ceo ? 'ceo' : 'manager', $r->path());
        if (str_ends_with($r->path(), '/print')) {
            return response($this->doc->html($p, $lang, true), 200, $headers + ['Content-Type' => 'text/html; charset=utf-8']);
        }

        return response($this->doc->pdf($p, $lang), 200, $headers + ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$rep->reference.($version === 'original' ? '-original' : '').'.pdf"']);
    }

    public function document(Request $r, string $id): Response
    {
        return $this->docFor($r, $id, 'education.monthly_report.download');
    }

    // ------------------------------------------------------------ CEO side

    public function ceoIndex(Request $r): JsonResponse
    {
        return response()->json($this->view->list('ceo.monthly_report.view', $r->query() + ['scope' => $r->query('scope', 'submitted')]));
    }

    public function ceoOverview(Request $r): JsonResponse
    {
        return $this->ok($this->view->ceoOverview($r->query()));
    }

    public function ceoShow(string $id): JsonResponse
    {
        return $this->ok($this->view->detail($this->svc->report($id, 'ceo.monthly_report.view')));
    }

    public function ceoDocument(Request $r, string $id): Response
    {
        return $this->docFor($r, $id, 'ceo.monthly_report.view');
    }

    public function review(Request $r, string $id): JsonResponse
    {
        return $this->ok($this->view->detail($this->svc->startReview($r->user(), $this->svc->report($id, 'ceo.monthly_report.view'))));
    }

    public function revise(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['reason' => ['required', 'string', 'min:5', 'max:255'], 'ops' => ['required', 'array', 'min:1', 'max:200']]);
        $in['ops'] = $r->input('ops');

        return $this->ok($this->view->detail($this->svc->revise($r->user(), $this->svc->report($id, 'ceo.monthly_report.view'), $in)));
    }

    public function approve(Request $r, string $id): JsonResponse
    {
        return $this->ok($this->view->detail($this->svc->approve($r->user(), $this->svc->report($id, 'ceo.monthly_report.view'))));
    }

    public function comment(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['body' => ['required', 'string', 'max:2000']]);
        $rep = $this->svc->report($id, 'ceo.monthly_report.view');
        $this->svc->comment($r->user(), $rep, $in['body']);

        return $this->ok($this->view->detail($rep->refresh()), 201);
    }

    public function archive(Request $r, string $id): JsonResponse
    {
        return $this->ok($this->view->detail($this->svc->archive($r->user(), $this->svc->report($id, 'ceo.monthly_report.view'))));
    }

    public function notifications(Request $r): JsonResponse
    {
        return $this->ok($this->svc->notifications($r->user()));
    }

    public function notificationsRead(Request $r): JsonResponse
    {
        return $this->ok(['marked' => $this->svc->markRead($r->user())]);
    }

    // ------------------------------------------------------------ CEO template builder

    public function templates(Request $r): JsonResponse
    {
        return $this->ok($this->svc->templates($this->svc->company((string) $r->query('company', ''), 'ceo.monthly_report.template')));
    }

    public function templateDefault(Request $r): JsonResponse
    {
        $this->svc->company((string) $r->query('company', ''), 'ceo.monthly_report.template');

        return $this->ok(app(\App\Services\Education\MonthlyReport\ReportTemplates::class)->defaultStructure());
    }

    public function templatePublish(Request $r): JsonResponse
    {
        $in = $r->validate(['company' => ['required', 'string', 'size:26'], 'structure' => ['required', 'array']]);
        $c = $this->svc->company($in['company'], 'ceo.monthly_report.template');
        $v = $this->svc->publish($r->user(), $c, $in['structure']);

        return $this->ok(['version' => $v->version] + $this->svc->templates($c), 201);
    }

    public function templatePreview(Request $r): JsonResponse
    {
        $in = $r->validate(['company' => ['required', 'string', 'size:26'], 'structure' => ['required', 'array']]);
        $this->svc->company($in['company'], 'ceo.monthly_report.template');

        return $this->ok(app(\App\Services\Education\MonthlyReport\ReportTemplates::class)->validate($in['structure']));
    }

    public function deadline(Request $r): JsonResponse
    {
        $in = $r->validate(['company' => ['required', 'string', 'size:26'], 'deadline_day' => ['nullable', 'integer']]);
        $c = $this->svc->company($in['company'], 'ceo.monthly_report.template');
        $this->svc->setDeadline($c, isset($in['deadline_day']) ? (int) $in['deadline_day'] : null);

        return $this->ok($this->svc->templates($c)['template']);
    }
}
