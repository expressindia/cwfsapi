<?php

namespace Tests\Feature;

use App\Models\FulfillmentOrder;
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

    public function test_the_search_is_kept_on_the_next_page(): void
    {
        foreach (range(2000, 2029) as $number) {
            $this->order($number, "fs-{$number}", $number, $number);
        }

        $this->get('/fulfillments?search=20')
            ->assertSee('30 Orders')
            ->assertSee('search=20&amp;page=2', false);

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

    public function test_an_invalid_search_is_rejected(): void
    {
        $this->get('/fulfillments?search[]=1054')->assertBadRequest();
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
