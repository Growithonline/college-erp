<?php

namespace App\Console\Commands;

use App\Models\FeeInvoice;
use App\Models\FeeInvoiceItem;
use Illuminate\Console\Command;

// One-off: stamps course_fee_rule_id on course-fee invoice items collected before the column
// existed. Safe to re-run (only touches items still unstamped). Items whose rule cannot be
// determined stay null and are simply not counted on the rule list.
class BackfillFeeRuleIds extends Command
{
    protected $signature = 'fees:backfill-rule-ids';
    protected $description = 'Stamp course_fee_rule_id on historical course-fee invoice items';

    public function handle(): int
    {
        $done = 0;
        $miss = 0;

        (function () use (&$done, &$miss) {
            FeeInvoiceItem::whereNull('course_fee_rule_id')
                ->whereNotNull('fee_type_id')->whereNull('subject_id')
                ->where(fn($q) => $q->whereNull('item_type')->orWhereIn('item_type', ['', 'course']))
                ->orderBy('id')
                ->chunkById(500, function ($items) use (&$done, &$miss) {
                    $invoices = FeeInvoice::with('student.stream.course', 'student.coursePart')
                        ->whereIn('id', $items->pluck('fee_invoice_id')->unique())->get()->keyBy('id');
                    foreach ($items as $item) {
                        $inv = $invoices[$item->fee_invoice_id] ?? null;
                        try {
                            $ruleId = $inv ? \App\Services\FeeCalculatorService::resolveCourseRuleId($inv, (int) $item->fee_type_id) : null;
                        } catch (\Throwable) {
                            $ruleId = null;
                        }
                        if ($ruleId) {
                            FeeInvoiceItem::whereKey($item->id)->update(['course_fee_rule_id' => $ruleId]);
                            $done++;
                        } else {
                            $miss++;
                        }
                    }
                });
        })();

        $this->info("Stamped: {$done} | could not resolve: {$miss}");
        return self::SUCCESS;
    }
}
