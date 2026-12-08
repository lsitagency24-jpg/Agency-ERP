<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\GuardsScope;
use App\Http\Controllers\Controller;
use App\Models\BusinessType;
use App\Models\Company;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Business types are data, not code. They are archived, never deleted, so a company's type
 * (and its history) can never be orphaned; changing a type never touches company data.
 */
class BusinessTypeController extends Controller
{
    use GuardsScope;

    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $counts = Company::withoutGlobalScopes()->selectRaw('business_type_id, COUNT(*) as c')->groupBy('business_type_id')->pluck('c', 'business_type_id');
        $types = BusinessType::query()
            ->when($request->query('status') && $request->query('status') !== 'all', fn ($q) => $q->where('status', $request->query('status')))
            ->orderBy('name')->get();

        return response()->json(['data' => $types->map(fn (BusinessType $t) => $this->format($t, (int) ($counts[$t->id] ?? 0)))->values()]);
    }

    public function show(BusinessType $businessType): JsonResponse
    {
        return response()->json(['data' => $this->format($businessType, $businessType->companies()->withoutGlobalScopes()->count())]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeGroup('organization.business_type.manage');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'name_bn' => ['nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'description_bn' => ['nullable', 'string', 'max:1000'],
            'default_modules' => ['nullable', 'array'],
            'default_modules.*' => ['string', 'exists:modules,key'],
        ]);
        if (BusinessType::query()->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($data['name']))])->exists()) {
            throw ValidationException::withMessages(['name' => ['A business type with this name already exists.']]);
        }

        $type = BusinessType::query()->create([
            'code' => $this->uniqueCode($data['name']),
            'name' => trim($data['name']), 'name_bn' => $data['name_bn'] ?? null,
            'description' => $data['description'] ?? null, 'description_bn' => $data['description_bn'] ?? null,
            'default_modules' => array_values(array_unique($data['default_modules'] ?? [])), 'status' => 'active',
        ]);
        $this->audit->record('business_type.created', [
            'subject_type' => 'business_type', 'subject_id' => $type->code, 'new' => $type->only(['code', 'name', 'name_bn', 'default_modules']),
        ]);

        return response()->json(['data' => $this->format($type, 0)], 201);
    }

    public function update(Request $request, BusinessType $businessType): JsonResponse
    {
        $this->authorizeGroup('organization.business_type.manage');
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'description_bn' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'default_modules' => ['sometimes', 'array'],
            'default_modules.*' => ['string', 'exists:modules,key'],
            'code' => ['prohibited'], 'status' => ['prohibited'],
        ]);
        if (isset($data['name']) && BusinessType::query()->where('id', '!=', $businessType->id)->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($data['name']))])->exists()) {
            throw ValidationException::withMessages(['name' => ['A business type with this name already exists.']]);
        }
        if (isset($data['default_modules'])) {
            $data['default_modules'] = array_values(array_unique($data['default_modules']));
        }

        $before = $businessType->only(array_keys($data));
        $businessType->fill($data);
        if ($businessType->isDirty()) {
            $businessType->save();
            [$old, $new] = $this->diff($before, $businessType->only(array_keys($data)));
            $this->audit->record('business_type.updated', [
                'subject_type' => 'business_type', 'subject_id' => $businessType->code, 'old' => $old, 'new' => $new,
            ]);
        }

        return response()->json(['data' => $this->format($businessType, $businessType->companies()->withoutGlobalScopes()->count())]);
    }

    public function archive(BusinessType $businessType): JsonResponse
    {
        return $this->setStatus($businessType, 'archived', 'business_type.archived');
    }

    public function restore(BusinessType $businessType): JsonResponse
    {
        return $this->setStatus($businessType, 'active', 'business_type.restored');
    }

    public function destroy(BusinessType $businessType): JsonResponse
    {
        $this->authorizeGroup('organization.business_type.delete');
        app(\App\Services\SafeDelete::class)->businessType($businessType);

        return response()->json(['deleted' => true]);
    }

    private function setStatus(BusinessType $type, string $to, string $action): JsonResponse
    {
        $this->authorizeGroup('organization.business_type.manage');
        if ($type->status === $to) {
            $this->invalid('invalid_transition', 'The business type is already '.$to.'.');
        }
        $old = $type->status;
        $type->forceFill(['status' => $to])->save();
        $this->audit->record($action, [
            'subject_type' => 'business_type', 'subject_id' => $type->code, 'old' => ['status' => $old], 'new' => ['status' => $to],
        ]);

        return response()->json(['data' => $this->format($type, $type->companies()->withoutGlobalScopes()->count())]);
    }

    private function uniqueCode(string $name): string
    {
        $base = Str::slug(Str::ascii($name), '_') ?: 'type';
        $base = substr($base, 0, 32);
        $code = $base;
        for ($i = 2; BusinessType::query()->where('code', $code)->exists(); $i++) {
            $code = $base.'_'.$i;
        }

        return $code;
    }

    private function format(BusinessType $t, int $companies): array
    {
        return [
            'code' => $t->code, 'name' => $t->name, 'name_bn' => $t->name_bn,
            'description' => $t->description, 'description_bn' => $t->description_bn,
            'default_modules' => $t->default_modules ?? [], 'status' => $t->status, 'companies_count' => $companies,
        ];
    }
}
