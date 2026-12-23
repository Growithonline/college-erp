<?php

namespace App\Models;

use App\Models\Concerns\ResolvesInstitute;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class Student extends Authenticatable
{
    use Notifiable, ResolvesInstitute;

    protected $fillable = [
        'institute_id', 'academic_session_id', 'student_uid', 'institute_form_no',
        'sr_no', 'enrollment_no', 'roll_no', 'exam_form_no', 'uin_no', 'reference_no', 'reference_by',
        'admission_type', 'admission_source', 'admission_source_id',
        'gap_year', 'admission_date', 'submitted_date',
        'name', 'mobile', 'email', 'dob', 'gender',
        'religion', 'category', 'special_category',
        'nationality', 'student_type', 'aadhar_no', 'apaar_no', 'marital_status',
        'father_name', 'father_mobile', 'father_occupation',
        'mother_name', 'mother_mobile', 'mother_occupation',
        'guardian_name', 'guardian_mobile', 'guardian_relation',
        'perm_village', 'perm_post', 'perm_thana', 'perm_district',
        'perm_state', 'perm_pincode', 'perm_address',
        'comm_same_as_perm', 'comm_state', 'comm_district',
        'comm_post', 'comm_thana', 'comm_pincode', 'comm_city', 'comm_address',
        'course_type_id', 'course_stream_id', 'course_part_id', 'fee_plan_id', 'current_semester',
        'photo', 'status',
        'password', 'portal_enabled', 'first_login',
        'login_blocked', 'suspended_until',
        'email_otp_bypass', 'sms_otp_bypass',
        'has_scholarship', 'scholarship_name', 'scholarship_type',
        'scholarship_authority', 'scholarship_applied_date',
        'scholarship_amount', 'scholarship_ref_no',
        'is_quick_admission', 'is_previous_student', 'previous_student_id',
        'is_bulk_import', 'bulk_import_target_status',
        'admitted_by_staff_id', 'admitted_by_type',
        'approved_by_staff_id', 'approved_by_name', 'approved_at', 'approval_notes',
        'status_reason',
    ];

    protected $hidden = ['password'];

    protected $casts = [
        'gap_year'            => 'boolean',
        'is_quick_admission'  => 'boolean',
        'is_previous_student' => 'boolean',
        'is_bulk_import'      => 'boolean',
        'comm_same_as_perm'   => 'boolean',
        'admission_date'    => 'date',
        'submitted_date'    => 'date',
        'dob'               => 'date',
        'has_scholarship'   => 'boolean',
        'scholarship_applied_date' => 'date',
        'scholarship_amount'       => 'decimal:2',
        'approved_at' => 'datetime',
        'portal_enabled'    => 'boolean',
        'login_blocked'     => 'boolean',
        'suspended_until'   => 'date',
        'email_otp_bypass'  => 'boolean',
        'sms_otp_bypass'    => 'boolean',
    ];

    public function isLoginBlocked(): bool
    {
        if ($this->login_blocked) {
            return true;
        }
        return $this->suspended_until && now()->toDateString() <= $this->suspended_until->toDateString();
    }

    // ── Relationships ────────────────────────────────────────────────────
    public function institute()        { return $this->belongsTo(Institute::class); }
    public function session()          { return $this->belongsTo(AcademicSession::class, 'academic_session_id'); }
    public function stream()           { return $this->belongsTo(CourseStream::class, 'course_stream_id'); }
    public function previousStudent()  { return $this->belongsTo(self::class, 'previous_student_id'); }
    // Receipts issued by the institute's previous system (read-only record, not FeeInvoice).
    public function legacyReceipts()   { return $this->hasMany(StudentLegacyReceipt::class); }
    public function coursePart()       { return $this->belongsTo(CoursePart::class, 'course_part_id'); }
    public function feePlan()          { return $this->belongsTo(\App\Models\FeePlan::class); }
    public function admittedBy()       { return $this->belongsTo(\App\Models\StaffMember::class, 'admitted_by_staff_id'); }
    public function approvedByStaff()  { return $this->belongsTo(\App\Models\StaffMember::class, 'approved_by_staff_id'); }

    /** Request keys accepted by the column-wise search (one filter box per table column). */
    public const SEARCH_COLUMN_KEYS = [
        'student_id', 'student_name', 'father_name', 'mother_name', 'mobile',
        'roll_no', 'enrollment_no', 'uin_no', 'course', 'stream',
    ];

    /** Column filters from the request: trimmed, known keys only, at least 2 characters each. */
    public static function searchColumnFilters(\Illuminate\Http\Request $request): array
    {
        $filters = [];
        foreach (self::SEARCH_COLUMN_KEYS as $key) {
            $value = trim((string) $request->input($key, ''));
            if (mb_strlen($value) >= 2) {
                $filters[$key] = mb_substr($value, 0, 100);
            }
        }

        return $filters;
    }

    /** Column-wise search: every filled filter must match its own column (all words, any order). */
    public function scopeSearchColumns($query, array $filters, ?int $sessionId = null)
    {
        $like = fn(string $word) => '%' . addcslashes($word, '%_\\') . '%';
        $words = fn(string $value) => array_slice(array_values(array_filter(preg_split('/\s+/', $value))), 0, 6);

        $simple = [
            'student_id'   => 'student_uid',
            'student_name' => 'name',
            'father_name'  => 'father_name',
            'mother_name'  => 'mother_name',
            'mobile'       => 'mobile',
            'enrollment_no' => 'enrollment_no',
            'uin_no'       => 'uin_no',
        ];

        foreach ($filters as $key => $value) {
            if (isset($simple[$key])) {
                foreach ($words($value) as $word) {
                    $query->where($simple[$key], 'like', $like($word));
                }
            } elseif ($key === 'roll_no') {
                $term = $like($value);
                $query->where(function ($b) use ($term, $sessionId) {
                    $b->where('roll_no', 'like', $term)
                        ->orWhereIn('students.id', fn($q) => $q->from('student_academic_identity')->select('student_id')
                            ->when($sessionId, fn($w) => $w->where('academic_session_id', $sessionId))
                            ->where(fn($w) => $w->where('roll_no', 'like', $term)->orWhere('roll_no_snapshot', 'like', $term)));
                });
            } elseif ($key === 'stream') {
                foreach ($words($value) as $word) {
                    $query->whereIn('course_stream_id', fn($q) => $q->from('course_streams')->select('id')->where('name', 'like', $like($word)));
                }
            } elseif ($key === 'course') {
                foreach ($words($value) as $word) {
                    $query->whereIn('course_stream_id', fn($q) => $q->from('course_streams')->select('id')
                        ->whereIn('course_id', fn($c) => $c->from('courses')->select('id')->where('name', 'like', $like($word))));
                }
            }
        }
    }

    /**
     * Global-style search built for large institutes: every word must match somewhere (any order).
     *
     * Each word is classified first so only the relevant columns are checked:
     *  - digits only      -> mobile / roll / enrollment / UIN / form numbers (indexed prefix match) + student ID
     *  - contains "@"     -> email
     *  - contains "/"     -> student ID / form number
     *  - anything else    -> names, prefix match on the number columns, and course / stream / year names
     * Course / stream / year / identity lookups are uncorrelated sub-selects on small, indexed tables
     * (resolved once) instead of a per-row EXISTS. Pass the session id so identity lookups stay in range.
     */
    public function scopeSearchAnyField($query, string $text, ?int $sessionId = null)
    {
        $words = array_slice(array_values(array_filter(preg_split('/\s+/', trim($text)))), 0, 6);

        $numberColumns = ['mobile', 'father_mobile', 'mother_mobile', 'roll_no', 'enrollment_no',
            'uin_no', 'sr_no', 'exam_form_no', 'institute_form_no', 'reference_no'];

        foreach ($words as $word) {
            $escaped  = addcslashes($word, '%_\\');
            $contains = '%' . $escaped . '%';
            $prefix   = $escaped . '%';

            $query->where(function ($builder) use ($word, $contains, $prefix, $numberColumns, $sessionId) {
                if (ctype_digit($word)) {
                    foreach ($numberColumns as $column) {
                        $builder->orWhere($column, 'like', $prefix);
                    }
                    $builder->orWhere('student_uid', 'like', $contains);
                } elseif (str_contains($word, '@')) {
                    $builder->orWhere('email', 'like', $contains);
                } elseif (str_contains($word, '/')) {
                    $builder->orWhere('student_uid', 'like', $contains)
                        ->orWhere('institute_form_no', 'like', $contains);
                } else {
                    foreach (['name', 'father_name', 'mother_name', 'guardian_name'] as $column) {
                        $builder->orWhere($column, 'like', $contains);
                    }
                    foreach ($numberColumns as $column) {
                        $builder->orWhere($column, 'like', $prefix);
                    }
                    $builder->orWhere('student_uid', 'like', $contains);

                    // Course / stream / year names: resolve to ids once (tiny tables)
                    $builder->orWhereIn('course_stream_id', fn($q) => $q->from('course_streams')->select('id')
                        ->where('name', 'like', $contains)
                        ->orWhereIn('course_id', fn($c) => $c->from('courses')->select('id')->where('name', 'like', $contains)));
                    $builder->orWhereIn('course_part_id', fn($q) => $q->from('course_parts')->select('id')
                        ->where('part_name', 'like', $contains));
                }

                // Per-session roll / form / enrollment numbers (prefix match on indexed columns)
                if (!str_contains($word, '@')) {
                    $builder->orWhereIn('students.id', function ($q) use ($prefix, $sessionId) {
                        $q->from('student_academic_identity')->select('student_id')
                            ->when($sessionId, fn($w) => $w->where('academic_session_id', $sessionId))
                            ->where(function ($w) use ($prefix) {
                                $w->where('roll_no', 'like', $prefix)
                                    ->orWhere('form_no', 'like', $prefix)
                                    ->orWhere('roll_no_snapshot', 'like', $prefix)
                                    ->orWhere('enrollment_no_snapshot', 'like', $prefix);
                            });
                    });
                }
            });
        }
    }

    public function academicIdentities()
    {
        return $this->hasMany(\App\Models\StudentAcademicIdentity::class);
    }

    // Students of a session, including those promoted out of it (they keep a real academic
    // identity row for that session). Loads that identity for applyPromotedDisplay().
    public function scopeInSessionView($query, int $sessionId)
    {
        return $query->where(function ($b) use ($sessionId) {
            $b->where('academic_session_id', $sessionId)
              ->orWhereHas('academicIdentities', fn($q) => $q->where('academic_session_id', $sessionId)->realOnly());
        })->with(['academicIdentities' => fn($q) => $q->where('academic_session_id', $sessionId)
            ->realOnly()->with('coursePart')->orderByDesc('id')]);
    }

    // Year/semester filter. Students still in the viewed session match on their current
    // placement; students promoted out of it match on what they held in that session.
    public function scopeAtYearSemester($query, int $yearNo, int $semNo, ?int $sessionId = null)
    {
        if (!$yearNo && !$semNo) {
            return $query;
        }

        return $query->where(function ($b) use ($yearNo, $semNo, $sessionId) {
            $b->where(function ($c) use ($yearNo, $semNo, $sessionId) {
                if ($sessionId) {
                    $c->where('academic_session_id', $sessionId);
                }
                if ($semNo) {
                    $c->where('current_semester', $semNo);
                }
                if ($yearNo) {
                    $c->whereHas('coursePart', fn($p) => $p->where('year_number', $yearNo));
                }
            });
            if ($sessionId) {
                $b->orWhere(function ($c) use ($yearNo, $semNo, $sessionId) {
                    $c->where('academic_session_id', '!=', $sessionId)
                      ->whereHas('academicIdentities', function ($i) use ($yearNo, $semNo, $sessionId) {
                          $i->where('academic_session_id', $sessionId)->realOnly();
                          if ($semNo) {
                              $i->where('semester_at_time', $semNo);
                          }
                          if ($yearNo) {
                              $i->whereHas('coursePart', fn($p) => $p->where('year_number', $yearNo));
                          }
                      });
                });
            }
        });
    }

    // For a student promoted out of the viewed session: set the display_* attributes
    // (as-of year/semester and the session they moved to). Returns whether it was promoted.
    public function applyPromotedDisplay(int $viewSessionId, $sessionNames): bool
    {
        if ((int) $this->academic_session_id === $viewSessionId) {
            return false;
        }
        $identity = $this->relationLoaded('academicIdentities') ? $this->academicIdentities->first() : null;
        $this->promoted_to_session  = $sessionNames[$this->academic_session_id] ?? null;
        $this->display_session_name = $sessionNames[$viewSessionId] ?? null;
        $this->display_year_label   = $identity?->coursePart?->year_label;
        $this->display_semester     = $identity?->semester_at_time;
        $this->display_year_number  = $identity?->coursePart?->year_number;
        return true;
    }

    public function currentAcademicIdentity()
    {
        return $this->hasOne(\App\Models\StudentAcademicIdentity::class)
                    ->where('academic_session_id', $this->academic_session_id)
                    ->where('semester_at_time', $this->current_semester)
                    ->whereNotIn('source', \App\Models\StudentAcademicIdentity::SNAPSHOT_SOURCES);
    }
    public function educationDetails() { return $this->hasMany(StudentEducationDetail::class); }

    // Backlog subjects (informational, no fee). Pending = not cleared yet.
    public function backlogs()        { return $this->hasMany(StudentBacklog::class); }
    public function pendingBacklogs() { return $this->hasMany(StudentBacklog::class)->whereNull('cleared_at'); }
    public function subjectDrops()    { return $this->hasMany(StudentSubjectDrop::class); }

    // ── Subject Relations ────────────────────────────────────────────────
    public function studentSubjects()
    {
        return $this->hasMany(StudentSubject::class);
    }

    public function subjects()
    {
        return $this->belongsToMany(Subject::class, 'student_subjects')
                    ->withPivot(['year_number', 'subject_role', 'is_auto_included', 'academic_session_id'])
                    ->withTimestamps();
    }

    public function subjectsForSession(int $sessionId)
    {
        return $this->belongsToMany(Subject::class, 'student_subjects')
                    ->wherePivot('academic_session_id', $sessionId)
                    ->withPivot(['year_number', 'subject_role', 'is_auto_included'])
                    ->withTimestamps();
    }

    public function wallets()
    {
        return $this->hasMany(\App\Models\StudentWallet::class);
    }

    public function transportAllocations()
    {
        return $this->hasMany(\App\Models\TransportAllocation::class);
    }

    public function activeTransportAllocation()
    {
        return $this->hasOne(\App\Models\TransportAllocation::class)
            ->where('is_active', true)
            ->latest('id');
    }

    public function transportPayments()
    {
        return $this->hasMany(\App\Models\TransportPayment::class);
    }

    public function libraryMember()
    {
        return $this->hasOne(\App\Models\Library\LibraryMember::class);
    }

    public function academicChangeLogs()
    {
        return $this->hasMany(\App\Models\StudentAcademicChangeLog::class)
            ->latest('id');
    }

    public function admissionDocuments()
    {
        return $this->hasMany(\App\Models\AdmissionDocument::class, 'student_id');
    }
}
