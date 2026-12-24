{{--
    "Previous System Receipts" — receipts issued by the institute's old fee system (StudentLegacyReceipt).
    A read-only record: it never affects the wallet, dues or reports above. Included by student-history.
    Needs: $student, $isStaff, $isCenter, $isPartner (set by the parent view).
--}}
@php
    $_legacy = \App\Models\StudentLegacyReceipt::notConverted()->where('student_id', $student->id)
        ->where('institute_id', $student->institute_id)
        ->orderByDesc('receipt_date')->orderByDesc('id')->get();
    // Printing is offered to the institute admin and to staff only (center / partner portals can look, not print).
    $_legacyCanPrint = !$isCenter && !$isPartner;
    $_legacyPrintOne = $isStaff ? 'staff.fee.legacy-receipt-print'  : 'fee.legacy-receipt-print';
    $_legacyPrintAll = $isStaff ? 'staff.fee.legacy-receipts-print' : 'fee.legacy-receipts-print';
    $_legacyGroups   = $_legacy->groupBy(fn($r) => $r->session_name ?: 'Session not given');
@endphp
@if($_legacy->isNotEmpty())
<div class="card border-0 shadow-sm mt-4" id="legacy-receipts">
    <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <h6 class="mb-0 fw-semibold"><i class="bi bi-receipt-cutoff text-warning me-2"></i>Previous System Receipts</h6>
            <small class="text-muted">Issued by the institute's old fee system — a record only, it does not change the dues above.
                {{ $_legacy->count() }} receipt(s) · ₹{{ number_format((float) $_legacy->sum('paid_amount'), 2) }} paid</small>
        </div>
        @if($_legacyCanPrint)
            <a href="{{ route($_legacyPrintAll, $student->id) }}" target="_blank" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-printer me-1"></i> Print All
            </a>
        @endif
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light">
                <tr><th>Receipt No</th><th>Date</th><th>Period</th><th>Mode</th><th>Description</th>
                    <th class="text-end">Discount</th><th class="text-end">Fine</th><th class="text-end">Paid</th><th></th></tr>
            </thead>
            @foreach($_legacyGroups as $_sessionName => $_rows)
                <tbody>
                    <tr class="table-secondary">
                        <td colspan="9" class="small fw-semibold">
                            Session {{ $_sessionName }}
                            <span class="text-muted fw-normal">· {{ $_rows->count() }} receipt(s) · ₹{{ number_format((float) $_rows->sum('paid_amount'), 2) }}</span>
                        </td>
                    </tr>
                    @foreach($_rows as $_r)
                        <tr>
                            <td>{{ $_r->receipt_no }}</td>
                            <td>{{ $_r->receipt_date?->format('d/m/Y') ?? '—' }}</td>
                            <td>{{ $_r->period ?: '—' }}</td>
                            <td>{{ $_r->payment_mode ?: '—' }}</td>
                            <td class="small">{{ $_r->description ?: '—' }}</td>
                            <td class="text-end">{{ number_format((float) $_r->discount, 2) }}</td>
                            <td class="text-end">{{ number_format((float) $_r->fine, 2) }}</td>
                            <td class="text-end fw-semibold">{{ number_format((float) $_r->paid_amount, 2) }}</td>
                            <td class="text-end">
                                @if($_legacyCanPrint)
                                    <a href="{{ route($_legacyPrintOne, [$student->id, $_r->id]) }}" target="_blank" class="btn btn-outline-primary btn-sm py-0">
                                        <i class="bi bi-printer"></i>
                                    </a>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            @endforeach
        </table>
    </div>
</div>
@endif
