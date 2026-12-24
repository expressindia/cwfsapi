<?php

namespace App\Services\Fulfillment;

use App\Exceptions\ShipmentNeedsReviewException;
use App\Models\FulfillmentOrder;
use App\Models\FulfillmentShipment;
use App\Services\Fullscript\FullscriptFulfillmentService;
use App\Services\Shopify\ShopifyAccessTokenService;
use App\Services\Shopify\ShopifyFulfillmentService;
use App\Support\Fullscript\ShipmentNormalizer;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Keeps one Shopify fulfillment per Fullscript package.
 *
 * Safe to run any number of times and in any order: it records every package
 * Fullscript reports and only processes the ones that are not finished.
 */
class ShipmentSyncService
{
    /** Minutes to wait after each failed attempt. */
    public const RETRY_MINUTES = [1, 5, 15, 60, 360];

    /** Longer than the job timeout, so the lock cannot expire during a run. */
    private const LOCK_SECONDS = 600;

    private const HELD_MESSAGE = 'Held until the shipments from before this update are migrated (shipments:migrate-history).';

    private const INACTIVE_FULFILLMENTS = ['CANCELLED', 'ERROR', 'FAILURE'];

    public function __construct(
        protected FullscriptFulfillmentService $fullscript,
        protected ShopifyFulfillmentService $shopify,
        protected ShopifyAccessTokenService $tokens,
        protected ShipmentNormalizer $normalizer
    ) {}

    /**
     * Synchronize all packages of an order.
     *
     * Returns false when another process is already working on the order.
     */
    public function sync(FulfillmentOrder $order, ?array $event = null): bool
    {
        return $this->withLock($order, function () use ($order, $event) {
            $order->refresh();

            $error = null;
            $packages = [];

            try {
                $packages = $this->normalizer->fromOrder(
                    $this->fullscript->retrieveOrder((string) $order->fullscript_order_id)
                );
            } catch (Throwable $exception) {
                // The event alone is enough to process its own package.
                $error = $exception;
            }

            foreach ($packages as $package) {
                $this->record($order, $package, true);
            }

            foreach ($event ? $this->normalizer->fromEvent($event) : [] as $package) {
                // An unidentifiable package is covered by the order details above.
                if ($package['key'] !== null || $packages === []) {
                    $this->record($order, $package, false);
                }
            }

            $this->process($order);

            if ($error) {
                throw $error;
            }
        });
    }

    /**
     * Save a fulfillment that staff created in this application.
     */
    public function recordManual(FulfillmentOrder $order, string $fulfillmentId, array $items, array $tracking): void
    {
        $order->shipments()->create([
            'shipment_key' => 'manual:'.$fulfillmentId,
            'kind' => 'manual',
            'source' => 'manual',
            'status' => FulfillmentShipment::FULFILLED,
            'carrier' => $tracking['carrier'],
            'tracking_numbers' => $tracking['numbers'],
            'tracking_urls' => $tracking['urls'],
            'shipped_skus' => $items,
            'shopify_fulfillment_id' => $fulfillmentId,
            'notify_customer' => false,
            'tracking_synced_at' => now(),
            'shipped_at' => now(),
        ]);

        $this->updateOrderStatus($order);
    }

    /**
     * Run a callback while no other process can change the order's shipments.
     *
     * Uses the database so the lock is shared between servers.
     */
    public function withLock(FulfillmentOrder $order, Closure $callback): bool
    {
        $lock = Cache::store('database')->lock("fulfillment-shipments:{$order->id}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            return false;
        }

        try {
            $callback();
        } finally {
            $lock->release();
        }

        return true;
    }

