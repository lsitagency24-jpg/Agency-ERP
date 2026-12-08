<?php

namespace App\Http\Middleware;

use App\Support\Access\AccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Route middleware: `permission:organization.company.view`. */
class RequirePermission
{
    public function __construct(private AccessService $access) {}

    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        foreach ($permissions as $permission) {
            if ($this->access->hasAnywhere($permission)) {
                return $next($request);
            }
        }

        return response()->json(['code' => 'forbidden', 'message' => 'You do not have permission to do this.'], 403);
    }
}
