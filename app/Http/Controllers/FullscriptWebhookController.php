<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessFullscriptEvent;
use App\Models\WebhookEvent;
use App\Support\Webhook\FullscriptWebhookVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class FullscriptWebhookController extends Controller
{
    private const SHIPMENT_EVENTS = [
        'fulfillment.shipment.shipped',
        'fulfillment.shipment.delivered',
    ];

    /**
     * Handle Fullscript webhook events.
     */
    public function handle(Request $request)
    {
        $rawBody = $request->getContent();
        $signature = $request->header('Fullscript-Signature');

        Log::info('Fullscript webhook received.', [
            'method' => $request->method(),
            'url' => $request->fullUrl(),
            'signature_present' => ! empty($signature),
            'body_length' => strlen($rawBody),
        ]);

        /*
        |--------------------------------------------------------------------------
        | Challenge / verification request
        |--------------------------------------------------------------------------
        |
        | Fullscript may send an empty-body request while registering/verifying
        | the webhook endpoint.
        |
        */

        if (empty($rawBody)) {
            $challengeToken = config('fullscript.webhook.challenge_token');

            Log::info('Fullscript webhook challenge request received.');

            return response()->json([
                'challenge' => $challengeToken,
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Verify webhook signature
        |--------------------------------------------------------------------------
        */

        try {
            $verifier = new FullscriptWebhookVerifier;

            $isValid = $verifier->verify(
                $rawBody,
                $signature
            );
        } catch (Throwable $e) {
            Log::error('Fullscript webhook signature verification exception.', [
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Webhook verification failed.',
            ], 401);
        }

        if (! $isValid) {
            Log::warning('Invalid Fullscript webhook signature.');

            return response()->json([
                'message' => 'Invalid signature.',
            ], 401);
        }

        /*
        |--------------------------------------------------------------------------
        | Decode webhook payload
        |--------------------------------------------------------------------------
        */

        $payload = json_decode($rawBody, true);

        if (! is_array($payload)) {
            Log::error('Invalid Fullscript webhook JSON payload.');

            return response()->json([
                'message' => 'Invalid JSON payload.',
            ], 400);
        }

        $event = $payload['event'] ?? $payload['event_payload']['event'] ?? null;

        if (! is_array($event)) {
            Log::warning('Fullscript webhook event is missing.');

            return $this->acknowledge('Event not found.');
        }

        $eventType = $event['type'] ?? null;

        // Every retry of the same event has the same ID.
        $eventId = $event['id'] ?? 'sha256:'.hash('sha256', $rawBody);

        $needsProcessing = in_array($eventType, self::SHIPMENT_EVENTS, true);

        /*
        |--------------------------------------------------------------------------
        | Save the event before acknowledging it
        |--------------------------------------------------------------------------
        |
        | The unique index on provider + webhook_id rejects duplicates, even
        | when two deliveries arrive at the same time.
        |
        */

        try {
            $webhookEvent = WebhookEvent::firstOrCreate(
                [
                    'provider' => 'fullscript',
                    'webhook_id' => $eventId,
                ],
                [
                    'topic' => $eventType,
                    'payload' => $payload,
                    'processed_at' => $needsProcessing ? null : now(),
                    // shipments:recover takes over when the job does not run.
                    'next_attempt_at' => $needsProcessing ? now()->addMinutes(5) : null,
                ]
            );
        } catch (Throwable $e) {
            Log::error('Unable to store Fullscript webhook.', [
                'event_id' => $eventId,
                'error' => $e->getMessage(),
            ]);

            // Not acknowledged, so Fullscript delivers it again.
            return response()->json(['message' => 'Webhook storage error.'], 500);
        }

        Log::info('Fullscript webhook event saved.', [
            'event_id' => $eventId,
            'event_type' => $eventType,
            'duplicate' => ! $webhookEvent->wasRecentlyCreated,
        ]);

        if (! $webhookEvent->wasRecentlyCreated) {
            return $this->acknowledge('Event already received.');
        }

        if (! $needsProcessing) {
            return $this->acknowledge('Event ignored.');
        }

        try {
            ProcessFullscriptEvent::dispatch($webhookEvent->id);
        } catch (Throwable $e) {
            // The event is saved, so shipments:recover processes it later.
            Log::error('Unable to queue Fullscript webhook event.', [
                'event_id' => $eventId,
                'error' => $e->getMessage(),
            ]);
        }

        return $this->acknowledge('Event received.');
    }

    /**
     * Fullscript only accepts a response that contains the challenge token.
     */
    private function acknowledge(string $message): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'challenge' => config('fullscript.webhook.challenge_token'),
        ]);
    }
}
