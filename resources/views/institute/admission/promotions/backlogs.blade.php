@extends(auth()->guard('staff')->check() ? 'staff.layout' : 'institute.layout')
@section('title', 'Backlog Students')
@section('breadcrumb', 'Admissions / Backlog Students')
@section('content')
@php
    $isStaff  = auth()->guard('staff')->check();
    $_rp      = $isStaff ? 'staff.admissions.promote.' : 'admissions.promote.';
    $rIndex   = $_rp . 'backlogs';
    $rProfile = $isStaff ? 'staff.admissions.show' : 'admissions.show';
@endphp

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="mb-0 fw-bold"><i class="bi bi-journal-x me-2 text-danger"></i>Backlog Students</h4>
        <small class="text-muted">Students with a backlog subject. No fee is charged for a backlog; it is cleared from a promotion or re-admission.</small>
    </div>
</div>

<div class="card border-0 shadow-sm mb-3">
    <div class="card-body py-2">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Show</label>
                <select name="state" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="pending" {{ $state === 'pending' ? 'selected' : '' }}>Pending backlog</option>
                    <option value="cleared" {{ $state === 'cleared' ? 'selected' : '' }}>Cleared backlog</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Current Session</label>
                <select name="session_id" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All</option>
                    @foreach($sessions as $session)
                        <option value="{{ $session->id }}" {{ (string) $sessionId === (string) $session->id ? 'selected' : '' }}>{{ $session->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Course</label>
                <select name="course_id" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All Courses</option>
                    @foreach($courses as $course)
                        <option value="{{ $course->id }}" {{ (string) $courseId === (string) $course->id ? 'selected' : '' }}>{{ $course->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Subject</label>
                <select name="subject_id" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All</option>
                    @foreach($subjects as $subject)
                        <option value="{{ $subject->id }}" {{ (int) $subjectId === (int) $subject->id ? 'selected' : '' }}>{{ $subject->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Search</label>
                <input type="text" name="search" value="{{ request('search') }}" class="form-control form-control-sm" placeholder="Name, UID, mobile...">
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button class="btn btn-primary btn-sm flex-fill"><i class="bi bi-search"></i></button>
                <a href="{{ route($rIndex) }}" class="btn btn-outline-secondary btn-sm">Clear</a>
            </div>
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-bottom py-2">
        <span class="fw-semibold small"><i class="bi bi-people me-2"></i>Students ({{ $students->total() }})</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover mb-0 align-middle" style="font-size:13px;">
            <thead class="table-light">
                <tr>
                    <th class="ps-3">Std ID</th>
                    <th>Student</th>
                    <th>Course</th>
                    <th>Current</th>
                    <th>Status</th>
                    <th>{{ $state === 'cleared' ? 'Cleared Backlog' : 'Backlog Subjects' }}</th>
                    <th class="text-center">Profile</th>
                </tr>
            </thead>
            <tbody>
                @forelse($students as $student)
                <tr>
                    <td class="ps-3">
                        <span class="badge bg-primary bg-opacity-10 text-primary border border-primary-subtle" style="font-size:10.5px;">{{ $student->student_uid ?? '—' }}</span>
                    </td>
                    <td>
                        <div class="fw-semibold">{{ $student->name }}</div>
                        <div class="text-muted" style="font-size:11px;">{{ $student->mobile ?: '' }}</div>
                    </td>
                    <td>
                        <div>{{ $student->stream?->course?->name ?? '—' }}</div>
                        <div class="text-muted" style="font-size:11px;">{{ $student->stream?->name ?? '' }}</div>
                    </td>
                    <td>
                        <div>{{ $student->session?->name ?? '—' }}</div>
                        <div class="text-muted" style="font-size:11px;">
                            {{ $student->coursePart?->year_label ?? '' }} · Sem {{ $student->current_semester ?? '—' }}
                        </div>
                    </td>
                    <td><span class="badge bg-{{ $student->status === 'active' ? 'success' : 'secondary' }}">{{ ucwords(str_replace('_', ' ', $student->status)) }}</span></td>
                    <td>
                        @foreach($student->backlogs as $b)
                            @if($state === 'cleared')
                                <span class="badge bg-success bg-opacity-10 text-success border border-success-subtle">
                                    {{ $b->subject?->name ?? 'Subject' }} · {{ $b->cleared_at->format('d M Y') }}
                                </span>
                            @else
                                <span class="badge bg-danger bg-opacity-10 text-danger border border-danger-subtle">
                                    {{ $b->subject?->name ?? 'Subject' }}@if($b->year_number) · Year {{ $b->year_number }}@endif
                                </span>
                            @endif
                        @endforeach
                    </td>
                    <td class="text-center">
                        <a href="{{ route($rProfile, $student) }}" class="btn btn-sm btn-outline-dark" target="_blank"><i class="bi bi-person-lines-fill"></i></a>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="7" class="text-center py-5 text-muted">
                        <i class="bi bi-journal-check fs-2 d-block mb-2"></i>No {{ $state }} backlog found
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer bg-white border-top-0">{{ $students->withQueryString()->links() }}</div>
</div>
@endsection
