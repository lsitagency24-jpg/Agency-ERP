<?php

namespace App\Services;

use App\Models\LoginEvent;
use App\Models\User;
use Illuminate\Http\Request;

/** Sign-in / account-security event log. Holds no passwords, tokens or raw session ids. */
class SecurityEvents
{
    /** Stable, non-reversible reference for a session id (safe to show and to use in URLs). */
    public static function sessionRef(?string $sessionId): ?string
    {
        return $sessionId ? substr(hash_hmac('sha256', $sessionId, (string) config('app.key')), 0, 16) : null;
    }

    public function record(string $event, ?User $user, ?Request $request = null, array $meta = []): void
    {
        $request ??= request();
        LoginEvent::query()->create([
            'user_id' => $user?->id,
            'event' => $event,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
            'session_ref' => $request && $request->hasSession() ? self::sessionRef($request->session()->getId()) : null,
            'meta' => $meta ?: null,
            'occurred_at' => now()->utc(),
        ]);
    }
}
