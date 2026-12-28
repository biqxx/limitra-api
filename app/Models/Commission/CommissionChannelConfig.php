<?php

namespace App\Models\Commission;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommissionChannelConfig extends Model
{
    public const CHANNEL_AFFILIATE = 'affiliate';

    public const CHANNEL_MICROSTORE = 'microstore';

    public const CHANNEL_CELEBRITY_STORE = 'celebrity_store';

    public const CHANNELS = [
        self::CHANNEL_AFFILIATE,
        self::CHANNEL_MICROSTORE,
        self::CHANNEL_CELEBRITY_STORE,
    ];

    public const TIER_MODE_MARGINAL = 'marginal';

    public const TIER_MODE_RETROACTIVE = 'retroactive';

    public const TIER_MODES = [
        self::TIER_MODE_MARGINAL,
        self::TIER_MODE_RETROACTIVE,
    ];

    public const TIER_BEHAVIOR_ADDITIVE = 'additive';

    public const TIER_BEHAVIOR_OVERRIDE = 'override';

    public const TIER_BEHAVIORS = [
        self::TIER_BEHAVIOR_ADDITIVE,
        self::TIER_BEHAVIOR_OVERRIDE,
    ];

    public const DEFAULT_GLOBAL_BPS = [
        self::CHANNEL_AFFILIATE => 500,
        self::CHANNEL_MICROSTORE => 1000,
        self::CHANNEL_CELEBRITY_STORE => 1500,
    ];

    protected $fillable = [
        'channel',
        'global_rate_basis_points',
        'tier_application_mode',
        'tier_rate_behavior',
        'is_active',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'global_rate_basis_points' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public static function channelForMicrostoreType(?string $type): string
    {
        return $type === 'celebrity'
            ? self::CHANNEL_CELEBRITY_STORE
            : self::CHANNEL_MICROSTORE;
    }

    public static function labelForChannel(string $channel): string
    {
        return match ($channel) {
            self::CHANNEL_AFFILIATE => 'Affiliate',
            self::CHANNEL_MICROSTORE => 'MicroStore',
            self::CHANNEL_CELEBRITY_STORE => 'Celebrity Store',
            default => ucfirst(str_replace('_', ' ', $channel)),
        };
    }
}
