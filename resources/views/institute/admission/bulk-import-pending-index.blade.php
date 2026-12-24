@extends('institute.layout')
@section('title', 'Bulk Import Pending Review')
@section('breadcrumb', 'Admissions / Bulk Import / Pending Review')

@section('content')

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h4 class="mb-0 fw-bold"><i class="bi bi-hourglass-split text-warning me-2"></i> Bulk Import Pending Review</h4>
        <small class="text-muted">Students imported from Excel, waiting for their fee history to be reviewed and approved.</small>
    </div>
    <a href="{{ route('admissions.bulk-import.index') }}" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i> Back to Bulk Import
    </a>
</div>

@if(session('success'))
    <div class="alert alert-success alert-dismissible fade show">
        <i class="bi bi-check-circle-fill me-2"></i> {{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif

@if(session('warning'))
    <div class="alert alert-warning alert-dismissible fade show">
        <i class="bi bi-exclamation-triangle-fill me-2"></i> {{ session('warning') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif

@if($errors->any())
    <div class="alert alert-danger alert-dismissible fade show">
        <i class="bi bi-exclamation-triangle-fill me-2"></i>
        <strong>Error:</strong> {{ $errors->first() }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif

<div class="card border-0 shadow-sm mb-4" id="approveAllCard">
    <div class="card-body py-3 d-flex flex-wrap align-items-center gap-3">
        <div class="flex-grow-1">
            <div class="fw-semibold"><i class="bi bi-check2-all text-success me-1"></i> Approve all in one click</div>
            <small class="text-muted">Approves every pending student with ZERO previous due — i.e. one that has <strong>no previous semester/year to review</strong> (e.g. Semester&nbsp;1). Students with past semesters need their due entered, so they stay here for individual review.</small>
            <div class="progress mt-2" style="height:8px;display:none;" id="aaProg"><div class="progress-bar bg-success" id="aaBar" style="width:100%"></div></div>
            <div class="small mt-1" id="aaTxt"></div>
        </div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-success" id="aaBtn"><i class="bi bi-check2-all me-1"></i> Approve all</button>
            <button type="button" class="btn btn-outline-danger" id="raBtn"><i class="bi bi-x-circle me-1"></i> Reject all</button>
        </div>
    </div>
</div>

<div class="modal fade" id="aaModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" id="aaModalTitle"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="aaModalBody"></div>
                <div id="aaReasonWrap" class="mt-3" style="display:none;">
                    <label class="form-label small fw-semibold mb-1">Reason <span class="text-danger">*</span></label>
                    <textarea id="aaReason" class="form-control" rows="2" maxlength="500" placeholder='e.g. "wrong file uploaded"'></textarea>
                    <div class="invalid-feedback">Please enter a reason (at least 3 characters).</div>
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn" id="aaModalOk">Continue</button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    const url = @json(route('admissions.bulk-import.pending.approve-all'));
    const csrf = @json(csrf_token());
    const btn = document.getElementById('aaBtn'), txt = document.getElementById('aaTxt'), prog = document.getElementById('aaProg');
    // In-page confirm dialog (instead of the browser's own popup). Resolves {ok, reason}.
    function ask({title, body, okText, okClass, needReason}) {
        return new Promise(resolve => {
            const el = document.getElementById('aaModal'), reason = document.getElementById('aaReason'), ok = document.getElementById('aaModalOk');
            document.getElementById('aaModalTitle').innerHTML = title;
            document.getElementById('aaModalBody').innerHTML = body;
            document.getElementById('aaReasonWrap').style.display = needReason ? '' : 'none';
            reason.value = ''; reason.classList.remove('is-invalid');
            ok.textContent = okText; ok.className = 'btn ' + okClass;
            const modal = bootstrap.Modal.getOrCreateInstance(el);
            let decided = false;
            const onOk = () => {
                if (needReason && reason.value.trim().length < 3) { reason.classList.add('is-invalid'); reason.focus(); return; }
                decided = true; modal.hide(); resolve({ok: true, reason: reason.value.trim()});
            };
            const onHidden = () => { ok.removeEventListener('click', onOk); if (!decided) resolve({ok: false}); };
            ok.addEventListener('click', onOk);
            el.addEventListener('hidden.bs.modal', onHidden, {once: true});
            modal.show();
        });
    }
    btn.addEventListener('click', async function () {
        const a = await ask({
            title: '<i class="bi bi-exclamation-triangle-fill text-warning me-2"></i>Approve all students?',
            body: '<p class="mb-2">All students with <strong>no previous semester</strong> will be approved with <strong class="text-danger">ZERO previous due</strong>.</p><ul class="mb-0 small"><li>No old due will be added to any student wallet.</li><li>This cannot be undone from this page.</li><li>Students who have previous semesters are <strong>not touched</strong>.</li></ul>',
            okText: 'Yes, approve all', okClass: 'btn-success'});
        if (!a.ok) return;
        btn.disabled = true; prog.style.display = '';
        let after = 0, tries = 0, approved = 0, review = 0, failed = 0; const warn = [];
        while (true) {
            try {
                const res = await fetch(url, {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json'}, body: JSON.stringify({after_id: after})});
                if (!res.ok) throw new Error('HTTP ' + res.status);
                const j = await res.json(); tries = 0;
                approved += j.approved; review += j.needs_review; failed += j.failed; warn.push(...j.warnings); after = j.last_id;
                txt.textContent = `Approved ${approved}…  (left for review: ${review})`;
                if (j.done) break;
            } catch (e) {
                if (++tries > 3) { txt.textContent = `Stopped (${e.message}) after approving ${approved}. Click again to continue — approved students are never charged twice.`; btn.disabled = false; return; }
                await new Promise(r => setTimeout(r, 2000));
            }
        }
        let m = `Done — ${approved} student(s) approved, ${review} left for individual review (they have previous semesters).`;
        if (failed) m += ` ${failed} could not be approved — click Approve all again, or check the log.`;
        if (warn.length) m += ` Accounting entry missing for ${warn.length} student(s) — see the dashboard banner.`;
        txt.textContent = m;
        setTimeout(() => location.reload(), 2500);
    });

    const rejUrl = @json(route('admissions.bulk-import.pending.reject-all'));
    const raBtn = document.getElementById('raBtn');
    raBtn.addEventListener('click', async function () {
        const r = await ask({
            title: '<i class="bi bi-exclamation-triangle-fill text-danger me-2"></i>Reject all pending students?',
            body: '<p class="mb-2">This will <strong class="text-danger">reject EVERY pending student</strong> in this list (including those with previous semesters) and mark them <strong>Cancelled</strong>.</p><p class="mb-0 small text-muted">Nothing is deleted, but they cannot be approved from here afterwards.</p>',
            okText: 'Yes, reject all', okClass: 'btn-danger', needReason: true});
        if (!r.ok) return;
        const reason = r.reason;
        btn.disabled = true; raBtn.disabled = true; prog.style.display = '';
        let after = 0, tries = 0, rejected = 0, failed = 0;
        while (true) {
            try {
                const res = await fetch(rejUrl, {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json'}, body: JSON.stringify({after_id: after, reason})});
                if (!res.ok) throw new Error('HTTP ' + res.status);
                const j = await res.json(); tries = 0;
                rejected += j.rejected; failed += j.failed; after = j.last_id;
                txt.textContent = `Rejected ${rejected}…`;
                if (j.done) break;
            } catch (e) {
                if (++tries > 3) { txt.textContent = `Stopped (${e.message}) after rejecting ${rejected}. Click Reject all again to continue.`; btn.disabled = false; raBtn.disabled = false; return; }
                await new Promise(r => setTimeout(r, 2000));
            }
        }
        txt.textContent = `Done — ${rejected} student(s) rejected.` + (failed ? ` ${failed} could not be rejected — click again.` : '');
        setTimeout(() => location.reload(), 2500);
    });
})();
</script>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-body py-3">
        <form method="GET" action="{{ route('admissions.bulk-import.pending.index') }}" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label small fw-semibold mb-1">Search</label>
                <input type="text" name="search" value="{{ request('search') }}" class="form-control form-control-sm"
                       placeholder="Name, mobile, or Student UID">
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary btn-sm w-100">
                    <i class="bi bi-search me-1"></i> Search
                </button>
            </div>
            @if(request('search'))
            <div class="col-md-2">
                <a href="{{ route('admissions.bulk-import.pending.index') }}" class="btn btn-outline-secondary btn-sm w-100">Clear</a>
            </div>
            @endif
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-bottom py-2">
        <span class="fw-semibold small">
            <i class="bi bi-people me-1 text-primary"></i>
            Pending Fee-History Review ({{ $students->total() }})
        </span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0" style="font-size:13px;">
            <thead class="table-light">
                <tr>
                    <th class="ps-3">Student UID</th>
                    <th>Name</th>
                    <th>Mobile</th>
                    <th>Course</th>
                    <th>Stream</th>
                    <th class="text-center">Semester</th>
                    <th>Will become</th>
                    <th>Session</th>
                    <th class="text-end pe-3">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($students as $student)
                <tr>
                    <td class="ps-3 text-muted">{{ $student->student_uid }}</td>
                    <td class="fw-semibold">{{ $student->name }}</td>
                    <td>{{ $student->mobile }}</td>
                    <td class="text-muted small">{{ $student->stream?->course?->name ?? '—' }}</td>
                    <td class="text-muted small">{{ $student->stream?->name ?? '—' }}</td>
                    <td class="text-center">
                        <span class="badge bg-primary bg-opacity-10 text-primary border" style="font-size:10px;">
                            S{{ $student->current_semester }}
                        </span>
                    </td>
                    <td>
                        <span class="badge bg-secondary bg-opacity-10 text-secondary fw-normal" style="font-size:10px;">
                            {{ ucfirst(str_replace('_', ' ', $student->bulk_import_target_status ?? 'active')) }}
                        </span>
                    </td>
                    <td class="text-muted small">{{ $student->session?->name ?? '—' }}</td>
                    <td class="text-end pe-3">
                        <div class="btn-group">
                            <a href="{{ route('admissions.bulk-import.pending.show', $student->id) }}" class="btn btn-sm btn-primary">
                                <i class="bi bi-eye me-1"></i> Review
                            </a>
                            <button type="button" class="btn btn-sm btn-outline-danger"
                                    data-bs-toggle="modal" data-bs-target="#rejectModal"
                                    data-reject-url="{{ route('admissions.bulk-import.pending.reject', $student->id) }}"
                                    data-student-name="{{ $student->name }}"
                                    title="Reject this student">
                                <i class="bi bi-x-circle"></i>
                            </button>
                        </div>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="9" class="text-center text-muted py-5">
                        <i class="bi bi-check2-circle fs-2 d-block mb-2 text-success"></i>
                        No bulk-imported students are waiting for review right now.
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($students->hasPages())
    <div class="card-footer bg-white border-top py-2">
        {{ $students->links() }}
    </div>
    @endif
</div>

{{-- Shared Reject Modal — reused for every row; JS below points its form at the
     clicked row's own reject URL before the modal opens. --}}
<div class="modal fade" id="rejectModal" tabindex="-1" aria-labelledby="rejectModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" id="rejectForm" action="">
            @csrf
            <div class="modal-content border-0 shadow">
                <div class="modal-header border-0 pb-0">
                    <div class="d-flex align-items-center gap-2">
                        <div class="rounded-3 bg-danger bg-opacity-10 p-2">
                            <i class="bi bi-x-circle text-danger fs-5"></i>
                        </div>
                        <h5 class="modal-title fw-bold mb-0" id="rejectModalLabel">Reject <span id="rejectStudentName"></span></h5>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body pt-3">
                    <p class="text-muted small">
                        Use this for a row that should not have been imported — a duplicate, wrong data, etc.
                        The student is marked <strong>Cancelled</strong> and removed from this list.
                        This does not delete any record; it stays visible for audit purposes.
                    </p>
                    <label class="form-label fw-semibold small">Reason <span class="text-danger">*</span></label>
                    <textarea name="reason" class="form-control" rows="3" required minlength="3" maxlength="500"
                              placeholder="e.g. Duplicate of student ABC/STU/2026/000123"></textarea>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                        <i class="bi bi-x me-1"></i> Cancel
                    </button>
                    <button type="submit" class="btn btn-danger px-4">
                        <i class="bi bi-x-circle me-1"></i> Reject Student
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

@endsection

@push('scripts')
<script>
document.getElementById('rejectModal')?.addEventListener('show.bs.modal', function (event) {
    const trigger = event.relatedTarget;
    if (!trigger) return;
    document.getElementById('rejectForm').action = trigger.dataset.rejectUrl;
    document.getElementById('rejectStudentName').textContent = trigger.dataset.studentName || '';
});
</script>
@endpush
