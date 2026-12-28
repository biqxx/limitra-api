<?php

namespace App\Models\Commission;

use App\Models\Product\Category;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommissionCategoryRate extends Model
{
    protected $fillable = [
        'channel',
        'category_id',
        'rate_basis_points',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'rate_basis_points' => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
