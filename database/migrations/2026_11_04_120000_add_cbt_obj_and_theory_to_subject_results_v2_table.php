<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('subject_results_v2')) {
            Schema::table('subject_results_v2', function (Blueprint $table) {
                if (! Schema::hasColumn('subject_results_v2', 'cbt_obj')) {
                    $table->decimal('cbt_obj', 8, 2)->nullable()->after('ca_total');
                }
                if (! Schema::hasColumn('subject_results_v2', 'theory')) {
                    $table->decimal('theory', 8, 2)->nullable()->after('cbt_obj');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('subject_results_v2')) {
            Schema::table('subject_results_v2', function (Blueprint $table) {
                if (Schema::hasColumn('subject_results_v2', 'theory')) {
                    $table->dropColumn('theory');
                }
                if (Schema::hasColumn('subject_results_v2', 'cbt_obj')) {
                    $table->dropColumn('cbt_obj');
                }
            });
        }
    }
};
