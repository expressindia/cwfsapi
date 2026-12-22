<?php

namespace App\Services\Fullscript;

use App\Exceptions\SubmissionUncertainException;
use App\Services\FullscriptTokenService;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class FullscriptFulfillmentService
{
    public function __construct(
        protected FullscriptTokenService $tokenService
    ) {
    }

    /**
     * Create a Fullscript order.
     *
     * Throws SubmissionUncertainException when Fullscript may have created the
     * order. Any other exception means that no order was created.
     */
    public function createOrder(
        array $orderData,
        string $idempotencyKey
    ): array {

        $baseUrl = rtrim(
            config('fullscript.api_base_url'),
            '/'
        );

        if (blank($baseUrl)) {
            throw new RuntimeException(
                'FULLSCRIPT_API_BASE_URL is not configured.'
            );
        }

        if (
            blank(
                $orderData['shipping_method']
                ?? null
            )
        ) {
            throw new RuntimeException(
                'Fullscript shipping method is missing.'
            );
        }

        if (
            empty(
                $orderData['line_items']
                ?? []
            )
        ) {
            throw new RuntimeException(
                'No line items available for Fullscript.'
            );
        }

        $address =
            $orderData['shipping_address']
            ?? [];

        if (empty($address)) {
            throw new RuntimeException(
                'Shipping address is missing.'
            );
        }

        if (
            blank(
                $address['phone']
                ?? null
            )
        ) {
            throw new RuntimeException(
                'Customer phone number is required by Fullscript.'
            );
        }

        $lineItems = [];

        foreach (
            $orderData['line_items']
            as $item
        ) {

            $sku =
                $item['sku']
                ?? null;

            $quantity =
                (int) (
                    $item['quantity']
                    ?? 0
                );

            if (blank($sku)) {
                throw new RuntimeException(
                    'Line item SKU is missing.'
                );
            }

            if ($quantity <= 0) {
                throw new RuntimeException(
                    'Invalid quantity for SKU: ' . $sku
                );
            }

            $lineItems[] = [

                'sku' => (string) $sku,

                'quantity' => (string) $quantity,

            ];
        }

        $payload = [

            'shipping_method' =>
                (string) $orderData['shipping_method'],

            'line_items' =>
                $lineItems,

            'shipping_address' => [

                'firstname' =>
                    (string) (
                        $address['firstname']
                        ?? ''
                    ),

                'lastname' =>
                    (string) (
                        $address['lastname']
                        ?? ''
                    ),

                'address1' =>
                    (string) (
                        $address['address1']
                        ?? ''
                    ),

                'address2' =>
                    (string) (
                        $address['address2']
                        ?? ''
                    ),

                'city' =>
                    (string) (
                        $address['city']
                        ?? ''
                    ),

                'state' =>
                    (string) (
                        $address['state']
                        ?? ''
                    ),

                'zipcode' =>
                    (string) (
                        $address['zipcode']
                        ?? ''
                    ),

                'country' =>
                    (string) (
                        $address['country']
                        ?? ''
                    ),

                'phone' =>
                    (string) $address['phone'],

            ],
        ];

        /*
        |--------------------------------------------------------------------------
        | IMPORTANT
        |--------------------------------------------------------------------------
        | Reuse the existing FullscriptTokenService.
        |--------------------------------------------------------------------------
        */

        $accessToken =
            $this->tokenService
                ->freshAccessToken();

        try {
            $response = Http::withToken(
                    $accessToken
                )
                ->acceptJson()
                ->asJson()
                ->timeout(60)
                ->withHeaders([

                    'Idempotency-Key' =>
                        $idempotencyKey,

                ])
                ->post(
                    $baseUrl .
                    '/fulfillment/orders',
                    $payload
                );
        } catch (Throwable $exception) {
            if ($this->neverConnected($exception)) {
                throw new RuntimeException(
                    'Unable to connect to Fullscript: ' . $exception->getMessage(),
                    0,
                    $exception
                );
            }

            throw new SubmissionUncertainException(
                'No response from Fullscript: ' . $exception->getMessage(),
                0,
                $exception
            );
        }

        /* if ($response->failed()) {

             throw new RuntimeException(
                 $this->responseMessage(
                     $response
                 )
             );
         } */


        if ($response->failed()) {

            Log::error('Fullscript order creation failed.', [
                'http_status' => $response->status(),
                'response_body' => $response->body(),
                'response_json' => $response->json(),
                'idempotency_key' => $idempotencyKey,
                'line_items' => $lineItems,
                'shipping_method' => $payload['shipping_method'],
            ]);

            // Fullscript refused the order, except for server errors, timeouts
            // and conflicts: those can occur after the order was created.
            if ($response->serverError() || in_array($response->status(), [408, 409, 425], true)) {
                throw new SubmissionUncertainException(
                    $this->responseMessage($response)
                );
            }

            throw new RuntimeException(
                $this->responseMessage($response)
            );
        }


        return [

            'http_code' =>
                $response->status(),

            'request' =>
                $payload,

            'response' =>
                $response->json(),

        ];
    }


    /**
     * Retrieve an existing Fullscript fulfillment order.
     */
    public function retrieveOrder(string $orderId): array
    {
        $baseUrl = rtrim(
            config('fullscript.api_base_url'),
            '/'
        );

        if (blank($baseUrl)) {
            throw new RuntimeException(
                'FULLSCRIPT_API_BASE_URL is not configured.'
            );
        }

        $accessToken = $this->tokenService->freshAccessToken();

        $response = Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(60)
            ->get(
                $baseUrl . '/fulfillment/orders/' . urlencode($orderId)
            );

        if ($response->failed()) {
            throw new RuntimeException(
                'Fullscript order retrieval failed (HTTP ' .
                $response->status() . '): ' .
                (
                    $response->json('message')
                    ?? $response->body()
                )
            );
        }

        $result = $response->json();

        Log::info('Fullscript existing order details retrieved.', [
            'fullscript_order_id' => $orderId,
            'response' => $result,
        ]);

        return $result;
    }

    /**
     * Whether the request failed before anything could be sent.
     */
    protected function neverConnected(Throwable $exception): bool
    {
        // 6: the host was not found. 7: the connection was refused.
        // Timeouts are different: the request may have arrived.
        return $exception instanceof ConnectionException
            && $exception->getPrevious() instanceof ConnectException
            && preg_match('/^cURL error [67]:/', $exception->getMessage()) === 1;
    }

    protected function responseMessage( Response $response ): string {
        return
            'Fullscript fulfillment request failed (HTTP ' .
            $response->status() .
            '): ' .
            (
                $response->json('message')
                ??
                $response->json('error')
                ??
                $response->body()
            );
    }
}