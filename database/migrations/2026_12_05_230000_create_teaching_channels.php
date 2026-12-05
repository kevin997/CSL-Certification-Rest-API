<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('teaching_connections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained('environments')->cascadeOnDelete();
            $t->enum('channel', ['whatsapp', 'telegram']);
            // No plaintext provider tokens. Provisioning supplies an encrypted reference.
            $t->text('encrypted_provider_ref')->nullable();
            $t->string('telegram_bot_id', 20)->nullable()->unique();
            $t->unique(['tenant_id', 'channel']);
            $t->unique(['tenant_id', 'id']);
        });
        Schema::create('teaching_binding_claims', function (Blueprint $t) {
            $t->char('token_hash', 64)->primary();
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('connection_id');
            $t->foreignId('learner_id')->constrained('users')->cascadeOnDelete();
            $t->unsignedBigInteger('expires_at')->index();
            $t->unsignedBigInteger('consumed_at')->nullable();
            $t->text('encrypted_peer')->nullable();
            $t->foreign(['tenant_id', 'connection_id'], 'teaching_claim_owner')->references(['tenant_id', 'id'])->on('teaching_connections')->cascadeOnDelete();
        });
        Schema::create('teaching_subscriptions', function (Blueprint $t) {
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('connection_id');
            $t->foreignId('learner_id')->constrained('users')->cascadeOnDelete();
            $t->text('encrypted_peer');
            $t->unsignedBigInteger('opted_in_at');
            $t->primary(['tenant_id', 'connection_id', 'learner_id'], 'teaching_subscription_pk');
            $t->foreign(['tenant_id', 'connection_id'], 'teaching_subscription_owner')->references(['tenant_id', 'id'])->on('teaching_connections')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teaching_subscriptions');
        Schema::dropIfExists('teaching_binding_claims');
        Schema::dropIfExists('teaching_connections');
    }
};
