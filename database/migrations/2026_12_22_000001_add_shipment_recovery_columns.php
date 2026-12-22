<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhook_events', function (Blueprint $table) {
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->text('last_error')->nullable();
        });

        Schema::table('fulfillment_orders', function (Blueprint $table) {
            $table->timestamp('shipments_migrated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('webhook_events', function (Blueprint $table) {
            $table->dropIndex(['next_attempt_at']);
            $table->dropColumn(['attempts', 'next_attempt_at', 'last_error']);
        });

        Schema::table('fulfillment_orders', function (Blueprint $table) {
            $table->dropColumn('shipments_migrated_at');
        });
    }
};
