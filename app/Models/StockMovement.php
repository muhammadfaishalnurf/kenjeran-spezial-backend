<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends Model
{
    protected $fillable = [
        'product_id', 'user_id', 'sale_id', 'event_uuid', 'type',
        'quantity_delta', 'stock_before', 'stock_after', 'stock_version',
        'source', 'reason',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
