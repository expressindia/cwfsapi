<?php

namespace Tests\Feature;

use App\Jobs\ProcessShopifyFulfillmentRequest;
use App\Models\FulfillmentOrder;
use App\Models\FullscriptToken;
use App\Models\ShopifyToken;
use App\Models\WebhookEvent;
use App\Services\Shopify\ShopifyFulfillmentService;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * An order must reach Fullscript once, whatever fails or runs twice.
 */
class OrderSubmissionTest extends TestCase
{
    use RefreshDatabase;

    private const SHOP = 'configured-store.myshopify.com';

    private const ID = 'gid://shopify/FulfillmentOrder/1';

    private string $status = 'OPEN';

    private string $requestStatus = 'SUBMITTED';

    /** Orders that exist in Fullscript */
    private array $fullscriptOrders = [];

    private int $sends = 0;

    /** How the next create requests end: an HTTP status, or a callback */
    private array $sendResults = [];

    private int $acceptRequests = 0;

    /** How the next accept requests end: lost, throttled or refused */
    private array $acceptResults = [];

    /** Fulfillment orders Shopify does not let the app read */
    private array $deniedOrders = [];

    private array $deniedPath = ['fulfillmentOrder'];

    private ?string $locationId = 'gid://shopify/Location/1';

    private ?Closure $duringSend = null;

