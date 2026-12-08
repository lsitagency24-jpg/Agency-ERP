<?php

namespace App\Models\Accounting;

use Illuminate\Database\Eloquent\Model;

class JournalSequence extends Model
{
    protected $fillable = ['accounting_book_id', 'last_number'];
}
