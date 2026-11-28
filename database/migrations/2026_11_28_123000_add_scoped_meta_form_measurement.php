<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_form_submissions', function (Blueprint $table): void {
            $table->text('meta_fbc')->nullable()->change();
        });

        Schema::create('meta_form_event_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_form_submission_id')->constrained()->cascadeOnDelete();
            $table->string('event_name', 32);
            $table->string('pixel_id', 20);
            $table->timestamp('available_at');
            $table->timestamp('delivered_at')->nullable();
            $table->uuid('lease_token')->nullable()->unique();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamps();
            $table->unique(['sales_form_submission_id', 'event_name', 'pixel_id'], 'meta_form_event_delivery_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_form_event_deliveries');

        // Keep the widened column: rolling back must not truncate click IDs.
    }
};
