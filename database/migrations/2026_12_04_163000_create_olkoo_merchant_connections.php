<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('olkoo_merchant_connection_requests', function (Blueprint $table): void {
            $table->uuid('state')->primary();
            $table->unsignedBigInteger('environment_id')->index();
            $table->string('actor_id', 64);
            $table->text('encrypted_verifier');
            $table->timestamp('expires_at');
            $table->timestamp('completed_at')->nullable();
        });
        Schema::create('olkoo_merchant_connections', function (Blueprint $table): void {
            $table->unsignedBigInteger('environment_id')->primary();
            $table->uuid('channel_id')->unique();
            $table->uuid('business_id');
            $table->uuid('app_id')->unique();
            $table->timestamp('connected_at');
            $table->boolean('checkout_ready')->default(false);
        });
    }

    public function down(): void
    {
        // Association history must survive a code rollback.
    }
};
