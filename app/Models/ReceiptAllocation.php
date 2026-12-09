<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReceiptAllocation extends Model
{
    protected $fillable = ['receipt_id', 'invoice_id', 'amount_minor', 'kind', 'simple_payment_id', 'created_by'];
}
