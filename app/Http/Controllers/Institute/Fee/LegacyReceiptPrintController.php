<?php

namespace App\Http\Controllers\Institute\Fee;

use App\Http\Controllers\Controller;
use App\Models\Institute;
use App\Models\Student;
use App\Models\StudentLegacyReceipt;

// Printable COPIES of receipts issued by the institute's previous system (StudentLegacyReceipt).
// Available to the institute admin and to staff who may view that student's fee history. The page
// states clearly that it is a copy of an old-system receipt, never an ERP receipt.
class LegacyReceiptPrintController extends Controller
{
    private function authorizeStudent(Student $student): bool
    {
        $isStaff = auth()->guard('staff')->check();
        $user    = $isStaff ? auth()->guard('staff')->user() : auth()->guard('web')->user();

        abort_if(!$user || !$user->institute_id || (int) $user->institute_id !== (int) $student->institute_id, 403);

        if ($isStaff) {
            abort_if(!$user->canViewFeeHistory(), 403, 'You do not have permission to view fee history.');
            abort_if(!$user->canAccessStudentForOperations($student), 403, 'This student is outside your access scope.');
        }

        return $isStaff;
    }

    private function viewData(Student $student, bool $isStaff, $receipts, bool $single): array
    {
        $student->load(['stream.course', 'session', 'currentAcademicIdentity']);

        return [
            'student'    => $student,
            'receipts'   => $receipts,
            'single'     => $single,
            'inst'       => Institute::find($student->institute_id),
            'historyUrl' => route($isStaff ? 'staff.fee.student-history' : 'fee.student-history', $student->id),
        ];
    }

    public function show(Student $student, StudentLegacyReceipt $receipt)
    {
        $isStaff = $this->authorizeStudent($student);
        abort_if((int) $receipt->student_id !== (int) $student->id || (int) $receipt->institute_id !== (int) $student->institute_id, 403);

        return view('institute.fee.legacy-receipt-print', $this->viewData($student, $isStaff, collect([$receipt]), true));
    }

    public function all(Student $student)
    {
        $isStaff  = $this->authorizeStudent($student);
        $receipts = StudentLegacyReceipt::notConverted()->where('student_id', $student->id)
            ->where('institute_id', $student->institute_id)
            ->orderBy('receipt_date')->orderBy('id')
            ->get();

        return view('institute.fee.legacy-receipt-print', $this->viewData($student, $isStaff, $receipts, false));
    }
}
