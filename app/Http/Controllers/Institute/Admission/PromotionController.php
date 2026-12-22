<?php

namespace App\Http\Controllers\Institute\Admission;

use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\Course;
use App\Models\CoursePart;
use App\Models\CourseType;
use App\Models\CourseStream;
use App\Models\CourseStreamSubject;
use App\Models\PromotionLog;
use App\Models\Student;
use App\Models\StudentAcademicIdentity;
use App\Models\StudentBacklog;
use App\Models\StudentEducationDetail;
use App\Models\StudentSubjectDrop;
use App\Models\Subject;
use App\Models\StudentSubject;
use App\Models\StudentTransaction;
use App\Models\StudentWallet;
use App\Models\TransportAllocation;
use App\Http\Controllers\Institute\Master\AdmissionFormController;
use App\Services\AdvanceService;
use App\Services\AuditLogService;
use App\Services\ExcessAdjustmentService;
use App\Services\FeeCalculatorService;
use App\Services\PromotionReviewService;
use App\Services\WalletService;
use App\Support\SimpleSpreadsheet;
use App\Support\StudentSnapshotBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PromotionController extends Controller
{
    private const TERMINAL_STATUSES = ['passed_out', 'backlog', 'failed', 'dropped'];

    // Defense-in-depth: never mass-assignable via bulk correction even if a future
    // admission-form field config collides with one of these Student::$fillable keys.
    private const BULK_CORRECTION_FORBIDDEN_FIELDS = [
        'id', 'institute_id', 'created_at', 'updated_at',
        'password', 'portal_enabled', 'first_login', 'login_blocked', 'suspended_until',
        'email_otp_bypass', 'sms_otp_bypass', 'status', 'status_reason',
        'approved_by_staff_id', 'approved_by_name', 'approved_at', 'approval_notes',
        'admitted_by_staff_id', 'admitted_by_type', 'is_quick_admission', 'fee_plan_id',
    ];

    private const BULK_SKIP = '__bulk_skip__';

    // Values must match the native ENUM columns on the `students` table exactly
    // (see create_students_table migration) — a value that merely looks right
    // fails at insert time with a DB error instead of a friendly message.
    private const BULK_ENUM_OPTIONS = [
        'gender' => ['male', 'female', 'other'],
        'nationality' => ['indian', 'nepali', 'bhutanese', 'sri_lankan', 'others'],
        'religion' => ['hindu', 'muslim', 'sikh', 'christian', 'jain', 'parsi', 'buddhist', 'others'],
        'category' => ['gen', 'obc', 'sc', 'st', 'ews', 'others'],
        'special_category' => ['scholarship_quota', 'sports_quota', 'others', 'none'],
        'admission_type' => ['new', 'lateral', 'transfer', 're_admission'],
        'admission_source' => ['direct', 'center', 'channel_partner', 'online'],
        'marital_status' => ['single', 'married', 'divorced', 'widowed'],
        'guardian_relation' => ['father', 'mother', 'uncle', 'aunt', 'brother', 'sister', 'grandfather', 'grandmother', 'others'],
    ];

    // Keys here are already lowercased with spaces/dashes collapsed to underscores
    // by validateEnumBulkValue() before this lookup runs.
    private const BULK_ENUM_ALIASES = [
        'general' => 'gen', 'other' => 'others', 'srilankan' => 'sri_lankan', 'readmission' => 're_admission',
    ];

    private function hasPromotionLogColumn(): bool
    {
        static $hasPromotionLogColumn = null;

        if ($hasPromotionLogColumn === null) {
            $hasPromotionLogColumn = Schema::hasColumn('student_transactions', 'promotion_log_id');
        }

        return $hasPromotionLogColumn;
    }

    private function previousDueDescription(?AcademicSession $fromSession): string
    {
        return 'Previous Due (' . ($fromSession?->name ?? 'Last Session') . ')';
    }

    private function previousDueLikePattern(): string
    {
        return 'Previous Due (%';
    }

    private function promotionFeeLikePattern(int $semester): string
    {
        return 'Promotion fee:%(Sem ' . $semester . ')';
    }

    private function fallbackPromotionTransactionQuery(PromotionLog $log)
    {
        $query = StudentTransaction::where('student_id', $log->student_id)
            ->where('created_at', '>=', $log->created_at);

        if ($log->promotion_type === 'semester') {
            return $query->where('academic_session_id', $log->to_session_id ?? $log->from_session_id)
                ->where('des', 'like', $this->promotionFeeLikePattern((int) $log->to_semester));
        }

        $fromSession = $log->fromSession ?? AcademicSession::find($log->from_session_id);

        return $query->where('academic_session_id', $log->to_session_id ?? $log->from_session_id)
            ->where(function ($transactionQuery) use ($log, $fromSession) {
                $transactionQuery->where('des', 'like', $this->previousDueLikePattern())
                    ->orWhere('des', 'like', $this->promotionFeeLikePattern((int) $log->to_semester));
            });
    }

    private function instituteId(): int
    {
        return $this->authenticatedUser()?->institute_id
            ?? abort(403);
    }

    private function escapeLike(string $s): string
    {
        return addcslashes($s, '%_\\');
    }

    private function currentStaff(): ?\App\Models\StaffMember
    {
        return Auth::guard('staff')->user();
    }

    private function authenticatedUser()
    {
        return $this->currentStaff() ?: Auth::user();
    }

    /**
     * A student who has paid more than a fee now costs while another fee is still pending must have
     * that excess set against the pending fee first (see PromotionReviewService). Returns a redirect
     * to the review page when any selected student is in that state, null when promotion may go on.
     *
     * @param  array<int, int|string>  $studentIds
     */
    private function holdForExcessReview(array $studentIds): ?\Illuminate\Http\RedirectResponse
    {
        // The review is a safeguard, not a prerequisite: if the check itself errors, log it and let the
        // promotion proceed exactly as it did before the review existed.
        try {
            $blocked = PromotionReviewService::blockers($studentIds, $this->instituteId());
        } catch (\Throwable $e) {
            report($e);
            return null;
        }

        $staff = $this->currentStaff();
        if ($staff) {
            $blocked = array_values(array_filter($blocked, fn($b) => $staff->canAccessStudentForOperations($b['student'])));
        }

        if (empty($blocked)) {
            return null;
        }

        // Only ever link back to a page of this site (the previous URL comes from the Referer header).
        $back = url()->previous();

        session([
            'promotion_review_ids'  => array_map(fn($b) => (int) $b['student']->id, $blocked),
            'promotion_review_back' => str_starts_with($back, url('/')) ? $back : null,
        ]);

        return redirect()
            ->route(($staff ? 'staff.' : '') . 'admissions.promote.review')
            ->with('error', count($blocked) . ' student(s) have excess fee paid that is not adjusted against their pending fees yet. Adjust it here, then promote again — nobody has been promoted.');
    }

    /**
     * Runs an add-on step of a promotion (advance / refund, excess adjustment) in its own savepoint:
     * if it fails everything it wrote is rolled back, the failure is logged, and the promotion itself
     * carries on — the student's fees and promotion record must never be lost to an add-on.
     */
    private function runAddOn(callable $step, string $what, Student $student): void
    {
        try {
            DB::transaction($step);
        } catch (\Throwable $e) {
            report($e);
            Log::warning("Promotion add-on '{$what}' failed for student {$student->id}: " . $e->getMessage());
        }
    }

    private function ensurePromotionAccess(): void
    {
        $staff = $this->currentStaff();

        if (!$staff) {
            return;
        }

        abort_if(!$staff->hasPermission('student_promote'), 403, 'You are not allowed to promote students.');
    }

    private function ensureStaffCanAccessCourse(?int $courseId): void
    {
        $staff = $this->currentStaff();

        if ($staff && $courseId) {
            abort_if(!$staff->canAccessCourse($courseId), 403, 'Selected course is outside your access scope.');
        }
    }

    private function ensureStaffCanAccessSession(?int $sessionId): void
    {
        $staff = $this->currentStaff();

        if ($staff && $sessionId) {
            abort_if(!$staff->canAccessAcademicSession($sessionId), 403, 'Selected session is outside your access scope.');
        }
    }

    private function ensureStaffCanAccessStudent(Student $student): void
    {
        $staff = $this->currentStaff();

        if ($staff) {
            abort_if(!$staff->canAccessStudentForOperations($student), 403, 'This student is outside your access scope.');
        }
    }

    private function ensureStaffCanAccessIdentity(StudentAcademicIdentity $identity): void
    {
        $staff = $this->currentStaff();

        if (!$staff) {
            return;
        }

        abort_if(!$staff->canAccessAcademicSession((int) $identity->academic_session_id), 403, 'This record is outside your access scope.');
        abort_if(!$staff->canAccessCourse((int) $identity->course_id), 403, 'This record is outside your access scope.');
    }

    private function promotedBy(): string
    {
        // Check staff guard first — mirrors promotedByRole() so name and role always agree.
        // If both guards are somehow active simultaneously, they would mismatch otherwise.
        return Auth::guard('staff')->user()?->name ?? Auth::user()?->name ?? 'System';
    }

    private function promotedByRole(): string
    {
        return Auth::guard('staff')->check() ? 'staff' : 'institute';
    }

    private function semestersPerYear(Student $student): int
    {
        return $student->stream?->course?->effectiveSemestersPerYear() ?? 2;
    }

    private function partSemesterBounds(?CoursePart $part, Student $student): array
    {
        $spy        = $this->semestersPerYear($student);
        $yearNumber = max(1, (int) ($part?->year_number ?? 1));
        $start      = (($yearNumber - 1) * $spy) + 1;

        return [
            'start' => $start,
            'end'   => $yearNumber * $spy,
        ];
    }

    private function currentPartBounds(Student $student): array
    {
        return $this->partSemesterBounds($student->coursePart, $student);
    }

    private function coursePartsForStudent(Student $student)
    {
        if (!$student->stream?->course_id) {
            return collect();
        }

        return CoursePart::where('course_id', $student->stream->course_id)
            ->orderBy('year_number')
            ->orderBy('part_number')
            ->get();
    }

    private function nextPartForStudent(Student $student): ?CoursePart
    {
        return $this->targetPartForStudent($student, $this->nextSemester($student));
    }

    private function targetPartForStudent(Student $student, int $targetSemester): ?CoursePart
    {
        $parts = $this->coursePartsForStudent($student);

        if ($parts->isEmpty()) {
            return null;
        }

        $targetSemester   = max(1, $targetSemester);
        $spy              = $this->semestersPerYear($student);
        $targetYearNumber = (int) ceil($targetSemester / max(1, $spy));
        $structureType    = strtolower((string) ($student->stream?->course?->structure_type ?? ''));

        if ($structureType === 'semester' || $structureType === 'trimester') {
            $semesterPart = $parts->first(
                fn($part) => (int) $part->part_number === $targetSemester
            );

            if ($semesterPart) {
                return $semesterPart;
            }
        }

        return $parts->first(
            fn($part) => (int) $part->year_number === $targetYearNumber
        );
    }

    private function canSemesterPromote(Student $student): bool
    {
        // Short-term (modular) courses have no semester promotion
        if ($student->stream?->course?->isShortTerm()) {
            return false;
        }

        $bounds          = $this->currentPartBounds($student);
        $currentSemester = (int) $student->current_semester;

        return $currentSemester >= $bounds['start'] && $currentSemester < $bounds['end'];
    }

    private function canSessionPromote(Student $student): bool
    {
        // Short-term (modular) courses have no session promotion either
        if ($student->stream?->course?->isShortTerm()) {
            return false;
        }

        $bounds = $this->currentPartBounds($student);

        return (int) $student->current_semester === $bounds['end'];
    }

    private function canMarkComplete(Student $student): bool
    {
        return $student->stream?->course?->isShortTerm()
            && $student->status === 'active';
    }

    private function nextSemester(Student $student): int
    {
        return (int) $student->current_semester + 1;
    }

    private function checkNextPart(Student $student): array
    {
        $nextPart = $this->nextPartForStudent($student);
        $parts = $this->coursePartsForStudent($student);
        $bounds = $this->currentPartBounds($student);

        return [
            'can_semester_promote' => $this->canSemesterPromote($student),
            'can_session_promote'  => $this->canSessionPromote($student),
            'next_part'            => $nextPart,
            'is_last'              => $nextPart === null,
            'total_parts'          => $parts->count(),
            'current_part_end_sem' => $bounds['end'],
            'next_semester'        => $this->nextSemester($student),
        ];
    }

    private function subjectIdsForSession(Student $student, int $sessionId, ?int $yearNumber = null): array
    {
        $query = StudentSubject::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId);

        if ($yearNumber !== null) {
            $query->where('year_number', $yearNumber);
        }

        return $query->orderBy('subject_id')->pluck('subject_id')->unique()->values()->all();
    }

    private function snapshotIdentityPayload(Student $student, int $sessionId, ?int $yearNumber = null): array
    {
        return [
            'institute_id'                 => $student->institute_id,
            'course_id'                    => $student->stream?->course_id,
            'course_stream_id'             => $student->course_stream_id,
            'course_part_id'               => $student->course_part_id,
            'subjects_json'                => $this->subjectIdsForSession($student, $sessionId, $yearNumber),
            'sr_no_snapshot'               => $student->sr_no,
            'enrollment_no_snapshot'       => $student->enrollment_no,
            'roll_no_snapshot'             => $student->roll_no,
            'admission_source_snapshot'    => $student->admission_source,
            'student_uid_snapshot'         => $student->student_uid,
            'institute_form_no_snapshot'   => $student->institute_form_no,
            'exam_form_no_snapshot'        => $student->exam_form_no,
            'uin_no_snapshot'              => $student->uin_no,
            'reference_no_snapshot'        => $student->reference_no,
            'reference_by_snapshot'       => $student->reference_by,
            'admission_source_id_snapshot' => $student->admission_source_id,
            'submitted_date_snapshot'      => $student->submitted_date,
            'admission_date_snapshot'      => $student->admission_date,
            'student_status_snapshot'      => $student->status,
            'admission_type'               => $student->admission_type ?? 'new',
            'gap_years'                    => $student->gap_year ? 1 : 0,
            // form_no is office-assigned per identity (Roll No / Form No Assignment page) —
            // never seed it from an unrelated field; a new identity starts unassigned.
            'form_no'                      => null,
            'roll_no'                      => $student->roll_no,
            'profile_snapshot'             => self::buildProfileSnapshot($student),
        ];
    }

    public static function buildProfileSnapshot(Student $student): array
    {
        return StudentSnapshotBuilder::build($student);
    }

    private function snapshotIdentity(Student $student, int $sessionId, string $source): void
    {
        StudentAcademicIdentity::firstOrCreate(
            [
                'student_id'          => $student->id,
                'academic_session_id' => $sessionId,
                'source'              => $source,
                'semester_at_time'    => $student->current_semester,
            ],
            $this->snapshotIdentityPayload($student, $sessionId, $student->coursePart?->year_number)
        );
    }

    private function upsertCurrentIdentity(Student $student, int $sessionId, string $fallbackSource, array $extra = []): StudentAcademicIdentity
    {
        $existingSource = StudentAcademicIdentity::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('semester_at_time', $student->current_semester)
            ->realOnly()
            ->value('source');

        $source = $existingSource ?: $fallbackSource;

        return StudentAcademicIdentity::updateOrCreate(
            [
                'student_id'          => $student->id,
                'academic_session_id' => $sessionId,
                'source'              => $source,
                'semester_at_time'    => $student->current_semester,
            ],
            array_merge(
                $this->snapshotIdentityPayload($student, $sessionId, $student->coursePart?->year_number),
                $extra
            )
        );
    }

    private function carryForwardContext(Student $student, ?AcademicSession $fromSession): array
    {
        $yearLabel = $student->coursePart?->year_label
            ?? \App\Support\AcademicState::yearLabel(
                $student->stream?->course?->structure_type,
                (int) $student->current_semester,
                $student->coursePart?->year_number,
                $student->stream?->course?->effectiveSemestersPerYear() ?? 2
            );

        return [
            'from_session_id' => $fromSession?->id,
            'from_session_name' => $fromSession?->name,
            'from_course_part_id' => $student->course_part_id,
            'from_course_part_name' => $student->coursePart?->part_name,
            'from_year_label' => $yearLabel,
            'from_semester' => (int) $student->current_semester,
            // Which fee items the carried-forward due is made of, as they stood at promotion —
            // shown under the "Previous Due" line so nobody has to guess what it contains.
            'due_breakdown' => $this->dueBreakdown($student, (int) $student->academic_session_id),
        ];
    }

    private function detailedPreviousDueDescription(Student $student, ?AcademicSession $fromSession): string
    {
        $context = $this->carryForwardContext($student, $fromSession);
        $parts = array_filter([
            $context['from_session_name'] ?? null,
            $context['from_year_label'] ?? null,
            !empty($context['from_semester']) ? 'Sem ' . $context['from_semester'] : null,
        ]);

        return 'Previous Due (' . implode(', ', $parts ?: ['Last Session']) . ')';
    }

    private function isChronologicallyAfter(AcademicSession $fromSession, AcademicSession $toSession): bool
    {
        if ($toSession->start_date && $fromSession->start_date) {
            return $toSession->start_date->gt($fromSession->start_date);
        }

        return (int) $toSession->id > (int) $fromSession->id;
    }

    /** The session that comes immediately after $from in the same institute (by start date, else by id). */
    private function nextSessionAfter(AcademicSession $from): ?AcademicSession
    {
        $sessions = AcademicSession::where('institute_id', $from->institute_id)->get();
        $useDates = $sessions->every(fn($s) => $s->start_date !== null);
        $key = fn($s) => $useDates ? $s->start_date->timestamp : (int) $s->id;
        $fromKey = $key($from);

        return $sessions->filter(fn($s) => $key($s) > $fromKey)->sortBy($key)->first();
    }

    private function resolveTargetSession(int $toSessionId, Student $student): AcademicSession
    {
        $fromSession = $student->session ?: AcademicSession::findOrFail($student->academic_session_id);
        $toSession = AcademicSession::where('id', $toSessionId)
            ->where('institute_id', $student->institute_id)
            ->firstOrFail();

        abort_if(
            !$this->isChronologicallyAfter($fromSession, $toSession),
            422,
            'Target session must be chronologically after the current session.'
        );

        // A promotion moves a student exactly one session forward — skipping a session would jump
        // the student over a whole academic year (and its fees / year progression).
        $expected = $this->nextSessionAfter($fromSession);
        abort_if(
            !$expected,
            422,
            'The next academic session has not been created yet. Create it before promoting students.'
        );
        abort_if(
            (int) $expected->id !== (int) $toSession->id,
            422,
            "Students can only be promoted to the very next session ({$expected->name}). A session cannot be skipped."
        );

        $staff = $this->currentStaff();
        if ($staff) {
            abort_if(!$staff->canAccessAcademicSession((int) $toSession->id), 403, 'Target session is outside your access scope.');
        }

        return $toSession;
    }

    private function normalizeTerminalStatus(?string $status): string
    {
        $status = strtolower(trim((string) $status));

        return in_array($status, self::TERMINAL_STATUSES, true) ? $status : 'passed_out';
    }

    private function promotionLogStatusForTerminal(string $terminalStatus): string
    {
        return $terminalStatus === 'passed_out' ? 'completed' : $terminalStatus;
    }

    private function resolveBacklogSubjects(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }
        return Subject::whereIn('id', $ids)
            ->where('institute_id', $this->instituteId())
            ->get(['id', 'name', 'code'])
            ->map(fn($s) => ['id' => $s->id, 'name' => $s->name, 'code' => $s->code ?? ''])
            ->toArray();
    }

    // Saves one open backlog row per ticked subject that belongs to the student's CURRENT year
    // (a bulk submission shares one subject list across students of different courses).
    private function recordBacklogs(Student $student, array $subjectIds, PromotionLog $log): void
    {
        $mapped = CourseStreamSubject::where('course_stream_id', $student->course_stream_id)
            ->where('year_number', $student->coursePart->year_number)
            ->whereIn('subject_id', $subjectIds)
            ->pluck('subject_id')->unique();

        if ($mapped->isEmpty()) {
            throw new \RuntimeException("{$student->name}: tick at least one backlog subject of the student's current year.");
        }

        foreach ($mapped as $subjectId) {
            StudentBacklog::firstOrCreate(
                ['student_id' => $student->id, 'subject_id' => $subjectId, 'cleared_at' => null],
                [
                    'institute_id'        => $student->institute_id,
                    'academic_session_id' => $student->academic_session_id,
                    'year_number'         => $student->coursePart->year_number,
                    'promotion_log_id'    => $log->id,
                ]
            );
        }
    }

    // Marks the ticked backlogs of THIS student as cleared (ids of other students in a bulk submit are ignored).
    private function clearBacklogs(Student $student, Request $request, PromotionLog $log): void
    {
        $ids = (array) $request->input('clear_backlog_ids', []);

        if ($ids) {
            StudentBacklog::where('student_id', $student->id)->whereNull('cleared_at')->whereIn('id', $ids)
                ->update(['cleared_at' => now(), 'cleared_by' => $this->promotedBy(), 'cleared_promotion_log_id' => $log->id]);
        }
    }

    // Bug 8: create a zero-amount audit ledger entry when a student exits with outstanding dues.
    // The wallet balance is unchanged (dues remain payable); this entry proves the balance
    // was reviewed at the time of the terminal outcome.
    private function recordTerminalDue(
        Student $student,
        int $sessionId,
        float $due,
        PromotionLog $log,
        string $terminalStatus
    ): void {
        if ($due <= 0) {
            return;
        }

        $wallet = StudentWallet::where('student_id', $student->id)
            ->where('institute_id', $student->institute_id)
            ->where('academic_session_id', $sessionId)
            ->first();

        $bal = $wallet ? (float) $wallet->main_b : 0.0;

        StudentTransaction::create([
            'student_id'          => $student->id,
            'institute_id'        => $student->institute_id,
            'academic_session_id' => $sessionId,
            'des'                 => sprintf(
                'Exit balance noted — Rs %.2f outstanding. Status: %s. Dues remain payable.',
                $due,
                ucwords(str_replace('_', ' ', $terminalStatus))
            ),
            'credit'              => 0.00,
            'debit'               => 0.00,
            'type'                => StudentTransaction::DEBIT,
            'date'                => now()->toDateString(),
            'op_bal'              => $bal,
            'cl_bal'              => $bal,
            'by_user_id'          => $this->currentStaff()?->id ?? auth()->id(),
        ] + ($this->hasPromotionLogColumn() ? ['promotion_log_id' => $log->id] : []));
    }

    private function applyStudentAccessScope($query)
    {
        $staff = $this->currentStaff();

        if (!$staff) {
            return $query;
        }

        if ($staff->hasRestrictedSessionAccess()) {
            $query->whereIn('academic_session_id', $staff->allowedSessionIds() ?: [-1]);
        }

        if ($staff->hasRestrictedCourseAccess()) {
            $query->whereHas('stream', fn($streamQuery) => $streamQuery->whereIn('course_id', $staff->allowedCourseIds() ?: [-1]));
        }

        return $query;
    }

    private function applyIdentityAccessScope($query)
    {
        $staff = $this->currentStaff();

        if (!$staff) {
            return $query;
        }

        if ($staff->hasRestrictedSessionAccess()) {
            $query->whereIn('academic_session_id', $staff->allowedSessionIds() ?: [-1]);
        }

        if ($staff->hasRestrictedCourseAccess()) {
            $query->whereIn('course_id', $staff->allowedCourseIds() ?: [-1]);
        }

        return $query;
    }

    private function applyPromotionLogAccessScope($query)
    {
        $staff = $this->currentStaff();

        if (!$staff) {
            return $query;
        }

        return $query->whereHas('student', function ($studentQuery) use ($staff) {
            if ($staff->hasRestrictedSessionAccess()) {
                $studentQuery->whereIn('academic_session_id', $staff->allowedSessionIds() ?: [-1]);
            }

            if ($staff->hasRestrictedCourseAccess()) {
                $studentQuery->whereHas('stream', fn($streamQuery) => $streamQuery->whereIn('course_id', $staff->allowedCourseIds() ?: [-1]));
            }
        });
    }

    /** @return array<int, array{label: string, amount: float}> */
    private function dueBreakdown(Student $student, int $sessionId): array
    {
        // Display-only extra stored on the promotion log — a failure here must never stop a promotion.
        try {
            return WalletService::buildPendingRows($student, $sessionId)
                ->filter(fn($row) => (float) $row['pending'] > 0.005)
                ->map(fn($row) => ['label' => (string) $row['name'], 'amount' => round((float) $row['pending'], 2)])
                ->values()
                ->all();
        } catch (\Throwable $e) {
            report($e);
            return [];
        }
    }

    private function getWalletDue(Student $student, int $sessionId): float
    {
        // Use buildPendingRows (fee rules + actual invoices) for accurate due calculation.
        // Raw wallet main_b can be 0 when admission fee debits weren't recorded.
        $pendingRows = WalletService::buildPendingRows($student, $sessionId);
        return (float) max(0, $pendingRows->sum('pending'));
    }

    private function createWalletTransaction(
        Student $student,
        int $sessionId,
        int $type,
        float $amount,
        string $description,
        ?int $promotionLogId = null
    ): void {
        if ($amount <= 0) {
            return;
        }

        $wallet = StudentWallet::firstOrCreate(
            ['student_id' => $student->id, 'academic_session_id' => $sessionId],
            ['institute_id' => $student->institute_id, 'main_b' => 0.00]
        );

        $openingBalance = (float) $wallet->main_b;
        $closingBalance = $type === StudentTransaction::DEBIT
            ? ($openingBalance - $amount)
            : ($openingBalance + $amount);

        StudentTransaction::create([
            'student_id'          => $student->id,
            'institute_id'        => $student->institute_id,
            'academic_session_id' => $sessionId,
            'des'                 => $description,
            'credit'              => $type === StudentTransaction::CREDIT ? $amount : 0.00,
            'debit'               => $type === StudentTransaction::DEBIT ? $amount : 0.00,
            'type'                => $type,
            'date'                => now()->toDateString(),
            'op_bal'              => $openingBalance,
            'cl_bal'              => $closingBalance,
            'by_user_id'          => auth()->id(),
        ] + ($this->hasPromotionLogColumn() ? [
            'promotion_log_id' => $promotionLogId,
        ] : []));

        $wallet->update(['main_b' => $closingBalance]);
    }

    private function carryForwardDue(
        Student $student,
        ?AcademicSession $fromSession,
        AcademicSession $toSession,
        float $due,
        PromotionLog $log
    ): void {
        if ($due <= 0) {
            return;
        }

        $this->createWalletTransaction(
            $student,
            $toSession->id,
            StudentTransaction::DEBIT,
            $due,
            $this->detailedPreviousDueDescription($student, $fromSession),
            $log->id
        );
    }

    // $dropSubjectIds: subjects the student drops for the new session (university rule) — they are
    // simply not assigned, so fees and the profile follow the reduced subject list.
    private function syncSubjectsForTargetPart(Student $student, int $sessionId, CoursePart $targetPart, array $dropSubjectIds = []): array
    {
        $mappings = CourseStreamSubject::where('course_stream_id', $student->course_stream_id)
            ->where('year_number', $targetPart->year_number)
            ->where('is_active', true)
            ->get();

        if ($mappings->isEmpty()) {
            throw new \RuntimeException("No subjects are mapped for {$targetPart->part_name}.");
        }

        if ($dropSubjectIds) {
            $droppable = $mappings->where('subject_role', '!=', 'compulsory')->pluck('subject_id')->map(fn($id) => (int) $id);
            if (array_diff($dropSubjectIds, $droppable->all())) {
                throw new \RuntimeException("{$student->name}: a subject chosen to drop is not a droppable subject of {$targetPart->part_name}.");
            }
            $mappings = $mappings->reject(fn($m) => in_array((int) $m->subject_id, $dropSubjectIds, true))->values();
        }

        $subjectIds = $mappings->pluck('subject_id')->unique()->values();

        // course_stream_subjects.subject_role can be 'both' — meaning the plan lets a
        // student pick EITHER major or minor for that subject, not that they have both
        // roles at once. Copying it verbatim onto student_subjects wipes out whichever
        // one the student actually chose. Fall back to the student's own most recent
        // non-'both' role for the subject when the plan is flexible.
        $priorRoles = StudentSubject::where('student_id', $student->id)
            ->whereIn('subject_id', $subjectIds->all())
            ->where('subject_role', '!=', 'both')
            ->orderByDesc('academic_session_id')
            ->orderByDesc('year_number')
            ->get()
            ->groupBy('subject_id')
            ->map(fn($rows) => $rows->first()->subject_role);

        StudentSubject::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('year_number', $targetPart->year_number)
            ->whereNotIn('subject_id', $subjectIds->all())
            ->delete();

        foreach ($mappings as $mapping) {
            $resolvedRole = $mapping->subject_role;
            if ($resolvedRole === 'both' && $priorRoles->has($mapping->subject_id)) {
                $resolvedRole = $priorRoles->get($mapping->subject_id);
            }

            StudentSubject::updateOrCreate(
                [
                    'student_id'          => $student->id,
                    'subject_id'          => $mapping->subject_id,
                    'academic_session_id' => $sessionId,
                    'year_number'         => $targetPart->year_number,
                ],
                [
                    'subject_role'     => $resolvedRole ?? 'compulsory',
                    'is_auto_included' => !$mapping->is_chooseable,
                ]
            );
        }

        return $subjectIds->all();
    }

    private function applyPromotionFee(Student $student, int $sessionId, int $semester, PromotionLog $log): void
    {
        $alreadyCharged = $this->hasPromotionLogColumn()
            ? StudentTransaction::where('promotion_log_id', $log->id)
                ->where('des', 'like', 'Promotion fee:%')
                ->exists()
            : StudentTransaction::where('student_id', $student->id)
                ->where('academic_session_id', $sessionId)
                ->where('created_at', '>=', $log->created_at)
                ->where('des', 'like', $this->promotionFeeLikePattern($semester))
                ->exists();

        if ($alreadyCharged) {
            return;
        }

        $student->refresh();
        $student->load(['stream', 'coursePart']);

        $subjectIds = $this->subjectIdsForSession(
            $student,
            $sessionId,
            $student->coursePart?->year_number
        );

        // Semester promotion: yearly fees (semester=0) were already charged in Sem 1.
        // Session promotion: a new academic year starts, so yearly fees apply again.
        $includeYearlyFees = $log->promotion_type === 'session';

        $spy = $this->semestersPerYear($student);

        $feeData = FeeCalculatorService::calculate(
            instituteId:      $student->institute_id,
            sessionId:        $sessionId,
            courseId:         $student->stream?->course_id ?? 0,
            coursePart:       $student->coursePart?->year_number ?? 1,
            semester:         $semester,
            studentType:      $student->student_type ?? 'regular',
            admissionSource:  $student->admission_source ?? 'direct',
            category:         $student->category ?? 'general',
            gender:           $student->gender ?? 'other',
            subjectIds:       $subjectIds,
            courseStreamId:   $student->course_stream_id,
            coursePartId:     $student->course_part_id,
            includeYearlyFees: $includeYearlyFees,
            semestersPerYear: $spy
        );

        if (empty($feeData['items']) || ($feeData['total'] ?? 0) <= 0) {
            return;
        }

        foreach ($feeData['items'] as $item) {
            $amount = (float) ($item['amount'] ?? 0);

            if ($amount <= 0) {
                continue;
            }

            $this->createWalletTransaction(
                $student,
                $sessionId,
                StudentTransaction::DEBIT,
                $amount,
                'Promotion fee: ' . $item['label'] . ' (Sem ' . $semester . ')',
                $log->id
            );
        }
    }

    /**
     * Office-Details fields (besides the core Serial No. / Roll No.) that an admin has
     * enabled via Form Builder, available for the Roll/Form No page's dynamic field-picker.
     * These map straight to Student columns — no per-session identity tracking needed.
     */
    private function officeExtraFieldOptions(int $instituteId): array
    {
        $candidates = ['institute_form_no', 'sr_no', 'enrollment_no', 'exam_form_no', 'uin_no', 'reference_no'];

        $labels = [];
        foreach ((AdmissionFormController::getSections('admission')['office']['fields'] ?? []) as $field) {
            $labels[$field['key']] = $field['label'];
        }

        $formConfig = AdmissionFormController::getActiveConfig($instituteId, 'admission');

        $options = [];
        foreach ($candidates as $key) {
            $config = $formConfig[$key] ?? [];
            if (($config['section_enabled'] ?? true) && ($config['enabled'] ?? false)) {
                $options[$key] = $labels[$key] ?? ucfirst(str_replace('_', ' ', $key));
            }
        }

        return $options;
    }

    private function shouldSyncStudentIdentityFields(StudentAcademicIdentity $identity): bool
    {
        $student = Student::select('id', 'academic_session_id', 'current_semester')
            ->find($identity->student_id);

        if (!$student) {
            return false;
        }

        if ((int) $student->academic_session_id !== (int) $identity->academic_session_id) {
            return false;
        }

        if ($identity->semester_at_time === null) {
            return true;
        }

        return (int) $student->current_semester === (int) $identity->semester_at_time;
    }

    private function ensureReverseSafety(PromotionLog $log): void
    {
        abort_if(
            AdvanceService::hasPaidRefund($log),
            422,
            'A refund raised by this promotion has already been paid out, so it cannot be reversed.'
        );

        // status='reversed' rows are themselves audit entries created by a prior reverse
        // action (see reversePromotion()) — they record an undo, not a forward promotion
        // built on top of $log, so they must not block reversing an older log once whatever
        // promotion came after it has already been undone.
        $laterPromotion = PromotionLog::where('student_id', $log->student_id)
            ->where('id', '!=', $log->id)
            ->where('created_at', '>', $log->created_at)
            ->where('is_reversed', false)
            ->where('status', '!=', 'reversed')
            ->orderBy('created_at')
            ->first();

        abort_if(
            $laterPromotion !== null,
            422,
            $laterPromotion
                ? "This student has a later {$laterPromotion->promotion_type} promotion (dated "
                    . $laterPromotion->created_at->format('d M Y, h:i A') . '). Please reverse that one first.'
                : 'This student has later promotion records. Please reverse the most recent promotion first.'
        );

        $targetSessionId = $log->to_session_id ?? $log->from_session_id;

        if (!$targetSessionId) {
            return;
        }

        $hasExternalTransactions = StudentTransaction::where('student_id', $log->student_id)
            ->where('academic_session_id', $targetSessionId)
            ->where('created_at', '>', $log->created_at)
            ->where(function ($query) use ($log) {
                if ($this->hasPromotionLogColumn()) {
                    $query->whereNull('promotion_log_id')
                        ->orWhere('promotion_log_id', '!=', $log->id);

                    return;
                }

                $fromSession = $log->fromSession ?? AcademicSession::find($log->from_session_id);

                if ($log->promotion_type === 'semester') {
                    $query->where('des', 'not like', $this->promotionFeeLikePattern((int) $log->to_semester));

                    return;
                }

                $query->where('des', 'not like', $this->previousDueLikePattern())
                    ->where('des', 'not like', $this->promotionFeeLikePattern((int) $log->to_semester));
            })
            ->exists();

        abort_if(
            $hasExternalTransactions,
            422,
            'Fee or payment entries exist after this promotion. Please reverse or settle them first.'
        );
    }

    private function reversePromotionTransactions(Student $student, PromotionLog $originalLog, PromotionLog $reverseLog): void
    {
        $transactions = $this->hasPromotionLogColumn()
            ? StudentTransaction::where('promotion_log_id', $originalLog->id)
                ->orderBy('id')
                ->get()
            : $this->fallbackPromotionTransactionQuery($originalLog)
                ->orderBy('id')
                ->get();

        foreach ($transactions as $transaction) {
            $amount = (float) ($transaction->type === StudentTransaction::DEBIT
                ? $transaction->debit
                : $transaction->credit);

            if ($amount <= 0) {
                continue;
            }

            $this->createWalletTransaction(
                $student,
                $transaction->academic_session_id,
                $transaction->type === StudentTransaction::DEBIT
                    ? StudentTransaction::CREDIT
                    : StudentTransaction::DEBIT,
                $amount,
                'Promotion reversal: ' . $transaction->des,
                $reverseLog->id
            );
        }
    }

    private function getCurrentIdentityForState(int $studentId, ?int $sessionId, ?int $semester): ?StudentAcademicIdentity
    {
        if (!$sessionId || !$semester) {
            return null;
        }

        return StudentAcademicIdentity::where('student_id', $studentId)
            ->where('academic_session_id', $sessionId)
            ->where('semester_at_time', $semester)
            ->realOnly()
            ->orderBy('id')
            ->first();
    }

    public function getCourseParts(Request $request)
    {
        $parts = CoursePart::where('course_id', $request->course_id)
            ->orderBy('year_number')
            ->orderBy('part_number')
            ->get(['id', 'part_name', 'year_number', 'part_number'])
            ->map(fn($p) => [
                'id'         => $p->id,
                'part_name'  => $p->year_label,
                'year_number'=> $p->year_number,
                'part_number'=> $p->part_number,
            ]);

        return response()->json(['parts' => $parts]);
    }

    // ── Short-term Course Completion ─────────────────────────────────────
    // Used for modular/certificate courses that have no semester promotion.
    public function markComplete(Request $request, Student $student)
    {
        $this->ensurePromotionAccess();
        $this->ensureStaffCanAccessStudent($student);

        abort_unless($student->institute_id === $this->instituteId(), 403);
        abort_unless($student->stream?->course?->isShortTerm(), 422, 'Only short-term (modular) courses can be marked complete via this action.');
        abort_unless($student->status === 'active', 422, 'Student is not active.');

        $data = $request->validate([
            'completion_status' => ['required', 'in:passed_out,failed,dropped'],
            'remarks'           => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($student, $data) {
            // Re-fetch with row lock — student was bound outside the transaction,
            // so a concurrent request could have already changed status.
            $student = Student::where('id', $student->id)->lockForUpdate()->firstOrFail();
            abort_unless($student->status === 'active', 422, 'Student is no longer active.');

            $student->update([
                'status'  => $data['completion_status'],
            ]);

            PromotionLog::create([
                'institute_id'        => $student->institute_id,
                'student_id'          => $student->id,
                'promotion_type'      => 'session',
                'from_session_id'     => $student->academic_session_id,
                'from_course_part_id' => $student->course_part_id,
                'from_semester'       => $student->current_semester,
                'to_session_id'       => $student->academic_session_id,
                'to_course_part_id'   => $student->course_part_id,
                'to_semester'         => $student->current_semester,
                'dues_carried_forward'=> 0,
                'status'              => $data['completion_status'],
                'terminal_status'     => $data['completion_status'],
                'remarks'             => $data['remarks'] ?? 'Short-term course completed.',
                'promoted_by'         => $this->promotedBy(),
                'promoted_by_role'    => $this->promotedByRole(),
            ]);
        });

        return back()->with('success', "Student marked as {$data['completion_status']} successfully.");
    }

    // ── Re-admission ──────────────────────────────────────────────────────────
    // Reinstates a terminal student into an active session.

    public function readmitForm(Student $student)
    {
        $this->ensurePromotionAccess();
        $instituteId = $this->instituteId();

        abort_unless($student->institute_id === $instituteId, 403);
        abort_unless(
            in_array($student->status, self::TERMINAL_STATUSES, true),
            422,
            'Only terminal students (passed_out / backlog / failed / dropped) can be re-admitted.'
        );
        $this->ensureStaffCanAccessStudent($student);

        $student->load(['stream.course', 'coursePart', 'session']);

        $sessions    = AcademicSession::where('institute_id', $instituteId)->orderByDesc('id')->get();
        $courseParts = $student->stream?->course_id
            ? CoursePart::where('course_id', $student->stream->course_id)
                ->orderBy('year_number')->orderBy('part_number')->get()
            : collect();

        $isStaff = $this->currentStaff() !== null;

        return view('institute.admission.promotions.readmit', compact(
            'student', 'sessions', 'courseParts', 'isStaff'
        ));
    }

    public function readmit(Request $request, Student $student)
    {
        $this->ensurePromotionAccess();
        $instituteId = $this->instituteId();

        abort_unless($student->institute_id === $instituteId, 403);
        abort_unless(
            in_array($student->status, self::TERMINAL_STATUSES, true),
            422,
            'Only terminal students can be re-admitted.'
        );
        $this->ensureStaffCanAccessStudent($student);

        $student->load('stream');
        $courseId = $student->stream?->course_id;

        $data = $request->validate([
            'to_session_id'   => ['required', 'integer',
                Rule::exists('academic_sessions', 'id')->where('institute_id', $instituteId)],
            'course_part_id'  => array_filter([
                'required', 'integer',
                $courseId
                    ? Rule::exists('course_parts', 'id')->where('course_id', $courseId)
                    : 'exists:course_parts,id',
            ]),
            'current_semester'=> ['required', 'integer', 'min:1', 'max:20'],
            'remarks'         => ['nullable', 'string', 'max:500'],
            'clear_backlog_ids'   => ['nullable', 'array'],
            'clear_backlog_ids.*' => ['integer'],
        ]);

        DB::transaction(function () use ($student, $data, $instituteId, $request) {
            // Re-fetch with lock to prevent concurrent re-admissions
            $student = Student::with(['stream.course', 'coursePart', 'educationDetails'])
                ->where('id', $student->id)
                ->where('institute_id', $instituteId)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                in_array($student->status, self::TERMINAL_STATUSES, true),
                422,
                'Student is no longer in a terminal state.'
            );

            $toSession  = AcademicSession::where('id', $data['to_session_id'])
                ->where('institute_id', $instituteId)
                ->firstOrFail();
            $targetPart = CoursePart::findOrFail($data['course_part_id']);

            // Snapshot identity before re-admission
            $this->snapshotIdentity(
                $student,
                $student->academic_session_id ?? $data['to_session_id'],
                StudentAcademicIdentity::SOURCE_PRE_SESSION_PROMOTE
            );

            $log = PromotionLog::create([
                'institute_id'        => $instituteId,
                'student_id'          => $student->id,
                'promotion_type'      => 'readmission',
                'from_session_id'     => $student->academic_session_id,
                'from_course_part_id' => $student->course_part_id,
                'from_semester'       => $student->current_semester,
                'to_session_id'       => $toSession->id,
                'to_course_part_id'   => $targetPart->id,
                'to_semester'         => (int) $data['current_semester'],
                'dues_carried_forward'=> 0,
                'status'              => 'promoted',
                'remarks'             => trim(
                    'Re-admitted. Previous status: ' . $student->status . '. '
                    . ($data['remarks'] ?? '')
                ),
                'promoted_by'         => $this->promotedBy(),
                'promoted_by_role'    => $this->promotedByRole(),
            ]);
            $this->clearBacklogs($student, $request, $log);

            $student->update([
                'status'              => 'active',
                'academic_session_id' => $toSession->id,
                'course_part_id'      => $targetPart->id,
                'current_semester'    => (int) $data['current_semester'],
            ]);

            $student->refresh();
            $student->load(['stream.course', 'coursePart', 'session']);

            $this->upsertCurrentIdentity(
                $student,
                $toSession->id,
                StudentAcademicIdentity::SOURCE_PROMOTION,
                ['remarks' => 'Re-admitted to ' . $toSession->name]
            );
        });

        return redirect()
            ->route($this->currentStaff() ? 'staff.admissions.promote.semester' : 'admissions.promote.semester')
            ->with('success', "{$student->name} has been re-admitted successfully.");
    }

    // Re-admission entry page: only students who can be re-admitted (terminal status) are listed;
    // "Re-admit" on a row opens the re-admission form (readmitForm).
    public function readmitIndex(Request $request)
    {
        $this->ensurePromotionAccess();
        $instituteId = $this->instituteId();
        $sessions    = AcademicSession::where('institute_id', $instituteId)->orderByDesc('id')->get();
        $courses     = Course::where('institute_id', $instituteId)->where('status', true)->orderBy('name')->get();
        $sessionId   = $request->input('session_id');
        $courseId    = $request->input('course_id');
        $status      = $request->input('status');

        $this->ensureStaffCanAccessSession($sessionId ? (int) $sessionId : null);
        $this->ensureStaffCanAccessCourse($courseId ? (int) $courseId : null);

        $query = Student::with(['stream.course', 'coursePart', 'session', 'pendingBacklogs.subject'])
            ->where('institute_id', $instituteId)
            ->whereIn('status', self::TERMINAL_STATUSES);
        $this->applyStudentAccessScope($query);

        if ($sessionId) {
            $query->where('academic_session_id', $sessionId);
        }
        if ($courseId) {
            $query->whereHas('stream', fn($q) => $q->where('course_id', $courseId));
        }
        if ($status && in_array($status, self::TERMINAL_STATUSES, true)) {
            $query->where('status', $status);
        }
        if ($request->search) {
            $s = $this->escapeLike($request->search);
            $query->where(fn($q) => $q->where('name', 'like', "%{$s}%")
                ->orWhere('student_uid', 'like', "%{$s}%")
                ->orWhere('mobile', 'like', "%{$s}%"));
        }

        $students = $query->orderBy('name')->paginate(50)->withQueryString();

        return view('institute.admission.promotions.readmit-list', compact(
            'students', 'sessions', 'courses', 'sessionId', 'courseId', 'status'
        ));
    }

    // All students with a backlog (pending by default, or already cleared), with their subjects.
    public function backlogIndex(Request $request)
    {
        $this->ensurePromotionAccess();
        $instituteId = $this->instituteId();
        $sessions    = AcademicSession::where('institute_id', $instituteId)->orderByDesc('id')->get();
        $courses     = Course::where('institute_id', $instituteId)->where('status', true)->orderBy('name')->get();
        $subjects    = Subject::where('institute_id', $instituteId)->orderBy('name')->get(['id', 'name', 'code']);
        $sessionId   = $request->input('session_id');
        $courseId    = $request->input('course_id');
        $subjectId   = $request->integer('subject_id') ?: null;
        $state       = $request->input('state') === 'cleared' ? 'cleared' : 'pending';

        $this->ensureStaffCanAccessSession($sessionId ? (int) $sessionId : null);
        $this->ensureStaffCanAccessCourse($courseId ? (int) $courseId : null);

        $backlogFilter = function ($q) use ($state, $subjectId) {
            $state === 'cleared' ? $q->whereNotNull('cleared_at') : $q->whereNull('cleared_at');
            if ($subjectId) {
                $q->where('subject_id', $subjectId);
            }
        };

        $query = Student::with(['stream.course', 'coursePart', 'session', 'backlogs' => $backlogFilter, 'backlogs.subject'])
            ->where('institute_id', $instituteId)
            ->whereHas('backlogs', $backlogFilter);
        $this->applyStudentAccessScope($query);

        if ($sessionId) {
            $query->where('academic_session_id', $sessionId);
        }
        if ($courseId) {
            $query->whereHas('stream', fn($q) => $q->where('course_id', $courseId));
        }
        if ($request->search) {
            $s = $this->escapeLike($request->search);
            $query->where(fn($q) => $q->where('name', 'like', "%{$s}%")
                ->orWhere('student_uid', 'like', "%{$s}%")
                ->orWhere('mobile', 'like', "%{$s}%"));
        }

        $students = $query->orderBy('name')->paginate(50)->withQueryString();

        return view('institute.admission.promotions.backlogs', compact(
            'students', 'sessions', 'courses', 'subjects', 'sessionId', 'courseId', 'subjectId', 'state'
        ));
    }

    public function checkStudentStatus(Request $request)
    {
        $this->ensurePromotionAccess();
        $instituteId = $this->instituteId();
        $results = [];

        foreach ((array) ($request->student_ids ?? []) as $sid) {
            $student = Student::with(['stream.course', 'coursePart'])
                ->where('id', $sid)
                ->where('institute_id', $instituteId)
                ->first();

            if (!$student) {
                continue;
            }

            $this->ensureStaffCanAccessStudent($student);

            $check = $this->checkNextPart($student);

            $results[$sid] = [
                'name'                 => $student->name,
                'current_part'         => $student->coursePart?->part_name ?? '-',
                'current_sem'          => $student->current_semester,
                'can_semester_promote' => $check['can_semester_promote'],
                'can_session_promote'  => $check['can_session_promote'],
                'can_mark_complete'    => $this->canMarkComplete($student),
                'is_last'              => $check['is_last'],
                'next_part'            => $check['next_part']?->part_name,
                'next_semester'        => $check['next_semester'],
                'due'                  => $this->getWalletDue($student, $student->academic_session_id),
            ];
        }

        return response()->json($results);
    }

    public function semesterIndex(Request $request)
    {
        $this->ensurePromotionAccess();
        $instituteId   = $this->instituteId();
        $activeSession = AcademicSession::viewSession($instituteId);
        $sessions      = AcademicSession::where('institute_id', $instituteId)->orderByDesc('id')->get();
        $courses       = Course::where('institute_id', $instituteId)->where('status', true)->orderBy('name')->get();
        $sessionId     = $request->session_id ?? $activeSession?->id;
        $courseId      = $request->course_id;
        $fromSem       = $request->integer('from_semester', 0);

        $this->ensureStaffCanAccessSession($sessionId ? (int) $sessionId : null);
        $this->ensureStaffCanAccessCourse($courseId ? (int) $courseId : null);

        $query = Student::with(['stream.course', 'coursePart', 'session', 'wallets', 'pendingBacklogs.subject'])
            ->where('institute_id', $instituteId)
            ->where('status', 'active');
        $this->applyStudentAccessScope($query);

        // Only show students eligible for semester promotion:
        // — not at their year-end semester (those belong in Session Promotion)
        // — non-modular (short-term) courses use mark-complete instead
        $query
            ->whereNotNull('course_part_id')
            ->whereHas('stream.course', fn($cq) => $cq->where('structure_type', '!=', 'modular'))
            ->whereHas('coursePart', function ($cpq) {
                $cpq->whereRaw(
                    '`students`.`current_semester` < `course_parts`.`year_number` * ' .
                    '(SELECT CASE WHEN `c`.`semesters_per_year` > 0 THEN `c`.`semesters_per_year` ' .
                    "WHEN `c`.`structure_type` = 'yearly'    THEN 1 " .
                    "WHEN `c`.`structure_type` = 'trimester' THEN 3 " .
                    'ELSE 2 END ' .
                    'FROM `courses` `c` INNER JOIN `course_streams` `s` ON `s`.`course_id` = `c`.`id` ' .
                    'WHERE `s`.`id` = `students`.`course_stream_id` LIMIT 1)'
                );
            });

        if ($sessionId) {
            $query->where('academic_session_id', $sessionId);
        }
        if ($courseId) {
            $query->whereHas('stream', fn($q) => $q->where('course_id', $courseId));
        }
        if ($fromSem) {
            $query->where('current_semester', $fromSem);
        }
        if ($request->search) {
            $s = $this->escapeLike($request->search);
            $query->where(fn($q) => $q->where('name', 'like', "%{$s}%")
                ->orWhere('student_uid', 'like', "%{$s}%")
                ->orWhere('mobile', 'like', "%{$s}%"));
        }

        $students   = $query->orderBy('name')->paginate(50)->withQueryString();
        foreach ($students as $student) {
            $student->promotion_due = WalletService::getStudentSummary($student, (int) $student->academic_session_id)['total_due'];
        }
        $sessionObj = AcademicSession::find($sessionId);

        return view('institute.admission.promotions.semester', compact(
            'students',
            'sessions',
            'courses',
            'sessionObj',
            'sessionId',
            'activeSession',
            'courseId',
            'fromSem'
        ));
    }

    public function semesterPromote(Request $request)
    {
        $this->ensurePromotionAccess();
        $request->validate([
            'student_ids'   => 'required|array|min:1',
            'student_ids.*' => 'integer|exists:students,id',
            'clear_backlog_ids'   => 'nullable|array',
            'clear_backlog_ids.*' => 'integer',
            'remarks'       => 'nullable|string|max:500',
        ]);

        $instituteId = $this->instituteId();
        $promoted = 0;
        $errors = [];

        // De-duplicated: a duplicate id in the same submission (e.g. a double-click firing
        // two overlapping requests with an identical student_ids payload) would otherwise
        // pass this student through the loop twice. lockForUpdate() below only serializes
        // the two attempts — it does not stop the second one from validly advancing an
        // already-promoted student by one more semester (this is how a trimester student
        // could jump Sem 1 -> Sem 2 -> Sem 3 in one click: after the first pass, Sem 2 is
        // still mid-year for a 3-semester course, so canSemesterPromote() allows a second
        // hop where a 2-semester course would already be at year-end and reject it).
        $studentIds = array_unique($request->student_ids);

        if ($held = $this->holdForExcessReview($studentIds)) {
            return $held;
        }

        foreach ($studentIds as $sid) {
            try {
                DB::transaction(function () use ($sid, $instituteId, $request, &$promoted) {
                    // lockForUpdate prevents concurrent promotions of the same student
                    // (double-click / two staff tabs) from both reading the same semester
                    // and advancing it twice.
                    $student = Student::with(['stream.course', 'coursePart', 'session', 'educationDetails'])
                        ->where('id', $sid)
                        ->where('institute_id', $instituteId)
                        ->where('status', 'active')
                        ->lockForUpdate()
                        ->first();

                    if (!$student) {
                        throw new \RuntimeException("Student #{$sid} not found.");
                    }

                    $this->ensureStaffCanAccessStudent($student);

                    if (!$student->coursePart) {
                        throw new \RuntimeException("{$student->name}: current year/part is not set.");
                    }

                    if (!$this->canSemesterPromote($student)) {
                        throw new \RuntimeException("{$student->name} is in the year-end semester. Please use Session Promotion instead.");
                    }

                    $sessionId = (int) $student->academic_session_id;
                    $due = $this->getWalletDue($student, $sessionId);
                    $toSemester = $this->nextSemester($student);
                    $targetPart = $this->targetPartForStudent($student, $toSemester) ?? $student->coursePart;

                    $this->snapshotIdentity($student, $sessionId, StudentAcademicIdentity::SOURCE_PRE_SEM_PROMOTE);

                    $log = PromotionLog::create([
                        'institute_id'         => $instituteId,
                        'student_id'           => $student->id,
                        'promotion_type'       => 'semester',
                        'from_session_id'      => $sessionId,
                        'from_course_part_id'  => $student->course_part_id,
                        'from_semester'        => $student->current_semester,
                        'to_session_id'        => $sessionId,
                        'to_course_part_id'    => $targetPart?->id ?? $student->course_part_id,
                        'to_semester'          => $toSemester,
                        'dues_carried_forward' => $due,
                        'carry_forward_context' => $this->carryForwardContext($student, $student->session),
                        'status'               => 'promoted',
                        'remarks'              => $request->remarks,
                        'promoted_by'          => $this->promotedBy(),
                        'promoted_by_role'     => $this->promotedByRole(),
                    ]);
                    $this->clearBacklogs($student, $request, $log);

                    $student->update([
                        'course_part_id'   => $targetPart?->id ?? $student->course_part_id,
                        'current_semester' => $toSemester,
                    ]);

                    $student->refresh();
                    $student->load(['stream.course', 'coursePart', 'session']);

                    $this->upsertCurrentIdentity($student, $sessionId, StudentAcademicIdentity::SOURCE_PROMOTION);
                    $this->applyPromotionFee($student, $sessionId, $toSemester, $log);

                    // Fees that differ per semester: whatever excess the closed semester left over is set
                    // against the new semester's fees (same order as One-time pay); if some is still left
                    // it stays as excess until the session promotion turns it into an advance. A course
                    // whose fees are yearly charges nothing here, so nothing moves.
                    if (StudentTransaction::where('promotion_log_id', $log->id)->where('des', 'like', 'Promotion fee:%')->exists()) {
                        $this->runAddOn(fn() => ExcessAdjustmentService::apply($student, $sessionId, [
                            'type' => $this->currentStaff() ? 'staff' : 'admin',
                            'id'   => $this->authenticatedUser()?->id,
                        ]), 'excess adjustment', $student);
                    }

                    // Carry forward semester-frequency transport to the new semester for
                    // students who are still riding an active route. A student who is
                    // stopping is expected to already have had their allocation closed
                    // via the Transport module before promotion runs; this is a no-op
                    // for anyone with no active semester-frequency allocation.
                    WalletService::carryForwardSemesterTransport($student, $sessionId);

                    $promoted++;
                });
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();
                Log::warning("Semester promotion failed for student {$sid}: " . $e->getMessage());
            }
        }

        $msg = '';
        if ($promoted) {
            $msg .= "{$promoted} student(s) promoted to the next semester within the same session. ";
        }
        if ($errors) {
            $msg .= 'Errors: ' . implode(', ', $errors);
        }

        return back()->with($promoted ? 'success' : 'warning', trim($msg) ?: 'No students were promoted.');
    }

    public function sessionIndex(Request $request)
    {
        $this->ensurePromotionAccess();
        $instituteId   = $this->instituteId();
        $activeSession = AcademicSession::viewSession($instituteId);
        $sessions      = AcademicSession::where('institute_id', $instituteId)->orderByDesc('id')->get();
        $courses       = Course::where('institute_id', $instituteId)->where('status', true)->orderBy('name')->get();
        $fromSessionId = $request->from_session_id ?? $activeSession?->id;
        $toSessionId   = $request->to_session_id;
        $courseId      = $request->course_id;

        $this->ensureStaffCanAccessSession($fromSessionId ? (int) $fromSessionId : null);
        $this->ensureStaffCanAccessSession($toSessionId ? (int) $toSessionId : null);
        $this->ensureStaffCanAccessCourse($courseId ? (int) $courseId : null);

        $query = Student::with(['stream.course', 'coursePart', 'session', 'wallets', 'pendingBacklogs.subject'])
            ->where('institute_id', $instituteId)
            ->where('status', 'active');
        $this->applyStudentAccessScope($query);

        // Only show students eligible for session promotion:
        // — at their year-end semester (current_semester == year_number * effective_spy)
        // — non-modular (short-term) courses use mark-complete instead
        $query
            ->whereNotNull('course_part_id')
            ->whereHas('stream.course', fn($cq) => $cq->where('structure_type', '!=', 'modular'))
            ->whereHas('coursePart', function ($cpq) {
                $cpq->whereRaw(
                    '`students`.`current_semester` = `course_parts`.`year_number` * ' .
                    '(SELECT CASE WHEN `c`.`semesters_per_year` > 0 THEN `c`.`semesters_per_year` ' .
                    "WHEN `c`.`structure_type` = 'yearly'    THEN 1 " .
                    "WHEN `c`.`structure_type` = 'trimester' THEN 3 " .
                    'ELSE 2 END ' .
                    'FROM `courses` `c` INNER JOIN `course_streams` `s` ON `s`.`course_id` = `c`.`id` ' .
                    'WHERE `s`.`id` = `students`.`course_stream_id` LIMIT 1)'
                );
            });

        if ($fromSessionId) {
            $query->where('academic_session_id', $fromSessionId);
        }
        if ($courseId) {
            $query->whereHas('stream', fn($q) => $q->where('course_id', $courseId));
        }
        if ($request->search) {
            $s = $this->escapeLike($request->search);
            $query->where(fn($q) => $q->where('name', 'like', "%{$s}%")
                ->orWhere('student_uid', 'like', "%{$s}%")
                ->orWhere('mobile', 'like', "%{$s}%"));
        }

        $students = $query->orderBy('name')->paginate(50)->withQueryString();
        foreach ($students as $student) {
            $student->promotion_due = WalletService::getStudentSummary($student, (int) $student->academic_session_id)['total_due'];
            $student->is_final_year = $this->checkNextPart($student)['is_last'];
        }

        // Preload subjects by (course_stream_id, year_number) for the backlog subject picker in the view —
        // this mirrors syncSubjectsForTargetPart()'s source of truth (course_stream_subjects), not the
        // unused course_part_subject pivot.
        $streamIds   = $students->pluck('course_stream_id')->filter()->unique()->values();
        $yearNumbers = $students->pluck('coursePart.year_number')->filter()->unique()->values();
        $subjectsByStreamYear = [];
        if ($streamIds->isNotEmpty() && $yearNumbers->isNotEmpty()) {
            $subjectsByStreamYear = CourseStreamSubject::with('subject')
                ->whereIn('course_stream_id', $streamIds)
                ->whereIn('year_number', $yearNumbers)
                ->where('is_active', true)
                ->get()
                ->groupBy(fn($m) => $m->course_stream_id . '_' . $m->year_number)
                ->map(fn($g) => $g->map(fn($m) => [
                    'id'   => $m->subject_id,
                    'name' => $m->subject?->name,
                    'code' => $m->subject?->code ?? '',
                ])->values())
                ->toArray();
        }

        $fromSessionObj = AcademicSession::find($fromSessionId);
        $toSessionObj   = AcademicSession::find($toSessionId);
        $nextSession    = $fromSessionObj ? $this->nextSessionAfter($fromSessionObj) : null;

        return view('institute.admission.promotions.session', compact(
            'students',
            'sessions',
            'courses',
            'fromSessionObj',
            'toSessionObj',
            'nextSession',
            'fromSessionId',
            'toSessionId',
            'activeSession',
            'courseId',
            'subjectsByStreamYear'
        ));
    }

    public function sessionPromote(Request $request)
    {
        $this->ensurePromotionAccess();
        $instituteId = $this->instituteId();
        $request->validate([
            'student_ids'          => 'required|array|min:1',
            'student_ids.*'        => 'integer|exists:students,id',
            'to_session_id'        => ['nullable', 'integer',
                Rule::exists('academic_sessions', 'id')->where('institute_id', $instituteId)],
            'completion_status'    => 'nullable|in:passed_out,backlog,failed,dropped',
            'backlog_subject_ids'  => ['required_if:completion_status,backlog', 'nullable', 'array'],
            'backlog_subject_ids.*'=> ['integer',
                Rule::exists('subjects', 'id')->where('institute_id', $instituteId)],
            'clear_backlog_ids'    => 'nullable|array',
            'clear_backlog_ids.*'  => 'integer',
            'drop_subject_ids'     => 'nullable|array',
            'drop_subject_ids.*'   => ['integer',
                Rule::exists('subjects', 'id')->where('institute_id', $instituteId)],
            'remarks'              => 'nullable|string|max:500',
        ]);

        $promoted = 0;
        $completed = 0;
        $errors = [];

        // De-duplicated for the same reason as semesterPromote() — a duplicate id in one
        // submission (e.g. an overlapping double-click) shouldn't process the same student twice.
        $studentIds = array_unique($request->student_ids);

        if ($held = $this->holdForExcessReview($studentIds)) {
            return $held;
        }

        foreach ($studentIds as $sid) {
            try {
                $result = DB::transaction(function () use ($sid, $instituteId, $request) {
                    // lockForUpdate prevents concurrent session-promotions of the same
                    // student from both reading status='active' and double-promoting.
                    $student = Student::with(['stream.course', 'coursePart', 'session', 'educationDetails'])
                        ->where('id', $sid)
                        ->where('institute_id', $instituteId)
                        ->where('status', 'active')
                        ->lockForUpdate()
                        ->first();

                    if (!$student) {
                        throw new \RuntimeException("Student #{$sid} not found.");
                    }

                    $this->ensureStaffCanAccessStudent($student);

                    if (!$student->coursePart) {
                        throw new \RuntimeException("{$student->name}: current year/part is not set.");
                    }

                    if (!$this->canSessionPromote($student)) {
                        throw new \RuntimeException("{$student->name} is not yet in the year-end semester. Please complete Semester Promotion first.");
                    }

                    // Session promotion crosses an academic_session_id boundary, so an
                    // active transport allocation can't be auto-settled the way semester
                    // promotion does (which closes-and-reopens within the same session,
                    // so crediting the unused portion is offset by a fresh charge). There
                    // is no safe automatic amount to credit here without either
                    // shortchanging the institute or assuming the student continues
                    // transport in the new session — both are judgment calls only staff
                    // should make. Block promotion until they explicitly close (or
                    // transfer) the allocation via the Transport module; whatever balance
                    // remains after that is carried forward correctly below.
                    $hasActiveTransport = TransportAllocation::where('student_id', $student->id)
                        ->where('academic_session_id', $student->academic_session_id)
                        ->where('is_active', true)
                        ->exists();

                    if ($hasActiveTransport) {
                        throw new \RuntimeException("{$student->name}: has an active transport allocation. Please close or transfer it in the Transport module before session promotion — the due amount will carry forward correctly once settled.");
                    }

                    $check = $this->checkNextPart($student);

                    // Computed per-branch below (not here) — the failed/default branches
                    // need to carry any transport due into the new session first, or it
                    // would be double-counted (once under its own label there, once here
                    // in the generic "Previous Due" figure). See
                    // WalletService::carryForwardTransportDuesOnSessionPromotion().
                    $due = null;

                    $this->snapshotIdentity(
                        $student,
                        $student->academic_session_id,
                        StudentAcademicIdentity::SOURCE_PRE_SESSION_PROMOTE
                    );

                    if ($check['is_last']) {
                        // ── FINAL YEAR: apply terminal outcome ───────────────────────
                        // No target session exists for a terminal outcome, so there's
                        // nowhere to carry a transport due into — it's included here as-is,
                        // same as every other pending fee.
                        $due = $this->getWalletDue($student, $student->academic_session_id);
                        $terminalStatus = $this->normalizeTerminalStatus($request->input('completion_status'));
                        $log = PromotionLog::create([
                            'institute_id'         => $instituteId,
                            'student_id'           => $student->id,
                            'promotion_type'       => 'session',
                            'from_session_id'      => $student->academic_session_id,
                            'from_course_part_id'  => $student->course_part_id,
                            'from_semester'        => $student->current_semester,
                            'to_session_id'        => null,
                            'to_course_part_id'    => null,
                            'to_semester'          => null,
                            'dues_carried_forward' => $due,
                            'carry_forward_context' => $this->carryForwardContext($student, $student->session),
                            'status'               => $this->promotionLogStatusForTerminal($terminalStatus),
                            'terminal_status'      => $terminalStatus,
                            'remarks'              => trim(ucwords(str_replace('_', ' ', $terminalStatus)) . '. ' . ($request->remarks ?? '')),
                            'promoted_by'          => $this->promotedBy(),
                            'promoted_by_role'     => $this->promotedByRole(),
                        ]);

                        // Backlog subject tracking for final-year backlog outcome
                        $this->clearBacklogs($student, $request, $log);
                        if ($terminalStatus === 'backlog') {
                            $subjects = $this->resolveBacklogSubjects($request->input('backlog_subject_ids', []));
                            if ($subjects) {
                                $log->update(['backlog_subjects' => $subjects]);
                            }
                            $this->recordBacklogs($student, $request->input('backlog_subject_ids', []), $log);
                        }

                        // Bug 8: audit ledger entry for outstanding dues at exit
                        $this->recordTerminalDue($student, $student->academic_session_id, $due, $log, $terminalStatus);

                        // Cash paid beyond the fees is owed back: raise a refund request for the admin.
                        $this->runAddOn(fn() => AdvanceService::settle($student, $student->session ?: AcademicSession::find($student->academic_session_id), null, $log), 'refund', $student);

                        $this->upsertCurrentIdentity(
                            $student,
                            $student->academic_session_id,
                            StudentAcademicIdentity::SOURCE_PROMOTION,
                            ['remarks' => 'Final outcome: ' . ucwords(str_replace('_', ' ', $terminalStatus))]
                        );

                        $student->update(['status' => $terminalStatus]);

                        return 'completed';
                    }

                    // ── NON-FINAL YEAR: branch on outcome ────────────────────────────
                    $completionStatus = $request->input('completion_status');

                    // DROPPED: student leaves — no session move needed
                    if ($completionStatus === 'dropped') {
                        // No target session here either — same reasoning as the terminal
                        // branch above.
                        $due = $this->getWalletDue($student, $student->academic_session_id);
                        $droppedLog = PromotionLog::create([
                            'institute_id'         => $instituteId,
                            'student_id'           => $student->id,
                            'promotion_type'       => 'session',
                            'from_session_id'      => $student->academic_session_id,
                            'from_course_part_id'  => $student->course_part_id,
                            'from_semester'        => $student->current_semester,
                            'to_session_id'        => null,
                            'to_course_part_id'    => null,
                            'to_semester'          => null,
                            'dues_carried_forward' => $due,
                            'carry_forward_context' => $this->carryForwardContext($student, $student->session),
                            'status'               => 'dropped',
                            'terminal_status'      => 'dropped',
                            'remarks'              => trim('Dropped. ' . ($request->remarks ?? '')),
                            'promoted_by'          => $this->promotedBy(),
                            'promoted_by_role'     => $this->promotedByRole(),
                        ]);
                        // Bug 8: audit ledger entry for outstanding dues at exit
                        $this->recordTerminalDue($student, $student->academic_session_id, $due, $droppedLog, 'dropped');
                        $this->runAddOn(fn() => AdvanceService::settle($student, $student->session ?: AcademicSession::find($student->academic_session_id), null, $droppedLog), 'refund', $student);
                        $student->update(['status' => 'dropped']);
                        return 'completed';
                    }

                    // FAILED: year-back — same year/part, move to new session only
                    if ($completionStatus === 'failed') {
                        if (!$request->filled('to_session_id')) {
                            throw new \RuntimeException("Select a target session for year-back of {$student->name}.");
                        }
                        $toSession   = $this->resolveTargetSession((int) $request->to_session_id, $student);
                        if ((int) $student->academic_session_id === (int) $toSession->id) {
                            throw new \RuntimeException("{$student->name} is already in the {$toSession->name} session.");
                        }

                        // Move any outstanding transport due into the new session BEFORE
                        // computing "Previous Due" below, so it isn't double-counted.
                        WalletService::carryForwardTransportDuesOnSessionPromotion(
                            $student,
                            $student->academic_session_id,
                            $toSession->id
                        );
                        $due = $this->getWalletDue($student, $student->academic_session_id);

                        $bounds      = $this->currentPartBounds($student);
                        $fromSession = $student->session ?: AcademicSession::find($student->academic_session_id);

                        $log = PromotionLog::create([
                            'institute_id'         => $instituteId,
                            'student_id'           => $student->id,
                            'promotion_type'       => 'session',
                            'from_session_id'      => $student->academic_session_id,
                            'from_course_part_id'  => $student->course_part_id,
                            'from_semester'        => $student->current_semester,
                            'to_session_id'        => $toSession->id,
                            'to_course_part_id'    => $student->course_part_id,  // same part (year-back)
                            'to_semester'          => $bounds['start'],           // reset to year start
                            'dues_carried_forward' => $due,
                            'carry_forward_context' => $this->carryForwardContext($student, $fromSession),
                            'status'               => 'failed',
                            'remarks'              => trim('Year-back. ' . ($request->remarks ?? '')),
                            'promoted_by'          => $this->promotedBy(),
                            'promoted_by_role'     => $this->promotedByRole(),
                        ]);

                        $this->clearBacklogs($student, $request, $log);
                        $this->syncSubjectsForTargetPart($student, $toSession->id, $student->coursePart);
                        $this->carryForwardDue($student, $fromSession, $toSession, $due, $log);
                        // Leftover excess (nothing pending to set it against) moves to the new session as advance.
                        $this->runAddOn(fn() => AdvanceService::settle($student, $fromSession, $toSession, $log), 'advance', $student);
                        $student->update([
                            'academic_session_id' => $toSession->id,
                            'current_semester'    => $bounds['start'],
                            // course_part_id unchanged — student repeats the same year
                        ]);
                        $student->refresh();
                        $student->load(['stream.course', 'coursePart', 'session']);
                        $this->upsertCurrentIdentity($student, $toSession->id,
                            StudentAcademicIdentity::SOURCE_SESSION_PROMOTION,
                            ['remarks' => 'Year-back from ' . ($fromSession?->name ?? 'Previous Session')]);
                        $this->applyPromotionFee($student, $toSession->id, $bounds['start'], $log);
                        return 'promoted';
                    }

                    // DEFAULT / BACKLOG: promote to next year in new session
                    if (!$request->filled('to_session_id')) {
                        throw new \RuntimeException("Please select a 'To Session' for {$student->name}.");
                    }

                    $toSession = $this->resolveTargetSession((int) $request->to_session_id, $student);

                    if ((int) $student->academic_session_id === (int) $toSession->id) {
                        throw new \RuntimeException("{$student->name} is already in the {$toSession->name} session.");
                    }

                    // Move any outstanding transport due into the new session BEFORE
                    // computing "Previous Due" below, so it isn't double-counted.
                    WalletService::carryForwardTransportDuesOnSessionPromotion(
                        $student,
                        $student->academic_session_id,
                        $toSession->id
                    );
                    $due = $this->getWalletDue($student, $student->academic_session_id);

                    $toSemester  = $this->nextSemester($student);
                    $nextPart    = $this->targetPartForStudent($student, $toSemester);
                    $fromSession = $student->session ?: AcademicSession::find($student->academic_session_id);
                    $isBacklog   = $completionStatus === 'backlog';

                    if (!$nextPart) {
                        throw new \RuntimeException("Target part for Semester {$toSemester} is missing for {$student->name}.");
                    }

                    $log = PromotionLog::create([
                        'institute_id'         => $instituteId,
                        'student_id'           => $student->id,
                        'promotion_type'       => 'session',
                        'from_session_id'      => $student->academic_session_id,
                        'from_course_part_id'  => $student->course_part_id,
                        'from_semester'        => $student->current_semester,
                        'to_session_id'        => $toSession->id,
                        'to_course_part_id'    => $nextPart->id,
                        'to_semester'          => $toSemester,
                        'dues_carried_forward' => $due,
                        'carry_forward_context' => $this->carryForwardContext($student, $fromSession),
                        'status'               => $isBacklog ? 'backlog' : 'promoted',
                        'remarks'              => $request->remarks,
                        'promoted_by'          => $this->promotedBy(),
                        'promoted_by_role'     => $this->promotedByRole(),
                    ]);

                    // Backlog subject tracking for non-final-year backlog outcome
                    $this->clearBacklogs($student, $request, $log);
                    if ($isBacklog) {
                        $subjects = $this->resolveBacklogSubjects($request->input('backlog_subject_ids', []));
                        if ($subjects) {
                            $log->update(['backlog_subjects' => $subjects]);
                        }
                        $this->recordBacklogs($student, $request->input('backlog_subject_ids', []), $log);
                    }

                    $dropSubjectIds = array_map('intval', (array) $request->input('drop_subject_ids', []));
                    $this->syncSubjectsForTargetPart($student, $toSession->id, $nextPart, $dropSubjectIds);
                    if ($dropSubjectIds) {
                        $names = Subject::whereIn('id', $dropSubjectIds)->pluck('name')->implode(', ');
                        $log->update(['remarks' => trim($log->remarks . ' Subject dropped: ' . $names)]);
                        foreach (array_unique($dropSubjectIds) as $dropId) {
                            StudentSubjectDrop::create([
                                'institute_id'        => $instituteId,
                                'student_id'          => $student->id,
                                'subject_id'          => $dropId,
                                'academic_session_id' => $toSession->id,
                                'year_number'         => $nextPart->year_number,
                                'promotion_log_id'    => $log->id,
                                'dropped_by'          => $this->promotedBy(),
                            ]);
                        }
                    }
                    $this->carryForwardDue($student, $fromSession, $toSession, $due, $log);
                    // Leftover excess (nothing pending to set it against) moves to the new session as advance.
                    $this->runAddOn(fn() => AdvanceService::settle($student, $fromSession, $toSession, $log), 'advance', $student);

                    $student->update([
                        'academic_session_id' => $toSession->id,
                        'course_part_id'      => $nextPart->id,
                        'current_semester'    => $toSemester,
                        'status'              => 'active', // backlog students stay active; they carry subjects to next year
                    ]);

                    $student->refresh();
                    $student->load(['stream.course', 'coursePart', 'session']);

                    $this->upsertCurrentIdentity(
                        $student,
                        $toSession->id,
                        StudentAcademicIdentity::SOURCE_SESSION_PROMOTION,
                        ['remarks' => ($isBacklog ? 'Promoted with backlog from ' : 'Promoted from ')
                            . ($fromSession?->name ?? 'Previous Session')]
                    );

                    $this->applyPromotionFee($student, $toSession->id, $toSemester, $log);

                    return 'promoted';
                });

                if ($result === 'completed') {
                    $completed++;
                } else {
                    $promoted++;
                }
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();
                Log::warning("Session promotion failed for student {$sid}: " . $e->getMessage());
            }
        }

        $msg = '';
        $messageTargetSession = $request->filled('to_session_id')
            ? AcademicSession::where('institute_id', $instituteId)->find($request->to_session_id)?->name
            : null;
        if ($promoted) {
            $msg .= "{$promoted} student(s) promoted to " . ($messageTargetSession ?: 'the selected session') . ". ";
        }
        if ($completed) {
            $msg .= "{$completed} student(s) final outcome updated. ";
        }
        if ($errors) {
            $msg .= 'Errors: ' . implode(', ', $errors);
        }

        return back()->with(($promoted || $completed) ? 'success' : 'warning', trim($msg) ?: 'No changes were made.');
    }

    // ── Single-student session promotion (search-first) ────────────────────
    // Same filters/eligibility/promotion logic as sessionIndex()/sessionPromote() —
    // this just adds a one-student-at-a-time review screen in front of them.
    // The promote form on this page still submits to the existing session.do route.

    public function singleIndex(Request $request)
    {
        $this->ensurePromotionAccess();
        $instituteId   = $this->instituteId();
        $activeSession = AcademicSession::viewSession($instituteId);
        $sessions      = AcademicSession::where('institute_id', $instituteId)->orderByDesc('id')->get();
        $courses       = Course::where('institute_id', $instituteId)->where('status', true)->orderBy('name')->get();
        $fromSessionId = $request->from_session_id ?? $activeSession?->id;
        $courseId      = $request->course_id;

        $this->ensureStaffCanAccessSession($fromSessionId ? (int) $fromSessionId : null);
        $this->ensureStaffCanAccessCourse($courseId ? (int) $courseId : null);

        $student         = null;
        $check           = null;
        $partMissing     = false;
        $walletDue       = 0.0;
        $feeSummary      = null;
        $subjectsForPart = [];
        $dropSubjectOptions = collect();
        $promotionLogs   = collect();

        if ($request->filled('student_id')) {
            // Not filtered to status='active' — after a promotion the status becomes
            // terminal, but sessionPromote()'s back() redirect returns here and the
            // page must still render the (now-updated) student.
            $student = Student::with([
                    'stream.course', 'coursePart', 'session',
                    'activeTransportAllocation.route', 'activeTransportAllocation.stop',
                    'activeTransportAllocation.vehicle', 'activeTransportAllocation.driver',
                    'transportAllocations.route', 'transportAllocations.stop',
                ])
                ->where('institute_id', $instituteId)
                ->findOrFail($request->student_id);

            $this->ensureStaffCanAccessStudent($student);

            $partMissing = !$student->coursePart;
            if (!$partMissing) {
                $check = $this->checkNextPart($student);
            }

            $walletDue  = $this->getWalletDue($student, (int) $student->academic_session_id);
            $feeSummary = WalletService::getStudentSummary($student, (int) $student->academic_session_id);

            if ($student->course_stream_id && $student->coursePart?->year_number) {
                $subjectsForPart = CourseStreamSubject::with('subject')
                    ->where('course_stream_id', $student->course_stream_id)
                    ->where('year_number', $student->coursePart->year_number)
                    ->where('is_active', true)
                    ->get()
                    ->map(fn($m) => [
                        'id'   => $m->subject_id,
                        'name' => $m->subject?->name,
                        'code' => $m->subject?->code ?? '',
                    ])
                    ->values();
            }

            $promotionLogs = PromotionLog::with(['fromSession', 'toSession'])
                ->where('institute_id', $instituteId)
                ->where('student_id', $student->id)
                ->orderByDesc('id')
                ->get();

            // Subjects of the NEXT year the student may drop (university rule: one subject) —
            // compulsory ones are never droppable.
            if ($check && $check['next_part']) {
                $dropSubjectOptions = CourseStreamSubject::with('subject')
                    ->where('course_stream_id', $student->course_stream_id)
                    ->where('year_number', $check['next_part']->year_number)
                    ->where('is_active', true)
                    ->where('subject_role', '!=', 'compulsory')
                    ->get()
                    ->map(fn($m) => ['id' => $m->subject_id, 'name' => $m->subject?->name])
                    ->unique('id')->values();
            }
        }

        return view('institute.admission.promotions.single', compact(
            'student', 'check', 'partMissing', 'walletDue', 'feeSummary', 'dropSubjectOptions',
            'subjectsForPart', 'promotionLogs', 'sessions', 'courses',
            'fromSessionId', 'courseId', 'activeSession'
        ));
    }

    public function singleSearchStudents(Request $request)
    {
        $this->ensurePromotionAccess();
        $instituteId = $this->instituteId();

        $fromSessionId = $request->from_session_id;
        $courseId      = $request->course_id;
        $search        = trim((string) $request->q);

        $this->ensureStaffCanAccessSession($fromSessionId ? (int) $fromSessionId : null);
        $this->ensureStaffCanAccessCourse($courseId ? (int) $courseId : null);

        if (mb_strlen($search) < 2) {
            return response()->json([]);
        }

        // Not restricted to promotion-eligible students — staff should be able to find
        // and open any active student matching the filters; the detail page's eligibility
        // banner explains why promotion is or isn't available for that student right now.
        $query = Student::with(['stream.course', 'coursePart', 'session'])
            ->where('institute_id', $instituteId)
            ->where('status', 'active');
        $this->applyStudentAccessScope($query);

        if ($fromSessionId) {
            $query->where('academic_session_id', $fromSessionId);
        }
        if ($courseId) {
            $query->whereHas('stream', fn($q) => $q->where('course_id', $courseId));
        }

        $s = $this->escapeLike($search);
        $query->where(fn($q) => $q->where('name', 'like', "%{$s}%")
            ->orWhere('student_uid', 'like', "%{$s}%")
            ->orWhere('mobile', 'like', "%{$s}%"));

        $students = $query->orderBy('name')->limit(15)->get();

        return response()->json($students->map(fn($st) => [
            'id'            => $st->id,
            'name'          => $st->name,
            'student_uid'   => $st->student_uid,
            'enrollment_no' => $st->enrollment_no,
            'mobile'        => $st->mobile,
            'father_name'   => $st->father_name,
            'mother_name'   => $st->mother_name,
            'course'        => $st->stream?->course?->name ?? '',
            'stream'        => $st->stream?->name ?? '',
            'session'       => $st->session?->name ?? '',
            'sem'           => $st->current_semester,
        ]));
    }

    public function reversePromotion(Request $request, PromotionLog $log)
    {
        $this->ensurePromotionAccess();
        $instituteId = $this->instituteId();
        abort_if($log->institute_id !== $instituteId, 403);
        abort_if($log->is_reversed, 422, 'This promotion has already been reversed.');

        $this->ensureReverseSafety($log);

        $student = Student::findOrFail($log->student_id);
        $this->ensureStaffCanAccessStudent($student);

        DB::transaction(function () use ($log, $student, $request) {
            $previousIdentity = $this->getCurrentIdentityForState(
                $student->id,
                $log->from_session_id,
                $log->from_semester
            );

            $student->update([
                'academic_session_id' => $log->from_session_id,
                'course_part_id'      => $log->from_course_part_id,
                'current_semester'    => $log->from_semester,
                'status'              => $previousIdentity?->student_status_snapshot ?? 'active',
                'sr_no'               => $previousIdentity?->sr_no_snapshot ?? $student->sr_no,
                'enrollment_no'       => $previousIdentity?->enrollment_no_snapshot ?? $student->enrollment_no,
                'roll_no'             => $previousIdentity?->roll_no ?? $student->roll_no,
                'institute_form_no'   => $previousIdentity?->institute_form_no_snapshot ?? $student->institute_form_no,
                'exam_form_no'        => $previousIdentity?->exam_form_no_snapshot ?? $student->exam_form_no,
                'uin_no'              => $previousIdentity?->uin_no_snapshot ?? $student->uin_no,
                'reference_no'        => $previousIdentity?->reference_no_snapshot ?? $student->reference_no,
                'reference_by'        => $previousIdentity?->reference_by_snapshot ?? $student->reference_by,
                'admission_source'    => $previousIdentity?->admission_source_snapshot ?? $student->admission_source,
                'admission_source_id' => $previousIdentity?->admission_source_id_snapshot ?? $student->admission_source_id,
                'submitted_date'      => $previousIdentity?->submitted_date_snapshot ?? $student->submitted_date,
                'admission_date'      => $previousIdentity?->admission_date_snapshot ?? $student->admission_date,
            ]);

            if (
                in_array($log->promotion_type, ['session', 'readmission'], true)
                && $log->to_session_id !== $log->from_session_id
                && $log->to_session_id
            ) {
                if ($log->promotion_type === 'session') {
                    StudentSubject::where('student_id', $student->id)
                        ->where('academic_session_id', $log->to_session_id)
                        ->delete();
                }

                StudentAcademicIdentity::where('student_id', $student->id)
                    ->where('academic_session_id', $log->to_session_id)
                    ->whereIn('source', [
                        StudentAcademicIdentity::SOURCE_SESSION_PROMOTION,
                        StudentAcademicIdentity::SOURCE_PROMOTION,
                    ])
                    ->delete();
            }

            if ($log->promotion_type === 'semester') {
                StudentAcademicIdentity::where('student_id', $student->id)
                    ->where('academic_session_id', $log->to_session_id)
                    ->where('semester_at_time', $log->to_semester)
                    ->where('source', StudentAcademicIdentity::SOURCE_PROMOTION)
                    ->delete();
            }

            $reverseLog = PromotionLog::create([
                'institute_id'        => $log->institute_id,
                'student_id'          => $log->student_id,
                'promotion_type'      => $log->promotion_type,
                'from_session_id'     => $log->to_session_id,
                'from_course_part_id' => $log->to_course_part_id,
                'from_semester'       => $log->to_semester,
                'to_session_id'       => $log->from_session_id,
                'to_course_part_id'   => $log->from_course_part_id,
                'to_semester'         => $log->from_semester,
                'status'              => 'reversed',
                'terminal_status'     => $log->terminal_status,
                'remarks'             => 'Reversal of log #' . $log->id . '. Reason: ' . ($request->reason ?? 'Not given'),
                'promoted_by'         => $this->promotedBy(),
                'promoted_by_role'    => $this->promotedByRole(),
            ]);

            $this->reversePromotionTransactions($student, $log, $reverseLog);
            AdvanceService::reverseForLog($log, $student);

            // Backlogs this promotion recorded go away; backlogs it cleared are open again.
            StudentBacklog::where('promotion_log_id', $log->id)->delete();
            StudentSubjectDrop::where('promotion_log_id', $log->id)->delete();
            StudentBacklog::where('cleared_promotion_log_id', $log->id)
                ->update(['cleared_at' => null, 'cleared_by' => null, 'cleared_promotion_log_id' => null]);

            $log->update([
                'is_reversed'        => true,
                'reversed_by_log_id' => $reverseLog->id,
                'reversed_at'        => now(),
                'reversed_by'        => $this->promotedBy(),
            ]);
        });

        return back()->with('success', "Promotion reversed successfully. {$student->name} has been restored to the previous state.");
    }

    public function identityIndex(Request $request)
    {
        $this->ensurePromotionAccess();
        $instituteId   = $this->instituteId();
        $activeSession = AcademicSession::viewSession($instituteId);
        $sessions      = AcademicSession::where('institute_id', $instituteId)->orderByDesc('id')->get();
        $courses       = Course::where('institute_id', $instituteId)->where('status', true)->orderBy('name')->get();
        $courseParts   = CoursePart::with('course')
            ->whereHas('course', fn($q) => $q->where('institute_id', $instituteId))
            ->orderBy('course_id')
            ->orderBy('year_number')
            ->get();
        $sessionId     = $request->session_id ?? $activeSession?->id;

        $this->ensureStaffCanAccessSession($sessionId ? (int) $sessionId : null);
        $this->ensureStaffCanAccessCourse($request->filled('course_id') ? (int) $request->course_id : null);

        $query = StudentAcademicIdentity::with(['student.stream.course', 'student.coursePart', 'session', 'course', 'coursePart'])
            ->where('institute_id', $instituteId)
            ->realOnly();
        $this->applyIdentityAccessScope($query);

        $applyIdentityFilters = function ($q) use ($sessionId, $request) {
            // Only currently-active students — this page manages ongoing office
            // numbers for enrolled students, not passed-out/dropped history.
            $q->whereHas('student', fn($sq) => $sq->where('status', 'active'));
            if ($sessionId) {
                $q->where('academic_session_id', $sessionId);
            }
            if ($request->course_id) {
                $q->where('course_id', $request->course_id);
            }
            if ($request->course_part_id) {
                $q->where('course_part_id', $request->course_part_id);
            }
            if ($request->current_semester) {
                $q->where('semester_at_time', $request->current_semester);
            }
            if ($request->pending === 'roll') {
                $q->whereNull('roll_no');
            }
            if ($request->search) {
                $s = $this->escapeLike($request->search);
                $q->whereHas('student', fn($sq) => $sq->where('name', 'like', "%{$s}%")
                    ->orWhere('student_uid', 'like', "%{$s}%"));
            }
        };
        $applyIdentityFilters($query);

        // The id of each student's latest (current-stage) identity row — a promoted
        // student has multiple identity rows (pre- and post-promotion) in the same
        // session, and editing an older, superseded row here would silently corrupt
        // that semester's frozen snapshot. By default only these rows are listed;
        // when a specific Source is picked to inspect history, older rows are still
        // shown but marked read-only in the view.
        $latestIdQuery = StudentAcademicIdentity::where('institute_id', $instituteId)->realOnly();
        $this->applyIdentityAccessScope($latestIdQuery);
        $applyIdentityFilters($latestIdQuery);
        $latestIds = $latestIdQuery->groupBy('student_id')->selectRaw('MAX(id) as id')->pluck('id');

        if ($request->filled('source')) {
            $query->where('source', $request->source);
        } else {
            $query->whereIn('id', $latestIds);
        }

        $identities = $query->orderBy('academic_session_id')
            ->orderBy('semester_at_time')
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString();

        // Banner should reflect the whole session regardless of the course/part/search
        // filters above — but still only current-stage rows for active students.
        $sessionLatestIdQuery = StudentAcademicIdentity::where('institute_id', $instituteId)
            ->where('academic_session_id', $sessionId)
            ->realOnly()
            ->whereHas('student', fn($sq) => $sq->where('status', 'active'));
        $this->applyIdentityAccessScope($sessionLatestIdQuery);
        $sessionLatestIds = $sessionLatestIdQuery->groupBy('student_id')->selectRaw('MAX(id) as id')->pluck('id');

        $pendingCountQuery = StudentAcademicIdentity::where('institute_id', $instituteId)
            ->where('academic_session_id', $sessionId)
            ->realOnly()
            ->whereIn('id', $sessionLatestIds)
            ->whereNull('roll_no');
        $this->applyIdentityAccessScope($pendingCountQuery);
        $pendingCount = $pendingCountQuery->count();

        // Roll No. is always offered — it's this page's core purpose and stays available
        // even if an institute hasn't explicitly enabled it in Form Builder. (form_no /
        // "Serial No." used to live here too, but it was a mislabeled, unrelated identity
        // field that was accidentally syncing into student.sr_no — removed.)
        $coreFieldOptions = ['roll_no' => 'Roll No.'];
        $allFieldOptions  = $coreFieldOptions + $this->officeExtraFieldOptions($instituteId);

        $selectedFields = array_values(array_intersect(
            (array) $request->query('fields', []),
            array_keys($allFieldOptions)
        ));
        if (empty($selectedFields)) {
            $selectedFields = array_keys($coreFieldOptions);
        }

        return view('institute.admission.promotions.identity', compact(
            'identities',
            'sessions',
            'courses',
            'courseParts',
            'sessionId',
            'activeSession',
            'pendingCount',
            'allFieldOptions',
            'selectedFields',
            'latestIds'
        ));
    }

    public function bulkCorrectionIndex(Request $request)
    {
        $this->ensurePromotionAccess();
        $extra = [];
        $token = $request->query('upload_token');
        if ($token) {
            $upload = $this->readBulkCorrectionUpload($token);
            if ($upload && (int) ($upload['institute_id'] ?? 0) === $this->instituteId()) {
                $extra['mappingUpload'] = $this->buildBulkMappingUpload(
                    $token,
                    $upload['headers'] ?? [],
                    $upload['rows'] ?? []
                );
            }
        }

        return view('institute.admission.bulk-correction', $this->bulkCorrectionPageData($request, $extra));
    }

    public function bulkCorrectionTemplate(Request $request)
    {
        return $this->identityTemplate($request);
    }

    public function bulkCorrectionUpload(Request $request)
    {
        $this->ensurePromotionAccess();
        $request->validate([
            'bulk_file' => 'required|file|mimes:csv,txt,xlsx|max:5120',
            'session_id' => 'nullable|integer',
            'course_type_id' => 'nullable|integer',
            'course_id' => 'nullable|integer',
            'course_stream_id' => 'nullable|integer',
            'current_semester' => 'nullable|integer|min:0|max:60',
        ]);

        try {
            $rows = SimpleSpreadsheet::read(
                $request->file('bulk_file')->getRealPath(),
                $request->file('bulk_file')->getClientOriginalExtension()
            );
        } catch (\Throwable $exception) {
            return back()->with('warning', $exception->getMessage());
        }

        if (count($rows) < 2) {
            return back()->with('warning', 'Uploaded file is empty or has no student rows.');
        }

        $headerRow = array_map(fn($heading) => trim((string) $heading), array_shift($rows));
        $token = $this->storeBulkCorrectionUpload([
            'institute_id' => $this->instituteId(),
            'context' => [
                'session_id' => $request->input('session_id'),
                'course_type_id' => $request->input('course_type_id'),
                'course_id' => $request->input('course_id'),
                'course_stream_id' => $request->input('course_stream_id'),
                'current_semester' => $request->input('current_semester'),
            ],
            'headers' => $headerRow,
            'rows' => $rows,
            'original_name' => $request->file('bulk_file')->getClientOriginalName(),
        ]);

        return redirect()->route('admissions.bulk-correction', array_filter([
            'session_id' => $request->input('session_id'),
            'course_type_id' => $request->input('course_type_id'),
            'course_id' => $request->input('course_id'),
            'course_stream_id' => $request->input('course_stream_id'),
            'current_semester' => $request->input('current_semester'),
            'upload_token' => $token,
        ]));
    }

    public function bulkCorrectionApply(Request $request)
    {
        $this->ensurePromotionAccess();
        $request->validate([
            'upload_token' => 'required|string',
            'identity_column' => 'required|string',
            'field_map' => 'nullable|array',
            'field_map.*' => 'nullable|string',
        ]);

        $upload = $this->readBulkCorrectionUpload($request->input('upload_token'));
        if (!$upload || (int) ($upload['institute_id'] ?? 0) !== $this->instituteId()) {
            return redirect()->route('admissions.bulk-correction')->with('warning', 'Uploaded file session expired. Please upload the file again.');
        }

        $headers = $upload['headers'] ?? [];
        $rows = $upload['rows'] ?? [];
        $context = $upload['context'] ?? [];
        $identityColumn = trim((string) $request->input('identity_column'));
        $fieldMap = array_filter((array) $request->input('field_map', []), fn($value) => trim((string) $value) !== '');

        if (!in_array($identityColumn, $headers, true)) {
            return redirect()->route('admissions.bulk-correction', array_filter($context + ['upload_token' => $request->input('upload_token')]))
                ->with('warning', 'Selected UIN column was not found in uploaded file.');
        }

        $duplicateColumns = collect($fieldMap)->duplicates()->filter();
        if ($duplicateColumns->isNotEmpty()) {
            return redirect()->route('admissions.bulk-correction', array_filter($context + ['upload_token' => $request->input('upload_token')]))
                ->with('warning', 'Same Excel column cannot be mapped to multiple software fields.');
        }

        if (empty($fieldMap)) {
            return redirect()->route('admissions.bulk-correction', array_filter($context + ['upload_token' => $request->input('upload_token')]))
                ->with('warning', 'Please map at least one software field to an Excel column.');
        }

        $instituteId = $this->instituteId();
        $fields = collect($this->bulkCorrectionFields($instituteId))->keyBy('key')->all();
        $headerIndexMap = [];
        foreach ($headers as $index => $header) {
            $headerIndexMap[$header] = $index;
        }

        $totalRows = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];
        $successRows = [];

        $contextRequest = new Request(array_filter($context, fn($value) => $value !== null && $value !== ''));

        // Pre-scan UINs so students can be fetched in one query instead of one
        // per row, and so a UIN repeated within the file is caught up front
        // instead of silently applying "last row wins".
        $uinCounts = [];
        foreach ($rows as $row) {
            if (count(array_filter($row, fn($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }
            $rowUin = trim((string) ($row[$headerIndexMap[$identityColumn] ?? null] ?? ''));
            if ($rowUin !== '') {
                $uinCounts[$rowUin] = ($uinCounts[$rowUin] ?? 0) + 1;
            }
        }
        $studentsByUin = $this->bulkCorrectionStudentQuery($contextRequest, $instituteId)
            ->whereIn('uin_no', array_keys($uinCounts))
            ->with('educationDetails')
            ->get()
            ->groupBy('uin_no');

        foreach ($rows as $offset => $row) {
            if (count(array_filter($row, fn($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }

            $rowNumber = $offset + 2;
            $totalRows++;
            $uin = trim((string) ($row[$headerIndexMap[$identityColumn] ?? null] ?? ''));

            if ($uin === '') {
                $errors[] = ['row' => $rowNumber, 'uin' => '', 'student' => '', 'error' => 'Selected UIN column value is required.'];
                $skipped++;
                continue;
            }

            if (($uinCounts[$uin] ?? 0) > 1) {
                $errors[] = ['row' => $rowNumber, 'uin' => $uin, 'student' => '', 'error' => 'UIN appears more than once in the uploaded file. Fix duplicates and re-upload.'];
                $skipped++;
                continue;
            }

            $matches = $studentsByUin->get($uin);
            if (!$matches || $matches->isEmpty()) {
                $errors[] = ['row' => $rowNumber, 'uin' => $uin, 'student' => '', 'error' => 'Student not found in selected session/course/semester context.'];
                $skipped++;
                continue;
            }
            if ($matches->count() > 1) {
                $errors[] = ['row' => $rowNumber, 'uin' => $uin, 'student' => '', 'error' => 'Multiple students share this UIN in this institute. Fix the duplicate UIN before bulk-correcting.'];
                $skipped++;
                continue;
            }
            $student = $matches->first();

            $mappedData = ['uin_no' => $uin];
            foreach ($fieldMap as $fieldKey => $excelColumn) {
                if (!isset($headerIndexMap[$excelColumn], $fields[$fieldKey])) {
                    continue;
                }
                $mappedData[$fieldKey] = trim((string) ($row[$headerIndexMap[$excelColumn]] ?? ''));
            }

            [$studentUpdate, $educationUpdate, $rowErrors] = $this->validateBulkCorrectionRow($mappedData, $fields, $student);

            if ($rowErrors) {
                foreach ($rowErrors as $error) {
                    $errors[] = ['row' => $rowNumber, 'uin' => $uin, 'student' => $student->name, 'error' => $error];
                }
                $skipped++;
                continue;
            }

            if (!$studentUpdate && !$educationUpdate) {
                $errors[] = ['row' => $rowNumber, 'uin' => $uin, 'student' => $student->name, 'error' => 'No mapped values found for update.'];
                $skipped++;
                continue;
            }

            $this->applyBulkStudentRowUpdate($student, $studentUpdate, $educationUpdate);

            $successRows[] = ['row' => $rowNumber, 'uin' => $uin, 'student' => $student->name];
            $updated++;
        }

        $this->deleteBulkCorrectionUpload($request->input('upload_token'));

        $report = [
            'total_rows' => $totalRows,
            'updated' => $updated,
            'skipped' => $skipped,
            'errors' => $errors,
            'success_rows' => $successRows,
        ];

        $message = "{$updated} student records updated. {$skipped} rows failed.";
        return redirect()->route('admissions.bulk-correction', array_filter($context))
            ->with($errors ? 'warning' : 'success', $message)
            ->with('bulkReport', $report);
    }

    public function identityTemplate(Request $request)
    {
        $this->ensurePromotionAccess();
        $instituteId = $this->instituteId();
        $fields = $this->bulkCorrectionFields($instituteId);
        $headers = array_column($fields, 'label');

        $students = $this->bulkCorrectionStudentQuery($request, $instituteId)
            ->with(['session', 'stream.course.type', 'coursePart', 'educationDetails'])
            ->orderBy('name')
            ->get();

        $rows = $students->map(function (Student $student) use ($fields) {
            return array_map(fn($field) => $this->bulkExportValue($student, $field), $fields);
        })->all();

        return SimpleSpreadsheet::download('student-detail-correction-template.xlsx', $headers, $rows);
    }

    public function identityUpdate(Request $request, StudentAcademicIdentity $identity)
    {
        $this->ensurePromotionAccess();
        abort_if($identity->institute_id !== $this->instituteId(), 403);
        $this->ensureStaffCanAccessIdentity($identity);

        $extraFieldOptions = $this->officeExtraFieldOptions($identity->institute_id);

        $rules = [
            'roll_no' => 'nullable|string|max:50',
            'form_no' => 'nullable|string|max:50',
        ];
        foreach ($extraFieldOptions as $key => $label) {
            $rules[$key] = 'nullable|string|max:100';
        }
        $request->validate($rules);

        if ($request->has('roll_no') && $request->roll_no) {
            $exists = StudentAcademicIdentity::where('institute_id', $identity->institute_id)
                ->where('academic_session_id', $identity->academic_session_id)
                ->where('semester_at_time', $identity->semester_at_time)
                ->where('roll_no', $request->roll_no)
                ->where('student_id', '!=', $identity->student_id)
                ->exists();

            if ($exists) {
                return back()->withErrors([
                    'roll_no' => "Roll No {$request->roll_no} already exists in this semester.",
                ]);
            }
        }

        if ($request->has('form_no') && $request->form_no) {
            $exists = StudentAcademicIdentity::where('institute_id', $identity->institute_id)
                ->where('academic_session_id', $identity->academic_session_id)
                ->where('semester_at_time', $identity->semester_at_time)
                ->where('form_no', $request->form_no)
                ->where('student_id', '!=', $identity->student_id)
                ->exists();

            if ($exists) {
                return back()->withErrors([
                    'form_no' => "Form No {$request->form_no} already exists in this semester.",
                ]);
            }
        }

        $identityUpdate = [];
        if ($request->has('roll_no')) {
            $identityUpdate['roll_no'] = $request->roll_no ?: $identity->roll_no;
        }
        if ($request->has('form_no')) {
            $identityUpdate['form_no'] = $request->form_no ?: $identity->form_no;
        }
        if ($identityUpdate) {
            $identity->update($identityUpdate);
        }

        if ($this->shouldSyncStudentIdentityFields($identity)) {
            // Note: form_no (this page's own office-assigned identity field) never syncs
            // to student.sr_no — they are unrelated fields; sr_no is edited via its own
            // "SR No." field below.
            $syncUpdate = [];
            if ($request->has('roll_no') && $request->roll_no) {
                $syncUpdate['roll_no'] = $request->roll_no;
            }
            if ($syncUpdate) {
                Student::where('id', $identity->student_id)->update($syncUpdate);
            }
        }

        $studentUpdate = [];
        foreach ($extraFieldOptions as $key => $label) {
            if ($request->has($key)) {
                $studentUpdate[$key] = $request->input($key) ?: null;
            }
        }
        if ($studentUpdate) {
            Student::where('id', $identity->student_id)->update($studentUpdate);
        }

        return back()->with('success', 'Identity updated.');
    }

    public function identityBulkUpdate(Request $request)
    {
        $this->ensurePromotionAccess();
        $instituteId = $this->instituteId();

        if ($request->hasFile('bulk_file')) {
            $request->validate([
                'bulk_file' => 'required|file|mimes:csv,txt,xlsx',
                'identity_column' => 'nullable|string|max:100',
                'session_id' => 'nullable|integer',
                'course_id' => 'nullable|integer',
                'course_part_id' => 'nullable|integer',
                'current_semester' => 'nullable|integer|min:1|max:20',
            ]);

            return $this->importStudentBulkSpreadsheet($request, $instituteId);
        }

        $request->validate(['identities' => 'required|array']);

        $extraFieldOptions = $this->officeExtraFieldOptions($instituteId);

        $errors = [];
        $updated = 0;

        foreach ($request->identities as $id => $data) {
            $identity = StudentAcademicIdentity::where('id', $id)
                ->where('institute_id', $instituteId)
                ->first();

            if (!$identity) {
                continue;
            }

            $rollNo = $data['roll_no'] ?? null;
            $formNo = $data['form_no'] ?? null;

            if ($rollNo) {
                $exists = StudentAcademicIdentity::where('institute_id', $instituteId)
                    ->where('academic_session_id', $identity->academic_session_id)
                    ->where('semester_at_time', $identity->semester_at_time)
                    ->where('roll_no', $rollNo)
                    ->where('student_id', '!=', $identity->student_id)
                    ->exists();

                if ($exists) {
                    $errors[] = "Roll No {$rollNo} is a duplicate, skipped";
                    continue;
                }
            }

            if ($formNo) {
                $exists = StudentAcademicIdentity::where('institute_id', $instituteId)
                    ->where('academic_session_id', $identity->academic_session_id)
                    ->where('semester_at_time', $identity->semester_at_time)
                    ->where('form_no', $formNo)
                    ->where('student_id', '!=', $identity->student_id)
                    ->exists();

                if ($exists) {
                    $errors[] = "Form No {$formNo} is a duplicate, skipped";
                    continue;
                }
            }

            $identityUpdate = [];
            if (array_key_exists('roll_no', $data)) {
                $identityUpdate['roll_no'] = $rollNo;
            }
            if (array_key_exists('form_no', $data)) {
                $identityUpdate['form_no'] = $formNo;
            }
            if ($identityUpdate) {
                $identity->update($identityUpdate);
            }

            if ($this->shouldSyncStudentIdentityFields($identity)) {
                // form_no never syncs to student.sr_no — unrelated fields (see identityUpdate()).
                $syncUpdate = [];
                if ($rollNo) {
                    $syncUpdate['roll_no'] = $rollNo;
                }
                if ($syncUpdate) {
                    Student::where('id', $identity->student_id)->update($syncUpdate);
                }
            }

            $studentUpdate = [];
            foreach ($extraFieldOptions as $key => $label) {
                if (array_key_exists($key, $data)) {
                    $studentUpdate[$key] = $data[$key] !== '' ? $data[$key] : null;
                }
            }
            if ($studentUpdate) {
                Student::where('id', $identity->student_id)->update($studentUpdate);
            }

            $updated++;
        }

        $msg = "{$updated} records updated.";
        if ($errors) {
            $msg .= ' ' . count($errors) . ' errors: ' . implode(', ', $errors);
        }

        return back()->with($errors ? 'warning' : 'success', $msg);
    }

    private function importStudentBulkSpreadsheet(Request $request, int $instituteId)
    {
        try {
            $rows = SimpleSpreadsheet::read(
                $request->file('bulk_file')->getRealPath(),
                $request->file('bulk_file')->getClientOriginalExtension()
            );
        } catch (\Throwable $exception) {
            return back()->with('warning', $exception->getMessage());
        }

        if (count($rows) < 2) {
            return back()->with('warning', 'Uploaded file is empty or has no student rows.');
        }

        $fields = collect($this->bulkCorrectionFields($instituteId))->keyBy('key')->all();
        $headerRow = array_shift($rows);
        $headerMap = $this->bulkHeaderMap($headerRow, $fields);
        $identityColumn = $this->normalizeBulkHeading($request->input('identity_column') ?: 'UIN No.');

        if (!in_array('uin_no', $headerMap, true)) {
            foreach ($headerRow as $index => $heading) {
                if ($this->normalizeBulkHeading($heading) === $identityColumn) {
                    $headerMap[$index] = 'uin_no';
                }
            }
        }

        if (!in_array('uin_no', $headerMap, true)) {
            return back()->with('warning', 'Uploaded file must include UIN No. column, or select the correct UIN column name.');
        }

        $totalRows = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];
        $successRows = [];

        $uinColumnIndex = array_search('uin_no', $headerMap, true);
        $uinCounts = [];
        foreach ($rows as $row) {
            if (count(array_filter($row, fn($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }
            $rowUin = trim((string) ($row[$uinColumnIndex] ?? ''));
            if ($rowUin !== '') {
                $uinCounts[$rowUin] = ($uinCounts[$rowUin] ?? 0) + 1;
            }
        }
        $studentsByUin = $this->bulkCorrectionStudentQuery($request, $instituteId)
            ->whereIn('uin_no', array_keys($uinCounts))
            ->with('educationDetails')
            ->get()
            ->groupBy('uin_no');

        foreach ($rows as $offset => $row) {
            $rowNumber = $offset + 2;
            if (count(array_filter($row, fn($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }

            $totalRows++;
            $data = [];
            foreach ($headerMap as $index => $fieldKey) {
                if (!$fieldKey || !isset($fields[$fieldKey])) {
                    continue;
                }
                $data[$fieldKey] = isset($row[$index]) ? trim((string) $row[$index]) : '';
            }

            $uin = trim((string) ($data['uin_no'] ?? ''));
            if ($uin === '') {
                $errors[] = ['row' => $rowNumber, 'uin' => '', 'student' => '', 'error' => 'UIN No. is required.'];
                $skipped++;
                continue;
            }

            if (($uinCounts[$uin] ?? 0) > 1) {
                $errors[] = ['row' => $rowNumber, 'uin' => $uin, 'student' => '', 'error' => 'UIN appears more than once in the uploaded file. Fix duplicates and re-upload.'];
                $skipped++;
                continue;
            }

            $matches = $studentsByUin->get($uin);
            if (!$matches || $matches->isEmpty()) {
                $errors[] = ['row' => $rowNumber, 'uin' => $uin, 'student' => '', 'error' => 'Student not found in selected session/course/semester context.'];
                $skipped++;
                continue;
            }
            if ($matches->count() > 1) {
                $errors[] = ['row' => $rowNumber, 'uin' => $uin, 'student' => '', 'error' => 'Multiple students share this UIN in this institute. Fix the duplicate UIN before bulk-correcting.'];
                $skipped++;
                continue;
            }
            $student = $matches->first();

            [$studentUpdate, $educationUpdate, $rowErrors] = $this->validateBulkCorrectionRow($data, $fields, $student);

            if ($rowErrors) {
                foreach ($rowErrors as $error) {
                    $errors[] = ['row' => $rowNumber, 'uin' => $uin, 'student' => $student->name, 'error' => $error];
                }
                $skipped++;
                continue;
            }

            if (!$studentUpdate && !$educationUpdate) {
                $errors[] = ['row' => $rowNumber, 'uin' => $uin, 'student' => $student->name, 'error' => 'No updatable fields found.'];
                $skipped++;
                continue;
            }

            $this->applyBulkStudentRowUpdate($student, $studentUpdate, $educationUpdate);

            $successRows[] = ['row' => $rowNumber, 'uin' => $uin, 'student' => $student->name];
            $updated++;
        }

        $report = [
            'total_rows' => $totalRows,
            'updated' => $updated,
            'skipped' => $skipped,
            'errors' => $errors,
            'success_rows' => $successRows,
        ];

        $message = "{$updated} student records updated. {$skipped} rows failed.";
        return back()->with($errors ? 'warning' : 'success', $message)->with('bulkReport', $report);
    }

    private function bulkCorrectionPageData(Request $request, array $extra = []): array
    {
        $instituteId   = $this->instituteId();
        $activeSession = AcademicSession::viewSession($instituteId);
        $sessions      = AcademicSession::where('institute_id', $instituteId)->orderByDesc('id')->get();
        $courseTypes   = CourseType::forInstitute($instituteId)->active()->orderBy('sort_order')->orderBy('name')->get();
        $courses       = Course::where('institute_id', $instituteId)->where('status', true)->orderBy('name')->get();
        $streams       = CourseStream::whereHas('course', fn($q) => $q->where('institute_id', $instituteId))
            ->where('status', true)
            ->orderBy('name')
            ->get(['id', 'course_id', 'name']);

        // Session→Course Type→Course→Stream→Semester filter cascade, rendered
        // client-side (see bulk-correction.blade.php) — semester count comes
        // from each course's own duration/structure, never hardcoded.
        $courseCascade = $courses->mapWithKeys(function (Course $course) use ($streams) {
            $totalSemesters = max(1, (int) $course->duration * $course->effectiveSemestersPerYear());
            $semesters = [];
            for ($i = 1; $i <= $totalSemesters; $i++) {
                $semesters[] = ['value' => $i, 'label' => $course->semesterLabel($i)];
            }

            return [$course->id => [
                'type_id'   => $course->course_type_id,
                'streams'   => $streams->where('course_id', $course->id)->map(fn($s) => ['id' => $s->id, 'name' => $s->name])->values(),
                'semesters' => $semesters,
            ]];
        });

        $sessionId = $request->input('session_id', $activeSession?->id);

        $countRequest = new Request(array_merge($request->all(), ['session_id' => $sessionId]));
        $studentsCount = $this->bulkCorrectionStudentQuery($countRequest, $instituteId)->count();

        return array_merge([
            'activeSession' => $activeSession,
            'sessions' => $sessions,
            'courseTypes' => $courseTypes,
            'courses' => $courses,
            'courseCascade' => $courseCascade,
            'sessionId' => $sessionId,
            'studentsCount' => $studentsCount,
            'mappingFields' => $this->bulkCorrectionMappableFields($instituteId),
            'mappingFieldSections' => $this->bulkCorrectionMappingSections($instituteId),
        ], $extra);
    }

    private function bulkCorrectionMappableFields(int $instituteId): array
    {
        return array_values(array_filter(
            $this->bulkCorrectionFields($instituteId),
            fn($field) => !in_array($field['type'], ['readonly', 'identity'], true)
        ));
    }

    private function bulkCorrectionMappingSections(int $instituteId): array
    {
        $fields = $this->bulkCorrectionMappableFields($instituteId);
        $sections = [];

        foreach ($fields as $field) {
            $sectionKey = $field['section_key'] ?? 'other_details';
            if (!isset($sections[$sectionKey])) {
                $sections[$sectionKey] = [
                    'key' => $sectionKey,
                    'label' => $field['section_label'] ?? 'Other Details',
                    'icon' => $field['section_icon'] ?? 'bi-folder2-open',
                    'order' => $field['section_order'] ?? 99,
                    'fields' => [],
                    'subsections' => [],
                ];
            }

            if (!empty($field['subsection_key'])) {
                $subKey = $field['subsection_key'];
                if (!isset($sections[$sectionKey]['subsections'][$subKey])) {
                    $sections[$sectionKey]['subsections'][$subKey] = [
                        'key' => $subKey,
                        'label' => $field['subsection_label'] ?? ucfirst(str_replace('_', ' ', $subKey)),
                        'fields' => [],
                    ];
                }
                $sections[$sectionKey]['subsections'][$subKey]['fields'][] = $field;
            } else {
                $sections[$sectionKey]['fields'][] = $field;
            }
        }

        uasort($sections, fn($a, $b) => ($a['order'] <=> $b['order']) ?: strcmp($a['label'], $b['label']));

        return array_map(function ($section) {
            $section['subsections'] = array_values($section['subsections']);
            return $section;
        }, array_values($sections));
    }

    private function bulkSectionMeta(string $sectionKey): array
    {
        return match ($sectionKey) {
            'office' => ['section_key' => 'office', 'section_label' => 'Office Details', 'section_icon' => 'bi-briefcase', 'section_order' => 1],
            'course' => ['section_key' => 'course', 'section_label' => 'Course Details', 'section_icon' => 'bi-book', 'section_order' => 2],
            'personal' => ['section_key' => 'personal', 'section_label' => 'Personal Details', 'section_icon' => 'bi-person', 'section_order' => 3],
            'address' => ['section_key' => 'address', 'section_label' => 'Address Details', 'section_icon' => 'bi-geo-alt', 'section_order' => 4],
            'scholarship' => ['section_key' => 'scholarship', 'section_label' => 'Scholarship Details', 'section_icon' => 'bi-award', 'section_order' => 5],
            'education' => ['section_key' => 'education', 'section_label' => 'Education Details', 'section_icon' => 'bi-mortarboard', 'section_order' => 6],
            default => ['section_key' => 'other_details', 'section_label' => 'Other Details', 'section_icon' => 'bi-folder2-open', 'section_order' => 99],
        };
    }

    private function bulkSectionMetaForFieldKey(string $key): array
    {
        return match ($key) {
            'academic_session_id', 'sr_no', 'enrollment_no', 'roll_no', 'exam_form_no', 'uin_no', 'reference_no', 'admission_type', 'admission_source', 'gap_year', 'admission_date', 'submitted_date', 'institute_form_no'
                => $this->bulkSectionMeta('office'),
            'course_type_id', 'course_stream_id', 'course_part_id', 'current_semester'
                => $this->bulkSectionMeta('course'),
            'name', 'father_name', 'father_mobile', 'mother_name', 'mobile', 'email', 'dob', 'gender', 'guardian_mobile', 'guardian_name', 'guardian_relation', 'religion', 'category', 'special_category', 'nationality', 'aadhar_no', 'apaar_no', 'student_type', 'marital_status'
                => $this->bulkSectionMeta('personal'),
            'perm_village', 'perm_post', 'perm_thana', 'perm_district', 'perm_state', 'perm_pincode', 'comm_address', 'comm_city', 'comm_post', 'comm_thana', 'comm_district', 'comm_state', 'comm_pincode'
                => $this->bulkSectionMeta('address'),
            'has_scholarship', 'scholarship_name', 'scholarship_type', 'scholarship_authority', 'scholarship_applied_date', 'scholarship_amount', 'scholarship_ref_no'
                => $this->bulkSectionMeta('scholarship'),
            default => $this->bulkSectionMeta('other'),
        };
    }

    private function buildBulkMappingUpload(string $token, array $headers, array $rows): array
    {
        $fields = $this->bulkCorrectionMappableFields($this->instituteId());
        $headerSuggestions = [];
        foreach ($headers as $header) {
            $headerSuggestions[$header] = $this->normalizeBulkHeading($header);
        }

        $fieldSuggestions = [];
        foreach ($fields as $field) {
            $suggested = '';
            $fieldAliases = [
                $this->normalizeBulkHeading($field['label']),
                $this->normalizeBulkHeading($field['key']),
            ];

            foreach ($headers as $header) {
                $normalizedHeader = $headerSuggestions[$header];
                if (in_array($normalizedHeader, $fieldAliases, true)) {
                    $suggested = $header;
                    break;
                }
            }

            $fieldSuggestions[$field['key']] = $suggested;
        }

        $identitySuggestion = '';
        foreach ($headers as $header) {
            // "enrollment" deliberately excluded — that word means the separate
            // enrollment_no field, not the UIN identity column, and auto-picking
            // it here would silently match/update the wrong students.
            if (in_array($this->normalizeBulkHeading($header), ['uin', 'uin_no', 'uin_number'], true)) {
                $identitySuggestion = $header;
                break;
            }
        }

        return [
            'token' => $token,
            'headers' => $headers,
            'row_count' => count(array_filter($rows, fn($row) => count(array_filter($row, fn($value) => trim((string) $value) !== '')) > 0)),
            'identity_suggestion' => $identitySuggestion,
            'field_suggestions' => $fieldSuggestions,
            'sample_rows' => array_slice($rows, 0, 3),
            'original_name' => $this->readBulkCorrectionUpload($token)['original_name'] ?? 'uploaded-file',
        ];
    }

    private function storeBulkCorrectionUpload(array $payload): string
    {
        $this->pruneStaleBulkCorrectionUploads();

        $token = (string) Str::uuid();
        Storage::disk('local')->put(
            "bulk-correction/{$token}.json",
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        return $token;
    }

    private function pruneStaleBulkCorrectionUploads(): void
    {
        $disk = Storage::disk('local');
        $cutoff = now()->subHours(2)->timestamp;

        foreach ($disk->files('bulk-correction') as $file) {
            if ($disk->lastModified($file) < $cutoff) {
                $disk->delete($file);
            }
        }
    }

    private function readBulkCorrectionUpload(string $token): ?array
    {
        $path = "bulk-correction/{$token}.json";
        if (!Storage::disk('local')->exists($path)) {
            return null;
        }

        $data = json_decode((string) Storage::disk('local')->get($path), true);
        return is_array($data) ? $data : null;
    }

    private function deleteBulkCorrectionUpload(string $token): void
    {
        Storage::disk('local')->delete("bulk-correction/{$token}.json");
    }

    /**
     * Applies one validated bulk-correction row: writes the student/education
     * updates, runs fee/subject reconciliation when an academic field changed
     * (course, part, semester, or session), and records an audit log entry.
     * Shared by bulkCorrectionApply() and importStudentBulkSpreadsheet() so a
     * fix here covers both upload paths.
     */
    private function applyBulkStudentRowUpdate(Student $student, array $studentUpdate, array $educationUpdate): void
    {
        $academicFields = ['academic_session_id', 'course_stream_id', 'course_part_id', 'current_semester'];
        $isAcademicChange = !empty(array_intersect($academicFields, array_keys($studentUpdate)));

        if ($isAcademicChange) {
            $student->loadMissing(['stream.course', 'coursePart']);
        }
        $oldSnapshot = $isAcademicChange
            ? \App\Services\StudentAcademicChangeService::buildSnapshot($student)
            : null;
        $beforeValues = $studentUpdate ? $student->only(array_keys($studentUpdate)) : [];

        DB::transaction(function () use ($student, $studentUpdate, $educationUpdate, $isAcademicChange, $oldSnapshot) {
            if ($studentUpdate) {
                $student->update($studentUpdate);
            }

            foreach ($educationUpdate as $examName => $values) {
                if (!$values) {
                    continue;
                }

                StudentEducationDetail::updateOrCreate(
                    ['student_id' => $student->id, 'exam_name' => $examName],
                    $values + ['exam_name' => $examName]
                );
            }

            if ($isAcademicChange && $oldSnapshot) {
                $student->refresh()->load(['stream.course', 'coursePart']);
                $sessionId   = (int) $student->academic_session_id;
                $subjectIds  = \App\Services\StudentAcademicChangeService::currentSubjectIds($student, $sessionId);
                $newSnapshot = \App\Services\StudentAcademicChangeService::buildSnapshot($student);
                $adjustment  = \App\Services\StudentAcademicChangeService::applyFeeDelta(
                    $student, $oldSnapshot, $newSnapshot,
                    'Academic data corrected via bulk update'
                );
                \App\Services\StudentAcademicChangeService::syncCurrentIdentity($student, $subjectIds);
                \App\Services\StudentAcademicChangeService::createChangeLog(
                    $student, $oldSnapshot, $newSnapshot, $adjustment,
                    'web', auth()->user()?->name ?? 'Bulk Correction'
                );
            }
        });

        if ($studentUpdate) {
            AuditLogService::log(
                $student->institute_id,
                'student',
                'bulk_corrected',
                "Student {$student->name} (UIN {$student->uin_no}) updated via bulk correction.",
                $student,
                ['before' => $beforeValues, 'after' => $student->only(array_keys($studentUpdate))]
            );
        }

        if ($educationUpdate) {
            AuditLogService::log(
                $student->institute_id,
                'student',
                'bulk_corrected_education',
                "Student {$student->name} (UIN {$student->uin_no}) education details updated via bulk correction.",
                $student,
                ['exams_changed' => array_keys($educationUpdate)]
            );
        }
    }

    private function bulkCorrectionStudentQuery(Request $request, int $instituteId)
    {
        $query = Student::where('institute_id', $instituteId);

        if ($request->filled('session_id')) {
            $query->where('academic_session_id', $request->integer('session_id'));
        }

        if ($request->filled('course_type_id')) {
            $query->where('course_type_id', $request->integer('course_type_id'));
        }

        if ($request->filled('course_id')) {
            $query->whereHas('stream', fn($stream) => $stream->where('course_id', $request->integer('course_id')));
        }

        if ($request->filled('course_stream_id')) {
            $query->where('course_stream_id', $request->integer('course_stream_id'));
        }

        if ($request->filled('current_semester')) {
            $query->where('current_semester', $request->integer('current_semester'));
        }

        // Student (not StudentAcademicIdentity) query — course lives on the stream
        // relation here, so applyStudentAccessScope() is the correct scope helper.
        return $this->applyStudentAccessScope($query);
    }

    private function bulkCorrectionFields(int $instituteId): array
    {
        $fields = [
            array_merge(['key' => 'student_uid', 'label' => 'Student UID', 'type' => 'readonly'], $this->bulkSectionMeta('office')),
            array_merge(['key' => 'uin_no', 'label' => 'UIN No.', 'type' => 'identity'], $this->bulkSectionMeta('office')),
            array_merge(['key' => 'academic_session_id', 'label' => 'Academic Session ID', 'type' => 'integer'], $this->bulkSectionMeta('office')),
            array_merge(['key' => 'academic_session', 'label' => 'Academic Session', 'type' => 'readonly'], $this->bulkSectionMeta('office')),
            array_merge(['key' => 'course_type_id', 'label' => 'Course Type ID', 'type' => 'integer'], $this->bulkSectionMeta('course')),
            array_merge(['key' => 'course_type', 'label' => 'Course Type', 'type' => 'readonly'], $this->bulkSectionMeta('course')),
            array_merge(['key' => 'course_id', 'label' => 'Course ID', 'type' => 'readonly'], $this->bulkSectionMeta('course')),
            array_merge(['key' => 'course', 'label' => 'Course', 'type' => 'readonly'], $this->bulkSectionMeta('course')),
            array_merge(['key' => 'course_stream_id', 'label' => 'Stream ID', 'type' => 'integer'], $this->bulkSectionMeta('course')),
            array_merge(['key' => 'course_stream', 'label' => 'Stream', 'type' => 'readonly'], $this->bulkSectionMeta('course')),
            array_merge(['key' => 'course_part_id', 'label' => 'Course Part ID', 'type' => 'integer'], $this->bulkSectionMeta('course')),
            array_merge(['key' => 'course_part', 'label' => 'Course Part', 'type' => 'readonly'], $this->bulkSectionMeta('course')),
            array_merge(['key' => 'current_semester', 'label' => 'Current Semester', 'type' => 'integer'], $this->bulkSectionMeta('course')),
        ];

        $seen = collect($fields)->pluck('key')->flip()->all();
        $formConfig = AdmissionFormController::getActiveConfig($instituteId, 'admission');
        $sections = AdmissionFormController::getSections('admission');

        foreach ($sections as $section) {
            foreach ($section['fields'] as $field) {
                $key = $field['key'];
                $config = $formConfig[$key] ?? [];
                if (!($config['section_enabled'] ?? true) || !($config['enabled'] ?? $field['enabled'] ?? false)) {
                    continue;
                }
                if (isset($seen[$key]) || in_array($key, ['photo', 'form_no', 'academic_session'], true)) {
                    continue;
                }
                if (in_array($key, self::BULK_CORRECTION_FORBIDDEN_FIELDS, true)) {
                    continue;
                }

                $fields[] = [
                    'key' => $key,
                    'label' => $field['label'],
                    'type' => $this->bulkFieldType($key),
                    'required' => (bool) ($config['required'] ?? false),
                ] + $this->bulkSectionMetaForFieldKey($key);
                $seen[$key] = true;
            }
        }

        foreach ($this->bulkEducationFieldMap($instituteId) as $field) {
            $fields[] = $field;
        }

        return $fields;
    }

    private function bulkEducationFieldMap(int $instituteId): array
    {
        $formConfig = AdmissionFormController::getActiveConfig($instituteId, 'admission');
        $examFields = [
            'edu_10th' => '10TH',
            'edu_12th' => '12TH',
            'edu_graduation' => 'Graduation',
            'edu_other' => 'Other',
        ];
        $columns = [
            'education_stream' => 'STREAM',
            'institute_name' => 'Institute Name',
            'roll_number' => 'Roll No.',
            'passing_year' => 'Passing Year',
            'district' => 'District',
            'division' => 'Division',
            'board_university' => 'Board/University',
            'obtained_marks' => 'Obtained Marks',
            'max_marks' => 'Max Marks',
            'percentage' => 'Percentage',
        ];
        $fields = [];

        foreach ($examFields as $configKey => $examName) {
            $config = $formConfig[$configKey] ?? [];
            if (!($config['section_enabled'] ?? true) || !($config['enabled'] ?? false)) {
                continue;
            }

            foreach ($columns as $column => $label) {
                $fields[] = [
                    'key' => "education:{$examName}:{$column}",
                    'label' => "{$examName} {$label}",
                    'type' => in_array($column, ['obtained_marks', 'max_marks', 'percentage'], true) ? 'numeric' : 'string',
                    'education' => true,
                    'exam' => $examName,
                    'column' => $column,
                    'required' => (bool) ($config['required'] ?? false),
                    'subsection_key' => strtolower(str_replace([' ', '/'], '_', $examName)),
                    'subsection_label' => $examName,
                ] + $this->bulkSectionMeta('education');
            }
        }

        return $fields;
    }

    private function bulkFieldType(string $key): string
    {
        return match ($key) {
            'dob', 'admission_date', 'submitted_date', 'scholarship_applied_date' => 'date',
            'mobile', 'father_mobile', 'mother_mobile', 'guardian_mobile' => 'mobile',
            'name', 'father_name', 'mother_name', 'guardian_name' => 'person_name',
            'email' => 'email',
            'gap_year', 'comm_same_as_perm', 'has_scholarship' => 'boolean',
            'scholarship_amount' => 'numeric',
            'academic_session_id', 'course_type_id', 'course_stream_id', 'course_part_id', 'current_semester' => 'integer',
            'gender', 'nationality', 'religion', 'category', 'special_category', 'admission_type', 'admission_source', 'marital_status', 'guardian_relation' => 'enum',
            default => 'string',
        };
    }

    private function bulkHeaderMap(array $headerRow, array $fields): array
    {
        $aliases = [];
        foreach ($fields as $field) {
            $aliases[$this->normalizeBulkHeading($field['label'])] = $field['key'];
            $aliases[$this->normalizeBulkHeading($field['key'])] = $field['key'];
        }

        $aliases += [
            'uin' => 'uin_no',
            'uin_number' => 'uin_no',
            // "enrollment" deliberately excluded — that word means the separate
            // enrollment_no field, not uin_no; auto-aliasing it here would
            // silently map the wrong Excel column during identity matching.
            'student_id' => 'student_uid',
            'application_no' => 'student_uid',
            'student_name' => 'name',
            'date_of_birth' => 'dob',
            'father' => 'father_name',
            'mother' => 'mother_name',
            'aadhar' => 'aadhar_no',
        ];

        $map = [];
        foreach ($headerRow as $index => $heading) {
            $normalized = $this->normalizeBulkHeading($heading);
            if (isset($aliases[$normalized])) {
                $map[$index] = $aliases[$normalized];
            }
        }

        return $map;
    }

    private function normalizeBulkHeading($heading): string
    {
        $heading = trim((string) $heading);
        $heading = preg_replace('/^\xEF\xBB\xBF/', '', $heading);
        $heading = strtolower($heading);
        return trim(preg_replace('/[^a-z0-9]+/', '_', $heading), '_');
    }

    private function bulkExportValue(Student $student, array $field): string
    {
        if (!empty($field['education'])) {
            $education = $student->educationDetails->first(fn($row) => strcasecmp((string) $row->exam_name, (string) $field['exam']) === 0);
            return (string) ($education?->{$field['column']} ?? '');
        }

        return match ($field['key']) {
            'academic_session' => (string) ($student->session?->name ?? ''),
            'course_type' => (string) ($student->stream?->course?->type?->name ?? ''),
            'course_id' => (string) ($student->stream?->course_id ?? ''),
            'course' => (string) ($student->stream?->course?->name ?? ''),
            'course_stream' => (string) ($student->stream?->name ?? ''),
            'course_part' => (string) ($student->coursePart?->year_label ?? ''),
            default => $this->formatBulkValue($student->{$field['key']} ?? ''),
        };
    }

    private function formatBulkValue($value): string
    {
        if ($value instanceof \Carbon\CarbonInterface) {
            return $value->format('Y-m-d');
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return (string) ($value ?? '');
    }

    private function validateBulkCorrectionRow(array $data, array $fields, Student $student): array
    {
        $studentUpdate = [];
        $educationUpdate = [];
        $errors = [];
        $studentColumns = array_flip((new Student())->getFillable());

        foreach ($data as $key => $value) {
            $field = $fields[$key] ?? null;
            if (!$field || in_array($field['type'] ?? '', ['readonly', 'identity'], true)) {
                continue;
            }

            if (!empty($field['education'])) {
                $normalized = $this->normalizeBulkValue($value, $field, $errors);
                if ($normalized !== '__invalid__' && $normalized !== self::BULK_SKIP) {
                    $educationUpdate[$field['exam']][$field['column']] = $normalized;
                }
                continue;
            }

            if (!isset($studentColumns[$key]) || in_array($key, self::BULK_CORRECTION_FORBIDDEN_FIELDS, true)) {
                continue;
            }

            $normalized = $this->normalizeBulkValue($value, $field, $errors);
            if ($normalized === '__invalid__' || $normalized === self::BULK_SKIP) {
                // A blank cell on a mapped column means "leave this field unchanged",
                // not "clear it" — so it is deliberately excluded from the update.
                continue;
            }

            $studentUpdate[$key] = $normalized;
        }

        foreach (['academic_session_id', 'course_type_id', 'course_stream_id', 'course_part_id'] as $foreignKey) {
            if (array_key_exists($foreignKey, $studentUpdate) && filled($studentUpdate[$foreignKey])) {
                if (!$this->bulkForeignKeyValid($foreignKey, (int) $studentUpdate[$foreignKey], $student->institute_id)) {
                    $errors[] = "{$fields[$foreignKey]['label']} is invalid for this institute.";
                }
            }
        }

        if (isset($studentUpdate['course_stream_id'], $studentUpdate['course_part_id'])) {
            $streamCourseId = CourseStreamSubject::query()
                ->join('course_streams', 'course_stream_subjects.course_stream_id', '=', 'course_streams.id')
                ->where('course_streams.id', $studentUpdate['course_stream_id'])
                ->value('course_streams.course_id');
            $partCourseId = CoursePart::where('id', $studentUpdate['course_part_id'])->value('course_id');
            if ($streamCourseId && $partCourseId && (int) $streamCourseId !== (int) $partCourseId) {
                $errors[] = 'Stream ID and Course Part ID do not belong to same course.';
            }
        }

        return [$studentUpdate, $educationUpdate, $errors];
    }

    private function normalizeBulkValue(string $value, array $field, array &$errors)
    {
        $value = trim($value);
        $label = $field['label'];
        $required = (bool) ($field['required'] ?? false);

        if ($value === '') {
            if ($required) {
                $errors[] = "{$label} is required.";
                return '__invalid__';
            }
            // A blank cell means "no change" for this row, not "clear the field".
            return self::BULK_SKIP;
        }

        return match ($field['type'] ?? 'string') {
            'person_name' => $this->validatePersonNameBulkValue($value, $label, $errors),
            'mobile' => $this->validateMobileBulkValue($value, $label, $errors),
            'email' => $this->validateEmailBulkValue($value, $label, $errors),
            'date' => $this->validateDateBulkValue($value, $label, $errors),
            'integer' => $this->validateIntegerBulkValue($value, $label, $errors),
            'numeric' => $this->validateNumericBulkValue($value, $label, $errors),
            'boolean' => $this->validateBooleanBulkValue($value, $label, $errors),
            'enum' => $this->validateEnumBulkValue($value, $label, $field['key'] ?? '', $errors),
            default => mb_substr($value, 0, 255),
        };
    }

    private function validatePersonNameBulkValue(string $value, string $label, array &$errors)
    {
        if (!preg_match("/^[\pL .'-]+$/u", $value)) {
            $errors[] = "{$label} should contain letters only.";
            return '__invalid__';
        }

        return mb_substr($value, 0, 100);
    }

    private function validateMobileBulkValue(string $value, string $label, array &$errors)
    {
        $digits = preg_replace('/\D+/', '', $value);
        if (!preg_match('/^\d{10,15}$/', $digits)) {
            $errors[] = "{$label} must be 10 to 15 digits.";
            return '__invalid__';
        }

        return $digits;
    }

    private function validateEmailBulkValue(string $value, string $label, array &$errors)
    {
        if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
            $errors[] = "{$label} is not a valid email.";
            return '__invalid__';
        }

        return mb_substr($value, 0, 100);
    }

    private function validateDateBulkValue(string $value, string $label, array &$errors)
    {
        if (is_numeric($value) && (float) $value > 20000) {
            return \Carbon\Carbon::create(1899, 12, 30)->addDays((int) $value)->format('Y-m-d');
        }

        // m/d/Y deliberately excluded — this ERP is India-only, and a date like
        // 01/02/2025 would silently resolve differently depending on format order.
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y'] as $format) {
            try {
                $date = \Carbon\Carbon::createFromFormat($format, $value);
                if ($date && $date->format($format) === $value) {
                    return $date->format('Y-m-d');
                }
            } catch (\Throwable) {
                // Try the next accepted format.
            }
        }

        $errors[] = "{$label} date format is invalid. Use YYYY-MM-DD.";
        return '__invalid__';
    }

    private function validateIntegerBulkValue(string $value, string $label, array &$errors)
    {
        if (!preg_match('/^-?\d+$/', $value)) {
            $errors[] = "{$label} must be a number.";
            return '__invalid__';
        }

        return (int) $value;
    }

    private function validateNumericBulkValue(string $value, string $label, array &$errors)
    {
        if (!is_numeric($value)) {
            $errors[] = "{$label} must be numeric.";
            return '__invalid__';
        }

        return $value;
    }

    private function validateBooleanBulkValue(string $value, string $label, array &$errors)
    {
        $normalized = strtolower($value);
        if (in_array($normalized, ['1', 'yes', 'true', 'y'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'no', 'false', 'n'], true)) {
            return false;
        }

        $errors[] = "{$label} must be yes/no or 1/0.";
        return '__invalid__';
    }

    private function validateEnumBulkValue(string $value, string $label, string $key, array &$errors)
    {
        $options = self::BULK_ENUM_OPTIONS[$key] ?? null;
        if ($options === null) {
            return mb_substr($value, 0, 255);
        }

        $normalized = strtolower(str_replace([' ', '-'], '_', trim($value)));
        $normalized = self::BULK_ENUM_ALIASES[$normalized] ?? $normalized;

        if (in_array($normalized, $options, true)) {
            return $normalized;
        }

        $errors[] = "{$label} must be one of: " . implode(', ', $options) . '.';
        return '__invalid__';
    }

    private function bulkForeignKeyValid(string $field, int $id, int $instituteId): bool
    {
        return match ($field) {
            'academic_session_id' => AcademicSession::where('institute_id', $instituteId)->where('id', $id)->exists(),
            'course_type_id' => CourseType::where('institute_id', $instituteId)->where('id', $id)->exists(),
            'course_stream_id' => CourseStreamSubject::query()
                ->join('course_streams', 'course_stream_subjects.course_stream_id', '=', 'course_streams.id')
                ->join('courses', 'course_streams.course_id', '=', 'courses.id')
                ->where('course_streams.id', $id)
                ->where('courses.institute_id', $instituteId)
                ->exists()
                || Course::where('institute_id', $instituteId)->whereHas('streams', fn($q) => $q->where('id', $id))->exists(),
            'course_part_id' => Course::where('institute_id', $instituteId)->whereHas('parts', fn($q) => $q->where('id', $id))->exists(),
            default => true,
        };
    }

    public function report(Request $request)
    {
        $this->ensurePromotionAccess();
        $instituteId = $this->instituteId();
        $sessions    = AcademicSession::where('institute_id', $instituteId)->orderByDesc('id')->get();

        $this->ensureStaffCanAccessSession($request->filled('from_session_id') ? (int) $request->from_session_id : null);
        $this->ensureStaffCanAccessSession($request->filled('to_session_id') ? (int) $request->to_session_id : null);

        $query = PromotionLog::with([
            'student.stream.course',
            'fromSession',
            'toSession',
            'fromCoursePart',
            'toCoursePart',
        ])->where('institute_id', $instituteId);
        $this->applyPromotionLogAccessScope($query);

        if ($request->type) {
            $query->where('promotion_type', $request->type);
        }
        if ($request->status) {
            $status = (string) $request->status;
            if (in_array($status, self::TERMINAL_STATUSES, true)) {
                $query->where('terminal_status', $status);
            } else {
                $query->where('status', $status);
            }
        }
        if ($request->from_session_id) {
            $query->where('from_session_id', $request->from_session_id);
        }
        if ($request->to_session_id) {
            $query->where('to_session_id', $request->to_session_id);
        }
        if ($request->date_from) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->date_to) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
        if ($request->search) {
            $s = $this->escapeLike($request->search);
            $query->whereHas('student', fn($q) => $q->where('name', 'like', "%{$s}%")
                ->orWhere('student_uid', 'like', "%{$s}%"));
        }

        $logs  = $query->orderByDesc('created_at')->paginate(50)->withQueryString();
        $total = (clone $query)->count();

        return view('institute.admission.promotions.report', compact('logs', 'sessions', 'total'));
    }

    public function outcomesIndex(Request $request)
    {
        $this->ensurePromotionAccess();
        $instituteId = $this->instituteId();
        $activeSession = AcademicSession::viewSession($instituteId);
        $sessions = AcademicSession::where('institute_id', $instituteId)->orderByDesc('id')->get();
        $courses = Course::where('institute_id', $instituteId)->where('status', true)->orderBy('name')->get();
        $sessionId = $request->input('session_id', $activeSession?->id);
        $courseId = $request->input('course_id');
        $status = $request->input('status');

        $this->ensureStaffCanAccessSession($sessionId ? (int) $sessionId : null);
        $this->ensureStaffCanAccessCourse($courseId ? (int) $courseId : null);

        $query = Student::with(['stream.course', 'coursePart', 'session', 'pendingBacklogs.subject'])
            ->where('institute_id', $instituteId)
            ->whereIn('status', self::TERMINAL_STATUSES);
        $this->applyStudentAccessScope($query);

        if ($sessionId) {
            $query->where('academic_session_id', $sessionId);
        }
        if ($courseId) {
            $query->whereHas('stream', fn($q) => $q->where('course_id', $courseId));
        }
        if ($status && in_array($status, self::TERMINAL_STATUSES, true)) {
            $query->where('status', $status);
        }
        if ($request->search) {
            $search = $this->escapeLike($request->search);
            $query->where(function ($inner) use ($search) {
                $inner->where('name', 'like', "%{$search}%")
                    ->orWhere('student_uid', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%");
            });
        }

        if ($request->export === 'csv') {
            $all = $query->orderBy('name')->get();
            $allLogs = PromotionLog::where('institute_id', $instituteId)
                ->whereIn('student_id', $all->pluck('id'))
                ->where(function ($inner) {
                    $inner->whereIn('terminal_status', self::TERMINAL_STATUSES)
                        ->orWhereIn('status', ['completed', 'backlog', 'failed', 'dropped']);
                })
                ->orderByDesc('created_at')
                ->get()
                ->groupBy('student_id');

            $headers = ['#', 'Std ID', 'Name', 'Father Name', 'Mother Name', 'Roll No', 'Enroll No', 'UIN No',
                        'Course', 'Stream', 'Session', 'Semester', 'Outcome', 'Due', 'Updated By', 'Date'];

            $filename = 'final-outcomes.csv';
            return response()->stream(function () use ($all, $allLogs, $headers) {
                $handle = fopen('php://output', 'w');
                fputcsv($handle, $headers);
                foreach ($all as $i => $s) {
                    $log = $allLogs->get($s->id)?->first();
                    $outcome = $log?->terminal_status ?: $s->status;
                    $due = (float) ($log?->dues_carried_forward ?? 0);
                    fputcsv($handle, [
                        $i + 1,
                        $s->student_uid ?? '',
                        $s->name,
                        $s->father_name ?? '',
                        $s->mother_name ?? '',
                        $s->roll_no ?? '',
                        $s->enrollment_no ?? '',
                        $s->uin_no ?? '',
                        $s->stream?->course?->name ?? '',
                        $s->stream?->name ?? '',
                        $s->session?->name ?? '',
                        $s->current_semester ?? '',
                        ucwords(str_replace('_', ' ', $outcome ?? '')),
                        $due > 0 ? number_format($due, 2) : 'Clear',
                        $log?->promoted_by ?? '',
                        $log?->created_at?->format('d/m/Y') ?? '',
                    ]);
                }
                fclose($handle);
            }, 200, [
                'Content-Type'        => 'text/csv',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            ]);
        }

        $students = $query->orderBy('name')->paginate(50)->withQueryString();
        $logs = PromotionLog::where('institute_id', $instituteId)
            ->whereIn('student_id', $students->pluck('id'))
            ->where(function ($inner) {
                $inner->whereIn('terminal_status', self::TERMINAL_STATUSES)
                    ->orWhereIn('status', ['completed', 'backlog', 'failed', 'dropped']);
            })
            ->orderByDesc('created_at')
            ->get()
            ->groupBy('student_id');

        return view('institute.admission.promotions.outcomes', compact(
            'students',
            'logs',
            'sessions',
            'courses',
            'sessionId',
            'courseId',
            'status',
            'activeSession'
        ));
    }

    // Dedicated view of only passed_out students — outcomesIndex() covers all 4 terminal
    // statuses (passed_out/backlog/failed/dropped) mixed together via a filter dropdown;
    // this is the same query/export shape with status locked to passed_out, so students who
    // actually completed the course aren't mixed in with backlog/failed/dropped ones or with
    // active students on the main directory.
    public function passedOutStudents(Request $request)
    {
        $this->ensurePromotionAccess();
        $instituteId = $this->instituteId();
        $activeSession = AcademicSession::viewSession($instituteId);
        $sessions = AcademicSession::where('institute_id', $instituteId)->orderByDesc('id')->get();
        $courses = Course::where('institute_id', $instituteId)->where('status', true)->orderBy('name')->get();
        $sessionId = $request->input('session_id', $activeSession?->id);
        $courseId = $request->input('course_id');

        $this->ensureStaffCanAccessSession($sessionId ? (int) $sessionId : null);
        $this->ensureStaffCanAccessCourse($courseId ? (int) $courseId : null);

        $query = Student::with(['stream.course', 'coursePart', 'session'])
            ->where('institute_id', $instituteId)
            ->where('status', 'passed_out');
        $this->applyStudentAccessScope($query);

        if ($sessionId) {
            $query->where('academic_session_id', $sessionId);
        }
        if ($courseId) {
            $query->whereHas('stream', fn($q) => $q->where('course_id', $courseId));
        }
        if ($request->search) {
            $search = $this->escapeLike($request->search);
            $query->where(function ($inner) use ($search) {
                $inner->where('name', 'like', "%{$search}%")
                    ->orWhere('student_uid', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%");
            });
        }

        if ($request->export === 'csv') {
            $all = $query->orderBy('name')->get();
            $allLogs = PromotionLog::where('institute_id', $instituteId)
                ->whereIn('student_id', $all->pluck('id'))
                ->where(fn($inner) => $inner->where('terminal_status', 'passed_out')->orWhere('status', 'completed'))
                ->orderByDesc('created_at')
                ->get()
                ->groupBy('student_id');

            $headers = ['#', 'Std ID', 'Name', 'Father Name', 'Mother Name', 'Roll No', 'Enroll No', 'UIN No',
                        'Course', 'Stream', 'Session', 'Semester', 'Due', 'Updated By', 'Date'];

            $filename = 'passed-out-students.csv';
            return response()->stream(function () use ($all, $allLogs, $headers) {
                $handle = fopen('php://output', 'w');
                fputcsv($handle, $headers);
                foreach ($all as $i => $s) {
                    $log = $allLogs->get($s->id)?->first();
                    $due = (float) ($log?->dues_carried_forward ?? 0);
                    // Bulk-imported students never go through this Promotion module, so
                    // they never get a PromotionLog row at all — without this, they would
                    // always export as "Clear" regardless of what they actually owe. This
                    // is a read-only fallback to their real recorded due (via the same
                    // WalletService::buildPendingRows() the rest of the app already uses
                    // for this) — nothing here is written, no PromotionLog/Student row is
                    // touched, and every normally-promoted student (the log exists) is
                    // completely unaffected.
                    if (!$log && $s->is_bulk_import) {
                        $due = round((float) WalletService::buildPendingRows(
                            $s, (int) $s->academic_session_id
                        )->sum('pending'), 2);
                    }
                    fputcsv($handle, [
                        $i + 1,
                        $s->student_uid ?? '',
                        $s->name,
                        $s->father_name ?? '',
                        $s->mother_name ?? '',
                        $s->roll_no ?? '',
                        $s->enrollment_no ?? '',
                        $s->uin_no ?? '',
                        $s->stream?->course?->name ?? '',
                        $s->stream?->name ?? '',
                        $s->session?->name ?? '',
                        $s->current_semester ?? '',
                        $due > 0 ? number_format($due, 2) : 'Clear',
                        $log?->promoted_by ?? '',
                        $log?->created_at?->format('d/m/Y') ?? '',
                    ]);
                }
                fclose($handle);
            }, 200, [
                'Content-Type'        => 'text/csv',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            ]);
        }

        $students = $query->orderBy('name')->paginate(50)->withQueryString();
        $logs = PromotionLog::where('institute_id', $instituteId)
            ->whereIn('student_id', $students->pluck('id'))
            ->where(fn($inner) => $inner->where('terminal_status', 'passed_out')->orWhere('status', 'completed'))
            ->orderByDesc('created_at')
            ->get()
            ->groupBy('student_id');

        return view('institute.admission.promotions.passed-out', compact(
            'students',
            'logs',
            'sessions',
            'courses',
            'sessionId',
            'courseId',
            'activeSession'
        ));
    }

    /**
     * Show students who were in a given session but were later promoted and moved on
     * to the next session (sourced from student_academic_identity).
     */
    public function promotedStudents(Request $request)
    {
        $this->ensurePromotionAccess();
        $instituteId = $this->instituteId();
        $activeSession = AcademicSession::viewSession($instituteId);
        $sessions = AcademicSession::where('institute_id', $instituteId)->orderByDesc('id')->get();
        $courses = Course::where('institute_id', $instituteId)->where('status', true)->orderBy('name')->get();
        $sessionId = $request->input('session_id', $activeSession?->id);
        $courseId = $request->input('course_id');

        $this->ensureStaffCanAccessSession($sessionId ? (int) $sessionId : null);
        $this->ensureStaffCanAccessCourse($courseId ? (int) $courseId : null);

        $query = Student::with(['stream.course', 'session', 'coursePart'])
            ->where('institute_id', $instituteId);

        if ($sessionId) {
            $query->where('academic_session_id', '!=', $sessionId)
                ->whereHas('academicIdentities', function ($q) use ($sessionId) {
                    $q->where('academic_session_id', $sessionId)->realOnly();
                })
                ->with(['academicIdentities' => function ($q) use ($sessionId) {
                    $q->where('academic_session_id', $sessionId)->realOnly()->with('coursePart')->orderByDesc('id');
                }]);
        }

        $this->applyStudentAccessScope($query);

        if ($courseId) {
            $query->whereHas('stream', fn($q) => $q->where('course_id', $courseId));
        }
        if ($request->search) {
            $search = $this->escapeLike($request->search);
            $query->where(function ($inner) use ($search) {
                $inner->where('name', 'like', "%{$search}%")
                    ->orWhere('student_uid', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%");
            });
        }

        $attachDisplayFields = function ($students) use ($sessionId) {
            foreach ($students as $student) {
                $identity = $sessionId ? $student->academicIdentities->first() : null;
                $student->display_year_label = $identity?->coursePart?->year_label;
                $student->display_semester   = $identity?->semester_at_time;
                $student->display_status     = $identity?->student_status_snapshot;
            }
        };

        if ($request->export === 'csv') {
            $all = (clone $query)->orderBy('name')->get();
            $attachDisplayFields($all);

            $headers = ['#', 'Std ID', 'Name', 'Father Name', 'Mother Name', 'Roll No', 'Enroll No', 'UIN No',
                        'Course', 'Stream', 'Session (As Of)', 'Year/Sem (As Of)', 'Status (As Of)',
                        'Promoted To', 'Current Status'];

            $sessionName = $sessions->firstWhere('id', $sessionId)?->name ?? '';

            return response()->stream(function () use ($all, $headers, $sessionName) {
                $handle = fopen('php://output', 'w');
                fputcsv($handle, $headers);
                foreach ($all as $i => $s) {
                    fputcsv($handle, [
                        $i + 1,
                        $s->student_uid ?? '',
                        $s->name,
                        $s->father_name ?? '',
                        $s->mother_name ?? '',
                        $s->roll_no ?? '',
                        $s->enrollment_no ?? '',
                        $s->uin_no ?? '',
                        $s->stream?->course?->name ?? '',
                        $s->stream?->name ?? '',
                        $sessionName,
                        trim(($s->display_year_label ?? '') . ($s->display_semester ? ' Sem ' . $s->display_semester : '')),
                        ucfirst($s->display_status ?? ''),
                        $s->session?->name ?? '',
                        ucfirst($s->status ?? ''),
                    ]);
                }
                fclose($handle);
            }, 200, [
                'Content-Type'        => 'text/csv',
                'Content-Disposition' => 'attachment; filename="promoted-students.csv"',
            ]);
        }

        $students = $query->orderBy('name')->paginate(50)->withQueryString();
        $attachDisplayFields($students->getCollection());

        return view('institute.admission.promotions.promoted-students', compact(
            'students',
            'sessions',
            'courses',
            'sessionId',
            'courseId',
            'activeSession'
        ));
    }
}
