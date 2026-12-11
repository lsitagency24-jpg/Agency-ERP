<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Certificates module row. No global scope: CertificateService applies company and branch rules to every query. */
class Certificate extends Model
{
    use HasUuid;

    protected $table = 'edu_certificates';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['snapshot'=>'array','eligibility'=>'array','issue_date'=>'date:Y-m-d','approved_at'=>'datetime','issued_at'=>'datetime','revoked_at'=>'datetime'];
    }
}