    /**
     * Save a package without ever losing earlier information.
     *
     * Only the current order details ($authoritative) may correct existing
     * values. A webhook event can be old, so it only fills in missing ones.
     */
    public function record(FulfillmentOrder $order, array $package, bool $authoritative): FulfillmentShipment
    {
        $key = $package['key'] ?? ShipmentNormalizer::fallbackKey($package);

        $shipment = $this->findRecorded($order, $package, $key) ?? new FulfillmentShipment([
            'fulfillment_order_id' => $order->id,
            'shipment_key' => $key,
            'kind' => $package['kind'],
        ]);

        // A replacement saved before its items or tracking were known.
        if ($this->isIncompleteReplacement($shipment)) {
            $shipment->shipment_key = $key;
        }

        if ($package['number'] !== null && $shipment->shipment_number === null) {
            $shipment->shipment_key = $package['key'];
            $shipment->shipment_number = $package['number'];
            $shipment->kind = $package['kind'];
        }

        foreach (['shipped_at', 'delivered_at'] as $date) {
            if ($package[$date] && ($authoritative || $shipment->$date === null)) {
                $shipment->$date = $package[$date];
            }
        }

        $this->recordTracking($shipment, $package['tracking'], $authoritative);
        $this->recordItems($shipment, $package['shipped_skus'], $authoritative);

        if ($authoritative || $shipment->raw_payload === null) {
            $shipment->raw_payload = $package['raw'];
        }

        if ($shipment->status === FulfillmentShipment::WAITING) {
            if ($shipment->kind === 'replacement') {
                $this->markForReview($shipment, 'Replacement shipment: its items may already be fulfilled in Shopify.');
            } elseif ($package['key'] === null && ! $shipment->exists) {
                $this->markForReview($shipment, 'Fullscript sent neither a shipment number nor a tracking number.');
            }
        }

        $shipment->save();

        return $shipment;
    }

    /**
     * Create or link the Shopify fulfillment of every unfinished package.
     */
    public function process(FulfillmentOrder $order): void
    {
        $changed = false;

        foreach ($order->shipments()->orderBy('id')->get() as $shipment) {
            if ($shipment->status === FulfillmentShipment::WAITING) {
                if ($order->hasUnmigratedShipments()) {
                    $shipment->update(['last_error' => self::HELD_MESSAGE]);

                    continue;
                }

                if ($shipment->isReady()) {
                    $shipment->update([
                        'status' => FulfillmentShipment::PENDING,
                        'next_attempt_at' => now(),
                        'last_error' => null,
                    ]);
                }
            }

            if (! $this->isDue($shipment)) {
                continue;
            }

            try {
                $shipment->status === FulfillmentShipment::FULFILLED
                    ? $this->updateShopifyTracking($shipment)
                    : $this->fulfill($order, $shipment);
            } catch (ShipmentNeedsReviewException $exception) {
                $this->markForReview($shipment, $exception->getMessage());
                $shipment->save();
            } catch (Throwable $exception) {
                $this->recordFailure($shipment, $exception);
            }

            $changed = true;
        }

        $needsReview = $order->status !== 'needs_review'
            && $order->shipments()->where('status', FulfillmentShipment::NEEDS_REVIEW)->exists();

        if ($changed || $needsReview) {
            $this->updateOrderStatus($order);
        }
    }

    /**
     * Try a shipment again after a person has checked it.
     */
    public function retry(FulfillmentShipment $shipment): void
    {
        // Never create a second fulfillment for a shipment that has one.
        $shipment->update([
            'status' => $shipment->shopify_fulfillment_id
                ? FulfillmentShipment::FULFILLED
                : ($shipment->line_allocations ? FulfillmentShipment::CREATING : FulfillmentShipment::PENDING),
            'tracking_synced_at' => null,
            'attempts' => 0,
            'next_attempt_at' => now(),
            'last_error' => null,
        ]);
    }

    /**
     * Find an active Shopify fulfillment for exactly this package.
     *
     * Both the tracking and the items must match: tracking alone can point to
     * another package when it was overwritten in the past.
     */
    public function findShopifyFulfillment(FulfillmentShipment $shipment, array $state, int $tokenId): ?array
    {
        foreach ($state['fulfillments'] as $fulfillment) {
            $numbers = collect($fulfillment['trackingInfo'] ?? [])->pluck('number')->filter()->all();

            if (array_intersect($shipment->tracking_numbers ?? [], $numbers) === []) {
                continue;
            }

            if (in_array($fulfillment['status'] ?? null, self::INACTIVE_FULFILLMENTS, true)) {
                throw new ShipmentNeedsReviewException(
                    "Shopify fulfillment {$fulfillment['id']} with this tracking number was cancelled or failed."
                );
            }

            $linked = FulfillmentShipment::where('shopify_fulfillment_id', $fulfillment['id'])
                ->whereKeyNot($shipment->id ?? 0)
                ->first();

            // Another Fullscript package with the same tracking number.
            if ($linked?->shipment_number !== null) {
                continue;
            }

            $sameItems = ShipmentNormalizer::quantities($this->shopify->getFulfillmentItems($fulfillment['id'], $tokenId))
                === ShipmentNormalizer::quantities($shipment->shipped_skus);

            if (! $sameItems) {
                throw new ShipmentNeedsReviewException(
                    "Shopify fulfillment {$fulfillment['id']} already uses this tracking number, but for different items."
                );
            }

            return $fulfillment + ['tracking_numbers' => $numbers, 'manual_shipment' => $linked];
        }

        return null;
    }

