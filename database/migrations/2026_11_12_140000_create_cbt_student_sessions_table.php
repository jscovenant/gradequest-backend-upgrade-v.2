<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('cbt_student_sessions')) {
            Schema::create('cbt_student_sessions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('school_id')->nullable()->index();
                $table->unsignedBigInteger('student_id')->index();
                $table->string('student_reg_no', 80)->index();
                $table->string('session_token', 100)->unique();
                $table->string('delivery_mode', 20)->default('offline')->index();
                $table->string('device_fingerprint', 255)->nullable();
                $table->string('device_name', 255)->nullable();
                $table->string('ip_address', 80)->nullable();
                $table->text('user_agent')->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->timestamp('login_at');
                $table->timestamp('last_activity_at');
                $table->timestamp('released_at')->nullable();
                $table->string('release_reason', 100)->nullable();
                $table->string('released_by', 100)->nullable();
                $table->timestamps();

                $table->index(['student_id', 'is_active']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cbt_student_sessions');
    }
};
