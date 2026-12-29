<?php

namespace App\Models\Product;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductCategorySuggestion extends Model
{
    public const STATUS_UNCHANGED = 'unchanged';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_ROLLED_BACK = 'rolled_back';

    protected $fillable = [
        'run_id',
        'product_id',
        'old_category_id',
        'old_subcategory_id',
        'new_category_id',
        'new_subcategory_id',
        'confidence',
        'keep_current',
        'has_change',
        'status',
        'reason',
        'model_used',
        'pass_number',
        'reviewed_by',
        'reviewed_at',
        'applied_at',
    ];

    protected function casts(): array
    {
        return [
            'confidence' => 'float',
            'keep_current' => 'boolean',
            'has_change' => 'boolean',
            'pass_number' => 'integer',
            'reviewed_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(ProductCategoryRun::class, 'run_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function oldCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'old_category_id');
    }

    public function oldSubcategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'old_subcategory_id');
    }

    public function newCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'new_category_id');
    }

    public function newSubcategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'new_subcategory_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
