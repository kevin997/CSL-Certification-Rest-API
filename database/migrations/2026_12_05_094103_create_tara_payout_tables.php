<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('tara_payout_destinations', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('type', 30);
            $table->text('identifier');
            $table->text('phone_number');
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
        });

        Schema::create('tara_payouts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('request_id')->unique();
            $table->foreignId('destination_id')->constrained('tara_payout_destinations');
            $table->unsignedBigInteger('amount');
            $table->string('status', 20)->default('pending');
            $table->string('reference', 191)->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tara_payouts');
        Schema::dropIfExists('tara_payout_destinations');
    }
};
