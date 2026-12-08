<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Company;
use Illuminate\Support\Str;

/** Readable, unique, immutable codes. The database unique indexes remain the final guard. */
class CodeGenerator
{
    public function companyCode(string $name): string
    {
        $base = $this->base($name, 'CO');
        $code = $base;
        for ($i = 2; Company::withoutGlobalScopes()->withTrashed()->where('code', $code)->exists(); $i++) {
            $code = $base.'-'.$i;
        }

        return $code;
    }

    public function branchCode(int $companyId, string $name): string
    {
        $base = $this->base($name, 'BR');
        $code = $base;
        for ($i = 2; Branch::withoutGlobalScopes()->withTrashed()->where('company_id', $companyId)->where('code', $code)->exists(); $i++) {
            $code = $base.'-'.$i;
        }

        return $code;
    }

    private function base(string $name, string $fallback): string
    {
        $ascii = Str::of(Str::ascii($name))->upper()->replaceMatches('/[^A-Z0-9 ]+/', ' ')->squish()->toString();
        if ($ascii === '') {
            return $fallback;
        }
        $words = explode(' ', $ascii);
        $code = count($words) > 1 ? implode('', array_map(fn ($w) => $w[0], $words)) : substr($words[0], 0, 8);

        return substr($code, 0, 12) ?: $fallback;
    }
}
