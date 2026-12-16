<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('offline_payment_proofs')) {
            Schema::create('offline_payment_proofs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('school_id')->index();
                $table->unsignedBigInteger('parent_id')->index();
                $table->unsignedBigInteger('student_id')->index();
                $table->unsignedBigInteger('student_fee_id')->nullable()->index();
                $table->unsignedBigInteger('term_id')->nullable();
                $table->unsignedBigInteger('session_id')->nullable();
                $table->decimal('amount', 12, 2);
                $table->string('installment_label', 100)->nullable();
                $table->date('payment_date');
                $table->string('reference', 100)->nullable()->index();
                $table->string('bank_name', 100)->nullable();
                $table->string('account_number', 50)->nullable();
                $table->string('payer_name', 150)->nullable();
                $table->string('payer_phone', 50)->nullable();
                $table->longText('proof_image')->nullable();
                $table->text('notes')->nullable();
                $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending')->index();
                $table->text('rejection_reason')->nullable();
                $table->unsignedBigInteger('verified_by')->nullable()->index();
                $table->timestamp('verified_at')->nullable();
                $table->unsignedBigInteger('payment_id')->nullable()->index();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_payment_proofs');
    }
};
