<?php

namespace App\Models\Accounting;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OpeningBalanceBatch extends Model
{
    use HasUuid;

    protected $fillable = ['accounting_book_id', 'as_of_date', 'status', 'notes', 'journal_entry_id', 'posted_marker', 'created_by', 'submitted_by', 'submitted_at', 'posted_by', 'posted_at'];

    protected function casts(): array
    {
        return ['as_of_date' => 'date:Y-m-d', 'submitted_at' => 'datetime', 'posted_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(OpeningBalanceItem::class)->orderBy('id');
    }
}
