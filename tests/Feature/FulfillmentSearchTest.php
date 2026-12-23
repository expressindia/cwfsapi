<?php

namespace Tests\Feature;

use App\Models\FulfillmentOrder;
use App\Models\FulfillmentShipment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FulfillmentSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['shopify.store_domain' => 'configured-store.myshopify.com']);
        $this->withoutVite();
        $this->withSession(['shopify.authenticated' => true, 'shopify.shop_domain' => 'configured-store.myshopify.com']);
        Http::preventStrayRequests();

        $this->order(1054, '220e835f-9283', 7255037313095, 501);
        $this->order(1052, 'cc7a3319-6fd8', 7254957391054, 502)->shipments()->create([
            'shipment_key' => 'S1',
            'tracking_numbers' => ['1Z999AA1', '1Z999AA2'],
        ]);
        $this->order(1051, '71e546e8-472a', 7254830284871, 503)
            ->update(['tracking_data' => ['shipments' => [['tracking_number' => '940010', 'status' => 'shipped']]]]);
    }

    public static function searches(): array
    {
        return [
            'order number' => ['1054', ['#1054']],
            'order number with #' => ['#1054', ['#1054']],
            'spaces around it' => [' 1054 ', ['#1054']],
            'part of an order number' => ['105', ['#1054', '#1052', '#1051']],
            'fullscript order ID' => ['cc7a3319-6fd8', ['#1052']],
            'start of the fullscript order ID' => ['71e5', ['#1051']],
            'shopify order ID' => ['7255037313095', ['#1054']],
            'full shopify order ID' => ['gid://shopify/Order/7255037313095', ['#1054']],
            'shopify fulfillment order ID' => ['503', ['#1051']],
            'second tracking number' => ['1Z999AA2', ['#1052']],
            'tracking number in lower case' => ['1z999aa1', ['#1052']],
            'tracking number of an older order' => ['940010', ['#1051']],
            'a word saved with the tracking' => ['shipped', []],
            'a wildcard' => ['%', []],
            'nothing found' => ['9999', []],
            'empty' => ['', ['#1054', '#1052', '#1051']],
        ];
    }

    #[DataProvider('searches')]
    public function test_orders_are_found(string $search, array $expected): void
    {
        $found = $this->get(route('fulfillments.index', ['search' => $search]))
            ->assertOk()
            ->viewData('fulfillments')
            ->pluck('shopify_order_name')
            ->all();

        $this->assertEqualsCanonicalizing($expected, $found);
    }

    public static function dateRanges(): array
    {
        return [
            'whole days, both ends included' => [['from' => '2026-12-20', 'to' => '2026-12-21'], ['#3002', '#3003', '#3004']],
            'one day' => [['from' => '2026-12-21', 'to' => '2026-12-21'], ['#3004']],
            'from only' => [['from' => '2026-12-21'], ['#3004', '#3005']],
            'to only' => [['to' => '2026-12-19'], ['#3001']],
            'empty dates' => [['from' => '', 'to' => ''], ['#3001', '#3002', '#3003', '#3004', '#3005']],
            'wrong way round' => [['from' => '2026-12-21', 'to' => '2026-12-20'], ['#3002', '#3003', '#3004']],
            'with a search' => [['from' => '2026-12-20', 'to' => '2026-12-21', 'search' => '3003'], ['#3003']],
            'with a search outside the range' => [['from' => '2026-12-20', 'to' => '2026-12-21', 'search' => '3005'], []],
        ];
    }

    #[DataProvider('dateRanges')]
    public function test_orders_are_found_by_created_date(array $filters, array $expected): void
    {
        FulfillmentShipment::query()->delete();
        FulfillmentOrder::query()->delete();

        foreach ([
            3001 => '2026-12-19 23:59:59',
            3002 => '2026-12-20 00:00:00',
            3003 => '2026-12-20 12:00:00',
            3004 => '2026-12-21 23:59:59',
            3005 => '2026-12-22 00:00:00',
        ] as $number => $createdAt) {
            $this->order($number, "fs-{$number}", $number, $number)->forceFill(['created_at' => $createdAt])->save();
        }

        $found = $this->get(route('fulfillments.index', $filters))
            ->assertOk()
            ->viewData('fulfillments')
            ->pluck('shopify_order_name')
            ->all();

        $this->assertEqualsCanonicalizing($expected, $found);
    }

    public function test_the_dates_stay_in_the_form(): void
    {
        $this->get('/fulfillments?from=2020-01-01&to=2020-01-31')
            ->assertSee('value="2020-01-01"', false)
            ->assertSee('value="2020-01-31"', false)
            ->assertSee('No Matching Orders')
            ->assertSee('Clear Search');
    }

    public function test_the_search_is_kept_on_the_next_page(): void
    {
        foreach (range(2000, 2029) as $number) {
            $this->order($number, "fs-{$number}", $number, $number);
        }

        $today = now()->format('Y-m-d');
        $this->get("/fulfillments?search=20&from={$today}")
            ->assertSee('30 Orders')
            ->assertSee("search=20&amp;from={$today}&amp;page=2", false);

        $page = $this->get('/fulfillments?search=20&page=2')->viewData('fulfillments');
        $this->assertCount(5, $page);
        $this->assertStringStartsWith('#20', $page->first()->shopify_order_name);
    }

    public function test_an_empty_result_shows_the_escaped_search(): void
    {
        $this->get(route('fulfillments.index', ['search' => '<b>x</b>']))
            ->assertSee('No Matching Orders')
            ->assertSee('Clear Search')
            ->assertSee('<b>x</b>')
            ->assertDontSee('<b>x</b>', false);
    }

    public static function invalidSearches(): array
    {
        return [['search[]=1054'], ['from[]=2026-12-20'], ['from=yesterday'], ['to=2026-02-31']];
    }

    #[DataProvider('invalidSearches')]
    public function test_an_invalid_search_is_rejected(string $query): void
    {
        $this->get('/fulfillments?'.$query)->assertBadRequest();
    }

    private function order(int $number, string $fullscriptId, int $orderId, int $fulfillmentOrderId): FulfillmentOrder
    {
        return FulfillmentOrder::create([
            'shopify_order_id' => "gid://shopify/Order/{$orderId}",
            'shopify_order_name' => "#{$number}",
            'shopify_fulfillment_order_id' => "gid://shopify/FulfillmentOrder/{$fulfillmentOrderId}",
            'fullscript_order_id' => $fullscriptId,
            'status' => 'submitted',
        ]);
    }
}
