<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Shopify did not let the app read or change something.
 */
class ShopifyAccessDeniedException extends RuntimeException
{
    /**
     * @param  array<int, array<int, string|int>>  $deniedPaths
     */
    public function __construct(string $message, private readonly array $deniedPaths = [])
    {
        parent::__construct($message);
    }

    /**
     * Whether access to exactly this top-level field was refused, rather than
     * to something inside it.
     */
    public function denied(string $field): bool
    {
        return in_array([$field], $this->deniedPaths, true);
    }
}
