@extends('institute.layout')
@section('title', 'Import Old Receipts')
@section('breadcrumb', 'Admissions / Import Old Receipts')

@section('content')

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h4 class="mb-0 fw-bold"><i class="bi bi-receipt-cutoff text-primary me-2"></i> Import Old Receipts</h4>
        <small class="text-muted">Attach receipts from your previous fee system to students — up to {{ number_format($maxRows) }} rows per file</small>
    </div>
    <a href="{{ route('admissions.legacy-receipts.template') }}" class="btn btn-success btn-sm">
        <i class="bi bi-download me-1"></i> Download Template
    </a>
</div>

@if($errors->any())
    <div class="alert alert-danger alert-dismissible fade show">
        <i class="bi bi-exclamation-triangle-fill me-2"></i> <strong>Error:</strong> {{ $errors->first() }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif
@if(session('success'))
    <div class="alert alert-success alert-dismissible fade show">
        <i class="bi bi-check-circle-fill me-2"></i> {{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif

<div class="alert alert-info small">
    <i class="bi bi-info-circle-fill me-1"></i>
    These are <strong>records only</strong>. They are shown (and can be printed as a <em>copy</em>) under the student's
    Fee History, and they never change a wallet, due, report or receipt number. A student's previous due is still set on
    <strong>Bulk Import Pending Review</strong>.
    You can upload your <strong>old system's export as it is</strong> — columns are recognised by their heading
    (Receipt No, Date, UIN, Roll No, Student Name, Father Name, Paid Amount, Payment Mode, Edu Session…).
    Semester / Year / Term is <strong>optional</strong>.
</div>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-white border-bottom py-3">
        <h6 class="mb-0 fw-semibold"><i class="bi bi-cloud-upload me-2 text-primary"></i>Upload Excel File</h6>
    </div>
    <div class="card-body">
        <form method="POST" action="{{ route('admissions.legacy-receipts.preview') }}" enctype="multipart/form-data" id="uploadForm">
            @csrf
            <div class="row g-3">
                <div class="col-md-9">
                    <label class="form-label fw-semibold">Excel File <span class="text-danger">*</span></label>
                    <input type="file" name="file" accept=".xlsx,.xls" class="form-control" required>
                    <div class="form-text">Only .xlsx or .xls. Max {{ $maxMb }} MB. Tip: export UIN / Roll No as <strong>Text</strong> from the old system so long numbers are not shortened (2.5E+09).</div>
                </div>
                <div class="col-md-3 d-flex align-items-end">
                    <button type="submit" class="btn btn-primary w-100" id="previewBtn">
                        <i class="bi bi-eye me-1"></i> Preview &amp; Match
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-bottom py-3">
        <h6 class="mb-0 fw-semibold"><i class="bi bi-clock-history me-2 text-secondary"></i>Previous Uploads</h6>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light">
                <tr><th>Batch</th><th>File</th><th>Uploaded</th><th>By</th><th class="text-end">Receipts</th><th class="text-end">Students</th><th class="text-end">Total Paid</th><th></th></tr>
            </thead>
            <tbody>
            @forelse($batches as $b)
                <tr>
                    <td><a href="{{ route('admissions.legacy-receipts.batch.show', $b->import_batch) }}"><code>{{ $b->import_batch }}</code></a></td>
                    <td class="small">{{ $b->source_file ?: '—' }}</td>
                    <td class="small">{{ \Illuminate\Support\Carbon::parse($b->imported_at)->format('d M Y, h:i A') }}</td>
                    <td class="small">{{ $b->imported_by ?: '—' }}</td>
                    <td class="text-end">{{ number_format($b->receipts) }}</td>
                    <td class="text-end">{{ number_format($b->students) }}</td>
                    <td class="text-end">₹{{ number_format((float) $b->total_paid, 2) }}</td>
                    <td class="text-end text-nowrap">
                        <a href="{{ route('admissions.legacy-receipts.batch.show', $b->import_batch) }}" class="btn btn-outline-primary btn-sm"><i class="bi bi-eye"></i> View</a>
                        <form method="POST" class="d-inline" action="{{ route('admissions.legacy-receipts.batch.destroy', $b->import_batch) }}"
                              onsubmit="return confirm('Remove all {{ $b->receipts }} receipts of this upload? Only this record is removed — no fee, wallet or report is affected.');">
                            @csrf @method('DELETE')
                            <button class="btn btn-outline-danger btn-sm"><i class="bi bi-trash"></i> Remove</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-center text-muted py-4">Nothing uploaded yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

<script>
document.getElementById('uploadForm')?.addEventListener('submit', function () {
    const b = document.getElementById('previewBtn'); b.disabled = true;
    b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Reading…';
});
</script>
@endsection
