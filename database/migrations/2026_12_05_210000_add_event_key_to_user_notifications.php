<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('user_notifications', function (Blueprint $table) {
            $table->string('event_key', 100)->nullable();
            $table->unique(['environment_id', 'user_id', 'event_key'], 'inbox_recipient_event_unique');
        });
    }

    public function down(): void
    {
        Schema::table('user_notifications', function (Blueprint $table) {
            $table->dropUnique('inbox_recipient_event_unique');
            $table->dropColumn('event_key');
        });
    }
};
