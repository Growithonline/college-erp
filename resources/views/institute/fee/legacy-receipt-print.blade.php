<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>{{ $single ? 'Receipt Copy' : 'Previous System Receipts' }} — {{ $student->student_uid }}</title>
@php
    $addr = trim(collect([$inst->address ?? null, $inst->city ?? null, $inst->state ?? null, $inst->pincode ?? null])->filter()->implode(', '));
    $logoUrl = null;
    if (!empty($inst?->image)) {
        if (file_exists(public_path('storage/' . $inst->image))) { $logoUrl = asset('storage/' . $inst->image); }
        elseif (file_exists(public_path($inst->image))) { $logoUrl = asset($inst->image); }
    }
    $money = fn($v) => number_format((float) $v, 2);
    $course = trim(($student->stream?->course?->name ?? '') . ' — ' . ($student->stream?->name ?? ''), ' —');
@endphp
<style>
* { margin:0; padding:0; box-sizing:border-box; }
body { font-family: Arial, sans-serif; font-size: 12px; color:#111; background:#e5e7eb; }
.toolbar { background:#1e293b; padding:8px 14px; display:flex; gap:8px; align-items:center; }
.toolbar a, .toolbar button { background:#1d4ed8; color:#fff; border:0; padding:6px 14px; border-radius:5px; font-size:12px; font-weight:600; text-decoration:none; cursor:pointer; }
.toolbar a.ghost { background:transparent; border:1px solid #475569; color:#cbd5e1; }
.page { width:210mm; min-height:140mm; margin:14px auto; background:#fff; padding:12mm 12mm 10mm; border:1px solid #cbd5e1; position:relative; }
.head { display:flex; align-items:center; gap:12px; border-bottom:2px solid #111; padding-bottom:8px; margin-bottom:8px; }
.head img { height:54px; width:auto; }
.head .t { flex:1; text-align:center; }
.head h1 { font-size:18px; letter-spacing:.3px; }
.head p { font-size:11px; color:#444; margin-top:2px; }
.title { text-align:center; font-weight:700; font-size:14px; margin:8px 0 2px; letter-spacing:1px; }
.copy-tag { text-align:center; font-size:11px; font-weight:700; color:#b45309; border:1px dashed #b45309; display:table; margin:4px auto 10px; padding:3px 12px; border-radius:3px; }
.grid { display:grid; grid-template-columns:1fr 1fr; gap:4px 24px; margin-bottom:10px; }
.grid div { display:flex; gap:6px; padding:3px 0; border-bottom:1px dotted #bbb; }
.grid span.k { color:#555; min-width:96px; }
.grid span.v { font-weight:600; }
table { width:100%; border-collapse:collapse; margin-top:6px; }
th, td { border:1px solid #444; padding:5px 7px; text-align:left; vertical-align:top; }
th { background:#f1f5f9; font-size:11px; }
td.r, th.r { text-align:right; }
tfoot td { font-weight:700; background:#f8fafc; }
.note { margin-top:12px; font-size:10.5px; color:#555; line-height:1.5; border-top:1px solid #ddd; padding-top:6px; }
.sign { display:flex; justify-content:space-between; margin-top:34px; font-size:11px; }
.sign div { border-top:1px solid #111; padding-top:4px; min-width:150px; text-align:center; }
.wm { position:absolute; top:42%; left:50%; transform:translate(-50%,-50%) rotate(-24deg); font-size:64px; font-weight:800; color:rgba(180,83,9,.07); white-space:nowrap; pointer-events:none; }
@media print {
    body { background:#fff; }
    .toolbar { display:none; }
    .page { margin:0; border:0; width:auto; min-height:0; padding:8mm 8mm; page-break-after:auto; }
    @page { size:A4; margin:8mm; }
}
</style>
</head>
<body>
<div class="toolbar">
    <button onclick="window.print()">🖨 Print</button>
    <a class="ghost" href="{{ $historyUrl }}">← Back to Fee History</a>
</div>

<div class="page">
    <div class="wm">COPY · PREVIOUS SYSTEM</div>

    <div class="head">
        @if($logoUrl)<img src="{{ $logoUrl }}" alt="">@endif
        <div class="t">
            <h1>{{ $inst->name ?? 'Institute' }}</h1>
            @if($addr)<p>{{ $addr }}</p>@endif
        </div>
    </div>

    <div class="title">{{ $single ? 'FEE RECEIPT — COPY' : 'PREVIOUS SYSTEM RECEIPTS' }}</div>
    <div class="copy-tag">Copy of receipt issued by the institute's previous system — not an ERP receipt</div>

    <div class="grid">
        <div><span class="k">Student</span><span class="v">{{ $student->name }}</span></div>
        <div><span class="k">Student UID</span><span class="v">{{ $student->student_uid }}</span></div>
        <div><span class="k">Father's Name</span><span class="v">{{ $student->father_name ?: '—' }}</span></div>
        <div><span class="k">Course</span><span class="v">{{ $course ?: '—' }}</span></div>
        @if($student->uin_no)<div><span class="k">UIN</span><span class="v">{{ $student->uin_no }}</span></div>@endif
        @if($student->roll_no)<div><span class="k">Roll No</span><span class="v">{{ $student->roll_no }}</span></div>@endif
    </div>

    @if($single)
        @php $r = $receipts->first(); @endphp
        <div class="grid">
            <div><span class="k">Receipt No</span><span class="v">{{ $r->receipt_no }}</span></div>
            <div><span class="k">Date</span><span class="v">{{ $r->receipt_date?->format('d/m/Y') ?? '—' }}</span></div>
            <div><span class="k">Session</span><span class="v">{{ $r->session_name ?: '—' }}</span></div>
            @if($r->period)<div><span class="k">Period</span><span class="v">{{ $r->period }}</span></div>@endif
            @if($r->class_name)<div><span class="k">Class (old system)</span><span class="v">{{ $r->class_name }}</span></div>@endif
            <div><span class="k">Payment Mode</span><span class="v">{{ $r->payment_mode ?: '—' }}</span></div>
            @if($r->fee_center)<div><span class="k">Fee Center</span><span class="v">{{ $r->fee_center }}</span></div>@endif
            @if($r->submitted_by)<div><span class="k">Received By</span><span class="v">{{ $r->submitted_by }}</span></div>@endif
        </div>
        <table>
            <thead><tr><th>Description</th><th class="r" style="width:90px">Discount</th><th class="r" style="width:90px">Fine</th><th class="r" style="width:110px">Amount Paid (₹)</th></tr></thead>
            <tbody><tr>
                <td>{{ $r->description ?: 'Fee received' }}</td>
                <td class="r">{{ $money($r->discount) }}</td>
                <td class="r">{{ $money($r->fine) }}</td>
                <td class="r"><strong>{{ $money($r->paid_amount) }}</strong></td>
            </tr></tbody>
        </table>
    @else
        <table>
            <thead><tr>
                <th style="width:26px">#</th><th>Receipt No</th><th>Date</th><th>Session</th><th>Period</th>
                <th>Mode</th><th>Description</th><th class="r">Discount</th><th class="r">Fine</th><th class="r">Paid (₹)</th>
            </tr></thead>
            <tbody>
            @forelse($receipts as $i => $r)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $r->receipt_no }}</td>
                    <td>{{ $r->receipt_date?->format('d/m/Y') ?? '—' }}</td>
                    <td>{{ $r->session_name ?: '—' }}</td>
                    <td>{{ $r->period ?: '—' }}</td>
                    <td>{{ $r->payment_mode ?: '—' }}</td>
                    <td>{{ $r->description ?: '—' }}</td>
                    <td class="r">{{ $money($r->discount) }}</td>
                    <td class="r">{{ $money($r->fine) }}</td>
                    <td class="r">{{ $money($r->paid_amount) }}</td>
                </tr>
            @empty
                <tr><td colspan="10" style="text-align:center;color:#777">No previous system receipts.</td></tr>
            @endforelse
            </tbody>
            @if($receipts->isNotEmpty())
            <tfoot><tr>
                <td colspan="7" class="r">Total</td>
                <td class="r">{{ $money($receipts->sum('discount')) }}</td>
                <td class="r">{{ $money($receipts->sum('fine')) }}</td>
                <td class="r">{{ $money($receipts->sum('paid_amount')) }}</td>
            </tr></tfoot>
            @endif
        </table>
    @endif

    <div class="note">
        This is a copy of a record kept from the institute's previous fee system, shown here for reference. It was
        issued before this student was moved to the present ERP, and the original receipt number and amounts are kept
        exactly as they were. It does not change the student's current dues in this ERP.
    </div>
    <div class="sign"><div>Prepared by</div><div>Authorised Signatory</div></div>
</div>
</body>
</html>
