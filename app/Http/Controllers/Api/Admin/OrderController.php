<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\PaymentGatewayException;
use App\Http\Controllers\Api\BaseController;
use App\Http\Requests\Returns\CreateRefundRequest;
use App\Http\Resources\AdminRefundResource;
use App\Http\Resources\OrderResource;
use App\Models\Order\Order;
use App\Services\Admin\AuditEventService;
use App\Services\Logistics\GigShipmentService;
use App\Services\Logistics\RedStarShipmentService;
use App\Services\Order\OrderLifecycleService;
use App\Services\Payment\RefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class OrderController extends BaseController
{
    private const DETAIL_RELATIONS = [
        'items.product',
        'items.variant',
        'items.supplierOrders.purchasedBy',
        'latestPayment',
        'shipment.events',
        'statusEvents',
        'user',
        'reservations',
        'refunds',
    ];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from_date' => ['sometimes', 'date'],
            'to_date' => ['sometimes', 'date', 'after_or_equal:from_date'],
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'status' => ['sometimes', 'in:pending_payment,confirmed,processing,shipped,in_transit,delivered,cancelled'],
            'payment_status' => ['sometimes', 'in:unpaid,pending,paid,failed,refunded,partially_refunded'],
            'procurement_status' => ['sometimes', 'in:bought,partially_bought,unbought'],
            'cancellation_code' => ['sometimes', 'string', 'max:60'],
            'q' => ['sometimes', 'string', 'max:100'],
            'sort_by' => ['sometimes', 'in:created_at,status,grand_total'],
            'sort' => ['sometimes', 'in:asc,desc'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $search = isset($data['q']) ? '%'.$data['q'].'%' : null;
        $purchasedStatuses = \App\Models\Procurement\SupplierOrder::ACTIVE_PURCHASED_STATUSES;
        $orders = Order::with(['items.supplierOrders.purchasedBy', 'latestPayment', 'shipment', 'user', 'reservations', 'refunds'])
            ->when($data['from_date'] ?? null, fn ($query, $date) => $query->whereDate('created_at', '>=', $date))
            ->when($data['to_date'] ?? null, fn ($query, $date) => $query->whereDate('created_at', '<=', $date))
            ->when($data['user_id'] ?? null, fn ($query, $userId) => $query->where('user_id', $userId))
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($data['payment_status'] ?? null, fn ($query, $status) => $query->where('payment_status', $status))
            ->when($data['procurement_status'] ?? null, function ($query, $procStatus) use ($purchasedStatuses): void {
                if ($procStatus === 'bought') {
                    $query->whereHas('items')
                        ->whereDoesntHave('items', fn ($iq) => $iq->whereDoesntHave('supplierOrders', fn ($sq) => $sq->whereIn('status', $purchasedStatuses)));
                } elseif ($procStatus === 'unbought') {
                    $query->whereDoesntHave('items', fn ($iq) => $iq->whereHas('supplierOrders', fn ($sq) => $sq->whereIn('status', $purchasedStatuses)));
                } elseif ($procStatus === 'partially_bought') {
                    $query->whereHas('items', fn ($iq) => $iq->whereHas('supplierOrders', fn ($sq) => $sq->whereIn('status', $purchasedStatuses)))
                        ->whereHas('items', fn ($iq) => $iq->whereDoesntHave('supplierOrders', fn ($sq) => $sq->whereIn('status', $purchasedStatuses)));
                }
            })
            ->when($data['cancellation_code'] ?? null, fn ($query, $code) => $query->where('cancellation_code', $code))
            ->when($search, fn ($query) => $query->where(function ($query) use ($search) {
                $query->where('number', 'like', $search)
                    ->orWhere('contact_email', 'like', $search)
                    ->orWhereHas('items', fn ($items) => $items->where('product_name', 'like', $search));
            }))
            ->orderBy($data['sort_by'] ?? 'created_at', $data['sort'] ?? 'desc')
            ->paginate($data['per_page'] ?? 20);

        return $this->success([
            'items' => OrderResource::collection($orders->getCollection()),
            'pagination' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'per_page' => $orders->perPage(),
                'total' => $orders->total(),
            ],
        ]);
    }

    public function show(Order $order): JsonResponse
    {
        return $this->success(new OrderResource($order->load(self::DETAIL_RELATIONS)));
    }

    public function updateStatus(
        Request $request,
        Order $order,
        OrderLifecycleService $lifecycle,
    ): JsonResponse {
        $data = $request->validate([
            'status' => ['required', 'in:processing,in_transit,delivered'],
            'note' => ['required', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:150'],
            'occurred_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);
        $order = $lifecycle->transition($order, $data['status'], $data, (int) auth('api')->id());

        return $this->success(new OrderResource($order->load(self::DETAIL_RELATIONS)), 'Order status updated.');
    }

    public function ship(Request $request, Order $order, OrderLifecycleService $lifecycle): JsonResponse
    {
        $data = $request->validate([
            'courier' => ['required', 'string', 'max:100'],
            'tracking_number' => ['required', 'string', 'max:150'],
            'estimated_delivery_at' => ['nullable', 'date', 'after:now'],
            'location' => ['nullable', 'string', 'max:150'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $order = $lifecycle->ship($order, $data, (int) auth('api')->id());

        return $this->success(new OrderResource($order->load(self::DETAIL_RELATIONS)), 'Order shipped.');
    }

    public function shipGig(Request $request, Order $order, GigShipmentService $gigShipments): JsonResponse
    {
        $data = $request->validate([
            'vehicle_type' => ['nullable', 'integer', 'in:0,1,2,3'],
            'estimated_delivery_at' => ['nullable', 'date', 'after:now'],
            'location' => ['nullable', 'string', 'max:150'],
            'note' => ['nullable', 'string', 'max:255'],
            'force_retry' => ['nullable', 'boolean'],
        ]);

        try {
            $order = $gigShipments->dispatch($order, $data, (int) auth('api')->id());
        } catch (RuntimeException $exception) {
            $status = $exception->getCode() === 503 ? 422 : 502;

            return $this->error($exception->getMessage(), $status);
        }

        return $this->success(new OrderResource($order->load(self::DETAIL_RELATIONS)), 'Order dispatched to GIG Logistics.');
    }

    public function shipRedStar(Request $request, Order $order, RedStarShipmentService $redStarShipments): JsonResponse
    {
        if (! config('services.redstar.enabled', false)) {
            return $this->error('Red Star Logistics is disabled.', 422);
        }

        $data = $request->validate([
            'packaging' => ['nullable', 'string', 'max:100'],
            'box_and_crating' => ['nullable', 'string', 'max:100'],
            'delivery_type' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'onforwarding_location' => ['nullable', 'string', 'max:150'],
            'pickup_type' => ['nullable', 'integer', 'min:1'],
            'estimated_delivery_at' => ['nullable', 'date', 'after:now'],
            'location' => ['nullable', 'string', 'max:150'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $order = $redStarShipments->dispatch($order, $data, (int) auth('api')->id());
        } catch (RuntimeException $exception) {
            return $this->error($exception->getMessage(), 502);
        }

        return $this->success(new OrderResource($order->load(self::DETAIL_RELATIONS)), 'Order dispatched to Red Star Logistics.');
    }

    public function waybill(Request $request, Order $order, GigShipmentService $gigShipments, RedStarShipmentService $redStarShipments): JsonResponse
    {
        $mini = filter_var($request->query('mini', false), FILTER_VALIDATE_BOOLEAN);

        try {
            if ($order->shipment?->courier === 'redstar') {
                return $this->success($redStarShipments->waybill($order, $mini));
            }

            return $this->success($gigShipments->waybill($order));
        } catch (RuntimeException $exception) {
            return $this->error($exception->getMessage(), 502);
        }
    }

    public function cancelShipment(Order $order, GigShipmentService $gigShipments, RedStarShipmentService $redStarShipments): JsonResponse
    {
        try {
            if ($order->shipment?->courier === 'redstar') {
                return $this->success($redStarShipments->cancel($order), 'Red Star shipment cancelled.');
            }

            return $this->success($gigShipments->cancel($order, (int) auth('api')->id()), 'GIG Logistics shipment cancelled.');
        } catch (RuntimeException $exception) {
            return $this->error($exception->getMessage(), 502);
        }
    }

    public function refund(
        CreateRefundRequest $request,
        Order $order,
        RefundService $refunds,
        AuditEventService $auditEvents,
    ): JsonResponse {
        $key = $request->header('Idempotency-Key');
        Validator::make(['idempotency_key' => $key], [
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100'],
        ])->validate();

        try {
            $result = $refunds->createForOrder(
                $order,
                $request->validated(),
                (int) auth('api')->id(),
                (string) $key,
            );
        } catch (PaymentGatewayException $exception) {
            return $this->error($exception->getMessage(), 502);
        }

        $auditEvents->record(
            action: 'order.refunded',
            actor: auth('api')->user(),
            subject: $order,
            reason: $request->input('reason'),
            after: [
                'refund_id' => $result['refund']->id,
                'amount' => $result['refund']->amount,
                'status' => $result['refund']->status,
            ],
            metadata: [
                'replayed' => $result['replayed'],
                'order_number' => $order->number,
            ],
            request: $request,
        );

        return $this->success(
            new AdminRefundResource($result['refund']->load(['user', 'order', 'payment'])),
            $result['replayed'] ? 'Refund request already submitted.' : 'Refund submitted to the payment provider.',
            $result['replayed'] ? 200 : 201,
        );
    }

    public function update(Request $request, Order $order): JsonResponse
    {
        return $this->error('Use the explicit order status or shipping action.', 405);
    }

    public function destroy(Order $order): JsonResponse
    {
        return $this->error('Placed orders cannot be deleted.', 405);
    }
}
