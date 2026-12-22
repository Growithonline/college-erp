@extends(auth()->guard('staff')->check() ? 'staff.layout' : 'institute.layout')
@section('title', 'Re-Admission')
@section('breadcrumb', 'Admissions / Re-Admission')
@section('content')
@php
    $isStaff   = auth()->guard('staff')->check();
    $_rp       = $isStaff ? 'staff.admissions.promote.' : 'admissions.promote.';
    $rIndex    = $_rp . 'readmit.index';
    $rReadmit  = $_rp . 'readmit';
    $rBacklogs = $_rp . 'backlogs';
@endphp

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="mb-0 fw-bold"><i class="bi bi-person-check me-2 text-success"></i>Re-Admission</h4>
        <small class="text-muted">Students eligible for re-admission (passed out, backlog, failed, dropped). Pick the student, then continue with the re-admission.</small>
    </div>
    <a href="{{ route($rBacklogs) }}" class="btn btn-outline-danger btn-sm"><i class="bi bi-journal-x me-1"></i>Backlog Students</a>
</div>

<div class="card border-0 shadow-sm mb-3">
    <div class="card-body py-2">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Last Session</label>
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
                <label class="form-label small fw-semibold mb-1">Status</label>
                <select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All</option>
                    @foreach(['passed_out' => 'Passed Out', 'backlog' => 'Backlog', 'failed' => 'Failed', 'dropped' => 'Dropped'] as $value => $label)
                        <option value="{{ $value }}" {{ (string) $status === $value ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-1">Search</label>
                <input type="text" name="search" value="{{ request('search') }}" class="form-control form-control-sm" placeholder="Name, UID, mobile...">
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button class="btn btn-primary btn-sm flex-fill"><i class="bi bi-search me-1"></i>Filter</button>
                <a href="{{ route($rIndex) }}" class="btn btn-outline-secondary btn-sm">Clear</a>
            </div>
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-bottom py-2">
        <span class="fw-semibold small"><i class="bi bi-people me-2"></i>Eligible Students ({{ $students->total() }})</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover mb-0 align-middle" style="font-size:13px;">
            <thead class="table-light">
                <tr>
                    <th class="ps-3">Std ID</th>
                    <th>Student</th>
                    <th>Father</th>
                    <th>Course</th>
                    <th>Last Session</th>
                    <th>Semester</th>
                    <th>Status</th>
                    <th>Pending Backlog</th>
                    <th class="text-center">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($students as $student)
                <tr>
                    <td class="ps-3">
                        <span class="badge bg-primary bg-opacity-10 text-primary border border-primary-subtle" style="font-size:10.5px;">{{ $student->student_uid ?? '—' }}</span>
                    </td>
                    <td class="fw-semibold">{{ $student->name }}</td>
                    <td class="small">{{ $student->father_name ?: '—' }}</td>
                    <td>
                        <div>{{ $student->stream?->course?->name ?? '—' }}</div>
                        <div class="text-muted" style="font-size:11px;">{{ $student->stream?->name ?? '' }}</div>
                    </td>
                    <td>{{ $student->session?->name ?? '—' }}</td>
                    <td>
                        @if($student->coursePart?->year_label)<div>{{ $student->coursePart->year_label }}</div>@endif
                        <div class="text-muted" style="font-size:11px;">Sem {{ $student->current_semester ?? '—' }}</div>
                    </td>
                    <td><span class="badge bg-dark-subtle text-dark border">{{ ucwords(str_replace('_', ' ', $student->status)) }}</span></td>
                    <td>
                        @forelse($student->pendingBacklogs as $b)
                            <span class="badge bg-danger bg-opacity-10 text-danger border border-danger-subtle">{{ $b->subject?->name ?? 'Subject' }}</span>
                        @empty
                            <span class="text-muted">—</span>
                        @endforelse
                    </td>
                    <td class="text-center">
                        <a href="{{ route($rReadmit, $student) }}" class="btn btn-sm btn-success">
                            <i class="bi bi-person-check me-1"></i>Re-admit
                        </a>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="9" class="text-center py-5 text-muted">
                        <i class="bi bi-people fs-2 d-block mb-2"></i>No student is eligible for re-admission
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer bg-white border-top-0">{{ $students->withQueryString()->links() }}</div>
</div>
@endsection
