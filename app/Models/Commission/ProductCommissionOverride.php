<?php

namespace App\Models\Commission;

use App\Models\Product\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductCommissionOverride extends Model
{
    protected $fillable = [
        'product_id',
        'channel',
        'rate_basis_points',
        'apply_volume_tiers',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'rate_basis_points' => 'integer',
            'apply_volume_tiers' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
