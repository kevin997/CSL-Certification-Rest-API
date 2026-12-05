<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_product_plans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->string('name', 100);
            $t->string('description', 500)->nullable();
            $t->json('features');
            $t->boolean('recommended')->default(false);
            $t->decimal('price', 14, 2);
            $t->char('currency', 3);
            $t->string('interval', 12);
            $t->unsignedSmallInteger('interval_count')->default(1);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->index(['product_id', 'active']);
        });
        // Legacy purchases keep NULL. Once billing is enabled, keep the agreed
        // terms on each line rather than looking up current prices on renewal.
        Schema::table('order_items', function (Blueprint $t) {
            $t->foreignId('course_product_plan_id')->nullable()->constrained('course_product_plans')->restrictOnDelete();
            $t->json('course_product_plan_terms')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $t) {
            $t->dropConstrainedForeignId('course_product_plan_id');
            $t->dropColumn('course_product_plan_terms');
        });
        Schema::dropIfExists('course_product_plans');
    }
};
