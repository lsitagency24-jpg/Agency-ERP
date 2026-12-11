<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CrmSource;
use App\Models\Student;
use App\Services\Crm\CrmQuery;
use App\Services\Crm\CrmService;
use App\Services\Education\EducationService;
use App\Services\Education\StudentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Phase 10A: admission and student profiles. Every rule lives in StudentService. */
class StudentController extends Controller
{
    private const FIELDS = ['company', 'branch', 'course', 'batch', 'student_code', 'st_batch', 'admission_date', 'name', 'name_bn', 'father_name', 'mother_name', 'address', 'date_of_birth', 'gender', 'religion', 'mobile',
        'guardian_mobile', 'email', 'education', 'fee', 'paid', 'account_id', 'payment_method', 'next_payment_date', 'source', 'lead', 'confirm_duplicate', 'status', 'note', 'amount', 'received_on', 'idempotency_key'];

    public function __construct(private StudentService $students, private EducationService $edu, private CrmService $crm, private CrmQuery $query) {}

    private function input(Request $r): array
    {
        $r->validate(['photo' => ['nullable', 'file', 'max:3072', 'mimetypes:image/jpeg,image/png,image/webp']]);

        return $r->only(self::FIELDS);
    }

    /** What the admission form needs: sources, open leads, receiving accounts, batches. */
    public function options(Request $r): JsonResponse
    {
        $c = $this->students->companyFor((string) $r->query('company'), 'education.student.view');
        $crm = $this->crm->crmEnabled($c);
        $sources = $crm ? CrmSource::query()->where('company_id', $c->id)->where('status', 'active')->orderBy('sort_order')->orderBy('name')->get()->map(fn ($s) => ['id' => $s->uuid, 'name' => $s->name, 'name_bn' => $s->name_bn])->values() : [];
        $leads = $crm ? $this->query->leads()->where('crm_leads.company_id', $c->id)->whereIn('crm_leads.status', ['new', 'contacted', 'interested', 'follow_up_required', 'admission_pending'])
            ->orderByDesc('crm_leads.id')->limit(300)->get()->map(fn ($l) => ['id' => $l->uuid, 'lead_no' => $l->lead_no, 'name' => $l->name, 'phone' => $l->phone, 'source_id' => $l->source_id ? CrmSource::query()->whereKey($l->source_id)->value('uuid') : null, 'address' => $l->area])->values() : [];
        $batches = \App\Models\ClassBatch::query()->where('company_id', $c->id)->whereIn('status', ['planned', 'running'])->orderBy('name')->get()
            ->map(fn ($b) => ['id' => $b->uuid, 'name' => $b->name, 'name_bn' => $b->name_bn, 'course_id' => \App\Models\Course::query()->whereKey($b->course_id)->value('uuid'), 'branch_id' => \App\Models\Branch::query()->whereKey($b->branch_id)->value('uuid'), 'branch_name' => \App\Models\Branch::query()->whereKey($b->branch_id)->value('name'),
                'start_date' => $b->start_date?->toDateString(), 'class_days' => $b->class_days ? explode(',', $b->class_days) : [], 'time_start' => $b->class_time_start, 'time_end' => $b->class_time_end])->values();

        return response()->json(['data' => ['crm' => $crm, 'sources' => $sources, 'leads' => $leads, 'accounts' => $this->students->accountsFor($c), 'batches' => $batches,
            'courses_fee' => \App\Models\Course::query()->where('company_id', $c->id)->where('status', 'active')->get()->mapWithKeys(fn ($x) => [$x->uuid => \App\Support\Money::format((int) $x->fee_minor)])]]);
    }

    public function index(Request $r): JsonResponse
    {
        $c = $this->students->companyFor((string) $r->query('company'), 'education.student.view');
        $q = Student::query()->where('company_id', $c->id)->orderByDesc('admission_date')->orderByDesc('id');
        foreach (['course' => [\App\Models\Course::class, 'course_id'], 'batch' => [\App\Models\ClassBatch::class, 'batch_id'], 'branch' => [\App\Models\Branch::class, 'branch_id']] as $k => [$m, $col]) {
            if ($r->query($k)) {
                $q->where($col, $m::query()->where('uuid', (string) $r->query($k))->value('id') ?: 0);
            }
        }
        if ($s = $r->query('status')) {
            $q->where('status', (string) $s);
        }
        if ($r->boolean('no_batch')) {
            $q->whereNull('batch_id')->where('status', 'active'); // admitted, waiting for a batch
        }
        if ($s = trim((string) $r->query('q', ''))) {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $s).'%';
            $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('student_code', 'like', $like)->orWhere('mobile', 'like', $like));
        }
        $page = $q->paginate(min(100, max(1, (int) $r->query('per_page', 50))));

        return response()->json(['data' => collect($page->items())->map(fn ($s) => $this->students->present($s))->values(), 'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()]]);
    }

    public function show(string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->students->present($this->students->find($uuid), true)]);
    }

    public function store(Request $r): JsonResponse
    {
        $s = $this->students->admit($r->user(), $this->input($r), $r->file('photo'));

        return response()->json(['data' => $this->students->present($s, true)], 201);
    }

    public function update(Request $r, string $uuid): JsonResponse
    {
        $s = $this->students->update($r->user(), $this->students->find($uuid), $this->input($r), $r->file('photo'));

        return response()->json(['data' => $this->students->present($s, true)]);
    }

    public function pay(Request $r, string $uuid): JsonResponse
    {
        $s = $this->students->collect($r->user(), $this->students->find($uuid), $this->input($r));

        return response()->json(['data' => $this->students->present($s, true)], 201);
    }

    public function photo(string $uuid): StreamedResponse
    {
        $s = $this->students->find($uuid);
        if (! $s->photo_path || ! Storage::disk('local')->exists($s->photo_path)) {
            throw new RuleViolation('not_found', 'No photo.', 404);
        }

        return Storage::disk('local')->response($s->photo_path, null, ['Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff']);
    }
}
