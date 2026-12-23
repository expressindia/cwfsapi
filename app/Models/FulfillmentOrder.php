<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class FulfillmentOrder extends Model
{
    /** Not sent yet. */
    public const SUBMISSION_PENDING = 'submission_pending';

    /** Being sent to Fullscript; the result is not known. */
    public const SUBMITTING = 'submitting';

    /** Fullscript did not create the order, so it can be sent again. */
    public const SUBMISSION_FAILED = 'submission_failed';

    /** Fullscript has the order; Shopify has not confirmed the acceptance. */
    public const AWAITING_ACCEPTANCE = 'awaiting_acceptance';

    public const SUBMITTED = 'submitted';

    /** A person has to check the submission. It is never sent automatically. */
    public const SUBMISSION_REVIEW = 'submission_review';

    protected $fillable = [
    'shopify_order_id',
    'shopify_order_name',
    'shopify_fulfillment_order_id',
    'shopify_fulfillment_id',
    'fullscript_order_id',
    'status',
    'fullscript_response',
    'tracking_data',
    'shipments_migrated_at',
];

    protected $casts = [
        'fullscript_response' => 'array',
        'tracking_data' => 'array',
        'shipments_migrated_at' => 'datetime',
    ];

    /**
     * Why the submission failed or needs a review.
     */
    public function submissionProblem(): ?string
    {
        return in_array($this->status, [self::SUBMISSION_FAILED, self::SUBMISSION_REVIEW], true)
            ? data_get($this->fullscript_response, 'submission_problem.message', 'Unknown problem.')
            : null;
    }

    /**
     * Find orders by part of the Shopify order number, the start of the
     * Fullscript order ID, a Shopify ID or a tracking number.
     */
    public function scopeSearch(Builder $query, string $search): void
    {
        $escape = fn (string $value) => addcslashes($value, '%_\\');
        $term = $escape(ltrim($search, '#'));

        $query->where(function (Builder $query) use ($search, $term, $escape) {
            $query->where('shopify_order_name', 'like', "%{$term}%")
                ->orWhere('fullscript_order_id', 'like', "{$term}%")
                ->orWhere('shopify_order_id', 'like', '%/'.Str::afterLast($term, '/'))
                ->orWhere('shopify_fulfillment_order_id', 'like', '%/'.Str::afterLast($term, '/'))
                ->orWhereHas('shipments', fn (Builder $query) => $query
                    ->whereJsonContains('tracking_numbers', $search)
                    ->orWhereJsonContains('tracking_numbers', Str::upper($search)));

            // Older orders only have their tracking in tracking_data. Tracking
            // numbers have digits; plain words would match other saved values.
            if (preg_match('/\d/', $search)) {
                $query->orWhere('tracking_data', 'like', '%"'.$escape($search).'"%')
                    ->orWhere('tracking_data', 'like', '%"'.$escape(Str::upper($search)).'"%');
            }
        });
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(FulfillmentShipment::class);
    }

    /**
     * Whether this order has shipment data from before the
     * fulfillment_shipments table that was not migrated yet.
     */
    public function hasUnmigratedShipments(): bool
    {
        return $this->shipments_migrated_at === null
            && (filled($this->shopify_fulfillment_id) || filled($this->tracking_data));
    }
}