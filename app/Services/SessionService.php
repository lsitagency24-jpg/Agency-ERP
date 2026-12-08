<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Lists and revokes a user's browser sessions (database session driver only).
 * Browser sessions are not operating-system monitoring: "recent activity" only means the
 * browser last called the application, not that a person is present or working.
 */
class SessionService
{
    public function supported(): bool
    {
        return config('session.driver') === 'database';
    }

    /** @return list<array{ref:string, ip_address:?string, user_agent:?string, device:string, last_activity_at:string, is_current:bool}> */
    public function listFor(User $user, ?string $currentSessionId = null): array
    {
        if (! $this->supported()) {
            return [];
        }
        $lifetime = (int) config('session.lifetime', 120) * 60;

        return DB::table('sessions')->where('user_id', $user->id)->orderByDesc('last_activity')->get()
            ->filter(fn ($row) => $row->last_activity >= time() - $lifetime)
            ->map(fn ($row) => [
                'ref' => SecurityEvents::sessionRef($row->id),
                'ip_address' => $row->ip_address,
                'user_agent' => $row->user_agent ? mb_substr($row->user_agent, 0, 255) : null,
                'device' => $this->describe((string) $row->user_agent),
                'last_activity_at' => date('c', (int) $row->last_activity),
                'is_current' => $currentSessionId !== null && $row->id === $currentSessionId,
            ])->values()->all();
    }

    /** Revoke one session by its safe reference. Returns how many were removed. */
    public function revoke(User $user, string $ref): int
    {
        if (! $this->supported()) {
            return 0;
        }
        foreach (DB::table('sessions')->where('user_id', $user->id)->pluck('id') as $id) {
            if (hash_equals(SecurityEvents::sessionRef($id) ?? '', $ref)) {
                return DB::table('sessions')->where('id', $id)->delete();
            }
        }

        return 0;
    }

    public function revokeAll(User $user, ?string $exceptSessionId = null): int
    {
        if (! $this->supported()) {
            return 0;
        }
        $q = DB::table('sessions')->where('user_id', $user->id);
        if ($exceptSessionId) {
            $q->where('id', '!=', $exceptSessionId);
        }

        return $q->delete();
    }

    private function describe(string $ua): string
    {
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'Browser',
        };
        $os = match (true) {
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone'), str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Mac OS') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'Unknown system',
        };

        return "$browser · $os";
    }
}
