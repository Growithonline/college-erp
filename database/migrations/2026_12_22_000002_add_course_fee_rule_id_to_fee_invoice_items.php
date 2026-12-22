<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fee_invoice_items', function (Blueprint $table) {
            $table->unsignedBigInteger('course_fee_rule_id')->nullable()->after('item_type')->index();
        });
    }

    public function down(): void
    {
        Schema::table('fee_invoice_items', function (Blueprint $table) {
            $table->dropIndex(['course_fee_rule_id']);
            $table->dropColumn('course_fee_rule_id');
        });
    }
};
