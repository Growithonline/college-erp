@extends('institute.layout')
@section('title', 'Old Receipts — ' . $batch)
@section('breadcrumb', 'Admissions / Import Old Receipts / ' . $batch)

@section('content')

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h4 class="mb-0 fw-bold"><i class="bi bi-receipt-cutoff text-primary me-2"></i> Upload <code class="fs-6">{{ $batch }}</code></h4>
        <small class="text-muted">
            {{ $summary->source_file ?: 'file' }} · uploaded {{ \Illuminate\Support\Carbon::parse($summary->imported_at)->format('d M Y, h:i A') }}
            @if($summary->imported_by) by {{ $summary->imported_by }} @endif
        </small>
    </div>
    <div class="d-flex gap-2">
        @if($notImported > 0)
            <a href="{{ route('admissions.legacy-receipts.batch.problems', $batch) }}" class="btn btn-outline-warning btn-sm">
                <i class="bi bi-download me-1"></i> Rows not imported ({{ number_format($notImported) }}) — CSV
            </a>
        @endif
        <a href="{{ route('admissions.legacy-receipts.index') }}" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i> All uploads</a>
    </div>
</div>

@if(session('success'))
    <div class="alert alert-success alert-dismissible fade show"><i class="bi bi-check-circle-fill me-2"></i>{{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
@endif

<div class="row g-3 mb-3">
    @foreach([['Receipts', number_format($summary->receipts)], ['Students', number_format($summary->students)], ['Total paid', '₹' . number_format((float) $summary->total_paid, 2)], ['Not imported', $notImported > 0 ? number_format($notImported) : '—']] as [$l, $v])
        <div class="col-6 col-md-3">
            <div class="card border-0 shadow-sm"><div class="card-body py-3">
                <div class="text-muted small">{{ $l }}</div><div class="fs-5 fw-bold">{{ $v }}</div>
            </div></div>
        </div>
    @endforeach
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h6 class="mb-0 fw-semibold">Receipts in this upload</h6>
        <form method="GET" class="d-flex gap-2">
            <input type="text" name="q" value="{{ request('q') }}" class="form-control form-control-sm" placeholder="Receipt no / student name / UID" style="min-width:260px;">
            <button class="btn btn-outline-primary btn-sm"><i class="bi bi-search"></i></button>
            @if(request()->filled('q'))<a href="{{ route('admissions.legacy-receipts.batch.show', $batch) }}" class="btn btn-outline-secondary btn-sm">Clear</a>@endif
        </form>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light"><tr>
                <th>Receipt No</th><th>Date</th><th>Student</th><th>Session</th><th>Period</th><th>Mode</th><th>Description</th>
                <th class="text-end">Discount</th><th class="text-end">Fine</th><th class="text-end">Paid</th><th></th>
            </tr></thead>
            <tbody>
            @forelse($receipts as $r)
                <tr>
                    <td>{{ $r->receipt_no }}</td>
                    <td>{{ $r->receipt_date?->format('d/m/Y') ?? '—' }}</td>
                    <td>
                        @if($r->student)
                            <a href="{{ route('fee.student-history', $r->student_id) }}#legacy-receipts">{{ $r->student->name }}</a>
                            <div class="small text-muted">{{ $r->student->student_uid }}</div>
                        @else — @endif
                    </td>
                    <td>{{ $r->session_name ?: '—' }}</td>
                    <td>{{ $r->period ?: '—' }}</td>
                    <td>{{ $r->payment_mode ?: '—' }}</td>
                    <td class="small">{{ $r->description ?: '—' }}</td>
                    <td class="text-end">{{ number_format((float) $r->discount, 2) }}</td>
                    <td class="text-end">{{ number_format((float) $r->fine, 2) }}</td>
                    <td class="text-end fw-semibold">{{ number_format((float) $r->paid_amount, 2) }}</td>
                    <td class="text-end">
                        @if($r->student)
                            <a href="{{ route('fee.legacy-receipt-print', [$r->student_id, $r->id]) }}" target="_blank" class="btn btn-outline-primary btn-sm py-0" title="Print copy"><i class="bi bi-printer"></i></a>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="11" class="text-center text-muted py-4">No receipt found.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if($receipts->hasPages())
        <div class="card-footer bg-white">{{ $receipts->links() }}</div>
    @endif
</div>
@endsection
