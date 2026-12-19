<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaleItem extends Model
{
    protected $fillable = [
        'sale_id', 'product_id', 'product_code', 'product_name', 'quantity',
        'unit_cost', 'unit_price', 'line_total',
    ];
}
