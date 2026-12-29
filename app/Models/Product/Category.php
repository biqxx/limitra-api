<?php

namespace App\Models\Product;

use App\Models\Image;
use Database\Factories\Product\CategoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory;

    public const BANNER_COLORS = [
        'sky',
        'peach',
        'mint',
        'lavender',
        'blush',
        'rose',
        'amber',
        'teal',
        'slate',
    ];

    protected $fillable = [
        'parent_id',
        'name',
        'slug',
        'description',
        'icon',
        'banner_color',
        'sort_order',
        'profit_markup_basis_points',
        'age_gated',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'profit_markup_basis_points' => 'integer',
            'age_gated' => 'boolean',
            'active' => 'boolean',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function subcategories(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function subcategoryProducts(): HasMany
    {
        return $this->hasMany(Product::class, 'subcategory_id');
    }

    public function images(): MorphMany
    {
        return $this->morphMany(Image::class, 'imageable');
    }

    /** The single canonical image for this category. */
    public function image(): HasOne
    {
        return $this->hasOne(Image::class, 'imageable_id')
            ->where('imageable_type', self::class)
            ->where('type', 'category_image');
    }
}
