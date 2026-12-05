<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('olkoo_checkout_rail_claims', function (Blueprint $table): void {
            $table->unsignedBigInteger('order_id')->primary();
            $table->unsignedBigInteger('environment_id');
            $table->string('gateway_code', 32);
            $table->timestamp('claimed_at');
        });
        Schema::create('olkoo_pay_live_intents', function (Blueprint $table): void {
            $table->unsignedBigInteger('order_id')->primary();
            $table->unsignedBigInteger('environment_id');
            $table->unsignedBigInteger('transaction_id')->unique();
            $table->uuid('business_id');
            $table->uuid('application_id');
            $table->uuid('consent_reference')->unique();
            $table->uuid('deposit_reference')->nullable()->unique();
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('source_amount_minor');
            $table->char('source_currency', 3);
            $table->unsignedInteger('fx_rate_milli')->nullable();
            $table->char('currency', 3);
            $table->timestamps();
        });
        Schema::create('olkoo_pay_live_receipts', function (Blueprint $table): void {
            $table->uuid('event_id')->primary();
            $table->unsignedBigInteger('order_id')->unique();
            $table->char('body_sha256', 64);
            $table->string('outcome', 16);
            $table->timestamp('received_at');
        });
    }

    public function down(): void
    {
        // Financial evidence is retained through an application rollback.
    }
};
