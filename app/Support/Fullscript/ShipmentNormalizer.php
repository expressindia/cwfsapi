<?php

namespace App\Support\Fullscript;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Converts Fullscript shipment data into one consistent array per package.
 */
class ShipmentNormalizer
{
    /**
     * Packages from GET /fulfillment/orders/{id}.
     */
    public function fromOrder(array $response): array
    {
        $order = $response['order'] ?? $response;
        $packages = [];

        foreach (['shipments' => 'normal', 'replacement_shipments' => 'replacement'] as $field => $kind) {
            foreach ($this->rows($order[$field] ?? []) as $shipment) {
                // A replacement has its own list with one or more packages.
                $rows = isset($shipment['shipments']) ? $this->rows($shipment['shipments']) : [$shipment];

                foreach ($rows as $row) {
                    $packages[] = $this->package($row, $kind);
                }
            }
        }

        return $packages;
    }

    /**
     * Packages from a fulfillment.shipment.* webhook event.
     */
    public function fromEvent(array $event): array
    {
        $shipment = $event['data']['fulfillment_shipment'] ?? null;

        if (! is_array($shipment)) {
            return [];
        }

        $delivered = ($event['type'] ?? null) === 'fulfillment.shipment.delivered';
        $eventTime = $event['created_at'] ?? now()->toIso8601String();
        $shippedAt = $shipment['shipped_at'] ?? ($delivered ? null : $eventTime);
        $deliveredAt = $shipment['delivered_at'] ?? ($delivered ? $eventTime : null);

        $nested = $this->rows($shipment['shipments'] ?? []);

        // The usual format: the event describes a single package.
        if ($nested === []) {
            return [$this->package(['shipped_at' => $shippedAt, 'delivered_at' => $deliveredAt] + $shipment)];
        }

        // Alternative format: several packages in shipments[]. The outer number,
        // tracking and SKUs only belong to a package when there is exactly one.
        $shared = ['shipped_at' => $shippedAt, 'delivered_at' => $deliveredAt];

        if (count($nested) === 1) {
            $shared += array_intersect_key($shipment, array_flip([
                'number', 'carrier', 'tracking_number', 'tracking_url', 'shipped_skus',
            ]));
        }

        return array_map(
            fn (array $row) => $this->package(array_filter($row, fn ($value) => $value !== null) + $shared),
            $nested
        );
    }

    /**
     * Total quantity per SKU, so two item lists can be compared.
     */
    public static function quantities(?array $items): array
    {
        $quantities = [];

        foreach ($items ?? [] as $item) {
            $sku = trim((string) ($item['sku'] ?? ''));
            $quantities[$sku] = ($quantities[$sku] ?? 0) + (int) ($item['quantity'] ?? 0);
        }

        ksort($quantities);

        return $quantities;
    }

    /**
     * Key for a package that has neither a shipment number nor tracking yet.
     */
    public static function fallbackKey(array $package): string
    {
        $prefix = $package['kind'] === 'replacement' ? 'replacement:' : 'unidentified:';

        return $prefix.sha1(json_encode($package['shipped_skus']));
    }

    private function package(array $data, string $kind = 'normal'): array
    {
        $tracking = $this->tracking($data);
        $number = trim((string) ($data['number'] ?? '')) ?: null;

        $items = $this->rows($data['lineItems'] ?? $data['line_items'] ?? $data['shipped_skus'] ?? []);
        $skus = [];

        foreach (self::quantities($items) as $sku => $quantity) {
            $skus[] = ['sku' => (string) $sku, 'quantity' => $quantity];
        }

        return [
            'key' => match (true) {
                $number !== null => $number,
                $tracking['numbers'] !== [] => 'tracking:'.implode(',', $tracking['numbers']),
                default => null,
            },
            'number' => $number,
            'kind' => $kind,
            'tracking' => $tracking,
            'shipped_skus' => $skus,
            'shipped_at' => $this->date($data['shipped_at'] ?? null),
            'delivered_at' => $this->date($data['delivered_at'] ?? null),
            'raw' => $data,
        ];
    }

    private function tracking(array $data): array
    {
        $rows = $this->rows($data['shipmentTracking'] ?? $data['shipment_tracking'] ?? []);

        if ($rows === []) {
            $rows = [$data];
        }

        $carrier = null;
        $numbers = [];
        $urls = [];

        foreach ($rows as $row) {
            $number = trim((string) ($row['trackingNumber'] ?? $row['tracking_number'] ?? ''));

            if ($number === '' || in_array($number, $numbers, true)) {
                continue;
            }

            $numbers[] = $number;
            $urls[] = $this->url($row['trackingUrl'] ?? $row['tracking_url'] ?? null);
            $carrier ??= $this->carrier($row['carrier'] ?? $data['carrier'] ?? null);
        }

        return ['carrier' => $carrier, 'numbers' => $numbers, 'urls' => $urls];
    }

    /**
     * Shopify only recognizes carrier names with its exact spelling.
     */
    private function carrier(?string $carrier): ?string
    {
        $carrier = trim((string) $carrier);

        if ($carrier === '') {
            return null;
        }

        $simplify = fn (string $name) => preg_replace('/[^a-z0-9]/', '', Str::lower($name));

        foreach (config('shopify.tracking_carriers', []) as $known) {
            if ($simplify($known) === $simplify($carrier)) {
                return $known;
            }
        }

        return $carrier;
    }

    private function url(mixed $url): ?string
    {
        return is_string($url) && Str::isUrl($url, ['http', 'https']) ? $url : null;
    }

    private function date(mixed $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    private function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
