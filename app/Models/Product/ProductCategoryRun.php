<?php

namespace App\Models\Product;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductCategoryRun extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_COMPLETED_WITH_ERRORS = 'completed_with_errors';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_ROLLED_BACK = 'rolled_back';

    public const SCOPE_ALL = 'all';

    public const SCOPE_ACTIVE = 'active';

    public const SCOPE_DRAFT = 'draft';

    public const SCOPE_CATEGORIES = 'categories';

    protected $fillable = [
        'status',
        'scope',
        'scope_payload',
        'batch_id',
        'primary_model',
        'cascade_model',
        'use_cascade',
        'total_products',
        'processed_products',
        'suggested_changes',
        'high_confidence_changes',
        'medium_confidence_changes',
        'low_confidence_changes',
        'applied_changes',
        'failed_batches',
        'last_error',
        'summary',
        'triggered_by',
        'applied_by',
        'rolled_back_by',
        'started_at',
        'completed_at',
        'applied_at',
        'rolled_back_at',
    ];

    protected function casts(): array
    {
        return [
            'scope_payload' => 'array',
            'summary' => 'array',
            'use_cascade' => 'boolean',
            'total_products' => 'integer',
            'processed_products' => 'integer',
            'suggested_changes' => 'integer',
            'high_confidence_changes' => 'integer',
            'medium_confidence_changes' => 'integer',
            'low_confidence_changes' => 'integer',
            'applied_changes' => 'integer',
            'failed_batches' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'applied_at' => 'datetime',
            'rolled_back_at' => 'datetime',
        ];
    }

    public function suggestions(): HasMany
    {
        return $this->hasMany(ProductCategorySuggestion::class, 'run_id');
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }

    public function appliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }

    public function rolledBackBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rolled_back_by');
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::STATUS_QUEUED, self::STATUS_PROCESSING], true);
    }

    /** @return array<string, mixed> */
    public function toApiArray(): array
    {
        $progressPercent = $this->total_products > 0
            ? min(100, (int) round(($this->processed_products / $this->total_products) * 100))
            : ($this->isActive() ? 0 : 100);

        return [
            'id' => $this->id,
            'status' => $this->status,
            'scope' => $this->scope,
            'scope_payload' => $this->scope_payload ?? [],
            'batch_id' => $this->batch_id,
            'primary_model' => $this->primary_model,
            'cascade_model' => $this->cascade_model,
            'use_cascade' => (bool) $this->use_cascade,
            'total_products' => $this->total_products,
            'processed_products' => $this->processed_products,
            'progress_percent' => $progressPercent,
            'suggested_changes' => $this->suggested_changes,
            'high_confidence_changes' => $this->high_confidence_changes,
            'medium_confidence_changes' => $this->medium_confidence_changes,
            'low_confidence_changes' => $this->low_confidence_changes,
            'applied_changes' => $this->applied_changes,
            'failed_batches' => $this->failed_batches,
            'last_error' => $this->last_error,
            'summary' => $this->summary ?? [],
            'triggered_by' => $this->triggeredBy ? [
                'id' => $this->triggeredBy->id,
                'email' => $this->triggeredBy->email,
                'username' => $this->triggeredBy->username,
            ] : null,
            'applied_by' => $this->appliedBy ? [
                'id' => $this->appliedBy->id,
                'email' => $this->appliedBy->email,
                'username' => $this->appliedBy->username,
            ] : null,
            'rolled_back_by' => $this->rolledBackBy ? [
                'id' => $this->rolledBackBy->id,
                'email' => $this->rolledBackBy->email,
                'username' => $this->rolledBackBy->username,
            ] : null,
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'applied_at' => $this->applied_at?->toIso8601String(),
            'rolled_back_at' => $this->rolled_back_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
