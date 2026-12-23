<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>{{ $single ? 'Fee Receipt (Copy)' : 'Previous System Receipts' }} — {{ $student->student_uid }}</title>
<style>
* { margin:0; padding:0; box-sizing:border-box; }
html, body { height:100%; font-family:Arial,sans-serif; background:#f1f5f9; font-size:11px; }

/* ── Page Shell ── */
.page-shell  { display:flex; flex-direction:column; height:100dvh; }
.workspace   { display:flex; flex:1; min-height:0; overflow:hidden; }
.preview-pane { flex:1; overflow-y:auto; padding:20px; min-width:0; background:#f1f5f9; }

/* ── Top Bar ── */
.top-bar { background:#1e293b; flex-shrink:0; }
.top-bar-inner { display:flex; align-items:center; gap:6px; padding:7px 14px; flex-wrap:wrap; }
.student-tag { color:#94a3b8; font-size:11px; font-weight:600; white-space:nowrap; }
.student-tag span { color:#e2e8f0; }
.top-links { display:flex; flex-wrap:wrap; gap:5px; margin-left:auto; }
.tl-btn { padding:5px 12px; border-radius:5px; font-size:11px; font-weight:600;
          text-decoration:none; border:none; cursor:pointer; display:inline-block;
          white-space:nowrap; line-height:1.4; transition:opacity .15s; }
.tl-btn:hover { opacity:.85; }
.tl-blue   { background:#1d4ed8; color:#fff; }
.tl-green  { background:#16a34a; color:#fff; }
.tl-violet { background:#7c3aed; color:#fff; }
.tl-slate  { background:#475569; color:#fff; }
.tl-ghost  { background:transparent; color:#94a3b8; border:1px solid #475569; }

/* ── Left Sidebar ── */
.sidebar { width:186px; flex-shrink:0; background:#0f172a; overflow-y:auto;
           padding:10px 7px; display:flex; flex-direction:column; }
.sb-section { margin-bottom:14px; }
.sb-label { font-size:8px; font-weight:700; color:#475569; text-transform:uppercase;
            letter-spacing:.8px; padding:0 4px 5px; border-bottom:1px solid #1e293b;
            margin-bottom:5px; }
.sb-btn { display:flex; align-items:center; gap:7px; width:100%; text-align:left;
          padding:8px 10px; border:none; border-radius:5px; font-size:11px; font-weight:600;
          cursor:pointer; margin-bottom:2px; transition:background .12s, color .12s;
          text-decoration:none; }
.sb-view { background:#1e293b; color:#94a3b8; }
.sb-view:hover, .sb-view.active { background:#1d4ed8; color:#fff; }
.sb-action { background:#134e4a; color:#6ee7b7; }
.sb-action:hover { background:#0f766e; color:#fff; }
.sb-nav { background:#1e293b; color:#94a3b8; }
.sb-nav:hover { background:#334155; color:#e2e8f0; }
.sb-danger { background:#1e293b; color:#f87171; }
.sb-danger:hover { background:#7f1d1d; color:#fca5a5; }

/* ── Responsive ── */
@media (max-width:900px) { .sidebar { width:160px; } }
@media (max-width:768px) {
    html, body { height:auto; overflow:auto; }
    .page-shell { height:auto; }
    .workspace  { flex-direction:column; overflow:visible; }
    .sidebar    { width:100%; flex-direction:row; flex-wrap:wrap;
                  overflow-y:visible; overflow-x:auto; padding:6px 8px; gap:4px; }
    .sb-section { display:contents; }
    .sb-label   { display:none; }
    .sb-btn     { width:auto; flex-shrink:0; font-size:10px; padding:6px 10px; margin:0; }
    .preview-pane { padding:8px; overflow:visible; }
    .top-links  { margin-left:0; margin-top:4px; width:100%; }
}

/* ══════════════════════════════════════
   A4 Receipt
══════════════════════════════════════ */
.a4-sheet {
    width: 210mm;
    height: 148.5mm;
    background: white;
    margin: 0 auto;
    display: grid;
    grid-template-columns: 1fr 1fr;
    border: 1px solid #cbd5e1;
    border-radius: 4px;
    overflow: hidden;
}
.receipt {
    padding: 7mm 6mm 6mm;
    border-right: 1px dashed #000;
    position: relative;
    overflow: hidden;
    display: flex;
    flex-direction: column;
}
.receipt:last-child { border-right: none; }

/* Copy badge */
.copy-badge {
    display:inline-block; font-size:9px; font-weight:700;
    padding:2px 7px; border-radius:20px; text-transform:uppercase;
    letter-spacing:.6px; margin-bottom:5px; align-self:flex-end;
}
.copy-student   { background:#fff; color:#000; border:1px solid #000; }
.copy-institute { background:#fff; color:#000; border:1px solid #000; }

/* Header */
.r-header {
    text-align:center; padding-bottom:5px; margin-bottom:6px;
    border-bottom:2px solid #000; position:relative;
}
.r-header::before {
    content:''; display:block; height:2px;
    background:#000;
    border-radius:2px; margin-bottom:5px;
}
.r-header .inst  { font-size:15px; font-weight:800; color:#000; letter-spacing:.2px; }
.r-header .title { font-size:10px; font-weight:700; color:#000; text-transform:uppercase;
                   letter-spacing:1.5px; margin-top:2px; }
.r-header .session-tag { font-size:9.5px; color:#000; font-weight:700;
                          background:#fff; border:1px solid #000;
                          border-radius:10px; padding:1px 7px; display:inline-block; margin-top:3px; }

/* Invoice meta bar */
.r-meta-bar {
    display:flex; justify-content:space-between; align-items:center;
    background:#fff; border:1px solid #000; border-radius:5px;
    padding:4px 7px; margin-bottom:6px; font-size:10px; font-weight:700;
}
.r-meta-bar .inv-no  { font-weight:700; color:#000; font-size:10.5px; }
.r-meta-bar .inv-date { color:#000; font-weight:700; text-align:right; line-height:1.5; }
.r-meta-bar .inv-date b { color:#000; }

/* Info grids */
.r-info-grid { display:grid; grid-template-columns:1fr 1fr; gap:0 6px; margin-bottom:6px; }
.r-row { display:flex; font-size:10px; margin-bottom:2.5px; }
.r-row .lbl { color:#000; font-weight:700; min-width:62px; flex-shrink:0; font-size:9.5px; }
.r-row .val { font-weight:700; color:#000; flex:1; }
.r-row-full { display:flex; font-size:10px; margin-bottom:2.5px; }
.r-row-full .lbl { color:#000; font-weight:700; min-width:62px; flex-shrink:0; font-size:9.5px; }
.r-row-full .val { font-weight:700; color:#000; }

/* Section divider */
.r-divider { border:none; border-top:1px solid #000; margin:5px 0; }

/* Payment summary table */
.pay-table { width:100%; border-collapse:collapse; margin:5px 0; border:1px solid #000; font-size:10px; }
.pay-table th { text-align:left; font-size:10px; font-weight:700; padding:3px 8px; border-bottom:1px solid #000; letter-spacing:.3px; }
.pay-table td { padding:3px 8px; font-weight:700; color:#000; border-bottom:1px solid #000; }
.pay-table tr:last-child td { border-bottom:none; }
.pay-table td.pay-val { text-align:right; }
.pay-table tr.pay-total td { border-top:1px solid #000; }
.amount-big { font-size:14px; font-weight:800; }
.amount-due { font-size:13px; font-weight:700; }
.mode-chip { font-size:9px; font-weight:700; text-transform:uppercase; letter-spacing:.5px; }

/* Footer */
.r-note { font-size:9px; font-weight:700; color:#000; font-style:italic; margin-top:3px; }
.r-footer { display:flex; justify-content:space-between; margin-top:auto;
            padding-top:5px; border-top:1px solid #000; }
.r-sign { border-top:1px solid #000; width:65px; text-align:center;
          font-size:9px; font-weight:700; padding-top:3px; color:#000; }

/* Watermarks */
.watermark { position:absolute; top:-30%; left:-30%; width:160%; height:160%;
             transform:rotate(-25deg); display:flex; flex-direction:column; justify-content:space-around;
             pointer-events:none; overflow:hidden; }
.watermark span { display:block; white-space:nowrap; font-size:8px; font-weight:700; line-height:1;
                  letter-spacing:.5px; color:rgba(0,0,0,0.22); }
.watermark span:nth-child(even) { margin-left:-30px; }
.watermark, .watermark span { -webkit-print-color-adjust:exact; print-color-adjust:exact; }
.watermark-cancelled { position:absolute; top:50%; left:50%;
             transform:translate(-50%,-50%) rotate(-25deg);
             font-size:52px; font-weight:900;
             color:rgba(220,38,38,0.1); pointer-events:none; white-space:nowrap; }
.cancelled-bar { background:#fef2f2; border:1.5px solid #fca5a5;
                 border-radius:4px; padding:4px 7px; margin:5px 0;
                 font-size:9.5px; font-weight:700; color:#000; }
.cancelled-bar b { font-weight:700; }

/* ══════════════════════════════════════
   Thermal Layout — 80mm roll
══════════════════════════════════════ */
.thermal-sheet {
    width:76mm; max-width:76mm; background:white; margin:0 auto;
    padding:1.5mm; border:1px solid #ccc; font-family:Verdana,sans-serif;
    font-size:10px; font-weight:600; line-height:1.3; color:#000;
}

/* ══════════════════════════════════════
   Print Media
══════════════════════════════════════ */
@media print {
    html, body { min-height:0 !important; }
    body { background:white; }
    .page-shell  { height:auto; display:block; }
    .workspace   { display:block; min-height:0; overflow:visible; }
    .sidebar, .top-bar { display:none !important; }
    .preview-pane { padding:0; overflow:visible; min-height:0; }

    body.print-a4 #a4-view      { display:block !important; }
    body.print-a4 #thermal-view { display:none  !important; }
    body.print-a4 .a4-sheet     { width:200mm; height:148.5mm; border:none; margin:0 auto; }

    body.print-thermal #thermal-view { display:block !important; width:80mm; margin:0 !important; padding:0 !important; }
    body.print-thermal #a4-view      { display:none  !important; }
    body.print-thermal .thermal-sheet { border:none; width:76mm; max-width:76mm; margin:0 !important; padding:1.5mm 2mm 0.5mm; }
    body.print-thermal { width:80mm; min-height:0 !important; margin:0 !important; padding:0 !important; }

    body.print-pdf #a4-view      { display:block !important; }
    body.print-pdf #thermal-view { display:none  !important; }
    body.print-pdf .a4-sheet     { width:200mm; height:148.5mm; border:none; margin:0 auto; }
}

body.hide-institute .r-header .inst,
body.hide-institute .watermark,
body.hide-institute .inst-name {
    display: none !important;
}

/* ── Legacy (previous system) additions ── */
.legacy-tag { text-align:center; font-size:8.5px; font-weight:800; border:1px dashed #000; border-radius:3px;
              padding:2px 6px; margin:0 0 6px; letter-spacing:.4px; text-transform:uppercase; }
.stmt-sheet { width:200mm; background:#fff; margin:0 auto; border:1px solid #cbd5e1; border-radius:4px;
              padding:8mm 8mm 7mm; position:relative; overflow:hidden; }
.stmt-sheet .receipt-like { position:relative; }
.stmt-table { width:100%; border-collapse:collapse; margin:6px 0; border:1px solid #000; font-size:10px; }
.stmt-table th { text-align:left; font-size:9.5px; font-weight:700; padding:3px 6px; border:1px solid #000; background:#fff; }
.stmt-table td { padding:3px 6px; font-weight:700; border:1px solid #000; vertical-align:top; }
.stmt-table .num { text-align:right; white-space:nowrap; }
.stmt-table tfoot td { border-top:2px solid #000; }
@media print {
    body.print-a4 .stmt-sheet, body.print-pdf .stmt-sheet { width:200mm; border:none; margin:0 auto; }
}
</style>
</head>
<body id="printBody" class="print-a4">

@php
    $panel = auth()->guard('staff')->check() ? 'staff' : 'institute';
    $dashboardUrl      = $panel === 'staff' ? route('staff.dashboard') : route('institute.dashboard');
    $studentProfileUrl = $panel === 'staff' ? route('staff.admissions.show', $student->id) : route('admissions.show', $student->id);
    $authUser = auth()->guard($panel === 'staff' ? 'staff' : 'web')->user();

    $inst = $inst ?? \App\Models\Institute::find($student->institute_id);
    $identity = $student->currentAcademicIdentity;
    $rollNo   = $identity?->roll_no ?? $student->roll_no ?? null;
    $enrollNo = $identity?->enrollment_no_snapshot ?? $student->enrollment_no ?? null;
    $uinNo    = $identity?->uin_no_snapshot ?? $student->uin_no ?? null;
    $formNo   = $identity?->form_no ?? $student->institute_form_no ?? null;
    $courseName = $student->stream?->course?->name ?? '—';
    $money = fn($v) => number_format((float) $v, 2);
    $r = $receipts->first();
    $slots = [
        ['label' => 'Student Copy', 'class' => 'copy-student'],
        ['label' => 'Office Copy',  'class' => 'copy-institute'],
    ];
    $wm = str_repeat(strtoupper($inst->name ?? 'Institute') . ' • ', 16);
@endphp

<div class="page-shell">

    <div class="top-bar">
        <div class="top-bar-inner">
            <div class="student-tag">
                {{ $single ? 'Fee Receipt (Previous System Copy)' : 'Previous System Receipts' }} &nbsp;/&nbsp; <span>{{ $student->name }}</span>
                &nbsp;<span style="color:#64748b;">{{ $student->student_uid }}</span>
            </div>
            <div class="top-links">
                <a href="{{ $historyUrl }}" class="tl-btn tl-blue">← Fee History</a>
                <a href="{{ $studentProfileUrl }}" class="tl-btn tl-slate">Student Profile</a>
                <a href="{{ $dashboardUrl }}" class="tl-btn tl-ghost">Dashboard</a>
            </div>
        </div>
    </div>

    <div class="workspace">

        <div class="sidebar">
            <div class="sb-section">
                <div class="sb-label">Print Mode</div>
                <button class="sb-btn sb-view active" id="tabA4" onclick="setMode('a4')">📄 {{ $single ? 'A4 (2 per page)' : 'A4 Statement' }}</button>
                @if($single)
                <button class="sb-btn sb-view" id="tabThermal" onclick="setMode('thermal')">🖨️ Thermal (80mm)</button>
                @endif
            </div>
            <div class="sb-section">
                <div class="sb-label">Options</div>
                <label class="sb-btn sb-nav" style="cursor:pointer;">
                    <input type="checkbox" id="hideInstituteToggle" onchange="toggleHideInstitute(this)" style="margin:0;">
                    Hide Institute Details
                </label>
            </div>
            <div class="sb-section">
                <div class="sb-label">Actions</div>
                <button class="sb-btn sb-action" onclick="printReceipt()">🖨️ Print</button>
                <button class="sb-btn sb-action" onclick="savePDF()">📥 Save as PDF</button>
            </div>
            <div class="sb-section">
                <div class="sb-label">Navigate</div>
                <a href="{{ $historyUrl }}" class="sb-btn sb-nav">← Fee History</a>
                <a href="{{ $studentProfileUrl }}" class="sb-btn sb-nav">👤 Student Profile</a>
                <a href="{{ $dashboardUrl }}" class="sb-btn sb-nav">🏠 Dashboard</a>
            </div>
        </div>

        <div class="preview-pane">

        @if($single)
            {{-- ════ A4 VIEW — two copies, same layout as the ERP fee receipt ════ --}}
            <div id="a4-view">
                <div class="a4-sheet">
                @foreach($slots as $slot)
                <div class="receipt">
                    <div class="watermark">@for($wmRow = 0; $wmRow < 80; $wmRow++)<span>{{ $wm }}</span>@endfor</div>

                    <span class="copy-badge {{ $slot['class'] }}">{{ $slot['label'] }}</span>

                    <div class="r-header">
                        <div class="inst">{{ $inst->name ?? 'Institute Name' }}</div>
                        <div class="title">Fee Receipt — Copy</div>
                        @if($r->session_name)
                        <span class="session-tag">Session: {{ $r->session_name }}</span>
                        @endif
                    </div>

                    <div class="legacy-tag">Copy of receipt issued by previous system</div>

                    <div class="r-meta-bar">
                        <div>
                            <div style="font-size:7.5px;color:#64748b;text-transform:uppercase;letter-spacing:.5px;">Receipt No</div>
                            <div class="inv-no">{{ $r->receipt_no }}</div>
                        </div>
                        <div class="inv-date"><b>{{ $r->receipt_date?->format('d M Y') ?? '—' }}</b></div>
                    </div>

                    <div class="r-info-grid">
                        <div>
                            <div class="r-row"><span class="lbl">Name:</span><span class="val">{{ $student->name }}</span></div>
                            <div class="r-row"><span class="lbl">Father:</span><span class="val">{{ $student->father_name ?? '—' }}</span></div>
                            <div class="r-row"><span class="lbl">Mother:</span><span class="val">{{ $student->mother_name ?? '—' }}</span></div>
                        </div>
                        <div>
                            <div class="r-row"><span class="lbl">App No:</span><span class="val">{{ $student->student_uid }}</span></div>
                            @if($formNo)<div class="r-row"><span class="lbl">Form No:</span><span class="val">{{ $formNo }}</span></div>@endif
                            @if($enrollNo)<div class="r-row"><span class="lbl">Enroll No:</span><span class="val">{{ $enrollNo }}</span></div>@endif
                            @if($rollNo)<div class="r-row"><span class="lbl">Roll No:</span><span class="val">{{ $rollNo }}</span></div>@endif
                            @if($uinNo)<div class="r-row"><span class="lbl">UIN:</span><span class="val">{{ $uinNo }}</span></div>@endif
                        </div>
                    </div>

                    <hr class="r-divider">

                    <div class="r-row-full"><span class="lbl">Course:</span><span class="val">{{ $courseName }}</span></div>
                    @if($r->class_name)<div class="r-row-full"><span class="lbl">Class:</span><span class="val">{{ $r->class_name }}</span></div>@endif
                    @if($r->period)<div class="r-row-full"><span class="lbl">Period:</span><span class="val">{{ $r->period }}</span></div>@endif
                    @if($r->fee_center)<div class="r-row-full"><span class="lbl">Fee At:</span><span class="val">{{ $r->fee_center }}</span></div>@endif

                    <hr class="r-divider">

                    <table class="pay-table">
                        <thead><tr><th colspan="2">Payment Summary</th></tr></thead>
                        <tbody>
                            @if($r->description)<tr><td>Description</td><td class="pay-val">{{ $r->description }}</td></tr>@endif
                            <tr><td>Payment Mode</td><td class="pay-val mode-chip">{{ strtoupper($r->payment_mode ?: '—') }}</td></tr>
                            @if((float) $r->fine > 0)<tr><td>Fine Charged</td><td class="pay-val">+ ₹ {{ $money($r->fine) }}</td></tr>@endif
                            @if((float) $r->discount > 0)<tr><td>Discount</td><td class="pay-val">- ₹ {{ $money($r->discount) }}</td></tr>@endif
                            <tr class="pay-total"><td>Amount Paid</td><td class="pay-val amount-big">₹ {{ $money($r->paid_amount) }}</td></tr>
                        </tbody>
                    </table>

                    @if($r->submitted_by)
                    <div class="r-row-full"><span class="lbl">Collected By:</span><span class="val">{{ $r->submitted_by }}</span></div>
                    @endif

                    <div class="r-note">Copy of a receipt kept from the previous fee system. Original receipt no. and amounts are unchanged; it does not affect current dues.</div>

                    <div class="r-footer">
                        <div class="r-sign">Student Sign</div>
                        <div class="r-sign">Authorized Sign</div>
                    </div>
                </div>
                @endforeach
                </div>
            </div>

            {{-- ════ THERMAL VIEW ════ --}}
            <div id="thermal-view" style="display:none;">
                <div class="thermal-sheet">
                    @php $fr = 'display:flex;justify-content:space-between;margin-bottom:2px;font-size:10px;font-weight:600;'; @endphp
                    <div class="inst-name" style="text-align:center;font-size:16px;font-weight:700;line-height:1.15;">{{ $inst->name ?? 'Institute Name' }}</div>
                    <div style="text-align:center;font-size:11px;font-weight:700;border:1px solid #000;padding:2px;margin:3px 0;">
                        Fee Receipt (Copy){{ $r->session_name ? ' (' . $r->session_name . ')' : '' }}
                    </div>
                    <div style="text-align:center;font-size:8.5px;font-weight:700;border:1px dashed #000;padding:1px;margin-bottom:3px;">COPY OF PREVIOUS SYSTEM RECEIPT</div>
                    <div style="{{ $fr }}"><span>Date:</span><span>{{ $r->receipt_date?->format('d/m/Y') ?? '—' }}</span></div>
                    <div style="{{ $fr }}"><span style="white-space:nowrap;">Receipt No:</span><span style="text-align:right;max-width:44mm;word-break:break-word;">{{ $r->receipt_no }}</span></div>
                    <div style="{{ $fr }}"><span>Mode:</span><span>{{ strtoupper($r->payment_mode ?: '—') }}</span></div>
                    <div style="border-top:0.8px dashed #555;margin:3px 0 2px;"></div>
                    <div style="{{ $fr }}"><span>Name:</span><span style="text-align:right;max-width:44mm;word-break:break-word;">{{ strtoupper($student->name) }}</span></div>
                    @if($student->father_name)<div style="{{ $fr }}"><span>Father:</span><span style="text-align:right;max-width:44mm;word-break:break-word;">{{ strtoupper($student->father_name) }}</span></div>@endif
                    @if($enrollNo)<div style="{{ $fr }}"><span>Enroll No:</span><span>{{ $enrollNo }}</span></div>@endif
                    @if($rollNo)<div style="{{ $fr }}"><span>Roll No:</span><span>{{ $rollNo }}</span></div>@endif
                    @if($uinNo)<div style="{{ $fr }}"><span>UIN:</span><span>{{ $uinNo }}</span></div>@endif
                    <div style="text-align:center;font-size:10px;font-weight:700;border-top:0.8px dashed #555;padding-top:3px;margin-top:3px;margin-bottom:2px;">{{ $courseName }}@if($r->period) | {{ $r->period }}@endif</div>
                    @if($r->description)<div style="{{ $fr }}"><span>For:</span><span style="text-align:right;max-width:44mm;word-break:break-word;">{{ $r->description }}</span></div>@endif
                    <div style="display:flex;justify-content:space-between;border-top:1.5px solid #000;margin-top:4px;padding-top:3px;font-size:13px;font-weight:700;">
                        <span style="white-space:nowrap;">Amt Paid:</span><span>{{ number_format((float) $r->paid_amount, 0) }}</span>
                    </div>
                    @if((float) $r->fine > 0)<div style="{{ $fr }}"><span>Fine:</span><span>+{{ number_format((float) $r->fine, 0) }}</span></div>@endif
                    @if((float) $r->discount > 0)<div style="{{ $fr }}"><span>Discount:</span><span>-{{ number_format((float) $r->discount, 0) }}</span></div>@endif
                    @if($r->submitted_by)<div style="{{ $fr }}"><span>Cashier:</span><span>{{ $r->submitted_by }}</span></div>@endif
                    <div style="text-align:center;font-size:9px;padding:1px 0;">Printed: {{ now()->format('d/m/Y h:i A') }}</div>
                    <div style="text-align:center;font-size:9px;border-top:1.5px solid #000;margin-top:3px;padding-top:2px;">Copy of previous system receipt.</div>
                    <div style="display:flex;justify-content:flex-end;margin-top:2mm;font-size:10px;font-weight:700;border-top:1px solid #000;padding-top:2px;"><span>Auth. Sign</span></div>
                </div>
            </div>

        @else
            {{-- ════ ALL RECEIPTS — one A4 statement ════ --}}
            <div id="a4-view">
                <div class="stmt-sheet">
                    <div class="watermark">@for($wmRow = 0; $wmRow < 120; $wmRow++)<span>{{ $wm }}</span>@endfor</div>
                    <div class="receipt-like">
                        <div class="r-header">
                            <div class="inst">{{ $inst->name ?? 'Institute Name' }}</div>
                            <div class="title">Previous System Receipts</div>
                        </div>
                        <div class="legacy-tag">Copies of receipts issued by the previous fee system</div>

                        <div class="r-info-grid">
                            <div>
                                <div class="r-row"><span class="lbl">Name:</span><span class="val">{{ $student->name }}</span></div>
                                <div class="r-row"><span class="lbl">Father:</span><span class="val">{{ $student->father_name ?? '—' }}</span></div>
                                <div class="r-row"><span class="lbl">Course:</span><span class="val">{{ $courseName }}</span></div>
                            </div>
                            <div>
                                <div class="r-row"><span class="lbl">App No:</span><span class="val">{{ $student->student_uid }}</span></div>
                                @if($enrollNo)<div class="r-row"><span class="lbl">Enroll No:</span><span class="val">{{ $enrollNo }}</span></div>@endif
                                @if($rollNo)<div class="r-row"><span class="lbl">Roll No:</span><span class="val">{{ $rollNo }}</span></div>@endif
                                @if($uinNo)<div class="r-row"><span class="lbl">UIN:</span><span class="val">{{ $uinNo }}</span></div>@endif
                            </div>
                        </div>

                        <table class="stmt-table">
                            <thead><tr>
                                <th style="width:22px">#</th><th>Receipt No</th><th>Date</th><th>Session</th><th>Period</th>
                                <th>Mode</th><th>Description</th><th class="num">Discount</th><th class="num">Fine</th><th class="num">Paid (₹)</th>
                            </tr></thead>
                            <tbody>
                            @forelse($receipts as $i => $x)
                                <tr>
                                    <td>{{ $i + 1 }}</td>
                                    <td>{{ $x->receipt_no }}</td>
                                    <td style="white-space:nowrap">{{ $x->receipt_date?->format('d/m/Y') ?? '—' }}</td>
                                    <td>{{ $x->session_name ?: '—' }}</td>
                                    <td>{{ $x->period ?: '—' }}</td>
                                    <td>{{ $x->payment_mode ?: '—' }}</td>
                                    <td>{{ $x->description ?: '—' }}</td>
                                    <td class="num">{{ $money($x->discount) }}</td>
                                    <td class="num">{{ $money($x->fine) }}</td>
                                    <td class="num">{{ $money($x->paid_amount) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="10" style="text-align:center">No previous system receipts.</td></tr>
                            @endforelse
                            </tbody>
                            @if($receipts->isNotEmpty())
                            <tfoot><tr>
                                <td colspan="7" class="num">Total</td>
                                <td class="num">{{ $money($receipts->sum('discount')) }}</td>
                                <td class="num">{{ $money($receipts->sum('fine')) }}</td>
                                <td class="num">{{ $money($receipts->sum('paid_amount')) }}</td>
                            </tr></tfoot>
                            @endif
                        </table>

                        <div class="r-note">Copies of records kept from the previous fee system. Original receipt numbers and amounts are unchanged; they do not affect current dues. Printed: {{ now()->format('d/m/Y h:i A') }}</div>
                        <div class="r-footer" style="margin-top:14mm;">
                            <div class="r-sign" style="width:90px;">Prepared By</div>
                            <div class="r-sign" style="width:90px;">Authorized Sign</div>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        </div>{{-- end preview-pane --}}
    </div>{{-- end workspace --}}
</div>{{-- end page-shell --}}

<script>
let currentMode = 'a4';
let hideInstitute = false;
const queryParams = new URLSearchParams(window.location.search);

function applyBodyClass(baseClass) {
    document.getElementById('printBody').className = baseClass + (hideInstitute ? ' hide-institute' : '');
}

function toggleHideInstitute(checkbox) {
    hideInstitute = checkbox.checked;
    applyBodyClass(currentMode === 'thermal' ? 'print-thermal' : 'print-a4');
}

function syncPageStyle(mode) {
    let style = document.getElementById('_printPageStyle');
    if (!style) {
        style = document.createElement('style');
        style.id = '_printPageStyle';
        document.head.appendChild(style);
    }
    style.textContent = mode === 'thermal' ? thermalPageCss() : a4PageCss();
}

function thermalPageCss() {
    const sheet = document.querySelector('#thermal-view .thermal-sheet');
    const heightMm = sheet ? Math.max(70, Math.ceil(sheet.scrollHeight * 25.4 / 96) + 4) : 110;
    return `@page { size: 80mm ${heightMm}mm; margin: 0mm; }
@media print {
    html, body {
        width:80mm !important;
        min-height:0 !important;
        height:auto !important;
        margin:0 !important;
        padding:0 !important;
        overflow:visible !important;
    }
    body.print-thermal .page-shell,
    body.print-thermal .workspace,
    body.print-thermal .preview-pane,
    body.print-thermal #thermal-view {
        width:80mm !important;
        height:auto !important;
        min-height:0 !important;
        margin:0 !important;
        padding:0 !important;
        overflow:visible !important;
    }
}`;
}

function a4PageCss() {
    // Browsers add their own default print margin on top of ours, which was pushing
    // the 210mm-wide sheet past the printable area and clipping the right copy.
    // Zeroing the @page margin here and keeping the sheet's own inset (200mm + auto
    // margin) is what actually keeps it inside the printable area on real printers.
    return `@page { size: A4 portrait; margin: 0mm; }
@media print { html, body { width:210mm; margin:0 !important; padding:0 !important; } }`;
}

function setMode(mode) {
    currentMode = mode;
    applyBodyClass(mode === 'thermal' ? 'print-thermal' : 'print-a4');
    document.getElementById('a4-view').style.display      = mode === 'a4'      ? 'block' : 'none';
    const tv = document.getElementById('thermal-view'); if (tv) tv.style.display = mode === 'thermal' ? 'block' : 'none';
    document.getElementById('tabA4').classList.toggle('active',      mode === 'a4');
    document.getElementById('tabThermal')?.classList.toggle('active', mode === 'thermal');
    syncPageStyle(mode);
}

function printReceipt() {
    applyBodyClass(currentMode === 'thermal' ? 'print-thermal' : 'print-a4');
    syncPageStyle(currentMode);
    if (currentMode === 'thermal') {
        printWithoutBrowserTitle(() => window.print());
        return;
    }
    window.print();
}

function savePDF() {
    applyBodyClass('print-pdf');
    syncPageStyle('a4');
    setTimeout(() => window.print(), 100);
}

function printWithoutBrowserTitle(callback) {
    const oldTitle = document.title;
    document.title = '';
    const restore = () => { document.title = oldTitle; window.removeEventListener('afterprint', restore); };
    window.addEventListener('afterprint', restore);
    callback();
}

document.addEventListener('DOMContentLoaded', () => {
    const requestedMode = queryParams.get('mode');
    setMode(requestedMode === 'thermal' && document.getElementById('thermal-view') ? 'thermal' : 'a4');
    if (queryParams.get('autoprint') === '1') {
        setTimeout(() => printReceipt(), 180);
    }
});
</script>
</body>
</html>
