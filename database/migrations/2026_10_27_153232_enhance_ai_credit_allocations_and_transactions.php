<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('school_staff_ai_credit_allocations')) {
            Schema::table('school_staff_ai_credit_allocations', function (Blueprint $table) {
                if (! Schema::hasColumn('school_staff_ai_credit_allocations', 'personal_credits')) {
                    $table->unsignedInteger('personal_credits')->default(0)->after('used_credits');
                }
                if (! Schema::hasColumn('school_staff_ai_credit_allocations', 'personal_used_credits')) {
                    $table->unsignedInteger('personal_used_credits')->default(0)->after('personal_credits');
                }
            });
        }

        if (Schema::hasTable('ai_credit_transactions')) {
            Schema::table('ai_credit_transactions', function (Blueprint $table) {
                if (! Schema::hasColumn('ai_credit_transactions', 'status')) {
                    $table->string('status', 30)->default('completed')->after('type');
                }
                if (! Schema::hasColumn('ai_credit_transactions', 'source')) {
                    $table->string('source', 40)->nullable()->after('status');
                }
                if (! Schema::hasColumn('ai_credit_transactions', 'refund_reference')) {
                    $table->string('refund_reference', 255)->nullable()->after('reference');
                }
                if (! Schema::hasColumn('ai_credit_transactions', 'failure_reason')) {
                    $table->text('failure_reason')->nullable()->after('metadata');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('school_staff_ai_credit_allocations')) {
            Schema::table('school_staff_ai_credit_allocations', function (Blueprint $table) {
                $columns = [];
                if (Schema::hasColumn('school_staff_ai_credit_allocations', 'personal_credits')) {
                    $columns[] = 'personal_credits';
                }
                if (Schema::hasColumn('school_staff_ai_credit_allocations', 'personal_used_credits')) {
                    $columns[] = 'personal_used_credits';
                }
                if (! empty($columns)) {
                    $table->dropColumn($columns);
                }
            });
        }

        if (Schema::hasTable('ai_credit_transactions')) {
            Schema::table('ai_credit_transactions', function (Blueprint $table) {
                $columns = [];
                if (Schema::hasColumn('ai_credit_transactions', 'status')) {
                    $columns[] = 'status';
                }
                if (Schema::hasColumn('ai_credit_transactions', 'source')) {
                    $columns[] = 'source';
                }
                if (Schema::hasColumn('ai_credit_transactions', 'refund_reference')) {
                    $columns[] = 'refund_reference';
                }
                if (Schema::hasColumn('ai_credit_transactions', 'failure_reason')) {
                    $columns[] = 'failure_reason';
                }
                if (! empty($columns)) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
