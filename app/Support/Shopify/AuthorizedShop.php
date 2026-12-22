<?php

namespace App\Support\Shopify;

/**
 * Each environment serves exactly one Shopify store: SHOPIFY_STORE_DOMAIN.
 */
class AuthorizedShop
{
    /**
     * Determine whether the shop is the store configured for this environment.
     *
     * Rejects every shop when no store is configured.
     */
    public function matches(?string $shop): bool
    {
        $configured = $this->normalize(config('shopify.store_domain'));

        return $configured !== ''
            && $configured === $this->normalize($shop);
    }

    private function normalize(?string $shop): string
    {
        return strtolower(trim((string) $shop));
    }
}
