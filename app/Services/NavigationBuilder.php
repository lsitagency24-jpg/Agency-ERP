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
        return $this->groups(config('lsit.navigation'));
    }

    /** Company workspace menu (e.g. 'education'): same rules, own structure. Empty when the user cannot enter it. */
    public function workspace(string $key): array
    {
        $groups = $this->groups(config("lsit.workspaces.$key", []));
        $first = config("lsit.workspaces.$key.0.items.0.key");
        $entry = collect($groups)->flatMap(fn ($g) => $g['items'])->contains(fn ($i) => $i['key'] === $first && $i['status'] === 'implemented');

        return $entry ? $groups : [];
    }

    private function groups(array $config): array
    {
        $home = $this->access->homePath();
        $enabled = $this->enabledModuleKeys();
        $groups = [];

        foreach ($config as $group) {
            $items = [];
            foreach ($group['items'] as $item) {
                if ($item['status'] === 'planned') {
                    $items[] = ['key' => $item['key'], 'status' => 'planned', 'phase' => $item['phase'] ?? null, 'path' => null];

                    continue;
                }
                $permitted = $item['permission'] === null
                    ? $home !== null
                    : $this->access->hasAnywhere($item['permission']);
                $module = $item['module'] ?? self::ITEM_MODULE[$item['key']] ?? null;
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
