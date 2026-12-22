<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FulfillmentOrder extends Model
{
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