<?php

namespace App\Services\Shopify;

use App\Exceptions\ShopifyAccessDeniedException;
use App\Exceptions\SubmissionUncertainException;
use App\Models\FulfillmentOrder;
use App\Models\ShopifyToken;
use App\Services\Fullscript\FullscriptFulfillmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ShopifyFulfillmentService
{
    /** Longer than the job timeout: after this, a submission was interrupted. */
    public const SUBMISSION_STALE_SECONDS = 300;

    public function __construct( protected ShopifyGraphQLService $shopify, protected FullscriptFulfillmentService $fullscript ) {
    }

    /**
     * Get the Shopify token used by the webhook/job.
     */
    protected function getShopifyToken( int $shopifyTokenId ): ShopifyToken {
        $token = ShopifyToken::find($shopifyTokenId);

        if (! $token) {
            throw new RuntimeException( 'Shopify token not found: ' . $shopifyTokenId );
        }

        if (blank($token->shop_domain)) {
            throw new RuntimeException( 'Shopify store domain is missing for token: ' . $shopifyTokenId );
        }

        if (blank($token->access_token)) {
            throw new RuntimeException( 'Shopify access token is missing for store: ' . $token->shop_domain );
        }

        return $token;
    }

    /**
     * Execute Shopify GraphQL using the credentials belonging
     * to the Shopify store that generated the webhook.
     */
    protected function executeForStore( int $shopifyTokenId, string $query,  array $variables = [], bool $retry = true ): array {
        $token = $this->getShopifyToken( $shopifyTokenId );

        return $this->shopify->executeWithCredentials(
            $token->shop_domain,
            $token->access_token,
            $query,
            $variables,
            $retry
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Process Shopify Fulfillment Request
    |--------------------------------------------------------------------------
    */

    /**
     * Send a Shopify fulfillment order to Fullscript, at most once.
     *
     * Safe to run repeatedly and at the same time: it continues with the first
     * unfinished step, and an order with an unknown result is never sent again.
     *
     * Pass $reviewed = true to continue after a person has checked the order.
     *
     * Returns false when another process is sending this order.
     */
    public function processFulfillmentRequest( string $fulfillmentOrderId, int $shopifyTokenId, bool $reviewed = false ): bool {

        /*
        |--------------------------------------------------------------------------
        | Get Shopify Fulfillment Order
        |--------------------------------------------------------------------------
        */

        $query = <<<'GRAPHQL'
        query GetFulfillmentOrder($id: ID!) {
            fulfillmentOrder(id: $id) {
                id
                status
                requestStatus

                assignedLocation {
                    location {
                        id
                        name
                    }
                }

                lineItems(first: 100) {
                    edges {
                        node {
                            id
                            sku
                            remainingQuantity
                            totalQuantity
                            productTitle
                            variantTitle
                        }
                    }
                }

                order {
                    id
                    name

                    shippingAddress {
                        firstName
                        lastName
                        company
                        address1
                        address2
                        city
                        province
                        provinceCode
                        zip
                        country
                        countryCode
                        phone
                    }

                    shippingLines(first: 10) {
                        edges {
                            node {
                                title
                            }
                        }
                    }
                }
            }
        }
        GRAPHQL;

        try {
            $data = $this->executeForStore( $shopifyTokenId,
                $query,
                [
                    'id' => $fulfillmentOrderId,
                ]
            );
        } catch (ShopifyAccessDeniedException $exception) {
            if (! $this->belongsToAnotherService( $exception, $fulfillmentOrderId, $shopifyTokenId )) {
                throw $exception;
            }

            Log::info( 'Fulfillment request skipped: it belongs to another fulfillment service.', [
                'shopify_fulfillment_order_id' => $fulfillmentOrderId,
            ] );

            return true;
        }

        Log::info(
            'Shopify fulfillment order GraphQL response.',
            [
                'fulfillment_order_id' => $fulfillmentOrderId,
                'shopify_token_id' => $shopifyTokenId,
                'data' => $data,
            ]
        );

        $fulfillmentOrder = $data['fulfillmentOrder'] ?? null;

        if (! $fulfillmentOrder) {
            throw new RuntimeException( 'Shopify fulfillment order not found: ' . $fulfillmentOrderId );
        }

        /*
        |--------------------------------------------------------------------------
        | Continue an Earlier Submission
        |--------------------------------------------------------------------------
        |
        | Read this after the Shopify request: the Fullscript order ID is always
        | saved before Shopify is asked to accept.
        |
        */

        $localFulfillmentOrder = FulfillmentOrder::firstWhere( 'shopify_fulfillment_order_id', $fulfillmentOrderId );

        if ($localFulfillmentOrder?->status === FulfillmentOrder::SUBMISSION_REVIEW && ! $reviewed) {
            Log::warning( 'Fulfillment order needs a review and was not sent.', [
                'shopify_fulfillment_order_id' => $fulfillmentOrderId,
            ] );

            return true;
        }

        if (filled($localFulfillmentOrder?->fullscript_order_id)) {
            $this->continueSubmission( $localFulfillmentOrder, $fulfillmentOrder, $shopifyTokenId );

            return true;
        }

        if ($localFulfillmentOrder && ! $this->canBeSubmitted($localFulfillmentOrder)) {
            return $this->checkInterruptedSubmission( $localFulfillmentOrder );
        }

        if (! $this->isWaitingForAcceptance( $fulfillmentOrder['status'] ?? null, $fulfillmentOrder['requestStatus'] ?? null )) {
            $this->skipSubmission( $fulfillmentOrder, $localFulfillmentOrder );

            return true;
        }

        /*
        |--------------------------------------------------------------------------
        | Check Fulfillment Location
        |--------------------------------------------------------------------------
        */

        $location = $fulfillmentOrder['assignedLocation']['location'] ?? null;

        if (! $location) {
            throw new RuntimeException(  'Shopify fulfillment order has no assigned location.' );
        }

        /*
        |--------------------------------------------------------------------------
        | Get Store-Specific FSWarehouse Location
        |--------------------------------------------------------------------------
        */

        $token = $this->getShopifyToken( $shopifyTokenId );

        $expectedLocationId = $token->fulfillment_location_id;

        $expectedServiceName = config( 'shopify.fulfillment.service_name', 'FSWarehouse' );

        /*
        |--------------------------------------------------------------------------
        | Validate Location ID
        |--------------------------------------------------------------------------
        */

        if ( filled($expectedLocationId) && ($location['id'] ?? null) !== $expectedLocationId ) {
            throw new RuntimeException( 'Fulfillment order is not assigned to the configured ' . 'FSWarehouse location.'  );
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Location Name
        |--------------------------------------------------------------------------
        */

        if ( blank($expectedLocationId) && ($location['name'] ?? null) !== $expectedServiceName ) {
            throw new RuntimeException( 'Fulfillment order location "' . ($location['name'] ?? '') . '" does not match "' . $expectedServiceName . '".' );
        }

        /*
        |--------------------------------------------------------------------------
        | Build Fullscript Line Items
        |--------------------------------------------------------------------------
        */

        
        $lineItemsBySku = [];

        foreach ( $fulfillmentOrder['lineItems']['edges'] ?? [] as $edge ) {
            $node = $edge['node'] ?? [];

            $remainingQuantity = (int) ( $node['remainingQuantity'] ?? 0 );

            $sku = $node['sku'] ?? null;

            Log::info( 'Shopify fulfillment line item received.',
                [
                    'fulfillment_order_id' => $fulfillmentOrderId,
                    'line_item_id' => $node['id'] ?? null,
                    'sku' => $sku,
                    'remaining_quantity' => $remainingQuantity,
                    'total_quantity' => $node['totalQuantity'] ?? null,
                    'product_title' => $node['productTitle'] ?? null,
                    'variant_title' => $node['variantTitle'] ?? null,
                ]
            );

            // Skip fully fulfilled items.
            if ($remainingQuantity <= 0) {
                continue;
            }

            // Skip items without SKU.
            if (blank($sku)) {
                Log::warning( 'Skipping Shopify fulfillment line without SKU.',
                    [
                        'fulfillment_order_id' => $fulfillmentOrderId,
                        'line_item_id' => $node['id'] ?? null,
                        'product_title' => $node['productTitle'] ?? null,
                        'variant_title' => $node['variantTitle'] ?? null,
                    ]
                );

                continue;
            }

            $sku = trim((string) $sku);

            // Group items with the same SKU.
            if (! isset($lineItemsBySku[$sku])) {
                $lineItemsBySku[$sku] = [
                    'sku' => $sku,
                    'quantity' => 0,
                ];
            }

            // Add the remaining quantity.
            $lineItemsBySku[$sku]['quantity'] += $remainingQuantity;
        }

        // Convert grouped items into a regular indexed array.
        $lineItems = array_values($lineItemsBySku);


        /*
        |--------------------------------------------------------------------------
        | Make Sure We Have At Least One Valid Item
        |--------------------------------------------------------------------------
        */

        if (empty($lineItems)) {
            throw new RuntimeException( 'No valid remaining SKU line items found.'  );
        }

        /*
        |--------------------------------------------------------------------------
        | Log Final Line Items
        |--------------------------------------------------------------------------
        */

        Log::info( 'Shopify fulfillment line items prepared for Fullscript.',
            [
                'fulfillment_order_id' => $fulfillmentOrderId,
                'line_items' => $lineItems,
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Shipping Address
        |--------------------------------------------------------------------------
        */

        $shopifyAddress = $fulfillmentOrder['order']['shippingAddress'] ?? null;

        if (! $shopifyAddress) {
            throw new RuntimeException( 'Shopify order has no shipping address.' );
        }

        /*
        |--------------------------------------------------------------------------
        | Customer Phone
        |--------------------------------------------------------------------------
        */

        if ( blank( $shopifyAddress['phone'] ?? null ) ) {
            throw new RuntimeException( 'Customer phone number is required.' );
        }

        /*
        |--------------------------------------------------------------------------
        | Shipping Method
        |--------------------------------------------------------------------------
        */
        /*
        $shippingMethod = 'Standard';

        $shippingLines = $fulfillmentOrder['order']['shippingLines']['edges'] ?? [];

        if (! empty($shippingLines)) {
            $title = $shippingLines[0]['node']['title'] ?? null;

            if (filled($title)) {
                $shippingMethod = $title;
            }
        }
        */
        $shippingLines = $fulfillmentOrder['order']['shippingLines']['edges'] ?? [];

        $shippingTitle = $shippingLines[0]['node']['title'] ?? null;

        // Convert Shopify shipping title to Fullscript supported method
        $shippingMethod = $this->mapShippingMethod($shippingTitle);

        Log::info('Shopify shipping method mapped for Fullscript.', [
            'shopify_shipping_title' => $shippingTitle,
            'fullscript_shipping_method' => $shippingMethod,
        ]);

        /*
        |--------------------------------------------------------------------------
        | Build Fullscript Order Data
        |--------------------------------------------------------------------------
        */

        $orderData = [
            'shipping_method' => $shippingMethod,
            'line_items' => $lineItems,

            'shipping_address' => [
                'firstname' => $shopifyAddress['firstName']  ?? '',
                'lastname' => $shopifyAddress['lastName'] ?? '',
                'address1' => $shopifyAddress['address1'] ?? '',
                'address2' => $shopifyAddress['address2'] ?? '',
                'city' => $shopifyAddress['city'] ?? '',
                'state' =>  $shopifyAddress['provinceCode'] ?? $shopifyAddress['province']  ?? '',
                'zipcode' => $shopifyAddress['zip'] ?? '',
                'country' => $shopifyAddress['country'] ?? '',
                'phone' => $shopifyAddress['phone'] ?? '',
            ],
        ];

        /*
        |--------------------------------------------------------------------------
        | Log Order Data Before Sending to Fullscript
        |--------------------------------------------------------------------------
        */

        Log::info( 'Sending Shopify fulfillment order to Fullscript.',
            [
                'shopify_fulfillment_order_id' => $fulfillmentOrderId,
                'shopify_order_id' => $fulfillmentOrder['order']['id'] ?? null,
                'shopify_order_name' => $fulfillmentOrder['order']['name'] ?? null,
                'shipping_method' =>  $shippingMethod,
                'line_items' => $lineItems,
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Claim the Order
        |--------------------------------------------------------------------------
        |
        | Only one process can win this. It is saved before sending, so an
        | interrupted submission is never mistaken for one that was not sent.
        |
        */

        $localFulfillmentOrder = FulfillmentOrder::createOrFirst(
            [
                'shopify_fulfillment_order_id' => $fulfillmentOrderId,
            ],
            [
                'shopify_order_id' => $fulfillmentOrder['order']['id'] ?? null,
                'shopify_order_name' => $fulfillmentOrder['order']['name'] ?? null,
                'status' => FulfillmentOrder::SUBMISSION_PENDING,
            ]
        );

        $claimed = FulfillmentOrder::whereKey($localFulfillmentOrder->id)
            ->whereNull('fullscript_order_id')
            ->whereIn('status', [FulfillmentOrder::SUBMISSION_PENDING, FulfillmentOrder::SUBMISSION_FAILED])
            ->update(['status' => FulfillmentOrder::SUBMITTING]);

        if ($claimed !== 1) {
            Log::info( 'Fulfillment order is already being sent to Fullscript.', [
                'shopify_fulfillment_order_id' => $fulfillmentOrderId,
            ] );

            return false;
        }

        $localFulfillmentOrder->refresh();

        /*
        |--------------------------------------------------------------------------
        | Send Order to Fullscript
        |--------------------------------------------------------------------------
        */

        try {
            $fullscriptResult = $this->fullscript->createOrder( $orderData, $fulfillmentOrderId );
        } catch (SubmissionUncertainException $exception) {
            $this->markSubmission( $localFulfillmentOrder, FulfillmentOrder::SUBMISSION_REVIEW,
                'Fullscript may have received this order. ' . $exception->getMessage() );

            return true;
        } catch (Throwable $exception) {
            // Fullscript has no order, so a retry may send it.
            $this->markSubmission( $localFulfillmentOrder, FulfillmentOrder::SUBMISSION_FAILED, $exception->getMessage() );

            throw $exception;
        }

        /*
        |--------------------------------------------------------------------------
        | Save the Fullscript Order ID Before Anything Else
        |--------------------------------------------------------------------------
        */

        $fullscriptResponse = $fullscriptResult['response']  ?? [];

        $fullscriptOrderId = $fullscriptResponse['order_id'] ?? $fullscriptResponse['order']['id'] ?? $fullscriptResponse['fulfillment_order']['id'] ?? $fullscriptResponse['id'] ?? null;

        if (blank($fullscriptOrderId)) {
            $localFulfillmentOrder->update(['fullscript_response' => $fullscriptResult]);
            $this->markSubmission( $localFulfillmentOrder, FulfillmentOrder::SUBMISSION_REVIEW,
                'Fullscript answered without an order ID.' );

            return true;
        }

        try {
            retry( 3, fn () => $localFulfillmentOrder->update([
                'fullscript_order_id' => (string) $fullscriptOrderId,
                'status' => FulfillmentOrder::AWAITING_ACCEPTANCE,
                'fullscript_response' => $fullscriptResult,
            ]), 500 );
        } catch (Throwable $exception) {
            // The order stays "submitting", so it is not sent again.
            Log::critical( 'Fullscript created an order, but its ID could not be saved.', [
                'shopify_fulfillment_order_id' => $fulfillmentOrderId,
                'fullscript_order_id' => $fullscriptOrderId,
            ] );

            throw $exception;
        }

        $this->completeSubmission( $localFulfillmentOrder, $fulfillmentOrder['requestStatus'] ?? null, $shopifyTokenId );

        return true;
    }

    /**
     * Whether Shopify refused this order because another fulfillment service
     * handles it. Shopify also notifies the app about those requests.
     *
     * Losing access to our own orders looks the same, so this is only true when
     * an earlier order at our location can still be read.
     */
    protected function belongsToAnotherService( ShopifyAccessDeniedException $exception, string $fulfillmentOrderId, int $shopifyTokenId ): bool {
        if (! $exception->denied( 'fulfillmentOrder' )) {
            return false;
        }

        $locationId = $this->getShopifyToken( $shopifyTokenId )->fulfillment_location_id;

        if ( blank($locationId) || FulfillmentOrder::where( 'shopify_fulfillment_order_id', $fulfillmentOrderId )->exists() ) {
            return false;
        }

        $query = <<<'GRAPHQL'
                query CheckFulfillmentOrderAccess($id: ID!) {
                    fulfillmentOrder(id: $id) {
                        assignedLocation {
                            location {
                                id
                            }
                        }
                    }
                }
                GRAPHQL;

        // One of these may have been moved to another location since.
        $knownOrderIds = FulfillmentOrder::whereNotNull( 'fullscript_order_id' )->latest( 'id' )->limit( 3 )->pluck( 'shopify_fulfillment_order_id' );

        foreach ($knownOrderIds as $knownOrderId) {
            try {
                $data = $this->executeForStore( $shopifyTokenId, $query, ['id' => $knownOrderId] );
            } catch (ShopifyAccessDeniedException) {
                continue;
            }

            if (data_get( $data, 'fulfillmentOrder.assignedLocation.location.id' ) === $locationId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether Shopify is still waiting for an answer to its request.
     */
    protected function isWaitingForAcceptance( ?string $status, ?string $requestStatus ): bool {
        return $status === 'OPEN' && $requestStatus === 'SUBMITTED';
    }

    protected function canBeSubmitted( FulfillmentOrder $localFulfillmentOrder ): bool {
        return in_array(
            $localFulfillmentOrder->status,
            [FulfillmentOrder::SUBMISSION_PENDING, FulfillmentOrder::SUBMISSION_FAILED],
            true
        );
    }

    /**
     * The order was sent before, but has no Fullscript order ID.
     *
     * Returns false while the other process can still be running.
     */
    protected function checkInterruptedSubmission( FulfillmentOrder $localFulfillmentOrder ): bool {
        if (
            $localFulfillmentOrder->status === FulfillmentOrder::SUBMITTING
            && $localFulfillmentOrder->updated_at->gt( now()->subSeconds(self::SUBMISSION_STALE_SECONDS) )
        ) {
            return false;
        }

        $this->markSubmission( $localFulfillmentOrder, FulfillmentOrder::SUBMISSION_REVIEW,
            'The submission was interrupted, so Fullscript may have received this order.', [$localFulfillmentOrder->status] );

        return true;
    }

    /**
     * Shopify is not waiting for this order, so do not send it.
     */
    protected function skipSubmission( array $fulfillmentOrder, ?FulfillmentOrder $localFulfillmentOrder ): void {
        $status = $fulfillmentOrder['status'] ?? null;
        $requestStatus = $fulfillmentOrder['requestStatus'] ?? null;

        Log::warning( 'Shopify fulfillment order was not sent to Fullscript: it is not waiting for acceptance.', [
            'shopify_fulfillment_order_id' => $fulfillmentOrder['id'],
            'status' => $status,
            'request_status' => $requestStatus,
        ] );

        // Nothing is expected from Fullscript anymore.
        if (
            in_array($status, ['CANCELLED', 'CLOSED'], true)
            || in_array($requestStatus, ['REJECTED', 'CANCELLATION_ACCEPTED', 'CLOSED', 'UNSUBMITTED'], true)
        ) {
            return;
        }

        $localFulfillmentOrder ??= FulfillmentOrder::createOrFirst(
            [
                'shopify_fulfillment_order_id' => $fulfillmentOrder['id'],
            ],
            [
                'shopify_order_id' => $fulfillmentOrder['order']['id'] ?? null,
                'shopify_order_name' => $fulfillmentOrder['order']['name'] ?? null,
                'status' => FulfillmentOrder::SUBMISSION_PENDING,
            ]
        );

        $this->markSubmission( $localFulfillmentOrder, FulfillmentOrder::SUBMISSION_REVIEW,
            "No Fullscript order is saved, and Shopify is not waiting for acceptance (status {$status}, request {$requestStatus}).",
            [FulfillmentOrder::SUBMISSION_PENDING, FulfillmentOrder::SUBMISSION_FAILED] );
    }

    /**
     * Fullscript already has this order: finish the remaining steps only.
     */
    protected function continueSubmission( FulfillmentOrder $localFulfillmentOrder, array $fulfillmentOrder, int $shopifyTokenId ): void {
        if (in_array( $localFulfillmentOrder->status, [FulfillmentOrder::AWAITING_ACCEPTANCE, FulfillmentOrder::SUBMISSION_REVIEW], true )) {
            $this->completeSubmission( $localFulfillmentOrder, $fulfillmentOrder['requestStatus'] ?? null, $shopifyTokenId );

            return;
        }

        // Another job may have finished after Shopify was read, so read it again.
        $state = $this->getFulfillmentOrderState( $localFulfillmentOrder->shopify_fulfillment_order_id, $shopifyTokenId );

        if ($this->isWaitingForAcceptance( $state['status'], $state['request_status'] )) {
            $this->markSubmission( $localFulfillmentOrder, FulfillmentOrder::SUBMISSION_REVIEW,
                'Shopify requested this order again, but Fullscript already has it.' );

            return;
        }

        Log::info( 'Fulfillment order was already sent to Fullscript.', [
            'shopify_fulfillment_order_id' => $localFulfillmentOrder->shopify_fulfillment_order_id,
            'fullscript_order_id' => $localFulfillmentOrder->fullscript_order_id,
        ] );
    }

    /**
     * Accept the request in Shopify and save the details. Never sends an order.
     */
    protected function completeSubmission( FulfillmentOrder $localFulfillmentOrder, ?string $requestStatus, int $shopifyTokenId ): void {
        $fulfillmentOrderId = $localFulfillmentOrder->shopify_fulfillment_order_id;
        $fullscriptOrderId = $localFulfillmentOrder->fullscript_order_id;
        $shopifyOrderId = $localFulfillmentOrder->shopify_order_id;

        if ($requestStatus !== 'ACCEPTED') {
            try {
                $this->acceptFulfillmentRequest( $fulfillmentOrderId, 'Fullscript fulfillment request accepted.', $shopifyTokenId );
            } catch (Throwable $exception) {
                // An earlier request may have been accepted without us knowing.
                $state = $this->getFulfillmentOrderState( $fulfillmentOrderId, $shopifyTokenId );

                if ($this->isWaitingForAcceptance( $state['status'], $state['request_status'] )) {
                    throw $exception;
                }

                if ($state['request_status'] !== 'ACCEPTED') {
                    $this->markSubmission( $localFulfillmentOrder, FulfillmentOrder::SUBMISSION_REVIEW,
                        "Fullscript has this order, but Shopify did not accept it (status {$state['status']}, request {$state['request_status']})." );

                    return;
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Retrieve Fullscript Order Details
        |--------------------------------------------------------------------------
        |
        | Save the actual Fullscript order response.
        | This includes line-item is_backordered status.
        |
        */

        if (filled($fullscriptOrderId)) {
            try {
                $retrievedOrder = $this->fullscript->retrieveOrder(
                    (string) $fullscriptOrderId
                );

                $existingResponse =
                    $localFulfillmentOrder->fullscript_response ?? [];

                $existingResponse['order_details'] =
                    $retrievedOrder['order'] ?? $retrievedOrder;

                $localFulfillmentOrder->fullscript_response =
                    $existingResponse;

                $localFulfillmentOrder->save();

                $backorderedSkus = collect(
                    data_get(
                        $existingResponse,
                        'order_details.line_items',
                        []
                    )
                )
                    ->filter(fn ($item) => !empty($item['is_backordered']))
                    ->pluck('sku')
                    ->filter()
                    ->values()
                    ->all();

                Log::info('Fullscript order details saved.', [
                    'fullscript_order_id' => $fullscriptOrderId,
                    'backordered_skus' => $backorderedSkus,
                ]);

            } catch (\Throwable $e) {
                /*
                * Do not fail the already accepted Shopify fulfillment
                * because the additional Fullscript lookup failed.
                */

                Log::warning('Unable to retrieve Fullscript order details.', [
                    'fullscript_order_id' => $fullscriptOrderId,
                    'error' => $e->getMessage(),
                ]);
            }
        }



        /*
        |--------------------------------------------------------------------------
        | Update Shopify Order with Fullscript Order ID
        |--------------------------------------------------------------------------
        */

        if (filled($fullscriptOrderId) && filled($shopifyOrderId)) {

            try {

                $this->updateFullscriptOrderMetafield( $shopifyOrderId, (string) $fullscriptOrderId, $shopifyTokenId );

            } catch (\Throwable $e) {

                Log::error('Failed to save Fullscript Order ID to Shopify order.', [
                    'shopify_order_id' => $shopifyOrderId,
                    'shopify_order_name' => $localFulfillmentOrder->shopify_order_name,
                    'fullscript_order_id' => $fullscriptOrderId,
                    'error' => $e->getMessage(),
                ]);

            }

        } else {

            Log::warning('Shopify metafield update skipped. Missing order ID.', [
                'shopify_order_id' => $shopifyOrderId,
                'fullscript_order_id' => $fullscriptOrderId,
            ]);

        }

        // Do not replace a status that was set by a shipment in the meantime.
        FulfillmentOrder::whereKey($localFulfillmentOrder->id)
            ->whereIn('status', [FulfillmentOrder::AWAITING_ACCEPTANCE, FulfillmentOrder::SUBMISSION_REVIEW])
            ->update(['status' => FulfillmentOrder::SUBMITTED]);

        Log::info( 'Shopify fulfillment successfully submitted to Fullscript.',
            [
                'shopify_fulfillment_order_id' => $fulfillmentOrderId,
                'shopify_order_name' => $localFulfillmentOrder->shopify_order_name,
                'fullscript_order_id' => $fullscriptOrderId,
            ]
        );
    }

    /**
     * No retries are left: make an unfinished submission visible.
     */
    public function markUnfinishedSubmission( string $fulfillmentOrderId, string $reason ): void {
        $localFulfillmentOrder = FulfillmentOrder::firstWhere( 'shopify_fulfillment_order_id', $fulfillmentOrderId );

        if ($localFulfillmentOrder) {
            $this->markSubmission( $localFulfillmentOrder, FulfillmentOrder::SUBMISSION_REVIEW, 'The submission did not finish. ' . $reason,
                [FulfillmentOrder::SUBMITTING, FulfillmentOrder::AWAITING_ACCEPTANCE] );
        }
    }

    /**
     * Save why a submission failed or needs a review.
     *
     * Pass $expected to do nothing when another job changed the status first.
     */
    protected function markSubmission( FulfillmentOrder $localFulfillmentOrder, string $status, string $message, ?array $expected = null ): void {
        $message = Str::limit( $message, 1000 );

        $saved = DB::transaction( function () use ( $localFulfillmentOrder, $status, $message, $expected ) {
            $current = FulfillmentOrder::lockForUpdate()->findOrFail( $localFulfillmentOrder->id );

            if ($expected !== null && ! in_array( $current->status, $expected, true )) {
                return false;
            }

            return $current->update([
                'status' => $status,
                'fullscript_response' => array_merge( $current->fullscript_response ?? [], [
                    'submission_problem' => ['message' => $message, 'at' => now()->toIso8601String()],
                ] ),
            ]);
        } );

        $localFulfillmentOrder->refresh();

        if (! $saved) {
            return;
        }

        Log::error( 'Fulfillment order submission problem.', [
            'shopify_fulfillment_order_id' => $localFulfillmentOrder->shopify_fulfillment_order_id,
            'shopify_order_name' => $localFulfillmentOrder->shopify_order_name,
            'fullscript_order_id' => $localFulfillmentOrder->fullscript_order_id,
            'status' => $status,
            'reason' => $message,
        ] );
    }

    /**
     * Accept a Shopify fulfillment request.
     */
    public function acceptFulfillmentRequest( string $fulfillmentOrderId, ?string $message = null, ?int $shopifyTokenId = null ): array {

        if (blank($fulfillmentOrderId)) {
            throw new RuntimeException( 'Shopify fulfillment order ID is required.' );
        }

        if (blank($shopifyTokenId)) {
            throw new RuntimeException( 'Shopify token ID is required.'  );
        }

        $mutation = <<<'GRAPHQL'
                    mutation FulfillmentOrderAcceptFulfillmentRequest(
                        $id: ID!
                        $message: String
                    ) {
                        fulfillmentOrderAcceptFulfillmentRequest(
                            id: $id
                            message: $message
                        ) {
                            fulfillmentOrder {
                                id
                                status
                                requestStatus
                            }

                            userErrors {
                                field
                                message
                            }
                        }
                    }
                    GRAPHQL;

        $variables = [
            'id' => $fulfillmentOrderId,
            'message' => $message,
        ];

        Log::info( 'Accepting Shopify fulfillment request.',
            [
                'shopify_fulfillment_order_id' => $fulfillmentOrderId,
                'shopify_token_id' => $shopifyTokenId,
                'message' => $message,
            ]
        );

        $data = $this->executeForStore( $shopifyTokenId, $mutation, $variables );

        Log::info( 'Shopify fulfillment request acceptance response.',
            [
                'shopify_fulfillment_order_id' => $fulfillmentOrderId,
                'response' => $data,
            ]
        );

        $result = $data['fulfillmentOrderAcceptFulfillmentRequest'] ?? null;

        if (! $result) {
            throw new RuntimeException( 'Shopify fulfillment request acceptance returned no result.' );
        }

        if (! empty($result['userErrors'])) {
            Log::error( 'Shopify fulfillment request acceptance returned user errors.',
                [
                    'shopify_fulfillment_order_id' => $fulfillmentOrderId,
                    'user_errors' =>  $result['userErrors'],
                ]
            );

            throw new RuntimeException( 'Shopify fulfillment request acceptance failed: ' . json_encode( $result['userErrors'], JSON_PRETTY_PRINT ) );
        }

        if (empty($result['fulfillmentOrder'])) {
            throw new RuntimeException( 'Shopify fulfillment request acceptance did not return a fulfillment order.' );
        }

        Log::info( 'Shopify fulfillment request successfully accepted.',
            [
                'shopify_fulfillment_order_id' => $fulfillmentOrderId,
                'fulfillment_order' => $result['fulfillmentOrder'],
            ]
        );

        return $result['fulfillmentOrder'];
    }

    /**
     * Get line items for a Shopify fulfillment order.
     */
    public function getFulfillmentOrderLineItems( string $fulfillmentOrderId, ?int $shopifyTokenId = null ): array {

        if (blank($fulfillmentOrderId)) {
            throw new RuntimeException( 'Shopify fulfillment order ID is required.' );
        }

        if (blank($shopifyTokenId)) {
            throw new RuntimeException( 'Shopify token ID is required.' );
        }

        $query = <<<'GRAPHQL'
                query GetFulfillmentOrderLineItems($id: ID!) {
                    fulfillmentOrder(id: $id) {
                        id
                        lineItems(first: 100) {
                            edges {
                                node {
                                    id
                                    sku
                                    remainingQuantity
                                    totalQuantity
                                }
                            }
                        }
                    }
                }
                GRAPHQL;

        $data = $this->executeForStore( $shopifyTokenId,
            $query,
            [
                'id' => $fulfillmentOrderId,
            ]
        );

        $fulfillmentOrder = $data['fulfillmentOrder'] ?? null;

        if (! $fulfillmentOrder) {
            throw new RuntimeException( 'Shopify fulfillment order not found: ' . $fulfillmentOrderId );
        }

        $lineItems = [];

        foreach ( $fulfillmentOrder['lineItems']['edges'] ?? [] as $edge  ) {
            $node = $edge['node'] ?? [];

            if (blank($node['id'] ?? null)) {
                continue;
            }

            $lineItems[] = [
                'id' => $node['id'],
                'sku' => $node['sku'] ?? null,
                'remaining_quantity' => (int) ( $node['remainingQuantity'] ?? 0 ),
                'total_quantity' => (int) ( $node['totalQuantity'] ?? 0 ),
            ];
        }

        Log::info( 'Shopify fulfillment order line items retrieved.',
            [
                'shopify_fulfillment_order_id' => $fulfillmentOrderId,
                'line_items' => $lineItems,
            ]
        );

        return $lineItems;
    }

    /**
     * Get what is still unfulfilled and which fulfillments already exist
     * for a Shopify fulfillment order.
     */
    public function getFulfillmentOrderState( string $fulfillmentOrderId, int $shopifyTokenId ): array {
        $query = <<<'GRAPHQL'
                query GetFulfillmentOrderState($id: ID!) {
                    fulfillmentOrder(id: $id) {
                        id
                        status
                        requestStatus
                        lineItems(first: 100) {
                            pageInfo { hasNextPage }
                            nodes {
                                id
                                sku
                                remainingQuantity
                            }
                        }
                        fulfillments(first: 50) {
                            pageInfo { hasNextPage }
                            nodes {
                                id
                                status
                                trackingInfo {
                                    company
                                    number
                                    url
                                }
                            }
                        }
                    }
                }
                GRAPHQL;

        $data = $this->executeForStore( $shopifyTokenId, $query, ['id' => $fulfillmentOrderId] );

        $fulfillmentOrder = $data['fulfillmentOrder'] ?? null;

        if (! $fulfillmentOrder) {
            throw new RuntimeException( 'Shopify fulfillment order not found: ' . $fulfillmentOrderId );
        }

        // A partial view could hide an existing fulfillment and cause a duplicate.
        if (
            ( $fulfillmentOrder['lineItems']['pageInfo']['hasNextPage'] ?? false )
            || ( $fulfillmentOrder['fulfillments']['pageInfo']['hasNextPage'] ?? false )
        ) {
            throw new RuntimeException( 'Shopify fulfillment order is too large to process safely: ' . $fulfillmentOrderId );
        }

        return [
            'status' => $fulfillmentOrder['status'] ?? null,
            'request_status' => $fulfillmentOrder['requestStatus'] ?? null,
            'line_items' => $fulfillmentOrder['lineItems']['nodes'] ?? [],
            'fulfillments' => $fulfillmentOrder['fulfillments']['nodes'] ?? [],
        ];
    }

    /**
     * Get the SKU and quantity of every item in a Shopify fulfillment.
     */
    public function getFulfillmentItems( string $fulfillmentId, int $shopifyTokenId ): array {
        $query = <<<'GRAPHQL'
                query GetFulfillmentItems($id: ID!) {
                    fulfillment(id: $id) {
                        id
                        fulfillmentLineItems(first: 100) {
                            nodes {
                                quantity
                                lineItem {
                                    id
                                    sku
                                }
                            }
                        }
                    }
                }
                GRAPHQL;

        $data = $this->executeForStore( $shopifyTokenId, $query, ['id' => $fulfillmentId] );

        if (empty($data['fulfillment'])) {
            throw new RuntimeException( 'Shopify fulfillment not found: ' . $fulfillmentId );
        }

        return collect( $data['fulfillment']['fulfillmentLineItems']['nodes'] ?? [] )
            ->map( fn ($node) => [
                'sku' => $node['lineItem']['sku'] ?? null,
                'quantity' => (int) ( $node['quantity'] ?? 0 ),
            ] )
            ->all();
    }

    /**
     * Create a Shopify fulfillment for a fulfillment order.
     *
     * Pass $trackingInfo to save the tracking in the same request, so the
     * customer receives one notification that already contains it.
     */
    public function createFulfillment( string $fulfillmentOrderId, array $lineItems, bool $notifyCustomer = true, ?int $shopifyTokenId = null, ?array $trackingInfo = null ): array {

        if (blank($fulfillmentOrderId)) {
            throw new RuntimeException( 'Shopify fulfillment order ID is required.' );
        }

        if (empty($lineItems)) {
            throw new RuntimeException( 'Shopify fulfillment line items are required.' );
        }

        if (blank($shopifyTokenId)) {
            throw new RuntimeException( 'Shopify token ID is required.' );
        }

        $fulfillmentLineItems = [];

        foreach ($lineItems as $lineItem) {
            if ( blank($lineItem['id'] ?? null) || (int) ($lineItem['quantity'] ?? 0) <= 0 ) {
                continue;
            }

            $fulfillmentLineItems[] = [
                'id' => $lineItem['id'],
                'quantity' => (int) $lineItem['quantity'],
            ];
        }

        if (empty($fulfillmentLineItems)) {
            throw new RuntimeException( 'No valid Shopify fulfillment line items were provided.' );
        }

        $mutation = <<<'GRAPHQL'
                    mutation FulfillmentCreate($fulfillment: FulfillmentInput!) {
                        fulfillmentCreate(
                            fulfillment: $fulfillment
                        ) {
                            fulfillment {
                                id
                                status
                                trackingInfo {
                                    company
                                    number
                                    url
                                }
                            }

                            userErrors {
                                field
                                message
                            }
                        }
                    }
                    GRAPHQL;

        $variables = [
            'fulfillment' => [
                'lineItemsByFulfillmentOrder' => [
                    [
                        'fulfillmentOrderId' =>  $fulfillmentOrderId,
                        'fulfillmentOrderLineItems' => $fulfillmentLineItems,
                    ],
                ],

                'notifyCustomer' => $notifyCustomer,
            ],
        ];

        if (filled($trackingInfo)) {
            $variables['fulfillment']['trackingInfo'] = $trackingInfo;
        }

        Log::info( 'Creating Shopify fulfillment.',
            [
                'shopify_fulfillment_order_id' => $fulfillmentOrderId,
                'shopify_token_id' => $shopifyTokenId,
                'line_items' => $fulfillmentLineItems,
                'notify_customer' => $notifyCustomer,
            ]
        );

        // Never repeat this request automatically: Shopify may have created the
        // fulfillment even when the response was lost.
        $data = $this->executeForStore( $shopifyTokenId, $mutation,  $variables, false );

        Log::info( 'Shopify fulfillment creation GraphQL response.',
            [
                'shopify_fulfillment_order_id' => $fulfillmentOrderId,
                'response' => $data,
            ]
        );

        $result = $data['fulfillmentCreate'] ?? null;

        if (! $result) {
            throw new RuntimeException( 'Shopify fulfillmentCreate returned no result.' );
        }

        if (! empty($result['userErrors'])) {
            Log::error( 'Shopify fulfillment creation returned user errors.',
                [
                    'shopify_fulfillment_order_id' => $fulfillmentOrderId,
                    'user_errors' => $result['userErrors'],
                ]
            );

            throw new RuntimeException( 'Shopify fulfillment creation failed: ' .
                json_encode( $result['userErrors'], JSON_PRETTY_PRINT )
            );
        }

        if (empty($result['fulfillment'])) {
            throw new RuntimeException( 'Shopify fulfillmentCreate did not return a fulfillment.' );
        }

        Log::info( 'Shopify fulfillment successfully created.',
            [
                'shopify_fulfillment_order_id' => $fulfillmentOrderId,
                'shopify_fulfillment_id' => $result['fulfillment']['id'] ?? null,
                'fulfillment' => $result['fulfillment'],
            ]
        );

        return $result['fulfillment'];
    }

    /*
    |--------------------------------------------------------------------------
    | Update Shopify Fulfillment Tracking
    |--------------------------------------------------------------------------
    |
    | This method updates an EXISTING Shopify fulfillment.
    |
    | It does NOT create a new fulfillment.
    |
    | $fulfillmentId must be:
    |
    | gid://shopify/Fulfillment/XXXXXXXX
    |
    |--------------------------------------------------------------------------
    */

    public function updateTracking(
    string $fulfillmentId,
    string $trackingNumber,
    ?string $carrier = null,
    ?string $trackingUrl = null,
    ?int $shopifyTokenId = null,
    bool $notifyCustomer = true,
    ?array $trackingInfo = null
): array {

        if (blank($fulfillmentId)) {
            throw new RuntimeException( 'Shopify fulfillment ID is required.' );
        }

        if (blank($trackingNumber)) {
            throw new RuntimeException( 'Tracking number is required.' );
        }

        if (blank($shopifyTokenId)) {
            throw new RuntimeException( 'Shopify token ID is required.'  );
        }

        /*
        |--------------------------------------------------------------------------
        | Build Tracking Information
        |--------------------------------------------------------------------------
        */

        if ($trackingInfo === null) {
            $trackingInfo = [
                'number' =>  $trackingNumber,
            ];

            if (filled($carrier)) {
                $trackingInfo['company'] = $carrier;
            }

            if (filled($trackingUrl)) {
                $trackingInfo['url'] =  $trackingUrl;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Update Existing Shopify Fulfillment
        |--------------------------------------------------------------------------
        */

        $mutation = <<<'GRAPHQL'
                    mutation FulfillmentTrackingInfoUpdate(
                        $fulfillmentId: ID!
                        $trackingInfoInput: FulfillmentTrackingInput!
                        $notifyCustomer: Boolean
                    ) {
                        fulfillmentTrackingInfoUpdate(
                            fulfillmentId: $fulfillmentId
                            trackingInfoInput: $trackingInfoInput
                            notifyCustomer: $notifyCustomer
                        ) {
                            fulfillment {
                                id
                                status
                                trackingInfo {
                                    company
                                    number
                                    url
                                }
                            }

                            userErrors {
                                field
                                message
                            }
                        }
                    }
                    GRAPHQL;

        /*
        |--------------------------------------------------------------------------
        | Variables
        |--------------------------------------------------------------------------
        */

        $variables = [
            'fulfillmentId' => $fulfillmentId,
            'trackingInfoInput' => $trackingInfo,
            'notifyCustomer' => $notifyCustomer,
        ];

        Log::info( 'Sending Shopify fulfillment tracking update.',
            [
                'fulfillment_id' => $fulfillmentId,
                'shopify_token_id' => $shopifyTokenId,
                'tracking_info' =>  $trackingInfo,
                'notify_customer' => $notifyCustomer,
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Execute Shopify GraphQL
        |--------------------------------------------------------------------------
        */

        $data = $this->executeForStore( $shopifyTokenId, $mutation, $variables );

        /*
        |--------------------------------------------------------------------------
        | Log Raw Response
        |--------------------------------------------------------------------------
        */

        Log::info( 'Shopify fulfillment tracking GraphQL response.',
            [
                'fulfillment_id' => $fulfillmentId,
                'response' => $data,
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Validate Response
        |--------------------------------------------------------------------------
        */

        $result = $data['fulfillmentTrackingInfoUpdate'] ?? null;

        if (! $result) {
            throw new RuntimeException( 'Shopify fulfillmentTrackingInfoUpdate returned no result.' );
        }

        /*
        |--------------------------------------------------------------------------
        | Handle Shopify User Errors
        |--------------------------------------------------------------------------
        */

        if (! empty($result['userErrors'])) {
            Log::error( 'Shopify fulfillment tracking update returned user errors.',
                [
                    'fulfillment_id' => $fulfillmentId,

                    'user_errors' => $result['userErrors'],
                ]
            );

            throw new RuntimeException( 'Shopify fulfillment tracking update failed: ' .
                json_encode( $result['userErrors'], JSON_PRETTY_PRINT
                )
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Make Sure Fulfillment Was Returned
        |--------------------------------------------------------------------------
        */

        if (empty($result['fulfillment'])) {
            throw new RuntimeException( 'Shopify fulfillment tracking update did not return a fulfillment.' );
        }

        /*
        |--------------------------------------------------------------------------
        | Log Successful Update
        |--------------------------------------------------------------------------
        */

        Log::info( 'Shopify fulfillment tracking successfully updated.',
            [
                'shopify_fulfillment_id' => $fulfillmentId,
                'tracking_number' => $trackingNumber,
                'carrier' => $carrier,
                'tracking_url' => $trackingUrl,
                'fulfillment' => $result['fulfillment'],
            ]
        );

        return $result['fulfillment'];
    }



/**
 * Map Shopify shipping titles to Fullscript supported methods.
 */
    private function mapShippingMethod(?string $shippingTitle): string
    {
        $title = strtolower(trim($shippingTitle ?? ''));

        // Overnight shipping
        if (
            str_contains($title, 'overnight') ||
            str_contains($title, '1 business day')
        ) {
            return 'Overnight';
        }

        // Three-day shipping
        if (str_contains($title, 'three day')) {
            return 'Three day';
        }

        // Priority shipping
        if (
            str_contains($title, 'priority') ||
            str_contains($title, '2 business days')
        ) {
            return 'Priority';
        }

        // Default for Standard, Complimentary, Free Shipping, etc.
        return 'Standard';
    }



/**
 * Save Fullscript Order ID to Shopify order metafield.
 */
    public function updateFullscriptOrderMetafield(
        string $shopifyOrderId,
        string $fullscriptOrderId,
        int $shopifyTokenId
    ): array {

        if (blank($shopifyOrderId) || blank($fullscriptOrderId)) {
            throw new RuntimeException(
                'Shopify Order ID or Fullscript Order ID is missing.'
            );
        }

        $mutation = <<<'GRAPHQL'
            mutation SetFullscriptOrderId(
                $metafields: [MetafieldsSetInput!]!
            ) {
                metafieldsSet(metafields: $metafields) {
                    metafields {
                        id
                        namespace
                        key
                        value
                    }
                    userErrors {
                        field
                        message
                    }
                }
            }
            GRAPHQL;

        $variables = [
            'metafields' => [
                [
                    'ownerId' => $shopifyOrderId,
                    'namespace' => 'custom',
                    'key' => 'fullscript_order_id',
                    'type' => 'single_line_text_field',
                    'value' => $fullscriptOrderId,
                ],
            ],
        ];

        Log::info('Updating Shopify order with Fullscript Order ID.', [
            'shopify_order_id' => $shopifyOrderId,
            'fullscript_order_id' => $fullscriptOrderId,
        ]);

        $data = $this->executeForStore(
            $shopifyTokenId,
            $mutation,
            $variables
        );

        $result = $data['metafieldsSet'] ?? null;

        if (!$result) {
            throw new RuntimeException(
                'Shopify metafieldsSet returned no result.'
            );
        }

        if (!empty($result['userErrors'])) {
            Log::error('Failed to update Shopify Fullscript Order ID metafield.', [
                'shopify_order_id' => $shopifyOrderId,
                'user_errors' => $result['userErrors'],
            ]);

            throw new RuntimeException(
                'Shopify metafield update failed: ' .
                json_encode($result['userErrors'])
            );
        }

        Log::info('Shopify Fullscript Order ID metafield updated successfully.', [
            'shopify_order_id' => $shopifyOrderId,
            'fullscript_order_id' => $fullscriptOrderId,
        ]);

        return $result;
    }

}