<?php

namespace App\Console\Commands;

use App\Models\Order\Shipment;
use App\Services\Logistics\GigLogisticsService;
use App\Services\Order\OrderLifecycleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class SyncGigShipmentsCommand extends Command
{
    protected $signature = 'gig:sync-shipments';

    protected $description = 'Poll GIG Logistics for status updates on active GIG shipments';

    public function handle(GigLogisticsService $gig, OrderLifecycleService $lifecycle): int
    {
        $failed = false;

        Shipment::query()
            ->where('courier', 'gig')
            ->whereNotNull('tracking_number')
            ->whereIn('status', ['shipped', 'in_transit'])
            ->orderBy('id')
            ->chunkById(50, function ($shipments) use ($gig, $lifecycle, &$failed): void {
                foreach ($shipments as $shipment) {
                    try {
                        $response = $gig->trackShipment($shipment->tracking_number);
                        $items = $response['data'] ?? [];
                        $first = is_array($items) && isset($items[0]) ? $items[0] : $items;
                        $events = $first['MobileShipmentTrackings'] ?? [];
                        $latest = collect(is_array($events) ? $events : [])->sortByDesc(fn ($event) => $event['DateTime'] ?? $event['DateCreated'] ?? '')->first();
                        $code = strtoupper((string) ($latest['Status'] ?? $latest['Code'] ?? ''));

                        if ($code === '') {
                            continue;
                        }

                        $mapped = match ($code) {
                            'OKC', 'OKT', 'MAHD', 'DELIVERED' => 'delivered',
                            'DLP', 'DTR', 'MPIK', 'OFDU', 'INT' => 'in_transit',
                            default => null,
                        };

                        if ($mapped) {
                            DB::transaction(function () use ($shipment, $mapped, $lifecycle): void {
                                $order = $shipment->order()->lockForUpdate()->firstOrFail();
                                $current = $order->shipment()->firstOrFail();
                                if ($current->tracking_number !== $shipment->tracking_number || ! in_array($current->status, ['shipped', 'in_transit'], true)) {
                                    return;
                                }
                                $event = ['note' => 'Status updated by GIG Logistics.'];
                                if ($order->status === 'shipped') {
                                    $order = $lifecycle->transition($order, 'in_transit', $event, null);
                                }
                                if ($mapped === 'delivered' && $order->status === 'in_transit') {
                                    $lifecycle->transition($order, 'delivered', $event, null);
                                }
                            });
                        }
                    } catch (Throwable $e) {
                        $failed = true;
                        $this->warn("Failed syncing {$shipment->tracking_number}: {$e->getMessage()}");
                    }
                }
            });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
