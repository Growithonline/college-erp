<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Subjects a student dropped at session promotion (university rule: a student may drop subjects of the
// next year). One row per dropped subject, kept as the permanent record. Plain columns, no FKs.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_subject_drops')) {
            return;
        }

        Schema::create('student_subject_drops', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('institute_id');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('subject_id');
            $table->unsignedBigInteger('academic_session_id');   // session the subject is dropped for (the new session)
            $table->unsignedSmallInteger('year_number')->nullable();
            $table->unsignedBigInteger('promotion_log_id')->nullable();
            $table->string('dropped_by')->nullable();
            $table->timestamps();

            $table->index(['student_id', 'academic_session_id'], 'idx_subdrop_student_session');
            $table->index('promotion_log_id', 'idx_subdrop_log');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_subject_drops');
    }
};
