<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['activities', 'blocks', 'video_contents'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->text('title_html')->nullable();
                $table->mediumText('description_html')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['activities', 'blocks', 'video_contents'] as $table) {
            Schema::table($table, fn (Blueprint $table) => $table->dropColumn(['title_html', 'description_html']));
        }
    }
};
