<?php

namespace App\Services\Logistics;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class GoogleMapsService
{
    /**
     * Normalized Nigerian state / major city aliases to help match geocoded
     * results to GIG Logistics station names.
     *
     * @var array<string, string[]>
     */
    private const STATE_STATION_ALIASES = [
        'FEDERAL CAPITAL TERRITORY' => ['ABUJA', 'FCT'],
        'FCT' => ['ABUJA'],
        'ABUJA' => ['ABUJA'],
        'RIVERS' => ['PORT HARCOURT', 'PHC'],
        'EDO' => ['BENIN', 'AUCHI'],
        'OYO' => ['IBADAN', 'OGBOMOSHO'],
        'OGUN' => ['ABEOKUTA'],
        'DELTA' => ['WARRI', 'ASABA'],
        'AKWA IBOM' => ['UYO'],
        'CROSS RIVER' => ['CALABAR'],
        'BORNO' => ['MAIDUGURI'],
        'ANAMBRA' => ['AWKA', 'ONITSHA', 'NNEWI'],
        'IMO' => ['OWERRI'],
        'ABIA' => ['ABA'],
        'ONDO' => ['AKURE'],
        'EKITI' => ['ADO EKITI', 'ADO'],
        'KWARA' => ['ILORIN'],
        'PLATEAU' => ['JOS'],
        'KOGI' => ['LOKOJA'],
        'BENUE' => ['MAKURDI'],
        'NIGER' => ['MINNA'],
        'EBONYI' => ['ABAKALIKI'],
        'KADUNA' => ['KADUNA', 'ZARIA'],
        'LAGOS' => ['LAGOS'],
        'KANO' => ['KANO'],
        'ENUGU' => ['ENUGU'],
        'BAUCHI' => ['BAUCHI'],
        'KATSINA' => ['KATSINA'],
    ];

    public function __construct(
        private readonly GigLogisticsService $gig,
    ) {}

    public function isConfigured(): bool
    {
        return $this->apiKey() !== '';
    }

