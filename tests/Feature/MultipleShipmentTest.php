<?php

namespace Tests\Feature;

use App\Jobs\ProcessFullscriptEvent;
use App\Jobs\ProcessFullscriptShipment;
use App\Models\FulfillmentOrder;
use App\Models\FulfillmentShipment;
use App\Models\FullscriptToken;
use App\Models\ShopifyToken;
use App\Models\WebhookEvent;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Runs the complete workflow against an in-memory Shopify and Fullscript.
 */
class MultipleShipmentTest extends TestCase
{
    use RefreshDatabase;

    private const SHOP = 'configured-store.myshopify.com';

    private const LOCATION = 'gid://shopify/Location/1';

    /** Shopify fulfillment order lines: id => [sku, remaining quantity] */
    private array $lines = [];

    /** Shopify fulfillments: id => [items, tracking, status] */
    private array $fulfillments = [];

    private int $emails = 0;

    private int $createRequests = 0;

    /** How the next fulfillmentCreate requests end: throttled, userError or lost */
    private array $createFailures = [];

    private int $trackingFailures = 0;

    private bool $shopifyDown = false;

    private array $fullscriptShipments = [];

    private array $fullscriptReplacements = [];

    private int $fullscriptStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'shopify.store_domain' => self::SHOP,
            'fullscript.api_base_url' => 'https://fullscript.test/api',
            'fullscript.webhook.secret' => 'test-secret',
            'fullscript.webhook.challenge_token' => 'test-challenge',
        ]);

        $this->withoutVite();

        ShopifyToken::create([
            'shop_domain' => self::SHOP,
            'access_token' => 'test-token',
            'fulfillment_location_id' => self::LOCATION,
        ]);
        FullscriptToken::forceCreate([
            'id' => 1, // The application always uses this row.
            'access_token' => 'test-token',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addDays(60),
        ]);

        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => str_contains($request->url(), 'fullscript.test')
            ? $this->fullscriptResponse()
            : $this->shopifyResponse($request['query'], $request['variables'] ?? []));
    }

    // Shipments per order

    public static function packageCounts(): array
    {
        return ['one package' => [1], 'two packages' => [2], 'three packages' => [3]];
    }

    #[DataProvider('packageCounts')]
    public function test_every_package_gets_its_own_fulfillment(int $count): void
    {
        $skus = array_slice(['SKU-A', 'SKU-B', 'SKU-C'], 0, $count);
        $order = $this->order(array_fill_keys($skus, 1));

        foreach ($skus as $index => $sku) {
            $this->ship("WS{$index}", "TRACK-{$index}", [$sku => 1]);

            $this->assertSame($index + 1 < $count ? 'partially_shipped' : 'shipped', $order->fresh()->status);
        }

        $this->assertCount($count, $this->fulfillments);
        $this->assertSame($count, $this->emails);

        foreach (array_values($this->fulfillments) as $index => $fulfillment) {
            $this->assertSame([$skus[$index] => 1], $fulfillment['items']);
            $this->assertSame([
                'number' => "TRACK-{$index}",
                'company' => 'UPS',
                'url' => "https://carrier.test/TRACK-{$index}",
            ], $fulfillment['tracking']);
        }

        $this->assertSame($count, FulfillmentShipment::whereNotNull('notified_at')->distinct()->count('shopify_fulfillment_id'));
    }

    public function test_packages_found_together_are_sent_separately(): void
    {
        $order = $this->order(['SKU-A' => 1, 'SKU-B' => 1]);
        $this->fullscriptShipments = [
            $this->package('WS1', 'TRACK-1', ['SKU-A' => 1]),
            $this->package('WS2', 'TRACK-2', ['SKU-B' => 1], ['carrier' => 'usps']),
        ];

        ProcessFullscriptShipment::dispatch($order->id);

        $this->assertSame(['TRACK-1', 'TRACK-2'], array_column(array_column($this->fulfillments, 'tracking'), 'number'));
        $this->assertSame(['UPS', 'USPS'], array_column(array_column($this->fulfillments, 'tracking'), 'company'));
    }

    public function test_one_package_can_have_multiple_tracking_numbers(): void
    {
        $this->order(['SKU-A' => 2]);

        $this->webhook('evt-1', ['number' => 'WS1', 'shipments' => [[
            'lineItems' => [['sku' => 'SKU-A', 'quantity' => 2]],
            'shipmentTracking' => [
                ['carrier' => 'FedEx', 'trackingNumber' => 'T1', 'trackingUrl' => 'https://carrier.test/T1'],
                ['carrier' => 'FedEx', 'trackingNumber' => 'T2', 'trackingUrl' => 'https://carrier.test/T2'],
            ],
        ]]])->assertOk();

        $this->assertCount(1, $this->fulfillments);
        $this->assertSame([
            'numbers' => ['T1', 'T2'],
            'company' => 'FedEx',
            'urls' => ['https://carrier.test/T1', 'https://carrier.test/T2'],
        ], $this->fulfillments[$this->id(1)]['tracking']);
        $this->assertSame(1, $this->emails);
    }

    public function test_two_packages_in_one_webhook_keep_their_own_items(): void
    {
        $this->order(['SKU-A' => 1, 'SKU-B' => 1]);
        $row = fn ($sku, $number) => [
            'lineItems' => [['sku' => $sku, 'quantity' => 1]],
            'shipmentTracking' => [['carrier' => 'UPS', 'trackingNumber' => $number]],
        ];

        $this->webhook('evt-1', ['number' => 'WS1', 'shipments' => [$row('SKU-A', 'T1'), $row('SKU-B', 'T2')]]);

        $this->assertSame([['SKU-A' => 1], ['SKU-B' => 1]], array_column($this->fulfillments, 'items'));
        $this->assertSame(['T1', 'T2'], array_column(array_column($this->fulfillments, 'tracking'), 'number'));
    }

    public function test_quantities_of_one_product_can_be_split_over_packages_and_lines(): void
    {
        $order = $this->order(['SKU-A' => 2], ['SKU-A' => 3]);

        $this->ship('WS1', 'TRACK-1', ['SKU-A' => 4]);
        $this->assertSame([0, 1], array_column($this->lines, 1));
        $this->assertSame('partially_shipped', $order->fresh()->status);

        $this->ship('WS2', 'TRACK-2', ['SKU-A' => 1]);
        $this->assertSame([0, 0], array_column($this->lines, 1));
        $this->assertSame('shipped', $order->fresh()->status);
    }

    public function test_items_that_do_not_fit_the_order_are_not_guessed(): void
    {
        $order = $this->order(['SKU-A' => 1]);

        $this->ship('WS1', 'TRACK-1', ['SKU-A' => 2]);
        $this->ship('WS2', 'TRACK-2', ['UNKNOWN' => 1]);

        $this->assertSame([], $this->fulfillments);
        $this->assertSame(0, $this->emails);
        $this->assertSame(2, FulfillmentShipment::where('status', 'needs_review')->count());
        $this->assertSame('needs_review', $order->fresh()->status);
    }

    // Repeated and out-of-order webhooks

    public function test_repeated_webhooks_create_nothing_twice(): void
    {
        $this->order(['SKU-A' => 2]);

        foreach (['evt-1', 'evt-1', 'evt-2'] as $eventId) {
            $this->webhook($eventId, $this->package('WS1', 'TRACK-1', ['SKU-A' => 1]))->assertOk();
        }

        $this->assertDatabaseCount('webhook_events', 2);
        $this->assertDatabaseCount('fulfillment_shipments', 1);
        $this->assertSame(1, $this->createRequests);
        $this->assertSame(1, $this->emails);
    }

    public function test_delivered_before_shipped_and_newest_first(): void
    {
        $this->order(['SKU-A' => 1, 'SKU-B' => 1]);
        $second = $this->package('WS2', 'TRACK-2', ['SKU-B' => 1]);

        $this->webhook('evt-3', $second, 'fulfillment.shipment.delivered');
        $this->webhook('evt-2', $second);
        $this->webhook('evt-1', $this->package('WS1', 'TRACK-1', ['SKU-A' => 1]));

        $this->assertSame(['TRACK-2', 'TRACK-1'], array_column(array_column($this->fulfillments, 'tracking'), 'number'));
        $this->assertSame(2, $this->emails);
        $this->assertNotNull(FulfillmentShipment::firstWhere('shipment_number', 'WS2')->delivered_at);
        $this->assertNull(FulfillmentShipment::firstWhere('shipment_number', 'WS1')->delivered_at);
    }

    public function test_an_old_webhook_does_not_restore_old_tracking(): void
    {
        $this->order(['SKU-A' => 1]);
        $this->fullscriptShipments = [$this->package('WS1', 'NEW', ['SKU-A' => 1])];

        $this->webhook('evt-1', $this->package('WS1', 'OLD', ['SKU-A' => 1]));

        $this->assertSame('NEW', $this->fulfillments[$this->id(1)]['tracking']['number']);
        $this->assertSame(['NEW'], FulfillmentShipment::first()->tracking_numbers);
    }

    // Webhook endpoint

    public function test_every_accepted_webhook_returns_the_challenge_token(): void
    {
        Queue::fake();
        $challenge = ['challenge' => 'test-challenge'];

        $this->call('POST', '/webhooks/fullscript')->assertOk()->assertJson($challenge);
        $this->webhook('evt-1', ['order_id' => 'FS1'])->assertOk()->assertJson($challenge);
        $this->webhook('evt-1', ['order_id' => 'FS1'])->assertOk()->assertJson($challenge);
        $this->webhook('evt-2', [], 'fulfillment.order.cancelled')->assertOk()->assertJson($challenge);
        $this->signed(['test' => true])->assertOk()->assertJson($challenge);

        Queue::assertPushedTimes(ProcessFullscriptEvent::class, 1);
    }

    public function test_an_invalid_signature_stores_nothing(): void
    {
        $this->postJson('/webhooks/fullscript', ['event' => ['id' => 'evt-1', 'type' => 'fulfillment.shipment.shipped']])
            ->assertUnauthorized()
            ->assertJsonMissing(['challenge' => 'test-challenge']);

        $this->assertDatabaseCount('webhook_events', 0);
    }

    public function test_a_webhook_that_cannot_be_saved_is_not_acknowledged(): void
    {
        WebhookEvent::creating(fn () => throw new RuntimeException('Database unavailable'));

        $this->webhook('evt-1', ['order_id' => 'FS1'])
            ->assertInternalServerError()
            ->assertJsonMissing(['challenge' => 'test-challenge']);
    }

    // Recovery

    public function test_an_event_is_recovered_when_the_queue_was_unavailable(): void
    {
        $this->order(['SKU-A' => 1]);
        $real = $this->app->make(Dispatcher::class);
        $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('Queue unavailable'));

        $this->webhook('evt-1', $this->package('WS1', 'TRACK-1', ['SKU-A' => 1]))->assertOk();
        $this->assertSame([], $this->fulfillments);

        $this->app->instance(Dispatcher::class, $real);
        $this->recoverAfter(6);

        $this->assertCount(1, $this->fulfillments);
        $this->assertNotNull(WebhookEvent::first()->processed_at);
    }

    public function test_an_event_for_an_order_that_is_not_saved_yet_is_kept(): void
    {
        $this->webhook('evt-1', $this->package('WS1', 'TRACK-1', ['SKU-A' => 1]))->assertOk();
        $this->assertNull(WebhookEvent::first()->processed_at);

        $this->order(['SKU-A' => 1]);
        $this->recoverAfter(2);

        $this->assertCount(1, $this->fulfillments);
        $this->assertNotNull(WebhookEvent::first()->processed_at);
    }

    public function test_the_daily_check_finds_a_package_without_webhook(): void
    {
        $this->order(['SKU-A' => 1]);
        $this->fullscriptShipments = [$this->package('WS1', 'TRACK-1', ['SKU-A' => 1])];

        $this->artisan('shipments:recover')->assertSuccessful();
        $this->assertSame([], $this->fulfillments);

        $this->artisan('shipments:recover', ['--open-orders' => true])->assertSuccessful();
        $this->assertCount(1, $this->fulfillments);
    }

    public function test_only_one_process_works_on_an_order(): void
    {
        $order = $this->order(['SKU-A' => 1]);
        $lock = Cache::store('database')->lock("fulfillment-shipments:{$order->id}", 600);
        $lock->get();

        $this->webhook('evt-1', $this->package('WS1', 'TRACK-1', ['SKU-A' => 1]))->assertOk();
        $this->assertSame(0, $this->createRequests);

        $lock->release();
        $this->recoverAfter(2);
        $this->assertSame(1, $this->createRequests);
    }

    // Failed API requests

    public static function createFailures(): array
    {
        return [
            'throttled' => ['throttled', 2],
            'rejected by Shopify' => ['userError', 2],
            // The fulfillment exists, so it must be linked and not created again.
            'created, but the response was lost' => ['lost', 1],
        ];
    }

    #[DataProvider('createFailures')]
    public function test_a_failed_create_request_recovers_with_one_fulfillment(string $failure, int $requests): void
    {
        $order = $this->order(['SKU-A' => 2]);
        $this->createFailures = [$failure];

        $this->ship('WS1', 'TRACK-1', ['SKU-A' => 1]);
        $this->assertSame('creating', FulfillmentShipment::first()->status);
        $this->assertSame(1, $this->createRequests, 'The request must not be repeated automatically.');

        $this->recoverAfter(2);
        $this->recoverAfter(10);

        $shipment = FulfillmentShipment::first();
        $this->assertSame('fulfilled', $shipment->status);
        $this->assertSame($this->id(1), $shipment->shopify_fulfillment_id);
        $this->assertNotNull($shipment->notified_at);
        $this->assertSame($requests, $this->createRequests);
        $this->assertCount(1, $this->fulfillments);
        $this->assertSame(1, $this->emails);
        $this->assertSame('partially_shipped', $order->fresh()->status);
    }

    public function test_one_failing_package_does_not_block_the_other(): void
    {
        $order = $this->order(['SKU-A' => 1, 'SKU-B' => 1]);
        $this->fullscriptShipments = [
            $this->package('WS1', 'TRACK-1', ['SKU-A' => 1]),
            $this->package('WS2', 'TRACK-2', ['SKU-B' => 1]),
        ];
        $this->createFailures = ['throttled'];

        ProcessFullscriptShipment::dispatch($order->id);
        $this->assertSame([['SKU-B' => 1]], array_values(array_column($this->fulfillments, 'items')));

        $this->recoverAfter(2);
        $this->assertCount(2, $this->fulfillments);
        $this->assertSame(2, $this->emails);
    }

    public function test_a_permanent_failure_stops_and_can_be_retried_by_staff(): void
    {
        $this->order(['SKU-A' => 1]);
        $this->shopifyDown = true;
        $this->ship('WS1', 'TRACK-1', ['SKU-A' => 1]);

        for ($i = 0; $i < 8; $i++) {
            $this->recoverAfter(400);
        }

        $shipment = FulfillmentShipment::first();
        $this->assertSame('needs_review', $shipment->status);
        $this->assertSame(6, $shipment->attempts);

        $this->shopifyDown = false;
        $this->artisan('shipments:recover', ['--shipment' => $shipment->id])->assertSuccessful();
        $this->assertCount(1, $this->fulfillments);

        // A finished shipment cannot be repeated.
        $this->artisan('shipments:recover', ['--shipment' => $shipment->id])->assertFailed();
        $this->assertCount(1, $this->fulfillments);
    }

    public function test_the_webhook_is_enough_when_fullscript_is_unavailable(): void
    {
        $this->order(['SKU-A' => 1]);
        $this->fullscriptStatus = 503;

        $this->webhook('evt-1', $this->package('WS1', 'TRACK-1', ['SKU-A' => 1]))->assertOk();
        $this->assertCount(1, $this->fulfillments);
        $this->assertNull(WebhookEvent::first()->processed_at);

        $this->fullscriptStatus = 200;
        $this->recoverAfter(2);
        $this->assertNotNull(WebhookEvent::first()->processed_at);
        $this->assertCount(1, $this->fulfillments);
        $this->assertSame(1, $this->emails);
    }

    public function test_missing_tracking_waits_and_is_reviewed_after_a_day(): void
    {
        $order = $this->order(['SKU-A' => 1, 'SKU-B' => 1]);
        $this->webhook('evt-1', $this->package('WS1', null, ['SKU-A' => 1]));
        $this->webhook('evt-2', $this->package('WS2', null, ['SKU-B' => 1]));
        $this->assertSame([], $this->fulfillments);

        $this->fullscriptShipments = [$this->package('WS1', 'TRACK-1', ['SKU-A' => 1])];
        ProcessFullscriptShipment::dispatch($order->id);
        $this->assertCount(1, $this->fulfillments);

        $this->recoverAfter(25 * 60);
        $this->assertSame('needs_review', FulfillmentShipment::firstWhere('shipment_number', 'WS2')->status);
        $this->assertSame('needs_review', $order->fresh()->status);
    }

    public function test_unshipped_and_replacement_packages_are_not_sent_to_shopify(): void
    {
        $order = $this->order(['SKU-A' => 2]);
        $this->fullscriptShipments = [$this->package('WS1', 'TRACK-1', ['SKU-A' => 1], ['shipped_at' => null, 'state' => 'pending'])];
        $this->fullscriptReplacements = [$this->package('WS2', 'TRACK-2', ['SKU-A' => 1])];

        ProcessFullscriptShipment::dispatch($order->id);

        $this->assertSame(0, $this->createRequests);
        $this->assertSame(['waiting', 'needs_review'], $order->shipments()->orderBy('id')->pluck('status')->all());
    }

    public function test_repeated_checks_of_a_replacement_do_not_block_the_other_packages(): void
    {
        $order = $this->order(['SKU-A' => 1, 'SKU-B' => 1]);
        $this->fullscriptShipments = [$this->package('WS1', 'TRACK-1', ['SKU-A' => 1])];
        $this->fullscriptReplacements = [$this->replacement([null, ['SKU-A' => 1]])];

        ProcessFullscriptShipment::dispatch($order->id);
        ProcessFullscriptShipment::dispatch($order->id);

        $this->fullscriptShipments[] = $this->package('WS2', 'TRACK-2', ['SKU-B' => 1]);
        ProcessFullscriptShipment::dispatch($order->id);

        $this->assertCount(2, $this->fulfillments);
        $replacement = $order->shipments()->where('kind', 'replacement')->sole();
        $this->assertSame([['sku' => 'SKU-A', 'quantity' => 1]], $replacement->shipped_skus);
        $this->assertSame('needs_review', $replacement->status);

        // The same package, now with tracking.
        $this->fullscriptReplacements = [$this->replacement(['TRACK-3', ['SKU-A' => 1]])];
        ProcessFullscriptShipment::dispatch($order->id);
        ProcessFullscriptShipment::dispatch($order->id);

        $shipped = $order->shipments()->where('kind', 'replacement')->sole();
        $this->assertTrue($shipped->is($replacement));
        $this->assertSame(['TRACK-3'], $shipped->tracking_numbers);
        $this->assertNotNull($shipped->shipped_at);
        $this->assertCount(2, $this->fulfillments);
        $this->assertSame(2, $this->emails);
    }

    public function test_every_package_of_a_replacement_is_recorded(): void
    {
        $order = $this->order(['SKU-A' => 2]);
        $this->fullscriptReplacements = [
            $this->replacement(['TRACK-1', ['SKU-A' => 1]], [null, ['SKU-A' => 1]]),
            $this->replacement(['TRACK-2', ['SKU-B' => 1]]),
        ];

        ProcessFullscriptShipment::dispatch($order->id);
        ProcessFullscriptShipment::dispatch($order->id);

        $this->assertSame(
            [['TRACK-1'], null, ['TRACK-2']],
            $order->shipments()->orderBy('id')->get()->pluck('tracking_numbers')->all()
        );
        $this->assertSame(0, $this->createRequests);
    }

    public function test_an_empty_replacement_record_from_before_is_completed(): void
    {
        $order = $this->order(['SKU-A' => 1]);
        $old = $order->shipments()->create([
            'shipment_key' => 'unidentified:'.sha1('[]'),
            'kind' => 'replacement',
            'status' => FulfillmentShipment::NEEDS_REVIEW,
        ]);
        $this->fullscriptReplacements = [$this->replacement(['TRACK-1', ['SKU-A' => 1]])];

        ProcessFullscriptShipment::dispatch($order->id);
        ProcessFullscriptShipment::dispatch($order->id);

        $this->assertTrue($order->shipments()->sole()->is($old));
        $this->assertSame(['TRACK-1'], $old->fresh()->tracking_numbers);
        $this->assertSame([['sku' => 'SKU-A', 'quantity' => 1]], $old->fresh()->shipped_skus);
        $this->assertSame('needs_review', $old->fresh()->status);
    }

    public function test_a_package_without_any_number_can_be_checked_repeatedly(): void
    {
        $order = $this->order(['SKU-A' => 1]);
        $this->fullscriptShipments = [$this->package('', null, ['SKU-A' => 1])];

        ProcessFullscriptShipment::dispatch($order->id);
        ProcessFullscriptShipment::dispatch($order->id);

        $this->assertSame('needs_review', $order->shipments()->sole()->status);
    }

    // Existing Shopify fulfillments

    public function test_an_existing_fulfillment_is_linked_only_when_the_items_match(): void
    {
        $this->order(['SKU-A' => 1, 'SKU-B' => 1]);
        $this->existingFulfillment(['SKU-A' => 1], 'TRACK-1');

        $this->ship('WS1', 'TRACK-1', ['SKU-A' => 1]);
        $this->assertSame($this->id(1), FulfillmentShipment::first()->shopify_fulfillment_id);
        $this->assertNull(FulfillmentShipment::first()->notified_at);

        $this->existingFulfillment(['SKU-X' => 1], 'TRACK-2');
        $this->ship('WS2', 'TRACK-2', ['SKU-B' => 1]);
        $this->assertSame('needs_review', FulfillmentShipment::firstWhere('shipment_number', 'WS2')->status);

        $this->assertSame(0, $this->createRequests);
        $this->assertSame(0, $this->emails);
    }

    // Tracking corrections

    public function test_a_tracking_change_updates_only_that_package_without_email(): void
    {
        $order = $this->order(['SKU-A' => 1, 'SKU-B' => 1]);
        $this->ship('WS1', 'TRACK-1', ['SKU-A' => 1]);
        $this->ship('WS2', 'TRACK-2', ['SKU-B' => 1]);

        $this->trackingFailures = 1;
        $this->fullscriptShipments = [
            $this->package('WS1', 'CORRECTED', ['SKU-A' => 1]),
            $this->package('WS2', 'TRACK-2', ['SKU-B' => 1]),
        ];
        ProcessFullscriptShipment::dispatch($order->id);
        $this->assertSame('TRACK-1', $this->fulfillments[$this->id(1)]['tracking']['number']);

        $this->recoverAfter(2);
        $this->assertSame('CORRECTED', $this->fulfillments[$this->id(1)]['tracking']['number']);
        $this->assertSame('TRACK-2', $this->fulfillments[$this->id(2)]['tracking']['number']);
        $this->assertSame(2, $this->emails);
        $this->assertCount(2, $this->fulfillments);

        $history = FulfillmentShipment::firstWhere('shipment_number', 'WS1')->tracking_history;
        $this->assertSame([['TRACK-1'], 'fullscript'], [$history[0]['numbers'], $history[0]['replaced_by']]);
    }

    public function test_a_staff_correction_is_silent_recorded_and_not_undone(): void
    {
        $order = $this->order(['SKU-A' => 1]);
        $this->fullscriptShipments = [$this->package('WS1', 'WRONG', ['SKU-A' => 1])];
        ProcessFullscriptShipment::dispatch($order->id);

        $this->asStaff()->post('/orders/1/fulfillments/1/tracking', [
            'tracking_number' => 'RIGHT',
            'carrier' => 'FedEx',
        ])->assertSessionHas('success');

        // Fullscript still reports the old number.
        ProcessFullscriptShipment::dispatch($order->id);

        $shipment = FulfillmentShipment::first();
        $this->assertSame(['RIGHT'], $shipment->tracking_numbers);
        $this->assertSame([['WRONG'], 'staff'], [$shipment->tracking_history[0]['numbers'], $shipment->tracking_history[0]['replaced_by']]);
        $this->assertSame('RIGHT', $this->fulfillments[$this->id(1)]['tracking']['number']);
        $this->assertSame(1, $this->emails);
    }

    public function test_staff_cannot_correct_a_fulfillment_of_another_order(): void
    {
        $this->order(['SKU-A' => 1]);
        $this->ship('WS1', 'TRACK-1', ['SKU-A' => 1]);

        $this->asStaff()->post('/orders/2/fulfillments/1/tracking', [
            'tracking_number' => 'OTHER',
            'carrier' => 'UPS',
        ])->assertSessionHas('error');

        $this->assertSame('TRACK-1', $this->fulfillments[$this->id(1)]['tracking']['number']);
    }

    public function test_a_manual_shipment_is_recorded_and_continued_by_its_webhook(): void
    {
        $this->order(['SKU-A' => 1, 'SKU-B' => 1]);

        $this->asStaff()->post('/orders/1/shipments', [
            'fulfillment_order_id' => 'FO1',
            'line_items' => [['id' => 'L0', 'quantity' => 1]],
            'tracking_number' => 'TRACK-1',
            'carrier' => 'UPS',
        ])->assertSessionHas('success');

        $this->assertSame('manual', FulfillmentShipment::first()->kind);
        $this->assertSame(0, $this->emails);

        $this->ship('WS1', 'TRACK-1', ['SKU-A' => 1]);
        $this->assertDatabaseCount('fulfillment_shipments', 1);
        $this->assertSame('WS1', FulfillmentShipment::first()->shipment_number);
        $this->assertCount(1, $this->fulfillments);

        $this->ship('WS2', 'TRACK-2', ['SKU-B' => 1]);
        $this->assertCount(2, $this->fulfillments);
        $this->assertSame(1, $this->emails);
    }

    // Shipments from before this update

    public function test_the_migration_preview_changes_nothing(): void
    {
        $order = $this->legacyOrder();

        $this->artisan('shipments:migrate-history')
            ->expectsOutputToContain('Preview only')
            ->assertSuccessful();

        $this->assertDatabaseCount('fulfillment_shipments', 0);
        $this->assertNull($order->fresh()->shipments_migrated_at);
    }

    public function test_overwritten_shipments_are_held_and_migrated_for_review(): void
    {
        $order = $this->legacyOrder();
        $before = $this->fulfillments;

        // Until the migration, nothing is created automatically.
        ProcessFullscriptShipment::dispatch($order->id);
        $this->assertSame(['waiting', 'waiting'], $order->shipments()->orderBy('id')->pluck('status')->all());

        $this->artisan('shipments:migrate-history', ['--apply' => true])->assertSuccessful();
        $this->artisan('shipments:migrate-history', ['--apply' => true])->assertSuccessful();
        ProcessFullscriptShipment::dispatch($order->id);

        // Package 1's fulfillment carries package 2's tracking number, so
        // neither package may be linked to it automatically.
        $this->assertSame(['WS1' => 'needs_review', 'WS2' => 'needs_review'], $order->shipments()->orderBy('id')->pluck('status', 'shipment_key')->all());
        $this->assertSame($before, $this->fulfillments);
        $this->assertSame(0, $this->createRequests);
        $this->assertSame(0, $this->emails);

        $order->refresh();
        $this->assertSame('TRACK-2', $order->tracking_data['tracking_number']);
        $this->assertSame($this->id(1), $order->shopify_fulfillment_id);
    }

    public function test_correct_old_and_manual_shipments_are_linked(): void
    {
        $order = $this->legacyOrder();
        $this->fulfillments = [];
        $this->existingFulfillment(['SKU-A' => 1], 'TRACK-1');
        $this->existingFulfillment(['SKU-B' => 1], 'ENTERED-BY-HAND');
        $this->fullscriptShipments = [$this->package('WS1', 'TRACK-1', ['SKU-A' => 1])];

        $this->artisan('shipments:migrate-history', ['--apply' => true])->assertSuccessful();

        $this->assertSame(
            ['WS1' => $this->id(1), 'manual:'.$this->id(2) => $this->id(2)],
            $order->shipments()->orderBy('id')->pluck('shopify_fulfillment_id', 'shipment_key')->all()
        );
        $this->assertSame(0, $this->emails);
    }

    public function test_the_saved_shipment_is_kept_when_fullscript_no_longer_has_the_order(): void
    {
        $order = $this->legacyOrder();
        $this->fullscriptStatus = 404;

        $this->artisan('shipments:migrate-history', ['--apply' => true])->assertSuccessful();

        $shipment = $order->shipments()->sole();
        $this->assertSame(['legacy', 'WS2', ['TRACK-2']], [$shipment->source, $shipment->shipment_key, $shipment->tracking_numbers]);
    }

    public function test_an_order_that_cannot_be_checked_is_not_migrated(): void
    {
        $order = $this->legacyOrder();
        $this->fullscriptStatus = 503;

        $this->artisan('shipments:migrate-history', ['--apply' => true])->assertSuccessful();

        $this->assertNull($order->fresh()->shipments_migrated_at);
        $this->assertDatabaseCount('fulfillment_shipments', 0);
    }

    public function test_an_unshipped_package_continues_after_the_migration(): void
    {
        $order = $this->legacyOrder();
        $this->fulfillments = [];
        $this->existingFulfillment(['SKU-A' => 1], 'TRACK-1');
        $this->fullscriptShipments = [
            $this->package('WS1', 'TRACK-1', ['SKU-A' => 1]),
            $this->package('WS2', null, ['SKU-B' => 1], ['shipped_at' => null, 'state' => 'pending']),
        ];

        $this->artisan('shipments:migrate-history', ['--apply' => true])->assertSuccessful();
        $this->fullscriptShipments[1] = $this->package('WS2', 'TRACK-2', ['SKU-B' => 1]);
        ProcessFullscriptShipment::dispatch($order->id);

        $this->assertSame(1, $this->createRequests);
        $this->assertSame(1, $this->emails);
        $this->assertSame('shipped', $order->fresh()->status);
    }

    // Details page

    public function test_the_details_page_lists_every_package(): void
    {
        $order = $this->order(['SKU-A' => 1, 'SKU-B' => 1]);
        $this->ship('WS1', 'TRACK-1', ['SKU-A' => 1]);
        $this->ship('WS2', 'TRACK-2', ['SKU-B' => 1]);
        FulfillmentShipment::first()->update(['tracking_urls' => ['javascript:alert(1)']]);

        $this->asStaff()->get("/fulfillments/{$order->id}")
            ->assertOk()
            ->assertSeeInOrder(['Shipments (2)', 'WS1', 'SKU-A', 'TRACK-1', 'WS2', 'SKU-B', 'TRACK-2'])
            ->assertDontSee('href="javascript:', false);
    }

    // Helpers

    private function id(int $number): string
    {
        return "gid://shopify/Fulfillment/{$number}";
    }

    private function order(array ...$lines): FulfillmentOrder
    {
        foreach ($lines as $group) {
            foreach ($group as $sku => $quantity) {
                $this->lines['L'.count($this->lines)] = [$sku, $quantity];
            }
        }

        return FulfillmentOrder::create([
            'shopify_order_id' => 'gid://shopify/Order/1',
            'shopify_order_name' => '#1',
            'shopify_fulfillment_order_id' => 'FO1',
            'fullscript_order_id' => 'FS1',
            'status' => 'processing',
        ]);
    }

    /**
     * An order as the previous version left it: the second package
     * overwrote the tracking of the first one.
     */
    private function legacyOrder(): FulfillmentOrder
    {
        $order = $this->order(['SKU-A' => 1, 'SKU-B' => 1]);
        $this->existingFulfillment(['SKU-A' => 1], 'TRACK-2');
        $this->fullscriptShipments = [
            $this->package('WS1', 'TRACK-1', ['SKU-A' => 1]),
            $this->package('WS2', 'TRACK-2', ['SKU-B' => 1]),
        ];
        $order->update([
            'status' => 'shipped',
            'shopify_fulfillment_id' => $this->id(1),
            'tracking_data' => [
                'shipment_number' => 'WS2',
                'carrier' => 'UPS',
                'tracking_number' => 'TRACK-2',
                'shipped_skus' => [['sku' => 'SKU-B', 'quantity' => 1]],
            ],
        ]);

        return $order;
    }

    private function package(string $number, ?string $tracking, array $items, array $extra = []): array
    {
        return $extra + [
            'order_id' => 'FS1',
            'number' => $number,
            'state' => 'shipped',
            'shipped_at' => '2026-12-01T10:00:00Z',
            'delivered_at' => null,
            'carrier' => 'UPS',
            'tracking_number' => $tracking,
            'tracking_url' => $tracking ? "https://carrier.test/{$tracking}" : null,
            'shipped_skus' => array_map(
                fn ($sku, $quantity) => ['sku' => $sku, 'quantity' => $quantity],
                array_keys($items),
                $items
            ),
        ];
    }

    /**
     * Fullscript's real format: every replacement has its own shipments list.
     */
    private function replacement(array ...$packages): array
    {
        return [
            'created_at' => '2026-12-21T16:38:45.000-05:00',
            'shipping_address' => ['firstname' => 'Test'],
            'shipments' => array_map(fn (array $package) => [
                'state' => $package[0] ? 'shipped' : 'pending',
                'tracking_number' => $package[0],
                'tracking_url' => $package[0] ? "https://carrier.test/{$package[0]}" : null,
                'shipped_at' => $package[0] ? '2026-12-22T18:35:02.000-05:00' : null,
                'delivered_at' => null,
                'line_items' => array_map(
                    fn ($sku, $quantity) => ['sku' => $sku, 'quantity' => $quantity],
                    array_keys($package[1]),
                    $package[1]
                ),
            ], $packages),
        ];
    }

    private function existingFulfillment(array $items, string $tracking): void
    {
        foreach ($items as $sku => $quantity) {
            foreach ($this->lines as &$line) {
                if ($line[0] === $sku) {
                    $line[1] -= $quantity;
                }
            }
        }

        $this->fulfillments[$this->id(count($this->fulfillments) + 1)] = [
            'items' => $items,
            'tracking' => ['number' => $tracking, 'company' => 'UPS'],
        ];
    }

    private function ship(string $number, ?string $tracking, array $items): void
    {
        $this->webhook('evt-'.$number, $this->package($number, $tracking, $items))->assertOk();
    }

    private function webhook(string $id, array $shipment, string $type = 'fulfillment.shipment.shipped'): TestResponse
    {
        return $this->signed(['event' => [
            'id' => $id,
            'type' => $type,
            'data' => ['fulfillment_shipment' => $shipment + ['order_id' => 'FS1']],
        ]]);
    }

    private function signed(array $payload): TestResponse
    {
        $body = json_encode($payload);
        $time = now()->timestamp;

        return $this->call('POST', '/webhooks/fullscript', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_FULLSCRIPT_SIGNATURE' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", 'test-secret'),
        ], content: $body);
    }

    private function recoverAfter(int $minutes): void
    {
        $this->travel($minutes)->minutes();
        $this->artisan('shipments:recover')->assertSuccessful();
    }

    private function asStaff(): static
    {
        return $this->withSession([
            'shopify.authenticated' => true,
            'shopify.shop_domain' => self::SHOP,
        ]);
    }

    private function fullscriptResponse()
    {
        return Http::response(
            $this->fullscriptStatus === 200
                ? ['order' => [
                    'id' => 'FS1',
                    'shipments' => $this->fullscriptShipments,
                    'replacement_shipments' => $this->fullscriptReplacements,
                ]]
                : ['message' => 'Unavailable'],
            $this->fullscriptStatus
        );
    }

    private function shopifyResponse(string $query, array $variables)
    {
        $data = fn (array $data) => Http::response(['data' => $data]);
        $throttled = Http::response(['errors' => [['message' => 'Throttled']]]);

        if ($this->shopifyDown) {
            return $throttled;
        }

        if (str_contains($query, 'fulfillmentCreate')) {
            $this->createRequests++;
            $failure = array_shift($this->createFailures);

            if ($failure === 'throttled') {
                return $throttled;
            }

            $input = $variables['fulfillment'];
            $requested = $input['lineItemsByFulfillmentOrder'][0]['fulfillmentOrderLineItems'];

            foreach ($requested as $item) {
                if ($failure === 'userError' || $item['quantity'] > $this->lines[$item['id']][1]) {
                    return $data(['fulfillmentCreate' => ['fulfillment' => null, 'userErrors' => [['field' => null, 'message' => 'Invalid']]]]);
                }
            }

            $items = [];

            foreach ($requested as $item) {
                [$sku] = $this->lines[$item['id']];
                $this->lines[$item['id']][1] -= $item['quantity'];
                $items[$sku] = ($items[$sku] ?? 0) + $item['quantity'];
            }

            $id = $this->id(count($this->fulfillments) + 1);
            $this->fulfillments[$id] = ['items' => $items, 'tracking' => $input['trackingInfo'] ?? null];
            $this->emails += $input['notifyCustomer'] ? 1 : 0;

            if ($failure === 'lost') {
                throw new ConnectionException('Connection lost');
            }

            return $data(['fulfillmentCreate' => ['fulfillment' => ['id' => $id, 'status' => 'SUCCESS'], 'userErrors' => []]]);
        }

        if (str_contains($query, 'fulfillmentTrackingInfoUpdate')) {
            if ($this->trackingFailures-- > 0) {
                return $throttled;
            }

            $this->fulfillments[$variables['fulfillmentId']]['tracking'] = $variables['trackingInfoInput'];
            $this->emails += $variables['notifyCustomer'] ? 1 : 0;

            return $data(['fulfillmentTrackingInfoUpdate' => ['fulfillment' => ['id' => $variables['fulfillmentId']], 'userErrors' => []]]);
        }

        if (str_contains($query, 'GetFulfillmentItems')) {
            $items = $this->fulfillments[$variables['id']]['items'];

            return $data(['fulfillment' => ['id' => $variables['id'], 'fulfillmentLineItems' => ['nodes' => array_map(
                fn ($sku, $quantity) => ['quantity' => $quantity, 'lineItem' => ['id' => 'LI', 'sku' => $sku]],
                array_keys($items),
                $items
            )]]]);
        }

        $location = ['location' => ['id' => self::LOCATION, 'name' => 'FSWarehouse']];

        if (str_contains($query, 'VerifyFswFulfillment(')) {
            return $data(['fulfillment' => [
                'id' => $variables['id'],
                'order' => ['id' => 'gid://shopify/Order/1'],
                'fulfillmentOrders' => ['nodes' => [['assignedLocation' => $location]]],
            ]]);
        }

        $lines = [];

        foreach ($this->lines as $id => [$sku, $remaining]) {
            $lines[] = ['id' => $id, 'sku' => $sku, 'remainingQuantity' => $remaining, 'totalQuantity' => $remaining];
        }

        $fulfillments = [];

        foreach ($this->fulfillments as $id => $fulfillment) {
            $tracking = $fulfillment['tracking'] ?? [];
            $numbers = $tracking['numbers'] ?? [$tracking['number'] ?? null];
            $fulfillments[] = [
                'id' => $id,
                'status' => 'SUCCESS',
                'trackingInfo' => array_map(fn ($number) => ['number' => $number, 'company' => $tracking['company'] ?? null, 'url' => null], $numbers),
            ];
        }

        $order = [
            'id' => 'FO1',
            'status' => 'IN_PROGRESS',
            'order' => ['id' => 'gid://shopify/Order/1', 'name' => '#1'],
            'orderId' => 'gid://shopify/Order/1',
            'assignedLocation' => $location,
            'lineItems' => ['nodes' => $lines, 'edges' => array_map(fn ($line) => ['node' => $line], $lines)],
            'fulfillments' => ['nodes' => $fulfillments],
        ];

        return $data(['fulfillmentOrder' => $order, 'assignedFulfillmentOrders' => ['nodes' => [$order]]]);
    }
}
