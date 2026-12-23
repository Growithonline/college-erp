<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Receipts issued by an institute's PREVIOUS system, kept as a read-only record against the
// student (see StudentLegacyReceipt). Deliberately NOT FeeInvoice rows: the money was collected
// long before this ERP, so nothing here touches wallets, journals, reports or receipt numbering.
// Plain columns, no FKs — this record must never block student/session changes.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_legacy_receipts')) {
            return;
        }

        Schema::create('student_legacy_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('institute_id');
            $table->unsignedBigInteger('student_id');
            $table->string('receipt_no', 100);
            $table->date('receipt_date')->nullable();
            $table->string('payment_mode', 60)->nullable();
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->decimal('discount', 12, 2)->default(0);
            $table->decimal('fine', 12, 2)->default(0);
            $table->string('fee_center', 150)->nullable();
            $table->string('session_name', 60)->nullable();            // text exactly as in the old system ("2026-27")
            $table->unsignedBigInteger('academic_session_id')->nullable(); // set when the name matches one of our sessions
            $table->string('period', 60)->nullable();                  // optional: "Semester 2", "Year 1", "Term 3", "Jan"…
            $table->string('class_name', 150)->nullable();
            $table->text('description')->nullable();
            $table->string('submitted_by', 150)->nullable();
            $table->string('import_batch', 40);
            $table->string('source_file', 190)->nullable();
            $table->string('imported_by', 150)->nullable();
            $table->json('raw')->nullable();                           // the original row, for audit
            $table->timestamps();

            // Re-uploading the same file can never create a second copy of a receipt.
            $table->unique(['institute_id', 'student_id', 'receipt_no'], 'slr_unique_receipt');
            $table->index(['student_id', 'receipt_date'], 'slr_student_date');
            $table->index(['institute_id', 'import_batch'], 'slr_batch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_legacy_receipts');
    }
};
