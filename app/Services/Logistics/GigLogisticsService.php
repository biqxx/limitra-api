<?php

namespace App\Services\Logistics;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GigLogisticsService
{
    public const PICKUP_HOME_DELIVERY = 1;

    public const PICKUP_SERVICE_CENTRE = 0;

    private const TOKEN_CACHE_KEY = 'gig:auth:access_token';

    public function login(bool $forceRefresh = false): string
    {
        if (! $forceRefresh) {
            $cached = Cache::get(self::TOKEN_CACHE_KEY);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        $email = (string) config('services.gig.email');
        $password = (string) config('services.gig.password');

        if ($email === '' || $password === '') {
            throw new RuntimeException('GIG Logistics credentials are not configured.');
        }

        $response = $this->baseClient()->post('/login', [
            'email' => $email,
            'password' => $password,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException('GIG Logistics authentication failed ('.$response->status().').');
        }

        $body = $response->json();
        $token = $body['data']['access-token'] ?? $body['access-token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new RuntimeException('GIG Logistics login response did not include an access token.');
        }

        Cache::put(
            self::TOKEN_CACHE_KEY,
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

        return Cache::remember('gig:local_stations', $ttl, function (): array {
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

        return Cache::remember("gig:service_centres:{$stationId}", $ttl, function () use ($stationId): array {
            $rows = $this->request('get', '/servicecentresbystation', ['StationId' => $stationId])['data'] ?? [];
            if (! is_array($rows)) {
                return [];
            }

            return collect($rows)
                ->filter(fn ($row): bool => is_array($row))
                ->map(fn (array $row): array => [
                    'id' => (int) ($row['ServiceCentreId'] ?? 0),
                    'name' => trim((string) ($row['ServiceCentreName'] ?? '')),
                    'code' => trim((string) ($row['ServiceCentreCode'] ?? '')),
                    'station_id' => (int) ($row['StationId'] ?? $stationId),
                    'station_name' => trim((string) ($row['StationName'] ?? '')),
                    'address' => trim((string) ($row['Address'] ?? '')),
                    'latitude' => isset($row['Latitude']) ? (float) $row['Latitude'] : null,
                    'longitude' => isset($row['Longitude']) ? (float) $row['Longitude'] : null,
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
            : collect($centres)->first();

        if ($serviceCentreId && ! $centre) {
            return null;
        }

        $lat = ($centre['latitude'] ?? null);
        $lng = ($centre['longitude'] ?? null);
        if ($lat !== null && abs($lat) <= 1.5 && $lng !== null && abs($lng) <= 1.5) {
            $fallback = collect($centres)->first(fn (array $c): bool => ($c['latitude'] ?? 0) > 2 || ($c['longitude'] ?? 0) > 2);
            if ($fallback) {
                $lat = $fallback['latitude'];
                $lng = $fallback['longitude'];
            }
        }

        return [
            'station_id' => $station['id'],
            'station_name' => $station['name'],
            'station_code' => $station['code'],
            'state_name' => $station['state_name'] ?: $station['name'],
            'service_centre_id' => $centre['id'] ?? null,
            'service_centre_name' => $centre['name'] ?? null,
            'latitude' => $lat ?? (float) config('services.gig.sender_latitude', 6.451),
            'longitude' => $lng ?? (float) config('services.gig.sender_longitude', 3.4844),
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
        $senderStationId = (int) config('services.gig.sender_station_id', 4);
        $vehicleType = (int) config('services.gig.default_vehicle_type', 2);
        $specialPackageId = (int) config('services.gig.default_special_package_id', 0);

        $location = $this->resolveLocation($receiverStationId, $receiverServiceCentreId);
        $receiverLat = $latitude ?? $location['latitude'] ?? (float) config('services.gig.sender_latitude', 6.451);
        $receiverLng = $longitude ?? $location['longitude'] ?? (float) config('services.gig.sender_longitude', 3.4844);

        $cacheKey = sprintf(
            'gig:fee:%d:%d:%s:%d:%s:%s',
            $senderStationId,
            $receiverStationId,
            number_format($effectiveWeight, 2, '.', ''),
            $effectivePickup,
            number_format($receiverLat, 4, '.', ''),
            number_format($receiverLng, 4, '.', ''),
        );

        $ttl = (int) config('services.gig.fee_cache_ttl', 3600);

        return Cache::remember($cacheKey, $ttl, function () use (
            $senderStationId,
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
                    'Description' => 'E-commerce Order',
                    'Quantity' => 1,
                    'ShipmentType' => 0,
                    'Weight' => $effectiveWeight,
                    'SpecialPackageId' => $specialPackageId,
                ]];

            $payload = [
                'SenderStationId' => $senderStationId,
                'ReceiverStationId' => $receiverStationId,
                'VehicleType' => $vehicleType,
                'IsPriorityShipment' => false,
                'PickUpOptions' => $effectivePickup,
                'SenderLocation' => [
                    'Latitude' => (float) config('services.gig.sender_latitude', 6.451),
                    'Longitude' => (float) config('services.gig.sender_longitude', 3.4844),
                ],
                'ReceiverLocation' => [
                    'Latitude' => $receiverLat,
                    'Longitude' => $receiverLng,
                ],
                'ShipmentItems' => $shipmentItems,
            ];

            $response = $this->request('post', '/price/v3', $payload);
            $data = $response['data'] ?? [];
            $fee = (float) ($data['GrandTotal'] ?? $data['DeliveryPrice'] ?? 0);

            return [
                'fee' => round(max(0, $fee), 2),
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
            throw new RuntimeException("{$msg} ({$response->status()})");
        }

        return $response->json() ?? [];
    }

    private function sendWithToken(string $token, string $method, string $path, array $payload)
    {
        $client = $this->baseClient()->withHeaders(['access-token' => $token]);

        return $method === 'get'
            ? $client->get($path, $payload)
            : $client->post($path, $payload);
    }

    private function baseClient(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.gig.base_url'), '/'))
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.gig.timeout', 15));
    }
}
