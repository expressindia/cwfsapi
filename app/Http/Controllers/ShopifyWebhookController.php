<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessShopifyFulfillmentRequest;
use App\Models\ShopifyToken;
use App\Models\WebhookEvent;
use App\Support\Shopify\AuthorizedShop;
use App\Support\Webhook\ShopifyWebhookVerifier;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class ShopifyWebhookController extends Controller
{
    public function __construct(
        protected AuthorizedShop $authorizedShop
    ) {}

    public function fulfillmentRequest( Request $request, ShopifyWebhookVerifier $verifier ): Response {
        $rawBody = $request->getContent();
        $hmac = $request->header('X-Shopify-Hmac-SHA256');
        $shop = $request->header('X-Shopify-Shop-Domain');
        $topic = $request->header('X-Shopify-Topic');

        $webhookId = $request->header('X-Shopify-Webhook-Id');

        Log::info( 'Shopify fulfillment webhook received.',
            [
                'method' => $request->method(),
                'path' => $request->path(),
                'shop' => $shop,
                'topic' => $topic,
                'webhook_id' => $webhookId,
                'hmac_present' => filled($hmac),
                'body_length' => strlen($rawBody),
                'body' => $rawBody,
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Verify Shopify HMAC
        |--------------------------------------------------------------------------
        */

        if (! $verifier->verify($rawBody, $hmac, 'admin')) {
            Log::warning( 'Invalid Shopify webhook HMAC.',
                [
                    'shop' => $shop,
                    'topic' => $topic,
                    'webhook_id' => $webhookId,
                ]
            );

            return response('Unauthorized', 401);
        }

        /*
        |--------------------------------------------------------------------------
        | Verify shop domain
        |--------------------------------------------------------------------------
        |
        | Each environment serves exactly one store: SHOPIFY_STORE_DOMAIN.
        | Requests from any other store are rejected.
        |
        */

        if (blank($shop)) {
            Log::warning( 'Shopify webhook missing shop domain.' );
            return response('Missing shop domain', 400);
        }

        if (! $this->authorizedShop->matches($shop)) {
            Log::warning('Shopify webhook rejected: store is not authorized.', [
                'shop' => $shop,
            ]);

            return response('Forbidden', 403);
        }

        /*
        |--------------------------------------------------------------------------
        | Find Shopify credentials for this store
        |--------------------------------------------------------------------------
        */

        $shopifyToken = ShopifyToken::where( 'shop_domain', $shop )->first();

        if (! $shopifyToken) {
            Log::warning(
                'No Shopify credentials found for webhook store.',
                [
                    'shop' => $shop,
                    'topic' => $topic,
                    'webhook_id' => $webhookId,
                ]
            );

            return response('Unauthorized', 401);
        }

        if (blank($shopifyToken->access_token)) {
            Log::error(
                'Shopify token exists but access token is missing.',
                [
                    'shop' => $shop,
                    'token_id' => $shopifyToken->id,
                ]
            );

            return response('Shopify credentials unavailable', 500);
        }

        /*
        |--------------------------------------------------------------------------
        | Get webhook metadata
        |--------------------------------------------------------------------------
        */

        if (blank($webhookId)) {
            Log::warning(
                'Shopify webhook ID is missing.',
                [
                    'shop' => $shop,
                    'topic' => $topic,
                ]
            );

            return response('Missing webhook ID', 400);
        }

        /*
        |--------------------------------------------------------------------------
        | Decode payload
        |--------------------------------------------------------------------------
        */

        $payload = json_decode($rawBody, true);

        if (! is_array($payload)) {
            Log::error(
                'Shopify webhook contains invalid JSON.',
                [
                    'shop' => $shop,
                    'webhook_id' => $webhookId,
                ]
            );

            return response('Invalid JSON', 400);
        }

        /*
        |--------------------------------------------------------------------------
        | Extract fulfillment order ID
        |--------------------------------------------------------------------------
        */

        $fulfillmentOrderId = $payload['submitted_fulfillment_order']['id'] ?? $payload['original_fulfillment_order']['id'] ?? null;

        if (blank($fulfillmentOrderId)) {
            Log::error(
                'Shopify webhook has no fulfillment order ID.',
                [
                    'shop' => $shop,
                    'webhook_id' => $webhookId,
                    'payload' => $payload,
                ]
            );

            return response( 'Missing fulfillment order ID', 400 );
        }

        /*
        |--------------------------------------------------------------------------
        | Store webhook
        |--------------------------------------------------------------------------
        */

        try {
            $event = WebhookEvent::firstOrCreate(
                [
                    'provider' => 'shopify',
                    'webhook_id' => $webhookId,
                ],
                [
                    'topic' => $topic,
                    'payload' => $payload,
                ]
            );
        } catch (\Throwable $e) {
            Log::error(
                'Unable to store Shopify webhook.',
                [
                    'shop' => $shop,
                    'webhook_id' => $webhookId,
                    'error' => $e->getMessage(),
                ]
            );

            return response(
                'Webhook storage error',
                500
            );
        }

        /*
        |--------------------------------------------------------------------------
        | If already processed, do nothing
        |--------------------------------------------------------------------------
        */

        if (! $event->wasRecentlyCreated) {
            Log::info('Duplicate Shopify webhook ignored.', [
                'webhook_id' => $webhookId,
                'fulfillment_order_id' => $fulfillmentOrderId,
            ]);

            return response('Already received', 200);
        }

        /*
        |--------------------------------------------------------------------------
        | Dispatch fulfillment processing job
        |--------------------------------------------------------------------------
        |
        | Pass the Shopify token ID so the queued job can retrieve the
        | correct store credentials from the database.
        |
        */

        $this->queueFulfillmentRequest( $event, (string) $fulfillmentOrderId, $shopifyToken->id );

        /*
        |--------------------------------------------------------------------------
        | Return immediately to Shopify
        |--------------------------------------------------------------------------
        */

        return response( 'Accepted', 202 );
    }


    /**
     * Handle FSWarehouse fulfillment service notifications.
     *
     * Shopify sends only:
     * {"kind": "FULFILLMENT_REQUEST"}
     *
     * We must retrieve the actual fulfillment orders through GraphQL.
     */
    public function fulfillmentOrderNotification(
        Request $request,
        ShopifyWebhookVerifier $verifier
    ): Response {
        $rawBody = $request->getContent();

        $hmac = $request->header('X-Shopify-Hmac-Sha256');
        $shop = strtolower(trim(
            (string) $request->header('X-Shopify-Shop-Domain')
        ));

        // Verify Shopify signature.
        if (! $verifier->verify($rawBody, $hmac, 'app')) {
            Log::warning('Invalid Shopify fulfillment service HMAC.', [
                'shop' => $shop,
                'endpoint' => $request->path(),
            ]);

            return response('Unauthorized', 401);
        }

        // Identify the sandbox or production store from the request.
        if (blank($shop)) {
            Log::warning('Fulfillment callback missing shop domain.');

            return response('Missing shop domain', 400);
        }

        if (! $this->authorizedShop->matches($shop)) {
            Log::warning('Shopify fulfillment callback rejected: store is not authorized.', [
                'shop' => $shop,
            ]);

            return response('Forbidden', 403);
        }

        $shopifyToken = ShopifyToken::where(
            'shop_domain',
            $shop
        )->first();

        if (! $shopifyToken || blank($shopifyToken->access_token)) {
            Log::error('Shopify credentials unavailable for fulfillment callback.', [
                'shop' => $shop,
            ]);

            return response('Shopify credentials unavailable', 401);
        }

        $payload = json_decode($rawBody, true);

        if (! is_array($payload) || empty($payload['kind'])) {
            Log::warning('Invalid fulfillment service notification payload.', [
                'shop' => $shop,
            ]);

            return response('Invalid payload', 400);
        }

        $kind = $payload['kind'];

        Log::info('Shopify fulfillment service notification received.', [
            'shop' => $shop,
            'kind' => $kind,
        ]);

        // Handle cancellation separately.
        if ($kind === 'CANCELLATION_REQUEST') {
            Log::warning(
                'Shopify cancellation notification received; cancellation processing requires its dedicated workflow.',
                ['shop' => $shop]
            );

            // Acknowledge receipt. Do not silently treat this as fulfillment.
            return response('Cancellation notification received', 200);
        }

        if ($kind !== 'FULFILLMENT_REQUEST') {
            Log::warning('Unknown Shopify fulfillment notification kind.', [
                'shop' => $shop,
                'kind' => $kind,
            ]);

            return response('Unsupported notification kind', 400);
        }

        // Retrieve fulfillment requests assigned to FSWarehouse.
        $query = <<<'GRAPHQL'
    query AssignedFulfillmentRequests(
        $first: Int!
        $assignmentStatus: FulfillmentOrderAssignmentStatus!
    ) {
        assignedFulfillmentOrders(
            first: $first
            assignmentStatus: $assignmentStatus
            sortKey: UPDATED_AT
        ) {
            nodes {
                id
                status
                requestStatus
                updatedAt
                order {
                    id
                    name
                }
            }
        }
    }
    GRAPHQL;

        try {
            $data = app(
                \App\Services\Shopify\ShopifyGraphQLService::class
            )->executeWithCredentials(
                $shopifyToken->shop_domain,
                $shopifyToken->access_token,
                $query,
                [
                    'first' => 100,
                    'assignmentStatus' => 'FULFILLMENT_REQUESTED',
                ]
            );

            $fulfillmentOrders =
                $data['assignedFulfillmentOrders']['nodes'] ?? [];

            if (empty($fulfillmentOrders)) {
                Log::info(
                    'No pending fulfillment requests found for this store.',
                    ['shop' => $shop]
                );

                return response('No pending fulfillment requests', 200);
            }

            foreach ($fulfillmentOrders as $fulfillmentOrder) {
                $fulfillmentOrderId = $fulfillmentOrder['id'] ?? null;

                if (blank($fulfillmentOrderId)) {
                    continue;
                }

                /*
                * The fulfillment service notification has no webhook ID.
                * Generate a deterministic event ID for deduplication.
                */
                $eventKey = hash(
                    'sha256',
                    implode('|', [
                        $shop,
                        $fulfillmentOrderId,
                        $fulfillmentOrder['updatedAt'] ?? '',
                        'FULFILLMENT_REQUEST',
                    ])
                );

                $event = WebhookEvent::firstOrCreate(
                    [
                        'provider' => 'shopify_fulfillment_service',
                        'webhook_id' => $eventKey,
                    ],
                    [
                        'topic' => 'fulfillment_service/fulfillment_request',
                        'payload' => $fulfillmentOrder,
                    ]
                );

                if (! $event->wasRecentlyCreated) {
                    Log::info('Duplicate fulfillment notification ignored.', [
                        'shop' => $shop,
                        'fulfillment_order_id' => $fulfillmentOrderId,
                    ]);

                    continue;
                }

                $this->queueFulfillmentRequest( $event, $fulfillmentOrderId, $shopifyToken->id );

                Log::info('Fulfillment request queued.', [
                    'shop' => $shop,
                    'fulfillment_order_id' => $fulfillmentOrderId,
                    'shopify_token_id' => $shopifyToken->id,
                    'webhook_event_id' => $event->id,
                ]);
            }

            return response('Fulfillment requests accepted', 200);

        } catch (\Throwable $e) {
            Log::error('Failed to retrieve Shopify assigned fulfillment orders.', [
                'shop' => $shop,
                'error' => $e->getMessage(),
            ]);

            return response('Unable to process fulfillment notification', 500);
        }
    }

    /**
     * Queue a request. When that fails, forget the event: otherwise Shopify's
     * next delivery would be ignored as a duplicate and the order would be lost.
     */
    protected function queueFulfillmentRequest( WebhookEvent $event, string $fulfillmentOrderId, int $shopifyTokenId ): void {
        try {
            ProcessShopifyFulfillmentRequest::dispatch( $event->id, $fulfillmentOrderId, $shopifyTokenId );
        } catch (\Throwable $exception) {
            $event->delete();

            throw $exception;
        }
    }

}
