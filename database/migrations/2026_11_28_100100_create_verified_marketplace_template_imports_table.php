<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verified_marketplace_template_imports', function (Blueprint $table) {
            $table->id();
            // Keep this mapping even if a source or imported template is deleted.
            $table->unsignedBigInteger('buyer_id');
            $table->unsignedBigInteger('source_template_id');
            $table->unsignedBigInteger('destination_environment_id');
            $table->unsignedBigInteger('imported_template_id')->unique('verified_marketplace_import_target');
            $table->string('receipt_id', 128);
            $table->timestamp('created_at');
            $table->unique(['buyer_id', 'source_template_id', 'destination_environment_id'], 'verified_marketplace_import_scope');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verified_marketplace_template_imports');
    }
};
