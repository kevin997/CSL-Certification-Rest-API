<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_collection_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('gateway_id');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('merchant_id', 191);
            $table->string('provider_reference', 64)->unique();
            $table->text('payment_url')->nullable();
            $table->string('provider_payment_id', 191)->nullable()->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_collection_attempts');
    }
};
