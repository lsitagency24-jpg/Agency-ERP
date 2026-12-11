<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Certificates module row. No global scope: CertificateService applies company and branch rules to every query. */
class CertificateTemplate extends Model
{
    use HasUuid;

    protected $table = 'edu_certificate_templates';

    protected $guarded = [];

    protected function casts(): array
    {
        return [];
    }
}
