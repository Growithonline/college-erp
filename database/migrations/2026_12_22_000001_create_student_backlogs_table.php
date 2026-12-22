<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// One row per subject a student carries a backlog in. Recorded by a "Backlog" promotion outcome,
// closed (cleared_at set) from a later promotion. Informational only: no fee is attached to it.
// Plain columns, no FKs: promotion logs / subjects must never be blocked by this record.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_backlogs')) {
            return;
        }

        Schema::create('student_backlogs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('institute_id');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('subject_id');
            $table->unsignedBigInteger('academic_session_id')->nullable();   // session the backlog was recorded in
            $table->unsignedSmallInteger('year_number')->nullable();
            $table->unsignedBigInteger('promotion_log_id')->nullable();      // promotion that recorded it
            $table->timestamp('cleared_at')->nullable();
            $table->string('cleared_by')->nullable();
            $table->unsignedBigInteger('cleared_promotion_log_id')->nullable(); // promotion that cleared it
            $table->timestamps();

            $table->index(['student_id', 'cleared_at'], 'idx_backlog_student_open');
            $table->index('promotion_log_id', 'idx_backlog_log');
            $table->index('cleared_promotion_log_id', 'idx_backlog_cleared_log');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_backlogs');
    }
};
