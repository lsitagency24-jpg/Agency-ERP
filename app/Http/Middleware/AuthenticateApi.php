<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** API authentication: JSON 401 instead of a redirect; deactivated users are signed out. */
class AuthenticateApi
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        if (! $user || ! $user->is_active) {
            if ($user) {
                Auth::logout();
            }

            return response()->json(['code' => 'unauthenticated', 'message' => 'Please sign in.'], 401);
        }

        return $next($request);
    }
}
