<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_attachment_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->string('hostname', 253)->unique();
            $table->string('status', 32)->default('pending');
            $table->json('dns_records')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_attempt_at'], 'domain_attachment_schedule');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_attachment_requests');
    }
};
