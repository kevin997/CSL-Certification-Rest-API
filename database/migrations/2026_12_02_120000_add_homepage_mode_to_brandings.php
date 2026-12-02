<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brandings', function (Blueprint $table): void {
            // Null preserves the existing landing-page choice without a backfill.
            $table->string('homepage_mode', 12)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('brandings', function (Blueprint $table): void {
            $table->dropColumn('homepage_mode');
        });
    }
};
