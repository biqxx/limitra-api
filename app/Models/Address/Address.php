<?php

namespace App\Models\Address;

use App\Models\Order\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Address extends Model
{
    protected $fillable = [
        'user_id',
        'type',
        'label',
        'recipient_name',
        'phone',
        'line1',
        'line2',
        'city',
        'landmark',
        'state',
        'country',
        'postal_code',
        'redstar_city_code',
        'redstar_town_id',
        'gig_station_id',
        'gig_service_centre_id',
        'latitude',
        'longitude',
        'is_default',
    ];

    protected function casts(): array
    {
        return [
            'redstar_town_id' => 'integer',
            'gig_station_id' => 'integer',
            'gig_service_centre_id' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'is_default' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'shipping_address_id');
    }
}
