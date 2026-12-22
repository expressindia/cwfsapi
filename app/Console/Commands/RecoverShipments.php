<?php

namespace App\Console\Commands;

use App\Jobs\ProcessFullscriptEvent;
use App\Jobs\ProcessFullscriptShipment;
use App\Models\FulfillmentOrder;
use App\Models\FulfillmentShipment;
use App\Models\WebhookEvent;
use App\Services\Fulfillment\ShipmentSyncService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class RecoverShipments extends Command
{
    protected $signature = 'shipments:recover
        {--open-orders : Also check every open Fullscript order for missed shipments}
        {--shipment= : Try one reviewed shipment again, by its ID}';

    protected $description = 'Continue with Fullscript events and shipments that did not finish.';

    private const BATCH_SIZE = 100;

    public function handle(ShipmentSyncService $shipments): int
    {
        if ($this->option('shipment') !== null) {
            return $this->retryShipment($shipments, (int) $this->option('shipment'));
        }

        $events = $this->recoverEvents();
        $this->reviewIncompleteShipments($shipments);
        $orders = $this->recoverOrders();

        $this->info("Queued {$events} event(s) and {$orders} order(s).");

        return self::SUCCESS;
    }

    private function recoverEvents(): int
    {
        $events = WebhookEvent::where('provider', 'fullscript')
            ->whereNull('processed_at')
            ->where('next_attempt_at', '<=', now())
            ->orderBy('next_attempt_at')
            ->limit(self::BATCH_SIZE)
            ->get();

        foreach ($events as $event) {
            // Do not queue it again while this job is waiting.
            $event->update(['next_attempt_at' => now()->addMinutes(15)]);
            ProcessFullscriptEvent::dispatch($event->id);
        }

        return $events->count();
    }

    private function recoverOrders(): int
    {
        $due = FulfillmentShipment::query()
            ->where(fn (Builder $query) => $query
                ->whereIn('status', [FulfillmentShipment::PENDING, FulfillmentShipment::CREATING])
                ->orWhere(fn (Builder $query) => $query
                    ->where('status', FulfillmentShipment::FULFILLED)
                    ->whereNull('tracking_synced_at')))
            ->where(fn (Builder $query) => $query
                ->whereNull('next_attempt_at')
                ->orWhere('next_attempt_at', '<=', now()))
            ->distinct()
            ->limit(self::BATCH_SIZE)
            ->pluck('fulfillment_order_id');

        if ($this->option('open-orders')) {
            $due = $due->merge(
                FulfillmentOrder::whereNotNull('fullscript_order_id')
                    ->where('created_at', '>=', now()->subDays(90))
                    ->where(fn (Builder $query) => $query
                        ->whereNull('status')
                        ->orWhereNotIn('status', ['shipped', 'cancelled']))
                    ->pluck('id')
            )->unique();
        }

        $due->each(fn (int $orderId) => ProcessFullscriptShipment::dispatch($orderId));

        return $due->count();
    }

    /**
     * A shipped package without tracking or items for a day needs a person.
     */
    private function reviewIncompleteShipments(ShipmentSyncService $shipments): void
    {
        FulfillmentShipment::with('fulfillmentOrder')
            ->where('status', FulfillmentShipment::WAITING)
            ->where('created_at', '<=', now()->subDay())
            ->where(fn (Builder $query) => $query->whereNotNull('shipped_at')->orWhereNotNull('delivered_at'))
            ->eachById(function (FulfillmentShipment $shipment) use ($shipments) {
                if ($shipment->isReady() || $shipment->fulfillmentOrder->hasUnmigratedShipments()) {
                    return;
                }

                $shipments->markForReview($shipment, 'Shipped more than 24 hours ago, but the tracking number or items are still missing.');
                $shipment->save();
                $shipments->updateOrderStatus($shipment->fulfillmentOrder);
            });
    }

    private function retryShipment(ShipmentSyncService $shipments, int $id): int
    {
        $shipment = FulfillmentShipment::find($id);

        if ($shipment?->status !== FulfillmentShipment::NEEDS_REVIEW) {
            $this->error("Shipment {$id} does not exist or does not need a review.");

            return self::FAILURE;
        }

        $shipments->retry($shipment);
        ProcessFullscriptShipment::dispatch($shipment->fulfillment_order_id);

        $this->info("Shipment {$id} is queued again.");

        return self::SUCCESS;
    }
}
