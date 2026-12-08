<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\UserPreference;
use App\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(private DashboardService $dashboard) {}

    public function show(Request $request): JsonResponse
    {
        $pref = UserPreference::query()->where('user_id', $request->user()->id)->first();
        // Scoped queries return null if the saved context is no longer authorised.
        $company = $pref?->current_company_id ? Company::query()->find($pref->current_company_id) : null;
        $branch = $company && $pref?->current_branch_id ? Branch::query()->find($pref->current_branch_id) : null;

        return response()->json($this->dashboard->summary($company, $branch));
    }
}
