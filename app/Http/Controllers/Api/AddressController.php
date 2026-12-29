<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\AddressResource;
use App\Models\Address\Address;
use App\Services\Logistics\GigLogisticsService;
use App\Services\Logistics\GoogleMapsService;
use App\Services\Logistics\RedStarService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class AddressController extends BaseController
{
    public function __construct(
        private readonly GigLogisticsService $gig,
        private readonly RedStarService $redStar,
        private readonly GoogleMapsService $maps,
    ) {}
    // ═══════════════════════════════════════════════════════════════════════
    //  Standard apiResource methods
    // ═══════════════════════════════════════════════════════════════════════

    #[OA\Get(
        path: '/addresses',
        tags: ['Addresses'],
        summary: 'List addresses',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'type', in: 'query', required: false, description: 'Filter by address type', schema: new OA\Schema(type: 'string', enum: ['billing', 'delivery'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Address list', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $addresses = Address::where('user_id', auth('api')->id())
            ->when($request->type, fn ($q) => $q->where('type', $request->type))
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get();

        return $this->success(AddressResource::collection($addresses));
    }

    #[OA\Post(
        path: '/addresses',
        tags: ['Addresses'],
        summary: 'Create address',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['type', 'address_line_1', 'city', 'state', 'postal_code'],
                properties: [
                    new OA\Property(property: 'type', type: 'string', enum: ['billing', 'delivery']),
                    new OA\Property(property: 'address_line_1', type: 'string', maxLength: 255),
                    new OA\Property(property: 'address_line_2', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'city', type: 'string', maxLength: 100),
                    new OA\Property(property: 'landmark', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'state', type: 'string', maxLength: 100),
                    new OA\Property(property: 'country', type: 'string', maxLength: 100, nullable: true),
                    new OA\Property(property: 'postal_code', type: 'string', maxLength: 20),
                    new OA\Property(property: 'is_default', type: 'boolean', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Address created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:billing,delivery'],
            'label' => ['nullable', 'string', 'max:50'],
            'recipient_name' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'string', 'max:20'],
            'line1' => ['required', 'string', 'max:255'],
            'line2' => ['nullable', 'string', 'max:255'],
            'city' => ['required_if:type,billing', 'nullable', 'string', 'max:100'],
            'landmark' => ['nullable', 'string', 'max:255'],
            'state' => ['required_if:type,billing', 'nullable', 'string', 'max:100'],
            'country' => ['nullable', 'string', 'size:2'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'gig_station_id' => ['nullable', 'integer', 'min:1'],
            'gig_service_centre_id' => ['nullable', 'integer', 'min:1'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'redstar_city_code' => ['nullable', 'string', 'max:20'],
            'redstar_town_id' => ['nullable', 'integer', 'min:1'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        if ($data['type'] === 'delivery' && empty($data['gig_station_id'])) {
            $data = $this->mapLegacyAddress($data);
        }
        if ($data['type'] === 'delivery' && ! empty($data['gig_station_id'])) {
            $centreId = isset($data['gig_service_centre_id']) ? (int) $data['gig_service_centre_id'] : null;
            $location = $this->gig->resolveLocation(
                (int) $data['gig_station_id'],
                $centreId,
            );

            if (! $location) {
                throw ValidationException::withMessages([
                    'gig_station_id' => ['The selected station or service centre is not a valid GIG Logistics delivery location.'],
                ]);
            }

            $data['gig_station_id'] = $location['station_id'];
            $data['gig_service_centre_id'] = $centreId ? $location['service_centre_id'] : null;

            $hasValidCallerCoords = GigLogisticsService::isValidNigeriaCoordinate(
                $data['latitude'] ?? null,
                $data['longitude'] ?? null,
            );
            if ($hasValidCallerCoords) {
                $data['latitude'] = round((float) $data['latitude'], 6);
                $data['longitude'] = round((float) $data['longitude'], 6);
            } elseif ($centreId === null) {
                $geocoded = $this->maps->geocodeAddress(
                    (string) ($data['line1'] ?? ''),
                    $data['city'] ?? null,
                    $location['state_name'] ?? ($data['state'] ?? null),
                    $data['landmark'] ?? null,
                );
                $data['latitude'] = $geocoded['latitude'] ?? $location['latitude'];
                $data['longitude'] = $geocoded['longitude'] ?? $location['longitude'];
            } else {
                $data['latitude'] = $location['latitude'];
                $data['longitude'] = $location['longitude'];
            }

            $data['state'] = $location['state_name'];
            $data['city'] = trim((string) ($data['city'] ?? '')) !== ''
                ? trim((string) $data['city'])
                : ($location['service_centre_name'] ?: $location['station_name']);
            $data['country'] = 'NG';
        }

        $userId = auth('api')->id();

        $address = DB::transaction(function () use ($data, $userId) {
            if (! empty($data['is_default'])) {
                $this->demotePreviousDefault($userId, $data['type']);
            }

            return Address::create(array_merge($data, ['user_id' => $userId]));
        });

        return $this->success(new AddressResource($address), 'Address created.', 201);
    }

    #[OA\Get(
        path: '/addresses/{address}',
        tags: ['Addresses'],
        summary: 'Get address',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'address', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Address details', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 403, description: 'Forbidden', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function show(Address $address): JsonResponse
    {
        $this->authorize('view', $address);

        return $this->success(new AddressResource($address));
    }

    #[OA\Put(
        path: '/addresses/{address}',
        tags: ['Addresses'],
        summary: 'Update address',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'address', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'type', type: 'string', enum: ['billing', 'delivery']),
                    new OA\Property(property: 'address_line_1', type: 'string', maxLength: 255),
                    new OA\Property(property: 'address_line_2', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'city', type: 'string', maxLength: 100),
                    new OA\Property(property: 'landmark', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'state', type: 'string', maxLength: 100),
                    new OA\Property(property: 'country', type: 'string', maxLength: 100, nullable: true),
                    new OA\Property(property: 'postal_code', type: 'string', maxLength: 20),
                    new OA\Property(property: 'is_default', type: 'boolean', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Address updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 403, description: 'Forbidden', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function update(Request $request, Address $address): JsonResponse
    {
        $this->authorize('update', $address);

        $data = $request->validate([
            'type' => ['sometimes', 'required', 'in:billing,delivery'],
            'label' => ['nullable', 'string', 'max:50'],
            'recipient_name' => ['sometimes', 'required', 'string', 'max:150'],
            'phone' => ['sometimes', 'required', 'string', 'max:20'],
            'line1' => ['sometimes', 'required', 'string', 'max:255'],
            'line2' => ['nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'required_if:type,billing', 'nullable', 'string', 'max:100'],
            'landmark' => ['nullable', 'string', 'max:255'],
            'state' => ['sometimes', 'required_if:type,billing', 'nullable', 'string', 'max:100'],
            'country' => ['nullable', 'string', 'size:2'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'gig_station_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'gig_service_centre_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'redstar_city_code' => ['sometimes', 'nullable', 'string', 'max:20'],
            'redstar_town_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        $effectiveType = $data['type'] ?? $address->type;

        if ($effectiveType === 'delivery' && $request->hasAny(['type', 'gig_station_id', 'gig_service_centre_id', 'redstar_city_code', 'redstar_town_id', 'line1', 'city', 'state', 'landmark', 'latitude', 'longitude'])) {
            $stationId = array_key_exists('gig_station_id', $data)
                ? (int) ($data['gig_station_id'] ?? 0)
                : (int) ($address->gig_station_id ?? 0);
            $centreId = array_key_exists('gig_service_centre_id', $data)
                ? ($data['gig_service_centre_id'] ? (int) $data['gig_service_centre_id'] : null)
                : ($stationId === (int) ($address->gig_station_id ?? 0) ? $address->gig_service_centre_id : null);

            if ($stationId <= 0) {
                $data['gig_station_id'] = null;
                $data['gig_service_centre_id'] = null;
                if ($request->hasAny(['type', 'gig_station_id', 'gig_service_centre_id', 'redstar_city_code', 'redstar_town_id'])) {
                    $data = $this->mapLegacyAddress($data + [
                        'redstar_city_code' => $address->redstar_city_code,
                        'redstar_town_id' => $address->redstar_town_id,
                    ]);
                }
            } else {
                $location = $this->gig->resolveLocation($stationId, $centreId);

                if (! $location) {
                    throw ValidationException::withMessages([
                        'gig_station_id' => ['The selected station or service centre is not a valid GIG Logistics delivery location.'],
                    ]);
                }

                $data['gig_station_id'] = $location['station_id'];
                $data['gig_service_centre_id'] = $centreId ? $location['service_centre_id'] : null;

                $effectiveLine1 = array_key_exists('line1', $data) ? (string) $data['line1'] : (string) $address->line1;
                $effectiveCity = array_key_exists('city', $data) ? $data['city'] : $address->city;
                $effectiveLandmark = array_key_exists('landmark', $data) ? $data['landmark'] : $address->landmark;

                $callerProvidedValidCoords = array_key_exists('latitude', $data)
                    && array_key_exists('longitude', $data)
                    && GigLogisticsService::isValidNigeriaCoordinate($data['latitude'], $data['longitude']);
                $addressTextChanged = (array_key_exists('line1', $data) && $data['line1'] !== $address->line1)
                    || (array_key_exists('city', $data) && $data['city'] !== $address->city)
                    || (array_key_exists('landmark', $data) && $data['landmark'] !== $address->landmark)
                    || $stationId !== (int) ($address->gig_station_id ?? 0);
                $existingCoordsValid = GigLogisticsService::isValidNigeriaCoordinate($address->latitude, $address->longitude);

                if ($callerProvidedValidCoords) {
                    $data['latitude'] = round((float) $data['latitude'], 6);
                    $data['longitude'] = round((float) $data['longitude'], 6);
                } elseif ($centreId === null && ($addressTextChanged || ! $existingCoordsValid)) {
                    $geocoded = $this->maps->geocodeAddress(
                        $effectiveLine1,
                        $effectiveCity,
                        $location['state_name'] ?? ($data['state'] ?? $address->state),
                        $effectiveLandmark,
                    );
                    $data['latitude'] = $geocoded['latitude'] ?? $location['latitude'];
                    $data['longitude'] = $geocoded['longitude'] ?? $location['longitude'];
                } elseif ($centreId !== null) {
                    $data['latitude'] = $location['latitude'];
                    $data['longitude'] = $location['longitude'];
                } elseif (! $existingCoordsValid) {
                    $data['latitude'] = $location['latitude'];
                    $data['longitude'] = $location['longitude'];
                }

                $data['state'] = $location['state_name'];
                $resolvedCity = array_key_exists('city', $data) ? trim((string) ($data['city'] ?? '')) : trim((string) ($address->city ?? ''));
                $data['city'] = $resolvedCity !== ''
                    ? $resolvedCity
                    : ($location['service_centre_name'] ?: $location['station_name']);
                $data['country'] = 'NG';
                if (! $request->hasAny(['redstar_city_code', 'redstar_town_id'])) {
                    $data['redstar_city_code'] = null;
                    $data['redstar_town_id'] = null;
                }
            }
        }

        DB::transaction(function () use ($data, $address): void {
            if (! empty($data['is_default'])) {
                $this->demotePreviousDefault($address->user_id, $data['type'] ?? $address->type, $address->id);
            }
            $address->update($data);
        });

        return $this->success(new AddressResource($address), 'Address updated.');
    }

    #[OA\Delete(
        path: '/addresses/{address}',
        tags: ['Addresses'],
        summary: 'Delete address',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'address', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Address deleted', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, description: 'Cannot delete default address', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function destroy(Address $address): JsonResponse
    {
        $this->authorize('delete', $address);

        if ($address->is_default) {
            return $this->error(
                'Cannot delete a default address. Set another address as default first.',
                422
            );
        }

        $address->delete();

        return $this->success(message: 'Address deleted.');
    }

    // ═══════════════════════════════════════════════════════════════════════
    //  Named action endpoints
    // ═══════════════════════════════════════════════════════════════════════

    #[OA\Patch(
        path: '/addresses/{address}/set-default',
        tags: ['Addresses'],
        summary: 'Set address as default',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'address', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Default address updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 403, description: 'Forbidden', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function setDefault(Address $address): JsonResponse
    {
        $this->authorize('update', $address);

        DB::transaction(function () use ($address): void {
            $this->demotePreviousDefault($address->user_id, $address->type, $address->id);
            $address->update(['is_default' => true]);
        });

        return $this->success(new AddressResource($address), 'Default address updated.');
    }

    // ═══════════════════════════════════════════════════════════════════════
    //  Private helpers
    // ═══════════════════════════════════════════════════════════════════════

    private function mapLegacyAddress(array $data): array
    {
        if (! $this->redStar->isEnabled()) {
            throw ValidationException::withMessages(['gig_station_id' => ['Select a GIG Logistics station.']]);
        }
        if (empty($data['redstar_city_code'])) {
            throw ValidationException::withMessages(['redstar_city_code' => ['Select a Red Star delivery city.']]);
        }
        if (empty($data['redstar_town_id'])) {
            throw ValidationException::withMessages(['redstar_town_id' => ['Select a Red Star delivery town.']]);
        }
        $location = $this->redStar->resolveLocation($data['redstar_city_code'], (int) $data['redstar_town_id']);
        if (! $location) {
            throw ValidationException::withMessages(['redstar_town_id' => ['Select a valid Red Star delivery town.']]);
        }

        return array_replace($data, [
            'gig_station_id' => null,
            'gig_service_centre_id' => null,
            'redstar_city_code' => $location['city_code'],
            'redstar_town_id' => $location['town_id'],
            'state' => $location['city_name'],
            'city' => $location['town_name'],
            'country' => 'NG',
        ]);
    }

    private function demotePreviousDefault(int $userId, string $type, int $excludeId = 0): void
    {
        Address::where('user_id', $userId)
            ->where('type', $type)
            ->where('is_default', true)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->update(['is_default' => false]);
    }
}
