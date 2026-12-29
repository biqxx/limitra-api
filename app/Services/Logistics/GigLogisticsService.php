<?php

namespace App\Services\Logistics;

use App\Exceptions\GigLogisticsException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class GigLogisticsService
{
    public const PICKUP_HOME_DELIVERY = 0;

    public const PICKUP_SERVICE_CENTRE = 1;

    public const VEHICLE_CAR = 0;

    public const VEHICLE_BIKE = 1;

    public const VEHICLE_VAN = 2;

    /**
     * Verified Nigerian city fallback coordinates for stations whose GIG
     * service-centre records contain missing or corrupt out-of-country coords.
     *
     * @var array<string, array{0: float, 1: float}>
     */
    private const STATION_FALLBACK_COORDS = [
        'ABA' => [5.1066, 7.3667],
        'ABL' => [6.3249, 8.1137],
        'ABAKALIKI' => [6.3249, 8.1137],
        'ABEOKU' => [7.1475, 3.3619],
        'ABEOKUTA' => [7.1475, 3.3619],
        'ABV' => [9.0765, 7.3986],
        'ABUJA' => [9.0765, 7.3986],
        'ADO' => [7.6211, 5.2215],
        'ADO EKITI' => [7.6211, 5.2215],
        'AKE' => [7.2571, 5.2058],
        'AKURE' => [7.2571, 5.2058],
        'ASA' => [6.1982, 6.7319],
        'ASABA' => [6.1982, 6.7319],
        'AUC' => [7.0676, 6.2636],
        'AUCHI' => [7.0676, 6.2636],
        'AWKA' => [6.2107, 7.0741],
        'BAU' => [10.3158, 9.8442],
        'BAUCHI' => [10.3158, 9.8442],
        'BNI' => [6.3350, 5.6037],
        'BENIN' => [6.3350, 5.6037],
        'CAL' => [4.9757, 8.3417],
        'CALABAR' => [4.9757, 8.3417],
        'ENU' => [6.4584, 7.5464],
        'ENUGU' => [6.4584, 7.5464],
        'IBA' => [7.3775, 3.9470],
        'IBADAN' => [7.3775, 3.9470],
        'ILR' => [8.4966, 4.5421],
        'ILORIN' => [8.4966, 4.5421],
        'JOS' => [9.8965, 8.8583],
        'KAD' => [10.5105, 7.4165],
        'KADUNA' => [10.5105, 7.4165],
        'KAN' => [12.0022, 8.5920],
        'KANO' => [12.0022, 8.5920],
        'KAT' => [12.9908, 7.6018],
        'KATSINA' => [12.9908, 7.6018],
        'LOS' => [6.5244, 3.3792],
        'LAGOS' => [6.5244, 3.3792],
        'LKJ' => [7.7969, 6.7405],
        'LOKOJA' => [7.7969, 6.7405],
        'MAI' => [11.8311, 13.1510],
        'MAIDUGURI' => [11.8311, 13.1510],
        'MDI' => [7.7322, 8.5391],
        'MAKURDI' => [7.7322, 8.5391],
        'MNA' => [9.6139, 6.5569],
        'MINNA' => [9.6139, 6.5569],
        'NNE' => [6.0195, 6.9172],
        'NNEWI' => [6.0195, 6.9172],
        'OGB' => [8.1335, 4.2407],
        'OGBOMOSHO' => [8.1335, 4.2407],
        'ONA' => [6.1498, 6.7857],
        'ONITSHA' => [6.1498, 6.7857],
        'ORI' => [5.4836, 7.0333],
        'OWERRI' => [5.4836, 7.0333],
        'PHC' => [4.8156, 7.0498],
        'PORT HARCOURT' => [4.8156, 7.0498],
        'UYO' => [5.0377, 7.9128],
        'QRW' => [5.5167, 5.7500],
        'WARRI' => [5.5167, 5.7500],
        'ZRI' => [11.0667, 7.7000],
        'ZARIA' => [11.0667, 7.7000],
    ];

    public static function isValidNigeriaCoordinate(mixed $lat, mixed $lng): bool
    {
        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return false;
        }

        $latF = (float) $lat;
        $lngF = (float) $lng;

        return $latF >= 4.0 && $latF <= 14.2 && $lngF >= 2.5 && $lngF <= 15.0;
    }

    public static function vehicleTypeForWeight(float $weightKg, ?int $configured = null): int
    {
        if ($weightKg > 50.0) {
            return self::VEHICLE_VAN;
        }

        if ($weightKg > 20.0) {
            return self::VEHICLE_CAR;
        }

        return $configured ?? self::VEHICLE_BIKE;
    }

    public function isBookingEnabled(): bool
    {
        return (bool) config('services.gig.booking_enabled', false);
    }

    private function cachePrefix(): string
    {
        return 'gig:'.hash('sha256', config('services.gig.base_url').'|'.config('services.gig.email'));
    }

    public function login(bool $forceRefresh = false): string
    {
        $cacheKey = $this->cachePrefix().':auth:access_token';
        if (! $forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        $email = (string) config('services.gig.email');
        $password = (string) config('services.gig.password');

        if ($email === '' || $password === '') {
            throw new GigLogisticsException('GIG Logistics credentials are not configured.');
        }

        try {
            $response = $this->baseClient()->post('/login', [
                'email' => $email,
                'password' => $password,
            ]);
        } catch (ConnectionException $exception) {
            throw new GigLogisticsException('GIG Logistics is temporarily unreachable.', previous: $exception);
        }

        if (! $response->successful()) {
            throw new GigLogisticsException('GIG Logistics authentication failed ('.$response->status().').');
        }

        $body = $response->json();
        $token = $body['data']['access-token'] ?? $body['access-token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new GigLogisticsException('GIG Logistics login response did not include an access token.');
        }

        Cache::put(
            $cacheKey,
            $token,
            max(60, (int) config('services.gig.token_cache_ttl', 43200)),
        );

        return $token;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function stations(): array
    {
        $ttl = (int) config('services.gig.location_cache_ttl', 86400);

        return Cache::remember($this->cachePrefix().':local_stations', $ttl, function (): array {
            $rows = $this->request('get', '/localstations/get')['data'] ?? [];
            if (! is_array($rows)) {
                return [];
            }

            return collect($rows)
                ->filter(fn ($row): bool => is_array($row) && empty($row['IsDeleted']))
                ->map(fn (array $row): array => [
                    'id' => (int) ($row['StationId'] ?? 0),
                    'name' => trim((string) ($row['StationName'] ?? '')),
                    'code' => trim((string) ($row['StationCode'] ?? '')),
                    'state_id' => (int) ($row['StateId'] ?? 0),
                    'state_name' => trim((string) ($row['StateName'] ?? '')),
                    'super_service_centre_id' => (int) ($row['SuperServiceCentreId'] ?? 0),
                ])
                ->filter(fn (array $row): bool => $row['id'] > 0 && $row['name'] !== '')
                ->sortBy('name')
                ->values()
                ->all();
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function serviceCentres(int $stationId): array
    {
        $ttl = (int) config('services.gig.location_cache_ttl', 86400);

        return Cache::remember($this->cachePrefix().":service_centres:{$stationId}", $ttl, function () use ($stationId): array {
            $rows = $this->request('get', '/servicecentresbystation', ['StationId' => $stationId])['data'] ?? [];
            if (! is_array($rows)) {
                return [];
            }

            return collect($rows)
                ->filter(fn ($row): bool => is_array($row))
                ->map(function (array $row) use ($stationId): array {
                    $rawLat = isset($row['Latitude']) && is_numeric($row['Latitude']) ? (float) $row['Latitude'] : null;
                    $rawLng = isset($row['Longitude']) && is_numeric($row['Longitude']) ? (float) $row['Longitude'] : null;
                    $validCoords = self::isValidNigeriaCoordinate($rawLat, $rawLng);

                    return [
                        'id' => (int) ($row['ServiceCentreId'] ?? 0),
                        'name' => trim((string) ($row['ServiceCentreName'] ?? '')),
                        'code' => trim((string) ($row['ServiceCentreCode'] ?? '')),
                        'station_id' => (int) ($row['StationId'] ?? $stationId),
                        'station_name' => trim((string) ($row['StationName'] ?? '')),
                        'address' => trim((string) ($row['Address'] ?? '')),
                        'latitude' => $validCoords ? $rawLat : null,
                        'longitude' => $validCoords ? $rawLng : null,
                    ];
                })
                ->filter(fn (array $row): bool => $row['id'] > 0
                    && $row['name'] !== ''
                    && ! str_starts_with(strtoupper($row['name']), 'ZZTTEST'))
                ->sortBy('name')
                ->values()
                ->all();
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function pickupTypes(): array
    {
        return [
            ['id' => self::PICKUP_HOME_DELIVERY, 'code' => 'home_delivery', 'name' => 'Home Delivery'],
            ['id' => self::PICKUP_SERVICE_CENTRE, 'code' => 'service_centre', 'name' => 'Service Centre Pickup'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resolveLocation(int $stationId, ?int $serviceCentreId = null): ?array
    {
        $station = collect($this->stations())->firstWhere('id', $stationId);
        if (! $station) {
            return null;
        }

        $centres = $this->serviceCentres($stationId);
        $centre = $serviceCentreId
            ? collect($centres)->firstWhere('id', $serviceCentreId)
            : null;

        if ($serviceCentreId && ! $centre) {
            return null;
        }

        $lat = $centre['latitude'] ?? null;
        $lng = $centre['longitude'] ?? null;
        if (! self::isValidNigeriaCoordinate($lat, $lng)) {
            $stationFallback = self::STATION_FALLBACK_COORDS[strtoupper($station['code'])]
                ?? self::STATION_FALLBACK_COORDS[strtoupper($station['name'])]
                ?? null;

            if ($serviceCentreId === null && $stationFallback) {
                [$lat, $lng] = $stationFallback;
            } else {
                $fallbackCentre = collect($centres)->first(
                    fn (array $c): bool => self::isValidNigeriaCoordinate($c['latitude'] ?? null, $c['longitude'] ?? null),
                );
                if ($fallbackCentre) {
                    $lat = (float) $fallbackCentre['latitude'];
                    $lng = (float) $fallbackCentre['longitude'];
                } elseif ($stationFallback) {
                    [$lat, $lng] = $stationFallback;
                } else {
                    $lat = null;
                    $lng = null;
                }
            }
        }

        return [
            'station_id' => $station['id'],
            'station_name' => $station['name'],
            'station_code' => $station['code'],
            'state_name' => $station['state_name'] ?: $station['name'],
            'service_centre_id' => $centre['id'] ?? null,
            'service_centre_name' => $centre['name'] ?? null,
            'service_centre_address' => $centre['address'] ?? null,
            'latitude' => $lat,
            'longitude' => $lng,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $items
     * @return array<string, mixed>
     */
    public function calculateDeliveryFee(
        int $receiverStationId,
        ?int $receiverServiceCentreId = null,
        ?float $weightKg = null,
        ?int $pickupOptions = null,
        ?float $latitude = null,
        ?float $longitude = null,
        ?array $items = null,
    ): array {
        $effectiveWeight = max(0.5, round($weightKg ?? (float) config('services.gig.default_weight_kg', 1.0), 2));
        $effectivePickup = $pickupOptions ?? (int) config('services.gig.default_pickup_options', self::PICKUP_HOME_DELIVERY);
        if (! in_array($effectivePickup, [self::PICKUP_HOME_DELIVERY, self::PICKUP_SERVICE_CENTRE], true)) {
            throw new GigLogisticsException('GIG Logistics pickup option is invalid.');
        }
        $senderStationId = (int) config('services.gig.sender_station_id', 4);
        $vehicleType = self::vehicleTypeForWeight(
            $effectiveWeight,
            (int) config('services.gig.default_vehicle_type', self::VEHICLE_BIKE),
        );
        $specialPackageId = (int) config('services.gig.default_special_package_id', 0);

        $location = $this->resolveLocation($receiverStationId, $receiverServiceCentreId);
        if (! $location || ($effectivePickup === self::PICKUP_SERVICE_CENTRE && ! $receiverServiceCentreId)) {
            throw new GigLogisticsException('A valid GIG delivery location is required.');
        }
        $useCallerCoords = $effectivePickup === self::PICKUP_HOME_DELIVERY
            && self::isValidNigeriaCoordinate($latitude, $longitude);
        $receiverLat = $useCallerCoords ? (float) $latitude : $location['latitude'];
        $receiverLng = $useCallerCoords ? (float) $longitude : $location['longitude'];

        if ($receiverLat === null || $receiverLng === null) {
            throw new GigLogisticsException('GIG Logistics did not provide coordinates for this delivery location.');
        }

        $senderLat = (float) config('services.gig.sender_latitude', 6.451);
        $senderLng = (float) config('services.gig.sender_longitude', 3.4844);

        $cacheKey = sprintf(
            $this->cachePrefix().':fee:%d:%s:%s:%d:%d:%d:%s:%d:%s:%s:%s',
            $senderStationId,
            number_format($senderLat, 4, '.', ''),
            number_format($senderLng, 4, '.', ''),
            $receiverStationId,
            $receiverServiceCentreId ?? 0,
            $vehicleType,
            number_format($effectiveWeight, 2, '.', ''),
            $effectivePickup,
            number_format($receiverLat, 4, '.', ''),
            number_format($receiverLng, 4, '.', ''),
            hash('sha256', json_encode([$specialPackageId, $items], JSON_THROW_ON_ERROR)),
        );

        $ttl = (int) config('services.gig.fee_cache_ttl', 3600);

        return Cache::remember($cacheKey, $ttl, function () use (
            $senderStationId,
            $senderLat,
            $senderLng,
            $receiverStationId,
            $vehicleType,
            $effectivePickup,
            $receiverLat,
            $receiverLng,
            $effectiveWeight,
            $specialPackageId,
            $items,
        ): array {
            $shipmentItems = $items && count($items) > 0
                ? $items
                : [[
                    'ItemName' => 'E-commerce Order',
                    'Description' => 'E-commerce Order',
                    'Quantity' => 1,
                    'ShipmentType' => 1,
                    'Weight' => $effectiveWeight,
                    'IsVolumetric' => false,
                    'Length' => 10,
                    'Width' => 10,
                    'Height' => 10,
                    'SpecialPackageId' => $specialPackageId,
                ]];

            $payload = [
                'SenderStationId' => $senderStationId,
                'ReceiverStationId' => $receiverStationId,
                'VehicleType' => $vehicleType,
                'IsPriorityShipment' => false,
                'PickUpOptions' => $effectivePickup,
                'SenderLocation' => [
                    'Latitude' => $senderLat,
                    'Longitude' => $senderLng,
                ],
                'ReceiverLocation' => [
                    'Latitude' => $receiverLat,
                    'Longitude' => $receiverLng,
                ],
                'ShipmentItems' => $shipmentItems,
            ];

            $response = $this->request('post', '/price/v3', $payload);
            $data = $response['data'] ?? [];
            $fee = $data['GrandTotal'] ?? $data['DeliveryPrice'] ?? null;
            if (! is_numeric($fee) || ! is_finite((float) $fee) || (float) $fee < 0) {
                throw new GigLogisticsException('GIG Logistics did not return a valid delivery price.');
            }

            return [
                'fee' => round((float) $fee, 2),
                'raw' => $response,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPreshipment(array $payload): array
    {
        if (! $this->isBookingEnabled()) {
            throw new GigLogisticsException('GIG Logistics booking is currently paused pending account confirmation.', 503);
        }

        return $this->request('post', '/capture/preshipment', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function trackShipment(string $waybillNo): array
    {
        return $this->request('get', '/track/mobileShipment', ['Waybill' => $waybillNo]);
    }

    /**
     * @return array<string, mixed>
     */
    public function generateInvoice(string $waybillNo): array
    {
        return $this->request('post', '/invoice/generate', ['Waybill' => $waybillNo]);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelPreshipment(string $waybillNo, string $reason = 'Cancelled by merchant'): array
    {
        return $this->request('post', '/cancel/preshipment', [
            'Waybill' => $waybillNo,
            'CancelReason' => $reason,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $payload = []): array
    {
        $token = $this->login();
        $response = $this->sendWithToken($token, $method, $path, $payload);

        if ($response->status() === 401) {
            $token = $this->login(forceRefresh: true);
            $response = $this->sendWithToken($token, $method, $path, $payload);
        }

        if (! $response->successful()) {
            $msg = $response->json('message') ?: 'GIG Logistics request failed.';
            throw new GigLogisticsException("{$msg} ({$response->status()})", $response->status());
        }

        $body = $response->json();
        if (! is_array($body) || ($body['success'] ?? true) === false) {
            throw new GigLogisticsException('GIG Logistics returned an invalid or unsuccessful response.');
        }

        return $body;
    }

    private function sendWithToken(string $token, string $method, string $path, array $payload)
    {
        $client = $this->baseClient()->withHeaders(['access-token' => $token]);

        try {
            return $method === 'get' ? $client->get($path, $payload) : $client->post($path, $payload);
        } catch (ConnectionException $exception) {
            throw new GigLogisticsException('GIG Logistics is temporarily unreachable.', previous: $exception);
        }
    }

    private function baseClient(): PendingRequest
    {
        $baseUrl = rtrim((string) config('services.gig.base_url'), '/');
        if ($baseUrl === '') {
            throw new GigLogisticsException('GIG Logistics endpoint is not configured.');
        }

        return Http::baseUrl($baseUrl)
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.gig.timeout', 15));
    }
}
