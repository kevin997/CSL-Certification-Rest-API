<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('meta_purchase_recovery_state', 'subscribe_started_at')) {
            Schema::table('meta_purchase_recovery_state', function (Blueprint $table) {
                $table->timestamp('subscribe_started_at')->nullable();
            });
        }
        // Older workers claim Purchase rows by order and pixel only. A separate
        // ledger keeps both event types isolated during rollout and rollback.
        if (! Schema::hasTable('meta_subscribe_deliveries')) {
            Schema::create('meta_subscribe_deliveries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('order_id')->constrained()->cascadeOnDelete();
                $table->string('pixel_id', 20);
                $table->timestamp('event_time');
                $table->unsignedInteger('attempts')->default(0);
                $table->timestamp('available_at');
                $table->uuid('lease_token')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->unsignedSmallInteger('last_http_status')->nullable();
                $table->unsignedInteger('last_error_code')->nullable();
                $table->timestamps();
                $table->unique(['order_id', 'pixel_id']);
                $table->index(['delivered_at', 'available_at']);
            });
        }
        DB::table('meta_purchase_recovery_state')->where('id', 1)->whereNull('subscribe_started_at')
            ->update(['subscribe_started_at' => now()]);
    }

    public function down(): void
    {
        // Keep event delivery history and its uniqueness through code rollbacks.
    }
};
