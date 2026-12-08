<?php

namespace App\Services;

use App\Models\BusinessType;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\Module;
use Illuminate\Validation\ValidationException;

/**
 * Per-company module configuration. Three separate facts are never mixed:
 *   status  (registry)  implemented | planned    - is there working code?
 *   enabled (company)   true | false             - did the company switch it on?
 *   operational         enabled AND implemented  - only this is ever shown as working.
 * Enabling grants no permission and disabling deletes no data.
 */
class CompanyModuleService
{
    /** @return array<int,array<string,mixed>> */
    public function states(Company $company): array
    {
        $rows = CompanyModule::withoutGlobalScopes()->where('company_id', $company->id)->get()->keyBy('module_id');

        return Module::query()->orderBy('phase')->orderBy('id')->get()->map(function (Module $m) use ($rows) {
            $row = $rows->get($m->id);
            $enabled = (bool) ($row?->is_enabled);

            return [
                'key' => $m->key, 'name' => $m->name, 'name_bn' => $m->name_bn, 'family' => $m->family,
                'status' => $m->status, 'is_core' => $m->is_core, 'phase' => $m->phase,
                'enabled' => $enabled,
                'configured' => $row !== null,
                'operational' => $enabled && $m->status === 'implemented',
            ];
        })->values()->all();
    }

    /**
     * @param array<string,bool> $desired module key => enabled
     * @return array{enabled:array<int,string>, disabled:array<int,string>}
     */
    public function apply(Company $company, array $desired, ?int $actorId): array
    {
        $modules = Module::query()->whereIn('key', array_keys($desired))->get()->keyBy('key');
        $errors = [];
        foreach ($desired as $key => $on) {
            $m = $modules->get($key);
            if (! $m) {
                $errors["modules.$key"] = ['Unknown module.'];
            } elseif (! $on && $m->is_core && $m->status === 'implemented') {
                $errors["modules.$key"] = ['This is an essential system module and cannot be disabled.'];
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $changes = ['enabled' => [], 'disabled' => []];
        foreach ($desired as $key => $on) {
            $row = CompanyModule::withoutGlobalScopes()->firstOrNew(['company_id' => $company->id, 'module_id' => $modules[$key]->id]);
            if ($row->exists && $row->is_enabled === (bool) $on) {
                continue;
            }
            $row->fill(['is_enabled' => (bool) $on, 'updated_by' => $actorId]);
            if ($on) {
                $row->enabled_at = now();
            }
            $row->save();
            $changes[$on ? 'enabled' : 'disabled'][] = $key;
        }

        return $changes;
    }

    /**
     * Idempotent: only adds configuration that is missing. Modules an administrator explicitly
     * disabled stay disabled; nothing is ever removed.
     *
     * @return array<int,string> keys newly configured
     */
    public function applyTemplate(Company $company, ?BusinessType $type, ?int $actorId): array
    {
        $type ??= $company->businessType;
        $keys = array_values(array_unique(array_merge(
            Module::query()->where('is_core', true)->where('status', 'implemented')->pluck('key')->all(),
            $type?->default_modules ?? [],
        )));
        $added = [];
        foreach (Module::query()->whereIn('key', $keys)->get() as $m) {
            $row = CompanyModule::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $company->id, 'module_id' => $m->id],
                ['is_enabled' => true, 'enabled_at' => now(), 'updated_by' => $actorId]
            );
            if ($row->wasRecentlyCreated) {
                $added[] = $m->key;
            }
        }

        return $added;
    }
}
