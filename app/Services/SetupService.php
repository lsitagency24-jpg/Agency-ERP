<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\BusinessType;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\Module;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Support\Access\AccessService;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

/**
 * Idempotent foundation setup. Safe to run any number of times:
 * it only creates what is missing and never overwrites values an
 * administrator has edited, and it never creates users or passwords.
 */
class SetupService
{
    public function __construct(private AuditLogger $audit) {}

    /** @return array<string,int> counts of records created in this run */
    public function run(): array
    {
        return AccessService::runAsSystem(fn () => DB::transaction(function () {
            $created = array_fill_keys(
                ['organization', 'business_types', 'companies', 'branches', 'modules', 'company_modules', 'permissions', 'roles', 'settings'],
                0
            );
            $cfg = config('lsit');

            $org = Organization::query()->first();
            if (! $org) {
                $org = Organization::query()->create($cfg['organization'] + ['status' => 'active']);
                $created['organization']++;
            }

            $types = [];
            foreach ($cfg['business_types'] as $code => $def) {
                $type = BusinessType::query()->firstOrCreate(['code' => $code], ['name' => $def['name'], 'name_bn' => $def['name_bn'], 'status' => 'active']);
                $created['business_types'] += (int) $type->wasRecentlyCreated;
                // Seed an empty template only; an administrator's edited template is never overwritten.
                if (empty($type->default_modules)) {
                    $family = $def['template'] ?? $code;
                    $type->default_modules = array_values(array_unique(array_merge(
                        $cfg['module_templates']['common'] ?? [], $cfg['module_templates'][$family] ?? []
                    )));
                    $type->save();
                }
                $types[$code] = $type;
            }

            foreach ($cfg['companies'] as $def) {
                $company = Company::query()->firstOrCreate(
                    ['code' => $def['code']],
                    [
                        'organization_id' => $org->id,
                        'business_type_id' => $types[$def['type']]->id,
                        'name' => $def['name'],
                        'name_bn' => $def['name_bn'],
                        'functional_currency' => $cfg['default_currency'],
                        'status' => 'active',
                    ]
                );
                $created['companies'] += (int) $company->wasRecentlyCreated;

                $branches = $def['branches'] ?? null;
                if ($branches) {
                    foreach ($branches as $b) {
                        $branch = Branch::query()->firstOrCreate(
                            ['company_id' => $company->id, 'code' => $b['code']],
                            ['name' => $b['name'], 'name_bn' => $b['name_bn'], 'is_primary_unit' => false, 'status' => 'active']
                        );
                        $created['branches'] += (int) $branch->wasRecentlyCreated;
                    }
                } elseif (! Branch::withTrashed()->where('company_id', $company->id)->exists()) {
                    // Editable primary operating unit; no physical address is invented.
                    $u = $cfg['primary_unit'];
                    Branch::query()->create([
                        'company_id' => $company->id, 'code' => $u['code'], 'name' => $u['name'],
                        'name_bn' => $u['name_bn'], 'is_primary_unit' => true, 'status' => 'active',
                    ]);
                    $created['branches']++;
                }
            }

            $moduleModels = [];
            foreach ($cfg['modules'] as $key => [$name, $nameBn, $core, $status, $phase, $family]) {
                $module = Module::query()->firstOrCreate(
                    ['key' => $key],
                    ['name' => $name, 'name_bn' => $nameBn, 'is_core' => $core, 'status' => $status, 'phase' => $phase, 'family' => $family]
                );
                if ($module->family === null) {
                    $module->family = $family;
                    $module->save();
                }
                // A module the code now ships as implemented is promoted once; it is never demoted here.
                if ($status === 'implemented' && $module->status === 'planned') {
                    $module->status = 'implemented';
                    $module->save();
                }
                $created['modules'] += (int) $module->wasRecentlyCreated;
                $moduleModels[$key] = $module;
            }
            // Only implemented core modules are switched on; planned modules are never enabled.
            foreach (Company::query()->get() as $company) {
                foreach ($moduleModels as $module) {
                    if ($module->is_core && $module->status === 'implemented') {
                        $cm = CompanyModule::query()->firstOrCreate(
                            ['company_id' => $company->id, 'module_id' => $module->id],
                            ['is_enabled' => true, 'enabled_at' => now()]
                        );
                        $created['company_modules'] += (int) $cm->wasRecentlyCreated;
                    }
                }
            }

            // First-time template for companies that have no module configuration beyond the core set.
            // Companies an administrator already configured are left exactly as they are.
            $templates = app(CompanyModuleService::class);
            $coreIds = Module::query()->where('is_core', true)->pluck('id');
            foreach (Company::query()->with('businessType')->get() as $company) {
                $configured = CompanyModule::withoutGlobalScopes()->where('company_id', $company->id)->whereNotIn('module_id', $coreIds)->exists();
                if (! $configured && $company->businessType) {
                    $created['company_modules'] += count($templates->applyTemplate($company, $company->businessType, null));
                }
            }

            $newPermissionKeys = [];
            foreach ($cfg['permissions'] as $key => $def) {
                [$moduleKey, $name, $sensitive] = $def;
                $permission = Permission::query()->firstOrCreate(
                    ['key' => $key],
                    ['module_key' => $moduleKey, 'name' => $name, 'is_sensitive' => $sensitive, 'status' => $def[3] ?? 'implemented']
                );
                if ($permission->wasRecentlyCreated) {
                    $created['permissions']++;
                    $newPermissionKeys[] = $key;
                }
            }

            $permissionIds = Permission::query()->pluck('id', 'key');
            foreach ($cfg['roles'] as $key => [$name, $nameBn, $defaults]) {
                $role = Role::query()->firstOrCreate(
                    ['organization_id' => $org->id, 'key' => $key],
                    ['name' => $name, 'name_bn' => $nameBn, 'is_system' => true, 'is_protected' => in_array($key, ['ceo', 'super_admin'], true)]
                );
                // New role: all defaults. Existing role: only permissions introduced in this run.
                $attach = $role->wasRecentlyCreated ? $defaults : array_values(array_intersect($defaults, $newPermissionKeys));
                $ids = collect($attach)->map(fn ($k) => $permissionIds[$k] ?? null)->filter()->all();
                if ($ids) {
                    $role->permissions()->syncWithoutDetaching($ids);
                }
                $created['roles'] += (int) $role->wasRecentlyCreated;
            }

            $defaults = [
                'expenses.approval_threshold' => ['amount_minor' => $cfg['expense_default_threshold_minor'], 'currency' => $cfg['default_currency'], 'applies_to' => 'manager'],
                'expenses.daily_aggregate_limit' => ['amount_minor' => null, 'currency' => $cfg['default_currency']],
                'currency.default' => ['code' => $cfg['default_currency']],
                'locale.enabled' => ['codes' => $cfg['locales'], 'default' => $org->default_locale],
                'theme.enabled' => ['codes' => $cfg['themes'], 'default' => 'light'],
                'timezone.business' => ['name' => $cfg['business_timezone']],
            ];
            foreach ($defaults as $key => $value) {
                $setting = Setting::query()->firstOrCreate(
                    ['scope_type' => 'organization', 'scope_id' => $org->id, 'key' => $key],
                    ['value' => $value]
                );
                $created['settings'] += (int) $setting->wasRecentlyCreated;
            }

            // Education workspace modules: switched on once for the owner-authorised companies (later toggles are respected).
            foreach ((array) $cfg['education_authorised_companies'] as $code) {
                $co = Company::query()->where('code', $code)->first();
                foreach (['education', 'courses', 'batches', 'students', 'admissions', 'student_attendance', 'examinations', 'certificates'] as $mk) {
                    $mod = $moduleModels[$mk] ?? null;
                    if ($co && $mod && $mod->status === 'implemented') {
                        $created['company_modules'] += (int) CompanyModule::withoutGlobalScopes()->firstOrCreate(['company_id' => $co->id, 'module_id' => $mod->id], ['is_enabled' => true, 'enabled_at' => now()])->wasRecentlyCreated;
                    }
                }
            }

            // Phase 10B: the Education CRM is switched on only for the owner-authorised companies, once (later toggles are respected).
            $crm = Module::query()->where('key', 'education_crm')->first();
            if ($crm && $crm->status === 'implemented') {
                foreach ((array) $cfg['crm_authorised_companies'] as $code) {
                    $co = Company::query()->where('code', $code)->first();
                    if ($co) {
                        $created['company_modules'] += (int) CompanyModule::withoutGlobalScopes()->firstOrCreate(['company_id' => $co->id, 'module_id' => $crm->id], ['is_enabled' => true, 'enabled_at' => now()])->wasRecentlyCreated;
                    }
                }
            }

            if (\Illuminate\Support\Facades\Schema::hasTable('simple_categories')) {
                $created += array_combine(['finance_categories', 'finance_accounts'], array_values(app(\App\Services\SimpleAccounts\FinanceDefaults::class)->seedAll()));
            }

            if (\Illuminate\Support\Facades\Schema::hasTable('crm_sources')) {
                $created['crm_sources'] = app(\App\Services\Crm\CrmDefaults::class)->seedAll();
            }

            if (\Illuminate\Support\Facades\Schema::hasTable('course_categories')) {
                $created['education_categories'] = app(\App\Services\Education\EducationDefaults::class)->seedAll();
            }

            if (\Illuminate\Support\Facades\Schema::hasTable('edu_exam_categories')) {
                $created['exam_categories'] = app(\App\Services\Education\EducationDefaults::class)->seedExamCategories();
            }

            $this->audit->record('system.setup.run', ['actor' => null, 'subject_type' => 'organization', 'subject_id' => $org->uuid, 'new' => $created]);

            return $created;
        }));
    }
}
