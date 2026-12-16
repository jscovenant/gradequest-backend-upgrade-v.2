<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cbt_questions') && ! Schema::hasColumn('cbt_questions', 'sub_questions')) {
            Schema::table('cbt_questions', function (Blueprint $table) {
                $table->json('sub_questions')->nullable()->after('metadata');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cbt_questions') && Schema::hasColumn('cbt_questions', 'sub_questions')) {
            Schema::table('cbt_questions', function (Blueprint $table) {
                $table->dropColumn('sub_questions');
            });
        }
    }
};
