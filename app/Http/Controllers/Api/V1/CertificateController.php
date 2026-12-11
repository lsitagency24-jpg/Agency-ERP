<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Services\Education\Certificates\CertificateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** LSIT-010F-02 certificates. Thin: every rule lives in CertificateService. */
class CertificateController extends Controller
{
    public function __construct(private CertificateService $svc) {}

    private function company(Request $r, string $perm = 'education.certificate.view')
    {
        return $this->svc->company((string) $r->query('company', $r->input('company', '')), $perm);
    }

    private function ok($d, int $s = 200): JsonResponse
    {
        return response()->json(['data' => $d], $s);
    }

    private function pdfResponse(string $bytes, string $name, bool $inline): Response
    {
        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.$name.'"', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function options(Request $r): JsonResponse
    {
        return $this->ok($this->svc->options($this->company($r)));
    }

    public function overview(Request $r): JsonResponse
    {
        return $this->ok($this->svc->overview($this->company($r)));
    }

    public function students(Request $r): JsonResponse
    {
        return response()->json($this->svc->students($this->company($r, 'education.certificate.draft'), $r->query()));
    }

    public function index(Request $r): JsonResponse
    {
        return response()->json($this->svc->list($this->company($r), $r->query()));
    }

    public function show(string $id): JsonResponse
    {
        return $this->ok($this->svc->present($this->svc->cert($id), true));
    }

    public function draft(Request $r): JsonResponse
    {
        $in = $r->validate(['student' => ['required', 'string', 'size:26'], 'confirm_completion' => ['nullable', 'boolean'], 'note' => ['nullable', 'string', 'max:255'],
            'english' => ['nullable', 'array'], 'english.name' => ['nullable', 'string', 'max:160'], 'english.father' => ['nullable', 'string', 'max:160'], 'english.mother' => ['nullable', 'string', 'max:160']]);

        return $this->ok($this->svc->present($this->svc->createDraft($r->user(), $in), true), 201);
    }

    public function preview(string $id): Response
    {
        $o = $this->svc->preview($this->svc->cert($id, 'education.certificate.draft'));

        return $this->pdfResponse($o['pdf'], 'preview.pdf', true);
    }

    public function submit(string $id): JsonResponse
    {
        return $this->ok($this->svc->present($this->svc->submit($this->svc->cert($id, 'education.certificate.draft')), true));
    }

    public function approve(Request $r, string $id): JsonResponse
    {
        return $this->ok($this->svc->present($this->svc->approve($this->svc->cert($id, 'education.certificate.approve'), $r->input('note')), true));
    }

    public function issue(string $id): JsonResponse
    {
        return $this->ok($this->svc->present($this->svc->issue($this->svc->cert($id, 'education.certificate.issue')), true));
    }

    public function discard(string $id): JsonResponse
    {
        $this->svc->discardDraft($this->svc->cert($id, 'education.certificate.draft'));

        return $this->ok(['ok' => true]);
    }

    public function download(Request $r, string $id): Response
    {
        $c = $this->svc->cert($id, 'education.certificate.download');

        return $this->pdfResponse($this->svc->download($c, $r->boolean('print')), $this->svc->filename($c), $r->boolean('print'));
    }

    public function revoke(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->ok($this->svc->present($this->svc->revoke($this->svc->cert($id, 'education.certificate.revoke'), $in['reason']), true));
    }

    public function correctionStore(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['reason' => ['required', 'string', 'max:255'], 'changes' => ['required', 'array'], 'changes.*' => ['nullable', 'string', 'max:160']]);
        $c = $this->svc->cert($id, 'education.certificate.correct');
        $x = $this->svc->requestCorrection($r->user(), $c, $in);

        return $this->ok(['id' => $x->uuid, 'status' => $x->status], 201);
    }

    public function correctionDecide(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:255']]);
        $o = $this->svc->decideCorrection($id, (bool) $in['approve'], $in['note'] ?? null);

        return $this->ok(['correction' => $o['correction']->status, 'certificate' => $this->svc->present($o['certificate'])]);
    }

    public function bulk(Request $r): JsonResponse
    {
        $in = $r->validate(['students' => ['required', 'array', 'min:1', 'max:100'], 'students.*' => ['string', 'size:26']]);

        return $this->ok($this->svc->bulk($r->user(), $this->company($r, 'education.certificate.bulk'), $in['students']));
    }

    public function bulkDownload(Request $r): Response
    {
        $in = $r->validate(['certificates' => ['required', 'array', 'min:1', 'max:100'], 'certificates.*' => ['string', 'size:26'], 'format' => ['required', 'in:zip,pdf']]);
        $this->company($r, 'education.certificate.bulk');
        if ($in['format'] === 'pdf') {
            return $this->pdfResponse($this->svc->combined($in['certificates']), 'certificates-'.$this->svc->today().'.pdf', false);
        }
        [$path, $name] = $this->svc->zip($in['certificates']);

        return response()->download($path, $name, ['Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store'])->deleteFileAfterSend(true);
    }

    public function verify(Request $r): JsonResponse
    {
        $q = $r->validate(['q' => ['required', 'string', 'max:200']]);
        $this->company($r);

        return $this->ok($this->svc->verifyInternal($q['q']));
    }

    public function report(Request $r, string $type): Response|JsonResponse
    {
        $co = $this->company($r, 'education.certificate.reports');
        $rep = $this->svc->report($co, $type, $r->query());
        if ($r->query('format') === 'csv') {
            return response($this->svc->reportCsv($rep), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="certificates-'.$type.'.csv"']);
        }

        return $this->ok($rep);
    }

    public function settings(Request $r): JsonResponse
    {
        return $this->ok($this->svc->settings($this->company($r, 'education.certificate.template')));
    }

    public function settingsSave(Request $r): JsonResponse
    {
        $in = $r->validate(['prefix' => ['nullable', 'string', 'max:12'], 'padding' => ['nullable', 'integer'], 'policy' => ['nullable', 'array']]);

        return $this->ok($this->svc->saveSettings($this->company($r, 'education.certificate.numbering'), $in));
    }

    public function forStudent(string $id): JsonResponse
    {
        $s = Student::query()->where('uuid', $id)->first();
        abort_unless($s, 404);

        return $this->ok($this->svc->forStudent($s));
    }
}
