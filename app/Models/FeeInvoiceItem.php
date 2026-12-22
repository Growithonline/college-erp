<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeeInvoiceItem extends Model
{
    protected $fillable = [
        'fee_invoice_id', 'fee_type_id', 'subject_id', 'item_type', 'course_fee_rule_id', 'fee_name', 'amount', 'discount', 'fine', 'total_fee',
    ];

    protected $casts = [
        'amount'    => 'decimal:2',
        'discount'  => 'decimal:2',
        'fine'      => 'decimal:2',
        'total_fee' => 'decimal:2',
    ];

    // Stamp the course fee rule on course-fee items so the rule list can show exactly how much
    // was collected against each rule. Never allowed to break a collection.
    protected static function booted(): void
    {
        static::creating(function (self $item) {
            if ($item->course_fee_rule_id || !$item->fee_type_id || $item->subject_id
                || !in_array((string) $item->item_type, ['', 'course'], true)) {
                return;
            }
            try {
                $invoice = FeeInvoice::find($item->fee_invoice_id);
                $item->course_fee_rule_id = $invoice
                    ? \App\Services\FeeCalculatorService::resolveCourseRuleId($invoice, (int) $item->fee_type_id)
                    : null;
            } catch (\Throwable) {
                $item->course_fee_rule_id = null;
            }
        });
    }

    public function invoice()
    {
        return $this->belongsTo(FeeInvoice::class, 'fee_invoice_id');
    }

    public function feeType()
    {
        return $this->belongsTo(FeeType::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }
}
