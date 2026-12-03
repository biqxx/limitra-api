<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AddressResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'type' => $this->type,
            'label' => $this->label,
            'recipient_name' => $this->recipient_name,
            'phone' => $this->phone,
            'line1' => $this->line1,
            'line2' => $this->line2,
            'city' => $this->city,
            'landmark' => $this->landmark,
            'state' => $this->state,
            'country' => $this->country,
            'postal_code' => $this->postal_code,
            'redstar_city_code' => $this->redstar_city_code,
            'redstar_town_id' => $this->redstar_town_id,
            'gig_station_id' => $this->gig_station_id,
            'gig_service_centre_id' => $this->gig_service_centre_id,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'is_default' => $this->is_default,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