    /**
     * Mark a shipment as finished with the given Shopify fulfillment.
     */
    public function link(FulfillmentShipment $shipment, array $fulfillment): void
    {
        $complete = array_diff($shipment->tracking_numbers ?? [], $fulfillment['tracking_numbers']) === [];

        $shipment->fill([
            'shopify_fulfillment_id' => $fulfillment['id'],
            'status' => FulfillmentShipment::FULFILLED,
            'tracking_synced_at' => $complete ? now() : null,
            'attempts' => 0,
            'next_attempt_at' => $complete ? null : now(),
            'last_error' => null,
        ]);
    }

    public function markForReview(FulfillmentShipment $shipment, string $reason): void
    {
        $shipment->fill([
            'status' => FulfillmentShipment::NEEDS_REVIEW,
            'next_attempt_at' => null,
            'last_error' => $reason,
        ]);

        Log::warning('Shipment needs review.', [
            'fulfillment_order_id' => $shipment->fulfillment_order_id,
            'shipment' => $shipment->shipment_key,
            'reason' => $reason,
        ]);
    }

    public function updateOrderStatus(FulfillmentOrder $order): void
    {
        $statuses = $order->shipments()->pluck('status');

        if ($statuses->contains(FulfillmentShipment::NEEDS_REVIEW)) {
            $order->update(['status' => 'needs_review']);

            return;
        }

        if (! $statuses->contains(FulfillmentShipment::FULFILLED)) {
            return;
        }

        try {
            $state = $this->shopify->getFulfillmentOrderState(
                $order->shopify_fulfillment_order_id,
                $this->tokens->getToken()->id
            );
        } catch (Throwable $exception) {
            // Only the label is affected; the daily check corrects it.
            Log::warning('Unable to refresh the fulfillment order status.', [
                'fulfillment_order_id' => $order->id,
                'error' => $exception->getMessage(),
            ]);

            return;
        }

        $remaining = collect($state['line_items'])->sum('remainingQuantity');

        $order->update(['status' => $remaining > 0 ? 'partially_shipped' : 'shipped']);
    }

    private function findRecorded(FulfillmentOrder $order, array $package, string $key): ?FulfillmentShipment
    {
        $shipments = $order->shipments()->get();

        if ($found = $shipments->firstWhere('shipment_key', $key)) {
            return $found;
        }

        if ($package['kind'] === 'replacement') {
            $items = ShipmentNormalizer::quantities($package['shipped_skus']);

            $incomplete = $shipments->first(
                fn (FulfillmentShipment $shipment) => $this->isIncompleteReplacement($shipment)
                    && in_array(ShipmentNormalizer::quantities($shipment->shipped_skus), [[], $items], true)
            );

            if ($incomplete) {
                return $incomplete;
            }
        }

        // The same package, when either side is still missing its number.
        return $shipments->first(
            fn (FulfillmentShipment $shipment) => ($package['number'] === null || $shipment->shipment_number === null)
                && array_intersect($package['tracking']['numbers'], $shipment->tracking_numbers ?? []) !== []
                && ShipmentNormalizer::quantities($package['shipped_skus']) === ShipmentNormalizer::quantities($shipment->shipped_skus)
        );
    }

    private function isIncompleteReplacement(FulfillmentShipment $shipment): bool
    {
        return $shipment->kind === 'replacement'
            && $shipment->shipment_number === null
            && blank($shipment->tracking_numbers);
    }

