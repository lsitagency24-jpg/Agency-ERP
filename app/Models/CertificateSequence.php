<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Certificates module row. No global scope: CertificateService applies company and branch rules to every query. */
class CertificateSequence extends Model
{
    protected $table = 'edu_certificate_sequences';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['policy'=>'array'];
    }
}
