<?php

namespace App\Services\Overview;

/**
 * Contract every sector/module supplies to the CEO overview.
 * A provider declares its metrics, the module it needs and its availability per company. It must never
 * return a value it cannot compute from real records: "not implemented" is not zero.
 */
interface OverviewProvider
{
    public function key(): string;

    /** Module key that must be enabled for a company for this provider to apply (null = always). */
    public function requiredModule(): ?string;

    /** metric key => [kind (period|balance|backlog), definition]. */
    public function definitions(): array;

    /** available | no_records | not_configured | not_implemented | partially_available | restricted | error */
    public function availability(\App\Models\Company $company): string;
}
