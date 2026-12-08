<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\Branch;
use App\Models\Company;
use App\Support\Access\AccessService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

/** Server-side permission checks against the exact company/branch a request touches. */
trait GuardsScope
{
    protected function deny(string $message = 'You do not have permission to do this.'): never
    {
        throw new HttpResponseException(response()->json(['code' => 'forbidden', 'message' => $message], 403));
    }

    protected function invalid(string $code, string $message, int $status = 422): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message], $status));
    }

    protected function authorizeCompany(string $permission, Company $company): void
    {
        if (! app(AccessService::class)->can($permission, $company->id)) {
            $this->deny();
        }
    }

    protected function authorizeBranch(string $permission, Branch $branch): void
    {
        if (! app(AccessService::class)->can($permission, $branch->company_id, $branch->id)) {
            $this->deny();
        }
    }

    /** Group-wide grant required (e.g. creating companies). */
    protected function authorizeGroup(string $permission): void
    {
        if (! app(AccessService::class)->can($permission)) {
            $this->deny();
        }
    }

    /** @return array{page:int, per:int} */
    protected function paging(Request $request, int $default = 15): array
    {
        return [
            'page' => max(1, (int) $request->query('page', 1)),
            'per' => min(100, max(5, (int) $request->query('per_page', $default))),
        ];
    }

    protected function like(string $term): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $term).'%';
    }

    /** Only keeps keys whose value really changed; used for audit before/after. */
    protected function diff(array $before, array $after): array
    {
        $old = [];
        $new = [];
        $plain = fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : $v;
        foreach ($after as $k => $v) {
            $v = $plain($v);
            $b = $plain($before[$k] ?? null);
            if ((string) json_encode($b) !== (string) json_encode($v)) {
                $old[$k] = $b;
                $new[$k] = $v;
            }
        }

        return [$old, $new];
    }
}
