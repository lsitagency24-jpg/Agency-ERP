<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class SimpleAttachment extends Model
{
    use BelongsToCompany, HasUuid;

    protected $fillable = ['simple_entry_id', 'company_id', 'original_name', 'stored_path', 'mime', 'size_bytes', 'sha256', 'uploaded_by', 'removed_at'];

    protected function casts(): array
    {
        return ['removed_at' => 'datetime'];
    }

    public function accessPermission(): string
    {
        return 'simple.entry.view';
    }
}
