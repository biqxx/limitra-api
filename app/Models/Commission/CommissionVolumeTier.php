<?php

namespace App\Models\Commission;

use Illuminate\Database\Eloquent\Model;

class CommissionVolumeTier extends Model
{
    protected $fillable = [
        'channel',
        'name',
        'min_monthly_sales_ngn',
        'rate_basis_points',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'min_monthly_sales_ngn' => 'decimal:2',
            'rate_basis_points' => 'integer',
            'sort_order' => 'integer',
        ];
    }
}
