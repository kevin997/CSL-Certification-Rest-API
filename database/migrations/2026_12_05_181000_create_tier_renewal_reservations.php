<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tier_renewal_reservations', function (Blueprint $t) {
            $t->foreignId('product_subscription_id')->constrained()->restrictOnDelete();
            $t->foreignId('previous_order_item_id')->constrained('order_items')->restrictOnDelete();
            $t->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $t->unique(['product_subscription_id', 'previous_order_item_id'], 'tier_renewal_once_per_period');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tier_renewal_reservations');
    }
};
