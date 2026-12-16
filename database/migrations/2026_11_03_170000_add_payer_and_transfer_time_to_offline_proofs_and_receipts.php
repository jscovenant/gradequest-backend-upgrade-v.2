<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('offline_payment_proofs')) {
            Schema::table('offline_payment_proofs', function (Blueprint $table) {
                if (!Schema::hasColumn('offline_payment_proofs', 'payment_time')) {
                    $table->string('payment_time', 40)->nullable()->after('payment_date');
                }
            });
        }

        if (Schema::hasTable('payment_receipts')) {
            Schema::table('payment_receipts', function (Blueprint $table) {
                if (!Schema::hasColumn('payment_receipts', 'amount')) {
                    $table->decimal('amount', 12, 2)->nullable()->after('payment_method');
                }
                if (!Schema::hasColumn('payment_receipts', 'payer_name')) {
                    $table->string('payer_name', 150)->nullable()->after('payment_method');
                }
                if (!Schema::hasColumn('payment_receipts', 'payment_date')) {
                    $table->date('payment_date')->nullable()->after('payment_method');
                }
                if (!Schema::hasColumn('payment_receipts', 'payment_time')) {
                    $table->string('payment_time', 40)->nullable()->after('payment_method');
                }
                if (!Schema::hasColumn('payment_receipts', 'reference')) {
                    $table->string('reference', 100)->nullable()->after('payment_method');
                }
                if (!Schema::hasColumn('payment_receipts', 'offline_proof_id')) {
                    $table->unsignedBigInteger('offline_proof_id')->nullable()->index();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('offline_payment_proofs')) {
            Schema::table('offline_payment_proofs', function (Blueprint $table) {
                if (Schema::hasColumn('offline_payment_proofs', 'payment_time')) {
                    $table->dropColumn('payment_time');
                }
            });
        }

        if (Schema::hasTable('payment_receipts')) {
            Schema::table('payment_receipts', function (Blueprint $table) {
                foreach (['amount', 'payer_name', 'payment_date', 'payment_time', 'reference', 'offline_proof_id'] as $col) {
                    if (Schema::hasColumn('payment_receipts', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
