<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Only the separate TEST reservation flow may populate these immutable bindings.
        Schema::create('olkoo_pay_test_intents', function (Blueprint $table): void {
            $table->uuid('intent_id')->primary();
            $table->unsignedBigInteger('environment_id');
            $table->unsignedBigInteger('order_id');
            $table->uuid('business_id');
            $table->uuid('application_id');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->unique(['environment_id', 'order_id']);
        });

        Schema::create('olkoo_pay_test_webhook_events', function (Blueprint $table): void {
            $table->uuid('event_id')->primary();
            $table->uuid('intent_id')->unique();
            $table->string('event_type', 48);
            $table->char('body_sha256', 64);
            $table->timestamp('received_at');
            $table->foreign('intent_id')->references('intent_id')->on('olkoo_pay_test_intents')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Never silently delete payment evidence on a deployment rollback.
        throw new LogicException('TEST payment evidence must not be removed by a rollback.');
    }
};
