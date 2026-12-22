<?php

namespace App\Http\Middleware;

use App\Support\Shopify\AuthorizedShop;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ShopifyStandaloneAuth
{
    public function __construct(
        protected AuthorizedShop $authorizedShop
    ) {}

    /**
     * Handle an incoming request.
     */
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        /*
        |--------------------------------------------------------------------------
        | Already authenticated
        |--------------------------------------------------------------------------
        */

        if ($request->session()->get('shopify.authenticated')) {
            if ($this->authorizedShop->matches(
                $request->session()->get('shopify.shop_domain')
            )) {
                return $next($request);
            }

            // The session belongs to a store this environment does not serve.
            $request->session()->forget([
                'shopify.authenticated',
                'shopify.shop_domain',
                'shopify.token_id',
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Initial Shopify app launch
        |--------------------------------------------------------------------------
        |
        | Shopify sends the shop, hmac, timestamp and host parameters
        | when launching a non-embedded app.
        |
        | They are read from the URL only, because that is what the HMAC covers.
        |
        */

        if (
            filled($request->query->getString('shop'))
            && filled($request->query->getString('hmac'))
            && filled($request->query->getString('timestamp'))
        ) {
            $this->validateShopifyLaunch($request);

            $shop = strtolower(
                trim($request->query->getString('shop'))
            );

            abort_unless(
                $this->authorizedShop->matches($shop),
                403,
                'This Shopify store is not authorized.'
            );

            return redirect()->route(
                'shopify.install',
                ['shop' => $shop]
            );
        }

        /*
        |--------------------------------------------------------------------------
        | No Shopify session and no valid Shopify launch
        |--------------------------------------------------------------------------
        */

        abort(
            401,
            'Shopify authentication required.'
        );
    }

    /**
     * Validate the HMAC sent by Shopify when launching the app.
     */
    protected function validateShopifyLaunch(Request $request): void
    {
        $shop = $request->query->getString('shop');

        abort_unless(
            preg_match(
                '/^[a-zA-Z0-9][a-zA-Z0-9-]*\.myshopify\.com$/',
                $shop
            ),
            400,
            'Invalid Shopify shop domain.'
        );

        $query = $request->query();

        unset($query['hmac']);

        ksort($query);

        $message = urldecode(
            http_build_query(
                $query,
                '',
                '&',
                PHP_QUERY_RFC3986
            )
        );

        $calculatedHmac = hash_hmac(
            'sha256',
            $message,
            (string) config('shopify.client_secret')
        );

        $receivedHmac = $request->query->getString('hmac');

        abort_unless(
            hash_equals($calculatedHmac, $receivedHmac),
            403,
            'Invalid Shopify launch HMAC.'
        );
    }
}