    private function recordTracking(FulfillmentShipment $shipment, array $tracking, bool $authoritative): void
    {
        // Missing tracking never erases what is already saved.
        if ($tracking['numbers'] === []) {
            return;
        }

        $previous = $shipment->source_tracking;

        if ($previous !== null && ! $authoritative) {
            return;
        }

        if ($previous !== null && $previous['numbers'] === $tracking['numbers']) {
            $tracking['carrier'] ??= $previous['carrier'];
            $tracking['urls'] = array_map(fn ($url, $old) => $url ?? $old, $tracking['urls'], $previous['urls']);
        }

        $shipment->source_tracking = $tracking;

        // Compare with Fullscript's previous value, not the current one, so a
        // correction made by staff is not undone by unchanged Fullscript data.
        $corrected = $previous === null ? blank($shipment->tracking_numbers) : $previous != $tracking;

        if (! $corrected || $shipment->tracking() == $tracking) {
            return;
        }

        $shipment->changeTracking($tracking, 'fullscript');

        if ($shipment->status === FulfillmentShipment::FULFILLED) {
            $shipment->tracking_synced_at = null;
            $shipment->attempts = 0;
            $shipment->next_attempt_at = now();
        }
    }

    private function recordItems(FulfillmentShipment $shipment, array $items, bool $authoritative): void
    {
        if ($items === [] || ShipmentNormalizer::quantities($items) === ShipmentNormalizer::quantities($shipment->shipped_skus)) {
            return;
        }

        if (blank($shipment->shipped_skus)) {
            $shipment->shipped_skus = $items;
        } elseif ($authoritative && in_array($shipment->status, [FulfillmentShipment::WAITING, FulfillmentShipment::PENDING], true)) {
            $shipment->shipped_skus = $items;
        } elseif ($authoritative && $shipment->status !== FulfillmentShipment::NEEDS_REVIEW) {
            $this->markForReview($shipment, 'Fullscript changed the items of this shipment after it was sent to Shopify.');
        }
    }

    private function isDue(FulfillmentShipment $shipment): bool
    {
        $unfinished = in_array($shipment->status, [FulfillmentShipment::PENDING, FulfillmentShipment::CREATING], true)
            || ($shipment->status === FulfillmentShipment::FULFILLED && $shipment->tracking_synced_at === null);

        return $unfinished && ($shipment->next_attempt_at === null || $shipment->next_attempt_at->isPast());
    }

    private function fulfill(FulfillmentOrder $order, FulfillmentShipment $shipment): void
    {
        if ($shipment->shopify_fulfillment_id) {
            throw new ShipmentNeedsReviewException('This shipment already has a Shopify fulfillment.');
        }

        $tokenId = $this->tokens->getToken()->id;
        $uncertain = $shipment->status === FulfillmentShipment::CREATING;
        $state = $this->shopify->getFulfillmentOrderState($order->shopify_fulfillment_order_id, $tokenId);

        if ($existing = $this->findShopifyFulfillment($shipment, $state, $tokenId)) {
            $this->link($shipment, $existing);

            // The earlier request succeeded, so Shopify already sent the email.
            if ($uncertain && $shipment->notify_customer) {
                $shipment->notified_at ??= now();
            }

            DB::transaction(function () use ($shipment, $existing) {
                // Staff already entered this package: keep that record as history.
                $existing['manual_shipment']?->update([
                    'status' => FulfillmentShipment::MERGED,
                    'shopify_fulfillment_id' => null,
                    'last_error' => "Continued as shipment {$shipment->shipment_key} ({$existing['id']}).",
                ]);

                $shipment->save();
            });

            return;
        }

        if ($uncertain) {
            $this->ensureNoUnknownFulfillment($state);
        }

        $allocations = $this->allocate($shipment, $state['line_items']);

        // Saved first: if anything stops from here on, the next attempt knows
        // that the fulfillment may already exist.
        $shipment->update([
            'line_allocations' => $allocations,
            'status' => FulfillmentShipment::CREATING,
            'next_attempt_at' => now()->addMinutes(2),
        ]);

        $fulfillment = $this->shopify->createFulfillment(
            $order->shopify_fulfillment_order_id,
            $allocations,
            $shipment->notify_customer,
            $tokenId,
            $this->trackingInfo($shipment)
        );

        $this->link($shipment, $fulfillment + ['tracking_numbers' => $shipment->tracking_numbers]);

        if ($shipment->notify_customer) {
            $shipment->notified_at = now();
        }

        $shipment->save();

        Log::info('Shopify fulfillment created for Fullscript package.', [
            'fulfillment_order_id' => $order->id,
            'shipment' => $shipment->shipment_key,
            'shopify_fulfillment_id' => $shipment->shopify_fulfillment_id,
        ]);
    }

