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
    protected $signature = 'fees:backfill-rule-ids {--diagnose : only report why items cannot be resolved, change nothing}';
    protected $description = 'Stamp course_fee_rule_id on historical course-fee invoice items';

    public function handle(): int
    {
        $done = 0;
        $miss = 0;
        $diagnose = (bool) $this->option('diagnose');
        $reasons = [];

        (function () use (&$done, &$miss, $diagnose, &$reasons) {
            FeeInvoiceItem::whereNull('course_fee_rule_id')
                ->whereNotNull('fee_type_id')->whereNull('subject_id')
                ->where(fn($q) => $q->whereNull('item_type')->orWhereIn('item_type', ['', 'course']))
                ->orderBy('id')
                ->chunkById(500, function ($items) use (&$done, &$miss, $diagnose, &$reasons) {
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
                            if ($diagnose) { $done++; continue; }
                            FeeInvoiceItem::whereKey($item->id)->update(['course_fee_rule_id' => $ruleId]);
                            $done++;
                        } else {
                            $miss++;
                            if ($diagnose) {
                                $st = $inv?->student;
                                $r = match (true) {
                                    !$inv => 'invoice missing',
                                    !$st => 'student missing',
                                    !$st->stream?->course => 'student has no stream/course',
                                    !$inv->semester && (int) $st->academic_session_id !== (int) $inv->academic_session_id => 'invoice semester empty and student moved session',
                                    !$inv->semester && !$st->current_semester => 'no semester anywhere',
                                    (int) $st->academic_session_id === (int) $inv->academic_session_id && !$st->coursePart => 'student has no course part',
                                    default => 'no matching active rule for this fee type (rule deleted/inactive or student type/source/category/gender mismatch)',
                                };
                                $reasons[$r . ' | session ' . ($inv?->academic_session_id ?? '-')] = ($reasons[$r . ' | session ' . ($inv?->academic_session_id ?? '-')] ?? 0) + 1;
                            }
                        }
                    }
                });
        })();

        foreach ($reasons as $k => $n) {
            $this->line("{$n}  {$k}");
        }
        $this->info(($diagnose ? 'Resolvable: ' : 'Stamped: ') . $done . " | could not resolve: {$miss}");
        return self::SUCCESS;
    }
}
