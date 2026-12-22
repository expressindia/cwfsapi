<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One Fullscript package and the Shopify fulfillment created for it.
 */
class FulfillmentShipment extends Model
{
    /** Not shipped yet, incomplete, or held until old shipments are migrated. */
    public const WAITING = 'waiting';

    /** Ready for a Shopify fulfillment. */
    public const PENDING = 'pending';

    /** Shopify was asked to create the fulfillment; the outcome may be unknown. */
    public const CREATING = 'creating';

    public const FULFILLED = 'fulfilled';

    /** Stopped until a person checks it. */
    public const NEEDS_REVIEW = 'needs_review';

    /** Entered by staff and later taken over by the matching Fullscript package. */
    public const MERGED = 'merged';

    protected $guarded = ['id'];

    protected $attributes = [
        'kind' => 'normal',
        'source' => 'fullscript',
        'status' => self::WAITING,
        'notify_customer' => true,
        'attempts' => 0,
    ];

    protected $casts = [
        'tracking_numbers' => 'array',
        'tracking_urls' => 'array',
        'source_tracking' => 'array',
        'tracking_history' => 'array',
        'shipped_skus' => 'array',
        'line_allocations' => 'array',
        'raw_payload' => 'array',
        'notify_customer' => 'boolean',
        'notified_at' => 'datetime',
        'tracking_synced_at' => 'datetime',
        'shipped_at' => 'datetime',
        'delivered_at' => 'datetime',
        'next_attempt_at' => 'datetime',
    ];

    public function fulfillmentOrder(): BelongsTo
    {
        return $this->belongsTo(FulfillmentOrder::class);
    }

    /**
     * Tracking details in one comparable shape.
     */
    public function tracking(): array
    {
        return [
            'carrier' => $this->carrier,
            'numbers' => $this->tracking_numbers ?? [],
            'urls' => $this->tracking_urls ?? [],
        ];
    }

    /**
     * Replace the tracking details, keeping the previous ones in the history.
     */
    public function changeTracking(array $tracking, string $changedBy): void
    {
        if ($this->tracking() == $tracking) {
            return;
        }

        if (filled($this->tracking_numbers)) {
            $this->tracking_history = [
                ...($this->tracking_history ?? []),
                [...$this->tracking(), 'replaced_at' => now()->toIso8601String(), 'replaced_by' => $changedBy],
            ];
        }

        $this->carrier = $tracking['carrier'];
        $this->tracking_numbers = $tracking['numbers'];
        $this->tracking_urls = $tracking['urls'];
    }

    public function isReady(): bool
    {
        $state = strtolower((string) ($this->raw_payload['state'] ?? ''));

        if (str_starts_with($state, 'cancel')) {
            return false;
        }

        return ($this->shipped_at || $this->delivered_at || in_array($state, ['shipped', 'delivered'], true))
            && filled($this->tracking_numbers)
            && filled($this->shipped_skus);
    }
}
