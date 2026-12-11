<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Certificates module row. No global scope: CertificateService applies company and branch rules to every query. */
class CertificateTemplateVersion extends Model
{
    use HasUuid;

    protected $table = 'edu_certificate_template_versions';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['layout'=>'array','is_locked'=>'boolean'];
    }
}
