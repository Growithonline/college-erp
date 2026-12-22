<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudentBacklog extends Model
{
    protected $fillable = [
        'institute_id', 'student_id', 'subject_id', 'academic_session_id', 'year_number',
        'promotion_log_id', 'cleared_at', 'cleared_by', 'cleared_promotion_log_id',
    ];

    protected $casts = ['cleared_at' => 'datetime'];

    public function student() { return $this->belongsTo(Student::class); }
    public function subject() { return $this->belongsTo(Subject::class); }
    public function session() { return $this->belongsTo(AcademicSession::class, 'academic_session_id'); }
}