    private ?Closure $duringAccept = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'shopify.store_domain' => self::SHOP,
            'shopify.webhook_secret' => 'admin-secret',
            'shopify.client_secret' => 'app-secret',
            'fullscript.api_base_url' => 'https://fullscript.test/api',
        ]);

        $this->withoutVite();

        ShopifyToken::create([
            'shop_domain' => self::SHOP,
            'access_token' => 'test-token',
            'fulfillment_location_id' => 'gid://shopify/Location/1',
        ]);
        FullscriptToken::forceCreate([
            'id' => 1, // The application always uses this row.
            'access_token' => 'test-token',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addDays(60),
        ]);

        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => str_contains($request->url(), 'fullscript.test')
            ? $this->fullscriptResponse($request)
            : $this->shopifyResponse($request['query'], $request['variables']['id'] ?? null));
    }

    public function test_an_order_is_sent_saved_and_accepted(): void
    {
        $job = $this->runJob();

        $this->assertSubmittedOnce();
        $this->assertNotNull(WebhookEvent::find($job->webhookEventId)->processed_at);
        $this->assertSame('SKU-A', $this->order()->fullscript_response['order_details']['line_items'][0]['sku']);
    }

    public function test_the_fullscript_id_is_saved_before_shopify_is_asked_to_accept(): void
    {
        $this->duringAccept = function () {
            $this->assertSame('FS1', $this->order()->fullscript_order_id);
            $this->assertSame(FulfillmentOrder::AWAITING_ACCEPTANCE, $this->order()->status);
        };

        $this->runJob();

        $this->assertSame(1, $this->acceptRequests);
        $this->assertSubmittedOnce();
    }

    // Duplicate webhooks

    public function test_a_repeated_webhook_is_queued_once(): void
    {
        Queue::fake();

        $this->requestWebhook('webhook-1')->assertStatus(202);
        $this->requestWebhook('webhook-1')->assertOk();

        Queue::assertPushed(ProcessShopifyFulfillmentRequest::class, 1);
    }

    public function test_both_shopify_notifications_for_one_order_send_it_once(): void
    {
        Queue::fake();

        $this->requestWebhook('webhook-1')->assertStatus(202);
        $this->notificationWebhook()->assertOk();

        $jobs = Queue::pushed(ProcessShopifyFulfillmentRequest::class);
        $this->assertCount(2, $jobs);

        $jobs->each(fn ($job) => $this->attempt($job));

        $this->assertSubmittedOnce();
        $this->assertSame(1, $this->acceptRequests);
        $this->assertSame(0, WebhookEvent::whereNull('processed_at')->count());
    }

    public function test_a_webhook_that_could_not_be_queued_is_not_ignored_later(): void
    {
        $dispatcher = $this->app->make(Dispatcher::class);
        $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('Queue unavailable'));
        $this->requestWebhook('webhook-1')->assertStatus(500);
        $this->assertDatabaseCount('webhook_events', 0);

        $this->app->instance(Dispatcher::class, $dispatcher);
        Queue::fake();
        $this->requestWebhook('webhook-1')->assertStatus(202);

        Queue::assertPushed(ProcessShopifyFulfillmentRequest::class, 1);
    }

    // Concurrent jobs

    public function test_a_second_job_does_not_send_while_the_first_is_sending(): void
    {
        $second = null;
        $this->duringSend = function () use (&$second) {
            $second = $this->runJob();
        };

        $this->runJob();

        $second->assertReleased(ShopifyFulfillmentService::SUBMISSION_STALE_SECONDS + 30);
        $this->assertNull(WebhookEvent::find($second->webhookEventId)->processed_at);
        $this->assertSubmittedOnce();

        $this->attempt($second);

        $this->assertSubmittedOnce();
        $this->assertNotNull(WebhookEvent::find($second->webhookEventId)->processed_at);
    }

    public function test_two_jobs_that_start_together_send_once(): void
    {
        // The second job runs after the first one saw that nothing was sent.
        $second = fn () => $this->runJob();
        DB::listen(function (QueryExecuted $query) use (&$second) {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'fulfillment_orders')) {
                $this->runOnce($second);
            }
        });

        $this->runJob()->assertReleased();

        $this->assertNull($second);
        $this->assertSubmittedOnce();
    }

    public function test_a_second_job_during_the_acceptance_does_not_send(): void
    {
        $this->duringAccept = fn () => $this->runJob();

        $this->runJob();

        $this->assertSubmittedOnce();
        $this->assertNull($this->order()->submissionProblem());
    }

    public function test_a_failing_second_job_does_not_disturb_a_finished_order(): void
    {
        $job = $this->runJob();

        $job->failed(new RuntimeException('Late failure'));

        $this->assertSubmittedOnce();
    }

    // Uncertain results

    public static function uncertainResults(): array
    {
        return [
            'timeout after the order was created' => ['lost', 1],
            'timeout before the order was created' => ['timeout', 0],
            'server error' => [500, 0],
            'gateway timeout' => [504, 1],
            'conflict' => [409, 1],
            'no order ID in the answer' => ['empty', 1],
        ];
    }

    #[DataProvider('uncertainResults')]
    public function test_an_uncertain_result_is_never_sent_again(string|int $result, int $created): void
    {
        $this->sendResults = [$result];

        $job = $this->runJob();
        $this->attempt($job);
        $this->runJob();
        $this->travel(1)->days();
        $this->runJob();

        $this->assertSame(1, $this->sends);
        $this->assertCount($created, $this->fullscriptOrders);
        $this->assertSame(0, $this->acceptRequests);
        $this->assertSame(FulfillmentOrder::SUBMISSION_REVIEW, $this->order()->status);
        $this->assertNotNull(WebhookEvent::find($job->webhookEventId)->processed_at);
    }

    public function test_an_interrupted_submission_is_reviewed_and_not_sent_again(): void
    {
        // The worker was stopped while it was sending.
        $this->existing(FulfillmentOrder::SUBMITTING);

        $this->runJob()->assertReleased();
        $this->assertSame(FulfillmentOrder::SUBMITTING, $this->order()->status);

        $this->travel(ShopifyFulfillmentService::SUBMISSION_STALE_SECONDS + 30)->seconds();
        $this->runJob()->assertNotReleased();

        $this->assertSame(0, $this->sends);
        $this->assertSame(FulfillmentOrder::SUBMISSION_REVIEW, $this->order()->status);
    }

    public function test_an_id_that_cannot_be_saved_does_not_cause_a_second_order(): void
    {
        FulfillmentOrder::updating(function (FulfillmentOrder $order) {
            if ($order->isDirty('fullscript_order_id')) {
                throw new RuntimeException('Database unavailable');
            }
        });

        $job = $this->runJob(fails: true);
        FulfillmentOrder::flushEventListeners();

        $this->attempt($job);
        $this->travel(10)->minutes();
        $this->attempt($job);

        $this->assertSame(1, $this->sends);
        $this->assertSame(FulfillmentOrder::SUBMISSION_REVIEW, $this->order()->status);
    }

    // Retries

    public static function safeFailures(): array
    {
        return [
            'refused' => [422],
            'rate limited' => [429],
            'no connection was made' => ['unreachable'],
        ];
    }

    #[DataProvider('safeFailures')]
    public function test_a_failure_without_an_order_is_retried(string|int $result): void
    {
        $this->sendResults = [$result];

        $job = $this->runJob(fails: true);
        $this->assertSame(FulfillmentOrder::SUBMISSION_FAILED, $this->order()->status);
        $this->assertNotNull($this->order()->submissionProblem());

        $this->attempt($job);

        $this->assertSame(2, $this->sends);
        $this->assertSubmitted();
    }

    public function test_the_last_failed_attempt_makes_the_order_visible(): void
    {
        $this->acceptResults = ['throttled'];
        $job = $this->runJob(fails: true);

        $job->failed(new RuntimeException('Throttled'));

        $this->assertSame(FulfillmentOrder::SUBMISSION_REVIEW, $this->order()->status);
        $this->assertSame('FS1', $this->order()->fullscript_order_id);
    }

    // Shopify acceptance failures

    public function test_a_failed_acceptance_is_retried_without_sending_again(): void
    {
        $this->acceptResults = ['throttled'];

        $job = $this->runJob(fails: true);
        $this->assertSame('FS1', $this->order()->fullscript_order_id);

        $this->attempt($job);

        $this->assertSame(2, $this->acceptRequests);
        $this->assertSubmittedOnce();
    }

    public function test_an_acceptance_with_a_lost_answer_counts_as_accepted(): void
    {
        // Shopify answers the repeated request with "not in an open state".
        $this->acceptResults = ['lost'];

        $this->runJob();

        $this->assertSame('ACCEPTED', $this->requestStatus);
        $this->assertSubmittedOnce();
    }

    public function test_an_order_cancelled_while_sending_needs_a_review(): void
    {
        $this->duringSend = fn () => [$this->status, $this->requestStatus] = ['CLOSED', 'SUBMITTED'];

        $job = $this->runJob();
        $this->attempt($job);

        $this->assertSame(1, $this->sends);
        $this->assertSame('FS1', $this->order()->fullscript_order_id);
        $this->assertSame(FulfillmentOrder::SUBMISSION_REVIEW, $this->order()->status);
        $this->assertStringContainsString('did not accept', $this->order()->submissionProblem());
    }

    // Shopify is not waiting for the order

    public static function notWaiting(): array
    {
        return [
            'already accepted' => ['IN_PROGRESS', 'ACCEPTED', true],
            'on hold' => ['ON_HOLD', 'SUBMITTED', true],
            'cancelled' => ['CANCELLED', 'SUBMITTED', false],
            'closed' => ['CLOSED', 'CLOSED', false],
            'rejected' => ['OPEN', 'REJECTED', false],
        ];
    }

    #[DataProvider('notWaiting')]
    public function test_an_order_shopify_is_not_waiting_for_is_not_sent(string $status, string $requestStatus, bool $review): void
    {
        [$this->status, $this->requestStatus] = [$status, $requestStatus];

        $this->runJob();

        $this->assertSame(0, $this->sends);
        $this->assertSame($review ? 1 : 0, FulfillmentOrder::where('status', FulfillmentOrder::SUBMISSION_REVIEW)->count());
    }

    public function test_a_new_request_for_a_sent_order_needs_a_review(): void
    {
        $this->existing(FulfillmentOrder::SUBMITTED, 'FS1');

        $this->runJob();
        $this->runJob();

        $this->assertSame([0, 0], [$this->sends, $this->acceptRequests]);
        $this->assertSame(FulfillmentOrder::SUBMISSION_REVIEW, $this->order()->status);
    }

    public function test_a_shipped_order_keeps_its_status(): void
    {
        [$this->status, $this->requestStatus] = ['IN_PROGRESS', 'ACCEPTED'];
        $this->existing('partially_shipped', 'FS1');

        $this->runJob();

        $this->assertSame(0, $this->sends);
        $this->assertSame('partially_shipped', $this->order()->status);
    }

    // Resolving a review

    public function test_staff_can_link_the_existing_fullscript_order(): void
    {
        $this->sendResults = ['lost'];
        $this->runJob();

        $this->artisan('fulfillments:resolve-submission', ['id' => $this->order()->id, '--fullscript-order' => 'FS1'])
            ->expectsConfirmation('Is this the Fullscript order for #1?', 'yes')
            ->assertSuccessful();

        $this->assertSubmittedOnce();
    }

    public function test_staff_can_send_an_order_that_does_not_exist(): void
    {
        $question = 'Did you check in Fullscript that this order does NOT exist? Sending it again could create a duplicate.';
        $this->sendResults = [500];
        $this->runJob();
        $command = ['id' => $this->order()->id, '--resend' => true];

        $this->artisan('fulfillments:resolve-submission', $command)->assertFailed(); // Too early
        $this->travel(10)->minutes();
        $this->artisan('fulfillments:resolve-submission', $command)->expectsConfirmation($question, 'no')->assertFailed();
        $this->assertSame(1, $this->sends);

        $this->artisan('fulfillments:resolve-submission', $command)->expectsConfirmation($question, 'yes')->assertSuccessful();

        $this->assertSame(2, $this->sends);
        $this->assertSubmitted();
    }

    public function test_an_order_with_a_fullscript_id_cannot_be_resent(): void
    {
        $this->existing(FulfillmentOrder::SUBMISSION_REVIEW, 'FS1');
        $this->travel(10)->minutes();

        $this->artisan('fulfillments:resolve-submission', ['id' => $this->order()->id, '--resend' => true])->assertFailed();

        $this->assertSame(0, $this->sends);
    }

    public function test_the_problem_is_shown_to_staff(): void
    {
        $this->sendResults = [500];
        $this->runJob();
        $this->withSession(['shopify.authenticated' => true, 'shopify.shop_domain' => self::SHOP]);

        $this->get('/fulfillments')->assertOk()->assertSee('Submission needs review');
        $this->get('/fulfillments/'.$this->order()->id)->assertOk()->assertSee('Fullscript may have received this order.');
    }

    // Requests for other fulfillment services

    public function test_a_request_for_another_service_is_skipped(): void
    {
        $this->existing('submitted', 'FS-OLD', 'gid://shopify/FulfillmentOrder/8');
        $this->existing('submitted', 'FS-MOVED', 'gid://shopify/FulfillmentOrder/9');
        $this->deniedOrders = [self::ID, 'gid://shopify/FulfillmentOrder/9'];

        $job = $this->runJob();

        $this->assertNotNull(WebhookEvent::find($job->webhookEventId)->processed_at);
        $this->assertNothingSent();
        $this->assertDatabaseMissing('fulfillment_orders', ['shopify_fulfillment_order_id' => self::ID]);
    }

    public static function realAccessProblems(): array
    {
        $known = 'gid://shopify/FulfillmentOrder/9';

        return [
            'earlier orders cannot be read either' => [fn ($test) => $test->deniedOrders[] = $known],
            'there is no earlier order to compare with' => [fn () => FulfillmentOrder::query()->delete()],
            'the earlier order is at another location' => [fn ($test) => $test->locationId = 'gid://shopify/Location/2'],
            'no location is known' => [function ($test) {
                ShopifyToken::query()->update(['fulfillment_location_id' => null]);
                $test->locationId = null;
            }],
            'only part of the order was refused' => [fn ($test) => $test->deniedPath = ['fulfillmentOrder', 'order', 'shippingAddress']],
            'the order was handled here before' => [fn ($test) => $test->existing(FulfillmentOrder::AWAITING_ACCEPTANCE, 'FS1')],
        ];
    }

    #[DataProvider('realAccessProblems')]
    public function test_a_real_access_problem_still_fails(Closure $problem): void
    {
        $this->existing('submitted', 'FS-OLD', 'gid://shopify/FulfillmentOrder/9');
        $this->deniedOrders = [self::ID];
        $problem($this);

        $job = $this->runJob(fails: true);

        $this->assertNull(WebhookEvent::find($job->webhookEventId)->processed_at);
        $this->assertNothingSent();
    }

    public function test_an_order_is_sent_once_access_is_restored(): void
    {
        $this->deniedOrders = [self::ID];
        $job = $this->runJob(fails: true);

        $this->deniedOrders = [];
        $this->attempt($job);

        $this->assertSubmittedOnce();
    }

    // Helpers

    private function assertNothingSent(): void
    {
        $this->assertSame([0, 0], [$this->sends, $this->acceptRequests]);
    }

    private function assertSubmittedOnce(): void
    {
        $this->assertSame(1, $this->sends);
        $this->assertSubmitted();
    }

    private function assertSubmitted(): void
    {
        $this->assertCount(1, $this->fullscriptOrders);
        $this->assertSame('ACCEPTED', $this->requestStatus);
        $this->assertSame(['FS1', 'submitted'], [$this->order()->fullscript_order_id, $this->order()->status]);
    }

    private function order(): FulfillmentOrder
    {
        return FulfillmentOrder::sole();
    }

    private function existing(string $status, ?string $fullscriptOrderId = null, string $id = self::ID): void
    {
        FulfillmentOrder::create([
            'shopify_order_id' => 'gid://shopify/Order/1',
            'shopify_order_name' => '#1',
            'shopify_fulfillment_order_id' => $id,
            'fullscript_order_id' => $fullscriptOrderId,
            'status' => $status,
        ]);
    }

    private function runJob(bool $fails = false): ProcessShopifyFulfillmentRequest
    {
        $event = WebhookEvent::create(['provider' => 'shopify', 'webhook_id' => uniqid('', true)]);
        $job = new ProcessShopifyFulfillmentRequest($event->id, self::ID, ShopifyToken::first()->id);

        return $this->attempt($job, $fails);
    }

    private function attempt(ProcessShopifyFulfillmentRequest $job, bool $fails = false): ProcessShopifyFulfillmentRequest
    {
        $job->withFakeQueueInteractions();
        $failed = false;

        try {
            $this->app->call([$job, 'handle']);
        } catch (RuntimeException|ConnectionException) {
            $failed = true;
        }

        $this->assertSame($fails, $failed);

        return $job;
    }

    private function requestWebhook(string $id): TestResponse
    {
        return $this->signed('/webhooks/shopify', ['submitted_fulfillment_order' => ['id' => self::ID]], 'admin-secret', $id);
    }

    private function notificationWebhook(): TestResponse
    {
        return $this->signed('/webhooks/shopify/fulfillment_order_notification', ['kind' => 'FULFILLMENT_REQUEST'], 'app-secret');
    }

    private function signed(string $url, array $payload, string $secret, string $id = ''): TestResponse
    {
        $body = json_encode($payload);

        return $this->call('POST', $url, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SHOPIFY_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $body, $secret, true)),
            'HTTP_X_SHOPIFY_SHOP_DOMAIN' => self::SHOP,
            'HTTP_X_SHOPIFY_TOPIC' => 'fulfillment_orders/fulfillment_request_submitted',
            'HTTP_X_SHOPIFY_WEBHOOK_ID' => $id,
        ], content: $body);
    }

    private function runOnce(?Closure &$callback): void
    {
        [$run, $callback] = [$callback, null];
        $run && $run();
    }

    private function fullscriptResponse(Request $request)
    {
        if ($request->method() === 'GET') {
            return Http::response(['order' => ['id' => 'FS1', 'line_items' => [['sku' => 'SKU-A', 'quantity' => 2, 'name' => 'Product']]]]);
        }

        $this->sends++;
        $this->runOnce($this->duringSend);
        $result = array_shift($this->sendResults);

        if ($result === 'unreachable') {
            throw $this->connectionFailure(CURLE_COULDNT_CONNECT);
        }

        if ($result === 'timeout') {
            throw $this->connectionFailure(CURLE_OPERATION_TIMEDOUT);
        }

        if (in_array($result, [422, 429, 500], true)) {
            return Http::response(['message' => 'Failed'], $result);
        }

        $this->fullscriptOrders[] = $id = 'FS'.(count($this->fullscriptOrders) + 1);

        return match ($result) {
            'lost' => throw $this->connectionFailure(CURLE_OPERATION_TIMEDOUT),
            'empty' => Http::response([], 201),
            null => Http::response(['order_id' => $id], 201),
            default => Http::response(['message' => 'Failed'], $result),
        };
    }

    private function connectionFailure(int $code): Throwable
    {
        $previous = new ConnectException("cURL error {$code}: Failed", new PsrRequest('POST', '/'));

        return new ConnectionException($previous->getMessage(), 0, $previous);
    }

    private function shopifyResponse(string $query, ?string $id)
    {
        $data = fn (array $data) => Http::response(['data' => $data]);

        if (str_contains($query, 'metafieldsSet')) {
            return $data(['metafieldsSet' => ['metafields' => [['id' => 'M1']], 'userErrors' => []]]);
        }

        if (str_contains($query, 'fulfillmentOrderAcceptFulfillmentRequest')) {
            $this->acceptRequests++;
            $this->runOnce($this->duringAccept);
            $result = array_shift($this->acceptResults);

            if ($result === 'throttled') {
                return Http::response(['errors' => [['message' => 'Throttled']]]);
            }

            if ($this->status !== 'OPEN') {
                return $data(['fulfillmentOrderAcceptFulfillmentRequest' => [
                    'fulfillmentOrder' => null,
                    'userErrors' => [['field' => null, 'message' => 'The fulfillment order is not in an open state.']],
                ]]);
            }

            [$this->status, $this->requestStatus] = ['IN_PROGRESS', 'ACCEPTED'];

            return $result === 'lost'
                ? Http::response('Bad gateway', 502)
                : $data(['fulfillmentOrderAcceptFulfillmentRequest' => ['fulfillmentOrder' => ['id' => self::ID], 'userErrors' => []]]);
        }

        if (in_array($id, $this->deniedOrders, true)) {
            return Http::response(['data' => ['fulfillmentOrder' => null], 'errors' => [[
                'message' => "Access denied: You don't have the required permissions for this operation.",
                'extensions' => ['code' => 'ACCESS_DENIED', 'objectType' => 'FulfillmentOrder'],
                'path' => $this->deniedPath,
            ]]]);
        }

        $line = ['id' => 'L1', 'sku' => 'SKU-A', 'remainingQuantity' => 2, 'totalQuantity' => 2];
        $order = [
            'id' => self::ID,
            'status' => $this->status,
            'requestStatus' => $this->requestStatus,
            'updatedAt' => '2026-12-22T11:00:00Z',
            'assignedLocation' => ['location' => ['id' => $this->locationId, 'name' => 'FSWarehouse']],
            'lineItems' => ['nodes' => [$line], 'edges' => [['node' => $line]]],
            'order' => [
                'id' => 'gid://shopify/Order/1',
                'name' => '#1',
                'shippingAddress' => ['firstName' => 'Test', 'phone' => '5550100', 'countryCode' => 'US'],
                'shippingLines' => ['edges' => []],
            ],
        ];

        return $data(['fulfillmentOrder' => $order, 'assignedFulfillmentOrders' => ['nodes' => [$order]]]);
    }
}
