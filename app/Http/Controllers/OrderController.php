<?php

namespace App\Http\Controllers;

use App\Models\FulfillmentOrder;
use App\Models\FulfillmentShipment;
use App\Models\ShopifyToken;
use App\Services\Fulfillment\ShipmentSyncService;
use App\Services\Shopify\ShopifyFulfillmentService;
use App\Services\Shopify\ShopifyGraphQLService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

class OrderController extends Controller
{
    public function __construct(
        protected ShopifyGraphQLService $shopify,
        protected ShopifyFulfillmentService $fulfillmentService,
        protected ShipmentSyncService $shipments
    ) {
    }

    /**
     * Display FSWarehouse orders.
     *
     * Only orders assigned to the registered FSWarehouse location
     * are displayed.
     */
    public function index(Request $request)
    {
        $shopifyToken = $this->getShopifyToken();

        $locationId = $shopifyToken->fulfillment_location_id;

        if (blank($locationId)) {
            return view('orders.index', [
                'orders' => [],
                'pageInfo' => [
                    'hasNextPage' => false,
                    'hasPreviousPage' => false,
                    'startCursor' => null,
                    'endCursor' => null,
                ],
                'nextUrl' => null,
                'previousUrl' => null,
                'search' => $request->query('search'),
                'error' => 'FSWarehouse fulfillment location is not configured.',
            ]);
        }

        $search = trim((string) $request->query('search', ''));

        /*
         * Search by order ID/order number.
         */
        if ($search !== '') {
            return $this->searchOrder(
                $shopifyToken,
                $locationId,
                $search
            );
        }

        try {
            $after = $request->query('after');
            $before = $request->query('before');

            /*
             * Shopify connection pagination:
             *
             * Next:
             *   first = 100
             *   after = endCursor
             *
             * Previous:
             *   last = 100
             *   before = startCursor
             */
            if ($before) {
                $first = null;
                $last = 100;
                $afterCursor = null;
                $beforeCursor = $before;
            } else {
                $first = 100;
                $last = null;
                $afterCursor = $after;
                $beforeCursor = null;
            }

            $query = <<<'GRAPHQL'
query GetAssignedFulfillmentOrders(
    $first: Int
    $last: Int
    $after: String
    $before: String
    $locationIds: [ID!]
) {
    assignedFulfillmentOrders(
        first: $first
        last: $last
        after: $after
        before: $before
        locationIds: $locationIds
        sortKey: UPDATED_AT
        reverse: true
    ) {
        nodes {
            id
            status
            requestStatus
            createdAt
            updatedAt

            assignedLocation {
                location {
                    id
                    name
                }
            }

            fulfillments(first: 10) {
                nodes {
                    id
                    status
                    createdAt

                    trackingInfo {
                        company
                        number
                        url
                    }
                }
            }

            order {
                id
                name
                createdAt
                displayFinancialStatus
                displayFulfillmentStatus

                totalPriceSet {
                    shopMoney {
                        amount
                        currencyCode
                    }
                }

                customer {
                    firstName
                    lastName
                    email
                }
            }
        }

        pageInfo {
            hasNextPage
            hasPreviousPage
            startCursor
            endCursor
        }
    }
}
GRAPHQL;

            $data = $this->executeForStore(
                $shopifyToken,
                $query,
                [
                    'first' => $first,
                    'last' => $last,
                    'after' => $afterCursor,
                    'before' => $beforeCursor,
                    'locationIds' => [$locationId],
                ]
            );

            $connection = $data['assignedFulfillmentOrders'] ?? [];

            $orders = [];

            foreach (($connection['nodes'] ?? []) as $fulfillmentOrder) {
                $order = $fulfillmentOrder['order'] ?? null;

                if (!$order) {
                    continue;
                }

                /*
                 * Since assignedFulfillmentOrders is already filtered by
                 * locationIds, these orders belong to FSWarehouse.
                 */
                $order['fsFulfillmentOrder'] = $fulfillmentOrder;

                /*
                 * Attach actual Shopify fulfillments belonging to
                 * this FSWarehouse fulfillment order.
                 *
                 * The Blade view expects:
                 *
                 * $order['fulfillments']
                 */
                $order['fulfillments'] =
                    $fulfillmentOrder['fulfillments']['nodes'] ?? [];

                $orders[] = $order;
            }

            $pageInfo = $connection['pageInfo'] ?? [
                'hasNextPage' => false,
                'hasPreviousPage' => false,
                'startCursor' => null,
                'endCursor' => null,
            ];

            $nextUrl = null;
            $previousUrl = null;

            if (
                !empty($pageInfo['hasNextPage']) &&
                !empty($pageInfo['endCursor'])
            ) {
                $nextUrl = route('orders.index', [
                    'after' => $pageInfo['endCursor'],
                ]);
            }

            if (
                !empty($pageInfo['hasPreviousPage']) &&
                !empty($pageInfo['startCursor'])
            ) {
                $previousUrl = route('orders.index', [
                    'before' => $pageInfo['startCursor'],
                ]);
            }

            return view('orders.index', [
                'orders' => $orders,
                'pageInfo' => $pageInfo,
                'nextUrl' => $nextUrl,
                'previousUrl' => $previousUrl,
                'search' => $search,
                'error' => null,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return view('orders.index', [
                'orders' => [],
                'pageInfo' => [
                    'hasNextPage' => false,
                    'hasPreviousPage' => false,
                    'startCursor' => null,
                    'endCursor' => null,
                ],
                'nextUrl' => null,
                'previousUrl' => null,
                'search' => $search,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Search for an order by its customer-facing Shopify order number.
     *
     * Examples:
     *   1039
     *   #1039
     *   Order #1039
     */
    protected function searchOrder(
        ShopifyToken $shopifyToken,
        string $locationId,
        string $search
    ) {
        $orderNumber = preg_replace('/[^0-9]/', '', $search);

        $emptyPageInfo = [
            'hasNextPage' => false,
            'hasPreviousPage' => false,
            'startCursor' => null,
            'endCursor' => null,
        ];

        if (blank($orderNumber)) {
            return view('orders.index', [
                'orders' => [],
                'pageInfo' => $emptyPageInfo,
                'nextUrl' => null,
                'previousUrl' => null,
                'search' => $search,
                'error' => 'Please enter a valid Shopify order number, such as #1039.',
            ]);
        }

        try {
            /*
             * STEP 1: Find the order by its customer-facing name.
             * Keep this query small; do not load fulfillment data here.
             */
            $searchQuery = <<<'GRAPHQL'
query SearchOrderByName($searchQuery: String!) {
    orders(first: 10, query: $searchQuery) {
        nodes {
            id
            name
            createdAt
            displayFinancialStatus
            displayFulfillmentStatus

            totalPriceSet {
                shopMoney {
                    amount
                    currencyCode
                }
            }

            customer {
                firstName
                lastName
                email
            }
        }
    }
}
GRAPHQL;

            $searchData = $this->executeForStore(
                $shopifyToken,
                $searchQuery,
                [
                    'searchQuery' => 'name:' . $orderNumber,
                ]
            );

            $order = collect($searchData['orders']['nodes'] ?? [])
                ->first(
                    fn ($item) =>
                        ltrim((string) ($item['name'] ?? ''), '#') === $orderNumber
                );

            if (!$order) {
                return view('orders.index', [
                    'orders' => [],
                    'pageInfo' => $emptyPageInfo,
                    'nextUrl' => null,
                    'previousUrl' => null,
                    'search' => $search,
                    'error' => "Shopify order #{$orderNumber} was not found.",
                ]);
            }

            /*
             * STEP 2: Retrieve fulfillment orders without their line items
             * or shipment details, then keep only FSWarehouse assignments.
             */
            $fulfillmentOrdersQuery = <<<'GRAPHQL'
query GetOrderFulfillmentOrders($id: ID!) {
    order(id: $id) {
        id

        fulfillmentOrders(first: 10) {
            nodes {
                id
                status
                requestStatus
                createdAt
                updatedAt

                assignedLocation {
                    location {
                        id
                        name
                    }
                }
            }
        }
    }
}
GRAPHQL;

            $fulfillmentOrdersData = $this->executeForStore(
                $shopifyToken,
                $fulfillmentOrdersQuery,
                [
                    'id' => $order['id'],
                ]
            );

            $shopifyFulfillmentOrders =
                $fulfillmentOrdersData['order']['fulfillmentOrders']['nodes'] ?? [];

            $fsFulfillmentOrders = collect($shopifyFulfillmentOrders)
                ->filter(
                    fn ($fulfillmentOrder) =>
                        ($fulfillmentOrder['assignedLocation']['location']['id'] ?? null)
                        === $locationId
                )
                ->values()
                ->all();

            if (empty($fsFulfillmentOrders)) {
                return view('orders.index', [
                    'orders' => [],
                    'pageInfo' => $emptyPageInfo,
                    'nextUrl' => null,
                    'previousUrl' => null,
                    'search' => $search,
                    'error' => "Order #{$orderNumber} exists in Shopify, but is not assigned to FSWarehouse.",
                ]);
            }

            /*
             * STEP 3: Load line items and shipment tracking separately
             * for each matching FSWarehouse fulfillment order.
             */
            $detailsQuery = <<<'GRAPHQL'
query GetFulfillmentOrderDetails($id: ID!) {
    fulfillmentOrder(id: $id) {
        id
        status
        requestStatus
        createdAt
        updatedAt

        assignedLocation {
            location {
                id
                name
            }
        }

        lineItems(first: 100) {
            nodes {
                id
                totalQuantity
                remainingQuantity

                lineItem {
                    id
                    name
                    sku
                    quantity
                }
            }
        }

        fulfillments(first: 50) {
            nodes {
                id
                status
                createdAt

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

            $order['fsFulfillmentOrders'] = [];
            $order['fulfillments'] = [];

            foreach ($fsFulfillmentOrders as $fulfillmentOrder) {
                $detailsData = $this->executeForStore(
                    $shopifyToken,
                    $detailsQuery,
                    [
                        'id' => $fulfillmentOrder['id'],
                    ]
                );

                $details = $detailsData['fulfillmentOrder'] ?? null;

                if (!$details) {
                    throw new RuntimeException(
                        'Unable to retrieve fulfillment order details: '
                        . $fulfillmentOrder['id']
                    );
                }

                $order['fsFulfillmentOrders'][] = $details;

                foreach (($details['fulfillments']['nodes'] ?? []) as $fulfillment) {
                    $order['fulfillments'][] = $fulfillment;
                }
            }

            return view('orders.index', [
                'orders' => [$order],
                'pageInfo' => $emptyPageInfo,
                'nextUrl' => null,
                'previousUrl' => null,
                'search' => $search,
                'error' => null,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return view('orders.index', [
                'orders' => [],
                'pageInfo' => $emptyPageInfo,
                'nextUrl' => null,
                'previousUrl' => null,
                'search' => $search,
                'error' => 'Unable to search Shopify orders: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * Display a single order.
     *
     * Only FSWarehouse fulfillment orders, line items and fulfillments
     * are displayed.
     */
    public function show(int $orderId)
    {
        /*
         * Always initialize $error so the Blade view can safely use it.
         */
        $error = null;

        $shopifyToken = $this->getShopifyToken();

        $locationId = $shopifyToken->fulfillment_location_id;

        if (blank($locationId)) {
            $error = 'FSWarehouse fulfillment location is not configured.';

            return view('orders.show', [
                'order' => null,
                'error' => $error,
            ]);
        }

        $shopifyOrderId = 'gid://shopify/Order/' . $orderId;

        try {
            $query = <<<'GRAPHQL'

query GetFswWarehouseOrder($id: ID!) {
    order(id: $id) {
        id
        name
        createdAt
        displayFinancialStatus
        displayFulfillmentStatus

        totalPriceSet {
            shopMoney {
                amount
                currencyCode
            }
        }

        customer {
            firstName
            lastName
            email
        }

        fulfillmentOrders(first: 100) {
            nodes {
                id
                status
                requestStatus
                createdAt
                updatedAt

                assignedLocation {
                    location {
                        id
                        name
                    }
                }

                lineItems(first: 100) {
                    nodes {
                        id
                        totalQuantity
                        remainingQuantity

                        lineItem {
                            id
                            name
                            sku
                            quantity
                        }
                    }
                }

                fulfillments(first: 10) {
                    nodes {
                        id
                        status
                        createdAt

                        trackingInfo {
                            company
                            number
                            url
                        }
                    }
                }
            }
        }
    }
}

GRAPHQL;

            $data = $this->executeForStore(
                $shopifyToken,
                $query,
                [
                    'id' => $shopifyOrderId,
                ]
            );

            $order = $data['order'] ?? null;

            if (!$order) {
                return view('orders.show', [
                    'order' => null,
                    'error' => "Shopify order #{$orderId} was not found.",
                ]);
            }

            $matchingFulfillmentOrders = [];

            foreach (
                ($order['fulfillmentOrders']['nodes'] ?? [])
                as $fulfillmentOrder
            ) {
                $assignedLocationId =
                    $fulfillmentOrder['assignedLocation']['location']['id']
                    ?? null;

                if ($assignedLocationId === $locationId) {
                    $matchingFulfillmentOrders[] = $fulfillmentOrder;
                }
            }

            if (empty($matchingFulfillmentOrders)) {
                return view('orders.show', [
                    'order' => null,
                    'error' =>
                        "Order #{$orderId} was not found in FSWarehouse.",
                ]);
            }

            /*
             * Attach only FSWarehouse fulfillment orders.
             */
            $order['fsFulfillmentOrders'] =
                $matchingFulfillmentOrders;

            /*
             * Collect only FSWarehouse line items.
             */
            $fsLineItems = [];

            foreach ($matchingFulfillmentOrders as $fulfillmentOrder) {
                foreach (
                    ($fulfillmentOrder['lineItems']['nodes'] ?? [])
                    as $lineItem
                ) {
                    $fsLineItems[] = $lineItem;
                }
            }

            /*
             * Collect only actual FSWarehouse fulfillments.
             */
            $fsFulfillments = [];

            foreach ($matchingFulfillmentOrders as $fulfillmentOrder) {
                foreach (
                    ($fulfillmentOrder['fulfillments']['nodes'] ?? [])
                    as $fulfillment
                ) {
                    $fsFulfillments[] = $fulfillment;
                }
            }

            $order['fsLineItems'] = $fsLineItems;
            $order['fsFulfillments'] = $fsFulfillments;


            /*
            |--------------------------------------------------------------------------
            | Attach Fullscript line-item statuses
            |--------------------------------------------------------------------------
            */

            $shopifyFulfillmentOrderIds = collect($matchingFulfillmentOrders)
                ->pluck('id')
                ->filter()
                ->values()
                ->all();

            $localFulfillmentOrders = \App\Models\FulfillmentOrder::whereIn(
                'shopify_fulfillment_order_id',
                $shopifyFulfillmentOrderIds
            )->get()
                ->keyBy('shopify_fulfillment_order_id');

            foreach ($matchingFulfillmentOrders as &$fulfillmentOrder) {

                $localFulfillmentOrder = $localFulfillmentOrders->get(
                    $fulfillmentOrder['id']
                );

                $fullscriptLineItems = data_get(
                    $localFulfillmentOrder?->fullscript_response,
                    'order_details.line_items',
                    []
                );

                $fulfillmentOrder['fullscriptLineItemsBySku'] = collect(
                    $fullscriptLineItems
                )->keyBy('sku')->all();
            }

            unset($fulfillmentOrder);
            // IMPORTANT: Reassign enriched fulfillment orders to the view data.

            $order['fsFulfillmentOrders'] = $matchingFulfillmentOrders;


            return view('orders.show', [
                'order' => $order,
                'error' => null,
            ]);
        } catch (\Throwable $e) {
            report($e);

            $error = $e->getMessage();

            return view('orders.show', [
                'order' => null,
                'error' => $error,
            ]);
        }
    }

    /**
     * Update tracking information on an existing Shopify fulfillment.
     */
    public function updateTracking(
        Request $request,
        int $orderId,
        int $fulfillmentId
    ) {
        $shopifyToken = $this->getShopifyToken();

        $validated = $request->validate([
            'tracking_number' => [
                'required',
                'string',
                'max:255',
            ],

            'carrier' => [
                'required',
                'string',
                Rule::in(config('shopify.tracking_carriers', [])),
            ],

            'tracking_url' => [
                'nullable',
                'url',
                'max:2048',
            ],
        ]);

        $fulfillmentGid =
            'gid://shopify/Fulfillment/' . $fulfillmentId;

        try {
            /*
             * Security / ownership check:
             *
             * Make sure the fulfillment actually belongs to an
             * FSWarehouse fulfillment order.
             */
            $this->ensureFulfillmentBelongsToFswWarehouse(
                $shopifyToken,
                $fulfillmentGid,
                $orderId
            );

            $this->fulfillmentService->updateTracking(
                fulfillmentId: $fulfillmentGid,
                trackingNumber: $validated['tracking_number'],
                carrier: $validated['carrier'],
                trackingUrl: $validated['tracking_url'] ?? null,
                shopifyTokenId: $shopifyToken->id,
                notifyCustomer: false
            );

            // Keep the correction and the previous tracking on this package only.
            $shipment = FulfillmentShipment::firstWhere('shopify_fulfillment_id', $fulfillmentGid);

            if ($shipment) {
                $shipment->changeTracking([
                    'carrier' => $validated['carrier'],
                    'numbers' => [$validated['tracking_number']],
                    'urls' => [$validated['tracking_url'] ?? null],
                ], 'staff');
                $shipment->tracking_synced_at = now();
                $shipment->save();
            }

            return redirect()
                ->route('orders.show', [
                    'orderId' => $orderId,
                ])
                ->with(
                    'success',
                    'Tracking information updated successfully.'
                );
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('orders.show', [
                    'orderId' => $orderId,
                ])
                ->withInput()
                ->with(
                    'error',
                    'Unable to update tracking information: ' .
                    $e->getMessage()
                );
        }
    }
    
    
    /**
     * Verify that a fulfillment order belongs to the requested
     * Shopify order and is assigned to FSWarehouse.
     */
    protected function ensureFulfillmentOrderBelongsToFswWarehouseAndOrder(
        ShopifyToken $shopifyToken,
        string $fulfillmentOrderId,
        int $orderId
    ): void {
        $locationId = $shopifyToken->fulfillment_location_id;

        if (blank($locationId)) {
            throw new RuntimeException(
                'FSWarehouse fulfillment location is not configured.'
            );
        }

        $query = <<<'GRAPHQL'
    query VerifyFswFulfillmentOrder($id: ID!) {
        fulfillmentOrder(id: $id) {
            id
            assignedLocation {
                location {
                    id
                }
            }
            order {
                id
            }
        }
    }
    GRAPHQL;

        $data = $this->executeForStore(
            $shopifyToken,
            $query,
            ['id' => $fulfillmentOrderId]
        );

        $fulfillmentOrder = $data['fulfillmentOrder'] ?? null;

        if (!$fulfillmentOrder) {
            throw new RuntimeException(
                'Shopify fulfillment order was not found.'
            );
        }

        $expectedOrderId = 'gid://shopify/Order/' . $orderId;

        if (
            ($fulfillmentOrder['order']['id'] ?? null)
            !== $expectedOrderId
        ) {
            throw new RuntimeException(
                'This fulfillment order does not belong to the requested Shopify order.'
            );
        }

        $assignedLocationId =
            $fulfillmentOrder['assignedLocation']['location']['id'] ?? null;

        if ($assignedLocationId !== $locationId) {
            throw new RuntimeException(
                'This fulfillment order is not assigned to FSWarehouse.'
            );
        }
    }


    /**
     * Make sure a Shopify fulfillment belongs to the requested order
     * and to FSWarehouse.
     *
     * The fulfillment is read directly, because assignedFulfillmentOrders
     * does not return completed fulfillment orders.
     */
    protected function ensureFulfillmentBelongsToFswWarehouse(
        ShopifyToken $shopifyToken,
        string $fulfillmentGid,
        int $orderId
    ): void {
        $locationId = $shopifyToken->fulfillment_location_id;

        if (blank($locationId)) {
            throw new RuntimeException(
                'FSWarehouse fulfillment location is not configured.'
            );
        }

        $query = <<<'GRAPHQL'
query VerifyFswFulfillment($id: ID!) {
    fulfillment(id: $id) {
        id
        order {
            id
        }
        fulfillmentOrders(first: 10) {
            nodes {
                assignedLocation {
                    location {
                        id
                    }
                }
            }
        }
    }
}
GRAPHQL;

        $data = $this->executeForStore(
            $shopifyToken,
            $query,
            ['id' => $fulfillmentGid]
        );

        $fulfillment = $data['fulfillment'] ?? null;

        $locationIds = collect($fulfillment['fulfillmentOrders']['nodes'] ?? [])
            ->pluck('assignedLocation.location.id');

        if (
            ($fulfillment['order']['id'] ?? null) !== 'gid://shopify/Order/' . $orderId
            || ! $locationIds->contains($locationId)
        ) {
            throw new RuntimeException(
                'This fulfillment does not belong to FSWarehouse.'
            );
        }
    }

    /**
     * Create a separate Shopify fulfillment for a new package
     * and attach that package's tracking information.
     */
    public function createShipment(Request $request, int $orderId)
    {
        $shopifyToken = $this->getShopifyToken();

        \Illuminate\Support\Facades\Log::info(
            'Shipment creation request identifiers',
            [
                'route_order_id' => $orderId,
                'fulfillment_order_id' => $request->input('fulfillment_order_id'),
            ]
        );

        $validated = $request->validate([
            'fulfillment_order_id' => [
                'required',
                'string',
                'max:255',
            ],
            'line_items' => [
                'required',
                'array',
                'min:1',
            ],
            'line_items.*.id' => [
                'required',
                'string',
                'max:255',
            ],
            'line_items.*.quantity' => [
                'required',
                'integer',
                'min:0',
            ],
            'tracking_number' => [
                'required',
                'string',
                'max:255',
            ],
            'carrier' => [
                'required',
                'string',
                Rule::in(config('shopify.tracking_carriers', [])),
            ],
            'tracking_url' => [
                'nullable',
                'url',
                'max:2048',
            ],
        ]);

        try {
            $fulfillmentOrderId = $validated['fulfillment_order_id'];

            // Verify this fulfillment order belongs to this order
            // and is assigned to the configured FSWarehouse location.
            $this->ensureFulfillmentOrderBelongsToFswWarehouseAndOrder(
                $shopifyToken,
                $fulfillmentOrderId,
                $orderId
            );

            // Retrieve the latest available line item quantities.
            $availableItems = $this->fulfillmentService
                ->getFulfillmentOrderLineItems(
                    $fulfillmentOrderId,
                    $shopifyToken->id
                );

            $availableById = collect($availableItems)->keyBy('id');

            $requestedItems = collect($validated['line_items'])
                ->filter(fn ($item) => (int) $item['quantity'] > 0)
                ->values();

            if ($requestedItems->isEmpty()) {
                throw new RuntimeException(
                    'Please enter a quantity for at least one product.'
                );
            }

            // Do not allow the same Shopify line item to be submitted twice.
            if (
                $requestedItems->pluck('id')->unique()->count()
                !== $requestedItems->count()
            ) {
                throw new RuntimeException(
                    'A product line was selected more than once.'
                );
            }

            $fulfillmentLineItems = [];

            foreach ($requestedItems as $requestedItem) {
                $lineItem = $availableById->get($requestedItem['id']);

                if (!$lineItem) {
                    throw new RuntimeException(
                        'A selected product does not belong to this fulfillment order.'
                    );
                }

                $quantity = (int) $requestedItem['quantity'];
                $remainingQuantity = (int) $lineItem['remaining_quantity'];

                if ($remainingQuantity <= 0) {
                    throw new RuntimeException(
                        'SKU ' . ($lineItem['sku'] ?? 'Unknown')
                        . ' has no remaining quantity to fulfill.'
                    );
                }

                if ($quantity > $remainingQuantity) {
                    throw new RuntimeException(
                        'Requested quantity for SKU '
                        . ($lineItem['sku'] ?? 'Unknown')
                        . ' exceeds the remaining quantity of '
                        . $remainingQuantity . '.'
                    );
                }

                $fulfillmentLineItems[] = [
                    'id' => $lineItem['id'],
                    'quantity' => $quantity,
                ];
            }

            // Create a NEW Shopify fulfillment for this package, with its
            // tracking in the same request. No customer notification is sent.
            $trackingInfo = array_filter([
                'number' => $validated['tracking_number'],
                'company' => $validated['carrier'],
                'url' => $validated['tracking_url'] ?? null,
            ]);

            $localOrder = FulfillmentOrder::firstWhere(
                'shopify_fulfillment_order_id',
                $fulfillmentOrderId
            );

            $fulfillment = null;

            $create = function () use (
                &$fulfillment,
                $fulfillmentOrderId,
                $fulfillmentLineItems,
                $shopifyToken,
                $trackingInfo
            ) {
                $fulfillment = $this->fulfillmentService->createFulfillment(
                    fulfillmentOrderId: $fulfillmentOrderId,
                    lineItems: $fulfillmentLineItems,
                    notifyCustomer: false,
                    shopifyTokenId: $shopifyToken->id,
                    trackingInfo: $trackingInfo
                );
            };

            if (! $localOrder) {
                $create();
            } elseif (! $this->shipments->withLock($localOrder, $create)) {
                throw new RuntimeException(
                    'This order is being updated automatically. Please try again in a minute.'
                );
            } else {
                try {
                    $this->shipments->recordManual(
                        $localOrder,
                        $fulfillment['id'],
                        $requestedItems->map(fn ($item) => [
                            'sku' => $availableById->get($item['id'])['sku'],
                            'quantity' => (int) $item['quantity'],
                        ])->all(),
                        [
                            'carrier' => $validated['carrier'],
                            'numbers' => [$validated['tracking_number']],
                            'urls' => [$validated['tracking_url'] ?? null],
                        ]
                    );
                } catch (\Throwable $recordException) {
                    // Shopify is already correct; do not suggest creating it again.
                    report($recordException);
                }
            }

            $newFulfillmentId = $fulfillment['id'] ?? null;

            \Illuminate\Support\Facades\Log::info(
                'Shipment creation redirect identifier',
                [
                    'redirect_order_id' => $orderId,
                    'new_fulfillment_id' => $newFulfillmentId,
                ]
            );
            return redirect()
                ->route('orders.show', ['orderId' => $orderId])
                ->with(
                    'success',
                    'New shipment created and tracking information saved successfully.'
                );

        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('orders.show', ['orderId' => $orderId])
                ->withInput()
                ->with(
                    'error',
                    'Unable to create shipment: ' . $e->getMessage()
                );
        }
    }


    /**
     * Get the configured Shopify token.
     */
    protected function getShopifyToken(): ShopifyToken
    {
        $token = ShopifyToken::query()->first();

        if (!$token) {
            throw new RuntimeException(
                'Shopify connection was not found.'
            );
        }

        if (blank($token->shop_domain)) {
            throw new RuntimeException(
                'Shopify store domain is missing.'
            );
        }

        if (blank($token->access_token)) {
            throw new RuntimeException(
                'Shopify access token is missing.'
            );
        }

        return $token;
    }

    /**
     * Execute a Shopify GraphQL query using the existing
     * ShopifyGraphQLService.
     */
    protected function executeForStore(
        ShopifyToken $shopifyToken,
        string $query,
        array $variables = []
    ): array {
        return $this->shopify->executeWithCredentials(
            $shopifyToken->shop_domain,
            $shopifyToken->access_token,
            $query,
            $variables
        );
    }
    
}