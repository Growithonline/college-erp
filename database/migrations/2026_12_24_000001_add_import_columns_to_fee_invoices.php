<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Marks fee invoices that were brought in from the previous system ("Bring Old Payments").
// import_receipt_no is the old receipt number — unique per student, so re-uploading the same file
// can never create a second invoice for the same receipt.
return new class extends Migration {
    public function up(): void
    {
        Schema::table('fee_invoices', function (Blueprint $table) {
            $table->string('import_batch', 40)->nullable()->after('remarks');
            $table->string('import_receipt_no', 100)->nullable()->after('import_batch');
            $table->index('import_batch', 'fi_import_batch_idx');
            $table->unique(['institute_id', 'student_id', 'import_receipt_no'], 'fi_import_receipt_unique');
        });
    }

    public function down(): void
    {
        Schema::table('fee_invoices', function (Blueprint $table) {
            $table->dropUnique('fi_import_receipt_unique');
            $table->dropIndex('fi_import_batch_idx');
            $table->dropColumn(['import_batch', 'import_receipt_no']);
        });
    }
};
