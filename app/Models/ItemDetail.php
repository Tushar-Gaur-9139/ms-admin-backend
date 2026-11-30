<?php

namespace App\Models;

use Database\Factories\ItemDetailFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ItemDetail extends Model
{
    /** @use HasFactory<ItemDetailFactory> */
    use HasFactory, SoftDeletes;

    protected $table = 'item_details';

    protected $fillable = [
        'brand_id',
        'product_id',
        'model_id',
        'name',
        'sku',
        'img',
        'buy_price',
        'sell_price',
        'quantity',
        'alert_quantity',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'buy_price' => 'decimal:2',
            'sell_price' => 'decimal:2',
            'quantity' => 'integer',
            'alert_quantity' => 'integer',
            'status' => 'boolean',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function model(): BelongsTo
    {
        return $this->belongsTo(ProductModel::class);
    }
}
