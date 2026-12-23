<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// A receipt issued by the institute's previous system. Read-only record: it is never a
// FeeInvoice and never affects wallets, journals or reports (see the create migration).
class StudentLegacyReceipt extends Model
{
    protected $fillable = [
        'institute_id', 'student_id', 'receipt_no', 'receipt_date', 'payment_mode',
        'paid_amount', 'discount', 'fine', 'fee_center', 'session_name', 'academic_session_id',
        'period', 'class_name', 'description', 'submitted_by',
        'import_batch', 'source_file', 'imported_by', 'raw',
    ];

    protected $casts = [
        'receipt_date' => 'date',
        'paid_amount'  => 'decimal:2',
        'discount'     => 'decimal:2',
        'fine'         => 'decimal:2',
        'raw'          => 'array',
    ];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }
}
