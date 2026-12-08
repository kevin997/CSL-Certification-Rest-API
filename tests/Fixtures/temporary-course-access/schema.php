<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('temporary_course_access', function (Blueprint $table) {
            $table->char('reference', 20)->primary();
            $table->unsignedBigInteger('environment_id');
            $table->string('host', 253);
            $table->char('browser_digest', 64);
            $table->unsignedBigInteger('request_expires')->index();
            $table->unsignedBigInteger('issuer_id')->nullable();
            $table->unsignedBigInteger('enrollment_id')->nullable();
            $table->unsignedBigInteger('learner_id')->nullable();
            $table->unsignedBigInteger('course_id')->nullable();
            $table->char('code_digest', 64)->nullable();
            $table->unsignedBigInteger('approval_expires')->nullable();
            $table->unsignedBigInteger('grant_expires')->nullable()->index();
            $table->boolean('revoked')->default(false);
            $table->unsignedTinyInteger('attempts')->default(0);
        });

        Schema::create('temporary_course_access_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('reference', 20)->index();
            $table->unsignedBigInteger('environment_id')->index();
            $table->unsignedBigInteger('instructor_id');
            $table->unsignedBigInteger('enrollment_id');
            $table->unsignedBigInteger('learner_id');
            $table->unsignedBigInteger('course_id');
            $table->string('action', 20);
            $table->unsignedBigInteger('occurred_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('temporary_course_access_events');
        Schema::dropIfExists('temporary_course_access');
    }
};
