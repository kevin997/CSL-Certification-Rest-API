<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('enrollments', fn (Blueprint $t) => $t->boolean('subscription_only')->default(false));
        Schema::create('paid_course_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('environment_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('course_id')->constrained();
            $table->foreignId('order_item_id')->constrained();
            $table->foreignId('transaction_id')->constrained();
            $table->foreignId('product_subscription_id')->constrained();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->unique(['order_item_id','course_id']);
            $table->index(['environment_id','user_id','course_id','ends_at'], 'paid_course_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paid_course_periods');
        Schema::table('enrollments', fn (Blueprint $t) => $t->dropColumn('subscription_only'));
    }
};
