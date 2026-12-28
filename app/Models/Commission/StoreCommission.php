<?php

namespace App\Models\Commission;

use App\Models\Microstore\Microstore;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Product\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreCommission extends Model
{
    protected $fillable = [
        'microstore_id',
        'channel',
        'order_id',
        'order_item_id',
        'product_id',
        'commission_month',
        'sale_amount',
        'base_rate_basis_points',
        'tier_bonus_basis_points',
        'effective_rate_basis_points',
        'rate_source',
        'commission_amount',
        'status',
        'settled_at',
        'reversed_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'sale_amount' => 'decimal:2',
            'base_rate_basis_points' => 'integer',
            'tier_bonus_basis_points' => 'integer',
            'effective_rate_basis_points' => 'integer',
            'commission_amount' => 'decimal:2',
            'settled_at' => 'datetime',
            'reversed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function microstore(): BelongsTo
    {
        return $this->belongsTo(Microstore::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
