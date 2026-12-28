<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('expense_vendor_work_order_transactions', 'is_settlement')) {
            return;
        }
        Schema::table('expense_vendor_work_order_transactions', function (Blueprint $table) {
            // Marks a debit that only writes off unused budget (no money paid, no expense).
            $table->boolean('is_settlement')->default(false)->after('type');
        });
    }

    public function down(): void
    {
        Schema::table('expense_vendor_work_order_transactions', function (Blueprint $table) {
            $table->dropColumn('is_settlement');
        });
    }
};
