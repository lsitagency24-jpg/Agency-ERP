<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\LoginEvent;
use App\Services\SecurityEvents;
use App\Services\SessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A person's own sessions and sign-in history. Needs no admin permission; never exposes other users. */
class SelfSecurityController extends Controller
{
    public function __construct(private SessionService $sessions, private SecurityEvents $events) {}

    public function sessions(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->sessions->listFor($request->user(), $request->session()->getId()), 'supported' => $this->sessions->supported()]);
    }

    public function revoke(Request $request, string $ref): JsonResponse
    {
        if (hash_equals(SecurityEvents::sessionRef($request->session()->getId()) ?? '', $ref)) {
            return response()->json(['code' => 'current_session', 'message' => 'Use Sign out to end this session.'], 422);
        }
        $n = $this->sessions->revoke($request->user(), $ref);
        if ($n) {
            $this->events->record('session_revoked', $request->user(), $request, ['by' => 'self']);
        }

        return response()->json(['revoked' => $n]);
    }

    public function revokeOthers(Request $request): JsonResponse
    {
        $n = $this->sessions->revokeAll($request->user(), $request->session()->getId());
        $this->events->record('session_revoked', $request->user(), $request, ['by' => 'self', 'all_others' => true]);

        return response()->json(['revoked' => $n]);
    }

    public function history(Request $request): JsonResponse
    {
        $rows = LoginEvent::query()->where('user_id', $request->user()->id)->orderByDesc('occurred_at')->orderByDesc('id')->limit(30)->get();

        return response()->json(['data' => $rows->map(fn ($e) => ['event' => $e->event, 'ip_address' => $e->ip_address, 'user_agent' => $e->user_agent, 'at' => $e->occurred_at?->utc()->toIso8601String()])->all()]);
    }
}
