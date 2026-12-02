<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('measurement_destinations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 24);
            $table->string('destination_id', 64);
            $table->string('name', 100);
            $table->json('events');
            $table->text('access_token');
            $table->timestamps();
            $table->unique(['environment_id', 'provider', 'destination_id'], 'measurement_destinations_identity_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('measurement_destinations');
    }
};
