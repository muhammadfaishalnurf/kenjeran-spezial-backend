<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'code', 'name', 'category', 'pattern', 'size', 'cost_price',
        'sale_price', 'stock', 'stock_version', 'low_stock_threshold', 'photo_path',
    ];

    protected function casts(): array
    {
        return [
            'cost_price' => 'decimal:2',
            'sale_price' => 'decimal:2',
        ];
    }

    public function getPhotoUrlAttribute(): ?string
    {
        return $this->photo_path ? '/api/products/'.$this->getKey().'/photo' : null;
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}
