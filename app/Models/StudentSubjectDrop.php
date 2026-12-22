<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudentSubjectDrop extends Model
{
    protected $fillable = [
        'institute_id', 'student_id', 'subject_id', 'academic_session_id', 'year_number',
        'promotion_log_id', 'dropped_by',
    ];

    public function subject() { return $this->belongsTo(Subject::class); }
    public function session() { return $this->belongsTo(AcademicSession::class, 'academic_session_id'); }
}
