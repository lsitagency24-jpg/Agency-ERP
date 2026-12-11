<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Certificates module row. No global scope: CertificateService applies company and branch rules to every query. */
class CertificateCorrection extends Model
{
    use HasUuid;

    protected $table = 'edu_certificate_corrections';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['changes'=>'array','decided_at'=>'datetime'];
    }
}
