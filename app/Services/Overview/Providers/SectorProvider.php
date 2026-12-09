<?php

namespace App\Services\Overview\Providers;

use App\Models\Company;
use App\Models\Module;
use App\Services\Overview\OverviewProvider;

/**
 * Education / Agency / Driving / Land (and CRM leads). Their modules are not built yet, so these declare their
 * metric catalogue and report "not implemented". When a sector module is implemented its provider overrides
 * metrics() with real aggregation queries (that is part of that module's acceptance criteria).
 */
class SectorProvider implements OverviewProvider
{
    public function __construct(private string $key, private ?string $module, private array $metrics) {}

    public function key(): string
    {
        return $this->key;
    }

    public function requiredModule(): ?string
    {
        return $this->module;
    }

    public function definitions(): array
    {
        return $this->metrics;
    }

    public function availability(Company $company): string
    {
        $status = $this->module ? Module::query()->where('key', $this->module)->value('status') : 'implemented';

        return $status === 'implemented' ? 'no_records' : 'not_implemented';
    }

    /** Real values come only from a subclass that reads implemented module tables. */
    public function metrics(Company $company, \App\Services\Overview\OverviewFilters $f): array
    {
        return [];
    }
}
