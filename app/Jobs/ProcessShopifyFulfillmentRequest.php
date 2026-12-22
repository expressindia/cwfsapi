<?php

namespace App\Jobs;

use App\Models\WebhookEvent;
use App\Services\Shopify\ShopifyFulfillmentService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessShopifyFulfillmentRequest implements ShouldQueue
{
    use Queueable;
    public int $tries = 5;
    public int $timeout = 240;
    public array $backoff = [30, 60, 300, 900];

    public function __construct( public int $webhookEventId, public string $fulfillmentOrderId, public int $shopifyTokenId ) {
    }

    public function handle( ShopifyFulfillmentService $service ): void {

        $event = WebhookEvent::find( $this->webhookEventId );

        if (! $event) {

            Log::error(
                'Webhook event not found.',
                [
                    'webhook_event_id' => $this->webhookEventId,
                ]
            );

            return;
        }

        if ($event->processed_at) {

            Log::info(
                'Webhook already processed.',
                [
                    'webhook_event_id' => $event->id,
                ]
            );

            return;
        }

        if (! $service->processFulfillmentRequest( $this->fulfillmentOrderId, $this->shopifyTokenId )) {
            // Another job is sending this order. Check later that it finished.
            $this->release( ShopifyFulfillmentService::SUBMISSION_STALE_SECONDS + 30 );

            return;
        }

        $event->update([ 'processed_at' => Carbon::now(), ]);

        Log::info(
            'Shopify fulfillment request processed.',
            [
                'webhook_event_id' => $event->id,
                'fulfillment_order_id' => $this->fulfillmentOrderId,
                'shopify_token_id' => $this->shopifyTokenId,
            ]
        );
    }

    public function failed(Throwable $exception): void
    {
        Log::error(
            'Shopify fulfillment job failed.',
            [
                'webhook_event_id' => $this->webhookEventId,
                'fulfillment_order_id' => $this->fulfillmentOrderId,
                'shopify_token_id' => $this->shopifyTokenId,
                'error' => $exception->getMessage(),
            ]
        );

        app(ShopifyFulfillmentService::class)->markUnfinishedSubmission( $this->fulfillmentOrderId, $exception->getMessage() );
    }
}