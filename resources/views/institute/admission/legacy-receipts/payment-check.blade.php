@extends('institute.layout')
@section('title', 'Old Payments — Check')
@section('breadcrumb', 'Admissions / Bring Old Payments / Check')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h4 class="mb-0 fw-bold"><i class="bi bi-clipboard-check text-primary me-2"></i> Old payments — check</h4>
        <small class="text-muted">{{ $file }} · {{ number_format($receipts) }} receipts matched to {{ number_format($students) }} students</small>
    </div>
    <a href="{{ route('admissions.payment-import.index') }}" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i> Upload another file</a>
</div>

@if($problemCount > 0)
    <div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span><i class="bi bi-exclamation-triangle me-1"></i> <strong>{{ number_format($problemCount) }}</strong> row(s) of the file could not be matched to one student
            ({{ $counts['unmatched'] }} no student, {{ $counts['ambiguous'] }} more than one, {{ $counts['invalid'] }} invalid) and are left out.</span>
        <a href="{{ route('admissions.payment-import.problems', $token) }}" class="btn btn-outline-warning btn-sm"><i class="bi bi-download me-1"></i> Download these rows</a>
    </div>
@endif

<div class="alert alert-info">
    <i class="bi bi-shield-check me-1"></i>
    <strong>Check only — nothing is saved or changed.</strong>
    For every student this compares the fee the ERP has charged in the <em>current session</em> with what the old system says was paid,
    and shows the balance that would remain. Only <strong>active</strong> students and receipts of their <strong>current session</strong> are considered.
</div>

<div class="card border-0 shadow-sm mb-3"><div class="card-body d-flex flex-wrap align-items-center gap-3">
    <button id="startBtn" class="btn btn-primary"><i class="bi bi-play-fill me-1"></i> Start check</button>
    <div class="flex-grow-1" style="min-width:220px;">
        <div class="progress" style="height:10px;"><div id="bar" class="progress-bar" style="width:0%"></div></div>
        <small id="progressTxt" class="text-muted">Not started</small>
    </div>
    <button id="csvBtn" class="btn btn-outline-success btn-sm" disabled><i class="bi bi-download me-1"></i> Download full report (CSV)</button>
</div></div>

<div id="summary" class="row g-3 mb-3"></div>

<div class="card border-0 shadow-sm" id="tableCard" style="display:none;">
    <div class="card-header bg-white py-3 d-flex flex-wrap gap-2 align-items-center">
        <h6 class="mb-0 fw-semibold me-auto">Students</h6>
        <select id="filter" class="form-select form-select-sm" style="width:auto;">
            <option value="problem">Needs attention (everything except OK)</option>
            <option value="all">All</option>
            <option value="ok">OK</option>
            <option value="warning">OK with notes</option>
            <option value="excess">More paid than pending</option>
            <option value="no_charge">No fee charged in ERP</option>
            <option value="not_active">Student not active</option>
            <option value="no_current">No current-session receipt</option>
            <option value="error">Error</option>
        </select>
    </div>
    <div class="table-responsive" style="max-height:70vh;">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light" style="position:sticky;top:0;"><tr>
                <th>Student</th><th>Result</th><th class="text-end">Receipts</th><th class="text-end">ERP charged</th>
                <th class="text-end">ERP pending now</th><th class="text-end">Old paid</th><th class="text-end">Old discount</th>
                <th class="text-end">Pending after</th><th class="text-end">Excess</th><th>Notes</th>
            </tr></thead>
            <tbody id="rows"></tbody>
        </table>
    </div>
    <div class="card-footer bg-white small text-muted" id="shown"></div>
</div>

