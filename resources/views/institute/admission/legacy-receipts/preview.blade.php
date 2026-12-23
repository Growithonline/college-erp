@extends('institute.layout')
@section('title', 'Old Receipts — Preview')
@section('breadcrumb', 'Admissions / Import Old Receipts / Preview')

@section('content')

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="mb-0 fw-bold"><i class="bi bi-receipt-cutoff text-primary me-2"></i> Preview — {{ $sourceFile }}</h4>
        <small class="text-muted">Check the matching below, then confirm. Nothing is saved yet.</small>
    </div>
    <a href="{{ route('admissions.legacy-receipts.index') }}" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i> Back</a>
</div>

<div class="row g-3 mb-3">
    @php
        $cards = [
            ['Will be imported', $counts['matched'], 'success', '₹' . number_format($total, 2) . ' in total'],
            ['No student found', $counts['unmatched'], 'warning', 'not imported'],
            ['Matches many students', $counts['ambiguous'], 'warning', 'not imported'],
            ['Already imported / repeated', $counts['duplicate'], 'secondary', 'skipped'],
            ['Invalid rows', $counts['invalid'], 'danger', 'not imported'],
        ];
    @endphp
    @foreach($cards as [$label, $n, $color, $sub])
        <div class="col-6 col-md">
            <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
                <div class="text-muted small">{{ $label }}</div>
                <div class="fs-4 fw-bold text-{{ $color }}">{{ number_format($n) }}</div>
                <div class="small text-muted">{{ $sub }}</div>
            </div></div>
        </div>
    @endforeach
</div>

<div class="alert alert-light border small">
    <i class="bi bi-diagram-3 me-1"></i>
    Semester / Year / Term column: <strong>{{ $hasPeriod ? 'found — will be saved' : 'not in this file (optional) — receipts will be grouped by session only' }}</strong>.
    Session column: <strong>{{ $hasSession ? 'found' : 'not in this file' }}</strong>.
    @if($counts['merged'] > 0)
        <span class="ms-2"><i class="bi bi-layers"></i> {{ $counts['merged'] }} extra row(s) shared a receipt number with another row and were added into that receipt.</span>
    @endif
    @if($counts['warnings'] > 0)
        <span class="text-warning-emphasis ms-2"><i class="bi bi-exclamation-triangle"></i> {{ $counts['warnings'] }} imported row(s) carry a note — see the "Note" column.</span>
    @endif
</div>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <h6 class="mb-0 fw-semibold">Matched receipts @if($counts['matched'] > count($sample))<small class="text-muted">(first {{ count($sample) }} of {{ number_format($counts['matched']) }})</small>@endif</h6>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light"><tr>
                <th>Row</th><th>Receipt No</th><th>Date</th><th>Student (ERP)</th><th>Matched by</th><th>Session</th><th>Period</th><th>Mode</th><th class="text-end">Paid</th><th>Note</th>
            </tr></thead>
            <tbody>
            @forelse($sample as $r)
                <tr>
                    <td>{{ $r['row'] }}</td>
                    <td>{{ $r['receipt_no'] }}</td>
                    <td>{{ $r['receipt_date'] ? \Illuminate\Support\Carbon::parse($r['receipt_date'])->format('d/m/Y') : '—' }}</td>
                    <td>{{ $r['student_name'] }}</td>
                    <td><span class="badge bg-light text-dark border">{{ $r['matched_by'] }}</span></td>
                    <td>{{ $r['session_name'] ?: '—' }}</td>
                    <td>{{ $r['period'] ?: '—' }}</td>
                    <td>{{ $r['payment_mode'] ?: '—' }}</td>
                    <td class="text-end">{{ number_format($r['paid_amount'], 2) }}</td>
                    <td class="small text-warning-emphasis">{{ implode('; ', $r['warn']) }}</td>
                </tr>
            @empty
                <tr><td colspan="10" class="text-center text-muted py-4">No receipt could be matched to a student.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

@if($problemCount > 0)
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <h6 class="mb-0 fw-semibold text-warning-emphasis"><i class="bi bi-exclamation-triangle me-1"></i>
            Not imported: {{ number_format($problemCount) }} row(s) @if($problemCount > count($problems))<small class="text-muted">(first {{ count($problems) }} shown)</small>@endif</h6>
        <a href="{{ route('admissions.legacy-receipts.problems', $token) }}" class="btn btn-outline-secondary btn-sm"><i class="bi bi-download me-1"></i> Download full list (CSV)</a>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light"><tr><th>Row</th><th>Status</th><th>Reason</th><th>Receipt No</th><th>Student Name</th><th>Father</th><th>UIN</th><th>Roll</th><th class="text-end">Paid</th></tr></thead>
            <tbody>
            @foreach($problems as $p)
                <tr>
                    <td>{{ $p['row'] }}</td>
                    <td><span class="badge bg-{{ $p['status'] === 'invalid' ? 'danger' : ($p['status'] === 'duplicate' ? 'secondary' : 'warning text-dark') }}">{{ $p['status'] }}</span></td>
                    <td class="small">{{ $p['reason'] }}</td>
                    <td>{{ $p['receipt_no'] }}</td><td>{{ $p['name'] }}</td><td>{{ $p['father'] }}</td><td>{{ $p['uin'] }}</td><td>{{ $p['roll'] }}</td>
                    <td class="text-end">{{ is_null($p['paid']) ? '—' : number_format($p['paid'], 2) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

@if($counts['matched'] > 0)
<form method="POST" action="{{ route('admissions.legacy-receipts.import') }}" id="importForm" class="d-flex justify-content-end gap-2">
    @csrf
    <input type="hidden" name="token" value="{{ $token }}">
    <a href="{{ route('admissions.legacy-receipts.index') }}" class="btn btn-outline-secondary">Cancel</a>
    <button type="submit" class="btn btn-success px-4" id="importBtn">
        <i class="bi bi-check2-circle me-1"></i> Import {{ number_format($counts['matched']) }} receipt(s)
    </button>
</form>
<script>
document.getElementById('importForm')?.addEventListener('submit', function () {
    const b = document.getElementById('importBtn'); b.disabled = true;
    b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Importing…';
});
</script>
@endif
@endsection
