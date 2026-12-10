<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forward_transactional_mail', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('environment_id');
            $table->string('kind', 20);
            $table->unsignedBigInteger('subject_id');
            $table->uuid('event_key')->unique();
            $table->longText('payload')->nullable();
            $table->string('status', 20);
            $table->uuid('relay_message_id')->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('retry_at');
            $table->timestamps();
            $table->unique(['environment_id', 'kind', 'subject_id'], 'forward_mail_identity');
            $table->index(['status', 'retry_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forward_transactional_mail');
    }
};
