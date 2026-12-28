<?php

namespace App\Models\Commission;

use App\Models\Affiliate\Affiliate;
use App\Models\Microstore\Microstore;
use App\Models\Order\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommissionTierAdjustment extends Model
{
    protected $fillable = [
        'channel',
        'affiliate_id',
        'microstore_id',
        'order_id',
        'commission_month',
        'tier_name',
        'threshold_ngn',
        'prior_sales_ngn',
        'delta_basis_points',
        'adjustment_amount',
        'status',
        'idempotency_key',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'threshold_ngn' => 'decimal:2',
            'prior_sales_ngn' => 'decimal:2',
            'delta_basis_points' => 'integer',
            'adjustment_amount' => 'decimal:2',
            'metadata' => 'array',
        ];
    }

    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class);
    }

    public function microstore(): BelongsTo
    {
        return $this->belongsTo(Microstore::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
