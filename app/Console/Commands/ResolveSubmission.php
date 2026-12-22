<?php

namespace App\Console\Commands;

use App\Models\FulfillmentOrder;
use App\Services\Fullscript\FullscriptFulfillmentService;
use App\Services\Shopify\ShopifyAccessTokenService;
use App\Services\Shopify\ShopifyFulfillmentService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Finish a submission after a person has checked it in Fullscript.
 */
class ResolveSubmission extends Command
{
    protected $signature = 'fulfillments:resolve-submission
        {id : The ID of the fulfillment in this application}
        {--fullscript-order= : Fullscript has this order: save its ID and continue}
        {--resend : Fullscript does not have this order: send it again}';

    protected $description = 'Finish an order submission that needs a review.';

    public function handle(
        FullscriptFulfillmentService $fullscript,
        ShopifyFulfillmentService $shopify,
        ShopifyAccessTokenService $tokens
    ): int {
        $order = FulfillmentOrder::find($this->argument('id'));
        $fullscriptOrderId = $this->option('fullscript-order');

        if (! $order || $order->submissionProblem() === null) {
            return $this->refuse('This fulfillment does not exist or has no submission problem.');
        }

        $this->line("{$order->shopify_order_name}: {$order->submissionProblem()}");

        if ($this->option('resend') && filled($fullscriptOrderId)) {
            return $this->refuse('Use either --fullscript-order or --resend.');
        }

        if ($this->option('resend')) {
            $allowed = $this->allowResend($order);
        } elseif (filled($fullscriptOrderId)) {
            $allowed = $this->linkOrder($order, (string) $fullscriptOrderId, $fullscript);
        } elseif (blank($order->fullscript_order_id)) {
            return $this->refuse('Add --fullscript-order=ID or --resend.');
        } else {
            $allowed = true;
        }

        if (! $allowed) {
            return self::FAILURE;
        }

        try {
            $shopify->processFulfillmentRequest($order->shopify_fulfillment_order_id, $tokens->getToken()->id, reviewed: true);
        } catch (Throwable $exception) {
            return $this->refuse($exception->getMessage());
        }

        $order->refresh();

        if ($order->submissionProblem() !== null) {
            return $this->refuse($order->submissionProblem());
        }

        $this->info("Finished: Fullscript order {$order->fullscript_order_id}, status {$order->status}.");

        return self::SUCCESS;
    }

    private function allowResend(FulfillmentOrder $order): bool
    {
        if (filled($order->fullscript_order_id)) {
            $this->error("Fullscript already has this order: {$order->fullscript_order_id}.");

            return false;
        }

        // A job that is still running could save its result after this.
        if ($order->updated_at->gt(now()->subSeconds(ShopifyFulfillmentService::SUBMISSION_STALE_SECONDS))) {
            $this->error('This order changed less than 5 minutes ago. Please wait and check Fullscript again.');

            return false;
        }

        if (! $this->confirm('Did you check in Fullscript that this order does NOT exist? Sending it again could create a duplicate.')) {
            return false;
        }

        return FulfillmentOrder::whereKey($order->id)
            ->where('status', $order->status)
            ->whereNull('fullscript_order_id')
            ->update(['status' => FulfillmentOrder::SUBMISSION_FAILED]) === 1;
    }

    private function linkOrder(FulfillmentOrder $order, string $fullscriptOrderId, FullscriptFulfillmentService $fullscript): bool
    {
        if (filled($order->fullscript_order_id) && $order->fullscript_order_id !== $fullscriptOrderId) {
            $this->error("This fulfillment already has Fullscript order {$order->fullscript_order_id}.");

            return false;
        }

        if (FulfillmentOrder::where('fullscript_order_id', $fullscriptOrderId)->whereKeyNot($order->id)->exists()) {
            $this->error('This Fullscript order belongs to another fulfillment.');

            return false;
        }

        try {
            $details = $fullscript->retrieveOrder($fullscriptOrderId);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return false;
        }

        $this->table(
            ['SKU', 'Quantity', 'Name'],
            collect(data_get($details, 'order.line_items', []))
                ->map(fn (array $item) => [$item['sku'] ?? '-', $item['quantity'] ?? '-', $item['name'] ?? '-'])
        );

        if (! $this->confirm("Is this the Fullscript order for {$order->shopify_order_name}?")) {
            return false;
        }

        return $order->update([
            'fullscript_order_id' => $fullscriptOrderId,
            'status' => FulfillmentOrder::AWAITING_ACCEPTANCE,
        ]);
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
