<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Http\Controllers\Api\Microstore\MicrostoreDashboardController;
use App\Models\Microstore\Microstore;
use App\Models\Microstore\MicrostoreProduct;
use App\Models\Microstore\MicrostoreWithdrawal;
use App\Notifications\Microstore\MicrostoreModeratedNotification;
use App\Services\Admin\AuditEventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MicrostoreAdminController extends BaseController
{
    public function __construct(
        private readonly AuditEventService $auditEvents,
        private readonly MicrostoreDashboardController $dashboard,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Microstore::query()
            ->with(['user:id,username,email', 'user.profile:id,user_id,first_name,last_name,phone'])
            ->latest('id');

        $storeType = $request->route('storeType') ?? $request->input('type');
        $baseQuery = Microstore::query();
        if (in_array($storeType, ['microstore', 'celebrity'], true)) {
            $baseQuery->where('type', $storeType);
            $query->where('type', $storeType);
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->filled('moderation_status')) {
            $modStatus = (string) $request->input('moderation_status');
            if ($modStatus === 'pending') {
                $query->whereIn('moderation_status', ['pending', 'pending_review']);
            } else {
                $query->where('moderation_status', $modStatus);
            }
        }

        if ($request->has('featured')) {
            $query->where('is_featured', $request->boolean('featured'));
        }

        if ($request->filled('search')) {
            $search = strtolower(trim((string) $request->input('search')));
            $query->where(function ($q) use ($search): void {
                $q->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(slug) LIKE ?', ["%{$search}%"])
                    ->orWhereHas('user', function ($uq) use ($search): void {
                        $uq->whereRaw('LOWER(username) LIKE ?', ["%{$search}%"])
                            ->orWhereRaw('LOWER(email) LIKE ?', ["%{$search}%"])
                            ->orWhereHas('profile', function ($pq) use ($search): void {
                                $pq->whereRaw('LOWER(phone) LIKE ?', ["%{$search}%"]);
                            });
                    });
            });
        }

        $summaryRow = (clone $baseQuery)->selectRaw(
            "COUNT(*) AS total,
             SUM(CASE WHEN status = 'active' AND moderation_status = 'approved' THEN 1 ELSE 0 END) AS active,
             SUM(CASE WHEN moderation_status IN ('pending', 'pending_review') THEN 1 ELSE 0 END) AS pending,
             SUM(CASE WHEN is_featured = true THEN 1 ELSE 0 END) AS featured"
        )->first();

        $perPage = min(max($request->integer('per_page', 20), 1), 100);
        $paginator = $query->paginate($perPage);

        return $this->success([
            'items' => $paginator->getCollection()->each(function (Microstore $store): void {
                $store->makeVisible(Microstore::SOCIAL_APPLICATION_FIELDS);
                $store->setAttribute('owner_phone', $store->user?->profile?->phone);
                $summary = $this->dashboard->computeEarningsSummary($store);
                $store->setAttribute('available_balance', $summary['available_balance']);
                $store->setAttribute('settled_earnings', $summary['settled_earnings']);
                $store->setAttribute('withdrawn_total', $summary['withdrawn_total']);
            }),
            'summary' => [
                'total' => (int) ($summaryRow->total ?? 0),
                'active' => (int) ($summaryRow->active ?? 0),
                'pending' => (int) ($summaryRow->pending ?? 0),
                'featured' => (int) ($summaryRow->featured ?? 0),
            ],
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $storeType = $request->route('storeType') ?? $request->input('type', 'microstore');

        $validated = $request->validate([
            'user_id' => [
                'required',
                'integer',
                'exists:users,id',
                Rule::unique('microstores', 'user_id')->where('type', $storeType),
            ],
            'type' => ['sometimes', 'string', 'in:microstore,celebrity'],
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['nullable', 'string', 'max:100', 'unique:microstores,slug'],
            'tagline' => ['nullable', 'string', 'max:255'],
            'bio' => ['nullable', 'string'],
            'logo_url' => ['nullable', 'url', 'max:500'],
            'banner_url' => ['nullable', 'url', 'max:500'],
            'theme_color' => ['nullable', 'string', 'max:20'],
            'is_featured' => ['nullable', 'boolean'],
            'settings' => ['nullable', 'array'],
            'product_ids' => ['nullable', 'array'],
            'product_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('products', 'id')->where('status', 'active')->whereNull('deleted_at'),
            ],
        ]);

        $admin = $request->user('api');
        $slug = ! empty($validated['slug'])
            ? Str::slug($validated['slug'])
            : Str::slug($validated['name']).'-'.strtolower(Str::random(4));

        $microstore = DB::transaction(function () use ($validated, $slug, $admin, $storeType): Microstore {
            $store = Microstore::create([
                'user_id' => $validated['user_id'],
                'type' => $storeType,
                'name' => $validated['name'],
                'slug' => $slug,
                'tagline' => $validated['tagline'] ?? null,
                'bio' => $validated['bio'] ?? null,
                'logo_url' => $validated['logo_url'] ?? null,
                'banner_url' => $validated['banner_url'] ?? null,
                'theme_color' => $validated['theme_color'] ?? '#000000',
                'status' => 'active',
                'moderation_status' => 'approved',
                'moderated_by' => $admin?->id,
                'moderated_at' => now(),
                'is_featured' => (bool) ($validated['is_featured'] ?? false),
                'settings' => $validated['settings'] ?? [],
            ]);

            $store->assignOwnerRole();

            foreach ($validated['product_ids'] ?? [] as $index => $productId) {
                MicrostoreProduct::create([
                    'microstore_id' => $store->id,
                    'product_id' => $productId,
                    'sort_order' => $index,
                    'is_pinned' => false,
                ]);
            }

            $this->auditEvents->record(
                action: 'microstore.created',
                actor: $admin,
                subject: $store,
                after: [
                    'name' => $store->name,
                    'slug' => $store->slug,
                    'user_id' => $store->user_id,
                    'is_featured' => $store->is_featured,
                ],
            );

            return $store;
        });

        $microstore->load(['user:id,username,email', 'user.profile:id,user_id,first_name,last_name,phone', 'curatedProducts.product']);
        $microstore->setAttribute('owner_phone', $microstore->user?->profile?->phone);

        return $this->success(
            $microstore,
            'Celebrity microstore created successfully.',
            201,
        );
    }

    public function show(Request $request, Microstore $microstore): JsonResponse
    {
        $this->assertRouteStoreType($request, $microstore);

        $microstore->load([
            'user:id,username,email',
            'user.profile:id,user_id,first_name,last_name,phone',
            'moderatedBy:id,username,email',
            'curatedProducts.product',
        ])->makeVisible(Microstore::SOCIAL_APPLICATION_FIELDS);
        $microstore->setAttribute('owner_phone', $microstore->user?->profile?->phone);
        $summary = $this->dashboard->computeEarningsSummary($microstore);
        $microstore->setAttribute('available_balance', $summary['available_balance']);
        $microstore->setAttribute('settled_earnings', $summary['settled_earnings']);
        $microstore->setAttribute('withdrawn_total', $summary['withdrawn_total']);

        return $this->success($microstore);
    }

    public function update(Request $request, Microstore $microstore): JsonResponse
    {
        $this->assertRouteStoreType($request, $microstore);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:150'],
            'slug' => ['sometimes', 'string', 'max:100', Rule::unique('microstores', 'slug')->ignore($microstore->id)],
            'tagline' => ['nullable', 'string', 'max:255'],
            'bio' => ['nullable', 'string'],
            'logo_url' => ['nullable', 'url', 'max:500'],
            'banner_url' => ['nullable', 'url', 'max:500'],
            'theme_color' => ['nullable', 'string', 'max:20'],
            'is_featured' => ['sometimes', 'boolean'],
            'settings' => ['nullable', 'array'],
        ]);

        if (isset($validated['slug'])) {
            $validated['slug'] = Str::slug($validated['slug']);
        }

        $microstore->update($validated);
        $fresh = $microstore->fresh()->load(['user:id,username,email', 'user.profile:id,user_id,first_name,last_name,phone', 'curatedProducts.product']);
        $fresh->setAttribute('owner_phone', $fresh->user?->profile?->phone);

        return $this->success(
            $fresh,
            'Microstore updated successfully.',
        );
    }

    public function moderate(Request $request, Microstore $microstore): JsonResponse
    {
        $this->assertRouteStoreType($request, $microstore);

        $validated = $request->validate([
            'moderation_status' => ['required', 'string', 'in:approved,rejected,suspended'],
            'moderation_notes' => ['nullable', 'string', 'max:1000'],
            'social_review_confirmed' => ['sometimes', 'accepted'],
        ]);

        if ($validated['moderation_status'] === 'approved' && $microstore->moderation_status !== 'approved'
            && $microstore->social_handles && ! $request->boolean('social_review_confirmed')) {
            throw ValidationException::withMessages([
                'social_review_confirmed' => ['Confirm that you reviewed the submitted social handles and estimated followers.'],
            ]);
        }

        $admin = $request->user('api');
        $status = match ($validated['moderation_status']) {
            'approved' => 'active',
            'rejected', 'suspended' => 'suspended',
            default => 'pending_review',
        };

        $before = [
            'status' => $microstore->status,
            'moderation_status' => $microstore->moderation_status,
        ];

        $microstore->update([
            'status' => $status,
            'moderation_status' => $validated['moderation_status'],
            'moderation_notes' => $validated['moderation_notes'] ?? null,
            'moderated_by' => $admin?->id,
            'moderated_at' => now(),
        ]);

        $this->auditEvents->record(
            action: 'microstore.moderated',
            actor: $admin,
            subject: $microstore,
            reason: $validated['moderation_status'],
            before: $before,
            after: [
                'status' => $status,
                'moderation_status' => $validated['moderation_status'],
            ],
            metadata: [
                'microstore_id' => $microstore->id,
                'notes' => $validated['moderation_notes'] ?? null,
                'social_review_confirmed' => $request->boolean('social_review_confirmed'),
            ],
        );

        $microstore->user?->notify(new MicrostoreModeratedNotification(
            $microstore->name,
            $microstore->slug,
            $validated['moderation_status'],
            $validated['moderation_notes'] ?? null,
            $microstore->type,
        ));

        return $this->success($microstore->fresh(), 'Microstore moderation status updated.');
    }

    public function toggleFeatured(Request $request, Microstore $microstore): JsonResponse
    {
        $this->assertRouteStoreType($request, $microstore);

        $isFeatured = $request->has('is_featured')
            ? $request->boolean('is_featured')
            : ! $microstore->is_featured;

        $microstore->update(['is_featured' => $isFeatured]);

        return $this->success($microstore->fresh(), 'Microstore featured status updated.');
    }

    public function withdrawals(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', 'in:pending,approved,rejected,paid']]);
        $withdrawals = MicrostoreWithdrawal::query()
            ->with('microstore:id,name')
            ->whereHas('microstore', fn ($query) => $query->where('type', $request->route('storeType')))
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->latest('id')->paginate(min(max($request->integer('per_page', 20), 1), 100));

        return $this->success([
            'items' => $withdrawals->items(),
            'pagination' => ['last_page' => $withdrawals->lastPage(), 'total' => $withdrawals->total()],
        ]);
    }

    public function updateWithdrawal(Request $request, MicrostoreWithdrawal $withdrawal): JsonResponse
    {
        $this->assertRouteStoreType($request, $withdrawal->microstore);
        $data = $request->validate([
            'status' => ['required', 'in:approved,rejected,paid'],
            'payout_reference' => ['required_if:status,paid', 'nullable', 'string', 'max:100'],
            'reason' => ['required_if:status,rejected', 'nullable', 'string', 'max:500'],
        ]);

        $updated = DB::transaction(function () use ($request, $withdrawal, $data): MicrostoreWithdrawal {
            $store = Microstore::query()->whereKey($withdrawal->microstore_id)->lockForUpdate()->firstOrFail();
            $locked = MicrostoreWithdrawal::query()->whereKey($withdrawal->id)->lockForUpdate()->firstOrFail();
            $status = $data['status'];
            $isPaid = $status === 'paid';
            if ($locked->status === $status && (! $isPaid || $locked->payout_reference === $data['payout_reference'])) {
                return $locked;
            }

            $allowed = match ($locked->status) {
                'pending' => ['approved', 'rejected'],
                'approved' => ['paid', 'rejected'],
                default => [],
            };
            abort_unless(in_array($status, $allowed, true), 409, 'This withdrawal cannot move to that status.');
            abort_if($status === 'approved' && ! $store->isPubliclyActive(), 422, 'The store must be active to approve a withdrawal.');
            if ($isPaid && MicrostoreWithdrawal::where('payout_reference', $data['payout_reference'])->exists()) {
                throw ValidationException::withMessages(['payout_reference' => ['This payout reference is already in use.']]);
            }

            $before = $locked->status;
            $locked->update([
                'status' => $status,
                'payout_reference' => $isPaid ? $data['payout_reference'] : null,
                'processed_at' => in_array($status, ['paid', 'rejected'], true) ? now() : null,
            ]);
            $this->auditEvents->record(
                action: 'microstore.withdrawal.updated',
                actor: $request->user('api'),
                subject: $locked,
                reason: $data['reason'] ?? $status,
                before: ['status' => $before],
                after: ['status' => $status],
            );

            return $locked;
        });

        return $this->success($updated, 'Withdrawal updated.');
    }

    public function recordPayout(Request $request, Microstore $microstore): JsonResponse
    {
        $this->assertRouteStoreType($request, $microstore);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:100'],
            'payout_reference' => ['required', 'string', 'max:100', Rule::unique('microstore_withdrawals', 'payout_reference')],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'account_number' => ['nullable', 'string', 'max:40'],
            'account_name' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $amount = round((float) $data['amount'], 2);

        $result = DB::transaction(function () use ($request, $microstore, $data, $amount): array {
            $lockedStore = Microstore::query()->whereKey($microstore->id)->lockForUpdate()->firstOrFail();
            $summary = $this->dashboard->computeEarningsSummary($lockedStore);

            if ($amount > $summary['available_balance']) {
                throw ValidationException::withMessages([
                    'amount' => ['Payout amount exceeds available store balance (₦'.number_format($summary['available_balance'], 2).').'],
                ]);
            }

            $payout = MicrostoreWithdrawal::create([
                'microstore_id' => $lockedStore->id,
                'user_id' => $lockedStore->user_id,
                'amount' => $amount,
                'currency' => 'NGN',
                'status' => 'paid',
                'payout_method' => 'bank_transfer',
                'payout_details' => array_filter([
                    'bank_name' => $data['bank_name'] ?? null,
                    'account_number' => $data['account_number'] ?? null,
                    'account_name' => $data['account_name'] ?? null,
                ], static fn ($value) => $value !== null && $value !== ''),
                'reference' => 'MSW-'.strtoupper(Str::random(10)),
                'payout_reference' => $data['payout_reference'],
                'notes' => $data['notes'] ?? null,
                'processed_at' => now(),
            ]);

            $this->auditEvents->record(
                action: 'microstore.payout.recorded',
                actor: $request->user('api'),
                subject: $payout,
                reason: 'Manual monthly payout marked paid',
                after: [
                    'microstore_id' => $lockedStore->id,
                    'amount' => $amount,
                    'payout_reference' => $data['payout_reference'],
                    'status' => 'paid',
                ],
            );

            $updatedSummary = $this->dashboard->computeEarningsSummary($lockedStore);

            return [
                'payout' => $payout,
                'available_balance' => $updatedSummary['available_balance'],
            ];
        });

        return $this->success($result, 'Payout marked as paid.', 201);
    }

    private function assertRouteStoreType(Request $request, Microstore $microstore): void
    {
        $routeType = $request->route('storeType');
        if (in_array($routeType, ['microstore', 'celebrity'], true) && $microstore->type !== $routeType) {
            abort(404);
        }
    }
}
