<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Module;
use App\Models\Setting;
use App\Models\User;
use App\Support\Access\AccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SystemController extends Controller
{
    public function __construct(private AccessService $access) {}

    public function settings(): JsonResponse
    {
        $settings = Setting::query()->where('scope_type', 'organization')->orderBy('key')->get(['key', 'value']);

        return response()->json([
            'settings' => $settings,
            'modules' => Module::query()->orderBy('phase')->get(['key', 'name', 'name_bn', 'is_core', 'status', 'phase']),
            'environment' => [
                'app_env' => config('app.env'),
                'debug' => (bool) config('app.debug'),
                'timezone_business' => config('lsit.business_timezone'),
                'timezone_storage' => config('app.timezone'),
                'mail_configured' => (bool) config('lsit.mail_configured'),
                'session_driver' => config('session.driver'),
                'two_factor' => 'not_configured',
            ],
        ]);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $ids = $this->access->companyIds('system.audit.view');
        $query = AuditLog::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('company_id', $ids ?: [0]))
            ->when($request->query('action'), fn ($q, $a) => $q->where('action', 'like', str_replace(['%', '_'], ['\%', '\_'], (string) $a).'%'))
            ->orderByDesc('id');

        $page = $query->paginate(25);
        $actors = User::withTrashed()->whereIn('id', collect($page->items())->pluck('actor_user_id')->filter())->pluck('name', 'id');

        return response()->json([
            'data' => collect($page->items())->map(fn (AuditLog $l) => [
                'id' => $l->id,
                'occurred_at' => $l->occurred_at->utc()->toIso8601String(),
                'action' => $l->action,
                'actor' => $l->actor_user_id ? ($actors[$l->actor_user_id] ?? null) : null,
                'subject_type' => $l->subject_type,
                'ip_address' => $l->ip_address,
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }
}
