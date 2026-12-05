<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tier_renewal_reservations', fn (Blueprint $table) => $table->timestamp('dispatch_claimed_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('tier_renewal_reservations', fn (Blueprint $table) => $table->dropColumn('dispatch_claimed_at'));
    }
};