    /**
     * @return array{configured: bool, provider: string, suggestions: array<int, array<string, mixed>>}
     */
    public function autocomplete(string $query, ?string $sessionToken = null, ?string $stateHint = null): array
    {
        $trimmed = trim($query);
        if (! $this->isConfigured()) {
            return [
                'configured' => false,
                'provider' => 'unconfigured',
                'suggestions' => [],
            ];
        }

        if (mb_strlen($trimmed) < 3) {
            return [
                'configured' => true,
                'provider' => 'google_maps',
                'suggestions' => [],
            ];
        }

        $input = $trimmed;
        $hint = trim((string) $stateHint);
        if ($hint !== '' && ! str_contains(mb_strtolower($input), mb_strtolower($hint))) {
            $input .= ', '.$hint;
        }

        try {
            $params = [
                'input' => $input,
                'components' => 'country:ng',
                'key' => $this->apiKey(),
            ];
            if ($sessionToken !== null && trim($sessionToken) !== '') {
                $params['sessiontoken'] = trim($sessionToken);
            }

            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->get('https://maps.googleapis.com/maps/api/place/autocomplete/json', $params);

            if (! $response->successful()) {
                return [
                    'configured' => true,
                    'provider' => 'google_maps',
                    'suggestions' => [],
                ];
            }

            $status = (string) $response->json('status', '');
            if ($status !== 'OK' && $status !== 'ZERO_RESULTS') {
                return [
                    'configured' => true,
                    'provider' => 'google_maps',
                    'suggestions' => [],
                ];
            }

            $predictions = $response->json('predictions', []);
            if (! is_array($predictions)) {
                $predictions = [];
            }

            $suggestions = collect($predictions)
                ->filter(fn ($item): bool => is_array($item) && ! empty($item['place_id']))
                ->map(fn (array $item): array => [
                    'place_id' => (string) $item['place_id'],
                    'description' => (string) ($item['description'] ?? ''),
                    'main_text' => (string) data_get($item, 'structured_formatting.main_text', $item['description'] ?? ''),
                    'secondary_text' => (string) data_get($item, 'structured_formatting.secondary_text', ''),
                ])
                ->values()
                ->all();

            return [
                'configured' => true,
                'provider' => 'google_maps',
                'suggestions' => $suggestions,
            ];
        } catch (\Throwable) {
            return [
                'configured' => true,
                'provider' => 'google_maps',
                'suggestions' => [],
            ];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function placeDetails(string $placeId, ?string $sessionToken = null): ?array
    {
        $trimmedId = trim($placeId);
        if (! $this->isConfigured() || $trimmedId === '') {
            return null;
        }

        try {
            $params = [
                'place_id' => $trimmedId,
                'fields' => 'formatted_address,geometry,address_components,name',
                'key' => $this->apiKey(),
            ];
            if ($sessionToken !== null && trim($sessionToken) !== '') {
                $params['sessiontoken'] = trim($sessionToken);
            }

            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->get('https://maps.googleapis.com/maps/api/place/details/json', $params);

            if (! $response->successful() || $response->json('status') !== 'OK') {
                return null;
            }

            $result = $response->json('result');
            if (! is_array($result)) {
                return null;
            }

            return $this->formatGooglePlaceResult($result);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Forward-geocode a Nigerian street address into verified Nigeria coordinates.
     * Uses Google Maps when GOOGLE_MAPS_API_KEY is configured, otherwise falls back
     * to OpenStreetMap Nominatim (when enabled).
     *
     * @return array<string, mixed>|null
     */
    public function geocodeAddress(
        string $line1,
        ?string $city = null,
        ?string $state = null,
        ?string $landmark = null,
    ): ?array {
        $parts = array_values(array_filter(array_map(
            static fn (?string $v): string => trim((string) $v),
            [$line1, $landmark, $city, $state],
        ), static fn (string $v): bool => $v !== ''));

        if ($parts === []) {
            return null;
        }

        $query = implode(', ', $parts);
        if (! str_contains(mb_strtolower($query), 'nigeria')) {
            $query .= ', Nigeria';
        }

        $cacheKey = 'geo:fwd:v1:'.hash('sha256', mb_strtolower($query));
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && GigLogisticsService::isValidNigeriaCoordinate($cached['latitude'] ?? null, $cached['longitude'] ?? null)) {
            return $cached;
        }

        $result = $this->googleForwardGeocode($query);

        if (! $result && $this->shouldUseNominatimFallback()) {
            $result = $this->nominatimForwardGeocode($query);

            // If full street+landmark wasn't mapped, retry once with City, State, Nigeria
            if (! $result) {
                $fallbackParts = array_values(array_filter(array_map(
                    static fn (?string $v): string => trim((string) $v),
                    [$city, $state],
                ), static fn (string $v): bool => $v !== ''));

                if ($fallbackParts !== []) {
                    $fallbackQuery = implode(', ', $fallbackParts).', Nigeria';
                    if (mb_strtolower($fallbackQuery) !== mb_strtolower($query)) {
                        $result = $this->nominatimForwardGeocode($fallbackQuery);
                    }
                }
            }
        }

        if ($result && GigLogisticsService::isValidNigeriaCoordinate($result['latitude'] ?? null, $result['longitude'] ?? null)) {
            Cache::put($cacheKey, $result, $this->cacheTtl());

            return $result;
        }

        return null;
    }

    /**
     * Reverse-geocode verified Nigeria GPS coordinates into address fields.
     *
     * @return array<string, mixed>|null
     */
    public function reverseGeocode(float $latitude, float $longitude): ?array
    {
        if (! GigLogisticsService::isValidNigeriaCoordinate($latitude, $longitude)) {
            return null;
        }

        $cacheKey = sprintf(
            'geo:rev:v1:%s:%s',
            number_format($latitude, 4, '.', ''),
            number_format($longitude, 4, '.', ''),
        );
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $result = $this->googleReverseGeocode($latitude, $longitude);

        if (! $result && $this->shouldUseNominatimFallback()) {
            $result = $this->nominatimReverseGeocode($latitude, $longitude);
        }

        if ($result) {
            $result['latitude'] = $latitude;
            $result['longitude'] = $longitude;
            Cache::put($cacheKey, $result, $this->cacheTtl());

            return $result;
        }

        return null;
    }

    /**
     * Match a Nigerian state/city name to a GIG Logistics station ID & name.
     *
     * @return array{id: int, name: string}|null
     */
    public function matchGigStation(?string $state, ?string $city = null): ?array
    {
        $cleanState = $this->normalizeRegionName($state);
        $cleanCity = $this->normalizeRegionName($city);
        if ($cleanState === '' && $cleanCity === '') {
            return null;
        }

        try {
            $stations = $this->gig->stations();
        } catch (\Throwable) {
            return null;
        }

        if ($stations === []) {
            return null;
        }

        // 1. Exact city/station name match (e.g., Warri vs Asaba in Delta, Onitsha vs Awka in Anambra).
        if ($cleanCity !== '') {
            foreach ($stations as $station) {
                $sName = $this->normalizeRegionName($station['name'] ?? '');
                if ($sName !== '' && ($sName === $cleanCity || str_contains($cleanCity, $sName) || str_contains($sName, $cleanCity))) {
                    return ['id' => (int) $station['id'], 'name' => (string) $station['name']];
                }
            }
        }

        // 2. Alias lookup based on Nigerian state name.
        if ($cleanState !== '') {
            foreach (self::STATE_STATION_ALIASES as $aliasState => $targets) {
                if ($cleanState === $aliasState || str_contains($cleanState, $aliasState)) {
                    foreach ($targets as $target) {
                        foreach ($stations as $station) {
                            $sName = $this->normalizeRegionName($station['name'] ?? '');
                            $sCode = strtoupper(trim((string) ($station['code'] ?? '')));
                            if ($sName === $target || $sCode === $target) {
                                return ['id' => (int) $station['id'], 'name' => (string) $station['name']];
                            }
                        }
                    }
                }
            }

            // 3. Direct station state_name or name match.
            foreach ($stations as $station) {
                $sState = $this->normalizeRegionName($station['state_name'] ?? '');
                $sName = $this->normalizeRegionName($station['name'] ?? '');
                if ($sState === $cleanState || $sName === $cleanState) {
                    return ['id' => (int) $station['id'], 'name' => (string) $station['name']];
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function googleForwardGeocode(string $query): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->get('https://maps.googleapis.com/maps/api/geocode/json', [
                    'address' => $query,
                    'components' => 'country:NG',
                    'key' => $this->apiKey(),
                ]);

            if (! $response->successful() || $response->json('status') !== 'OK') {
                return null;
            }

            $result = $response->json('results.0');
            if (! is_array($result)) {
                return null;
            }

            return $this->formatGooglePlaceResult($result);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function googleReverseGeocode(float $latitude, float $longitude): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->get('https://maps.googleapis.com/maps/api/geocode/json', [
                    'latlng' => "{$latitude},{$longitude}",
                    'key' => $this->apiKey(),
                ]);

            if (! $response->successful() || $response->json('status') !== 'OK') {
                return null;
            }

            $result = $response->json('results.0');
            if (! is_array($result)) {
                return null;
            }

            return $this->formatGooglePlaceResult($result);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>|null
     */
    private function formatGooglePlaceResult(array $result): ?array
    {
        $lat = data_get($result, 'geometry.location.lat');
        $lng = data_get($result, 'geometry.location.lng');
        if (! GigLogisticsService::isValidNigeriaCoordinate($lat, $lng)) {
            return null;
        }

        $components = $result['address_components'] ?? [];
        if (! is_array($components)) {
            $components = [];
        }

        $streetNumber = $this->extractComponent($components, 'street_number');
        $route = $this->extractComponent($components, 'route');
        $sublocality = $this->extractComponent($components, 'sublocality_level_1')
            ?: $this->extractComponent($components, 'sublocality')
            ?: $this->extractComponent($components, 'neighborhood');
        $locality = $this->extractComponent($components, 'locality');
        $lga = $this->extractComponent($components, 'administrative_area_level_2');
        $state = $this->extractComponent($components, 'administrative_area_level_1');
        $postalCode = $this->extractComponent($components, 'postal_code');

        $cleanState = $this->stripStateSuffix($state);
        $city = $sublocality ?: ($locality ?: $lga);
        $line1 = trim(implode(' ', array_filter([$streetNumber, $route])));
        if ($line1 === '') {
            $placeName = trim((string) ($result['name'] ?? ''));
            $formatted = trim((string) ($result['formatted_address'] ?? ''));
            $line1 = $placeName !== '' ? $placeName : (explode(',', $formatted)[0] ?? '');
        }

        $matched = $this->matchGigStation($cleanState, $locality ?: $lga);

        return [
            'formatted_address' => trim((string) ($result['formatted_address'] ?? '')),
            'line1' => trim($line1),
            'city' => $city !== '' ? $city : null,
            'state' => $cleanState !== '' ? $cleanState : null,
            'postal_code' => $postalCode !== '' ? $postalCode : null,
            'latitude' => round((float) $lat, 6),
            'longitude' => round((float) $lng, 6),
            'matched_station_id' => $matched['id'] ?? null,
            'matched_station_name' => $matched['name'] ?? null,
            'source' => 'google_maps',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function nominatimForwardGeocode(string $query): ?array
    {
        try {
            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->withHeaders(['User-Agent' => 'LimitraApp/1.0 (+https://limitra.com.ng)'])
                ->get('https://nominatim.openstreetmap.org/search', [
                    'q' => $query,
                    'format' => 'json',
                    'countrycodes' => 'ng',
                    'limit' => 1,
                    'addressdetails' => 1,
                ]);

            if (! $response->successful()) {
                return null;
            }

            $item = $response->json('0');
            if (! is_array($item)) {
                return null;
            }

            return $this->formatNominatimResult($item);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function nominatimReverseGeocode(float $latitude, float $longitude): ?array
    {
        try {
            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->withHeaders(['User-Agent' => 'LimitraApp/1.0 (+https://limitra.com.ng)'])
                ->get('https://nominatim.openstreetmap.org/reverse', [
                    'lat' => $latitude,
                    'lon' => $longitude,
                    'format' => 'json',
                    'addressdetails' => 1,
                ]);

            if (! $response->successful()) {
                return null;
            }

            $item = $response->json();
            if (! is_array($item) || isset($item['error'])) {
                return null;
            }

            return $this->formatNominatimResult($item);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private function formatNominatimResult(array $item): ?array
    {
        $lat = $item['lat'] ?? null;
        $lng = $item['lon'] ?? null;
        if (! GigLogisticsService::isValidNigeriaCoordinate($lat, $lng)) {
            return null;
        }

        $addr = is_array($item['address'] ?? null) ? $item['address'] : [];
        $line1 = trim(implode(' ', array_filter([
            $addr['house_number'] ?? null,
            $addr['road'] ?? null,
        ])));
        if ($line1 === '') {
            $line1 = trim((string) (explode(',', (string) ($item['display_name'] ?? ''))[0] ?? ''));
        }

        $city = trim((string) (
            $addr['suburb']
            ?? $addr['neighbourhood']
            ?? $addr['city_district']
            ?? $addr['town']
            ?? $addr['city']
            ?? $addr['county']
            ?? ''
        ));
        $rawState = trim((string) ($addr['state'] ?? ''));
        $cleanState = $this->stripStateSuffix($rawState);
        $postalCode = trim((string) ($addr['postcode'] ?? ''));

        $matched = $this->matchGigStation($cleanState, (string) ($addr['city'] ?? $addr['town'] ?? $city));

        return [
            'formatted_address' => trim((string) ($item['display_name'] ?? '')),
            'line1' => $line1,
            'city' => $city !== '' ? $city : null,
            'state' => $cleanState !== '' ? $cleanState : null,
            'postal_code' => $postalCode !== '' ? $postalCode : null,
            'latitude' => round((float) $lat, 6),
            'longitude' => round((float) $lng, 6),
            'matched_station_id' => $matched['id'] ?? null,
            'matched_station_name' => $matched['name'] ?? null,
            'source' => 'nominatim',
        ];
    }

    /**
     * @param  array<int, mixed>  $components
     */
    private function extractComponent(array $components, string $type): string
    {
        foreach ($components as $component) {
            if (! is_array($component)) {
                continue;
            }
            $types = $component['types'] ?? [];
            if (is_array($types) && in_array($type, $types, true)) {
                return trim((string) ($component['long_name'] ?? ''));
            }
        }

        return '';
    }

    private function stripStateSuffix(string $state): string
    {
        $cleaned = trim(preg_replace('/\s+state$/i', '', trim($state)) ?? $state);

        return $cleaned;
    }

    private function normalizeRegionName(?string $name): string
    {
        $upper = strtoupper($this->stripStateSuffix((string) $name));
        $upper = trim(preg_replace('/[^A-Z0-9]+/', ' ', $upper) ?? $upper);

        return $upper;
    }

    private function shouldUseNominatimFallback(): bool
    {
        if (! (bool) config('services.google_maps.nominatim_fallback', true)) {
            return false;
        }

        if (app()->runningUnitTests() && ! (bool) config('services.google_maps.nominatim_in_tests', false)) {
            return false;
        }

        return true;
    }

    private function apiKey(): string
    {
        return trim((string) config('services.google_maps.api_key', ''));
    }

    private function timeout(): int
    {
        return max(3, (int) config('services.google_maps.timeout', 10));
    }

    private function cacheTtl(): int
    {
        return max(60, (int) config('services.google_maps.cache_ttl', 86400));
    }
}
