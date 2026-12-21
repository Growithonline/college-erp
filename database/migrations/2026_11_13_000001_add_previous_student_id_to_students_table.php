<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Links a new admission to the student record it was started from ("existing student"
// re-admission: BA -> MA, BA -> B.Ed, drop-out returning). Plain indexed column, no FK:
// the old record must never block or cascade.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('students', 'previous_student_id')) {
            Schema::table('students', function (Blueprint $table) {
                $table->unsignedBigInteger('previous_student_id')->nullable()->after('is_previous_student');
                $table->index('previous_student_id', 'idx_stu_prev_student');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('students', 'previous_student_id')) {
            Schema::table('students', function (Blueprint $table) {
                $table->dropIndex('idx_stu_prev_student');
                $table->dropColumn('previous_student_id');
            });
        }
    }
};
