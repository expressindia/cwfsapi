<?php

namespace Tests\Feature;

use App\Models\FulfillmentOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminRouteProtectionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Routes that must stay reachable without a Shopify session.
     */
    private const PUBLIC_URIS = [
        'up',
        'shopify/install',
        'shopify/callback',
        'callback',
        'webhooks/shopify',
        'webhooks/shopify/fulfillment_order_notification',
        'webhooks/fullscript',
        'storage/{path}', // Registered by Laravel; requires a signed URL.
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Keep the log routes away from the real storage/logs/laravel.log.
        $this->app->useStoragePath(sys_get_temp_dir().'/cwfsapi-tests');

        config(['shopify.store_domain' => 'configured-store.myshopify.com']);

        $this->withoutVite();
        Http::preventStrayRequests();
    }

    public static function adminRoutes(): array
    {
        return [
            'logs' => ['GET', '/logs'],
            'clear logs' => ['POST', '/logs/clear'],
            'fullscript status' => ['GET', '/fullscript/status'],
            'fullscript connect' => ['GET', '/fullscript/connect'],
            'fullscript refresh' => ['POST', '/fullscript/refresh'],
            'fullscript reconnect' => ['POST', '/fullscript/reconnect'],
            'fulfillments' => ['GET', '/fulfillments'],
            'webhook events' => ['GET', '/webhooks'],
            'push product' => ['POST', '/products/1/push'],
            'push selected products' => ['POST', '/products/push-selected'],
        ];
    }

    #[DataProvider('adminRoutes')]
    public function test_admin_routes_reject_unauthenticated_requests(string $method, string $uri): void
    {
        $this->call($method, $uri)->assertUnauthorized();
        $this->json($method, $uri)->assertUnauthorized();
    }

    public function test_fulfillment_details_reject_unauthenticated_requests(): void
    {
        $fulfillment = FulfillmentOrder::create([
            'shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/1',
        ]);

        $this->get("/fulfillments/{$fulfillment->id}")->assertUnauthorized();

        // A missing record must look the same as an existing one.
        $this->get('/fulfillments/999999')->assertUnauthorized();
    }

    public function test_authenticated_session_can_open_admin_pages(): void
    {
        $this->withSession([
            'shopify.authenticated' => true,
            'shopify.shop_domain' => 'configured-store.myshopify.com',
        ]);

        foreach (['/fullscript/status', '/fulfillments', '/webhooks'] as $uri) {
            $this->get($uri)->assertOk();
        }

        config(['fullscript.client_id' => 'test-client']);
        $this->get('/fullscript/connect')->assertRedirect();

        // Reaches the controller, which rejects the empty selection.
        $this->postJson('/products/push-selected', [])->assertUnprocessable();
    }

    public function test_webhooks_and_oauth_do_not_require_a_session(): void
    {
        // Rejected for a bad signature by the controller, not by the middleware.
        $this->postJson('/webhooks/fullscript', ['event' => []])
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Invalid signature.');

        foreach (['/webhooks/shopify', '/webhooks/shopify/fulfillment_order_notification'] as $uri) {
            $this->assertSame('Unauthorized', $this->postJson($uri, [])->assertUnauthorized()->getContent());
        }

        $this->get('/shopify/install?shop=configured-store.myshopify.com')->assertRedirect();
        $this->get('/callback')->assertForbidden();
        $this->get('/shopify/callback')->assertBadRequest();
        $this->get('/up')->assertOk();
    }

    public function test_every_route_is_protected_unless_explicitly_public(): void
    {
        $unprotected = collect(Route::getRoutes()->getRoutes())
            ->reject(fn ($route) => in_array('shopify.standalone', $route->gatherMiddleware(), true))
            ->map(fn ($route) => $route->uri())
            ->unique()
            ->diff(self::PUBLIC_URIS)
            ->values()
            ->all();

        $this->assertSame([], $unprotected);
    }
}
