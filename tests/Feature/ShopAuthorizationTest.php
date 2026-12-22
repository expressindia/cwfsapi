<?php

namespace Tests\Feature;

use App\Jobs\ProcessShopifyFulfillmentRequest;
use App\Models\FulfillmentOrder;
use App\Models\ShopifyToken;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShopAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const CONFIGURED = 'configured-store.myshopify.com';

    private const OTHER = 'other-store.myshopify.com';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'shopify.store_domain' => self::CONFIGURED,
            'shopify.client_id' => 'test-client',
            'shopify.client_secret' => 'test-app-secret',
            'shopify.webhook_secret' => 'test-admin-secret',
        ]);

        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
    }

    public static function rejectedShops(): array
    {
        return [
            'another store' => [self::CONFIGURED, self::OTHER],
            'similar name' => [self::CONFIGURED, 'configured-store2.myshopify.com'],
            'no store configured' => [null, self::CONFIGURED],
            'blank store configured' => ['', self::CONFIGURED],
        ];
    }

    #[DataProvider('rejectedShops')]
    public function test_install_rejects_other_shops(?string $configured, string $shop): void
    {
        config(['shopify.store_domain' => $configured]);

        $this->get('/shopify/install?shop='.$shop)->assertForbidden();
    }

    public function test_install_accepts_the_configured_shop(): void
    {
        $location = $this->get('/shopify/install?shop=Configured-Store.myshopify.com')
            ->assertRedirect()
            ->headers->get('Location');

        $this->assertStringStartsWith('https://'.self::CONFIGURED.'/admin/oauth/authorize?', $location);
    }

    public function test_the_accepted_shop_follows_the_environment_configuration(): void
    {
        config(['shopify.store_domain' => self::OTHER]);

        $this->get('/shopify/install?shop='.self::OTHER)->assertRedirect();
        $this->get('/shopify/install?shop='.self::CONFIGURED)->assertForbidden();
    }

    public function test_callback_rejects_other_shops_before_requesting_a_token(): void
    {
        Http::fake();

        $this->oauthCallback(self::OTHER)->assertForbidden();

        Http::assertNothingSent();
        $this->assertDatabaseCount('shopify_tokens', 0);
    }

    public function test_callback_logs_in_the_configured_shop(): void
    {
        Http::fake([
            self::CONFIGURED.'/admin/oauth/access_token' => Http::response([
                'access_token' => 'test-token',
                'scope' => 'read_orders',
            ]),
        ]);

        $this->oauthCallback(self::CONFIGURED)
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('shopify.shop_domain', self::CONFIGURED);

        $this->assertDatabaseHas('shopify_tokens', ['shop_domain' => self::CONFIGURED]);
        $this->get('/')->assertOk();
    }

    #[DataProvider('rejectedShops')]
    public function test_sessions_of_other_shops_are_rejected_and_cleared(?string $configured, string $shop): void
    {
        config(['shopify.store_domain' => $configured]);

        $this->withSession([
            'shopify.authenticated' => true,
            'shopify.shop_domain' => $shop,
        ])->get('/')->assertUnauthorized()->assertSessionMissing('shopify.authenticated');
    }

    public function test_signed_launch_is_limited_to_the_configured_shop(): void
    {
        $this->get('/?'.$this->signedQuery(['shop' => self::OTHER, 'timestamp' => '1']))
            ->assertForbidden();

        $this->get('/?'.$this->signedQuery(['shop' => self::CONFIGURED, 'timestamp' => '1']))
            ->assertRedirect(route('shopify.install', ['shop' => self::CONFIGURED]));
    }

    public function test_webhooks_reject_other_shops_even_with_a_stored_token(): void
    {
        ShopifyToken::create(['shop_domain' => self::OTHER, 'access_token' => 'test-token']);

        $this->webhook('/webhooks/shopify', self::OTHER, 'test-admin-secret')->assertForbidden();
        $this->webhook('/webhooks/shopify/fulfillment_order_notification', self::OTHER, 'test-app-secret')
            ->assertForbidden();

        $this->assertSame(0, WebhookEvent::count());
        Queue::assertNothingPushed();
    }

    public function test_webhooks_accept_the_configured_shop(): void
    {
        ShopifyToken::create(['shop_domain' => self::CONFIGURED, 'access_token' => 'test-token']);

        Http::fake([
            self::CONFIGURED.'/admin/api/*' => Http::response(['data' => [
                'assignedFulfillmentOrders' => ['nodes' => [['id' => 'gid://shopify/FulfillmentOrder/2']]],
            ]]),
        ]);

        $this->webhook('/webhooks/shopify', self::CONFIGURED, 'test-admin-secret')->assertStatus(202);
        $this->webhook('/webhooks/shopify/fulfillment_order_notification', self::CONFIGURED, 'test-app-secret')
            ->assertOk();

        Queue::assertPushed(ProcessShopifyFulfillmentRequest::class, 2);
    }

    public function test_callback_still_validates_state_and_hmac(): void
    {
        Http::fake();

        $query = [
            'code' => 'test-code',
            'shop' => self::CONFIGURED,
            'state' => 'test-state',
            'timestamp' => '1',
        ];

        $this->withSession(['shopify.oauth_state' => 'different-state'])
            ->get('/shopify/callback?'.$this->signedQuery($query))
            ->assertForbidden()
            ->assertSee('Invalid Shopify OAuth state.');

        $this->withSession(['shopify.oauth_state' => 'test-state'])
            ->get('/shopify/callback?'.http_build_query($query + ['hmac' => 'invalid']))
            ->assertForbidden()
            ->assertSee('Invalid Shopify OAuth HMAC.');

        Http::assertNothingSent();
        $this->assertDatabaseCount('shopify_tokens', 0);
    }

    public function test_launch_still_validates_the_hmac(): void
    {
        $this->get('/?'.http_build_query([
            'shop' => self::CONFIGURED,
            'timestamp' => '1',
            'hmac' => 'invalid',
        ]))->assertForbidden()->assertSee('Invalid Shopify launch HMAC.');
    }

    public function test_rejected_shops_do_not_change_existing_token_records(): void
    {
        Http::fake();

        ShopifyToken::create(['shop_domain' => self::CONFIGURED, 'access_token' => 'configured-token']);
        ShopifyToken::create(['shop_domain' => self::OTHER, 'access_token' => 'other-token']);

        $before = ShopifyToken::query()->orderBy('id')->get()->map->getAttributes()->all();

        $this->oauthCallback(self::OTHER)->assertForbidden();
        $this->webhook('/webhooks/shopify', self::OTHER, 'test-admin-secret')->assertForbidden();
        $this->withSession([
            'shopify.authenticated' => true,
            'shopify.shop_domain' => self::OTHER,
        ])->get('/')->assertUnauthorized();

        $this->assertSame($before, ShopifyToken::query()->orderBy('id')->get()->map->getAttributes()->all());
    }

    public function test_an_authorized_session_keeps_working_across_requests(): void
    {
        $this->withSession([
            'shopify.authenticated' => true,
            'shopify.shop_domain' => self::CONFIGURED,
            'shopify.token_id' => 1,
        ]);

        foreach (['/', '/fulfillments', '/webhooks'] as $uri) {
            $this->get($uri)
                ->assertOk()
                ->assertSessionHas('shopify.authenticated', true)
                ->assertSessionHas('shopify.token_id', 1);
        }
    }

    public function test_a_cleared_session_stays_locked_out(): void
    {
        $this->withSession([
            'shopify.authenticated' => true,
            'shopify.shop_domain' => self::OTHER,
            'shopify.token_id' => 1,
        ]);

        $this->get('/fulfillments')
            ->assertUnauthorized()
            ->assertSessionMissing('shopify.authenticated')
            ->assertSessionMissing('shopify.shop_domain')
            ->assertSessionMissing('shopify.token_id');

        $this->get('/fulfillments')->assertUnauthorized();
        $this->postJson('/products/push-selected', ['product_ids' => ['1']])->assertUnauthorized();
    }

    public function test_route_model_binding_works_for_an_authorized_session(): void
    {
        $fulfillment = FulfillmentOrder::create([
            'shopify_order_name' => '#TEST-1001',
            'shopify_fulfillment_order_id' => 'gid://shopify/FulfillmentOrder/1',
        ]);

        $this->withSession([
            'shopify.authenticated' => true,
            'shopify.shop_domain' => self::CONFIGURED,
        ]);

        $this->get("/fulfillments/{$fulfillment->id}")
            ->assertOk()
            ->assertViewHas('fulfillment', fn ($bound) => $bound->is($fulfillment));

        $this->get('/fulfillments/999999')->assertNotFound();
    }

    public function test_webhook_hmac_is_verified_before_the_shop(): void
    {
        // 401 (signature), not 403 (shop): the signature check comes first.
        foreach (['/webhooks/shopify', '/webhooks/shopify/fulfillment_order_notification'] as $uri) {
            $this->webhook($uri, self::OTHER, 'wrong-secret')->assertUnauthorized();
            $this->webhook($uri, self::CONFIGURED, 'wrong-secret')->assertUnauthorized();
        }

        $this->assertSame(0, WebhookEvent::count());
        Queue::assertNothingPushed();
    }

    public function test_callback_rejects_a_body_shop_that_differs_from_the_signed_url(): void
    {
        // Simulate a successful exchange, so that only our own check can stop it.
        Http::fake(['*' => Http::response(['access_token' => 'test-token'])]);

        $signedForOtherShop = $this->signedQuery([
            'code' => 'test-code',
            'shop' => self::OTHER,
            'state' => 'test-state',
            'timestamp' => '1',
        ]);

        $this->withSession(['shopify.oauth_state' => 'test-state'])
            ->json('GET', '/shopify/callback?'.$signedForOtherShop, ['shop' => self::CONFIGURED])
            ->assertForbidden()
            ->assertSessionMissing('shopify.authenticated');

        Http::assertNothingSent();
        $this->assertDatabaseCount('shopify_tokens', 0);
        $this->get('/')->assertUnauthorized();
    }

    public function test_callback_uses_only_the_signed_url(): void
    {
        Http::fake([
            self::CONFIGURED.'/admin/oauth/access_token' => Http::response(['access_token' => 'test-token']),
        ]);

        $query = [
            'code' => 'signed-code',
            'shop' => self::CONFIGURED,
            'state' => 'test-state',
            'timestamp' => '1',
        ];

        // Parameters sent only in the body are ignored.
        parse_str($this->signedQuery($query), $signed);
        $this->json('GET', '/shopify/callback', $signed)->assertBadRequest();
        Http::assertNothingSent();

        // Conflicting body values do not replace the signed ones.
        $this->withSession(['shopify.oauth_state' => 'test-state'])
            ->json('GET', '/shopify/callback?'.$this->signedQuery($query), [
                'code' => 'body-code',
                'shop' => self::OTHER,
                'state' => 'body-state',
                'hmac' => 'body-hmac',
                'error' => 'body-error',
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('shopify.shop_domain', self::CONFIGURED);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['code'] === 'signed-code');
        $this->assertDatabaseMissing('shopify_tokens', ['shop_domain' => self::OTHER]);
    }

    public function test_launch_uses_only_the_signed_url(): void
    {
        $other = $this->signedQuery(['shop' => self::OTHER, 'timestamp' => '1']);
        $configured = $this->signedQuery(['shop' => self::CONFIGURED, 'timestamp' => '1']);

        $this->json('GET', '/?'.$other, ['shop' => self::CONFIGURED])->assertForbidden();

        $this->json('GET', '/?'.$configured, ['shop' => self::OTHER, 'hmac' => 'body-hmac'])
            ->assertRedirect(route('shopify.install', ['shop' => self::CONFIGURED]));

        // Parameters sent only in the body are not a Shopify launch.
        parse_str($configured, $signed);
        $this->json('GET', '/', $signed)->assertUnauthorized();
    }

    public function test_malformed_oauth_parameters_are_rejected(): void
    {
        $this->get('/shopify/callback?shop[]='.self::CONFIGURED)->assertBadRequest();
        $this->get('/?shop[]='.self::CONFIGURED.'&hmac=x&timestamp=1')->assertBadRequest();
    }

    private function oauthCallback(string $shop): TestResponse
    {
        return $this->withSession(['shopify.oauth_state' => 'test-state'])
            ->get('/shopify/callback?'.$this->signedQuery([
                'code' => 'test-code',
                'shop' => $shop,
                'state' => 'test-state',
                'timestamp' => '1',
            ]));
    }

    private function signedQuery(array $query): string
    {
        ksort($query);

        $query['hmac'] = hash_hmac('sha256', http_build_query($query), 'test-app-secret');

        return http_build_query($query);
    }

    private function webhook(string $uri, string $shop, string $secret): TestResponse
    {
        $body = json_encode([
            'kind' => 'FULFILLMENT_REQUEST',
            'submitted_fulfillment_order' => ['id' => 'gid://shopify/FulfillmentOrder/1'],
        ]);

        return $this->call('POST', $uri, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SHOPIFY_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $body, $secret, true)),
            'HTTP_X_SHOPIFY_SHOP_DOMAIN' => $shop,
            'HTTP_X_SHOPIFY_WEBHOOK_ID' => 'test-webhook',
        ], content: $body);
    }
}