<div class="card border-0 shadow-sm mt-4" id="confirmCard" style="display:none;">
    <div class="card-header bg-white py-3"><h6 class="mb-0 fw-semibold"><i class="bi bi-check2-circle text-success me-1"></i> Step 3 — Confirm and bring in the payments</h6></div>
    <div class="card-body">
        <div class="alert alert-warning small">
            Each receipt becomes a <strong>real fee invoice</strong> with its original date: it credits the student's wallet and the institute wallet, posts the journal, and shows in fee reports.
            A receipt is brought in only if it fits fully inside the student's pending fee; the rest are skipped with a reason (see the result list) — nothing is forced.
            Fine amounts in old receipts are not adjusted. The whole upload can be undone afterwards.
        </div>

        @if(count($centers))
        <div class="mb-3">
            <div class="fw-semibold mb-2">Bank account for online / UPI / cheque / DD / NEFT receipts <span class="text-muted fw-normal">({{ array_sum($centers) }} receipts)</span></div>
            @if($banks->isEmpty())
                <div class="text-danger small">No active bank account is set up. Add one in Finance settings first — cash receipts can still be imported, others will be skipped.</div>
            @endif
            <div class="form-check"><input class="form-check-input" type="radio" name="bank_mode" id="bm1" value="single" checked><label class="form-check-label" for="bm1">One bank account for all</label></div>
            <div class="form-check mb-2"><input class="form-check-input" type="radio" name="bank_mode" id="bm2" value="center"><label class="form-check-label" for="bm2">Different bank account per Fee Center</label></div>
            <div class="mb-2" style="max-width:420px;">
                <label class="form-label small mb-1" id="bankLabel">Bank account</label>
                <select id="bankId" class="form-select form-select-sm">
                    <option value="">— choose —</option>
                    @foreach($banks as $b)<option value="{{ $b->id }}">{{ $b->display_label ?: ($b->bank_name . ' — ' . $b->account_name) }}</option>@endforeach
                </select>
            </div>
            <div id="centerMap" style="display:none;max-width:520px;">
                <table class="table table-sm align-middle">
                    <thead><tr><th>Fee Center in file</th><th class="text-end">Receipts</th><th>Bank account</th></tr></thead>
                    <tbody>
                    @foreach($centers as $name => $n)
                        <tr><td>{{ $name !== '' ? $name : '(blank)' }}</td><td class="text-end">{{ $n }}</td>
                            <td><select class="form-select form-select-sm center-bank" data-center="{{ $name }}">
                                <option value="">— same as default above —</option>
                                @foreach($banks as $b)<option value="{{ $b->id }}">{{ $b->display_label ?: ($b->bank_name . ' — ' . $b->account_name) }}</option>@endforeach
                            </select></td></tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        @endif

        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" id="confirmChk">
            <label class="form-check-label" for="confirmChk">I have reviewed the check above and want to record these payments.</label>
        </div>
        <button id="applyBtn" class="btn btn-success" disabled><i class="bi bi-cash-coin me-1"></i> Bring in payments</button>
        <button id="undoBtn" class="btn btn-outline-danger ms-2" style="display:none;"><i class="bi bi-arrow-counterclockwise me-1"></i> Undo this upload</button>

        <div id="applyProg" class="mt-3" style="display:none;">
            <div class="progress" style="height:10px;"><div id="applyBar" class="progress-bar bg-success" style="width:0%"></div></div>
            <small id="applyTxt" class="text-muted"></small>
        </div>
        <div id="applySummary" class="row g-3 mt-1"></div>
        <div id="skipWrap" class="mt-3" style="display:none;">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <div class="fw-semibold">Not brought in</div>
                <button id="skipCsv" class="btn btn-outline-secondary btn-sm"><i class="bi bi-download me-1"></i> CSV</button>
            </div>
            <div class="table-responsive" style="max-height:50vh;"><table class="table table-sm mb-0">
                <thead class="table-light"><tr><th>Receipt</th><th>Student</th><th class="text-end">Paid</th><th class="text-end">Discount</th><th>Reason</th></tr></thead>
                <tbody id="skipRows"></tbody></table></div>
            <small class="text-muted" id="skipShown"></small>
        </div>
    </div>
</div>

