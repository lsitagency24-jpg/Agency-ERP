<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Services\Education\Certificates\CertificateService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Public certificate verification (no login). Shows only the allowed fields; unknown tokens look the same as invalid ones. */
class CertificateVerifyController extends Controller
{
    public function show(Request $r, CertificateService $svc, string $token): Response
    {
        $d = $svc->publicLookup($token);
        $logo = null;
        if (($d['logo'] ?? false) && ($co = Company::query()->where('name', $d['institute'])->first()) && $co->logo_path && \Illuminate\Support\Facades\Storage::disk('public')->exists($co->logo_path)) {
            $logo = 'data:image/png;base64,'.base64_encode(\Illuminate\Support\Facades\Storage::disk('public')->get($co->logo_path));
        }

        return response()->view('public.certificate-verify', ['d' => $d, 'logo' => $logo], $d['status'] === 'not_found' ? 404 : 200)
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive')->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
