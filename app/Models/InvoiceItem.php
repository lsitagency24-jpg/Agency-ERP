<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['invoice_id', 'description', 'category_id', 'qty_x100', 'unit_minor', 'discount_minor', 'line_minor', 'position'];
}
