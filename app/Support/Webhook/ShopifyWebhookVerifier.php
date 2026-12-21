<?php
namespace App\Support\Webhook;

class ShopifyWebhookVerifier
{
    public function verify(
        string $rawBody,
        ?string $providedHmac,
        string $secretType = 'app'
    ): bool {
        if (blank($providedHmac)) {
            return false;
        }

        $secret = match ($secretType) {
            'admin' => config('shopify.webhook_secret'),
            'app' => config('shopify.client_secret'),
            default => null,
        };

        if (blank($secret)) {
            return false;
        }

        $calculatedHmac = base64_encode(
            hash_hmac(
                'sha256',
                $rawBody,
                $secret,
                true
            )
        );

        return hash_equals(
            $calculatedHmac,
            $providedHmac
        );
    }
}
