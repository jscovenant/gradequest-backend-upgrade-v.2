<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mobile_push_tokens')) {
            Schema::create('mobile_push_tokens', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('school_id')->nullable()->index();
                $table->unsignedBigInteger('user_id')->index();
                $table->string('expo_push_token', 255)->unique();
                $table->string('platform', 20)->default('android');
                $table->string('device_name', 255)->nullable();
                $table->string('app_version', 40)->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'is_active']);
                $table->index(['school_id', 'is_active']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_push_tokens');
    }
};
