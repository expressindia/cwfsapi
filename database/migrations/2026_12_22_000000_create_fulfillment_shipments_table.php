<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per Fullscript package.
     */
    public function up(): void
    {
        Schema::create('fulfillment_shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fulfillment_order_id')->constrained()->restrictOnDelete();

            // Shipment number, or a fallback when Fullscript does not send one.
            $table->string('shipment_key');
            $table->string('shipment_number')->nullable();
            $table->string('kind')->default('normal');
            $table->string('source')->default('fullscript');
            $table->string('status')->default('waiting');

            $table->string('carrier')->nullable();
            $table->json('tracking_numbers')->nullable();
            $table->json('tracking_urls')->nullable();
            // Last tracking received from Fullscript, so manual corrections are kept.
            $table->json('source_tracking')->nullable();
            $table->json('tracking_history')->nullable();

            $table->json('shipped_skus')->nullable();
            $table->json('line_allocations')->nullable();
            $table->string('shopify_fulfillment_id')->nullable()->unique();

            $table->boolean('notify_customer')->default(true);
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('tracking_synced_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();

            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->text('last_error')->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->unique(['fulfillment_order_id', 'shipment_key'], 'fulfillment_shipments_order_key_unique');
            $table->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fulfillment_shipments');
    }
};
