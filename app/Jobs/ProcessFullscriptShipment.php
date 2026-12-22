<?php

namespace App\Jobs;

use App\Models\FulfillmentOrder;
use App\Services\Fulfillment\ShipmentSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Synchronize every Fullscript package of one fulfillment order with Shopify.
 */
class ProcessFullscriptShipment implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public int $timeout = 240;

    public function __construct(
        public int $fulfillmentOrderId
    ) {}

    public function handle(ShipmentSyncService $shipments): void
    {
        $fulfillmentOrder = FulfillmentOrder::find($this->fulfillmentOrderId);

        if (! $fulfillmentOrder || blank($fulfillmentOrder->fullscript_order_id)) {
            Log::error('Shipments cannot be synchronized: the order or its Fullscript ID is missing.', [
                'fulfillment_order_id' => $this->fulfillmentOrderId,
            ]);

            return;
        }

        if (! $shipments->sync($fulfillmentOrder)) {
            $this->release($this->backoff);
        }
    }

    public function failed(Throwable $exception): void
    {
        // Unfinished shipments stay saved; shipments:recover continues with them.
        Log::error('Fullscript shipment synchronization failed.', [
            'fulfillment_order_id' => $this->fulfillmentOrderId,
            'error' => $exception->getMessage(),
        ]);
    }
}
