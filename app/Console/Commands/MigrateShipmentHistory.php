<?php

namespace App\Console\Commands;

use App\Exceptions\ShipmentNeedsReviewException;
use App\Models\FulfillmentOrder;
use App\Models\FulfillmentShipment;
use App\Services\Fulfillment\ShipmentSyncService;
use App\Services\Fullscript\FullscriptFulfillmentService;
use App\Services\Shopify\ShopifyAccessTokenService;
use App\Services\Shopify\ShopifyFulfillmentService;
use App\Support\Fullscript\ShipmentNormalizer;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Copies shipments from before the fulfillment_shipments table into it.
 *
 * It only reads from Shopify and Fullscript. Without --apply it also
 * changes nothing in the database.
 */
class MigrateShipmentHistory extends Command
{
    use ConfirmableTrait;

    protected $signature = 'shipments:migrate-history
        {--apply : Save the result; without this option only a preview is shown}
        {--order= : Only this fulfillment order, by its local ID}
        {--force : Run --apply in production without asking}';

    protected $description = 'Preview or apply the migration of existing shipments. Never changes Shopify or notifies customers.';

    public function __construct(
        protected ShipmentSyncService $shipments,
        protected FullscriptFulfillmentService $fullscript,
        protected ShopifyFulfillmentService $shopify,
        protected ShopifyAccessTokenService $tokens,
        protected ShipmentNormalizer $normalizer
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        if ($apply && ! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $rows = [];
        $failed = 0;

        FulfillmentOrder::query()
            ->whereNull('shipments_migrated_at')
            ->where(fn (Builder $query) => $query
                ->whereNotNull('shopify_fulfillment_id')
                ->orWhereNotNull('tracking_data'))
            ->when($this->option('order'), fn (Builder $query, $id) => $query->whereKey($id))
            ->eachById(function (FulfillmentOrder $order) use ($apply, &$rows, &$failed) {
                try {
                    $planned = $this->plan($order);

                    if ($apply) {
                        $this->apply($order, $planned);
                    }
                } catch (Throwable $exception) {
                    $failed++;
                    $rows[] = [$order->id, $order->shopify_order_name, '-', '-', 'not migrated', $exception->getMessage()];

                    return;
                }

                foreach ($planned as $shipment) {
                    $rows[] = [
                        $order->id,
                        $order->shopify_order_name,
                        $shipment->shipment_key,
                        implode(', ', $shipment->tracking_numbers ?? []),
                        $shipment->status,
                        $shipment->last_error ?? $shipment->shopify_fulfillment_id,
                    ];
                }
            });

        $this->table(['ID', 'Order', 'Shipment', 'Tracking', 'Result', 'Details'], $rows);
        $this->info($apply ? 'Saved.' : 'Preview only: nothing was changed. Add --apply to save this result.');

        if ($failed > 0) {
            $this->warn("{$failed} order(s) could not be checked. They stay unchanged and can be migrated later.");
        }

        return self::SUCCESS;
    }

    /**
     * @return array<int, FulfillmentShipment> Unsaved shipments
     */
    private function plan(FulfillmentOrder $order): array
    {
        $tokenId = $this->tokens->getToken()->id;
        $state = $this->shopify->getFulfillmentOrderState($order->shopify_fulfillment_order_id, $tokenId);

        [$packages, $source] = $this->packages($order);

        $planned = [];
        $explained = [];

        foreach ($packages as $package) {
            $shipment = new FulfillmentShipment([
                'fulfillment_order_id' => $order->id,
                'shipment_key' => $package['key'] ?? 'unidentified:'.sha1(json_encode($package['raw'])),
                'shipment_number' => $package['number'],
                'kind' => $package['kind'],
                'source' => $source,
                'carrier' => $package['tracking']['carrier'],
                'tracking_numbers' => $package['tracking']['numbers'],
                'tracking_urls' => $package['tracking']['urls'],
                'source_tracking' => $package['tracking'],
                'shipped_skus' => $package['shipped_skus'],
                'shipped_at' => $package['shipped_at'],
                'delivered_at' => $package['delivered_at'],
                'raw_payload' => $package['raw'],
            ]);

            $planned[] = $shipment;

            try {
                $existing = $this->matchInShopify($shipment, $state, $tokenId, $explained);
            } catch (ShipmentNeedsReviewException $exception) {
                $this->review($shipment, $exception->getMessage());

                continue;
            }

            if ($existing) {
                $this->shipments->link($shipment, $existing);
                $explained[] = $existing['id'];
            } elseif ($package['kind'] === 'replacement') {
                $this->review($shipment, 'Replacement shipment: its items may already be fulfilled in Shopify.');
            } elseif ($shipment->isReady()) {
                $this->review($shipment, 'Shipped by Fullscript, but this package was not found in Shopify.');
            }

            // Anything else has not shipped yet and continues automatically.
        }

        foreach ($state['fulfillments'] as $fulfillment) {
            if (in_array($fulfillment['id'], $explained, true) || $this->mentioned($planned, $fulfillment['id'])
                || in_array($fulfillment['status'] ?? null, ['CANCELLED', 'ERROR', 'FAILURE'], true)) {
                continue;
            }

            $planned[] = $this->shopifyOnly($order, $fulfillment, $tokenId);
        }

        return $planned;
    }

    /**
     * Current packages from Fullscript, or the saved one when Fullscript
     * no longer knows the order.
     */
    private function packages(FulfillmentOrder $order): array
    {
        if (filled($order->fullscript_order_id)) {
            try {
                $packages = $this->normalizer->fromOrder(
                    $this->fullscript->retrieveOrder((string) $order->fullscript_order_id)
                );

                if ($packages !== []) {
                    return [$packages, 'fullscript'];
                }
            } catch (Throwable $exception) {
                // Any other failure may be temporary, so do not decide now.
                if (! preg_match('/\(HTTP (404|422)\)/', $exception->getMessage())) {
                    throw $exception;
                }
            }
        }

        $saved = $order->tracking_data ?? [];

        if ($saved === []) {
            return [[], 'legacy'];
        }

        return [
            $this->normalizer->fromEvent(['data' => ['fulfillment_shipment' => [
                ...$saved,
                'number' => $saved['shipment_number'] ?? null,
                'shipped_at' => $saved['shipped_at'] ?? $order->updated_at->toIso8601String(),
            ]]]),
            'legacy',
        ];
    }

    private function matchInShopify(FulfillmentShipment $shipment, array $state, int $tokenId, array $explained): ?array
    {
        // One Shopify fulfillment belongs to one package.
        $state['fulfillments'] = array_filter(
            $state['fulfillments'],
            fn (array $fulfillment) => ! in_array($fulfillment['id'], $explained, true)
        );

        return $this->shipments->findShopifyFulfillment($shipment, $state, $tokenId);
    }

    private function shopifyOnly(FulfillmentOrder $order, array $fulfillment, int $tokenId): FulfillmentShipment
    {
        $tracking = collect($fulfillment['trackingInfo'] ?? [])->filter(fn ($info) => filled($info['number'] ?? null));

        return new FulfillmentShipment([
            'fulfillment_order_id' => $order->id,
            'shipment_key' => 'manual:'.$fulfillment['id'],
            'kind' => 'manual',
            'source' => 'shopify',
            'status' => FulfillmentShipment::FULFILLED,
            'carrier' => $tracking->first()['company'] ?? null,
            'tracking_numbers' => $tracking->pluck('number')->values()->all(),
            'tracking_urls' => $tracking->pluck('url')->values()->all(),
            'shipped_skus' => $this->shopify->getFulfillmentItems($fulfillment['id'], $tokenId),
            'shopify_fulfillment_id' => $fulfillment['id'],
            'tracking_synced_at' => now(),
        ]);
    }

    private function review(FulfillmentShipment $shipment, string $reason): void
    {
        $shipment->fill(['status' => FulfillmentShipment::NEEDS_REVIEW, 'last_error' => $reason]);
    }

    private function mentioned(array $planned, string $fulfillmentId): bool
    {
        return collect($planned)->contains(
            fn (FulfillmentShipment $shipment) => str_contains((string) $shipment->last_error, $fulfillmentId.' ')
        );
    }

    /**
     * @param  array<int, FulfillmentShipment>  $planned
     */
    private function apply(FulfillmentOrder $order, array $planned): void
    {
        $saved = $this->shipments->withLock($order, function () use ($order, $planned) {
            DB::transaction(function () use ($order, $planned) {
                foreach ($planned as $shipment) {
                    // These customers were notified before; never do it again.
                    $shipment->notify_customer = $shipment->status === FulfillmentShipment::WAITING;

                    // Replaces the held record of the same package, if any.
                    FulfillmentShipment::updateOrCreate(
                        ['fulfillment_order_id' => $order->id, 'shipment_key' => $shipment->shipment_key],
                        collect($shipment->getAttributes())->keys()
                            ->mapWithKeys(fn (string $key) => [$key => $shipment->$key])
                            ->all()
                    );
                }

                $order->update(['shipments_migrated_at' => now()]);
            });

            $this->shipments->updateOrderStatus($order);
        });

        if (! $saved) {
            throw new ShipmentNeedsReviewException('The order is being processed right now.');
        }
    }
}
