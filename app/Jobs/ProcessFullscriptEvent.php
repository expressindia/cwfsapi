<?php

namespace App\Jobs;

use App\Models\FulfillmentOrder;
use App\Models\WebhookEvent;
use App\Services\Fulfillment\ShipmentSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Process one saved Fullscript shipment event.
 *
 * The event stays unprocessed until this succeeds, so it cannot get lost.
 */
class ProcessFullscriptEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 240;

    public function __construct(
        public int $webhookEventId
    ) {}

    public function handle(ShipmentSyncService $shipments): void
    {
        $event = WebhookEvent::find($this->webhookEventId);

        if (! $event || $event->processed_at) {
            return;
        }

        try {
            $this->process($event, $shipments);

            $event->update(['processed_at' => now(), 'next_attempt_at' => null, 'last_error' => null]);
        } catch (Throwable $exception) {
            $this->scheduleRetry($event, $exception);
        }
    }

    private function process(WebhookEvent $event, ShipmentSyncService $shipments): void
    {
        $payload = $event->payload['event'] ?? $event->payload['event_payload']['event'] ?? [];
        $fullscriptOrderId = $payload['data']['fulfillment_shipment']['order_id'] ?? null;

        if (blank($fullscriptOrderId)) {
            throw new RuntimeException('The event does not contain a Fullscript order ID.');
        }

        $order = FulfillmentOrder::where('fullscript_order_id', $fullscriptOrderId)->first();

        if (! $order) {
            throw new RuntimeException("Fullscript order {$fullscriptOrderId} is not saved in this application.");
        }

        if (! $shipments->sync($order, $payload)) {
            throw new RuntimeException('The order is being processed by another job.');
        }
    }

    private function scheduleRetry(WebhookEvent $event, Throwable $exception): void
    {
        $attempts = $event->attempts + 1;
        $minutes = ShipmentSyncService::RETRY_MINUTES[$attempts - 1] ?? 1440;

        // Fullscript keeps events for 30 days; after that, stop retrying.
        $expired = $event->created_at->lt(now()->subDays(30));

        $event->update([
            'attempts' => $attempts,
            'next_attempt_at' => $expired ? null : now()->addMinutes($minutes),
            'last_error' => Str::limit($exception->getMessage(), 1000),
        ]);

        Log::warning('Fullscript event could not be processed.', [
            'webhook_event_id' => $event->id,
            'attempt' => $attempts,
            'will_retry' => ! $expired,
            'error' => $event->last_error,
        ]);

        // Quick retries use the queue; shipments:recover handles the later ones.
        if (! $expired && $this->attempts() < $this->tries) {
            $this->release($minutes * 60);
        }
    }
}
