@extends('institute.layout')
@section('title', 'Bring Old Payments')
@section('breadcrumb', 'Admissions / Bring Old Payments')

@section('content')
<div class="mb-3">
    <h4 class="mb-0 fw-bold"><i class="bi bi-cash-coin text-primary me-2"></i> Bring old payments into the ERP</h4>
    <small class="text-muted">For active students whose current-session fee was paid in the previous system.</small>
</div>

@if($errors->any())
    <div class="alert alert-danger">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>
@endif

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm"><div class="card-body">
            <h6 class="fw-semibold mb-3">Step 1 — Upload the old system's receipt export</h6>
            <form method="POST" action="{{ route('admissions.payment-import.upload') }}" enctype="multipart/form-data" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').innerHTML='Reading file…';">
                @csrf
                <input type="file" name="file" accept=".xlsx,.xls" class="form-control mb-3" required>
                <button class="btn btn-primary"><i class="bi bi-search me-1"></i> Upload &amp; check</button>
            </form>
            <div class="small text-muted mt-3">Up to {{ number_format($maxRows) }} rows per file. The export can be uploaded as it is — columns are recognised by their heading.</div>
        </div></div>
    </div>
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm"><div class="card-body small">
            <div class="fw-semibold mb-2">How it works</div>
            <ol class="mb-0 ps-3">
                <li><strong>Upload</strong> — students are matched by UIN / Roll No / Name.</li>
                <li><strong>Check</strong> — you see, for every student, the ERP fee, what the old system collected and the balance that would remain. <strong>Nothing is saved at this step.</strong></li>
                <li><strong>Confirm</strong> — only then are the payments recorded.</li>
            </ol>
        </div></div>
    </div>
</div>
@endsection
