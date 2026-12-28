<?php

namespace App\Models\Microstore;

use App\Models\Commission\CommissionTierAdjustment;
use App\Models\Commission\StoreCommission;
use App\Models\Order\Order;
use App\Models\Product\Product;
use App\Models\User;
use App\Models\User\Role;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Microstore extends Model
{
    public const SOCIAL_APPLICATION_FIELDS = ['social_handles', 'estimated_followers'];

    protected $hidden = self::SOCIAL_APPLICATION_FIELDS;

    protected $fillable = [
        'user_id',
        'type',
        'name',
        'slug',
        'tagline',
        'bio',
        'logo_url',
        'banner_url',
        'theme_color',
        'status',
        'moderation_status',
        'moderation_notes',
        'moderated_by',
        'moderated_at',
        'is_featured',
        'views_count',
        'orders_count',
        'total_revenue',
        'settings',
        'social_handles',
        'estimated_followers',
    ];

    protected function casts(): array
    {
        return [
            'is_featured' => 'boolean',
            'views_count' => 'integer',
            'orders_count' => 'integer',
            'total_revenue' => 'decimal:2',
            'settings' => 'array',
            'social_handles' => 'array',
            'estimated_followers' => 'integer',
            'moderated_at' => 'datetime',
        ];
    }

    protected function logoUrl(): Attribute
    {
        return Attribute::get(fn (?string $url) => $this->serveStoredImage($url, 'logo'));
    }

    protected function bannerUrl(): Attribute
    {
        return Attribute::get(fn (?string $url) => $this->serveStoredImage($url, 'banner'));
    }

    public static function imageUrl(string $path): string
    {
        return rtrim(config('app.url'), '/').'/api/v1/store-media/'.substr($path, strlen('microstores/'));
    }

    private function serveStoredImage(?string $url, string $kind): ?string
    {
        $directory = "microstores/{$this->id}/{$kind}/";
        $prefix = rtrim(Storage::disk('public')->url($directory), '/').'/';
        if ($url && str_starts_with($url, $prefix)) {
            $file = substr($url, strlen($prefix));
            if (preg_match('/^[a-zA-Z0-9]+\.(jpe?g|png|webp)$/D', $file)) {
                return self::imageUrl($directory.$file);
            }
        }

        return $url;
    }

    public function isPubliclyActive(): bool
    {
        return $this->status === 'active' && $this->moderation_status === 'approved';
    }

    public function isCelebrityStore(): bool
    {
        return $this->type === 'celebrity';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function moderatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moderated_by');
    }

    public function curatedProducts(): HasMany
    {
        return $this->hasMany(MicrostoreProduct::class)->orderByDesc('is_pinned')->orderBy('sort_order')->orderByDesc('id');
    }

    public function activeCuratedProducts(): HasMany
    {
        return $this->curatedProducts()->whereHas('product', fn ($query) => $query->where('status', 'active'));
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'microstore_products')
            ->withPivot(['custom_title', 'custom_description', 'sort_order', 'is_pinned', 'created_at'])
            ->withTimestamps();
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(MicrostoreEvent::class);
    }

    public function commissions(): HasMany
    {
        return $this->hasMany(StoreCommission::class);
    }

    public function commissionAdjustments(): HasMany
    {
        return $this->hasMany(CommissionTierAdjustment::class);
    }

    /**
     * Ensure the store owner has the matching microstore_owner or celebrity_store_owner role.
     */
    public function assignOwnerRole(): void
    {
        $roleName = $this->type === 'celebrity' ? 'celebrity_store_owner' : 'microstore_owner';
        $roleId = Role::query()->where('name', $roleName)->value('id');
        if ($roleId && $this->user_id) {
            $this->user()->first()?->roles()->syncWithoutDetaching([
                $roleId => ['is_primary' => false, 'assigned_at' => now()],
            ]);
        }
    }
}