    /**
     * After an unclear result, an unknown fulfillment might be ours.
     */
    private function ensureNoUnknownFulfillment(array $state): void
    {
        $active = collect($state['fulfillments'])
            ->whereNotIn('status', self::INACTIVE_FULFILLMENTS)
            ->pluck('id');

        $unknown = $active->diff(
            FulfillmentShipment::whereIn('shopify_fulfillment_id', $active)->pluck('shopify_fulfillment_id')
        );

        if ($unknown->isNotEmpty()) {
            throw new ShipmentNeedsReviewException(
                'An earlier attempt had no clear result and Shopify has an unknown fulfillment: '.$unknown->implode(', ')
            );
        }
    }

    /**
     * Spread the shipped quantities over the unfulfilled Shopify lines.
     */
    private function allocate(FulfillmentShipment $shipment, array $lines): array
    {
        $allocations = [];

        foreach (ShipmentNormalizer::quantities($shipment->shipped_skus) as $sku => $needed) {
            $sku = (string) $sku;

            if ($sku === '' || $needed <= 0) {
                throw new ShipmentNeedsReviewException('Fullscript sent an item without a valid SKU or quantity.');
            }

            foreach ($lines as $line) {
                $quantity = min($needed, (int) ($line['remainingQuantity'] ?? 0));

                if (trim((string) ($line['sku'] ?? '')) !== $sku || $quantity <= 0) {
                    continue;
                }

                $allocations[] = ['id' => $line['id'], 'sku' => $sku, 'quantity' => $quantity];
                $needed -= $quantity;
            }

            if ($needed > 0) {
                throw new ShipmentNeedsReviewException(
                    "SKU {$sku}: Fullscript shipped {$needed} more than Shopify still has unfulfilled."
                );
            }
        }

        return $allocations;
    }

    /**
     * Corrections are sent to Shopify without notifying the customer.
     */
    private function updateShopifyTracking(FulfillmentShipment $shipment): void
    {
        $this->shopify->updateTracking(
            fulfillmentId: $shipment->shopify_fulfillment_id,
            trackingNumber: $shipment->tracking_numbers[0],
            shopifyTokenId: $this->tokens->getToken()->id,
            notifyCustomer: false,
            trackingInfo: $this->trackingInfo($shipment)
        );

        $shipment->update([
            'tracking_synced_at' => now(),
            'attempts' => 0,
            'next_attempt_at' => null,
            'last_error' => null,
        ]);
    }

    /**
     * Build Shopify's FulfillmentTrackingInput.
     */
    private function trackingInfo(FulfillmentShipment $shipment): array
    {
        $numbers = $shipment->tracking_numbers;
        $urls = array_values(array_filter($shipment->tracking_urls ?? []));

        $info = count($numbers) === 1 ? ['number' => $numbers[0]] : ['numbers' => $numbers];

        if (filled($shipment->carrier)) {
            $info['company'] = $shipment->carrier;
        }

        // Shopify pairs URLs with numbers by position, so send all or none.
        if (count($urls) === count($numbers)) {
            $info += count($numbers) === 1 ? ['url' => $urls[0]] : ['urls' => $urls];
        }

        return $info;
    }

    private function recordFailure(FulfillmentShipment $shipment, Throwable $exception): void
    {
        // Drop unsaved changes, for example when saving the result failed.
        $shipment->refresh();

        $attempts = $shipment->attempts + 1;
        $error = Str::limit($exception->getMessage(), 1000);

        Log::error('Shipment could not be sent to Shopify.', [
            'fulfillment_order_id' => $shipment->fulfillment_order_id,
            'shipment' => $shipment->shipment_key,
            'attempt' => $attempts,
            'error' => $error,
        ]);

        $minutes = self::RETRY_MINUTES[$attempts - 1] ?? null;

        if ($minutes === null) {
            $this->markForReview($shipment, 'Stopped after '.$attempts.' failed attempts: '.$error);
            $shipment->fill(['attempts' => $attempts])->save();

            return;
        }

        $shipment->update([
            'attempts' => $attempts,
            'next_attempt_at' => now()->addMinutes($minutes),
            'last_error' => $error,
        ]);
    }
}
