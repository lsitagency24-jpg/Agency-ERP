<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** API authentication: JSON 401 instead of a redirect; deactivated users are signed out. */
class AuthenticateApi
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        if (! $user || ! $user->is_active || ($user->status ?? 'active') !== 'active') {
            if ($user) {
                Auth::logout();
            }

            return response()->json(['code' => 'unauthenticated', 'message' => 'Please sign in.'], 401);
        }

        // A first-login or administrator-reset password must be replaced before anything else is used.
        if ($user->must_change_password && ! $request->is('api/v1/me', 'api/v1/auth/change-password', 'api/v1/auth/logout')) {
            return response()->json(['code' => 'password_change_required', 'message' => 'You must change your password before continuing.'], 403);
        }

        // Cheap "last seen" marker (at most once a minute); it only says the browser called the app.
        if (! $user->last_activity_at || $user->last_activity_at->lt(now()->subMinute())) {
            DB::table('users')->where('id', $user->id)->update(['last_activity_at' => now()]);
        }

        return $next($request);
    }
}
