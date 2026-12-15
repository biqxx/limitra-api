<?php

namespace App\Models\Product;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PricingRecalculationRun extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_COMPLETED_WITH_ERRORS = 'completed_with_errors';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_CANCELLED = 'cancelled';

    public const SCOPE_ALL = 'all';

    public const SCOPE_GLOBAL_MARKUP = 'global_markup';

    public const SCOPE_CATEGORY = 'category';

    public const SCOPE_SUBCATEGORY = 'subcategory';

    public const SCOPE_MIXED = 'mixed';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'scope_payload' => 'array',
            'error_sample' => 'array',
            'total_sources' => 'integer',
            'processed_sources' => 'integer',
            'updated_sources' => 'integer',
            'skipped_sources' => 'integer',
            'failed_sources' => 'integer',
            'discounts_preserved' => 'integer',
            'discounts_cleared' => 'integer',
            'auto_approve' => 'boolean',
            'preserve_discounts' => 'boolean',
            'triggered_by' => 'integer',
            'superseded_by_id' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }

    public function isActive(): bool
    {
        return in_array($this->status, [
            self::STATUS_QUEUED,
            self::STATUS_PROCESSING,
        ], true);
    }

    public function isTerminal(): bool
    {
        return ! $this->isActive();
    }

    public function progressPercent(): int
    {
        if ($this->total_sources > 0) {
            return min(100, (int) round(($this->processed_sources / $this->total_sources) * 100));
        }

        return $this->isTerminal() ? 100 : 0;
    }

    public function scopeLabel(): string
    {
        $payload = is_array($this->scope_payload) ? $this->scope_payload : [];

        if ($this->scope === self::SCOPE_ALL || ($payload['include_all'] ?? false)) {
            return 'All sourced products';
        }

        if ($this->scope === self::SCOPE_GLOBAL_MARKUP) {
            return 'Global markup (inheriting products)';
        }

        $categoryCount = count($payload['category_ids'] ?? []);
        $subcategoryCount = count($payload['subcategory_ids'] ?? []);
        $includeGlobal = (bool) ($payload['include_global_markup'] ?? false);

        if ($this->scope === self::SCOPE_CATEGORY && $categoryCount === 1 && $subcategoryCount === 0 && ! $includeGlobal) {
            return '1 category markup';
        }

        if ($this->scope === self::SCOPE_SUBCATEGORY && $subcategoryCount === 1 && $categoryCount === 0 && ! $includeGlobal) {
            return '1 subcategory markup';
        }

        $parts = [];
        if ($includeGlobal) {
            $parts[] = 'global markup';
        }
        if ($categoryCount > 0) {
            $parts[] = $categoryCount === 1 ? '1 category markup' : "{$categoryCount} category markups";
        }
        if ($subcategoryCount > 0) {
            $parts[] = $subcategoryCount === 1 ? '1 subcategory markup' : "{$subcategoryCount} subcategory markups";
        }

        return $parts !== [] ? implode(' & ', $parts) : 'Catalog pricing update';
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'scope' => $this->scope,
            'scope_label' => ucfirst($this->scopeLabel()),
            'status' => $this->status,
            'batch_id' => $this->batch_id,
            'total_sources' => (int) $this->total_sources,
            'processed_sources' => (int) $this->processed_sources,
            'updated_sources' => (int) $this->updated_sources,
            'skipped_sources' => (int) $this->skipped_sources,
            'failed_sources' => (int) $this->failed_sources,
            'discounts_preserved' => (int) $this->discounts_preserved,
            'discounts_cleared' => (int) $this->discounts_cleared,
            'progress_percent' => $this->progressPercent(),
            'error_sample' => $this->error_sample ?? [],
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