<script>
(function () {
    const url = @json(route('admissions.payment-import.chunk', $token));
    const csrf = @json(csrf_token());
    const histUrl = @json(route('fee.student-history', 0));
    const LABEL = {ok:['OK','success'], warning:['OK with notes','info'], excess:['More paid than pending','danger'],
        no_charge:['No fee charged','warning'], not_active:['Not active','secondary'], no_current:['No current receipt','secondary'], error:['Error','dark']};
    const all = [];
    let running = false, done = false;
    const $ = id => document.getElementById(id);
    const money = n => '₹' + Number(n).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

    function render() {
        const f = $('filter').value;
        const list = all.filter(r => f === 'all' ? true : f === 'problem' ? r.status !== 'ok' : r.status === f);
        $('rows').innerHTML = list.slice(0, 300).map(r => {
            const [t, c] = LABEL[r.status] || [r.status, 'secondary'];
            return `<tr><td><a href="${histUrl.replace(/0$/, r.student_id)}" target="_blank">${esc(r.name)}</a><div class="small text-muted">${esc(r.uid)}${r.father ? ' · ' + esc(r.father) : ''}</div></td>
                <td><span class="badge text-bg-${c}">${t}</span></td><td class="text-end">${r.receipts}</td>
                <td class="text-end">${money(r.charged)}</td><td class="text-end">${money(r.pending)}</td>
                <td class="text-end">${money(r.paid)}</td><td class="text-end">${money(r.discount)}</td>
                <td class="text-end">${money(r.after)}</td><td class="text-end ${r.excess > 0 ? 'text-danger fw-bold' : ''}">${money(r.excess)}</td>
                <td class="small">${esc(r.note)}</td></tr>`;
        }).join('') || '<tr><td colspan="10" class="text-center text-muted py-4">Nothing here.</td></tr>';
        $('shown').textContent = `Showing ${Math.min(list.length, 300)} of ${list.length} (the CSV has every student).`;
    }

    function summary() {
        const by = {}; let paid = 0, disc = 0, excess = 0;
        all.forEach(r => { by[r.status] = (by[r.status] || 0) + 1; paid += +r.paid; disc += +r.discount; excess += +r.excess; });
        const cards = [['Students checked', all.length, ''], ['OK', (by.ok || 0) + (by.warning || 0), 'text-success'],
            ['More paid than pending', by.excess || 0, 'text-danger'], ['No fee charged in ERP', by.no_charge || 0, 'text-warning'],
            ['Not active / no current receipt', (by.not_active || 0) + (by.no_current || 0), 'text-secondary'],
            ['Old paid (current session)', money(paid), ''], ['Old discount', money(disc), ''], ['Excess over pending', money(excess), 'text-danger']];
        $('summary').innerHTML = cards.map(([l, v, c]) => `<div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-3"><div class="text-muted small">${l}</div><div class="fs-5 fw-bold ${c}">${v}</div></div></div></div>`).join('');
    }

    async function run() {
        if (running) return;
        running = true; $('startBtn').disabled = true; all.length = 0; $('tableCard').style.display = '';
        let offset = 0, tries = 0;
        while (offset !== null) {
            try {
                const res = await fetch(url, {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json'}, body: JSON.stringify({offset})});
                if (!res.ok) throw new Error('HTTP ' + res.status);
                const j = await res.json();
                all.push(...j.rows); tries = 0;
                offset = j.next;
                const pct = j.total ? Math.round(Math.min(all.length, j.total) / j.total * 100) : 100;
                $('bar').style.width = pct + '%';
                $('progressTxt').textContent = `Checked ${all.length} of ${j.total} students`;
                summary(); render();
            } catch (e) {
                if (++tries > 3) { $('progressTxt').textContent = 'Stopped: ' + e.message + '. Click Start check to try again.'; running = false; $('startBtn').disabled = false; return; }
                await new Promise(r => setTimeout(r, 1500));
            }
        }
        running = false; done = true; $('startBtn').disabled = false; $('startBtn').textContent = 'Check again';
        $('progressTxt').textContent = `Finished — ${all.length} students checked. Nothing was changed.`;
        $('csvBtn').disabled = false;
        $('confirmCard').style.display = '';
    }

    function csv() {
        const cell = v => { v = String(v ?? ''); if (/^[=+\-@]/.test(v)) v = "'" + v; return '"' + v.replace(/"/g, '""') + '"'; };
        const head = ['Student UID','Name','Father','Result','Receipts','ERP charged','ERP pending now','Old paid','Old discount','Old fine','Pending after','Excess','Wallet balance','Notes'];
        const lines = [head.map(cell).join(',')].concat(all.map(r => [r.uid,r.name,r.father,r.status,r.receipts,r.charged,r.pending,r.paid,r.discount,r.fine,r.after,r.excess,r.wallet,r.note].map(cell).join(',')));
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob(['\uFEFF' + lines.join('\r\n')], {type: 'text/csv;charset=utf-8'}));
        a.download = 'old_payments_check.csv'; a.click();
    }


    // ── Step 3: confirm ───────────────────────────────────────────────────
    const applyUrl = @json(route('admissions.payment-import.apply', $token));
    const undoUrl  = @json(route('admissions.payment-import.undo', $token));
    const results = [];
    let applying = false;
    const val = id => ($(id) ? $(id).value : '');
    const bankMode = () => (document.querySelector('input[name=bank_mode]:checked') || {value: 'single'}).value;
    const post = async (u, body) => {
        const res = await fetch(u, {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json'}, body: JSON.stringify(body)});
        if (!res.ok) { let m = 'HTTP ' + res.status; try { const j = await res.json(); m = j.message || m; } catch (e) {} throw new Error(m); }
        return res.json();
    };
    const centerBank = () => { const o = {}; document.querySelectorAll('.center-bank').forEach(s => { if (s.value) o[s.dataset.center] = s.value; }); return o; };

    function applySummary() {
        const n = s => results.filter(r => r.status === s).length;
        const sum = s => results.filter(r => r.status === s).reduce((a, r) => a + r.paid, 0);
        const cards = [['Brought in', n('imported'), 'text-success'], ['Amount brought in', money(sum('imported')), 'text-success'],
            ['Already there earlier', n('existing'), ''], ['Skipped', n('skipped'), 'text-warning'], ['Errors', n('error'), 'text-danger']];
        $('applySummary').innerHTML = cards.map(([l, v, c]) => `<div class="col-6 col-md-2"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="text-muted small">${l}</div><div class="fs-6 fw-bold ${c}">${v}</div></div></div></div>`).join('');
        const bad = results.filter(r => r.status === 'skipped' || r.status === 'error');
        $('skipWrap').style.display = bad.length ? '' : 'none';
        $('skipRows').innerHTML = bad.slice(0, 300).map(r => `<tr><td>${esc(r.receipt_no)}</td><td>${esc(r.name)}<div class="small text-muted">${esc(r.uid)}</div></td><td class="text-end">${money(r.paid)}</td><td class="text-end">${money(r.discount)}</td><td class="small">${esc(r.reason)}</td></tr>`).join('');
        $('skipShown').textContent = `Showing ${Math.min(bad.length, 300)} of ${bad.length} (the CSV has all).`;
    }

    async function apply() {
        if (applying) return;
        const mode = bankMode();
        if ($('bankId') && !val('bankId') && !confirm('No bank account chosen — online/UPI/cheque receipts will be skipped. Continue?')) return;
        applying = true; $('applyBtn').disabled = true; $('applyProg').style.display = ''; results.length = 0;
        let offset = 0, tries = 0;
        while (offset !== null) {
            try {
                const j = await post(applyUrl, {offset, bank_mode: mode, bank_id: val('bankId') || null, center_bank: mode === 'center' ? centerBank() : {}, confirmed: true});
                results.push(...j.results); tries = 0; offset = j.next;
                $('applyBar').style.width = Math.round((j.next === null ? j.total : j.next) / Math.max(1, j.total) * 100) + '%';
                $('applyTxt').textContent = `Processed ${Math.min(j.next === null ? j.total : j.next, j.total)} of ${j.total} students`;
                applySummary();
            } catch (e) {
                if (++tries > 3) { $('applyTxt').textContent = 'Stopped: ' + e.message + '. Click again to continue — receipts already brought in are never repeated.'; applying = false; $('applyBtn').disabled = false; return; }
                await new Promise(r => setTimeout(r, 2000));
            }
        }
        applying = false;
        $('applyTxt').textContent = 'Finished. The payments are now in the ERP (wallet, institute wallet, journal and reports).';
        $('undoBtn').style.display = '';
    }

    async function undo() {
        if (!confirm('Cancel every invoice brought in by this upload? Wallets and journal entries will be reversed.')) return;
        $('undoBtn').disabled = true;
        try {
            let left = 1, done = 0;
            while (left > 0) {
                const j = await post(undoUrl, {}); done += j.cancelled; left = j.left;
                $('applyTxt').textContent = `Undoing… ${done} cancelled, ${left} left`;
                if (j.cancelled === 0) break;
            }
            $('applyTxt').textContent = left === 0 ? `Undone — ${done} invoice(s) cancelled and reversed.` : `Stopped with ${left} left — click Undo again.`;
        } catch (e) { $('applyTxt').textContent = 'Undo stopped: ' + e.message + ' — click Undo again.'; }
        $('undoBtn').disabled = false;
    }

    function skipCsv() {
        const cell = v => { v = String(v ?? ''); if (/^[=+\-@]/.test(v)) v = "'" + v; return '"' + v.replace(/"/g, '""') + '"'; };
        const rows = results.filter(r => r.status === 'skipped' || r.status === 'error');
        const lines = [['Receipt','Student UID','Name','Paid','Discount','Reason'].map(cell).join(',')].concat(rows.map(r => [r.receipt_no,r.uid,r.name,r.paid,r.discount,r.reason].map(cell).join(',')));
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob(['\uFEFF' + lines.join('\r\n')], {type: 'text/csv;charset=utf-8'}));
        a.download = 'old_payments_not_brought_in.csv'; a.click();
    }

    document.querySelectorAll('input[name=bank_mode]').forEach(r => r.addEventListener('change', () => {
        const m = bankMode(); $('centerMap').style.display = m === 'center' ? '' : 'none';
        $('bankLabel').textContent = m === 'center' ? 'Default bank account (for centers not set below)' : 'Bank account';
    }));
    $('confirmChk').addEventListener('change', () => { $('applyBtn').disabled = !$('confirmChk').checked || applying; });
    $('applyBtn').addEventListener('click', apply);
    $('undoBtn').addEventListener('click', undo);
    $('skipCsv').addEventListener('click', skipCsv);

    $('startBtn').addEventListener('click', run);
    $('csvBtn').addEventListener('click', csv);
    $('filter').addEventListener('change', render);
})();
</script>
@endsection
