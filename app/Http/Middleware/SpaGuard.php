<?php

namespace App\Http\Middleware;

use App\Support\Access\AccessService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Server-side guard for page URLs. Typing a URL directly never bypasses
 * authentication or permissions: guests go to /login, and signed-in users
 * are sent to their own dashboard instead of a page they may not open.
 */
class SpaGuard
{
    private const PUBLIC = ['login', 'forgot-password'];

    public function __construct(private AccessService $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $path = '/'.trim($request->path(), '/');
        $path = $path === '//' ? '/' : $path;
        $isPublic = in_array(ltrim($path, '/'), self::PUBLIC, true) || str_starts_with($path, '/reset-password/');
        $user = Auth::user();
        $signedIn = $user && $user->is_active;

        if (! $signedIn) {
            return $isPublic ? $next($request) : redirect('/login');
        }

        $home = $this->access->homePath();
        if ($path === '/' || $path === '/login' || $path === '/forgot-password') {
            return $home ? redirect($home) : $next($request);
        }

        foreach (config('lsit.page_permissions') as $prefix => $permission) {
            if (($path === $prefix || str_starts_with($path, $prefix.'/')) && ! $this->access->hasAnywhere($permission)) {
                return $home ? redirect($home) : redirect('/');
            }
        }

        return $next($request);
    }
}
