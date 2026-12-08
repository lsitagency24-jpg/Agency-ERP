<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Support\Access\AccessService;

/**
 * Builds the sidebar on the server from permissions, enabled modules and
 * implementation status. Planned items are returned flagged and are never
 * linkable. The frontend only renders what it is given.
 */
class NavigationBuilder
{
    private const ITEM_MODULE = [
        'dashboard' => 'dashboard',
        'companies' => 'organization',
        'branches' => 'organization',
        'business_types' => 'organization',
        'modules' => 'organization',
        'audit_logs' => 'audit',
        'settings' => 'settings',
    ];

    public function __construct(private AccessService $access) {}

    /** @return array<int, array{group:string, items:array<int,array<string,mixed>>}> */
    public function build(): array
    {
        $home = $this->access->homePath();
        $enabled = $this->enabledModuleKeys();
        $groups = [];

        foreach (config('lsit.navigation') as $group) {
            $items = [];
            foreach ($group['items'] as $item) {
                if ($item['status'] === 'planned') {
                    $items[] = ['key' => $item['key'], 'status' => 'planned', 'phase' => $item['phase'] ?? null, 'path' => null];

                    continue;
                }
                $permitted = $item['permission'] === null
                    ? $home !== null
                    : $this->access->hasAnywhere($item['permission']);
                $module = self::ITEM_MODULE[$item['key']] ?? null;
                if (! $permitted || ($module && ! in_array($module, $enabled, true))) {
                    continue;
                }
                $items[] = [
                    'key' => $item['key'],
                    'status' => 'implemented',
                    'phase' => null,
                    'path' => $item['path'] === 'HOME' ? $home : $item['path'],
                ];
            }
            if ($items) {
                $groups[] = ['group' => $group['group'], 'items' => $items];
            }
        }

        return $groups;
    }

    /** @return array<int,string> module keys enabled for at least one company the user can see */
    private function enabledModuleKeys(): array
    {
        $ids = $this->access->companyIds('organization.company.view');
        $query = CompanyModule::withoutGlobalScopes()->where('is_enabled', true)
            ->join('modules', 'modules.id', '=', 'company_modules.module_id');
        if ($ids !== null) {
            $query->whereIn('company_modules.company_id', $ids ?: [0]);
        }

        return $query->pluck('modules.key')->unique()->values()->all();
    }
}
