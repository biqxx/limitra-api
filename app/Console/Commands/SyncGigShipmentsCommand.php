<?php

namespace App\Console\Commands;

use App\Models\Order\Shipment;
use App\Services\Logistics\GigLogisticsService;
use App\Services\Order\OrderLifecycleService;
use Illuminate\Console\Command;
use Throwable;

class SyncGigShipmentsCommand extends Command
{
    protected $signature = 'gig:sync-shipments';

    protected $description = 'Poll GIG Logistics for status updates on active GIG shipments';

    public function handle(GigLogisticsService $gig, OrderLifecycleService $lifecycle): int
    {
        $shipments = Shipment::query()
            ->with('order')
            ->where('courier', 'gig')
            ->whereNotNull('tracking_number')
            ->whereNotIn('status', ['delivered', 'cancelled'])
            ->get();

        if ($shipments->isEmpty()) {
            $this->info('No active GIG Logistics shipments to sync.');

            return self::SUCCESS;
        }

        foreach ($shipments as $shipment) {
            try {
                $response = $gig->trackShipment($shipment->tracking_number);
                $items = $response['data'] ?? [];
                $first = is_array($items) && isset($items[0]) ? $items[0] : $items;
                $events = $first['MobileShipmentTrackings'] ?? [];
                $latest = is_array($events) && count($events) > 0 ? $events[0] : null;
                $code = strtoupper((string) ($latest['Status'] ?? ''));

                if ($code === '') {
                    continue;
                }

                $mapped = match ($code) {
                    'OKC', 'MAHD', 'DELIVERED' => 'delivered',
                    'DLP', 'DTR', 'MSVC', 'INT' => 'in_transit',
                    default => null,
                };

                if ($mapped && $shipment->order && $shipment->status !== $mapped) {
                    if ($mapped === 'delivered') {
                        $lifecycle->deliver($shipment->order, 0);
                    } else {
                        $shipment->update(['status' => $mapped]);
                    }
                }
            } catch (Throwable $e) {
                $this->warn("Failed syncing {$shipment->tracking_number}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
