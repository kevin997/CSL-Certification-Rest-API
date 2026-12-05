<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_form_tier_intents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('environment_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_form_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('course_product_plan_id')->constrained()->restrictOnDelete();
            $table->json('terms');
            $table->text('encrypted_answers')->nullable();
            $table->timestamp('expires_at');
            $table->foreignId('order_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_form_tier_intents');
    }
};
