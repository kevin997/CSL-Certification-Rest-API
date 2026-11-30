<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('study_room_completion_receipts', function (Blueprint $table) {
            $table->foreignId('enrollment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('activity_id')->constrained()->cascadeOnDelete();
            $table->uuid('event_id');
            $table->timestamp('created_at');
            $table->primary(['enrollment_id', 'activity_id', 'event_id'], 'study_room_completion_receipts_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('study_room_completion_receipts');
    }
};
